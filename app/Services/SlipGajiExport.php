<?php

namespace App\Services;

use Dompdf\Adapter\CPDF;
use Dompdf\Dompdf;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Builds the bulk pay slip downloads (all employees of one payroll) as PDF and Excel.
 *
 * Input is the array PayrollController::slipData() produces for each employee, the same
 * data the single slip view (resources/views/payroll/slip.blade.php) prints, and both
 * layouts follow that view.
 *
 * The PDF is drawn straight onto dompdf's CPDF canvas instead of rendering the HTML view:
 * dompdf keeps the whole layout tree in memory (about 2.5 MB per slip page), so a payroll
 * of 140+ employees would blow past the 256 MB PHP memory limit on the server.
 */
class SlipGajiExport
{
    private const MARGIN = 36;

    private const FONT_SIZE = 9;

    private const LINE = 13.5;

    public function __construct(
        private string $companyName,
        private string $logoPath,
    ) {}

    public function pdf(array $slips): string
    {
        $dompdf = new Dompdf;
        $canvas = new CPDF('a4', 'portrait', $dompdf);
        $fonts = [
            'normal' => $dompdf->getFontMetrics()->getFont('helvetica'),
            'bold' => $dompdf->getFontMetrics()->getFont('helvetica', 'bold'),
        ];

        foreach (array_values($slips) as $index => $slip) {
            if ($index > 0) {
                $canvas->new_page();
            }
            $this->drawSlip($canvas, $fonts, $slip);
        }

        return $canvas->output();
    }

    private function drawSlip(CPDF $canvas, array $fonts, array $slip): void
    {
        $left = self::MARGIN;
        $right = $canvas->get_width() - self::MARGIN;
        $width = $right - $left;
        $colWidth = ($width - 30) / 2;
        $colRight = $left + $colWidth + 30;
        $rupiah = fn ($value) => number_format((float) $value, 0, ',', '.');

        $text = function (float $x, float $y, string $value, bool $bold = false, string $align = 'left') use ($canvas, $fonts) {
            $font = $fonts[$bold ? 'bold' : 'normal'];
            if ($align === 'right') {
                $x -= $canvas->get_text_width($value, $font, self::FONT_SIZE);
            }
            $canvas->text($x, $y, $value, $font, self::FONT_SIZE);
        };
        $rule = fn (float $x1, float $x2, float $y) => $canvas->line($x1, $y, $x2, $y, [0, 0, 0], 0.75);

        // Label ":" "Rp" amount, laid out like the slip view's 4-column tables.
        $amountLine = function (float $x, float $w, float $y, string $label, float $value, bool $boldLabel = false, bool $boldAmount = false) use ($text, $rupiah) {
            $text($x + 3, $y, $label, $boldLabel);
            $text($x + $w * 0.62, $y, ':');
            $text($x + $w * 0.68, $y, 'Rp', $boldAmount);
            $text($x + $w - 3, $y, $rupiah($value), $boldAmount, 'right');
        };

        $y = self::MARGIN;

        if (is_file($this->logoPath)) {
            [$logoWidth, $logoHeight] = getimagesize($this->logoPath);
            $drawWidth = 187.5;
            $drawHeight = $drawWidth * $logoHeight / max(1, $logoWidth);
            $canvas->image($this->logoPath, $left, $y, $drawWidth, $drawHeight);
            $y += $drawHeight + 6;
        }

        $text($left, $y, $this->companyName, true);
        $text($left, $y += 11, 'SLIP GAJI', true);
        $text($left, $y += 11, 'PERIODE', true);
        $text($left + $canvas->get_text_width('PERIODE ', $fonts['bold'], self::FONT_SIZE), $y, $slip['periode']);
        $y += 11 + 18;

        $employee = $slip['employee'];
        $identitas = [
            ['NAMA', $employee->nama ?: '-', 'STATUS', $slip['statusPegawai'] ?: '-'],
            ['NIP', $employee->nip ?: '-', 'JABATAN', $employee->jabatan?->name ?: '-'],
            ['TGL MASUK', $slip['tanggalMasuk'], 'KANTOR', $employee->kantorCabang?->name ?: '-'],
        ];
        foreach ($identitas as [$labelKiri, $nilaiKiri, $labelKanan, $nilaiKanan]) {
            foreach ([[$left, $labelKiri, $nilaiKiri], [$colRight, $labelKanan, $nilaiKanan]] as [$x, $label, $value]) {
                $text($x + 3, $y, $label);
                $text($x + $colWidth * 0.36, $y, ':');
                $text($x + $colWidth * 0.40, $y, (string) $value);
            }
            $y += self::LINE;
        }
        $y += 16;

        // Two side-by-side sections (left/right) with an underlined title.
        $sections = function (float $y, string $titleLeft, array $rowsLeft, string $titleRight, array $rowsRight) use ($left, $colRight, $colWidth, $text, $rule, $amountLine) {
            $text($left + 3, $y, $titleLeft, true);
            $text($colRight + 3, $y, $titleRight, true);
            $rule($left, $left + $colWidth, $y + 11.5);
            $rule($colRight, $colRight + $colWidth, $y + 11.5);
            $y += self::LINE + 2;

            for ($i = 0; $i < max(count($rowsLeft), count($rowsRight)); $i++) {
                if (isset($rowsLeft[$i])) {
                    $amountLine($left, $colWidth, $y, $rowsLeft[$i][0], $rowsLeft[$i][1]);
                }
                if (isset($rowsRight[$i])) {
                    $amountLine($colRight, $colWidth, $y, $rowsRight[$i][0], $rowsRight[$i][1]);
                }
                $y += self::LINE;
            }

            return $y;
        };

        $pairs = fn (array $items) => array_map(fn ($item) => [$item['label'], $item['value']], $items);
        $y = $sections($y, 'PENDAPATAN', $pairs($slip['pendapatan']), 'POTONGAN', $pairs($slip['potongan'])) + 16;

        if (count($slip['tunjangan']) > 0) {
            $y = $sections(
                $y,
                'TUNJANGAN PERUSAHAAN',
                array_map(fn ($item) => [$item['jenis'], $item['perusahaan']], $slip['tunjangan']),
                'POTONGAN TUNJANGAN',
                array_map(fn ($item) => [$item['jenis'], $item['perusahaan'] + $item['karyawan']], $slip['tunjangan']),
            ) + 16;
        }

        $y += 6;
        $amountLine($left, $width, $y, 'TOTAL PENDAPATAN', $slip['totalPendapatan'], true);
        $y += self::LINE;
        $amountLine($left, $width, $y, 'TOTAL POTONGAN', $slip['totalPotongan'], true);
        $y += self::LINE;
        $rule($left, $right, $y);
        $y += 3;
        $amountLine($left, $width, $y, 'GAJI DITERIMA', $slip['gajiBersih'], true, true);
        $y += self::LINE + 30;

        $text($right, $y, 'Diterima oleh,', false, 'right');
        $text($right, $y + 55, (string) $employee->nama, false, 'right');
    }

    public function excel(array $slips): Spreadsheet
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Slip Gaji');
        $sheet->setShowGridlines(false);

        foreach (['A' => 30, 'B' => 2, 'C' => 4, 'D' => 14, 'E' => 4, 'F' => 30, 'G' => 2, 'H' => 4, 'I' => 14] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }

        $sheet->getPageSetup()
            ->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setOrientation(PageSetup::ORIENTATION_PORTRAIT)
            ->setFitToWidth(1)
            ->setFitToHeight(0);
        $sheet->getPageMargins()->setTop(0.4)->setBottom(0.4)->setLeft(0.4)->setRight(0.4);

        $slips = array_values($slips);
        $row = 1;
        foreach ($slips as $index => $slip) {
            $row = $this->writeSlip($sheet, $slip, $row);

            // Each slip prints on its own page.
            if ($index < count($slips) - 1) {
                $sheet->setBreak('A'.($row - 1), Worksheet::BREAK_ROW);
            }
        }

        $sheet->getPageSetup()->setPrintArea('A1:I'.max(1, $row - 1));

        return $spreadsheet;
    }

    /**
     * Write one pay slip starting at $row; returns the first free row after it.
     */
    private function writeSlip(Worksheet $sheet, array $slip, int $row): int
    {
        $amountFormat = '#,##0';
        $bold = ['font' => ['bold' => true]];
        $underline = ['borders' => ['bottom' => ['borderStyle' => Border::BORDER_THIN]]];

        // Label ":" "Rp" amount in either the left (A-D) or right (F-I) half.
        $line = function (int $row, string $side, string $label, float $value) use ($sheet, $amountFormat) {
            [$l, $s, $c, $a] = $side === 'left' ? ['A', 'B', 'C', 'D'] : ['F', 'G', 'H', 'I'];
            $sheet->setCellValue("{$l}{$row}", $label);
            $sheet->setCellValue("{$s}{$row}", ':');
            $sheet->setCellValue("{$c}{$row}", 'Rp');
            $sheet->setCellValue("{$a}{$row}", $value);
            $sheet->getStyle("{$a}{$row}")->getNumberFormat()->setFormatCode($amountFormat);
        };

        if (is_file($this->logoPath)) {
            $drawing = new Drawing;
            $drawing->setPath($this->logoPath);
            $drawing->setHeight(40);
            $drawing->setCoordinates("A{$row}");
            $drawing->setWorksheet($sheet);
            $sheet->getRowDimension($row)->setRowHeight(34);
            $row++;
        }

        $sheet->setCellValue("A{$row}", $this->companyName);
        $sheet->setCellValue('A'.($row + 1), 'SLIP GAJI');
        $sheet->setCellValue('A'.($row + 2), 'PERIODE '.$slip['periode']);
        $sheet->getStyle("A{$row}:A".($row + 2))->applyFromArray($bold);
        $row += 4;

        $employee = $slip['employee'];
        $identitas = [
            ['NAMA', $employee->nama ?: '-', 'STATUS', $slip['statusPegawai'] ?: '-'],
            ['NIP', $employee->nip ?: '-', 'JABATAN', $employee->jabatan?->name ?: '-'],
            ['TGL MASUK', $slip['tanggalMasuk'], 'KANTOR', $employee->kantorCabang?->name ?: '-'],
        ];
        foreach ($identitas as [$labelKiri, $nilaiKiri, $labelKanan, $nilaiKanan]) {
            $sheet->setCellValue("A{$row}", $labelKiri);
            $sheet->setCellValue("B{$row}", ':');
            // NIP and dates are text: keep leading zeros and the dd-mm-yyyy format.
            $sheet->setCellValueExplicit("C{$row}", (string) $nilaiKiri, DataType::TYPE_STRING);
            $sheet->setCellValue("F{$row}", $labelKanan);
            $sheet->setCellValue("G{$row}", ':');
            $sheet->setCellValueExplicit("H{$row}", (string) $nilaiKanan, DataType::TYPE_STRING);
            $row++;
        }
        $row++;

        $sheet->setCellValue("A{$row}", 'PENDAPATAN');
        $sheet->setCellValue("F{$row}", 'POTONGAN');
        $sheet->getStyle("A{$row}:D{$row}")->applyFromArray($bold + $underline);
        $sheet->getStyle("F{$row}:I{$row}")->applyFromArray($bold + $underline);
        $row++;
        $rows = max(count($slip['pendapatan']), count($slip['potongan']));
        for ($i = 0; $i < $rows; $i++) {
            if (isset($slip['pendapatan'][$i])) {
                $line($row + $i, 'left', $slip['pendapatan'][$i]['label'], $slip['pendapatan'][$i]['value']);
            }
            if (isset($slip['potongan'][$i])) {
                $line($row + $i, 'right', $slip['potongan'][$i]['label'], $slip['potongan'][$i]['value']);
            }
        }
        $row += $rows + 1;

        if (count($slip['tunjangan']) > 0) {
            $sheet->setCellValue("A{$row}", 'TUNJANGAN PERUSAHAAN');
            $sheet->setCellValue("F{$row}", 'POTONGAN TUNJANGAN');
            $sheet->getStyle("A{$row}:D{$row}")->applyFromArray($bold + $underline);
            $sheet->getStyle("F{$row}:I{$row}")->applyFromArray($bold + $underline);
            $row++;
            foreach ($slip['tunjangan'] as $item) {
                $line($row, 'left', $item['jenis'], $item['perusahaan']);
                $line($row, 'right', $item['jenis'], $item['perusahaan'] + $item['karyawan']);
                $row++;
            }
            $row++;
        }

        foreach ([['TOTAL PENDAPATAN', $slip['totalPendapatan']], ['TOTAL POTONGAN', $slip['totalPotongan']], ['GAJI DITERIMA', $slip['gajiBersih']]] as [$label, $value]) {
            $sheet->setCellValue("A{$row}", $label);
            $sheet->setCellValue("G{$row}", ':');
            $sheet->setCellValue("H{$row}", 'Rp');
            $sheet->setCellValue("I{$row}", $value);
            $sheet->getStyle("I{$row}")->getNumberFormat()->setFormatCode($amountFormat);
            $sheet->getStyle("A{$row}")->applyFromArray($bold);
            $row++;
        }
        $totalRow = $row - 1;
        $sheet->getStyle("A{$totalRow}:I{$totalRow}")->applyFromArray($bold + [
            'borders' => ['top' => ['borderStyle' => Border::BORDER_THIN]],
        ]);
        $row += 2;

        $sheet->setCellValue("I{$row}", 'Diterima oleh,');
        $sheet->getStyle("I{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $row += 4;
        $sheet->setCellValue("I{$row}", $employee->nama);
        $sheet->getStyle("I{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

        return $row + 2;
    }
}
