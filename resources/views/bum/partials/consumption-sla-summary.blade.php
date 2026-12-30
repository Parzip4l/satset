<div class="row g-3 mb-4">
    @foreach(['ga' => 'SLA Pemenuhan GA', 'reporting' => 'SLA Pertanggungjawaban User'] as $key => $label)
        @php($slaMetric = $consumptionSlaSummary[$key])
        <div class="col-md-6">
            <div class="card border h-100 mb-0">
                <div class="card-body">
                    <h5 class="fs-6 fw-bold"><i class="bi bi-stopwatch text-danger me-1"></i>{{ $label }}</h5>
                    <div class="fs-3 fw-bold">{{ $slaMetric['avg_hours'] === null ? '-' : number_format($slaMetric['avg_hours'], 1).' jam' }}</div>
                    <div class="text-muted small">Rata-rata tahap selesai · {{ $slaMetric['completed'] }} selesai · {{ $slaMetric['running'] }} berjalan</div>
                    @if($slaMetric['unavailable'])<div class="text-muted small mt-1">{{ $slaMetric['unavailable'] }} tiket tanpa data waktu lengkap tidak masuk rata-rata.</div>@endif
                </div>
            </div>
        </div>
    @endforeach
    <div class="col-12"><div class="text-muted small">Rata-rata hanya menghitung tahap yang sudah selesai untuk permintaan yang dibuat dalam periode terpilih. Durasi memakai waktu kalender (24 jam). Tiket yang dibatalkan dan data waktu yang belum lengkap tidak masuk rata-rata.</div></div>
</div>
