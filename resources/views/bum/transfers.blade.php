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
            @if($returnTicket)
                <a href="{{ route('ticket.show', $returnTicket) }}" class="btn btn-light border">Kembali ke Permintaan</a>
            @endif
            <a href="{{ route('ticket.atk-rtk.warehouse') }}" class="btn btn-light border">Proses Gudang</a>
            <a href="{{ route('bum.stock-card') }}" class="btn btn-outline-primary">Stock Card</a>
        </div>
    </div>

    @if($returnTicket)
        <div class="alert alert-info">Pengisian stok untuk permintaan <strong>{{ $returnTicket->ticket_no }}</strong>. Setelah transfer disimpan, Anda akan kembali ke detail permintaan dengan stok terbaru.</div>
    @endif

    <div class="card border mb-4">
        <div class="card-header bg-white"><h5 class="mb-0">Transfer Baru</h5></div>
        <div class="card-body">
            <form method="POST" action="{{ route('bum.transfers.store') }}" id="warehouseTransferForm" class="row g-3">
                @csrf
                @if($returnTicket)
                    <input type="hidden" name="return_ticket_id" value="{{ $returnTicket->id }}">
                @endif
                <div class="col-12">
                    <label class="form-label" for="transferItemSearch">Pilih barang untuk ditransfer</label>
                    <input type="search" class="form-control mb-2" id="transferItemSearch" placeholder="Cari kode atau nama barang" aria-controls="transferItemPicker">
                    <div id="transferItemPicker" class="border rounded p-2" style="max-height:220px; overflow-y:auto;">
                        @forelse($items->where('is_active', true) as $item)
                            <label class="d-flex align-items-start gap-2 p-2 rounded" data-transfer-choice>
                                <input type="checkbox" class="form-check-input flex-shrink-0" value="{{ $item->id }}" data-transfer-pick
                                    data-name="{{ $item->name }}" data-code="{{ $item->code }}"
                                    data-big-stock="{{ $item->current_stock }}" data-small-stock="{{ $item->small_stock }}"
                                    data-large-uom="{{ $item->large_uom }}" data-small-uom="{{ $item->small_uom }}"
                                    data-conversion="{{ max(1, $item->conversion_qty) }}" @disabled($item->current_stock <= 0)>
                                <span><strong>{{ $item->code }} — {{ $item->name }}</strong>
                                    <span class="d-block small {{ $item->current_stock <= 0 ? 'text-danger' : 'text-muted' }}">Gudang Besar: {{ number_format($item->current_stock) }} {{ $item->large_uom }}{{ $item->current_stock <= 0 ? ' · Stok kosong' : '' }}</span>
                                </span>
                            </label>
                        @empty
                            <div class="text-muted p-2">Belum ada barang aktif.</div>
                        @endforelse
                        <div class="text-muted p-2" id="transferSearchEmpty" hidden>Barang tidak ditemukan.</div>
                    </div>
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-2">
                        <span class="text-muted small" id="transferItemCount" aria-live="polite">0 barang dalam transfer</span>
                        <button type="button" class="btn btn-outline-primary" id="addTransferItems" disabled><i class="bi bi-plus-lg me-1"></i>Tambahkan Pilihan</button>
                    </div>
                    <div class="form-text">Centang beberapa barang, tambahkan ke daftar, lalu isi jumlah masing-masing. Maksimal 100 barang per transfer.</div>
                </div>
                @php
                    $initialRows = old('items');
                    if ($initialRows === null) {
                        $initialItemId = old('item_id', request('item_id'));
                        $initialRows = $initialItemId ? [['item_id' => $initialItemId, 'large_qty' => old('large_qty', request('large_qty', 1))]] : [];
                    }
                @endphp
                <div class="col-12 d-grid gap-3" id="transferItems">
                    @foreach($initialRows as $index => $row)
                        @include('bum.partials.transfer-item-row', ['index' => $index, 'row' => $row, 'isTemplate' => false])
                    @endforeach
                </div>
                <div class="col-12" id="transferItemsEmpty">
                    <div class="border rounded-3 text-muted text-center p-4">Belum ada barang. Centang barang di atas, lalu klik Tambahkan Pilihan.</div>
                </div>
                <div class="col-12">
                    <label class="form-label" for="transferNotes">Catatan <span class="text-muted">(opsional)</span></label>
                    <textarea class="form-control" name="notes" id="transferNotes" rows="2" maxlength="500" placeholder="Contoh: Pengisian stok untuk kebutuhan operasional OB/OG">{{ old('notes') }}</textarea>
                </div>
                <div class="col-12 d-flex flex-wrap align-items-center gap-3">
                    <button class="btn btn-primary" type="submit" id="transferSubmit" disabled><i class="bi bi-arrow-left-right me-1"></i>Simpan Semua Transfer</button>
                    <span class="text-muted small">Semua barang disimpan sekaligus. Jika salah satu stok tidak cukup, seluruh transfer dibatalkan.</span>
                </div>
            </form>
        </div>
    </div>

    <template id="transferItemTemplate">
        @include('bum.partials.transfer-item-row', ['index' => '__INDEX__', 'row' => [], 'isTemplate' => true])
    </template>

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
    const container = document.getElementById('transferItems');
    const choices = Array.from(document.querySelectorAll('[data-transfer-pick]'));
    const metadata = new Map(choices.map(choice => [choice.value, choice.dataset]));
    const submit = document.getElementById('transferSubmit');
    const add = document.getElementById('addTransferItems');
    const count = document.getElementById('transferItemCount');
    let nextIndex = Math.max(-1, ...Array.from(container.querySelectorAll('[data-transfer-row]'), row => Number(row.dataset.index))) + 1;

    function updateRows() {
        const rows = Array.from(container.querySelectorAll('[data-transfer-row]'));
        const used = new Set();
        let allValid = rows.length > 0 && rows.length <= 100;
        rows.forEach(row => {
            const id = row.querySelector('[data-transfer-item]').value;
            const meta = metadata.get(id);
            const qtyInput = row.querySelector('[data-transfer-qty]');
            const preview = row.querySelector('[data-transfer-preview]');
            qtyInput.setCustomValidity('');
            if (!meta) {
                preview.textContent = 'Barang tidak aktif atau tidak tersedia. Hapus barang ini untuk melanjutkan.';
                qtyInput.setCustomValidity('Barang tidak tersedia.');
                allValid = false;
                return;
            }
            const stock = Number(meta.bigStock);
            const small = Number(meta.smallStock);
            const conversion = Number(meta.conversion);
            const qty = Number(qtyInput.value);
            const valid = !used.has(id) && Number.isInteger(qty) && qty > 0 && qty <= stock && small + qty * conversion <= 2147483647;
            used.add(id);
            qtyInput.max = stock;
            row.querySelector('[data-transfer-name]').textContent = meta.name;
            row.querySelector('[data-transfer-code]').textContent = meta.code;
            row.querySelector('[data-transfer-uom]').textContent = meta.largeUom;
            preview.textContent = `Stok: Gudang Besar ${stock.toLocaleString('id-ID')} ${meta.largeUom}, Gudang Kecil ${small.toLocaleString('id-ID')} ${meta.smallUom}. `
                + `Konversi: 1 ${meta.largeUom} = ${conversion.toLocaleString('id-ID')} ${meta.smallUom}. `
                + (valid ? `Setelah transfer: Gudang Besar ${(stock - qty).toLocaleString('id-ID')} ${meta.largeUom}, Gudang Kecil ${(small + qty * conversion).toLocaleString('id-ID')} ${meta.smallUom}.` : 'Periksa jumlah dan ketersediaan stok barang ini.');
            preview.classList.toggle('text-danger', !valid);
            if (!valid) qtyInput.setCustomValidity('Periksa jumlah, stok, atau barang duplikat.');
            allValid = allValid && valid;
        });
        choices.forEach(choice => {
            choice.disabled = used.has(choice.value) || Number(choice.dataset.bigStock) <= 0 || rows.length >= 100;
            if (choice.disabled) choice.checked = false;
        });
        document.getElementById('transferItemsEmpty').hidden = rows.length > 0;
        count.textContent = `${rows.length} barang dalam transfer`;
        submit.disabled = !allValid;
        updateAdd();
    }
    function updateAdd() {
        const selected = choices.filter(choice => choice.checked && !choice.disabled).length;
        add.disabled = selected === 0;
        add.textContent = selected ? `Tambahkan ${selected} Barang` : 'Tambahkan Pilihan';
    }
    document.getElementById('transferItemPicker').addEventListener('change', updateAdd);
    document.getElementById('transferItemSearch').addEventListener('input', function () {
        const search = this.value.trim().toLocaleLowerCase('id-ID');
        let visible = 0;
        choices.forEach(choice => {
            const label = choice.closest('[data-transfer-choice]');
            const matches = `${choice.dataset.code} ${choice.dataset.name}`.toLocaleLowerCase('id-ID').includes(search);
            label.hidden = !matches;
            label.classList.toggle('d-flex', matches);
            if (matches) visible++;
        });
        document.getElementById('transferSearchEmpty').hidden = visible > 0;
    });
    add.addEventListener('click', function () {
        let remaining = 100 - container.querySelectorAll('[data-transfer-row]').length;
        choices.filter(choice => choice.checked && !choice.disabled).forEach(choice => {
            if (remaining-- <= 0) return;
            const fragment = document.getElementById('transferItemTemplate').content.cloneNode(true);
            const row = fragment.querySelector('[data-transfer-row]');
            const index = nextIndex++;
            row.dataset.index = index;
            row.querySelectorAll('[data-name]').forEach(field => {
                field.name = field.dataset.name.replace('__INDEX__', index);
                field.removeAttribute('data-name');
            });
            row.querySelectorAll('[id]').forEach(field => { field.id = field.id.replace('__INDEX__', index); });
            row.querySelectorAll('label[for]').forEach(label => { label.htmlFor = label.htmlFor.replace('__INDEX__', index); });
            row.querySelector('[data-transfer-item]').value = choice.value;
            container.appendChild(fragment);
            choice.checked = false;
        });
        updateRows();
    });
    container.addEventListener('input', updateRows);
    container.addEventListener('click', function (event) {
        const remove = event.target.closest('[data-remove-transfer]');
        if (!remove) return;
        remove.closest('[data-transfer-row]').remove();
        updateRows();
    });
    form.addEventListener('submit', function () { submit.disabled = true; });
    updateRows();
});
</script>
@endsection
