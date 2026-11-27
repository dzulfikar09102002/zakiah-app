<?php

namespace App\Services;

use App\Models\Location;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Laporan Nilai Stok per periode (rentang tanggal atau bulan): saldo awal, masuk, keluar,
 * saldo akhir (qty & nilai HPP).
 *
 * Saldo dihitung MUNDUR dari stok saat ini (product_location_stocks.stock), bukan maju dari
 * jumlah seluruh ledger, karena ledger product_stock_movements tidak sepenuhnya cocok dengan
 * stok aktual. Dengan cara ini saldo akhir bulan berjalan selalu sama dengan laporan Sisa Stok:
 *   saldo pada waktu T = stok sekarang − Σ(masuk − keluar) movement sejak T.
 *
 * Nilai memakai HPP per tanggal: rata-rata tertimbang harga beli barang masuk s/d tanggal itu
 * (rumus sama dengan ProductCogsCalculator). Produk tanpa catatan pembelian memakai HPP produk.
 */
class StockValuationReportService
{
    /**
     * resource_type movement yang dihitung sebagai barang masuk/pembelian untuk HPP.
     * Versi tanpa namespace ditulis oleh aplikasi lain yang memakai database yang sama.
     */
    public const PURCHASE_RESOURCE_TYPES = [
        'App\\Models\\Product',
        'App\\Models\\ProductImportService',
        'Product',
        'ProductImportService',
        'ManualImport',
    ];

    /**
     * Zona waktu kolom product_stock_movements.created_at (POS menyimpan dalam UTC).
     */
    public const STORAGE_TIMEZONE = 'UTC';

    public const REPORT_TIMEZONE = 'Asia/Jakarta';

    private ?Collection $rows = null;

    public function getLocationOptions(): Collection
    {
        return Location::query()
            ->where('entity_id', auth()->user()?->entity?->id)
            ->orderBy('name')
            ->get()
            ->map(fn (Location $location) => [
                'label' => Str::title(Str::lower($location->name)),
                'value' => $location->id,
            ]);
    }

    /**
     * Periode laporan dalam WIB: [awal hari start_at, awal hari setelah end_at).
     * Prioritas: start_at + end_at (Y-m-d), lalu month (Y-m), default bulan berjalan.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function period(): array
    {
        $startAt = $this->parseDate(request('start_at'));
        $endAt = $this->parseDate(request('end_at'));

        if ($startAt && $endAt) {
            if ($startAt->greaterThan($endAt)) {
                [$startAt, $endAt] = [$endAt, $startAt];
            }

            return [$startAt, $endAt->addDay()];
        }

        $month = (string) request('month', '');
        $start = preg_match('/^\d{4}-\d{2}$/', $month)
            ? CarbonImmutable::createFromFormat('!Y-m', $month, self::REPORT_TIMEZONE)->startOfMonth()
            : CarbonImmutable::now(self::REPORT_TIMEZONE)->startOfMonth();

        return [$start, $start->addMonth()];
    }

    /**
     * Tanggal awal & akhir (inklusif) untuk filter di halaman, format Y-m-d.
     *
     * @return array{start_at: string, end_at: string}
     */
    public function periodDates(): array
    {
        [$start, $end] = $this->period();

        return [
            'start_at' => $start->format('Y-m-d'),
            'end_at' => $end->subDay()->format('Y-m-d'),
        ];
    }

    public function isPerLocation(): bool
    {
        return request('mode') === 'location';
    }

    private function parseDate(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, self::REPORT_TIMEZONE);

        return $date && $date->format('Y-m-d') === $value ? $date : null;
    }

    public function getRows(): LengthAwarePaginator
    {
        $rows = $this->rows();
        $perPage = (int) request('per_page', 10);
        $page = LengthAwarePaginator::resolveCurrentPage();

        return new LengthAwarePaginator(
            $rows->forPage($page, $perPage)->values(),
            $rows->count(),
            $perPage,
            $page,
            [
                'path' => LengthAwarePaginator::resolveCurrentPath(),
                'query' => request()->query(),
            ],
        );
    }

    /**
     * @return array<string, int|string>
     */
    public function getSummary(): array
    {
        $rows = $this->rows();

        return [
            'period_label' => $this->periodLabel(),
            'total_rows' => $rows->count(),
            'opening_qty' => (int) $rows->sum('opening_qty'),
            'opening_value' => (int) $rows->sum('opening_value'),
            'qty_in' => (int) $rows->sum('qty_in'),
            'qty_out' => (int) $rows->sum('qty_out'),
            'closing_qty' => (int) $rows->sum('closing_qty'),
            'closing_value' => (int) $rows->sum('closing_value'),
        ];
    }

    public function rows(): Collection
    {
        return $this->rows ??= $this->query()
            ->get()
            ->map(fn ($row) => $this->transform($row));
    }

    /**
     * @return array<string, mixed>
     */
    private function transform(object $row): array
    {
        $openingQty = (int) $row->opening_qty;
        $closingQty = (int) $row->closing_qty;
        $openingHpp = (int) round((float) $row->opening_hpp);
        $closingHpp = (int) round((float) $row->closing_hpp);

        return [
            'product_name' => $row->product_name,
            'product_sku' => $row->product_sku,
            'category_name' => $row->category_name,
            'product_unit_name' => $row->product_unit_name,
            'location_name' => isset($row->location_name) ? Str::title(Str::lower($row->location_name)) : null,
            'opening_qty' => $openingQty,
            'opening_hpp' => $openingHpp,
            'opening_value' => $openingQty * $openingHpp,
            'qty_in' => (int) $row->qty_in,
            'qty_out' => (int) $row->qty_out,
            'closing_qty' => $closingQty,
            'closing_hpp' => $closingHpp,
            'closing_value' => $closingQty * $closingHpp,
        ];
    }

    private function query(): Builder
    {
        $entityId = auth()->user()?->entity?->id;
        $locationIds = $this->locationIds();
        [$startAt, $endAt] = $this->storageRange();
        $perLocation = $this->isPerLocation();

        // Movement sejak awal bulan, dipecah: di dalam bulan vs setelah bulan.
        $movements = DB::table('product_stock_movements')
            ->whereIn('location_id', $locationIds)
            ->where('created_at', '>=', $startAt)
            ->select('location_id', 'product_id', 'product_unit_id')
            ->selectRaw('SUM(CAST(stock_in AS SIGNED) - CAST(stock_out AS SIGNED)) AS net_from_start')
            ->selectRaw('SUM(CASE WHEN created_at < ? THEN stock_in ELSE 0 END) AS qty_in', [$endAt])
            ->selectRaw('SUM(CASE WHEN created_at < ? THEN stock_out ELSE 0 END) AS qty_out', [$endAt])
            ->selectRaw('SUM(CASE WHEN created_at >= ? THEN CAST(stock_in AS SIGNED) - CAST(stock_out AS SIGNED) ELSE 0 END) AS net_after_end', [$endAt])
            ->groupBy('location_id', 'product_id', 'product_unit_id');

        // HPP per tanggal: s/d awal bulan (saldo awal) dan s/d akhir bulan (saldo akhir).
        $hpp = DB::table('product_stock_movements')
            ->whereIn('resource_type', self::PURCHASE_RESOURCE_TYPES)
            ->whereColumn('stock_in', '>', 'stock_out')
            ->where('created_at', '<', $endAt)
            ->whereIn('product_id', fn (Builder $q) => $q->select('id')->from('products')->where('entity_id', $entityId))
            ->select('product_id')
            ->selectRaw(
                'SUM(CASE WHEN created_at < ? THEN CAST(buying_price AS SIGNED) * stock_in END)'
                .' / NULLIF(SUM(CASE WHEN created_at < ? THEN stock_in END), 0) AS hpp_open',
                [$startAt, $startAt]
            )
            ->selectRaw('SUM(CAST(buying_price AS SIGNED) * stock_in) / NULLIF(SUM(stock_in), 0) AS hpp_close')
            ->groupBy('product_id');

        // Stok sekarang per lokasi/produk/satuan. Dijumlah dulu karena bisa ada baris ganda
        // (lihat DuplicateLocationStockTest); tanpa ini movement ikut terhitung berkali-kali.
        $stocks = DB::table('product_location_stocks')
            ->whereNull('deleted_at')
            ->whereIn('location_id', $locationIds)
            ->select('location_id', 'product_id', 'product_unit_id')
            ->selectRaw('SUM(CAST(stock AS SIGNED)) AS stock')
            ->groupBy('location_id', 'product_id', 'product_unit_id');

        $openingQty = 'SUM(pls.stock - COALESCE(m.net_from_start, 0))';
        $qtyIn = 'SUM(COALESCE(m.qty_in, 0))';
        $qtyOut = 'SUM(COALESCE(m.qty_out, 0))';
        $closingQty = 'SUM(pls.stock - COALESCE(m.net_after_end, 0))';

        $query = DB::query()
            ->fromSub($stocks, 'pls')
            ->join('products as p', 'p.id', '=', 'pls.product_id')
            ->join('product_units as pu', 'pu.id', '=', 'pls.product_unit_id')
            ->leftJoin('product_categories as pc', 'pc.id', '=', 'p.product_category_id')
            ->leftJoinSub($movements, 'm', function (JoinClause $join) {
                $join->on('m.location_id', '=', 'pls.location_id')
                    ->on('m.product_id', '=', 'pls.product_id')
                    ->on('m.product_unit_id', '=', 'pls.product_unit_id');
            })
            ->leftJoinSub($hpp, 'h', 'h.product_id', '=', 'p.id')
            ->whereNull('p.deleted_at')
            ->where('p.entity_id', $entityId)
            ->when(request('search'), function (Builder $query, string $search) {
                $query->where(function (Builder $q) use ($search) {
                    $q->where('p.name', 'like', "%{$search}%")
                        ->orWhere('p.sku', 'like', "%{$search}%")
                        ->orWhere('p.barcode', 'like', "%{$search}%");
                });
            })
            ->select([
                'p.name as product_name',
                'p.sku as product_sku',
                'pc.name as category_name',
                'pu.name as product_unit_name',
            ])
            ->selectRaw('COALESCE(h.hpp_open, p.cost_of_goods_sold) AS opening_hpp')
            ->selectRaw('COALESCE(h.hpp_close, p.cost_of_goods_sold) AS closing_hpp')
            ->selectRaw("{$openingQty} AS opening_qty")
            ->selectRaw("{$qtyIn} AS qty_in")
            ->selectRaw("{$qtyOut} AS qty_out")
            ->selectRaw("{$closingQty} AS closing_qty")
            ->groupBy(
                'p.id',
                'p.name',
                'p.sku',
                'pc.name',
                'pu.id',
                'pu.name',
                'p.cost_of_goods_sold',
                'h.hpp_open',
                'h.hpp_close',
            )
            ->havingRaw("{$openingQty} <> 0 OR {$qtyIn} <> 0 OR {$qtyOut} <> 0 OR {$closingQty} <> 0")
            ->orderBy('p.name')
            ->orderBy('pu.name');

        if ($perLocation) {
            $query->join('locations as l', 'l.id', '=', 'pls.location_id')
                ->addSelect('l.name as location_name')
                ->groupBy('l.id', 'l.name')
                ->orderBy('l.name');
        }

        return $query;
    }

    /**
     * Periode [awal, akhir) dalam zona waktu penyimpanan.
     *
     * @return array{0: string, 1: string}
     */
    private function storageRange(): array
    {
        [$start, $end] = $this->period();

        return [
            $start->setTimezone(self::STORAGE_TIMEZONE)->format('Y-m-d H:i:s'),
            $end->setTimezone(self::STORAGE_TIMEZONE)->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * Lokasi milik entity yang lolos filter select_all_location / locs / exclude_locs.
     *
     * @return array<int, int>
     */
    private function locationIds(): array
    {
        $allowed = auth()->user()?->entity?->locations()->pluck('id')->map(fn ($id) => (int) $id)->all() ?? [];

        $selectAll = request('select_all_location', '1') == '1';
        $locs = array_map('intval', (array) request('locs', []));
        $excludeLocs = array_map('intval', (array) request('exclude_locs', []));

        if ($selectAll) {
            return array_values(array_diff($allowed, $excludeLocs));
        }

        return array_values(array_intersect($allowed, $locs));
    }

    public function periodLabel(): string
    {
        [$start, $end] = $this->period();
        $now = Carbon::now(self::REPORT_TIMEZONE);

        $endLabel = $end->subDay()->locale('id')->translatedFormat('d F Y');

        if ($end->greaterThan($now)) {
            $endLabel .= ' (s/d saat ini)';
        }

        return $start->locale('id')->translatedFormat('d F Y').' - '.$endLabel;
    }

    /**
     * Potongan nama file, mis. "2026-09-01_2026-09-30".
     */
    public function periodSlug(): string
    {
        $dates = $this->periodDates();

        return $dates['start_at'].'_'.$dates['end_at'];
    }
}
