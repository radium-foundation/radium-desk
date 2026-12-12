@php
    $compact = $compact ?? false;
    $embedded = $embedded ?? false;
@endphp

<section @class([
    'card border-0 shadow-sm mb-3' => ! $embedded,
    'wm-late-login-blocks-embedded' => $embedded,
]) aria-label="Late-Login Blocks (Today)">
    <div @class(['card-body py-3' => ! $embedded])>
        @if (! $embedded)
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                <h2 class="h6 mb-0">Late-Login Blocks (Today)</h2>
                @if ($compact)
                    <a href="{{ route('workforce-management.late-login-blocks.index') }}" class="small">Open panel</a>
                @endif
            </div>
        @endif

        @if (($blocks ?? collect())->isEmpty())
            @if (! $embedded)
                <p class="text-muted small mb-0">No blocked logins today.</p>
            @endif
        @else
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th>Shift Start</th>
                            <th>Minutes Late</th>
                            <th>Monthly Late Count</th>
                            <th>Trigger Reason</th>
                            <th>Note</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($blocks as $block)
                            <tr>
                                <td>{{ $block['name'] }}</td>
                                <td>{{ $block['shift_start'] }}</td>
                                <td>{{ $block['minutes_late'] }}</td>
                                <td>{{ $block['monthly_late_count'] }}</td>
                                <td>{{ $block['trigger_label'] }}</td>
                                <td colspan="2">
                                    <form method="POST" action="{{ $block['unblock_url'] }}" class="d-flex flex-wrap gap-2 align-items-center">
                                        @csrf
                                        <input
                                            type="text"
                                            name="unblock_note"
                                            class="form-control form-control-sm"
                                            style="max-width: 16rem"
                                            maxlength="255"
                                            placeholder="Note (optional)"
                                            aria-label="Unblock note for {{ $block['name'] }}"
                                        >
                                        <button type="submit" class="btn btn-sm btn-primary">Unblock for Today</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</section>