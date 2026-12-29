<?php

namespace App\Models;

use App\Enums\AssignmentOrigin;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\ServiceCaseSlaStatus;
use App\Services\AlreadyWhitelistedUnlockService;
use App\Services\HardwareFulfilment\HardwareFulfilmentServiceCaseSyncService;
use App\Services\Operations\BusinessHoursSlaCalculator;
use App\Services\SerialValidation\SerialPlaceholderService;
use App\Services\SettingService;
use App\Support\AppDateFormatter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class Incident extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'order_id',
        'order_record_id',
        'inquiry_origin_order_id',
        'reference_no',
        'category',
        'source',
        'title',
        'description',
        'status',
        'high_priority',
        'recovery_phone',
        'missed_call_attempt_count',
        'last_missed_at',
        'assigned_to_user_id',
        'assignment_origin',
        'automation_pending_until',
        'pending_smart_assignment',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'status' => IncidentStatus::class,
            'source' => IncidentSource::class,
            'assignment_origin' => AssignmentOrigin::class,
            'high_priority' => 'boolean',
            'last_missed_at' => 'datetime',
            'automation_pending_until' => 'datetime',
            'pending_smart_assignment' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Incident $incident): void {
            $incident->syncOrderRecordIdentityColumns();
        });
    }

    /**
     * Keep legacy incidents.order_id and preferred incidents.order_record_id equal.
     * Both store orders.id (internal PK), never the business orders.order_id string.
     *
     * When only one column is dirty on save, that write wins so updates like
     * `update(['order_id' => $id])` do not keep a stale order_record_id.
     */
    public function syncOrderRecordIdentityColumns(): void
    {
        $recordId = $this->attributes['order_record_id'] ?? null;
        $legacyId = $this->attributes['order_id'] ?? null;
        $recordDirty = array_key_exists('order_record_id', $this->getDirty());
        $legacyDirty = array_key_exists('order_id', $this->getDirty());

        if ($recordDirty && ! $legacyDirty) {
            $resolved = $recordId;
        } elseif ($legacyDirty && ! $recordDirty) {
            $resolved = $legacyId;
        } else {
            // Create, dual-write, or untouched: prefer preferred column, then legacy.
            $resolved = $recordId ?? $legacyId;
        }

        if ($resolved === null || $resolved === '') {
            return;
        }

        $resolvedInt = (int) $resolved;
        $this->attributes['order_record_id'] = $resolvedInt;
        $this->attributes['order_id'] = $resolvedInt;
    }

    public function isAutomationPending(): bool
    {
        return $this->assigned_to_user_id === null
            && $this->automation_pending_until !== null
            && $this->automation_pending_until->isFuture();
    }

    public function isPendingSmartAssignment(): bool
    {
        return (bool) $this->pending_smart_assignment;
    }

    public function scopeAutomationGraceExpired(Builder $query): void
    {
        $query->whereNull('assigned_to_user_id')
            ->whereNotNull('automation_pending_until')
            ->where('automation_pending_until', '<=', now());
    }

    public function scopePendingSmartAssignment(Builder $query): void
    {
        $query->where('pending_smart_assignment', true);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_record_id');
    }

    public function inquiryOriginOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'inquiry_origin_order_id');
    }

    public function conversationWorkspaceSession(): HasOne
    {
        return $this->hasOne(ConversationWorkspaceSession::class);
    }

    public function isOnInquiryOrder(): bool
    {
        $this->loadMissing('order');

        return $this->order?->isInquiryOrder() ?? false;
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_user_id');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function remarks(): MorphMany
    {
        return $this->morphMany(Remark::class, 'remarkable');
    }

    public function closeExceptions(): HasMany
    {
        return $this->hasMany(ServiceCaseCloseException::class);
    }

    public function closeOutcomes(): HasMany
    {
        return $this->hasMany(ServiceCaseCloseOutcome::class);
    }

    public function waitingStates(): HasMany
    {
        return $this->hasMany(IncidentWaitingState::class);
    }

    public function activeWaitingState(): HasOne
    {
        return $this->hasOne(IncidentWaitingState::class)->active()->latest('started_at');
    }

    public function businessHolds(): HasMany
    {
        return $this->hasMany(BusinessHold::class);
    }

    public function activeBusinessHold(): HasOne
    {
        return $this->hasOne(BusinessHold::class)->active()->latest('activated_at');
    }

    public function hasSlaPaused(): bool
    {
        $waitingState = $this->relationLoaded('activeWaitingState')
            ? $this->activeWaitingState
            : $this->activeWaitingState()->first();

        return $waitingState !== null && $waitingState->sla_paused;
    }

    public function refundRequests(): HasMany
    {
        return $this->hasMany(RefundRequest::class);
    }

    public function approvalNumbers(): BelongsToMany
    {
        return $this->belongsToMany(ApprovalNumber::class, 'approval_incident')
            ->withPivot(['linked_by', 'created_at']);
    }

    public function supportAppointments(): HasMany
    {
        return $this->hasMany(SupportAppointment::class);
    }

    public function bonvoiceCallLinks(): HasMany
    {
        return $this->hasMany(IncidentBonvoiceCallLink::class);
    }

    public function hasActiveSupportAppointment(): bool
    {
        if ($this->relationLoaded('supportAppointments')) {
            return $this->supportAppointments->contains(
                fn (SupportAppointment $appointment): bool => $appointment->isScheduled(),
            );
        }

        return $this->supportAppointments()->scheduled()->exists();
    }

    public function getDisplayReferenceAttribute(): string
    {
        if ($this->reference_no === null || $this->reference_no === '') {
            return '';
        }

        if (preg_match('/^SC-?(\d+)$/i', $this->reference_no, $matches) === 1) {
            return self::formatDisplayReference((int) $matches[1]);
        }

        return $this->reference_no;
    }

    public static function formatDisplayReference(int $sequence): string
    {
        return 'SC'.str_pad((string) $sequence, 5, '0', STR_PAD_LEFT);
    }

    /**
     * All stored reference forms that resolve to the same service case sequence.
     *
     * @return list<string>
     */
    public static function referenceMatchVariants(int $sequence): array
    {
        $padded = str_pad((string) $sequence, 5, '0', STR_PAD_LEFT);
        $unpadded = (string) $sequence;

        return [
            'SC'.$padded,
            'SC-'.$padded,
            'SC'.$unpadded,
            'SC-'.$unpadded,
            $padded,
            $unpadded,
        ];
    }

    public static function parseReferenceSequence(string $query): ?int
    {
        $query = trim($query);

        if ($query === '') {
            return null;
        }

        if (preg_match('/^SC[- ]?(\d+)$/i', $query, $matches) === 1) {
            return (int) $matches[1];
        }

        if (preg_match('/^\d+$/', $query) === 1) {
            return (int) $query;
        }

        return null;
    }

    public function scopeMatchingReference(Builder $query, string $term): void
    {
        $term = trim($term);

        if ($term === '') {
            $query->whereRaw('0 = 1');

            return;
        }

        $sequence = self::parseReferenceSequence($term);

        if ($sequence !== null) {
            $variants = self::referenceMatchVariants($sequence);

            $query->where(function (Builder $builder) use ($term, $variants) {
                $builder->whereIn('reference_no', $variants)
                    ->orWhere('reference_no', 'like', '%'.$term.'%');
            });

            return;
        }

        $query->where('reference_no', 'like', '%'.$term.'%');
    }

    public function isActive(): bool
    {
        return in_array($this->status, IncidentStatus::operationallyActive(), true);
    }

    public function issueSummary(): string
    {
        $title = trim((string) $this->title);

        if ($title !== '') {
            return Str::limit($title, 80);
        }

        return Str::limit(trim((string) $this->description), 80) ?: '—';
    }

    public function isPendingAdmin(): bool
    {
        if ($this->order === null) {
            return false;
        }

        if (! $this->order->isTransactionLocked()) {
            return true;
        }

        return app(AlreadyWhitelistedUnlockService::class)->isUnlockedForFreshRd($this);
    }

    public function slaStatus(?Carbon $now = null): ServiceCaseSlaStatus
    {
        if ($this->hasSlaPaused()) {
            return ServiceCaseSlaStatus::Paused;
        }

        if (! $this->isPendingAdmin() || $this->created_at === null) {
            return ServiceCaseSlaStatus::WithinSla;
        }

        if (app(HardwareFulfilmentServiceCaseSyncService::class)->clearsResponseSla($this)) {
            return ServiceCaseSlaStatus::WithinSla;
        }

        $now ??= now();
        $slaCalculator = app(BusinessHoursSlaCalculator::class);
        $hoursPending = $slaCalculator->isEnabled()
            ? $slaCalculator->elapsedBusinessHours($this, $now)
            : (int) $this->created_at->diffInHours($now);
        $settings = app(SettingService::class);

        if ($this->high_priority) {
            return match (true) {
                $hoursPending >= $settings->getInt('sla.priority_overdue_hours', 8) => ServiceCaseSlaStatus::Overdue,
                $hoursPending >= $settings->getInt('sla.priority_warning_hours', 4) => ServiceCaseSlaStatus::Warning,
                default => ServiceCaseSlaStatus::WithinSla,
            };
        }

        return match (true) {
            $hoursPending >= $settings->getInt('sla.normal_overdue_hours', 48) => ServiceCaseSlaStatus::Overdue,
            $hoursPending >= $settings->getInt('sla.normal_warning_hours', 24) => ServiceCaseSlaStatus::Warning,
            default => ServiceCaseSlaStatus::WithinSla,
        };
    }

    public function slaSortRank(?Carbon $now = null): int
    {
        if (! $this->isPendingAdmin()) {
            return 6;
        }

        if ($this->hasSlaPaused()) {
            return 7;
        }

        $status = $this->slaStatus($now);

        return match (true) {
            $this->high_priority && $status === ServiceCaseSlaStatus::Overdue => 1,
            $this->high_priority && $status === ServiceCaseSlaStatus::Warning => 2,
            ! $this->high_priority && $status === ServiceCaseSlaStatus::Overdue => 3,
            ! $this->high_priority && $status === ServiceCaseSlaStatus::Warning => 4,
            default => 5,
        };
    }

    /**
     * Business priority tier for dashboard sorting (lower = higher priority).
     *
     * 1: Real RD/RDE order with serial and scheduled appointment
     * 2: Real RD/RDE order with serial
     * 3: Real RD/RDE order with missing serial
     * 4: INQ enquiry with identifiable existing customer
     * 5: Unknown INQ enquiry
     */
    public function servicePriorityTier(): int
    {
        $order = $this->order;

        if ($order === null) {
            return 5;
        }

        if ($order->isInquiryOrder()) {
            return $this->isIdentifiableInquiryCustomer() ? 4 : 5;
        }

        if ($this->hasServiceSerial()) {
            return $this->hasActiveSupportAppointment() ? 1 : 2;
        }

        return 3;
    }

    /**
     * Combined SLA + business priority rank for dashboard and queue position.
     * SLA bands (1–7) always dominate; business tier breaks ties within a band.
     */
    public function dashboardSortRank(?Carbon $now = null): int
    {
        return ($this->slaSortRank($now) * 10) + $this->servicePriorityTier();
    }

    public function isIdentifiableInquiryCustomer(): bool
    {
        $order = $this->order;

        if ($order === null || ! $order->isInquiryOrder()) {
            return false;
        }

        if (filled($order->customer_id)) {
            return true;
        }

        $phone = trim((string) ($order->customer_phone ?? $this->recovery_phone ?? ''));

        if ($phone === '') {
            return false;
        }

        static $existingCustomerPhones = [];

        if (array_key_exists($phone, $existingCustomerPhones)) {
            return $existingCustomerPhones[$phone];
        }

        $existingCustomerPhones[$phone] = Order::query()
            ->where('customer_phone', $phone)
            ->where('order_id', 'not like', 'INQ-%')
            ->exists();

        return $existingCustomerPhones[$phone];
    }

    private function hasServiceSerial(): bool
    {
        $order = $this->order;

        if ($order === null) {
            return false;
        }

        $serial = trim((string) $order->serial_number);

        if ($serial === '') {
            return false;
        }

        return ! app(SerialPlaceholderService::class)->isPlaceholder($serial);
    }

    public function slaTooltipHtml(?Carbon $now = null): string
    {
        $now ??= now();
        $status = $this->slaStatus($now);

        $lines = [
            'Created:',
            AppDateFormatter::datetime($this->created_at) ?? '—',
            '',
            'Pending:',
            Order::formatDurationBetween($this->created_at, $now) ?? '—',
            '',
            'SLA:',
            $status->label(),
        ];

        return collect($lines)
            ->map(fn (string $line): string => e($line))
            ->implode('<br>');
    }
}
