<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Preventive Maintenance Dies — {{ $history->kode_barang }} — {{ optional($history->tanggal_checkup)->format('d M Y') }}</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { background: #e4e4e7; font-family: Arial, Helvetica, sans-serif; color: #000; font-size: 9px; }

        .no-print { text-align: center; padding: 12px 0; }
        .print-btn { background: #18181b; color: #fff; border: none; padding: 9px 28px; font-size: 14px; border-radius: 6px; cursor: pointer; }

        .sheet { width: 210mm; min-height: 297mm; margin: 0 auto 10px; background: #fff; padding: 8mm 9mm; }
        table { width: 100%; border-collapse: collapse; }
        td, th { border: 1px solid #000; padding: 2px 4px; vertical-align: middle; }
        th { font-weight: bold; text-align: center; background: #f2f2f2; }
        .c { text-align: center; }
        .b { font-weight: bold; }
        .nob td, .nob { border: none; }

        .head td { height: 22px; }
        .head .logo img { height: 34px; display: block; margin: 0 auto; }
        .title { font-size: 15px; font-weight: bold; text-align: center; letter-spacing: .5px; }
        .doc { font-size: 8px; }

        .info td { border: none; padding: 1.5px 2px; font-size: 9.5px; }
        .info .lbl { width: 30mm; font-weight: bold; }
        .info .val { border-bottom: 1px solid #000; }

        .sec { margin-top: 5px; }
        .sec-title { font-weight: bold; font-size: 10px; text-align: center; background: #d9d9d9; }

        .items td { font-size: 8.5px; }
        .items .no   { width: 7mm; text-align: center; }
        .items .chk  { width: 9mm; text-align: center; font-size: 11px; font-weight: bold; }
        .items .act  { width: 20mm; }
        .items .mas  { width: 30mm; }
        .items .ana  { width: 30mm; }
        .items .sub  { padding-left: 8px; color: #222; }
        .ng-row td { background: #fde8e8; }

        .sign td { height: 14px; text-align: center; }
        .sign .space td { height: 42px; }
        .foot { margin-top: 5px; font-size: 8px; font-style: italic; line-height: 1.5; }
        .circle { display: inline-block; padding: 0 5px; border: 1.5px solid #000; border-radius: 50%; }

        @media print {
            @page { size: A4 portrait; margin: 8mm 9mm; }
            body { background: #fff; }
            .no-print { display: none !important; }
            .sheet { width: auto; min-height: 0; margin: 0; padding: 0; page-break-after: always; }
            table.sec:not(.items), .foot { page-break-inside: avoid; break-inside: avoid; }
            .items tr td, .items tr th { page-break-inside: avoid; break-inside: avoid; }
            .sheet:last-child { page-break-after: auto; }
            .items tr { page-break-inside: avoid; }
            * { -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
        }
    </style>
</head>
<body>
@php
    $tgl      = optional($history->tanggal_checkup)->format('d/m/Y');
    $customer = optional($history->barang)->cust ?: '-';
    $jenis    = collect([optional($history->barang)->model, $history->nama])
                    ->map(fn ($v) => trim((string) $v))->filter(fn ($v) => $v !== '' && $v !== '-')
                    ->unique()->implode(' - ') ?: '-';
    $totalForm = $forms->count();
@endphp

<div class="no-print">
    <button class="print-btn" onclick="window.print()">🖨️ Print</button>
</div>

@forelse ($forms as $fi => $form)
<div class="sheet">
    {{-- ── HEADER ── --}}
    <table class="head">
        <tr>
            <td class="logo" rowspan="2" style="width:32mm"><img src="{{ asset('images/logostep.png') }}" alt="STEP"></td>
            <td class="title" rowspan="2">PREVENTIVE MAINTENANCE DIES</td>
            <td class="doc" style="width:38mm">No. Dokumen : PDD/FMR/11</td>
        </tr>
        <tr>
            <td class="doc">PT. SARI TAKAGI ELOK PRODUK</td>
        </tr>
    </table>

    <table class="info" style="margin-top:6px">
        <tr>
            <td class="lbl">JENIS DIES</td><td>:</td><td class="val">{{ $jenis }}</td>
            <td style="width:6mm"></td>
            <td class="lbl">PART NO</td><td>:</td><td class="val">{{ $history->kode_barang }}</td>
        </tr>
        <tr>
            <td class="lbl">MILIK</td><td>:</td><td class="val">Eksternal (Konsumen)</td>
            <td></td>
            <td class="lbl">PROSES NO</td><td>:</td><td class="val">{{ $form['proses'] }}</td>
        </tr>
        <tr>
            <td class="lbl">TANGGAL PENGECEKAN</td><td>:</td><td class="val">{{ $tgl }}</td>
            <td></td>
            <td class="lbl">CUSTOMER</td><td>:</td><td class="val">{{ $customer }}</td>
        </tr>
        <tr>
            <td class="lbl">QTY STROKE TERAKHIR</td><td>:</td><td class="val">&nbsp;</td>
            <td></td>
            <td class="lbl">HASIL</td><td>:</td><td class="val">OK: {{ $form['ok'] }} &nbsp; NG: {{ $form['ng'] }} &nbsp; (Form {{ $fi + 1 }}/{{ $totalForm }})</td>
        </tr>
    </table>

    {{-- ── ITEM PENGECEKAN ── --}}
    <table class="items sec">
        <tr><td colspan="7" class="sec-title">ITEM PENGECEKAN DIES</td></tr>
        <tr>
            <th rowspan="2" class="no">NO</th>
            <th rowspan="2">ITEM PENGECEKAN</th>
            <th rowspan="2" class="act">ACTUAL</th>
            <th colspan="2">KONDISI</th>
            <th rowspan="2" class="mas">MASALAH</th>
            <th rowspan="2" class="ana">ANALISA PENYEBAB</th>
        </tr>
        <tr><th class="chk">OK</th><th class="chk">NG</th></tr>

        @foreach ($form['items'] as $it)
            @php $isNg = $it['status'] === 'ng'; @endphp
            <tr class="{{ $isNg ? 'ng-row' : '' }}">
                <td class="no b">{{ $it['poin'] }}</td>
                <td>
                    <div class="b">{{ $it['title'] }}</div>
                    @foreach ($it['subs'] as $sub)
                        <div class="sub">{{ $sub }}</div>
                    @endforeach
                </td>
                <td class="act">{{ $isNg ? '' : $it['catatan'] }}</td>
                <td class="chk">{{ $isNg ? '' : '✓' }}</td>
                <td class="chk">{{ $isNg ? '✓' : '' }}</td>
                <td class="mas">{{ $isNg ? ($it['catatan'] ?: $it['problem']) : '' }}</td>
                <td class="ana">{{ $isNg ? $it['action'] : '' }}</td>
            </tr>
        @endforeach
    </table>

    {{-- ── TINDAKAN & SPARE PART ── --}}
    @php
        $ngItems = collect($form['items'])->where('status', 'ng')->values();
        $parts   = $form['parts']->concat($fi === 0 ? $standaloneParts : collect());
    @endphp
    <table class="sec">
        <tr>
            <td colspan="2" class="sec-title" style="width:60%">TINDAKAN PERAWATAN &amp; PERBAIKAN DIES</td>
            <td colspan="2" class="sec-title">CATATAN PEMAKAIAN SPARE PART</td>
        </tr>
        <tr>
            <th style="width:7mm">NO</th><th>URAIAN</th>
            <th>NAMA PART</th><th style="width:12mm">QTY</th>
        </tr>
        @php
            $tindakan = $ngItems->map(fn ($n) => 'Poin ' . $n['poin'] . ' — ' . $n['title'] . ($n['action'] ? ' : ' . $n['action'] : '') . ($n['catatan'] ? ' (' . $n['catatan'] . ')' : ''))->values();
            if ($fi === 0 && $history->catatan_umum) { $tindakan->prepend($history->catatan_umum); }
            $rows = max(2, $tindakan->count(), $parts->count());
        @endphp
        @for ($r = 0; $r < $rows; $r++)
            <tr>
                <td class="c">{{ isset($tindakan[$r]) ? $r + 1 : '' }}</td>
                <td style="white-space:pre-line">{{ $tindakan[$r] ?? '' }}&nbsp;</td>
                <td>{{ isset($parts[$r]) ? $parts[$r]->nama_part . ' (' . $parts[$r]->kode_part . ')' : '' }}</td>
                <td class="c">{{ isset($parts[$r]) ? $parts[$r]->quantity_used : '' }}</td>
            </tr>
        @endfor
    </table>

    {{-- ── BURRY ── --}}
    <table class="sec">
        <tr><td colspan="6" class="sec-title">PENANGANAN PROBLEM BURRY (PROSES GERINDING)</td></tr>
        <tr>
            <th>ITEM</th><th>PROSES GRINDING</th><th>SHIM UP</th><th style="width:18mm">STATUS OK/NG</th>
            <th>STANDARD PENEMPATAN DIES</th><th>KETERANGAN</th>
        </tr>
        @for ($r = 0; $r < 2; $r++)
            <tr><td>&nbsp;</td><td></td><td></td><td></td><td></td><td></td></tr>
        @endfor
    </table>

    {{-- ── KESIMPULAN & TANDA TANGAN ── --}}
    <table class="sec">
        <tr>
            <td rowspan="3" style="width:45%; vertical-align:top">
                <span class="b">KESIMPULAN :</span><br>
                Dies dinyatakan
                <span class="{{ $form['ng'] ? '' : 'circle' }}">OK</span> /
                <span class="{{ $form['ng'] ? 'circle' : '' }}">NG</span>
            </td>
            <td class="c b">Disetujui oleh</td><td class="c b">DiCheck oleh</td><td class="c b">Diperiksa oleh</td>
        </tr>
        <tr style="height:42px"><td></td><td></td><td></td></tr>
        <tr><td class="c">Section Chief</td><td class="c">Leader</td><td class="c">Operator</td></tr>
    </table>

    {{-- ── SERAH TERIMA ── --}}
    <table class="sec">
        <tr><td colspan="6" class="sec-title">SERAH TERIMA DIES HASIL PERAWATAN &amp; PERBAIKAN</td></tr>
        <tr>
            <th>TANGGAL PENYERAHAN</th><th>DIES DI SERAHKAN (MTC)</th><th>DIES DI TERIMA (PROD)</th>
            <th>KONDISI DIES/PART SETELAH TRIAL</th><th>CHECK KWALITAS PART (QC)</th><th>WAKTU</th>
        </tr>
        <tr style="height:34px">
            <td class="c">{{ optional($history->waktu_selesai)->format('d/m/Y') }}</td>
            <td></td><td></td>
            <td class="c">OK / NG</td>
            <td></td>
            <td class="c">{{ optional($history->mulai_perbaikan)->format('H:i') }} – {{ optional($history->waktu_selesai)->format('H:i') }}<br>({{ $history->durasi_display }})</td>
        </tr>
    </table>

    <div class="foot">
        *Berikan tanda (v) pada kolom kondisi hasil pengecekan dies apakah OK atau NG, dan lingkari kondisi dies setelah trial yang dipilih.<br>
        *Pastikan untuk penempatan tidak langsung di lantai (minimal ada alas matras rubber atau palet).
    </div>
</div>
@empty
<div class="sheet"><p style="font-size:13px">Tidak ada detail poin checkup untuk history ini.</p></div>
@endforelse

<script>
    window.addEventListener('load', function () { setTimeout(function () { window.print(); }, 300); });
</script>
</body>
</html>
