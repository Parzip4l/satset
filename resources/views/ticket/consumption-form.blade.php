@php
    $fmtDate = function ($date) {
        if (blank($date)) {
            return '-';
        }

        try {
            $value = \Carbon\Carbon::parse($date);
        } catch (\Throwable $e) {
            return $date;
        }

        $days = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
        $months = [
            1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
            'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
        ];

        return $days[$value->dayOfWeek].' '.$value->format('d').' '.$months[(int) $value->format('n')].' '.$value->format('Y');
    };

    $fmtTime = function ($time) {
        if (blank($time)) {
            return '-';
        }

        try {
            return \Carbon\Carbon::parse($time)->format('H.i');
        } catch (\Throwable $e) {
            return $time;
        }
    };

    $text = fn ($value, $fallback = '-') => filled($value) ? $value : $fallback;
    $requesterDivision = $ticket->requester?->division?->name;
    $requesterSignature = data_get($payload, 'portal_signatures.requester', []);
    $portalRequesterUnit = data_get($requesterSignature, 'portal_qr_payload.signer.department')
        ?: data_get($requesterSignature, 'portal_qr_payload.signer.position')
        ?: data_get($requesterSignature, 'signer.department')
        ?: data_get($requesterSignature, 'signer.position');
    $unitName = $text(
        $portalRequesterUnit,
        data_get($payload, 'requester_department')
            ?: data_get($payload, 'requester_position')
            ?: data_get($payload, 'organizer_unit')
            ?: $requesterDivision
    );
    $consumptionType = strtolower((string) data_get($payload, 'consumption_type', ''));
    $needsOther = ! \Illuminate\Support\Str::contains($consumptionType, ['snack', 'makan', 'coffee']);
    $otherConsumption = $consumptionType === 'lainnya'
        ? data_get($payload, 'consumption_other')
        : data_get($payload, 'consumption_type');
    $requesterName = $text(data_get($payload, 'reporter_name'), $ticket->requester?->name ?: '-');
    $kadivName = $text($managerApproval?->approver?->name, data_get($payload, 'supervisor_name'));
    $bumApproval = $ticket->approvals
        ->sortBy('level')
        ->first(fn ($approval) => (int) $approval->level === 2);
    $bumOfficer = $text($bumApproval?->approver?->name, data_get($payload, 'bum_officer_name') ?: ($closedHistory?->user?->name ?: 'Bagian Umum'));
    $signatureQrUrl = function ($signature) {
        if (! $signature) {
            return null;
        }

        return data_get($signature, 'portal_qr_url');
    };
    $signatureQrInline = function ($signature) {
        if (! $signature) {
            return null;
        }

        $value = data_get($signature, 'portal_signature_url')
            ?: data_get($signature, 'portal_qr_payload');

        if (! $value) {
            return null;
        }

        if (is_array($value)) {
            $value = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            $svg = \SimpleSoftwareIO\QrCode\Facades\QrCode::format('svg')
                ->size(132)
                ->margin(2)
                ->errorCorrection('H')
                ->generate($value);
        } catch (\Throwable $e) {
            return null;
        }

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    };
    $signatureQrImage = fn ($signature) => $signatureQrInline($signature) ?: $signatureQrUrl($signature);
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Form Permintaan Kebutuhan Konsumsi {{ $ticket->ticket_no }}</title>
    <style>
        @page {
            size: A4 portrait;
            margin: 11mm;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: #eef2f5;
            color: #111;
            font-family: Arial, Helvetica, sans-serif;
            font-size: 13px;
            line-height: 1.28;
        }

        .toolbar {
            max-width: 210mm;
            margin: 18px auto;
            display: flex;
            justify-content: flex-end;
            gap: 8px;
        }

        .toolbar a,
        .toolbar button {
            border: 1px solid #b8c2cc;
            background: #fff;
            color: #1f2937;
            border-radius: 6px;
            padding: 9px 14px;
            font-weight: 700;
            font-size: 13px;
            text-decoration: none;
            cursor: pointer;
        }

        .toolbar .primary {
            background: #111827;
            border-color: #111827;
            color: #fff;
        }

        .page {
            width: 210mm;
            min-height: 297mm;
            margin: 0 auto 18px;
            background: #fff;
            padding: 11mm 10mm 12mm;
            box-shadow: 0 10px 30px rgba(15, 23, 42, .15);
        }

        .doc-table {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
        }

        .doc-table th,
        .doc-table td {
            border: 1px solid #111;
            padding: 6px 8px;
            vertical-align: middle;
        }

        .header-table {
            color: #7b7b7b;
        }

        .header-table td {
            border: 1px dotted #777;
            padding: 3px 8px;
        }

        .header-top-cell {
            height: 72px;
        }

        .logo-cell {
            text-align: center;
        }

        .logo-cell img {
            max-width: 230px;
            max-height: 60px;
        }

        .title-cell {
            text-align: center;
            font-size: 18px;
            font-weight: 700;
        }

        .meta-label {
            font-size: 13px;
            font-weight: 700;
        }

        .meta-value {
            font-size: 13px;
            font-weight: 500;
        }

        .header-meta {
            margin-bottom: 4mm;
        }

        .main-title {
            height: 40px;
            background: #e5e5e5;
            text-align: center;
            font-size: 18px;
            font-weight: 800;
            letter-spacing: 0;
        }

        .label-col {
            width: 24%;
            font-size: 15px;
            font-weight: 700;
            text-transform: uppercase;
        }

        .value-col {
            width: 76%;
            font-size: 14px;
            font-weight: 600;
        }

        .request-table td {
            height: 30px;
        }

        .needs-row td {
            min-height: 76px;
        }

        .checkbox-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            column-gap: 22px;
            row-gap: 12px;
            padding: 8px 0;
            font-size: 15px;
            font-weight: 700;
            text-transform: uppercase;
        }

        .checkline {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            min-height: 20px;
            min-width: 0;
            line-height: 1.2;
        }

        .check-label {
            display: block;
            min-width: 0;
            overflow-wrap: anywhere;
            word-break: normal;
        }

        .box {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex: 0 0 16px;
            width: 16px;
            height: 16px;
            border: 1.5px solid #111;
            font-size: 13px;
            line-height: 1;
            font-weight: 700;
        }

        .evidence {
            margin: 3px 0 25px 2px;
            font-size: 14px;
        }

        .evidence-title {
            font-weight: 700;
            margin-bottom: 4px;
        }

        .evidence ol {
            margin: 0;
            padding-left: 26px;
        }

        .evidence li {
            padding-left: 4px;
        }

        .sign-table th {
            height: 30px;
            background: #e5e5e5;
            text-align: center;
            font-size: 15px;
            font-weight: 700;
        }

        .sign-role {
            height: 30px;
            background: #e5e5e5;
            text-align: center;
            font-size: 15px;
            font-weight: 700;
        }

        .sign-space {
            height: 108px;
            text-align: center;
        }

        .sign-name {
            height: 30px;
            text-align: center;
            font-size: 14px;
            font-weight: 700;
        }

        .signature-qr-frame {
            position: relative;
            display: inline-flex;
            width: 94px;
            height: 94px;
            align-items: center;
            justify-content: center;
            background: #fff;
            border: 1px solid #e4c693;
            border-radius: 6px;
            padding: 5px;
        }

        .signature-qr {
            width: 82px;
            height: 82px;
            display: block;
            object-fit: contain;
        }

        .signature-qr-logo {
            position: absolute;
            left: 50%;
            top: 50%;
            width: 20px;
            height: 20px;
            transform: translate(-50%, -50%);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            background: #fff;
            border-radius: 999px;
            box-shadow: 0 0 0 3px #fff;
        }

        .signature-qr-logo img {
            max-width: 15px;
            max-height: 12px;
            display: block;
        }

        .signature-placeholder {
            color: #777;
            font-size: 11px;
            line-height: 1.2;
        }

        @media print {
            body {
                background: #fff;
            }

            .toolbar {
                display: none;
            }

            .page {
                width: auto;
                min-height: auto;
                margin: 0;
                padding: 0;
                box-shadow: none;
            }
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <a href="{{ route('ticket.show', $ticket) }}">Kembali</a>
        <a href="{{ route('ticket.consumption.form', [$ticket, 'download' => 1]) }}">Download HTML</a>
        <button type="button" class="primary" onclick="window.print()">Print / Save PDF</button>
    </div>

    <main class="page">
        <table class="doc-table header-table header-meta">
            <colgroup>
                <col style="width:19%">
                <col style="width:29%">
                <col style="width:24%">
                <col style="width:28%">
            </colgroup>
            <tr>
                <td colspan="2" class="logo-cell header-top-cell">
                    <img src="{{ asset('logo-lrtj.png') }}" alt="LRT Jakarta">
                </td>
                <td colspan="2" class="title-cell header-top-cell">Permintaan Kebutuhan Konsumsi</td>
            </tr>
            <tr>
                <td class="meta-label">Nomor Dokumen</td>
                <td class="meta-value">LRTJ-FR-BUM-003</td>
                <td class="meta-label">Dokumen Departemen</td>
                <td class="meta-value">BUM</td>
            </tr>
            <tr>
                <td class="meta-label">Tipe Dokumen</td>
                <td class="meta-value">Formulir</td>
                <td class="meta-label">Dokumen Divisi</td>
                <td class="meta-value">HCGA</td>
            </tr>
            <tr>
                <td class="meta-label">Nomor Revisi</td>
                <td class="meta-value">02</td>
                <td class="meta-label">Dokumen Direktorat</td>
                <td class="meta-value">DKB</td>
            </tr>
            <tr>
                <td class="meta-label">Tanggal Efektif</td>
                <td class="meta-value">14-Februari-2025</td>
                <td class="meta-label">Halaman</td>
                <td class="meta-value">Page 1 of 1</td>
            </tr>
        </table>

        <table class="doc-table request-table">
            <tr>
                <td colspan="2" class="main-title">PERMINTAAN KEBUTUHAN KONSUMSI</td>
            </tr>
            <tr>
                <td class="label-col">Nama</td>
                <td class="value-col">{{ $text($ticket->requester?->name) }}</td>
            </tr>
            <tr>
                <td class="label-col">Divisi / Departemen</td>
                <td class="value-col">{{ $text($unitName) }}</td>
            </tr>
            <tr>
                <td class="label-col">Hari / Tanggal</td>
                <td class="value-col">
                    {{ $fmtDate(data_get($payload, 'event_date')) }}
                    @if(filled(data_get($payload, 'event_end_date')) && data_get($payload, 'event_end_date') !== data_get($payload, 'event_date'))
                        - {{ $fmtDate(data_get($payload, 'event_end_date')) }}
                    @endif
                </td>
            </tr>
            <tr>
                <td class="label-col">Waktu</td>
                <td class="value-col">
                    {{ $fmtTime(data_get($payload, 'start_time')) }}
                    @if(filled(data_get($payload, 'end_time')))
                        - {{ $fmtTime(data_get($payload, 'end_time')) }}
                    @endif
                </td>
            </tr>
            <tr>
                <td class="label-col">Agenda</td>
                <td class="value-col">{{ $text(data_get($payload, 'activity_name')) }}</td>
            </tr>
            <tr>
                <td class="label-col">Jumlah Peserta</td>
                <td class="value-col">{{ $text(data_get($payload, 'participant_count')) }}</td>
            </tr>
            <tr class="needs-row">
                <td class="label-col">Kebutuhan<br>Konsumsi</td>
                <td class="value-col">
                    <div class="checkbox-grid">
                        <span class="checkline"><span class="box">{{ \Illuminate\Support\Str::contains($consumptionType, 'snack') ? 'V' : '' }}</span><span class="check-label">Snack</span></span>
                        <span class="checkline"><span class="box">{{ \Illuminate\Support\Str::contains($consumptionType, 'makan') ? 'V' : '' }}</span><span class="check-label">Makan</span></span>
                        <span class="checkline"><span class="box">{{ \Illuminate\Support\Str::contains($consumptionType, 'coffee') ? 'V' : '' }}</span><span class="check-label">Coffee</span></span>
                        <span class="checkline"><span class="box">{{ $needsOther ? 'V' : '' }}</span><span class="check-label">Lainnya: {{ $needsOther ? $text($otherConsumption) : '' }}</span></span>
                    </div>
                </td>
            </tr>
        </table>

        <div class="evidence">
            <div class="evidence-title">Bukti yang harus dilampirkan setelah pelaksanaan :</div>
            <ol>
                <li>MoM / Materi acara</li>
                <li>Daftar hadir (absensi)</li>
                <li>Foto acara</li>
            </ol>
        </div>

        <table class="doc-table sign-table">
            <tr>
                <th>DIBUAT</th>
                <th>DISETUJUI</th>
                <th>DIPERIKSA</th>
            </tr>
            <tr>
                <td class="sign-role">PEMOHON</td>
                <td class="sign-role">KADIV PEMOHON</td>
                <td class="sign-role">BAGIAN UMUM</td>
            </tr>
            <tr>
                <td class="sign-space">
                    @if($qr = $signatureQrImage($requesterSignature))
                        <span class="signature-qr-frame">
                            <img class="signature-qr" src="{{ $qr }}" alt="QR Portal Pemohon">
                            <span class="signature-qr-logo"><img src="{{ asset('assets/images/logo-esign.png') }}" alt=""></span>
                        </span>
                    @else
                        <span class="signature-placeholder">QR Portal<br>belum tersedia</span>
                    @endif
                </td>
                <td class="sign-space">
                    @if($qr = $signatureQrImage($managerApproval))
                        <span class="signature-qr-frame">
                            <img class="signature-qr" src="{{ $qr }}" alt="QR Portal Kadiv Pemohon">
                            <span class="signature-qr-logo"><img src="{{ asset('assets/images/logo-esign.png') }}" alt=""></span>
                        </span>
                    @else
                        <span class="signature-placeholder">QR Portal<br>belum tersedia</span>
                    @endif
                </td>
                <td class="sign-space">
                    @if($qr = $signatureQrImage($bumApproval))
                        <span class="signature-qr-frame">
                            <img class="signature-qr" src="{{ $qr }}" alt="QR Portal Bagian Umum">
                            <span class="signature-qr-logo"><img src="{{ asset('assets/images/logo-esign.png') }}" alt=""></span>
                        </span>
                    @else
                        <span class="signature-placeholder">QR Portal<br>belum tersedia</span>
                    @endif
                </td>
            </tr>
            <tr>
                <td class="sign-name">{{ $requesterName }}</td>
                <td class="sign-name">{{ $kadivName }}</td>
                <td class="sign-name">{{ $text($bumOfficer) }}</td>
            </tr>
        </table>
    </main>
</body>
</html>
