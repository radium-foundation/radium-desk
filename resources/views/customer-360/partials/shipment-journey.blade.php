@php
    $steps = is_array($journey['steps'] ?? null) ? $journey['steps'] : [];
    $review = is_array($journey['review'] ?? null) ? $journey['review'] : [];
    $reviewOwner = trim((string) ($review['owner'] ?? $journey['review_owner'] ?? 'Unclaimed'));
    if ($reviewOwner === '') {
        $reviewOwner = 'Unclaimed';
    }
    $fulfilmentId = $review['fulfilment_id'] ?? null;
    $claimed = (bool) ($review['claimed'] ?? false);
    $canClaim = (bool) ($review['can_claim'] ?? false) && filled($fulfilmentId);
    $canAdminister = (bool) ($review['can_administer'] ?? false) && filled($fulfilmentId);
    $assignees = is_array($review['assignees'] ?? null) ? $review['assignees'] : [];
    $outcomes = is_array($review['outcomes'] ?? null) ? $review['outcomes'] : [];
    $ownerLabel = 'Unclaimed';
    if (! in_array($reviewOwner, ['', 'Unclaimed'], true)) {
        $ownerName = trim((string) preg_replace('/^Claimed by\s+/i', '', $reviewOwner));
        $ownerFirst = preg_split('/\s+/', $ownerName)[0] ?? '';
        $ownerLabel = is_string($ownerFirst) && $ownerFirst !== '' ? $ownerFirst : 'Unclaimed';
    }
@endphp

@if($steps !== [] || filled($fulfilmentId))
    <div class="c360-review-followup" data-c360-review-followup>
        <div class="c360-review-followup__row">
            <span class="c360-review-owner" data-c360-review-owner>Review Owner · {{ $ownerLabel }}</span>
            @if($canClaim)
                <form method="POST" action="{{ route('dashboard.hardware.review.claim', $fulfilmentId) }}" class="d-inline">
                    @csrf
                    <button type="submit" class="btn btn-sm btn-outline-primary c360-compact-action c360-review-control" data-hardware-review-claim>Claim</button>
                </form>
            @endif
            @if($canAdminister)
                <details class="c360-review-followup__confirm" data-c360-review-done>
                    <summary class="btn btn-sm btn-outline-secondary c360-compact-action c360-review-control" title="Mark Review Done" aria-label="Mark Review Done">Done</summary>
                    <form method="POST"
                          action="{{ route('dashboard.hardware.review.dismiss', $fulfilmentId) }}"
                          class="c360-review-followup__confirm-form">
                        @csrf
                        <label class="c360-review-followup__field">
                            <span class="visually-hidden">Review outcome</span>
                            <select name="outcome" class="form-select form-select-sm" required>
                                @foreach($outcomes as $outcome)
                                    <option value="{{ $outcome['value'] }}">{{ $outcome['label'] }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="c360-review-followup__field">
                            <span class="visually-hidden">Optional review note</span>
                            <input type="text"
                                   name="notes"
                                   class="form-control form-control-sm"
                                   placeholder="Optional note"
                                   maxlength="1000">
                        </label>
                        <button type="submit" class="btn btn-sm btn-outline-secondary c360-compact-action" data-hardware-review-dismiss>Confirm review done</button>
                    </form>
                </details>
                @if($claimed)
                    <form method="POST" action="{{ route('dashboard.hardware.review.release', $fulfilmentId) }}" class="d-inline">
                        @csrf
                        <button type="submit" class="btn btn-sm btn-outline-secondary c360-compact-action c360-review-control" data-hardware-review-release>Release</button>
                    </form>
                    <form method="POST" action="{{ route('dashboard.hardware.review.reassign', $fulfilmentId) }}" class="c360-review-followup__reassign">
                        @csrf
                        <label class="c360-review-followup__field">
                            <span class="visually-hidden">Reassign review owner</span>
                            <select name="assignee_id" class="form-select form-select-sm c360-review-agent c360-review-control" aria-label="Agent" required>
                                <option value="">Agent</option>
                                @foreach($assignees as $assignee)
                                    <option value="{{ $assignee['id'] }}">{{ $assignee['name'] }}</option>
                                @endforeach
                            </select>
                        </label>
                        <button type="submit" class="btn btn-sm btn-outline-secondary c360-compact-action c360-review-control" data-hardware-review-reassign>Reassign</button>
                    </form>
                @endif
            @endif
        </div>
    </div>
@endif
