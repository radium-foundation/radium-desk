@extends('layouts.app')

@section('title', 'WhatsApp Inbox')

@section('content')
    @php
        $withinWindow = (bool) ($activeThread['within_24h_window'] ?? false);
        $contactName = $activeThread['contact_name'] ?? null;
        $customerPhone = $activeThread['customer_phone'] ?? null;
        $incidentId = $activeThread['incident_id'] ?? null;
        $activeCaseOwnerUserId = $activeThread['case_owner_user_id'] ?? null;
        $activeCaseOwnerName = $activeThread['case_owner_name'] ?? null;
        $crossChannelMarkers = is_array($activeThread) ? ($activeThread['cross_channel_markers'] ?? []) : [];
        $customer360Reference = $activeThread['order_id'] ?? ($activeThread['template_context']['order_id'] ?? null);
        $windowExpiresAt = $activeThread['window_expires_at'] ?? null;
        $findOrderUrl = $activeThread['find_order_url'] ?? null;
        $isSpamThread = (bool) ($activeThread['is_spam'] ?? false);
        $formatInboxDisplayPhone = static function (?string $waId, ?string $customerPhone): string {
            $waDigits = preg_replace('/\D+/', '', (string) ($waId ?? ''));
            $localDigits = preg_replace('/\D+/', '', (string) ($customerPhone ?? ''));
            if (strlen($localDigits) === 10) {
                return '+91 '.substr($localDigits, 0, 5).' '.substr($localDigits, 5);
            }
            if (strlen($waDigits) === 12 && str_starts_with($waDigits, '91')) {
                $indianLocal = substr($waDigits, 2);
                if (strlen($indianLocal) === 10) {
                    return '+91 '.substr($indianLocal, 0, 5).' '.substr($indianLocal, 5);
                }
            }
            if ($waDigits !== '') {
                return '+'.$waDigits;
            }

            return '';
        };
        $displayPhone = ($activeWaId ?? null) ? $formatInboxDisplayPhone($activeWaId, $customerPhone) : '';
        $ownerFilter = $ownerFilter ?? 'all';
        $ownerFirstName = static function (array $ownerOption): string {
            return (string) ($ownerOption['first_name'] ?? Str::before(trim((string) ($ownerOption['name'] ?? '')), ' '));
        };
        $inboxQuery = static function (array $extra = []) use ($search, $tab, $needsReply, $activeWaId, $ownerFilter): array {
            $effectiveTab = (string) ($extra['tab'] ?? $tab);
            $params = array_merge([
                'q' => $search !== '' ? $search : null,
                'tab' => $effectiveTab,
                'owner' => $ownerFilter !== 'all' ? $ownerFilter : null,
                'wa_id' => $activeWaId,
            ], $extra);

            if (! array_key_exists('needs_reply', $params)) {
                if ($needsReply && ! in_array($effectiveTab, ['auto', 'spam'], true)) {
                    $params['needs_reply'] = '1';
                } elseif (! $needsReply && in_array($effectiveTab, ['customers', 'unknown'], true)) {
                    $params['needs_reply'] = '0';
                }
            }

            return array_filter($params, static fn (mixed $value): bool => $value !== null && $value !== '');
        };
        $matchedOwner = ctype_digit((string) $ownerFilter)
            ? collect($assignableOwners ?? [])->firstWhere('id', (int) $ownerFilter)
            : null;
        $ownerFilterLabel = match ($ownerFilter) {
            'mine' => 'Mine',
            'unassigned' => 'Unassigned',
            default => $matchedOwner ? $ownerFirstName($matchedOwner) : 'All',
        };
        $ownerFilterTitle = match ($ownerFilter) {
            'mine' => 'Assigned to me',
            'unassigned' => 'Unassigned',
            default => $matchedOwner ? (string) ($matchedOwner['name'] ?? 'Agent') : 'All agents',
        };
        $searchExpanded = $search !== '';
        $globalSearch = (bool) ($globalSearch ?? ($search !== ''));
    @endphp

    <div class="wa-inbox-page"
         id="whatsapp-inbox-page"
         data-customer-360-url="{{ url('dashboard/service-cases') }}">
        <div class="wa-inbox-shell">
            <aside class="wa-inbox-threads" aria-label="WhatsApp threads">
                <nav class="wa-inbox-tabs" aria-label="Thread categories">
                    @foreach(['customers', 'unknown', 'auto', 'spam'] as $tabKey)
                        @php
                            $tabHrefParams = $inboxQuery(['tab' => $tabKey, 'wa_id' => null]);
                            if (in_array($tabKey, ['auto', 'spam'], true)) {
                                unset($tabHrefParams['needs_reply']);
                            } else {
                                $tabHrefParams['needs_reply'] = '1';
                            }
                        @endphp
                        <a href="{{ route('whatsapp-cloud.inbox', $tabHrefParams) }}"
                           @class(['wa-inbox-tab', 'wa-inbox-tab--icon', 'is-active' => $tab === $tabKey])
                           title="{{ match ($tabKey) {
                               'customers' => 'Customers',
                               'unknown' => 'Others',
                               'auto' => 'Auto',
                               default => 'Spam',
                           } }}"
                           aria-label="{{ match ($tabKey) {
                               'customers' => 'Customers',
                               'unknown' => 'Others',
                               'auto' => 'Auto',
                               default => 'Spam',
                           } }}">
                            @if($tabKey === 'customers')
                                <i class="bi bi-person-check" aria-hidden="true"></i>
                            @elseif($tabKey === 'unknown')
                                <i class="bi bi-people" aria-hidden="true"></i>
                            @elseif($tabKey === 'auto')
                                <svg class="wa-inbox-tab-auto-svg" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                                    <path d="M11.6 3.4a5 5 0 0 1 .9 2.7"/>
                                    <path d="M12.5 6.1 14 5.6"/>
                                    <path d="M12.5 6.1l-.4 1.5"/>
                                    <path d="M4.4 12.6a5 5 0 0 1-.9-2.7"/>
                                    <path d="M3.5 9.9 2 10.4"/>
                                    <path d="M3.5 9.9l.4-1.5"/>
                                    <circle cx="8" cy="8" r="2.1"/>
                                    <path d="M8 4.9v.65M8 10.45v.65M4.9 8h.65M10.45 8h.65M5.75 5.75l.46.46M9.79 9.79l.46.46M5.75 10.25l.46-.46M9.79 6.21l.46-.46"/>
                                </svg>
                            @else
                                <i class="bi bi-slash-circle" aria-hidden="true"></i>
                            @endif
                        </a>
                    @endforeach
                </nav>
                <div class="wa-inbox-filter-row wa-inbox-filter-row--compact" id="waInboxFilterRow">
                    <button type="button"
                            class="wa-inbox-filter-icon-btn {{ $searchExpanded ? 'is-active' : '' }}"
                            id="waInboxSearchToggle"
                            aria-expanded="{{ $searchExpanded ? 'true' : 'false' }}"
                            aria-controls="waInboxSearchPanel"
                            title="Search">🔍</button>
                    <a href="{{ route('whatsapp-cloud.inbox', $inboxQuery($globalSearch
                            ? ['needs_reply' => '1', 'tab' => 'customers', 'wa_id' => $activeWaId, 'q' => null]
                            : ['needs_reply' => $needsReply ? '0' : '1', 'tab' => 'customers', 'wa_id' => $activeWaId, 'q' => null])) }}"
                       @class(['wa-inbox-needs-reply', 'is-active' => $needsReply && ! $globalSearch])>
                        Needs Reply
                        @if($needsReply && (int) ($needsReplyCount ?? 0) > 0)
                            <sup class="wa-inbox-needs-reply-count" aria-label="{{ (int) $needsReplyCount }} need reply">{{ (int) $needsReplyCount }}</sup>
                        @endif
                    </a>
                    <div class="wa-inbox-owner-filter dropdown">
                        <button class="wa-inbox-owner-pill wa-inbox-owner-pill--compact dropdown-toggle"
                                type="button"
                                data-bs-toggle="dropdown"
                                aria-expanded="false"
                                title="{{ $ownerFilterTitle }}">
                            Owner: {{ $ownerFilterLabel }}
                        </button>
                        <ul class="dropdown-menu dropdown-menu-sm">
                            <li><a class="dropdown-item {{ $ownerFilter === 'all' ? 'active' : '' }}" href="{{ route('whatsapp-cloud.inbox', $inboxQuery(['owner' => null, 'wa_id' => $activeWaId])) }}">All</a></li>
                            <li><a class="dropdown-item {{ $ownerFilter === 'mine' ? 'active' : '' }}" href="{{ route('whatsapp-cloud.inbox', $inboxQuery(['owner' => 'mine', 'wa_id' => $activeWaId])) }}">Assigned to me</a></li>
                            <li><a class="dropdown-item {{ $ownerFilter === 'unassigned' ? 'active' : '' }}" href="{{ route('whatsapp-cloud.inbox', $inboxQuery(['owner' => 'unassigned', 'wa_id' => $activeWaId])) }}">Unassigned</a></li>
                            @foreach($assignableOwners ?? [] as $ownerOption)
                                <li>
                                    <a class="dropdown-item {{ (string) $ownerFilter === (string) $ownerOption['id'] ? 'active' : '' }}"
                                       href="{{ route('whatsapp-cloud.inbox', $inboxQuery(['owner' => (string) $ownerOption['id'], 'wa_id' => $activeWaId])) }}"
                                       title="{{ $ownerOption['name'] }}">
                                        {{ $ownerFirstName($ownerOption) }}
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                </div>
                <form method="get"
                      action="{{ route('whatsapp-cloud.inbox') }}"
                      class="wa-inbox-search-panel mb-0 {{ $searchExpanded ? '' : 'is-collapsed' }}"
                      id="waInboxSearchPanel">
                    <input type="hidden" name="tab" value="{{ $tab }}">
                    @if($needsReply)
                        <input type="hidden" name="needs_reply" value="1">
                    @elseif(in_array($tab, ['customers', 'unknown'], true))
                        <input type="hidden" name="needs_reply" value="0">
                    @endif
                    @if($ownerFilter !== 'all')
                        <input type="hidden" name="owner" value="{{ $ownerFilter }}">
                    @endif
                    @if($activeWaId)
                        <input type="hidden" name="wa_id" value="{{ $activeWaId }}">
                    @endif
                    <div class="wa-inbox-search-wrap">
                        <input type="search"
                               name="q"
                               id="waInboxSearchInput"
                               value="{{ $search }}"
                               class="form-control form-control-sm"
                               placeholder="Search phone or name…"
                               autocomplete="off">
                        <button type="button"
                                class="wa-inbox-search-clear {{ $search !== '' ? '' : 'd-none' }}"
                                id="waInboxSearchClear"
                                aria-label="Clear search"
                                title="Clear search">×</button>
                    </div>
                </form>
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
                                    <span class="wa-inbox-thread-preview">{{ Str::limit($thread['preview'], 72) }}</span>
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
                        <li class="wa-inbox-empty p-3 text-muted small">{{ $globalSearch ? 'No conversations match your search.' : 'No conversations in this tab.' }}</li>
                    @endforelse
                </ul>
            </aside>

            @include('whatsapp-cloud.partials.thread-pane')
@endsection