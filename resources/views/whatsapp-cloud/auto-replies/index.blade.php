@extends('layouts.app')

@section('title', 'WhatsApp Q&A Auto-Replies')

@section('content')
    <div class="container-fluid py-4">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <div>
                <h1 class="h4 mb-1">WhatsApp Q&A Auto-Replies</h1>
                <p class="text-muted small mb-0">Approved rules only — deterministic matching, no AI generation.</p>
            </div>
            <a href="{{ route('whatsapp-cloud.inbox') }}" class="btn btn-outline-secondary btn-sm">Back to Inbox</a>
        </div>

        @if(session('status'))
            <div class="alert alert-success">{{ session('status') }}</div>
        @endif

        <div class="alert {{ $masterEnabled ? 'alert-warning' : 'alert-secondary' }} d-flex flex-wrap align-items-center gap-2">
            <strong>MASTER SWITCH:</strong>
            <span>{{ $masterEnabled ? 'LIVE' : 'OFF (DARK)' }}</span>
            @if($supervisedKeepNeedsReply)
                <span class="badge text-bg-info">3-Day Supervised Mode (Keep in Needs Reply)</span>
            @endif
            <span class="text-muted small ms-auto">Set <code>META_WHATSAPP_QA_AUTO_REPLY_ENABLED</code> in environment.</span>
        </div>

        <div class="card mb-4">
            <div class="card-header">
                <strong>Dry-Test</strong> <span class="text-muted small">— preview match without sending WhatsApp</span>
            </div>
            <div class="card-body">
                <form id="wa-auto-reply-dry-test" class="row g-2 align-items-end">
                    @csrf
                    <div class="col-md-5">
                        <label class="form-label small" for="dry_test_body">Customer message</label>
                        <textarea id="dry_test_body" name="body" class="form-control" rows="2" required placeholder="e.g. driver download link"></textarea>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small" for="dry_test_segment">Segment</label>
                        <select id="dry_test_segment" name="segment" class="form-select">
                            <option value="non_customer">Non-Customer</option>
                            <option value="existing_customer">Existing Customer</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small" for="dry_test_type">Message type</label>
                        <select id="dry_test_type" name="message_type" class="form-select">
                            <option value="text">text</option>
                            <option value="image">image</option>
                            <option value="document">document</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" value="1" id="dry_test_only_approved" name="only_approved" checked>
                            <label class="form-check-label small" for="dry_test_only_approved">Approved only</label>
                        </div>
                    </div>
                    <div class="col-md-1">
                        <button type="submit" class="btn btn-primary w-100">Test</button>
                    </div>
                </form>
                <pre id="dry_test_result" class="small bg-light border rounded p-2 mt-3 mb-0 d-none"></pre>
            </div>
        </div>

        <div class="d-flex flex-wrap gap-2 mb-3">
            <form method="get" class="d-flex flex-wrap gap-2 align-items-center">
                <select name="phase" class="form-select form-select-sm" style="width:auto">
                    <option value="">All phases</option>
                    <option value="phase_1" @selected($phaseFilter === 'phase_1')>Phase 1</option>
                    <option value="phase_2" @selected($phaseFilter === 'phase_2')>Phase 2</option>
                </select>
                <select name="approval" class="form-select form-select-sm" style="width:auto">
                    <option value="">All approval</option>
                    <option value="approved" @selected($approvalFilter === 'approved')>Approved</option>
                    <option value="pending" @selected($approvalFilter === 'pending')>Pending</option>
                </select>
                <button type="submit" class="btn btn-sm btn-outline-secondary">Filter</button>
            </form>
        </div>

        <div class="card mb-4">
            <div class="card-header">Add rule</div>
            <div class="card-body">
                <form method="post" action="{{ route('whatsapp-cloud.auto-replies.store') }}" class="row g-2">
                    @csrf
                    @include('whatsapp-cloud.auto-replies._form', ['rule' => null])
                    <div class="col-12">
                        <button type="submit" class="btn btn-success">Create rule</button>
                    </div>
                </form>
            </div>
        </div>

        @foreach($rules as $rule)
            <div class="card mb-3">
                <div class="card-header d-flex flex-wrap align-items-center gap-2">
                    <strong>{{ $rule->code }}</strong>
                    <span class="badge text-bg-secondary">{{ $rule->phase }}</span>
                    <span class="badge text-bg-light text-dark">{{ str_replace('_', ' ', $rule->segment) }}</span>
                    @if($rule->is_approved)
                        <span class="badge text-bg-success">Approved</span>
                    @else
                        <span class="badge text-bg-warning">Pending</span>
                    @endif
                    <span class="text-muted small ms-auto">Hits: {{ $rule->hit_count }}</span>
                </div>
                <div class="card-body">
                    <form method="post" action="{{ route('whatsapp-cloud.auto-replies.update', $rule) }}" class="row g-2">
                        @csrf
                        @method('PUT')
                        @include('whatsapp-cloud.auto-replies._form', ['rule' => $rule])
                        <div class="col-12 d-flex flex-wrap gap-2">
                            <button type="submit" class="btn btn-primary btn-sm">Save</button>
                        </div>
                    </form>
                    <div class="d-flex flex-wrap gap-2 mt-2">
                        <form method="post" action="{{ route('whatsapp-cloud.auto-replies.toggle-approval', $rule) }}">
                            @csrf
                            <button type="submit" class="btn btn-sm btn-outline-primary">
                                {{ $rule->is_approved ? 'Unapprove' : 'Approve' }}
                            </button>
                        </form>
                        <form method="post" action="{{ route('whatsapp-cloud.auto-replies.destroy', $rule) }}" onsubmit="return confirm('Delete this rule?');">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>
                        </form>
                    </div>
                </div>
            </div>
        @endforeach
    </div>

    <script>
        document.getElementById('wa-auto-reply-dry-test')?.addEventListener('submit', async function (e) {
            e.preventDefault();
            const form = e.target;
            const resultEl = document.getElementById('dry_test_result');
            const payload = {
                body: form.body.value,
                segment: form.segment.value,
                message_type: form.message_type.value,
                only_approved: form.only_approved.checked ? 1 : 0,
            };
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
            resultEl.classList.remove('d-none');
            resultEl.textContent = JSON.stringify(data, null, 2);
        });
    </script>
@endsection