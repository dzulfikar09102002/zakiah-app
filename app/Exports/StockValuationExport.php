<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

class StockValuationExport implements FromCollection, ShouldAutoSize, WithColumnFormatting, WithHeadings, WithMapping
{
    public function __construct(
        protected Collection $rows,
    ) {}

    public function collection(): Collection
    {
        return $this->rows;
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
            $formats[Coordinate::stringFromColumnIndex($index)] = '#,##0';
        }

        return $formats;
    }
}
