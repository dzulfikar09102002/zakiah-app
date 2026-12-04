<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * Satu file Excel berisi beberapa sheet yang sudah disiapkan (mis. ArraySheet).
 */
class MultiSheetExport implements WithMultipleSheets
{
    /**
     * @param  array<int, object>  $sheets
     */
    public function __construct(
        protected array $sheets,
    ) {}

    /**
     * @return array<int, object>
     */
    public function sheets(): array
    {
        return $this->sheets;
    }
}
