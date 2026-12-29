@php
    use App\Services\AlreadyWhitelistedUnlockService;

    $awUnlock = app(AlreadyWhitelistedUnlockService::class);
    $awActor = auth()->user();
    $showAwUnlock = $incident !== null && $awUnlock->canUnlock($incident, $awActor);
    $showAwPrior = $incident !== null && $awUnlock->isUnlockedForFreshRd($incident);
    $awPriorRef = $order?->transaction_id;
@endphp

@if($showAwPrior)
    @include('dashboard.partials.aw-prior-badge', [
        'order' => $order,
        'awPriorRef' => $awPriorRef,
    ])
@endif

@if($showAwUnlock)
    <form method="POST"
          action="{{ route('incidents.aw-unlock', $incident) }}"
          class="d-inline"
          data-aw-unlock-form>
        @csrf
        <button type="submit" class="btn btn-sm btn-warning">
            Unlock for Fresh RD
        </button>
    </form>
@endif
