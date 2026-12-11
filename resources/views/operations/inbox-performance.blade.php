@extends('layouts.app')

@section('title', 'Inbox Performance')

@section('content')
    <div class="mb-4 d-flex flex-wrap align-items-start justify-content-between gap-3">
        <div>
            <h1 class="h3 mb-1">Inbox Performance</h1>
            <p class="text-muted mb-0 small">Working-hours SLA scorecard for WhatsApp and Email support agents.</p>
        </div>
        <a href="{{ route('admin.operations.index') }}" class="btn btn-sm btn-outline-secondary">Operations hub</a>
    </div>

    <form method="get" class="card border-0 shadow-sm mb-4">
        <div class="card-body d-flex flex-wrap gap-3 align-items-end">
            <div>
                <label for="inboxPerfRange" class="form-label small mb-1">Date range</label>
                <select id="inboxPerfRange" name="range" class="form-select form-select-sm">
                    @foreach($allowedRanges as $option)
                        <option value="{{ $option }}" @selected($range === $option)>{{ match ($option) {
                            'yesterday' => 'Yesterday',
                            '7d' => 'Last 7 days',
                            '30d' => 'Last 30 days',
                            default => 'Today',
                        } }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="inboxPerfChannel" class="form-label small mb-1">Channel</label>
                <select id="inboxPerfChannel" name="channel" class="form-select form-select-sm">
                    @foreach($allowedChannels as $option)
                        <option value="{{ $option }}" @selected($channel === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
            </div>
            <button type="submit" class="btn btn-sm btn-primary">Apply</button>
        </div>
        @if (! empty($report['window_label']))
            <div class="card-footer py-2 px-3 text-muted small border-top-0 pt-0">
                Active window (IST): {{ $report['window_label'] }}
            </div>
        @endif
    </form>

    @php
        $kpis = $report['kpis'] ?? [];
    @endphp

    <div class="row g-3 mb-4">
        <div class="col-md-3">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <div class="text-muted small">Team Median FRT</div>
                    <div class="fw-semibold">WA {{ $kpis['team_median_frt_whatsapp'] ?? '—' }} · Email {{ $kpis['team_median_frt_email'] ?? '—' }}</div>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <div class="text-muted small">Team SLA Met %</div>
                    <div class="fw-semibold fs-5">{{ isset($kpis['team_sla_met_pct']) ? number_format((float) $kpis['team_sla_met_pct'], 1).'%' : '—' }}</div>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <div class="text-muted small">Total Cleared (Replied + Archived)</div>
                    <div class="fw-semibold fs-5">{{ number_format((int) ($kpis['total_cleared'] ?? 0)) }}</div>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <div class="text-muted small">Live Open Red Dots</div>
                    <div class="fw-semibold fs-5">
                        {{ number_format((int) ($kpis['live_red_dots'] ?? 0)) }}
                        <span class="text-muted small">· UA {{ number_format((int) ($kpis['live_unassigned_red'] ?? 0)) }}</span>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="card border-0 shadow-sm">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-sm mb-0 align-middle">
                    <thead>
                        <tr>
                            <th scope="col">Agent</th>
                            <th scope="col" class="text-end">Replied</th>
                            <th scope="col" class="text-end">Msgs Sent</th>
                            <th scope="col" class="text-end">Archived</th>
                            <th scope="col" class="text-end">Median FRT</th>
                            <th scope="col" class="text-end">SLA Met %</th>
                            <th scope="col" class="text-end">Open / Red Dots</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($report['agents'] ?? [] as $agent)
                            <tr>
                                <td class="fw-semibold">
                                    {{ $agent['agent_name'] }}
                                    @if ((int) ($agent['off_hours_count'] ?? 0) > 0)
                                        <div class="text-muted small fw-normal">🌙 {{ (int) $agent['off_hours_count'] }} off-hrs</div>
                                    @endif
                                </td>
                                <td class="text-end">
                                    {{ number_format((int) $agent['replied']) }}
                                    @if ($channel === 'all')
                                        @php
                                            $waReplied = (int) ($agent['whatsapp']['replied'] ?? 0);
                                            $mailReplied = (int) ($agent['email']['replied'] ?? 0);
                                        @endphp
                                        @if ($waReplied > 0 || $mailReplied > 0)
                                            <div class="text-muted small">
                                                @if ($waReplied > 0)
                                                    WA {{ $waReplied }}@if ($mailReplied > 0) · @endif
                                                @endif
                                                @if ($mailReplied > 0)
                                                    Mail {{ $mailReplied }}
                                                @endif
                                            </div>
                                        @endif
                                    @endif
                                </td>
                                <td class="text-end">{{ number_format((int) $agent['messages_sent']) }}</td>
                                <td @class(['text-end', 'text-warning' => ! empty($agent['archive_abuse']), 'fw-semibold' => ! empty($agent['archive_abuse'])])>
                                    {{ number_format((int) $agent['archived']) }}
                                    <span class="text-muted small">({{ number_format((float) $agent['archived_pct'], 1) }}%)</span>
                                    @if ((int) ($agent['reopened_count'] ?? 0) > 0)
                                        <div @class([
                                            'small',
                                            'text-warning' => ! empty($agent['reopen_alert']),
                                            'text-danger' => ! empty($agent['reopen_alert']),
                                            'text-muted' => empty($agent['reopen_alert']),
                                        ])>
                                            {{ (int) $agent['reopened_count'] }} returned · med {{ $agent['median_reopen_label'] }}
                                        </div>
                                    @endif
                                </td>
                                <td class="text-end">
                                    @if ($channel === 'all')
                                        @php
                                            $waFrt = $agent['whatsapp']['median_frt_label'] ?? '—';
                                            $mailFrt = $agent['email']['median_frt_label'] ?? '—';
                                        @endphp
                                        <div>WA {{ $waFrt }}</div>
                                        <div class="text-muted small">Mail {{ $mailFrt }}</div>
                                    @else
                                        {{ $agent['median_frt_label'] }}
                                    @endif
                                </td>
                                <td class="text-end">{{ isset($agent['sla_met_pct']) ? number_format((float) $agent['sla_met_pct'], 1).'%' : '—' }}</td>
                                <td class="text-end">
                                    @php
                                        $liveUrl = $channel === 'email' ? $agent['email_inbox_url'] : $agent['whatsapp_inbox_url'];
                                    @endphp
                                    <a href="{{ $liveUrl }}" title="Needs-reply queue for this agent">{{ (int) $agent['live_open'] }} / {{ (int) $agent['live_red_dots'] }}</a>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="text-muted small p-3">No active support agents found.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
@endsection