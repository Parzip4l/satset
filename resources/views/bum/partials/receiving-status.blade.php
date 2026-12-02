@php
    $statusColor = match ($status) {
        'RECEIVED', 'STORED', 'CLOSED' => 'success',
        'PARTIALLY_RECEIVED' => 'warning',
        'REJECTED' => 'danger',
        default => 'secondary',
    };
@endphp
<span class="badge bg-{{ $statusColor }}-subtle text-{{ $statusColor }} soft-badge text-wrap">{{ \App\Models\Master\ProcurementReceiving::STATUS_LABELS[$status] ?? $status }}</span>
