<x-c360.device-card
    :device="$device"
    :activeServices="$activeServices ?? []"
    :order="$order ?? null"
    :compact="(bool) ($compact ?? false)"
/>
