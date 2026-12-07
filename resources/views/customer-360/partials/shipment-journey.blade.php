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
@endphp

@if($steps !== [])
    <div class="c360-shipment-milestones-wrap" data-c360-shipment-journey>
        <ol class="c360-shipment-milestones">
            @foreach($steps as $step)
                <li class="c360-shipment-milestones__step c360-shipment-milestones__step--{{ $step['state'] ?? 'upcoming' }}"
                    data-c360-shipment-step="{{ $step['key'] ?? '' }}"
                    data-c360-shipment-state="{{ $step['state'] ?? 'upcoming' }}">
                    <span class="c360-shipment-milestones__label">{{ $step['label'] ?? '' }}</span>
                    <span class="c360-shipment-milestones__detail" title="{{ $step['detail'] ?? '' }}">
                        {{ $step['detail'] ?? '' }}
                        @if(($step['key'] ?? '') === 'shipped' && filled($step['tracking_url'] ?? null))
                            <a class="c360-shipment-milestones__track"
                               href="{{ $step['tracking_url'] }}"
                               target="_blank"
                               rel="noopener noreferrer">Track</a>
                        @endif
                    </span>
                </li>
            @endforeach
        </ol>
    </div>
@endif

@if($steps !== [] || filled($fulfilmentId))
    <div class="c360-review-followup" data-c360-review-followup>
        <div class="c360-review-followup__owner">
            <span class="badge rounded-pill text-bg-light border fw-normal" data-c360-review-owner>Review Owner: {{ $reviewOwner }}</span>
            @if($canClaim)
                <form method="POST" action="{{ route('dashboard.hardware.review.claim', $fulfilmentId) }}" class="d-inline">
                    @csrf
                    <button type="submit" class="btn btn-sm btn-primary dashboard-btn-compact" data-hardware-review-claim>Claim</button>
                </form>
            @endif
        </div>
        @if($canAdminister)
            <div class="c360-review-followup__admin">
                <details class="c360-review-followup__confirm" data-c360-review-done>
                    <summary class="btn btn-sm btn-outline-danger dashboard-btn-compact">Mark Review Done</summary>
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
                        <button type="submit" class="btn btn-sm btn-danger dashboard-btn-compact" data-hardware-review-dismiss>Confirm review done</button>
                    </form>
                </details>
                @if($claimed)
                    <form method="POST" action="{{ route('dashboard.hardware.review.release', $fulfilmentId) }}" class="d-inline">
                        @csrf
                        <button type="submit" class="btn btn-sm btn-outline-secondary dashboard-btn-compact" data-hardware-review-release>Release</button>
                    </form>
                    <form method="POST" action="{{ route('dashboard.hardware.review.reassign', $fulfilmentId) }}" class="c360-review-followup__reassign">
                        @csrf
                        <label class="c360-review-followup__field">
                            <span class="visually-hidden">Reassign review owner</span>
                            <select name="assignee_id" class="form-select form-select-sm" required>
                                <option value="">Agent</option>
                                @foreach($assignees as $assignee)
                                    <option value="{{ $assignee['id'] }}">{{ $assignee['name'] }}</option>
                                @endforeach
                            </select>
                        </label>
                        <button type="submit" class="btn btn-sm btn-outline-secondary dashboard-btn-compact" data-hardware-review-reassign>Reassign</button>
                    </form>
                @endif
            </div>
        @endif
    </div>
@endif
