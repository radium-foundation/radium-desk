@extends('layouts.app')

@section('title', 'WhatsApp Q&A Auto-Replies')

@section('content')
    @php
        $rulesForJs = $rules->map(static fn ($rule) => [
            'id' => $rule->id,
            'code' => $rule->code,
            'phase' => $rule->phase,
            'segment' => $rule->segment,
            'category' => $rule->category,
            'trigger_phrases' => $rule->trigger_phrases ?? [],
            'reply_en' => $rule->reply_en,
            'reply_hi' => $rule->reply_hi,
            'after_reply_action' => $rule->after_reply_action,
            'team_notes' => $rule->team_notes,
        ])->values();
        $waAutoReplyUpdateUrlTemplate = str_replace('/0', '/__ID__', route('whatsapp-cloud.auto-replies.update', ['rule' => 0]));
    @endphp

    <div class="container-fluid py-4">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <div>
                <h1 class="h4 mb-1">WhatsApp Q&A Auto-Replies</h1>
                <p class="text-muted small mb-0">Approved rules only — deterministic matching, no AI generation.</p>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <a href="{{ route('whatsapp-cloud.inbox') }}" class="btn btn-outline-secondary btn-sm">Back to Inbox</a>
                <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#addRuleModal">
                    + Add Rule
                </button>
            </div>
        </div>

        @if(session('status'))
            <div class="alert alert-success">{{ session('status') }}</div>
        @endif

        <div class="card mb-3 border-0 shadow-sm">
            <div class="card-body py-2 px-3">
                <div class="d-flex flex-wrap align-items-center gap-2 small">
                    <span class="badge {{ $masterEnabled ? 'text-bg-warning' : 'text-bg-secondary' }}">
                        Master {{ $masterEnabled ? 'LIVE' : 'OFF' }}
                    </span>
                    @if($supervisedKeepNeedsReply)
                        <span class="badge text-bg-info">Supervised Mode</span>
                    @endif
                    <span class="badge {{ $shortLinksEnabled ? 'text-bg-success' : 'text-bg-light text-dark border' }}">
                        Short Links {{ $shortLinksEnabled ? 'ON' : 'OFF' }}
                    </span>
                    <span class="text-muted">|</span>
                    <span><strong>{{ $totalRules }}</strong> rules</span>
                    <span><strong>{{ $approvedRules }}</strong> approved</span>
                    <span><strong>{{ number_format($totalHits) }}</strong> hits</span>
                    <span><strong>{{ $zeroHitRules }}</strong> zero-hit</span>
                    <span class="text-muted ms-auto d-none d-md-inline">
                        <code>META_WHATSAPP_QA_AUTO_REPLY_ENABLED</code>
                    </span>
                </div>
            </div>
        </div>

        <div class="card mb-3">
            <div class="card-header py-2 d-flex align-items-center justify-content-between">
                <strong class="small">Dry-Test</strong>
                <span class="text-muted small">Preview match without sending WhatsApp</span>
            </div>
            <div class="card-body py-3">
                <form id="wa-auto-reply-dry-test" class="row g-2 align-items-end">
                    @csrf
                    <div class="col-lg-4 col-md-6">
                        <label class="form-label small mb-0" for="dry_test_body">Customer message</label>
                        <textarea id="dry_test_body" name="body" class="form-control form-control-sm" rows="2" required placeholder="e.g. driver download link"></textarea>
                    </div>
                    <div class="col-md-2 col-6">
                        <label class="form-label small mb-0" for="dry_test_segment">Segment</label>
                        <select id="dry_test_segment" name="segment" class="form-select form-select-sm">
                            <option value="non_customer">Non-Customer</option>
                            <option value="existing_customer">Existing Customer</option>
                        </select>
                    </div>
                    <div class="col-md-2 col-6">
                        <label class="form-label small mb-0" for="dry_test_type">Message type</label>
                        <select id="dry_test_type" name="message_type" class="form-select form-select-sm">
                            <option value="text">text</option>
                            <option value="image">image</option>
                            <option value="document">document</option>
                        </select>
                    </div>
                    <div class="col-md-2 col-6">
                        <label class="form-label small mb-0" for="dry_test_wa_id">Phone / wa_id</label>
                        <input type="text" id="dry_test_wa_id" name="wa_id" class="form-control form-control-sm" placeholder="919876543210" autocomplete="off">
                    </div>
                    <div class="col-md-1 col-6">
                        <div class="form-check mb-1">
                            <input class="form-check-input" type="checkbox" value="1" id="dry_test_only_approved" name="only_approved" checked>
                            <label class="form-check-label small" for="dry_test_only_approved">Approved</label>
                        </div>
                        <button type="submit" class="btn btn-primary btn-sm w-100">Test</button>
                    </div>
                </form>

                <div id="dry_test_result" class="mt-3 d-none">
                    <div class="d-flex flex-wrap gap-2 mb-2" id="dry_test_badges"></div>
                    <div id="dry_test_bubble_wrap" class="d-none mb-2" style="max-width: 420px;">
                        <div class="rounded-3 px-3 py-2 text-dark" style="background: #d9fdd3; white-space: pre-wrap; word-break: break-word;" id="dry_test_bubble"></div>
                    </div>
                    <details class="small">
                        <summary class="text-muted">Raw JSON</summary>
                        <pre id="dry_test_json" class="small bg-light border rounded p-2 mt-2 mb-0"></pre>
                    </details>
                </div>
            </div>
        </div>

        <ul class="nav nav-tabs mb-3" role="tablist">
            <li class="nav-item" role="presentation">
                <button class="nav-link active" id="tab-rules-btn" data-bs-toggle="tab" data-bs-target="#tab-rules" type="button" role="tab">
                    Rules ({{ $rules->count() }})
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" id="tab-unmatched-btn" data-bs-toggle="tab" data-bs-target="#tab-unmatched" type="button" role="tab">
                    Top Unmatched (7d)
                </button>
            </li>
        </ul>

        <div class="tab-content">
            <div class="tab-pane fade show active" id="tab-rules" role="tabpanel">
                <form method="get" class="card mb-3">
                    <div class="card-body py-2">
                        <div class="row g-2 align-items-end">
                            <div class="col-lg-3 col-md-4">
                                <label class="form-label small mb-0" for="filter_q">Search</label>
                                <input type="search" name="q" id="filter_q" class="form-control form-control-sm" value="{{ $search }}" placeholder="code, triggers, reply…">
                            </div>
                            <div class="col-md-2 col-6">
                                <label class="form-label small mb-0" for="filter_phase">Phase</label>
                                <select name="phase" id="filter_phase" class="form-select form-select-sm">
                                    <option value="">All</option>
                                    <option value="phase_1" @selected($phaseFilter === 'phase_1')>Phase 1</option>
                                    <option value="phase_2" @selected($phaseFilter === 'phase_2')>Phase 2</option>
                                </select>
                            </div>
                            <div class="col-md-2 col-6">
                                <label class="form-label small mb-0" for="filter_segment">Segment</label>
                                <select name="segment" id="filter_segment" class="form-select form-select-sm">
                                    <option value="">All</option>
                                    <option value="non_customer" @selected($segmentFilter === 'non_customer')>Non-Customer</option>
                                    <option value="existing_customer" @selected($segmentFilter === 'existing_customer')>Existing Customer</option>
                                </select>
                            </div>
                            <div class="col-md-2 col-6">
                                <label class="form-label small mb-0" for="filter_approval">Approval</label>
                                <select name="approval" id="filter_approval" class="form-select form-select-sm">
                                    <option value="">All</option>
                                    <option value="approved" @selected($approvalFilter === 'approved')>Approved</option>
                                    <option value="pending" @selected($approvalFilter === 'pending')>Pending</option>
                                </select>
                            </div>
                            <div class="col-md-2 col-6">
                                <label class="form-label small mb-0" for="filter_sort">Sort</label>
                                <select name="sort" id="filter_sort" class="form-select form-select-sm">
                                    <option value="hits_desc" @selected($sort === 'hits_desc')>Hits ↓</option>
                                    <option value="code_asc" @selected($sort === 'code_asc')>Code A–Z</option>
                                    <option value="last_hit_desc" @selected($sort === 'last_hit_desc')>Last hit ↓</option>
                                    <option value="zero_hits_first" @selected($sort === 'zero_hits_first')>Zero hits first</option>
                                </select>
                            </div>
                            <div class="col-md-auto col-12 d-flex gap-2">
                                <button type="submit" class="btn btn-sm btn-primary">Apply</button>
                                <a href="{{ route('whatsapp-cloud.auto-replies.index') }}" class="btn btn-sm btn-outline-secondary">Reset</a>
                            </div>
                        </div>
                    </div>
                </form>

                <div class="table-responsive card">
                    <table class="table table-sm table-hover mb-0 align-middle">
                        <thead class="table-light">
                            <tr>
                                <th>Code</th>
                                <th>Category</th>
                                <th>Triggers</th>
                                <th>After reply</th>
                                <th>Status</th>
                                <th class="text-end">Hits</th>
                                <th class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($rules as $rule)
                                @php
                                    $triggers = $rule->trigger_phrases ?? [];
                                    $triggerCount = count($triggers);
                                    $visibleTriggers = array_slice($triggers, 0, 2);
                                @endphp
                                <tr>
                                    <td class="fw-semibold">{{ $rule->code }}</td>
                                    <td>
                                        <div>{{ $rule->category }}</div>
                                        <span class="badge text-bg-secondary">{{ $rule->phase }}</span>
                                        <span class="badge text-bg-light text-dark border">{{ str_replace('_', ' ', $rule->segment) }}</span>
                                    </td>
                                    <td class="small" style="max-width: 220px;">
                                        <span class="badge text-bg-primary">{{ $triggerCount }}</span>
                                        @foreach($visibleTriggers as $chip)
                                            <span class="badge text-bg-light text-dark border">{{ Str::limit($chip, 24) }}</span>
                                        @endforeach
                                        @if($triggerCount > 2)
                                            <span class="text-muted">+{{ $triggerCount - 2 }} more</span>
                                        @endif
                                    </td>
                                    <td><span class="badge text-bg-light text-dark border">{{ str_replace('_', ' ', $rule->after_reply_action) }}</span></td>
                                    <td>
                                        @if($rule->is_approved)
                                            <span class="badge text-bg-success">Approved</span>
                                        @else
                                            <span class="badge text-bg-warning text-dark">Pending</span>
                                        @endif
                                    </td>
                                    <td class="text-end">
                                        <div class="fw-semibold">{{ number_format($rule->hit_count) }}</div>
                                        <span class="text-muted small">{{ $rule->last_hit_at?->diffForHumans() ?? 'Never' }}</span>
                                    </td>
                                    <td class="text-end text-nowrap">
                                        <button type="button" class="btn btn-outline-primary btn-sm btn-edit-rule" data-rule-id="{{ $rule->id }}">Edit</button>
                                        <form method="post" action="{{ route('whatsapp-cloud.auto-replies.toggle-approval', $rule) }}" class="d-inline">
                                            @csrf
                                            <button type="submit" class="btn btn-outline-secondary btn-sm">
                                                {{ $rule->is_approved ? 'Unapprove' : 'Approve' }}
                                            </button>
                                        </form>
                                        <form method="post" action="{{ route('whatsapp-cloud.auto-replies.destroy', $rule) }}" class="d-inline" onsubmit="return confirm('Delete this rule?');">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-outline-danger btn-sm">Delete</button>
                                        </form>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="7" class="text-center text-muted py-4">No rules match these filters.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="tab-pane fade" id="tab-unmatched" role="tabpanel">
                <div class="table-responsive card">
                    <table class="table table-sm table-hover mb-0">
                        <thead class="table-light">
                            <tr>
                                <th class="text-end" style="width: 80px;">Count</th>
                                <th>Customer message</th>
                                <th class="text-end" style="width: 180px;">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($topUnmatched as $row)
                                <tr>
                                    <td class="text-end fw-semibold">{{ $row['count'] }}</td>
                                    <td>
                                        <div class="small text-muted">{{ $row['phrase'] }}</div>
                                        <div>{{ $row['sample'] }}</div>
                                    </td>
                                    <td class="text-end text-nowrap">
                                        <button type="button" class="btn btn-outline-primary btn-sm btn-unmatched-test" data-body="{{ e($row['sample']) }}">Test</button>
                                        <button type="button" class="btn btn-outline-success btn-sm btn-unmatched-add" data-trigger="{{ e($row['sample']) }}">+ Add Rule</button>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="3" class="text-center text-muted py-4">No unmatched phrases in the last 7 days (or data not available yet).</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="addRuleModal" tabindex="-1" aria-labelledby="addRuleModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <form method="post" action="{{ route('whatsapp-cloud.auto-replies.store') }}">
                    @csrf
                    <div class="modal-header">
                        <h5 class="modal-title" id="addRuleModalLabel">Add auto-reply rule</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="row g-2" id="add-rule-form-fields">
                            @include('whatsapp-cloud.auto-replies._form', ['rule' => null])
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-success">Create rule</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="modal fade" id="editRuleModal" tabindex="-1" aria-labelledby="editRuleModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <form method="post" id="edit-rule-form" action="">
                    @csrf
                    @method('PUT')
                    <div class="modal-header">
                        <h5 class="modal-title" id="editRuleModalLabel">Edit rule</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="row g-2" id="edit-rule-form-fields">
                            @include('whatsapp-cloud.auto-replies._form', ['rule' => null])
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Save changes</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        const waAutoReplyRules = @json($rulesForJs);
        const waAutoReplyUpdateUrlTemplate = @json($waAutoReplyUpdateUrlTemplate);

        function fillRuleForm(prefix, rule) {
            const form = document.getElementById(prefix === 'add' ? 'add-rule-form-fields' : 'edit-rule-form-fields');
            if (!form || !rule) return;

            const set = (name, value) => {
                const el = form.querySelector(`[name="${name}"]`);
                if (el) el.value = value ?? '';
            };

            set('code', rule.code);
            set('phase', rule.phase);
            set('segment', rule.segment);
            set('category', rule.category);
            set('after_reply_action', rule.after_reply_action);
            set('trigger_phrases', (rule.trigger_phrases || []).join('\n'));
            set('reply_en', rule.reply_en);
            set('reply_hi', rule.reply_hi || '');
            set('team_notes', rule.team_notes || '');
        }

        document.querySelectorAll('.btn-edit-rule').forEach((btn) => {
            btn.addEventListener('click', () => {
                const id = btn.getAttribute('data-rule-id');
                const rule = waAutoReplyRules.find((r) => String(r.id) === String(id));
                if (!rule) return;

                fillRuleForm('edit', rule);
                const form = document.getElementById('edit-rule-form');
                form.action = waAutoReplyUpdateUrlTemplate.replace('__ID__', rule.id);

                const modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('editRuleModal'));
                modal.show();
            });
        });

        document.querySelectorAll('.btn-unmatched-add').forEach((btn) => {
            btn.addEventListener('click', () => {
                const trigger = btn.getAttribute('data-trigger') || '';
                fillRuleForm('add', {
                    code: '',
                    phase: 'phase_1',
                    segment: 'non_customer',
                    category: '',
                    after_reply_action: 'wait_for_customer',
                    trigger_phrases: [trigger],
                    reply_en: '',
                    reply_hi: '',
                    team_notes: '',
                });
                const ta = document.querySelector('#add-rule-form-fields [name="trigger_phrases"]');
                if (ta) ta.value = trigger;

                const tabBtn = document.getElementById('tab-rules-btn');
                if (tabBtn) bootstrap.Tab.getOrCreateInstance(tabBtn).show();

                const modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('addRuleModal'));
                modal.show();
            });
        });

        function linkifyDryTestReply(text) {
            const escaped = text
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;');
            return escaped.replace(/(https?:\/\/[^\s<]+)/g, '<a href="$1" target="_blank" rel="noopener noreferrer">$1</a>');
        }

        async function runDryTest(autoSubmit = true) {
            const form = document.getElementById('wa-auto-reply-dry-test');
            if (!form) return;

            if (autoSubmit) {
                const body = form.body.value.trim();
                if (!body) return;
            }

            const resultWrap = document.getElementById('dry_test_result');
            const badgesEl = document.getElementById('dry_test_badges');
            const bubbleWrap = document.getElementById('dry_test_bubble_wrap');
            const bubbleEl = document.getElementById('dry_test_bubble');
            const jsonEl = document.getElementById('dry_test_json');

            const payload = {
                body: form.body.value,
                segment: form.segment.value,
                message_type: form.message_type.value,
                only_approved: form.only_approved.checked ? 1 : 0,
            };
            const waId = form.wa_id?.value?.trim();
            if (waId) payload.wa_id = waId;

            const res = await fetch(@json(route('whatsapp-cloud.auto-replies.test')), {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': form.querySelector('[name=_token]').value,
                    'Accept': 'application/json',
                },
                body: JSON.stringify(payload),
            });
            const data = await res.json();

            resultWrap.classList.remove('d-none');
            jsonEl.textContent = JSON.stringify(data, null, 2);

            const action = data.action || 'none';
            const rule = data.rule;
            badgesEl.innerHTML = `
                <span class="badge text-bg-primary">Action: ${action}</span>
                ${rule ? `<span class="badge text-bg-secondary">Rule: ${rule.code} (${rule.category})</span>` : ''}
                ${data.reason ? `<span class="badge text-bg-light text-dark border">Reason: ${data.reason}</span>` : ''}
                ${data.after_reply_action ? `<span class="badge text-bg-light text-dark border">After: ${String(data.after_reply_action).replaceAll('_', ' ')}</span>` : ''}
            `;

            if (data.reply) {
                bubbleWrap.classList.remove('d-none');
                bubbleEl.innerHTML = linkifyDryTestReply(String(data.reply));
            } else {
                bubbleWrap.classList.add('d-none');
                bubbleEl.textContent = '';
            }

            resultWrap.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }

        document.getElementById('wa-auto-reply-dry-test')?.addEventListener('submit', (e) => {
            e.preventDefault();
            runDryTest();
        });

        document.querySelectorAll('.btn-unmatched-test').forEach((btn) => {
            btn.addEventListener('click', () => {
                const body = btn.getAttribute('data-body') || '';
                const form = document.getElementById('wa-auto-reply-dry-test');
                if (form) form.body.value = body;
                runDryTest();
            });
        });
    </script>
@endsection