<form method="POST"
      action="{{ route('inventory.hardware-fulfilments.return-serials.store', $fulfilmentId) }}"
      id="{{ $formId }}"
      @class(['modal-body' => $inModal ?? false])>
    @csrf
    <p class="small text-muted mb-3">
        Issued GST invoices and finance journals stay unchanged. Choose what happens to each allocated serial.
    </p>
    <div class="table-responsive mb-3">
        <table class="table table-sm align-middle mb-0">
            <thead>
                <tr>
                    <th>Serial</th>
                    <th>Disposition</th>
                </tr>
            </thead>
            <tbody>
                @foreach($serialRows as $row)
                    @php
                        $number = trim((string) ($row->serial_number ?: $row->inventorySerial?->serial_number));
                    @endphp
                    <tr>
                        <td class="fw-semibold">{{ $number !== '' ? $number : 'Serial #'.$row->id }}</td>
                        <td>
                            <label class="visually-hidden" for="receive-return-disposition-{{ $row->id }}">Disposition for {{ $number !== '' ? $number : 'serial '.$row->id }}</label>
                            <select class="form-select form-select-sm"
                                    id="receive-return-disposition-{{ $row->id }}"
                                    name="releases[{{ $row->id }}]"
                                    required>
                                <option value="" @selected(old('releases.'.$row->id, '') === '')>Select disposition</option>
                                @foreach($dispositions as $disposition)
                                    <option value="{{ $disposition->value }}" @selected(old('releases.'.$row->id) === $disposition->value)>
                                        {{ $disposition->label() }}
                                    </option>
                                @endforeach
                            </select>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <div class="mb-3">
        <label class="form-label" for="{{ $formId }}-reason">Reason / note</label>
        <textarea class="form-control"
                  id="{{ $formId }}-reason"
                  name="reason"
                  rows="2"
                  maxlength="2000"
                  placeholder="Optional note for the audit trail">{{ old('reason') }}</textarea>
    </div>
    <div class="form-check mb-3">
        <input class="form-check-input"
               type="checkbox"
               value="1"
               id="{{ $formId }}-confirm"
               name="confirm_release"
               required>
        <label class="form-check-label" for="{{ $formId }}-confirm">
            I confirm this return or write-off. This does not change the issued GST invoice.
        </label>
    </div>
    @if($inModal ?? false)
        </form>
        <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
            <button type="submit" class="btn btn-primary" form="{{ $formId }}">Release serial</button>
        </div>
    @else
        <div class="d-flex justify-content-end">
            <button type="submit" class="btn btn-sm btn-primary">Release serial</button>
        </div>
        </form>
    @endif
