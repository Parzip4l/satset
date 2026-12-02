@extends('partials.layouts.master')

@section('title', 'Detail Penerimaan | '.$receiving->reference_number)
@section('css')
    @include('bum.partials.mobile-style')
    @include('bum.partials.receiving-style')
@endsection

@section('content')
<div class="container-fluid pb-4 bum-page receiving-page">
    <a href="{{ route('bum.receivings', $listFilters) }}" class="text-muted d-inline-flex align-items-center gap-2 mb-3"><i class="bi bi-arrow-left" aria-hidden="true"></i>Daftar Penerimaan</a>
    @if(session('success'))
        <div class="alert alert-success" role="status">{{ session('success') }}</div>
    @endif
    @if($errors->any())
        <div class="alert alert-danger" role="alert"><strong>Penerimaan belum disimpan.</strong> {{ $errors->first() }}</div>
    @endif

    <header class="d-flex justify-content-between align-items-start gap-3 mb-3">
        <div>
            <p class="small text-muted mb-1">Detail Penerimaan Barang</p>
            <h1 class="page-title">{{ $receiving->reference_number }}</h1>
            <p class="page-subtitle">Periksa jumlah fisik, lalu simpan penerimaan untuk dokumen ini.</p>
        </div>
        @include('bum.partials.receiving-status', ['status' => $receiving->status])
    </header>

    <section class="receiving-card mb-3 p-3" aria-label="Informasi dokumen">
        <dl class="row g-3 mb-0 receiving-document-info">
            @foreach(['Vendor' => $receiving->vendor_name, 'PO' => $receiving->po_number, 'DO/SJ' => $receiving->do_number, 'GR' => $receiving->gr_number] as $label => $value)
                <div class="col-6 col-lg-3"><dt>{{ $label }}</dt><dd class="mb-0">{{ $value ?: '—' }}</dd></div>
            @endforeach
            @if($receiving->notes)
                <div class="col-12"><dt>Catatan dokumen</dt><dd class="mb-0 text-break">{{ $receiving->notes }}</dd></div>
            @endif
        </dl>
    </section>

    @if($receiving->unposted_qty > 0)
        <div class="alert alert-warning" role="status">Ada jumlah Terima yang belum masuk stok Gudang Besar. Periksa isian lalu klik <strong>Simpan Penerimaan & Stok</strong> untuk mencatat kekurangannya.</div>
    @endif

    <form method="POST" action="{{ route('bum.receivings.receive', ['receiving' => $receiving, 'list' => $listFilters]) }}" id="receivingProcessForm">
        @csrf
        <input type="hidden" name="items_payload" id="receivingItemsPayload" disabled>
        <section class="receiving-card receiving-detail-card" aria-labelledby="receivingItemsTitle">
            <div class="receiving-detail-toolbar">
                <div>
                    <h2 class="h6 fw-bold mb-1" id="receivingItemsTitle">Barang dalam Dokumen <span class="text-muted">({{ $receiving->items->count() }} jenis)</span></h2>
                    <p class="small text-muted mb-0">Terima diisi kumulatif dalam satuan besar. Barang ditolak tidak masuk stok.</p>
                </div>
                <button type="button" class="btn btn-outline-primary receiving-btn" id="fillReceivingOrder" disabled><i class="bi bi-check2-all me-1" aria-hidden="true"></i>Isi Terima Sesuai Order</button>
                <div class="receiving-item-search">
                    <label for="receivingSearch" class="visually-hidden">Cari barang dalam dokumen</label>
                    <input id="receivingSearch" type="search" class="form-control" placeholder="Cari kode atau nama barang…" aria-describedby="receivingVisibleCount">
                    <span class="small text-muted" id="receivingVisibleCount" aria-live="polite">{{ $receiving->items->count() }} barang ditampilkan</span>
                </div>
                <p class="small text-muted mb-0 receiving-fill-help" id="receivingFillHelp">Tombol isi berlaku untuk seluruh barang, mempertahankan jumlah Tolak, dan belum menyimpan penerimaan.</p>
            </div>
            <div class="table-responsive receiving-table receiving-detail-scroll" tabindex="0" role="region" aria-label="Daftar barang penerimaan">
                <table class="table align-middle mb-0 receiving-process-table">
                    <thead><tr><th scope="col">Barang / Satuan</th><th scope="col" class="text-end">Order</th><th scope="col">Terima</th><th scope="col">Tolak</th><th scope="col">Catatan</th></tr></thead>
                    <tbody>
                        @foreach($receiving->items as $line)
                            <tr data-receiving-line data-line-id="{{ $line->id }}" data-search="{{ mb_strtolower(($line->item->code ?? '').' '.($line->item->name ?? '')) }}" data-ordered="{{ $line->qty_ordered }}" data-saved-received="{{ $line->qty_received }}">
                                <th scope="row">
                                    <div class="fw-semibold">{{ $line->item->name ?? 'Barang tidak tersedia' }}</div>
                                    <div class="small text-muted mt-1">{{ $line->item->code ?? '—' }} · {{ $line->item->large_uom ?? $line->item->unit ?? '—' }}</div>
                                </th>
                                <td class="text-end fw-semibold">{{ number_format($line->qty_ordered) }}</td>
                                <td>
                                    <label class="visually-hidden" for="received-{{ $line->id }}">Jumlah Terima {{ $line->item?->code }}</label>
                                    <input id="received-{{ $line->id }}" data-received name="items[{{ $line->id }}][qty_received]" type="number" min="0" max="2147483647" step="1" inputmode="numeric" value="{{ old('items.'.$line->id.'.qty_received', $line->qty_received) }}" class="form-control text-end @error('items.'.$line->id.'.qty_received') is-invalid @enderror" required>
                                    @error('items.'.$line->id.'.qty_received')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                </td>
                                <td>
                                    <label class="visually-hidden" for="rejected-{{ $line->id }}">Jumlah Tolak {{ $line->item?->code }}</label>
                                    <input id="rejected-{{ $line->id }}" data-rejected name="items[{{ $line->id }}][qty_rejected]" type="number" min="0" max="2147483647" step="1" inputmode="numeric" value="{{ old('items.'.$line->id.'.qty_rejected', $line->qty_rejected) }}" class="form-control text-end @error('items.'.$line->id.'.qty_rejected') is-invalid @enderror" required>
                                    @error('items.'.$line->id.'.qty_rejected')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                </td>
                                <td>
                                    <label class="visually-hidden" for="notes-{{ $line->id }}">Catatan {{ $line->item?->code }}</label>
                                    <input id="notes-{{ $line->id }}" data-line-notes name="items[{{ $line->id }}][notes]" value="{{ old('items.'.$line->id.'.notes', $line->notes) }}" class="form-control" placeholder="Opsional">
                                </td>
                            </tr>
                        @endforeach
                        <tr id="receivingNoResults" hidden><td colspan="5" class="text-center text-muted py-4">Barang tidak ditemukan. Coba kode atau nama lainnya.</td></tr>
                    </tbody>
                </table>
            </div>
        </section>

        <div class="receiving-savebar mt-3">
            <div class="receiving-live-totals small" aria-live="polite">
                <strong><span data-receiving-total>{{ number_format($receiving->items->sum('qty_received')) }}</span> terima</strong>
                <span class="text-muted">· <span data-rejected-total>{{ number_format($receiving->items->sum('qty_rejected')) }}</span> tolak</span>
                <span class="text-muted ms-md-2" id="receivingSaveState">Stok masuk ke Gudang Besar.</span>
            </div>
            <div class="receiving-save-controls">
                <div>
                    <label for="receivingDate" class="form-label small mb-1">Tanggal terima</label>
                    <input id="receivingDate" type="date" name="received_date" value="{{ old('received_date', $receiving->received_date?->format('Y-m-d') ?? now()->format('Y-m-d')) }}" class="form-control" required>
                </div>
                <div>
                    <label for="receivingStatus" class="form-label small mb-1">Status dokumen</label>
                    <select id="receivingStatus" name="status" class="form-select">
                        @foreach(['RECEIVED', 'PARTIALLY_RECEIVED', 'REJECTED', 'STORED', 'CLOSED'] as $status)
                            <option value="{{ $status }}" @selected(old('status', $receiving->status) === $status)>{{ \App\Models\Master\ProcurementReceiving::STATUS_LABELS[$status] }}</option>
                        @endforeach
                    </select>
                </div>
                <button type="submit" class="btn btn-primary receiving-btn" id="saveReceiving"><i class="bi bi-check-lg me-1" aria-hidden="true"></i>Simpan Penerimaan & Stok</button>
            </div>
        </div>
    </form>
</div>
@endsection

@section('js')
    <script src="{{ asset('assets/js/receiving-detail.js') }}?v={{ filemtime(public_path('assets/js/receiving-detail.js')) }}"></script>
@endsection
