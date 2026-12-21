<?php

namespace App\Services\Watchdog;

use App\Models\CompanyHoliday;
use App\Support\BusinessOrderId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class OrderVolumeWatchdogService
{
    public const TIMEZONE = 'Asia/Kolkata';

    /** @var list<string> */
    public const SITES = ['radiumbox.com', 'rdservice.in', 'rdservice.net'];

    /** @var array<string, array{0: string, 1: string}> */
    public const WINDOWS = [
        '08:00' => ['00:00', '08:00'],
        '10:00' => ['08:00', '10:00'],
        '12:00' => ['10:00', '12:00'],
        '14:00' => ['12:00', '14:00'],
        '17:00' => ['14:00', '17:00'],
        '20:00' => ['17:00', '20:00'],
    ];

    /** @var array<string, mixed> */
    private array $memory = [];

    public function __construct(
        private readonly BusinessWatchdogNotifier $notifier,
    ) {}

    /**
     * @return array{status: string, messages: list<string>, sent: int, windows: list<string>}
     */
    public function run(bool $dryRun, ?string $date = null, ?string $window = null, ?Carbon $now = null): array
    {
        $now = ($now ?? now())->copy()->timezone(self::TIMEZONE);
        $enabled = (bool) config('watchdog.enabled', false);

        if (! $enabled && ! $dryRun) {
            return ['status' => 'skipped', 'messages' => [], 'sent' => 0, 'windows' => []];
        }

        $day = $date !== null && $date !== ''
            ? Carbon::parse($date, self::TIMEZONE)->startOfDay()
            : $now->copy()->startOfDay();

        $windows = $this->windowsToCheck($day, $now, $window);
        $messages = [];
        $sent = 0;
        $this->memory = [];

        foreach ($windows as $windowKey) {
            foreach ($this->evaluateWindow($day, $windowKey, $dryRun, $now) as $message) {
                $messages[] = $message;
                if ($this->notifier->send($message, $dryRun)) {
                    $sent++;
                }
            }
        }

        return [
            'status' => $dryRun ? 'dry_run' : 'ok',
            'messages' => $messages,
            'sent' => $dryRun ? 0 : $sent,
            'windows' => $windows,
        ];
    }

    /**
     * @return list<string>
     */
    private function windowsToCheck(Carbon $day, Carbon $now, ?string $window): array
    {
        if (is_string($window) && $window !== '') {
            $normalized = $this->normalizeWindow($window);
            if ($normalized === null) {
                return [];
            }

            return [$normalized];
        }

        if ($day->toDateString() !== $now->toDateString()) {
            return array_keys(self::WINDOWS);
        }

        $resolved = $this->resolveWindowFromClock($now);

        return $resolved === null ? [] : [$resolved];
    }

    public function normalizeWindow(string $window): ?string
    {
        $window = trim($window);
        if (isset(self::WINDOWS[$window])) {
            return $window;
        }

        foreach (self::WINDOWS as $end => [$start, $stop]) {
            if ($window === $start.'-'.$stop || $window === $start.'–'.$stop) {
                return $end;
            }
        }

        return null;
    }

    private function resolveWindowFromClock(Carbon $now): ?string
    {
        $hm = $now->format('H:i');
        $chosen = null;

        foreach (array_keys(self::WINDOWS) as $end) {
            if ($hm >= $end) {
                $chosen = $end;
            }
        }

        return $chosen;
    }

    /**
     * @return list<string>
     */
    private function evaluateWindow(Carbon $day, string $windowKey, bool $dryRun, Carbon $referenceNow): array
    {
        [$startHm, $endHm] = self::WINDOWS[$windowKey];
        $label = $startHm.'-'.$endHm;
        $baselineDays = max(1, (int) config('watchdog.baseline_days', 90));
        $quiet = $this->isQuietDay($day);
        $comparable = $this->comparableDays($day, $baselineDays, $quiet);

        if ($comparable === []) {
            return [];
        }

        $orders = $this->loadOrders($day, $baselineDays, $endHm);
        $current = $this->countsFor($orders, $day->toDateString(), $startHm, $endHm);
        $baseline = $this->averageCounts($orders, $comparable, $startHm, $endHm);

        $dropScopes = [];
        $surgeScopes = [];
        $recoveredScopes = [];

        foreach ($this->volumeScopes() as $scope) {
            $nowCount = (float) ($current[$scope] ?? 0);
            $avg = (float) ($baseline[$scope] ?? 0);

            if ($this->isDrop($nowCount, $avg) && ! $this->alreadyFired($day, $scope, 'drop', $dryRun)) {
                $dropScopes[$scope] = [$nowCount, $avg];
            }

            if ($this->isSurge($nowCount, $avg, $label) && ! $this->alreadyFired($day, $scope, 'surge', $dryRun)) {
                $surgeScopes[$scope] = [$nowCount, $avg];
            }

            if ($this->dropIsActive($day, $scope, $dryRun) && $avg > 0 && $nowCount > ($avg * (float) config('watchdog.recovery_ratio', 0.50))) {
                $recoveredScopes[$scope] = [$nowCount, $avg];
            }
        }

        foreach ($this->productSurges($current, $baseline) as $scope => $pair) {
            if (! $this->alreadyFired($day, $scope, 'surge', $dryRun)) {
                $surgeScopes[$scope] = $pair;
            }
        }

        $messages = [];

        if ($dropScopes !== []) {
            $lines = [$this->volumeAlertHeader('🔴', 'OD', $day, $startHm, $endHm, $referenceNow)];
            foreach ($dropScopes as $scope => [$nowCount, $avg]) {
                $lines[] = $this->scopeLabel($scope).' '.$this->n($nowCount).' (avg '.$this->n($avg).')';
                $this->markFired($day, $scope, 'drop', $dryRun);
                $this->markDropActive($day, $scope, $dryRun);
            }
            $messages[] = $this->notifier->format($lines);
        }

        if ($surgeScopes !== []) {
            $lines = [$this->volumeAlertHeader('📈', 'OS', $day, $startHm, $endHm, $referenceNow)];
            foreach ($surgeScopes as $scope => [$nowCount, $avg]) {
                $lines[] = $this->scopeLabel($scope).' '.$this->n($nowCount).' (avg '.$this->n($avg).')';
                $this->markFired($day, $scope, 'surge', $dryRun);
            }
            $messages[] = $this->notifier->format($lines);
        }

        if ($recoveredScopes !== []) {
            $lines = [$this->volumeAlertHeader('🟢', 'OR', $day, $startHm, $endHm, $referenceNow)];
            foreach ($recoveredScopes as $scope => [$nowCount, $avg]) {
                $lines[] = $this->scopeLabel($scope).' '.$this->n($nowCount).' (avg '.$this->n($avg).')';
                $this->clearDropActive($day, $scope, $dryRun);
            }
            $messages[] = $this->notifier->format($lines);
        }

        return $messages;
    }

    private function isQuietDay(Carbon $day): bool
    {
        return $day->isSunday() || isset($this->holidaySet($day, 0)[$day->toDateString()]);
    }

    /**
     * @return list<string>
     */
    private function comparableDays(Carbon $day, int $baselineDays, bool $quiet): array
    {
        $holidays = $this->holidaySet($day, $baselineDays);
        $days = [];

        for ($i = 1; $i <= $baselineDays; $i++) {
            $candidate = $day->copy()->subDays($i);
            $candidateQuiet = $candidate->isSunday() || isset($holidays[$candidate->toDateString()]);
            if ($candidateQuiet === $quiet) {
                $days[] = $candidate->toDateString();
            }
        }

        return $days;
    }

    /**
     * @return array<string, true>
     */
    private function holidaySet(Carbon $day, int $baselineDays): array
    {
        $from = $day->copy()->subDays(max(0, $baselineDays))->toDateString();
        $rows = CompanyHoliday::query()
            ->whereDate('holiday_date', '>=', $from)
            ->whereDate('holiday_date', '<=', $day->toDateString())
            ->pluck('holiday_date');

        $set = [];
        foreach ($rows as $holidayDate) {
            $set[Carbon::parse((string) $holidayDate)->toDateString()] = true;
        }

        return $set;
    }

    /**
     * @return list<array{order_id: string, product_name: string, stamp: string}>
     */
    private function loadOrders(Carbon $day, int $baselineDays, string $endHm): array
    {
        $start = $day->copy()->subDays($baselineDays)->startOfDay()->toDateTimeString();
        $end = $day->toDateString().' '.$endHm.':00';
        $rows = [];

        foreach (DB::table('orders')
            ->whereNull('deleted_at')
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->orderBy('id')
            ->cursor(['order_id', 'product_name', 'created_at']) as $order) {
            $rows[] = [
                'order_id' => (string) $order->order_id,
                'product_name' => trim((string) $order->product_name),
                'stamp' => substr((string) $order->created_at, 0, 16),
            ];
        }

        return $rows;
    }

    /**
     * @param  list<array{order_id: string, product_name: string, stamp: string}>  $orders
     * @return array<string, int>
     */
    private function countsFor(array $orders, string $date, string $startHm, string $endHm): array
    {
        $start = $date.' '.$startHm;
        $end = $date.' '.$endHm;
        $counts = ['all' => 0];
        foreach (self::SITES as $site) {
            $counts['site:'.$site] = 0;
        }

        foreach ($orders as $order) {
            if ($order['stamp'] < $start || $order['stamp'] >= $end) {
                continue;
            }

            $counts['all']++;
            $owner = BusinessOrderId::owner($order['order_id']);
            if (is_string($owner) && in_array($owner, self::SITES, true)) {
                $counts['site:'.$owner]++;
            }

            if ($order['product_name'] !== '') {
                $productKey = 'product:'.$order['product_name'];
                $counts[$productKey] = ($counts[$productKey] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * @param  list<array{order_id: string, product_name: string, stamp: string}>  $orders
     * @param  list<string>  $days
     * @return array<string, float>
     */
    private function averageCounts(array $orders, array $days, string $startHm, string $endHm): array
    {
        $n = count($days);
        $totals = [];

        foreach ($days as $date) {
            $dayCounts = $this->countsFor($orders, $date, $startHm, $endHm);
            foreach ($dayCounts as $scope => $count) {
                $totals[$scope] = ($totals[$scope] ?? 0) + $count;
            }
        }

        $averages = [];
        foreach ($totals as $scope => $total) {
            $averages[$scope] = $n > 0 ? $total / $n : 0.0;
        }

        foreach (array_merge(['all'], array_map(fn (string $site): string => 'site:'.$site, self::SITES)) as $scope) {
            $averages[$scope] = $averages[$scope] ?? 0.0;
        }

        return $averages;
    }

    /**
     * @return list<string>
     */
    private function volumeScopes(): array
    {
        return array_merge(
            ['all'],
            array_map(fn (string $site): string => 'site:'.$site, self::SITES),
        );
    }

    private function isDrop(float $current, float $baseline): bool
    {
        $min = (float) config('watchdog.min_baseline_for_drop', 4.0);
        if ($baseline < $min) {
            return false;
        }

        $ratio = (float) config('watchdog.drop_threshold_ratio', 0.30);

        return $current <= ($baseline * $ratio) || ($current <= 0.0 && $baseline >= $min);
    }

    private function isSurge(float $current, float $baseline, string $label): bool
    {
        $multiplier = (float) config('watchdog.surge_multiplier', 2.5);
        $floors = (array) config('watchdog.surge_extra_floors', []);
        $floor = (float) ($floors[$label] ?? 10);

        return $current >= ($baseline * $multiplier) && ($current - $baseline) >= $floor;
    }

    /**
     * @param  array<string, int>  $current
     * @param  array<string, float>  $baseline
     * @return array<string, array{0: float, 1: float}>
     */
    private function productSurges(array $current, array $baseline): array
    {
        $minOrders = (int) config('watchdog.product_surge_min_orders', 6);
        $multiplier = (float) config('watchdog.product_surge_multiplier', 3.0);
        $surges = [];

        foreach ($current as $scope => $count) {
            if (! str_starts_with($scope, 'product:')) {
                continue;
            }

            $avg = (float) ($baseline[$scope] ?? 0);
            if ($count >= $minOrders && $count >= ($avg * $multiplier)) {
                $surges[$scope] = [(float) $count, $avg];
            }
        }

        return $surges;
    }

    private function volumeAlertHeader(
        string $emoji,
        string $code,
        Carbon $day,
        string $startHm,
        string $endHm,
        Carbon $referenceNow,
    ): string {
        $slot = $this->compactSlotRange($startHm, $endHm);
        $today = $referenceNow->copy()->timezone(self::TIMEZONE)->startOfDay();

        if ($day->toDateString() === $today->toDateString()) {
            return "{$emoji} {$code} · T {$slot}";
        }

        return "{$emoji} {$code} · ".$day->format('j M')." {$slot}";
    }

    private function compactSlotRange(string $startHm, string $endHm): string
    {
        $startMinutes = substr($startHm, 3, 2);
        $endMinutes = substr($endHm, 3, 2);
        $startHour = (int) substr($startHm, 0, 2);
        $endHour = (int) substr($endHm, 0, 2);
        $enDash = '–';

        if ($startMinutes === '00' && $endMinutes === '00') {
            return $startHour.$enDash.$endHour.'h';
        }

        if ($startMinutes === '30' && $endMinutes === '00') {
            return $startHour.':30'.$enDash.$endHour.'h';
        }

        return $startHm.'-'.$endHm;
    }

    private function scopeLabel(string $scope): string
    {
        if ($scope === 'all') {
            return 'All';
        }

        if (str_starts_with($scope, 'site:')) {
            return match (substr($scope, 5)) {
                'radiumbox.com' => 'RB',
                'rdservice.in' => 'RDIN',
                'rdservice.net' => 'RNET',
                default => substr($scope, 5),
            };
        }

        if (str_starts_with($scope, 'product:')) {
            return substr($scope, 8);
        }

        return $scope;
    }

    private function n(float $value): string
    {
        return abs($value - round($value)) < 0.05
            ? (string) (int) round($value)
            : number_format($value, 1, '.', '');
    }

    private function alreadyFired(Carbon $day, string $scope, string $type, bool $dryRun): bool
    {
        return (bool) $this->stateGet($this->firedKey($day, $scope, $type), $dryRun);
    }

    private function markFired(Carbon $day, string $scope, string $type, bool $dryRun): void
    {
        $this->statePut($this->firedKey($day, $scope, $type), true, $dryRun);
    }

    private function dropIsActive(Carbon $day, string $scope, bool $dryRun): bool
    {
        return (bool) $this->stateGet($this->activeKey($day, $scope), $dryRun);
    }

    private function markDropActive(Carbon $day, string $scope, bool $dryRun): void
    {
        $this->statePut($this->activeKey($day, $scope), true, $dryRun);
    }

    private function clearDropActive(Carbon $day, string $scope, bool $dryRun): void
    {
        $this->stateForget($this->activeKey($day, $scope), $dryRun);
    }

    private function firedKey(Carbon $day, string $scope, string $type): string
    {
        return 'watchdog:orders:'.$type.':'.$day->toDateString().':'.$scope;
    }

    private function activeKey(Carbon $day, string $scope): string
    {
        return 'watchdog:orders:drop-active:'.$day->toDateString().':'.$scope;
    }

    private function stateGet(string $key, bool $dryRun): mixed
    {
        if ($dryRun) {
            return $this->memory[$key] ?? null;
        }

        return Cache::get($key);
    }

    private function statePut(string $key, mixed $value, bool $dryRun): void
    {
        if ($dryRun) {
            $this->memory[$key] = $value;

            return;
        }

        Cache::put($key, $value, now()->addDays(2));
    }

    private function stateForget(string $key, bool $dryRun): void
    {
        if ($dryRun) {
            unset($this->memory[$key]);

            return;
        }

        Cache::forget($key);
    }
}
