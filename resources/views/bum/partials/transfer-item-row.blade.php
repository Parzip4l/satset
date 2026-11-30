@php($stockItem = $items->firstWhere('id', (int) ($row['item_id'] ?? 0)))
<article class="border rounded-3 p-3" data-transfer-row data-index="{{ $index }}">
    <div class="d-flex justify-content-between align-items-start gap-3 mb-3">
        <div class="min-w-0">
            <h6 class="fw-bold mb-1" data-transfer-name>{{ $stockItem?->name ?? 'Barang tidak tersedia' }}</h6>
            <div class="text-muted small" data-transfer-code>{{ $stockItem?->code }}</div>
        </div>
        <button type="button" class="btn btn-sm btn-light border" data-remove-transfer>Hapus</button>
    </div>
    <input type="hidden" {{ $isTemplate ? 'data-name' : 'name' }}="items[{{ $index }}][item_id]" value="{{ $row['item_id'] ?? '' }}" data-transfer-item>
    <div class="row g-3 align-items-start">
        <div class="col-md-4">
            <label class="form-label" for="transferQty-{{ $index }}">Jumlah dari Gudang Besar <span class="text-danger">*</span></label>
            <div class="input-group">
                <input type="number" class="form-control" {{ $isTemplate ? 'data-name' : 'name' }}="items[{{ $index }}][large_qty]" id="transferQty-{{ $index }}" data-transfer-qty min="1" step="1" value="{{ $row['large_qty'] ?? 1 }}" required>
                <span class="input-group-text" data-transfer-uom>{{ $stockItem?->large_uom ?? 'Satuan besar' }}</span>
            </div>
        </div>
        <div class="col-md-8">
            <div class="bg-light border rounded p-3 small" data-transfer-preview aria-live="polite">Periksa stok dan konversi barang ini.</div>
        </div>
    </div>
</article>
