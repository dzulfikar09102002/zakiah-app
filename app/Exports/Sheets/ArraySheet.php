<?php

namespace App\Exports\Sheets;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Satu sheet sederhana: judul, header tebal, baris array, dan format angka per kolom.
 */
class ArraySheet implements FromArray, ShouldAutoSize, WithColumnFormatting, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  array<int, string>  $headings
     * @param  array<int, array<int, mixed>>  $rows
     * @param  array<int, string>  $numberColumns  Indeks kolom (mulai 1) yang diberi format ribuan.
     * @param  array<int, string>  $textColumns  Indeks kolom (mulai 1) yang dipaksa teks (mis. SKU).
     */
    public function __construct(
        protected string $title,
        protected array $headings,
        protected array $rows,
        protected array $numberColumns = [],
        protected array $textColumns = [],
    ) {}

    public function title(): string
    {
        return mb_substr($this->title, 0, 31);
    }

    /**
     * @return array<int, string>
     */
    public function headings(): array
    {
        return $this->headings;
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function array(): array
    {
        return $this->rows;
    }

    /**
     * @return array<string, string>
     */
    public function columnFormats(): array
    {
        $formats = [];

        foreach ($this->numberColumns as $index) {
            $formats[Coordinate::stringFromColumnIndex($index)] = '#,##0';
        }

        foreach ($this->textColumns as $index) {
            $formats[Coordinate::stringFromColumnIndex($index)] = '@';
        }

        return $formats;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function styles(Worksheet $sheet): array
    {
        $sheet->freezePane('A2');

        return [1 => ['font' => ['bold' => true]]];
    }
}
