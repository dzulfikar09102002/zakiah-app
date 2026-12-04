<?php

namespace App\Services;

use App\Models\Location;
use App\Services\Concerns\PaginatesAggregatedRows;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Nilai Aset per Kategori untuk satu periode: saldo awal, masuk, keluar, saldo akhir
 * (qty & nilai HPP terakhir) dan estimasi nilai jual saldo akhir.
 *
 * Perhitungan saldo & nilai sama persis dengan Laporan Nilai Stok (StockValuationReportService),
 * hanya dikelompokkan per kategori, sehingga total kedua laporan selalu cocok.
 */
class AssetCategoryService
{
    use PaginatesAggregatedRows;

    public const UNCATEGORIZED = 'Tanpa Kategori';

    private ?Collection $rows = null;

    public function __construct(
        protected StockValuationReportService $valuation,
    ) {}

    public function getLocationOptions(): Collection
    {
        return Location::query()
            ->where('entity_id', auth()->user()?->entity?->id)
            ->where('status', 'active')
            ->orderBy('name', 'asc')
            ->get()
            ->map(fn (Location $location) => [
                'label' => Str::title(Str::lower($location->name)),
                'value' => $location->id,
            ]);
    }

    /**
     * @return array{start_at: string, end_at: string}
     */
    public function periodDates(): array
    {
        return $this->valuation->periodDates();
    }

    public function periodLabel(): string
    {
        return $this->valuation->periodLabel();
    }

    public function getCategoryAssets(): LengthAwarePaginator
    {
        return $this->paginateRows($this->rows());
    }

    /**
     * Ringkasan dijumlah dari baris kategori yang sudah diambil (tanpa query kedua).
     *
     * @return array<string, int|string>
     */
    public function getAssetSummary(): array
    {
        $rows = $this->rows();

        return [
            'period_label' => $this->periodLabel(),
            'total_categories' => $rows->count(),
            'total_products' => (int) $rows->sum('total_products'),
            'opening_qty' => (int) $rows->sum('opening_qty'),
            'opening_value' => (int) $rows->sum('opening_value'),
            'qty_in' => (int) $rows->sum('qty_in'),
            'qty_out' => (int) $rows->sum('qty_out'),
            'closing_qty' => (int) $rows->sum('closing_qty'),
            'closing_value' => (int) $rows->sum('closing_value'),
            'closing_sell_value' => (int) $rows->sum('closing_sell_value'),
        ];
    }

    public function rows(): Collection
    {
        return $this->rows ??= $this->query()
            ->get()
            ->map(fn (object $row) => [
                'id' => $row->id === null ? null : (int) $row->id,
                'name' => $row->name ?? self::UNCATEGORIZED,
                'total_products' => (int) $row->total_products,
                'opening_qty' => (int) $row->opening_qty,
                'opening_value' => (int) $row->opening_value,
                'qty_in' => (int) $row->qty_in,
                'qty_out' => (int) $row->qty_out,
                'closing_qty' => (int) $row->closing_qty,
                'closing_value' => (int) $row->closing_value,
                'closing_sell_value' => (int) $row->closing_sell_value,
            ]);
    }

    private function query(): Builder
    {
        $openingQty = StockValuationReportService::OPENING_QTY;
        $closingQty = StockValuationReportService::CLOSING_QTY;
        $qtyIn = StockValuationReportService::QTY_IN;
        $qtyOut = StockValuationReportService::QTY_OUT;
        $hpp = StockValuationReportService::HPP;
        $sellPrice = StockValuationReportService::SELL_PRICE;

        return $this->valuation->ledgerQuery()
            ->when(request('search'), function (Builder $query, string $search) {
                $query->where(function (Builder $q) use ($search) {
                    $q->where('pc.name', 'like', "%{$search}%")
                        ->orWhere('pc.search_name', 'like', "%{$search}%");
                });
            })
            ->select(['pc.id', 'pc.name'])
            // Varian = produk yang punya stok atau mutasi pada periode/lokasi terpilih.
            ->selectRaw('COUNT(DISTINCT p.id) AS total_products')
            ->selectRaw("SUM({$openingQty}) AS opening_qty")
            ->selectRaw("SUM({$openingQty} * {$hpp}) AS opening_value")
            ->selectRaw("SUM({$qtyIn}) AS qty_in")
            ->selectRaw("SUM({$qtyOut}) AS qty_out")
            ->selectRaw("SUM({$closingQty}) AS closing_qty")
            ->selectRaw("SUM({$closingQty} * {$hpp}) AS closing_value")
            ->selectRaw("SUM({$closingQty} * {$sellPrice}) AS closing_sell_value")
            ->groupBy('pc.id', 'pc.name')
            ->havingRaw("SUM({$openingQty}) <> 0 OR SUM({$qtyIn}) <> 0 OR SUM({$qtyOut}) <> 0 OR SUM({$closingQty}) <> 0")
            ->orderBy('pc.name');
    }
}
