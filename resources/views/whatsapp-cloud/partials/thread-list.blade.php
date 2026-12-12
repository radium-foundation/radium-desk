<ul class="wa-inbox-thread-list list-unstyled mb-0">
    @forelse($threads as $thread)
        @if(! empty($thread['section_divider']))
            <li class="wa-inbox-thread-section-divider" aria-hidden="true">{{ $thread['section_divider'] }}</li>
        @endif
        @php
            $isActive = $activeWaId === $thread['wa_id'];
            $threadTitle = $thread['display_title'] ?? ($thread['contact_name'] ?? ('+'.$thread['wa_id']));
            $threadSubtitle = $thread['display_subtitle'] ?? null;
            $caseOwnerTitle = filled($thread['case_owner_name'] ?? null)
                ? 'Case owner '.$thread['case_owner_name']
                : null;
            $threadHref = route('whatsapp-cloud.inbox', $inboxQuery([
                'wa_id' => $thread['wa_id'],
            ]));
            $ownerInitials = filled($thread['case_owner_initials'] ?? null)
                ? $thread['case_owner_initials']
                : 'UA';
            $dotClass = 'wa-inbox-unread-dot';
            if (! empty($thread['sla_dot_class'])) {
                $dotClass .= ' '.$thread['sla_dot_class'];
            }
        @endphp
        <li>
            <a href="{{ $threadHref }}"
               @class([
                   'wa-inbox-thread',
                   'wa-inbox-thread-item',
                   'wa-inbox-thread--others' => ! empty($thread['is_other_bucket']),
                   'is-active' => $isActive,
               ])>
                <div class="wa-inbox-thread-top">
                    <span class="wa-inbox-thread-title" @if($caseOwnerTitle) title="{{ $caseOwnerTitle }}" @endif>{{ $threadTitle }}</span>
                    <span class="wa-inbox-thread-time">{{ $formatInboxTime($thread['created_at']) }}</span>
                </div>
                @if(filled($threadSubtitle))
                    <div class="wa-inbox-thread-desk text-muted small">{{ $threadSubtitle }}</div>
                @endif
                <div class="wa-inbox-thread-bottom">
                    <span @class(['wa-inbox-thread-preview', 'wa-inbox-thread-preview--muted' => ! empty($thread['preview_muted'])])>{{ Str::limit($thread['preview'], 72) }}</span>
                    <span class="wa-inbox-thread-status">
                        @if(! empty($thread['needs_reply']))
                            <span class="{{ $dotClass }}"
                                  @if(filled($thread['sla_dot_tooltip'] ?? null)) title="{{ $thread['sla_dot_tooltip'] }}" @else title="Needs reply" @endif
                                  aria-hidden="true"></span>
                        @endif
                        <span class="wa-inbox-owner-chip" title="Owner: {{ filled($thread['case_owner_name'] ?? null) ? $thread['case_owner_name'] : 'Unassigned' }}">{{ $ownerInitials }}</span>
                    </span>
                </div>
            </a>
        </li>
    @empty
        <li class="wa-inbox-empty p-3 text-muted small">{{ ($globalSearch ?? false) ? 'No conversations match your search.' : 'No conversations in this tab.' }}</li>
    @endforelse
</ul>