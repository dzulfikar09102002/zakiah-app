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
        protected bool $perLocation,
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
            ...($this->perLocation ? ['Lokasi'] : []),
            'Satuan',
            'Saldo Awal',
            'HPP Awal',
            'Nilai Awal',
            'Masuk',
            'Keluar',
            'Saldo Akhir',
            'HPP Akhir',
            'Nilai Akhir',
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
            ...($this->perLocation ? [$row['location_name']] : []),
            $row['product_unit_name'],
            $row['opening_qty'],
            $row['opening_hpp'],
            $row['opening_value'],
            $row['qty_in'],
            $row['qty_out'],
            $row['closing_qty'],
            $row['closing_hpp'],
            $row['closing_value'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function columnFormats(): array
    {
        $offset = $this->perLocation ? 1 : 0;
        $formats = ['B' => NumberFormat::FORMAT_TEXT];

        // Kolom angka mulai dari "Saldo Awal".
        foreach (range(6 + $offset, 13 + $offset) as $index) {
            $formats[Coordinate::stringFromColumnIndex($index)] = '#,##0';
        }

        return $formats;
    }
}
