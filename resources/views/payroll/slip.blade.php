<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8" />
    <title>Slip Gaji - {{ $employee->nama }}</title>
    <style>
        body {
            font-family: Arial, Helvetica, sans-serif;
            font-size: 12px;
            padding: 20px;
            max-width: 800px;
            margin: 0 auto;
            color: #000;
        }
        .row { display: flex; }
        .col-left { width: 50%; padding-right: 20px; }
        .col-right { width: 50%; padding-left: 20px; }
        table { border-collapse: collapse; width: 100%; }
        td, th { padding: 3px 5px; vertical-align: top; }
        .text-left { text-align: left; }
        .text-right { text-align: right; }
        .bold { font-weight: bold; }
        .border-top td { border-top: 1px solid #000; }
        .sep { width: 10px; }
        .cur { width: 24px; text-align: left; }
        .amount { text-align: right; white-space: nowrap; }
        thead th, .section-title { border-bottom: 1px solid #000; }
        @page { size: portrait; margin: 10mm; }
        @media print {
            body { padding: 0; }
            .no-print { display: none; }
        }
    </style>
</head>
<body>
    <div style="margin-bottom: 20px;">
        <img src="{{ asset('assets/images/logo_2.png') }}" width="250" alt="Logo" />
        <br />
        <b>PUSAKA MITRA RAYA</b><br />
        <b>SLIP GAJI</b><br />
        <b>PERIODE </b>{{ $periode }}
    </div>

    <div class="row" style="margin-bottom: 20px;">
        <div class="col-left">
            <table>
                <tr>
                    <td class="text-left">NAMA</td>
                    <td class="sep">:</td>
                    <td class="text-left">{{ $employee->nama ?: '-' }}</td>
                </tr>
                <tr>
                    <td class="text-left">NIP</td>
                    <td class="sep">:</td>
                    <td class="text-left">{{ $employee->nip ?: '-' }}</td>
                </tr>
                <tr>
                    <td class="text-left">TGL MASUK</td>
                    <td class="sep">:</td>
                    <td class="text-left">{{ $tanggalMasuk }}</td>
                </tr>
            </table>
        </div>
        <div class="col-right">
            <table>
                <tr>
                    <td class="text-left">STATUS</td>
                    <td class="sep">:</td>
                    <td class="text-left">{{ $statusPegawai ?: '-' }}</td>
                </tr>
                <tr>
                    <td class="text-left">JABATAN</td>
                    <td class="sep">:</td>
                    <td class="text-left">{{ $employee->jabatan?->name ?: '-' }}</td>
                </tr>
                <tr>
                    <td class="text-left">KANTOR</td>
                    <td class="sep">:</td>
                    <td class="text-left">{{ $employee->kantorCabang?->name ?: '-' }}</td>
                </tr>
            </table>
        </div>
    </div>

    <div class="row" style="margin-top: 20px;">
        <div class="col-left">
            <table>
                <tr>
                    <th class="text-left section-title" colspan="4">PENDAPATAN</th>
                </tr>
                @foreach ($pendapatan as $item)
                    <tr>
                        <td class="text-left">{{ $item['label'] }}</td>
                        <td class="sep">:</td>
                        <td class="cur">Rp</td>
                        <td class="amount">{{ $rupiah($item['value']) }}</td>
                    </tr>
                @endforeach
            </table>
        </div>
        <div class="col-right">
            <table>
                <tr>
                    <th class="text-left section-title" colspan="4">POTONGAN</th>
                </tr>
                @foreach ($potongan as $item)
                    <tr>
                        <td class="text-left">{{ $item['label'] }}</td>
                        <td class="sep">:</td>
                        <td class="cur">Rp</td>
                        <td class="amount">{{ $rupiah($item['value']) }}</td>
                    </tr>
                @endforeach
            </table>
        </div>
    </div>

    @if (count($tunjangan) > 0)
        <div class="row" style="margin-top: 20px;">
            <div class="col-left">
                <table>
                    <tr>
                        <th class="text-left section-title" colspan="4">TUNJANGAN PERUSAHAAN</th>
                    </tr>
                    @foreach ($tunjangan as $item)
                        <tr>
                            <td class="text-left">{{ $item['jenis'] }}</td>
                            <td class="sep">:</td>
                            <td class="cur">Rp</td>
                            <td class="amount">{{ $rupiah($item['perusahaan']) }}</td>
                        </tr>
                    @endforeach
                </table>
            </div>
            <div class="col-right">
                <table>
                    <tr>
                        <th class="text-left section-title" colspan="4">POTONGAN TUNJANGAN</th>
                    </tr>
                    @foreach ($tunjangan as $item)
                        <tr>
                            <td class="text-left">{{ $item['jenis'] }}</td>
                            <td class="sep">:</td>
                            <td class="cur">Rp</td>
                            <td class="amount">{{ $rupiah($item['perusahaan'] + $item['karyawan']) }}</td>
                        </tr>
                    @endforeach
                </table>
            </div>
        </div>
    @endif

    <div style="margin-top: 30px;">
        <table>
            <tr>
                <td class="text-left bold">TOTAL PENDAPATAN</td>
                <td class="sep">:</td>
                <td class="cur">Rp</td>
                <td class="amount">{{ $rupiah($totalPendapatan) }}</td>
            </tr>
            <tr>
                <td class="text-left bold">TOTAL POTONGAN</td>
                <td class="sep">:</td>
                <td class="cur">Rp</td>
                <td class="amount">{{ $rupiah($totalPotongan) }}</td>
            </tr>
            <tr class="border-top">
                <td class="text-left bold">GAJI DITERIMA</td>
                <td class="sep">:</td>
                <td class="cur bold">Rp</td>
                <td class="amount bold">{{ $rupiah($gajiBersih) }}</td>
            </tr>
        </table>
    </div>

    <div style="margin-top: 40px; text-align: right;">
        <p>Diterima oleh,</p>
        <br /><br /><br />
        <p>{{ $employee->nama }}</p>
    </div>

    @if ($autoPrint)
        <script>
            window.addEventListener('load', function () {
                window.print();
            });
        </script>
    @endif
</body>
</html>
