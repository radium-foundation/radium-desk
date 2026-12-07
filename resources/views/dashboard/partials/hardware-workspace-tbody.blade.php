@if($rows->isEmpty())
    @unless($suppressEmptyState ?? false)
        <tr data-hardware-empty-state>
            <td colspan="{{ $hardwareColumnCount ?? 8 }}" class="dashboard-cases-empty">
                @if(($search ?? '') !== '')
                    No hardware orders match this search.
                @elseif($isShippedScope)
                    No shipped hardware orders in this view.
                @else
                    No hardware orders in this queue.
                @endif
            </td>
        </tr>
    @endunless
@else
    @foreach($rows as $row)
        @php
            $incidentId = $row->supportOrderId !== null
                ? ($incidentIds[$row->supportOrderId] ?? null)
                : null;
        @endphp
        @include('dashboard.partials.hardware-workspace-row', [
            'row' => $row,
            'incidentId' => $incidentId !== null ? (int) $incidentId : null,
            'operableFulfilmentIds' => $operableFulfilmentIds,
            'canOperateHardware' => $canOperateHardware,
            'showBulkSelection' => $showBulkSelection ?? $canOperateHardware,
            'isShippedScope' => $isShippedScope,
            'isReviewFilter' => $isReviewFilter ?? false,
            'reviewClaims' => $reviewClaims ?? [],
            'canAdministerReview' => $canAdministerReview ?? false,
            'reviewAssignees' => $reviewAssignees ?? [],
        ])
    @endforeach
@endif
