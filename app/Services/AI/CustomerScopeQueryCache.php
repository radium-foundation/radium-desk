<?php

namespace App\Services\AI;

use App\Enums\IncidentStatus;
use App\Enums\OrderStatus;
use App\Models\Incident;
use App\Models\Order;
use App\Support\AppDateFormatter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class CustomerScopeQueryCache
{
    private ?Collection $orderIds = null;

    /** @var Collection<int, Order>|null */
    private ?Collection $orders = null;

    /** @var Collection<int, Incident>|null */
    private ?Collection $incidents = null;

    /** @var Collection<int, Incident>|null */
    private ?Collection $incidentsWithAssignee = null;

    public function __construct(
        private readonly ?string $customerPhone,
    ) {}

    /**
     * @return Collection<int, int>
     */
    public function orderIds(): Collection
    {
        if ($this->orderIds !== null) {
            return $this->orderIds;
        }

        if (! filled($this->customerPhone)) {
            return $this->orderIds = collect();
        }

        return $this->orderIds = Order::query()
            ->where('customer_phone', $this->customerPhone)
            ->pluck('id');
    }

    /**
     * @return Collection<int, Order>
     */
    public function orders(): Collection
    {
        if ($this->orders !== null) {
            return $this->orders;
        }

        $orderIds = $this->orderIds();

        if ($orderIds->isEmpty()) {
            return $this->orders = collect();
        }

        return $this->orders = Order::query()
            ->whereIn('id', $orderIds)
            ->get();
    }

    /**
     * @return Collection<int, Incident>
     */
    public function incidents(): Collection
    {
        if ($this->incidents !== null) {
            return $this->incidents;
        }

        $orderIds = $this->orderIds();

        if ($orderIds->isEmpty()) {
            return $this->incidents = collect();
        }

        return $this->incidents = Incident::query()
            ->whereIn('order_id', $orderIds)
            ->get();
    }

    /**
     * @return Collection<int, Incident>
     */
    public function incidentsWithAssignee(): Collection
    {
        if ($this->incidentsWithAssignee !== null) {
            return $this->incidentsWithAssignee;
        }

        $orderIds = $this->orderIds();

        if ($orderIds->isEmpty()) {
            return $this->incidentsWithAssignee = collect();
        }

        return $this->incidentsWithAssignee = Incident::query()
            ->with('assignee')
            ->whereIn('order_id', $orderIds)
            ->get();
    }

    /**
     * @return array<string, int>
     */
    public function customerSummary(): array
    {
        $orderIds = $this->orderIds();

        if ($orderIds->isEmpty()) {
            return [
                'total_orders' => 0,
                'total_devices' => 0,
                'open_cases' => 0,
                'closed_cases' => 0,
            ];
        }

        $openStatuses = array_map(
            fn (IncidentStatus $status) => $status->value,
            IncidentStatus::operationallyActive(),
        );

        $closedStatuses = [
            IncidentStatus::Resolved->value,
            IncidentStatus::Closed->value,
        ];

        return [
            'total_orders' => $orderIds->count(),
            'total_devices' => Order::query()
                ->whereIn('id', $orderIds)
                ->whereNotNull('serial_number')
                ->where('serial_number', '!=', '')
                ->distinct()
                ->count('serial_number'),
            'open_cases' => Incident::query()
                ->whereIn('order_id', $orderIds)
                ->whereIn('status', $openStatuses)
                ->count(),
            'closed_cases' => Incident::query()
                ->whereIn('order_id', $orderIds)
                ->whereIn('status', $closedStatuses)
                ->count(),
        ];
    }

    /**
     * Compact newest-first order rows for the Customer 360 orders popover.
     * Uses the same phone scope as {@see customerSummary()} and one batched
     * orders + latest-incident query.
     *
     * @return array{
     *     items: list<array{
     *         order_id: string,
     *         product_label: string,
     *         order_date_label: string,
     *         case_ref: ?string,
     *         incident_id: ?int,
     *         status_label: string,
     *         is_current: bool
     *     }>,
     *     overflow: int
     * }
     */
    public function customerOrdersList(int $currentOrderId, int $limit = 25): array
    {
        $limit = max(1, min(25, $limit));
        $orderIds = $this->orderIds();

        if ($orderIds->isEmpty()) {
            return ['items' => [], 'overflow' => 0];
        }

        $latestIncidents = Incident::query()
            ->selectRaw('order_id, MAX(id) as latest_incident_id')
            ->whereIn('order_id', $orderIds->all())
            ->groupBy('order_id');

        $rows = Order::query()
            ->whereIn('orders.id', $orderIds->all())
            ->leftJoinSub($latestIncidents, 'latest_case', function ($join): void {
                $join->on('orders.id', '=', 'latest_case.order_id');
            })
            ->leftJoin('incidents', function ($join): void {
                $join->on('incidents.id', '=', 'latest_case.latest_incident_id')
                    ->whereNull('incidents.deleted_at');
            })
            ->orderByDesc('orders.created_at')
            ->orderByDesc('orders.id')
            ->limit($limit)
            ->toBase()
            ->get([
                'orders.id as order_record_id',
                'orders.order_id',
                'orders.product_name',
                'orders.device_model',
                'orders.created_at',
                'orders.status as order_status',
                'orders.completed_at',
                'incidents.id as incident_id',
                'incidents.reference_no',
                'incidents.status as incident_status',
            ]);

        $items = [];
        foreach ($rows as $row) {
            $items[] = $this->mapCustomerOrderListRow($row, $currentOrderId);
        }

        return [
            'items' => $items,
            'overflow' => max(0, $orderIds->count() - count($items)),
        ];
    }

    /**
     * @return array{
     *     order_id: string,
     *     product_label: string,
     *     order_date_label: string,
     *     case_ref: ?string,
     *     incident_id: ?int,
     *     status_label: string,
     *     is_current: bool
     * }
     */
    private function mapCustomerOrderListRow(object $row, int $currentOrderId): array
    {
        $incidentId = $row->incident_id !== null ? (int) $row->incident_id : null;
        $caseRef = null;
        if ($incidentId !== null && filled($row->reference_no)) {
            $display = (new Incident)->forceFill([
                'reference_no' => (string) $row->reference_no,
            ])->display_reference;
            $caseRef = $display !== '' ? $display : null;
        }

        $product = trim((string) ($row->product_name ?: $row->device_model ?: ''));
        if ($product === '') {
            $product = 'Order';
        }
        if (mb_strlen($product) > 28) {
            $product = mb_substr($product, 0, 27).'…';
        }

        $createdAt = filled($row->created_at) ? Carbon::parse((string) $row->created_at) : null;

        return [
            'order_id' => (string) $row->order_id,
            'product_label' => $product,
            'order_date_label' => AppDateFormatter::format($createdAt, 'd M Y') ?? '',
            'case_ref' => $caseRef,
            'incident_id' => $incidentId,
            'status_label' => $this->customerOrderStatusLabel(
                filled($row->incident_status) ? (string) $row->incident_status : null,
                filled($row->completed_at) ? (string) $row->completed_at : null,
                filled($row->order_status) ? (string) $row->order_status : null,
            ),
            'is_current' => (int) $row->order_record_id === $currentOrderId,
        ];
    }

    private function customerOrderStatusLabel(?string $incidentStatus, ?string $completedAt, ?string $orderStatus): string
    {
        if ($incidentStatus !== null) {
            $label = IncidentStatus::tryFrom($incidentStatus)?->label();
            if ($label !== null) {
                return $label;
            }
        }

        if ($completedAt !== null) {
            return 'Completed';
        }

        return OrderStatus::tryFrom((string) $orderStatus)?->label() ?? 'Active';
    }
}
