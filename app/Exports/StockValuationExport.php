<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithCustomStartCell;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

/**
 * Laporan Nilai Stok siap baca untuk akuntansi: judul + keterangan filter di atas,
 * rincian per item, dan baris TOTAL (rumus SUM) yang sama dengan kartu ringkasan di web.
 */
class StockValuationExport implements FromCollection, ShouldAutoSize, WithColumnFormatting, WithCustomStartCell, WithEvents, WithHeadings, WithMapping, WithStrictNullComparison, WithTitle
{
    private const LAST_COLUMN = 'M';

    /**
     * Kolom yang dijumlah di baris TOTAL (HPP & harga jual per unit tidak dijumlah).
     */
    private const TOTAL_COLUMNS = ['F', 'G', 'H', 'I', 'J', 'K', 'M'];

    /**
     * @param  array<string, string>  $meta  Keterangan di atas tabel, mis. ['Lokasi' => 'Semua lokasi'].
     */
    public function __construct(
        protected Collection $rows,
        protected array $meta = [],
    ) {}

    public function collection(): Collection
    {
        return $this->rows;
    }

    public function title(): string
    {
        return 'Nilai Stok';
    }

    /**
     * Baris 1 judul, lalu satu baris per keterangan, satu baris kosong, baru header tabel.
     */
    public function startCell(): string
    {
        return 'A'.$this->headerRow();
    }

    private function headerRow(): int
    {
        return count($this->meta) + 3;
    }

    /**
     * @return array<int, string>
     */
    public function headings(): array
    {
        return [
            'Produk',
            'SKU',
            'Kategori',
            'Satuan',
            'HPP',
            'Saldo Awal',
            'Nilai Awal',
            'Masuk',
            'Keluar',
            'Saldo Akhir',
            'Nilai Akhir',
            'Harga Jual',
            'Nilai Jual Akhir',
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<int, mixed>
     */
    public function map($row): array
    {
        return [
            $row['product_name'],
            (string) $row['product_sku'],
            $row['category_name'] ?? '-',
            $row['product_unit_name'],
            $row['hpp'],
            $row['opening_qty'],
            $row['opening_value'],
            $row['qty_in'],
            $row['qty_out'],
            $row['closing_qty'],
            $row['closing_value'],
            $row['sell_price'],
            $row['closing_sell_value'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function columnFormats(): array
    {
        $formats = ['B' => NumberFormat::FORMAT_TEXT];

        // Kolom angka: "HPP" (E) s/d "Nilai Jual Akhir" (M).
        foreach (range(5, 13) as $index) {
            $formats[Coordinate::stringFromColumnIndex($index)] = '#,##0;[Red]-#,##0';
        }

        return $formats;
    }

    /**
     * @return array<class-string, callable>
     */
    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $sheet = $event->sheet->getDelegate();
                $last = self::LAST_COLUMN;
                $headerRow = $this->headerRow();
                $firstDataRow = $headerRow + 1;
                $lastDataRow = $headerRow + $this->rows->count();
                $totalRow = $lastDataRow + 1;

                // Judul + keterangan: digabung selebar tabel agar tidak melebarkan kolom A.
                $sheet->setCellValue('A1', 'Laporan Nilai Stok');
                $sheet->mergeCells("A1:{$last}1");
                $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);

                $row = 2;
                foreach ($this->meta as $label => $value) {
                    $sheet->setCellValue("A{$row}", "{$label}: {$value}");
                    $sheet->mergeCells("A{$row}:{$last}{$row}");
                    $row++;
                }

                $sheet->getStyle("A{$headerRow}:{$last}{$headerRow}")->applyFromArray([
                    'font' => ['bold' => true],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E2E8F0']],
                    'borders' => ['bottom' => ['borderStyle' => Border::BORDER_THIN]],
                ]);

                // Baris TOTAL memakai rumus supaya tetap benar bila akuntansi memfilter/mengubah data.
                $sheet->setCellValue("A{$totalRow}", 'TOTAL ('.$this->rows->count().' item)');
                foreach (self::TOTAL_COLUMNS as $column) {
                    $sheet->setCellValue(
                        "{$column}{$totalRow}",
                        $lastDataRow >= $firstDataRow ? "=SUM({$column}{$firstDataRow}:{$column}{$lastDataRow})" : 0,
                    );
                }
                $sheet->getStyle("E{$totalRow}:{$last}{$totalRow}")->getNumberFormat()->setFormatCode('#,##0;[Red]-#,##0');
                $sheet->getStyle("A{$totalRow}:{$last}{$totalRow}")->applyFromArray([
                    'font' => ['bold' => true],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F1F5F9']],
                    'borders' => ['top' => ['borderStyle' => Border::BORDER_THIN]],
                ]);

                $sheet->freezePane('B'.$firstDataRow);
                $sheet->setAutoFilter("A{$headerRow}:{$last}{$lastDataRow}");
            },
        ];
    }
}
