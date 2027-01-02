@php
    $iraRead = is_array($msg['media_auto_read'] ?? null) ? $msg['media_auto_read'] : null;
@endphp
@if($iraRead !== null)
    <div class="wa-inbox-ira-read" data-wa-ira-read>
        <div class="wa-inbox-ira-read__head">
            <span class="wa-inbox-ira-read__badge">Ira Read</span>
        </div>
        @if(filled($iraRead['summary'] ?? null))
            <p class="wa-inbox-ira-read__summary">{{ $iraRead['summary'] }}</p>
        @endif
        @php
            $orderCodes = is_array($iraRead['order_codes'] ?? null) ? $iraRead['order_codes'] : [];
            $serialNumbers = is_array($iraRead['serial_numbers'] ?? null) ? $iraRead['serial_numbers'] : [];
            $resolved = $iraRead['resolved_order_code'] ?? null;
            $deviceModel = filled($iraRead['device_model'] ?? null) ? (string) $iraRead['device_model'] : null;
            $isL0Device = (bool) ($iraRead['is_l0_device'] ?? false);
        @endphp
        @if($orderCodes !== [] || $serialNumbers !== [] || $deviceModel !== null)
            <div class="wa-inbox-ira-read__chips">
                @if($deviceModel !== null)
                    <span class="wa-inbox-ira-read__chip wa-inbox-ira-read__chip--model">{{ $deviceModel }}</span>
                    @if($isL0Device)
                        <span class="wa-inbox-ira-read__chip wa-inbox-ira-read__chip--l0">L0</span>
                    @endif
                @endif
                @foreach($orderCodes as $code)
                    <span @class(['wa-inbox-ira-read__chip', 'wa-inbox-ira-read__chip--resolved' => filled($resolved) && strtoupper((string) $code) === strtoupper((string) $resolved)])>{{ $code }}</span>
                @endforeach
                @foreach($serialNumbers as $serial)
                    <span class="wa-inbox-ira-read__chip wa-inbox-ira-read__chip--serial">{{ $serial }}</span>
                @endforeach
            </div>
        @endif
    </div>
@endif