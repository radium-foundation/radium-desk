@php
    $triggerText = old('trigger_phrases', $rule ? implode("\n", $rule->trigger_phrases ?? []) : '');
@endphp
<div class="col-md-2">
    <label class="form-label small">Code</label>
    <input type="text" name="code" class="form-control form-control-sm" required maxlength="32"
           value="{{ old('code', $rule->code ?? '') }}">
</div>
<div class="col-md-2">
    <label class="form-label small">Phase</label>
    <select name="phase" class="form-select form-select-sm" required>
        @foreach(['phase_1', 'phase_2'] as $phase)
            <option value="{{ $phase }}" @selected(old('phase', $rule->phase ?? 'phase_1') === $phase)>{{ $phase }}</option>
        @endforeach
    </select>
</div>
<div class="col-md-2">
    <label class="form-label small">Segment</label>
    <select name="segment" class="form-select form-select-sm" required>
        @foreach(['non_customer', 'existing_customer'] as $segment)
            <option value="{{ $segment }}" @selected(old('segment', $rule->segment ?? 'non_customer') === $segment)>{{ str_replace('_', ' ', $segment) }}</option>
        @endforeach
    </select>
</div>
<div class="col-md-3">
    <label class="form-label small">Category</label>
    <input type="text" name="category" class="form-control form-control-sm" required maxlength="120"
           value="{{ old('category', $rule->category ?? '') }}">
</div>
<div class="col-md-3">
    <label class="form-label small">After reply</label>
    <select name="after_reply_action" class="form-select form-select-sm" required>
        @foreach($afterReplyActions as $action)
            <option value="{{ $action }}" @selected(old('after_reply_action', $rule->after_reply_action ?? 'wait_for_customer') === $action)>{{ str_replace('_', ' ', $action) }}</option>
        @endforeach
    </select>
</div>
<div class="col-12">
    <label class="form-label small">Trigger phrases (comma or newline)</label>
    <textarea name="trigger_phrases" class="form-control form-control-sm" rows="2" required>{{ $triggerText }}</textarea>
</div>
<div class="col-md-6">
    <label class="form-label small">Reply (English)</label>
    <textarea name="reply_en" class="form-control form-control-sm" rows="3" required>{{ old('reply_en', $rule->reply_en ?? '') }}</textarea>
</div>
<div class="col-md-6">
    <label class="form-label small">Reply (Hindi, optional)</label>
    <textarea name="reply_hi" class="form-control form-control-sm" rows="3">{{ old('reply_hi', $rule->reply_hi ?? '') }}</textarea>
</div>
<div class="col-12">
    <label class="form-label small">Team notes</label>
    <textarea name="team_notes" class="form-control form-control-sm" rows="2">{{ old('team_notes', $rule->team_notes ?? '') }}</textarea>
</div>