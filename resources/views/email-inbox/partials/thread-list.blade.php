<ul class="wa-inbox-thread-list list-unstyled mb-0">
    @forelse($threads as $thread)
        @if(! empty($thread['section_divider']))
            <li class="wa-inbox-thread-section-divider" aria-hidden="true">{{ $thread['section_divider'] }}</li>
        @endif
        @php
            $isActive = $activeThreadId === $thread['thread_id'];
            $dotClass = 'wa-inbox-unread-dot';
            if (! empty($thread['sla_dot_class'])) {
                $dotClass .= ' '.$thread['sla_dot_class'];
            }
            $href = route('email-inbox.index', $inboxQuery(['thread_id' => $thread['thread_id']]));
        @endphp
        <li>
            <a href="{{ $href }}" @class([
                'wa-inbox-thread',
                'wa-inbox-thread-item',
                'wa-inbox-thread--others' => ! empty($thread['is_other_bucket']),
                'is-active' => $isActive,
            ])>
                <div class="wa-inbox-thread-top">
                    <span class="wa-inbox-thread-title">
                        @if(! empty($thread['bulk_promo_kind']))
                            <span class="email-inbox-bulk-badge email-inbox-bulk-badge--{{ $thread['bulk_promo_kind'] }}">
                                {{ $thread['bulk_promo_kind'] === 'update' ? 'Update' : 'Promo' }}
                            </span>
                        @endif
                        @if(in_array(($thread['recipient_role'] ?? ''), ['cc', 'bcc'], true) && filled($thread['recipient_role_label'] ?? null))
                            <span class="email-inbox-role-badge email-inbox-role-badge--{{ $thread['recipient_role'] }}" title="{{ $thread['recipient_role_title'] ?? $thread['recipient_role_label'] }}">{{ $thread['recipient_role_label'] }}</span>
                        @endif
                        {{ $thread['display_title'] }}
                    </span>
                    <span class="wa-inbox-thread-time">{{ $formatInboxTime($thread['sort_at']) }}</span>
                </div>
                @if(filled($thread['display_subtitle'] ?? null))
                    <div class="wa-inbox-thread-desk text-muted small">{{ $thread['display_subtitle'] }}</div>
                @endif
                <div class="wa-inbox-thread-bottom">
                    <span class="wa-inbox-thread-preview">
                        @if(! empty($thread['has_attachments']))<span aria-hidden="true">📎 </span>@endif
                        {{ Str::limit($thread['preview'], 72) }}
                        @if(! empty($thread['is_zeptomail']))
                            <span class="wa-inbox-delivery-status-pill">{{ $thread['zeptomail_status_label'] ?? 'Sent' }}</span>
                        @endif
                    </span>
                    <span class="wa-inbox-thread-status">
                        @if(! empty($thread['needs_reply']))
                            <span class="{{ $dotClass }}" title="{{ $thread['sla_dot_tooltip'] ?? 'Needs reply' }}" aria-hidden="true"></span>
                        @endif
                        @if(empty($thread['is_zeptomail']))
                            <span class="wa-inbox-owner-chip">{{ $thread['owner_initials'] ?? 'UA' }}</span>
                        @endif
                    </span>
                </div>
            </a>
        </li>
    @empty
        <li class="wa-inbox-empty p-3 text-muted small">{{ ($globalSearch ?? false) ? 'No conversations match your search.' : 'No threads in this tab.' }}</li>
    @endforelse
</ul>