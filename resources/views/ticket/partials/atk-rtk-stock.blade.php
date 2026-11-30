@php
    $stockRows = \App\Support\AtkRtkGoodsIssue::items($ticket->payload ?? [])->map(function ($row) use ($consumableItems) {
        $item = $consumableItems->firstWhere('id', $row['item_id']);
        $smallStock = (int) ($item?->small_stock ?? 0);
        $bigStock = (int) ($item?->current_stock ?? 0);
        $shortage = max(0, $row['quantity'] - $smallStock);
        $conversion = max(1, (int) ($item?->conversion_qty ?? $row['conversion_qty']));

        return [
            'item' => $item,
            'name' => $item?->name ?? $row['item_name'] ?? 'Barang tidak tersedia',
            'code' => $item?->code ?? $row['item_code'] ?? '',
            'small_uom' => $item?->small_uom ?? $row['small_uom'] ?? '',
            'large_uom' => $item?->large_uom ?? $row['large_uom'] ?? '',
            'requested' => $row['quantity'],
            'small_stock' => $smallStock,
            'big_stock' => $bigStock,
            'shortage' => $shortage,
            'conversion' => $conversion,
            'recommended' => (int) ceil($shortage / $conversion),
        ];
    })->sortBy(fn ($row) => $row['item'] && $row['shortage'] === 0 ? 1 : 0);
    $attentionCount = $stockRows->filter(fn ($row) => !$row['item'] || $row['shortage'] > 0)->count();
@endphp

@if($stockRows->isNotEmpty())
<section class="card-clean atk-stock-panel" id="atk-stock" aria-labelledby="atk-stock-title">
    <div class="card-header-clean flex-wrap gap-2">
        <h2 class="header-title mb-0" id="atk-stock-title"><i class="bi bi-boxes text-danger" aria-hidden="true"></i> Ketersediaan Barang</h2>
        <span class="badge {{ $attentionCount ? 'bg-danger-subtle text-danger' : 'bg-success-subtle text-success' }} text-wrap">
            {{ $attentionCount ? $attentionCount.' barang perlu ditindaklanjuti' : 'Semua stok siap' }}
        </span>
    </div>
    <div class="card-body p-3 p-md-4">
        @if($attentionCount)
            <div class="alert alert-warning d-flex gap-2 mb-3" role="status">
                <i class="bi bi-exclamation-triangle-fill flex-shrink-0" aria-hidden="true"></i>
                <div><strong>Barang belum siap diserahkan.</strong> Periksa barang yang ditandai di bawah. Isi stok dari Gudang Besar jika tersedia.</div>
            </div>
        @endif
        <div class="atk-stock-grid">
            @foreach($stockRows as $row)
                @php
                    $needsStock = $row['shortage'] > 0;
                    $canTransfer = $row['item'] && $needsStock && $row['big_stock'] > 0;
                @endphp
                <article class="atk-stock-item {{ !$row['item'] || $needsStock ? 'atk-stock-item-attention' : '' }}">
                    <div>
                        <span class="badge text-wrap mb-2 {{ !$row['item'] || $needsStock ? 'bg-danger-subtle text-danger' : 'bg-success-subtle text-success' }}">
                            @if(!$row['item'])
                                Barang tidak aktif / tidak tersedia
                            @elseif($row['small_stock'] === 0)
                                <i class="bi bi-exclamation-circle me-1" aria-hidden="true"></i>Gudang Kecil kosong
                            @elseif($needsStock)
                                <i class="bi bi-exclamation-circle me-1" aria-hidden="true"></i>Stok Gudang Kecil kurang
                            @else
                                <i class="bi bi-check-circle me-1" aria-hidden="true"></i>Siap diserahkan
                            @endif
                        </span>
                        <h3 class="fs-6 fw-bold mb-1">{{ $row['name'] }}</h3>
                        <div class="text-muted small">{{ $row['code'] }} · Diminta <strong>{{ number_format($row['requested']) }} {{ $row['small_uom'] }}</strong></div>
                    </div>
                    <div class="atk-stock-balances">
                        <div>
                            <div class="small text-muted">Gudang Kecil</div>
                            <div class="fw-bold {{ $needsStock ? 'text-danger' : 'text-success' }}">{{ number_format($row['small_stock']) }} {{ $row['small_uom'] }}</div>
                        </div>
                        <div>
                            <div class="small text-muted">Gudang Besar</div>
                            <div class="fw-bold {{ $needsStock && $row['big_stock'] === 0 ? 'text-danger' : '' }}">{{ number_format($row['big_stock']) }} {{ $row['large_uom'] }}</div>
                        </div>
                    </div>
                    <div class="small text-muted">1 {{ $row['large_uom'] }} = {{ number_format($row['conversion']) }} {{ $row['small_uom'] }}</div>
                    @if(!$row['item'])
                        <div class="small text-danger">Periksa status barang di Master Barang sebelum melanjutkan.</div>
                        <a href="{{ route('bum.items') }}" class="btn btn-outline-primary w-100 mt-auto">Periksa Master Barang</a>
                    @elseif($canTransfer)
                        <div class="small">
                            Kurang <strong class="text-danger">{{ number_format($row['shortage']) }} {{ $row['small_uom'] }}</strong>.
                            Ambil <strong>{{ number_format(min($row['recommended'], $row['big_stock'])) }} {{ $row['large_uom'] }}</strong> dari Gudang Besar.
                            @if($row['recommended'] > $row['big_stock'])
                                <span class="text-danger">Stok Gudang Besar hanya cukup untuk mengisi sebagian kekurangan.</span>
                            @endif
                        </div>
                        <a href="{{ route('bum.transfers', ['item_id' => $row['item']->id, 'large_qty' => min($row['recommended'], $row['big_stock']), 'return_ticket_id' => $ticket->id]) }}" class="btn btn-primary w-100 mt-auto atk-stock-action">
                            <i class="bi bi-box-arrow-in-down me-1" aria-hidden="true"></i>Ambil dari Gudang Besar
                        </a>
                    @elseif($needsStock)
                        <div class="small text-danger mt-auto"><strong>Gudang Besar juga kosong.</strong></div>
                    @else
                        <div class="small text-success mt-auto">Stok Gudang Kecil mencukupi permintaan ini.</div>
                    @endif
                </article>
            @endforeach
        </div>
        <a href="#atk-rtk-process" class="btn btn-light border mt-3">Lanjut ke Review & Serah Terima <i class="bi bi-arrow-down ms-1" aria-hidden="true"></i></a>
    </div>
</section>
@endif
