@extends('partials.layouts.master')

@section('title', 'Pengadaan & Penerimaan')
@section('css')
    @include('bum.partials.mobile-style')
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" />
    @include('bum.partials.receiving-style')
@endsection

@section('content')
<div class="container-fluid pb-5 bum-page receiving-page">
    @if(session('success'))
        <div class="alert alert-success border-0 shadow-sm rounded-3">{{ session('success') }}</div>
    @endif
    @if($errors->any())
        <div class="alert alert-danger border-0 shadow-sm rounded-3">{{ $errors->first() }}</div>
    @endif

    <div class="d-flex flex-column flex-xl-row justify-content-between align-items-xl-end gap-3 mb-4">
        <div>
            <h3 class="page-title">Pengadaan & Penerimaan Barang</h3>
            <p class="page-subtitle">Kelola PO, DO/SJ, GR, partial receive, reject, dan update stock card Gudang Besar.</p>
        </div>
        <div class="receiving-actions">
            <a href="{{ route('bum.stock-card') }}" class="btn btn-outline-primary receiving-btn">Stock Card</a>
            <button type="button" class="btn btn-primary receiving-btn" data-bs-toggle="modal" data-bs-target="#createReceivingModal">
                <i class="bi bi-plus-lg me-1"></i> Buat Penerimaan
            </button>
        </div>
    </div>

    <details class="receiving-guide mb-3">
        <summary class="small fw-semibold text-muted">Panduan penerimaan barang</summary>
    <div class="info-strip mt-2">
        <div>
            <div class="fw-bold text-dark mb-1">Fungsi halaman ini</div>
            <div class="muted-text small">Mencatat dokumen pengadaan dan penerimaan barang, lalu menambah Gudang Besar berdasarkan qty yang benar-benar diterima.</div>
        </div>
        <div class="info-step">
            <div class="info-step-icon bg-primary bg-opacity-10 text-primary"><i class="bi bi-file-earmark-plus"></i></div>
            <div>
                <div class="info-step-title">1. Buat Dokumen</div>
                <div class="info-step-desc small">Input vendor, PO, DO/SJ, GR, dan item.</div>
            </div>
        </div>
        <div class="info-step">
            <div class="info-step-icon bg-warning bg-opacity-10 text-warning"><i class="bi bi-pencil-square"></i></div>
            <div>
                <div class="info-step-title">2. Update Terima</div>
                <div class="info-step-desc small">Isi qty terima/tolak sesuai fisik.</div>
            </div>
        </div>
        <div class="info-step">
            <div class="info-step-icon bg-success bg-opacity-10 text-success"><i class="bi bi-box-arrow-in-down"></i></div>
            <div>
                <div class="info-step-title">3. Gudang Besar Bertambah</div>
                <div class="info-step-desc small">Stock card otomatis mencatat selisih terima ke Gudang Besar.</div>
            </div>
        </div>
    </div>
    </details>

    <div class="row g-3 mb-3">
        @foreach([
            ['label' => 'Dokumen Penerimaan', 'value' => $receivingStats['documents'], 'icon' => 'bi-receipt', 'color' => 'primary', 'hint' => 'Sesuai filter'],
            ['label' => 'Qty Order', 'value' => $receivingStats['order_qty'], 'icon' => 'bi-cart-check', 'color' => 'info', 'hint' => 'Total dipesan'],
            ['label' => 'Qty Terima', 'value' => $receivingStats['received_qty'], 'icon' => 'bi-box-arrow-in-down', 'color' => 'success', 'hint' => 'Masuk Gudang Besar'],
            ['label' => 'Qty Tolak', 'value' => $receivingStats['rejected_qty'], 'icon' => 'bi-x-octagon', 'color' => 'danger', 'hint' => 'Tidak masuk stok'],
        ] as $metric)
            <div class="col-xl-3 col-md-6">
                <div class="metric-card">
                    <div class="metric-icon bg-{{ $metric['color'] }} bg-opacity-10 text-{{ $metric['color'] }}">
                        <i class="bi {{ $metric['icon'] }}"></i>
                    </div>
                    <div>
                        <div class="metric-label">{{ $metric['label'] }}</div>
                        <div class="metric-value">{{ number_format($metric['value']) }}</div>
                        <div class="metric-hint small">{{ $metric['hint'] }}</div>
                    </div>
                </div>
            </div>
        @endforeach
    </div>

    <div class="receiving-filter mb-3">
        <form method="GET" class="row g-2 align-items-end">
            <div class="col-lg-3 col-md-6">
                <label class="form-label small text-muted fw-bold">Cari</label>
                <input name="search" value="{{ request('search') }}" class="form-control" placeholder="Ref, vendor, PO, DO/SJ, GR, barang">
            </div>
            <div class="col-lg-2 col-md-6">
                <label class="form-label small text-muted fw-bold">Status</label>
                <select name="status" class="form-select">
                    <option value="">Semua Status</option>
                    @foreach(['SUBMITTED', 'RECEIVED', 'PARTIALLY_RECEIVED', 'REJECTED', 'STORED', 'CLOSED'] as $status)
                        <option value="{{ $status }}" @selected(request('status') === $status)>{{ \App\Models\Master\ProcurementReceiving::STATUS_LABELS[$status] ?? $status }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-lg-2 col-md-6">
                <label class="form-label small text-muted fw-bold">Dari</label>
                <input type="date" name="date_from" value="{{ request('date_from') }}" class="form-control">
            </div>
            <div class="col-lg-2 col-md-6">
                <label class="form-label small text-muted fw-bold">Sampai</label>
                <input type="date" name="date_to" value="{{ request('date_to') }}" class="form-control">
            </div>
            <div class="col-lg-2 col-md-6">
                <label class="form-label small text-muted fw-bold">Urutkan</label>
                <select name="sort" class="form-select">
                    <option value="created_at" @selected(request('sort', 'created_at') === 'created_at')>Dibuat</option>
                    <option value="reference_number" @selected(request('sort') === 'reference_number')>No Dokumen</option>
                    <option value="vendor_name" @selected(request('sort') === 'vendor_name')>Vendor</option>
                    <option value="status" @selected(request('sort') === 'status')>Status</option>
                    <option value="received_date" @selected(request('sort') === 'received_date')>Tanggal Terima</option>
                </select>
            </div>
            <div class="col-lg-1 col-md-6">
                <label class="form-label small text-muted fw-bold">Arah</label>
                <select name="direction" class="form-select">
                    <option value="desc" @selected(request('direction', 'desc') === 'desc')>Desc</option>
                    <option value="asc" @selected(request('direction') === 'asc')>Asc</option>
                </select>
            </div>
            <div class="col-12 d-flex flex-column flex-md-row gap-2 justify-content-end">
                <a href="{{ route('bum.receivings') }}" class="btn btn-light border receiving-btn">Reset</a>
                <button class="btn btn-primary receiving-btn">Terapkan Filter</button>
            </div>
        </form>
    </div>

    <section class="receiving-card" id="receivingDocuments" aria-labelledby="receivingDocumentsTitle">
        <div class="receiving-card-head align-items-center">
            <div>
                <h2 class="h6 fw-bold mb-1" id="receivingDocumentsTitle">Daftar Penerimaan</h2>
                <div class="small text-muted">Buka satu dokumen untuk memeriksa dan memproses barangnya.</div>
            </div>
            <span class="small text-muted">{{ number_format($receivings->total()) }} dokumen</span>
        </div>
        <div class="table-responsive receiving-table">
            <table class="table align-middle mb-0 receiving-document-table">
                <thead><tr>
                    <th>Dokumen</th><th>Vendor</th><th>Tanggal Terima</th>
                    <th class="text-end">Jenis Barang</th><th>Penerimaan</th><th>Status</th><th class="text-end">Aksi</th>
                </tr></thead>
                <tbody>
                    @forelse($receivings as $receiving)
                        @php($detailUrl = route('bum.receivings.show', ['receiving' => $receiving, 'list' => request()->only(['search', 'status', 'date_from', 'date_to', 'sort', 'direction', 'page'])]))
                        <tr>
                            <td>
                                <a href="{{ $detailUrl }}" class="fw-bold text-dark">{{ $receiving->reference_number }}</a>
                                <div class="small text-muted mt-1">PO {{ $receiving->po_number ?: '—' }} · GR {{ $receiving->gr_number ?: '—' }}</div>
                                @if($receiving->unposted_qty > 0)
                                    <div class="small text-danger mt-1"><i class="bi bi-exclamation-circle me-1" aria-hidden="true"></i>Ada jumlah Terima yang belum masuk stok Gudang Besar.</div>
                                @endif
                            </td>
                            <td>{{ $receiving->vendor_name ?: '—' }}</td>
                            <td class="text-nowrap">{{ $receiving->received_date?->format('d M Y') ?? 'Belum diterima' }}</td>
                            <td class="text-end">{{ number_format($receiving->items_count) }} jenis</td>
                            <td>
                                <span class="fw-semibold">{{ number_format($receiving->items_sum_qty_received ?? 0) }}</span>
                                <span class="text-muted">/ {{ number_format($receiving->items_sum_qty_ordered ?? 0) }} terima</span>
                                @if($receiving->items_sum_qty_rejected > 0)
                                    <div class="small text-danger">{{ number_format($receiving->items_sum_qty_rejected) }} ditolak</div>
                                @endif
                            </td>
                            <td>@include('bum.partials.receiving-status', ['status' => $receiving->status])</td>
                            <td class="text-end"><a href="{{ $detailUrl }}" class="btn btn-outline-primary receiving-btn text-nowrap">Lihat / Proses <i class="bi bi-arrow-right ms-1" aria-hidden="true"></i></a></td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="text-center text-muted py-5">Belum ada dokumen penerimaan. Buat dokumen lewat tombol <strong>Buat Penerimaan</strong>.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <div class="mt-3">
        {{ $receivings->appends(request()->query())->links('pagination::bootstrap-5') }}
    </div>
</div>

<div class="modal fade receiving-modal" tabindex="-1" id="createReceivingModal" aria-labelledby="createReceivingModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <form method="POST" action="{{ route('bum.receivings.store') }}" id="createReceivingForm">
            @csrf
            <div class="modal-header">
                <div>
                    <h5 class="modal-title" id="createReceivingModalLabel">Buat Penerimaan</h5>
                    <div class="text-muted small">Jumlah Terima langsung menambah stok Gudang Besar di Master Barang. Isi 0 jika barang belum datang.</div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3">
                    <div class="col-lg-4">
                        <div class="document-panel">
                            <div class="form-section-title">Dokumen</div>
                            <div class="row g-3">
                                <div class="col-12">
                                    <label class="form-label">Vendor</label>
                                    <input name="vendor_name" class="form-control" value="{{ old('vendor_name') }}">
                                </div>
                                <div class="col-md-4 col-lg-12">
                                    <label class="form-label">PO</label>
                                    <input name="po_number" class="form-control" value="{{ old('po_number') }}">
                                </div>
                                <div class="col-md-4 col-lg-12">
                                    <label class="form-label">DO/SJ</label>
                                    <input name="do_number" class="form-control" value="{{ old('do_number') }}">
                                </div>
                                <div class="col-md-4 col-lg-12">
                                    <label class="form-label">GR</label>
                                    <input name="gr_number" class="form-control" value="{{ old('gr_number') }}">
                                </div>
                                <div class="col-md-6 col-lg-12">
                                    <label class="form-label">Jadwal</label>
                                    <input type="date" name="scheduled_delivery_date" class="form-control" value="{{ old('scheduled_delivery_date') }}">
                                </div>
                                <div class="col-md-6 col-lg-12">
                                    <label class="form-label">Tanggal Terima</label>
                                    <input type="date" name="received_date" class="form-control" value="{{ old('received_date') }}">
                                </div>
                                <div class="col-12">
                                    <label class="form-label">Catatan Dokumen</label>
                                    <textarea name="notes" class="form-control" rows="4">{{ old('notes') }}</textarea>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-lg-8">
                        <div class="items-panel">
                            <div class="form-section-title mb-1">Barang</div>
                            <p class="text-muted small">Pilih beberapa barang sekaligus, lalu isi jumlah untuk setiap barang.</p>
                            <div class="mb-3">
                                <label class="form-label" for="receivingItemPicker">Pilih barang</label>
                                <select id="receivingItemPicker" class="form-select" multiple size="5" aria-describedby="receivingPickerHelp">
                                    @foreach($items as $item)
                                        <option value="{{ $item->id }}">{{ $item->code }} - {{ $item->name }}</option>
                                    @endforeach
                                </select>
                                <div id="receivingPickerHelp" class="form-text">Cari berdasarkan kode atau nama. Anda dapat memilih lebih dari satu barang.</div>
                            </div>
                            <div class="d-flex justify-content-between align-items-center gap-2 mb-3">
                                <span class="text-muted small" id="receivingItemCount" aria-live="polite">0 barang dalam dokumen</span>
                                <button type="button" class="btn btn-outline-primary receiving-btn" id="addReceivingItem" disabled>
                                    <i class="bi bi-plus-lg me-1"></i> Tambahkan Pilihan
                                </button>
                            </div>
                            <div class="items-panel-body" id="receivingItems">
                                @foreach(old('items', []) as $index => $row)
                                    @include('bum.partials.receiving-item-row', ['index' => $index, 'row' => $row, 'isTemplate' => false])
                                @endforeach
                            </div>
                            <div class="text-center text-muted border rounded-3 p-4" id="receivingItemsEmpty">
                                Belum ada barang. Pilih barang di atas, lalu klik Tambahkan Pilihan.
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light border receiving-btn" data-bs-dismiss="modal">Tutup</button>
                <button type="submit" class="btn btn-primary receiving-btn px-4">Simpan & Tambah Lagi</button>
            </div>
        </form>
        </div>
    </div>
</div>

<template id="receivingItemTemplate">
    @include('bum.partials.receiving-item-row', ['index' => '__INDEX__', 'row' => [], 'isTemplate' => true])
</template>
@endsection

@section('js')
<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script>
    document.addEventListener('DOMContentLoaded', function () {
        const modalElement = document.getElementById('createReceivingModal');
        const form = document.getElementById('createReceivingForm');
        const container = document.getElementById('receivingItems');
        const picker = document.getElementById('receivingItemPicker');
        const addButton = document.getElementById('addReceivingItem');
        const empty = document.getElementById('receivingItemsEmpty');
        const count = document.getElementById('receivingItemCount');
        const submit = form.querySelector('[type="submit"]');
        const jq = window.jQuery;
        const hasSelect2 = Boolean(jq && jq.fn.select2);
        let itemIndex = Math.max(-1, ...Array.from(container.querySelectorAll('[data-item-row]'), row => Number(row.dataset.index))) + 1;

        function initItemSelect(scope) {
            if (!hasSelect2) return;
            jq(scope).find('.item-select').each(function () {
                if (jq(this).hasClass('select2-hidden-accessible')) return;
                jq(this).select2({
                    theme: 'bootstrap-5', width: '100%', allowClear: true,
                    dropdownParent: jq(modalElement),
                    placeholder: 'Cari kode atau nama barang'
                });
            });
        }

        function updateItems() {
            const rows = Array.from(container.querySelectorAll('[data-item-row]'));
            const used = new Set(rows.map(row => row.querySelector('.item-select').value).filter(Boolean));
            Array.from(picker.options).forEach(option => {
                option.disabled = used.has(option.value);
                if (option.disabled) option.selected = false;
            });
            if (hasSelect2) jq(picker).trigger('change.select2');
            empty.hidden = rows.length > 0;
            count.textContent = `${rows.length} barang dalam dokumen`;
            submit.disabled = rows.length === 0;
            updateAddButton();
        }

        function updateAddButton() {
            addButton.disabled = !Array.from(picker.selectedOptions).some(option => !option.disabled);
        }

        if (hasSelect2) {
            jq(picker).select2({
                theme: 'bootstrap-5', width: '100%', closeOnSelect: false,
                dropdownParent: jq(modalElement), placeholder: 'Cari dan pilih beberapa barang'
            }).on('change', updateAddButton);
            jq(container).on('change', '.item-select', updateItems);
        } else {
            picker.addEventListener('change', updateAddButton);
            container.addEventListener('change', updateItems);
        }
        initItemSelect(container);
        updateItems();

        addButton.addEventListener('click', function () {
            const selected = Array.from(picker.selectedOptions).filter(option => !option.disabled);
            selected.forEach(option => {
                const fragment = document.getElementById('receivingItemTemplate').content.cloneNode(true);
                const row = fragment.querySelector('[data-item-row]');
                const index = itemIndex++;
                row.dataset.index = index;
                row.querySelectorAll('[data-name]').forEach(field => {
                    field.name = field.dataset.name.replace('__INDEX__', index);
                    field.removeAttribute('data-name');
                });
                row.querySelectorAll('[id]').forEach(field => {
                    field.id = field.id.replace('__INDEX__', index);
                });
                row.querySelectorAll('label[for]').forEach(label => {
                    label.htmlFor = label.htmlFor.replace('__INDEX__', index);
                });
                row.querySelector('.item-select').value = option.value;
                container.appendChild(fragment);
                initItemSelect(row);
                option.selected = false;
            });
            updateItems();
        });

        container.addEventListener('click', function (event) {
            const remove = event.target.closest('[data-remove-item]');
            if (!remove) return;
            const row = remove.closest('[data-item-row]');
            if (hasSelect2) jq(row).find('.item-select.select2-hidden-accessible').select2('destroy');
            row.remove();
            updateItems();
        });

        @if($errors->any() || request('create'))
            bootstrap.Modal.getOrCreateInstance(modalElement).show();
        @endif
    });
</script>
@endsection
