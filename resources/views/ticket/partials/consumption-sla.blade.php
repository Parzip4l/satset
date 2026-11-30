@php($consumptionSla = $consumptionSla ?? app(\App\Services\ConsumptionSlaService::class)->snapshot($ticket))
<section class="card-clean" aria-labelledby="consumption-sla-title">
    <div class="card-header-clean"><h2 class="header-title mb-0" id="consumption-sla-title"><i class="bi bi-stopwatch text-danger"></i>SLA Konsumsi</h2></div>
    <div class="card-body p-3 p-md-4">
        <div class="row g-3">
            @foreach([
                'ga' => ['SLA Pemenuhan GA', 'Approval atasan selesai sampai konsumsi diterima.'],
                'reporting' => ['SLA Pertanggungjawaban User', 'Konsumsi diterima sampai bundle pelaporan dikirim atau pelaporan ditandai REPORTED.'],
            ] as $key => [$title, $description])
                @php($clock = $consumptionSla[$key])
                <div class="col-md-6">
                    <div class="border rounded-3 p-3 h-100">
                        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
                            <h3 class="fs-6 fw-bold mb-0">{{ $title }}</h3>
                            <span class="badge {{ $clock['state'] === 'completed' ? 'bg-success-subtle text-success' : 'bg-light text-dark border' }}">{{ $clock['state_label'] }}</span>
                        </div>
                        <p class="text-muted small mb-3">{{ $description }}</p>
                        <div class="fs-4 fw-bold mb-3">{{ $clock['duration'] }}</div>
                        <div class="small text-muted">Mulai: {{ $clock['started_at'] ? \Carbon\Carbon::parse($clock['started_at'])->setTimezone('Asia/Jakarta')->format('d/m/Y H:i').' WIB' : 'Belum tercatat' }}</div>
                        <div class="small text-muted">Selesai: {{ $clock['completed_at'] ? \Carbon\Carbon::parse($clock['completed_at'])->setTimezone('Asia/Jakarta')->format('d/m/Y H:i').' WIB' : '-' }}</div>
                        @if($clock['target_minutes'])
                            <div class="small mt-2">Target: {{ number_format($clock['target_minutes']) }} menit
                                @if($clock['outcome'])<strong class="{{ $clock['outcome'] === 'breached' ? 'text-danger' : 'text-success' }}"> · {{ ['breached' => 'Melewati target', 'met' => 'Sesuai target', 'within_target' => 'Dalam target'][$clock['outcome']] }}</strong>@endif
                            </div>
                        @else
                            <div class="small text-muted mt-2">Target waktu belum ditetapkan.</div>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>
        <p class="small text-muted mt-3 mb-0">Durasi dihitung dalam waktu kalender (24 jam). Waktu verifikasi GA setelah pelaporan dikirim tidak menambah durasi pelaporan user. Jika tiket dibuka kembali untuk revisi, durasi pelaporan dilanjutkan sampai pengiriman berikutnya. Data lama tanpa waktu yang lengkap ditandai secara terpisah.</p>
    </div>
</section>
