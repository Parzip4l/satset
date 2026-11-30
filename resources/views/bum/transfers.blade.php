@extends('partials.layouts.master')

@section('title', 'Transfer Gudang')
@section('pagetitle', 'Transfer Gudang')
@section('title-sub', 'Gudang ATK/RTK')

@section('css')
    @include('bum.partials.mobile-style')
@endsection

@section('content')
<div class="container-fluid pb-5 bum-page">
    @if(session('success'))
        <div class="alert alert-success" role="status">{{ session('success') }}</div>
    @endif
    @if(session('error'))
        <div class="alert alert-info" role="status">{{ session('error') }}</div>
    @endif
    @if($errors->any())
        <div class="alert alert-danger" role="alert">
            <ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif

    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 mb-4 bum-page-header">
        <div>
            <h3 class="mb-1">Transfer Gudang</h3>
            <p class="text-muted mb-0">Pindahkan stok Gudang Besar ke Gudang Kecil tanpa membuat permintaan ATK/RTK.</p>
        </div>
        <div class="bum-action-row">
            <a href="{{ route('ticket.atk-rtk.warehouse') }}" class="btn btn-light border">Proses Gudang</a>
            <a href="{{ route('bum.stock-card') }}" class="btn btn-outline-primary">Stock Card</a>
        </div>
    </div>

    <div class="card border mb-4">
        <div class="card-header bg-white"><h5 class="mb-0">Transfer Baru</h5></div>
        <div class="card-body">
            <form method="POST" action="{{ route('bum.transfers.store') }}" id="warehouseTransferForm" class="row g-3">
                @csrf
                <div class="col-md-8">
                    <label class="form-label" for="transferItem">Barang <span class="text-danger">*</span></label>
                    <select class="form-select" name="item_id" id="transferItem" required>
                        <option value="">Pilih barang</option>
                        @foreach($items->where('is_active', true) as $item)
                            <option value="{{ $item->id }}"
                                data-big-stock="{{ $item->current_stock }}" data-small-stock="{{ $item->small_stock }}"
                                data-large-uom="{{ $item->large_uom }}" data-small-uom="{{ $item->small_uom }}"
                                data-conversion="{{ max(1, $item->conversion_qty) }}"
                                @selected((string) old('item_id', request('item_id')) === (string) $item->id)>
                                {{ $item->code }} — {{ $item->name }} ({{ $item->category }})
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="transferQty">Jumlah dari Gudang Besar <span class="text-danger">*</span></label>
                    <div class="input-group">
                        <input type="number" class="form-control" name="large_qty" id="transferQty" min="1" step="1" value="{{ old('large_qty', 1) }}" required>
                        <span class="input-group-text" id="transferLargeUom">Satuan besar</span>
                    </div>
                </div>
                <div class="col-12">
                    <div class="bg-light border rounded p-3" id="transferPreview" aria-live="polite">Pilih barang untuk melihat stok dan konversi satuan.</div>
                </div>
                <div class="col-12">
                    <label class="form-label" for="transferNotes">Catatan <span class="text-muted">(opsional)</span></label>
                    <textarea class="form-control" name="notes" id="transferNotes" rows="2" maxlength="500" placeholder="Contoh: Pengisian stok untuk kebutuhan operasional OB/OG">{{ old('notes') }}</textarea>
                </div>
                <div class="col-12 d-flex flex-wrap align-items-center gap-3">
                    <button class="btn btn-primary" type="submit" id="transferSubmit" disabled><i class="bi bi-arrow-left-right me-1"></i>Simpan Transfer</button>
                    <span class="text-muted small">Stok kedua gudang dan histori diperbarui saat transfer disimpan.</span>
                </div>
            </form>
        </div>
    </div>

    <div class="card border" id="transfer-history">
        <div class="card-header bg-white"><h5 class="mb-0">Histori Transfer</h5></div>
        <div class="card-body border-bottom">
            <form method="GET" action="{{ route('bum.transfers') }}" class="row g-3 align-items-end">
                <div class="col-md-4">
                    <label class="form-label" for="historyItem">Barang</label>
                    <select name="item_id" id="historyItem" class="form-select">
                        <option value="">Semua barang</option>
                        @foreach($items as $item)
                            <option value="{{ $item->id }}" @selected((string) request('item_id') === (string) $item->id)>{{ $item->code }} — {{ $item->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="historyFrom">Dari tanggal</label>
                    <input type="date" class="form-control" id="historyFrom" name="date_from" value="{{ request('date_from') }}">
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="historyTo">Sampai tanggal</label>
                    <input type="date" class="form-control" id="historyTo" name="date_to" value="{{ request('date_to') }}">
                </div>
                <div class="col-md-4 bum-action-row">
                    <button class="btn btn-primary" type="submit">Filter Histori</button>
                    <a href="{{ route('bum.transfers') }}" class="btn btn-light border">Reset</a>
                </div>
            </form>
        </div>
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead class="table-light">
                    <tr><th>Referensi / Waktu</th><th>Barang</th><th>Gudang Besar → Gudang Kecil</th><th>Saldo Gudang Besar</th><th>Saldo Gudang Kecil</th><th>Petugas</th><th>Catatan</th></tr>
                </thead>
                <tbody>
                    @forelse($transfers as $transfer)
                        @php($receipt = $transfer->transferReceipt)
                        <tr id="transfer-{{ $transfer->id }}">
                            <td><div class="fw-semibold">Transfer #{{ $transfer->id }}</div><div class="text-muted small">{{ $transfer->created_at->format('d/m/Y H:i') }}</div></td>
                            <td class="wrap"><div class="fw-semibold">{{ $transfer->item?->name ?? 'Barang tidak ditemukan' }}</div><div class="text-muted small">{{ $transfer->item?->code }}</div></td>
                            <td>{{ number_format($transfer->qty) }} {{ $transfer->balance_uom }} → {{ $receipt ? number_format($receipt->qty).' '.$receipt->balance_uom : '—' }}</td>
                            <td>{{ number_format($transfer->balance_before) }} → {{ number_format($transfer->balance_after) }} {{ $transfer->balance_uom }}</td>
                            <td>{{ $receipt ? number_format($receipt->balance_before).' → '.number_format($receipt->balance_after).' '.$receipt->balance_uom : '—' }}</td>
                            <td>{{ $transfer->creator?->name ?? 'Sistem' }}</td>
                            <td class="wrap">{{ $transfer->notes ?: '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="text-center text-muted py-4">Belum ada transfer gudang untuk filter ini.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-body">{{ $transfers->links() }}</div>
    </div>
</div>
@endsection

@section('js')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('warehouseTransferForm');
    const item = document.getElementById('transferItem');
    const quantity = document.getElementById('transferQty');
    const preview = document.getElementById('transferPreview');
    const submit = document.getElementById('transferSubmit');
    function updatePreview() {
        const selected = item.selectedOptions[0];
        submit.disabled = true;
        quantity.setCustomValidity('');
        if (!selected.value) {
            preview.textContent = 'Pilih barang untuk melihat stok dan konversi satuan.';
            document.getElementById('transferLargeUom').textContent = 'Satuan besar';
            quantity.removeAttribute('max');
            return;
        }
        const stock = Number(selected.dataset.bigStock);
        const smallStock = Number(selected.dataset.smallStock);
        const conversion = Number(selected.dataset.conversion);
        const qty = Number(quantity.value);
        const valid = Number.isInteger(qty) && qty > 0 && qty <= stock && smallStock + qty * conversion <= 2147483647;
        document.getElementById('transferLargeUom').textContent = selected.dataset.largeUom;
        quantity.max = stock;
        preview.textContent = `Stok: Gudang Besar ${stock.toLocaleString('id-ID')} ${selected.dataset.largeUom}, Gudang Kecil ${smallStock.toLocaleString('id-ID')} ${selected.dataset.smallUom}. `
            + `Konversi: 1 ${selected.dataset.largeUom} = ${conversion.toLocaleString('id-ID')} ${selected.dataset.smallUom}. `
            + (valid ? `Setelah transfer: Gudang Besar ${(stock - qty).toLocaleString('id-ID')} ${selected.dataset.largeUom}, Gudang Kecil ${(smallStock + qty * conversion).toLocaleString('id-ID')} ${selected.dataset.smallUom}.` : 'Masukkan jumlah bulat yang tersedia di Gudang Besar dan sesuai kapasitas stok.');
        if (!valid) quantity.setCustomValidity('Periksa jumlah transfer dan stok Gudang Besar.');
        submit.disabled = !valid;
    }
    item.addEventListener('change', updatePreview);
    quantity.addEventListener('input', updatePreview);
    form.addEventListener('submit', function () { submit.disabled = true; });
    updatePreview();
});
</script>
@endsection
