<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Laporan Stock Opname {{ $period }}</title>
    <style>
        @page { margin: 92px 30px 48px; }
        body { font-family: DejaVu Sans, sans-serif; color: #263245; font-size: 9px; line-height: 1.45; }
        header { position: fixed; top: -66px; left: 0; right: 0; height: 48px; border-bottom: 2px solid #dc2626; }
        .logo { width: 110px; }
        .brand { float: right; text-align: right; }
        .brand strong { font-size: 16px; color: #172033; }
        .muted { color: #64748b; }
        footer { position: fixed; bottom: -31px; left: 0; right: 0; font-size: 8px; color: #64748b; border-top: 1px solid #dbe2ea; padding-top: 7px; }
        .page-number:after { content: counter(page); }
        h1 { font-size: 18px; margin: 0 0 4px; }
        .subtitle { margin-bottom: 14px; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        .summary { margin: 12px 0 16px; }
        .summary td { border: 1px solid #dbe2ea; padding: 9px; width: 25%; background: #f8fafc; }
        .summary strong { display: block; font-size: 17px; color: #172033; }
        thead { display: table-header-group; }
        .details th { background: #edf1f6; color: #334155; font-size: 8px; }
        .details th, .details td { border: 1px solid #dbe2ea; padding: 7px 5px; vertical-align: top; overflow-wrap: break-word; word-wrap: break-word; }
        .details tr { page-break-inside: avoid; }
        .number { text-align: right; }
        .negative { color: #b91c1c; font-weight: bold; }
        .positive { color: #166534; font-weight: bold; }
        .small { font-size: 8px; }
        .explanation { margin-top: 12px; color: #64748b; font-size: 8px; }
    </style>
</head>
<body>
<header>
    @if($logoDataUri)<img src="{{ $logoDataUri }}" class="logo" alt="LRT Jakarta">@endif
    <div class="brand"><strong>LAPORAN STOCK OPNAME</strong><div class="muted">OPERASIONAL GENERAL AFFAIRS</div></div>
</header>
<footer>
    Periode {{ $period }} | Dicetak {{ now()->format('d/m/Y H:i') }}
    <span style="float:right">Halaman <span class="page-number"></span></span>
</footer>

<h1>Hasil Pemeriksaan Stok Fisik</h1>
<div class="subtitle muted">Periode <strong>{{ $period }}</strong> | Gudang Besar &amp; Gudang Kecil | Status: selesai</div>
<table class="summary">
    <tr>
        <td><span class="muted">Dokumen opname</span><strong>{{ number_format($summary['documents']) }}</strong></td>
        <td><span class="muted">Baris pemeriksaan</span><strong>{{ number_format($summary['counted']) }}</strong></td>
        <td><span class="muted">Sesuai stok sistem</span><strong>{{ number_format($summary['matched']) }}</strong></td>
        <td><span class="muted">Memiliki selisih</span><strong>{{ number_format($summary['different']) }}</strong></td>
    </tr>
</table>
<table class="details">
    <thead>
        <tr>
            <th style="width:3%">No.</th><th style="width:20%">Barang</th><th style="width:10%">Gudang</th><th style="width:6%">Satuan</th>
            <th style="width:7%" class="number">Stok Sistem</th><th style="width:7%" class="number">Stok Fisik</th><th style="width:7%" class="number">Selisih</th>
            <th style="width:17%">Petugas / Waktu</th><th style="width:23%">Catatan</th>
        </tr>
    </thead>
    <tbody>
        @foreach($rows as $index => $row)
            <tr>
                <td>{{ $index + 1 }}</td>
                <td><strong>{{ $row['item_name'] }}</strong><div class="muted small">{{ $row['item_code'] }} | {{ $row['reference'] }}</div></td>
                <td>{{ $row['warehouse'] }}</td><td>{{ $row['uom'] }}</td>
                <td class="number">{{ number_format($row['system_stock']) }}</td>
                <td class="number">{{ number_format($row['physical_stock']) }}</td>
                <td class="number {{ $row['variance'] < 0 ? 'negative' : ($row['variance'] > 0 ? 'positive' : '') }}">{{ $row['variance'] > 0 ? '+' : '' }}{{ number_format($row['variance']) }}</td>
                <td>{{ $row['creator'] }}<div class="muted small">{{ $row['date'] }}</div></td>
                <td>
                    @if($row['notes'])<div>{{ $row['notes'] }}</div>@endif
                    @if($row['document_notes'])<div class="muted small">Opname: {{ $row['document_notes'] }}</div>@endif
                    @if(!$row['notes'] && !$row['document_notes'])-@endif
                </td>
            </tr>
        @endforeach
    </tbody>
</table>
<div class="explanation">Selisih = stok fisik - stok sistem pada saat opname. Nilai negatif menunjukkan kekurangan; nilai positif menunjukkan kelebihan. Angka berasal dari hasil opname yang tersimpan, termasuk pemeriksaan berulang pada barang yang sama dalam satu periode.</div>
</body>
</html>
