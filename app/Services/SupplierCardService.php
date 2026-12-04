<?php

namespace App\Services;

use App\Models\Location;
use App\Models\Supplier;
use App\Services\Concerns\PaginatesAggregatedRows;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Kartu Supplier: stok saat ini per supplier, penjualan, dan barang masuk produk-produknya.
 *
 * - Stok = posisi saat ini (product_location_stocks), nilai = qty × HPP produk terakhir,
 *   est. nilai jual = qty × harga jual saat ini (sama dengan Laporan Nilai Stok).
 * - Penjualan = sale_transaction_details status ok, qty dikurangi qty batal, periode WIB.
 * - Barang masuk = movement pembelian/import (stock_in > stock_out), periode WIB.
 * - "Tanpa Supplier" (kunci 'none') = produk tanpa supplier_id atau yang suppliernya sudah
 *   dihapus / milik entity lain.
 */
class SupplierCardService
{
    use PaginatesAggregatedRows;

    public const NONE = 'none';

    public const NONE_LABEL = 'Tanpa Supplier';

    /**
     * resource_type movement yang dihitung sebagai barang masuk dari supplier.
     * Versi tanpa namespace ditulis oleh aplikasi POS yang memakai database yang sama.
     */
    public const PURCHASE_RESOURCE_TYPES = [
        'App\\Models\\Product',
        'App\\Models\\ProductImportService',
        'Product',
        'ProductImportService',
        'ManualImport',
    ];

    public const LIST_SORTS = ['value', 'stock', 'products', 'name'];

    public const STOCK_SORTS = ['value', 'stock', 'idle', 'age', 'name'];

    private ?Collection $listRows = null;

    private const SOLD_QTY = 'CAST(d.quantity AS SIGNED) - CAST(COALESCE(d.cancelled_quantity, 0) AS SIGNED)';

    /**
     * Hasil per supplier (kunci id atau 'none') agar tabel, ringkasan, dan ekspor memakai satu query.
     *
     * @var array<string, array<string, Collection>>
     */
    private array $cache = [];

    public function __construct(
        protected StockValuationReportService $valuation,
    ) {}

    // ---------------------------------------------------------------------------------
    // Filter umum
    // ---------------------------------------------------------------------------------

    public function entityId(): ?int
    {
        return auth()->user()?->entity?->id;
    }

    public function getLocationOptions(): Collection
    {
        return $this->locations()->map(fn (Location $location) => [
            'label' => Str::title(Str::lower($location->name)),
            'value' => $location->id,
        ])->values();
    }

    /**
     * Lokasi terpilih (urut nama) untuk kolom stok per toko.
     *
     * @return Collection<int, array{id: int, name: string}>
     */
    public function selectedLocations(): Collection
    {
        $ids = $this->locationIds();

        return $this->locations()
            ->filter(fn (Location $location) => in_array((int) $location->id, $ids, true))
            ->map(fn (Location $location) => [
                'id' => (int) $location->id,
                'name' => Str::title(Str::lower($location->name)),
            ])
            ->values();
    }

    /**
     * @return array<int, int>
     */
    public function locationIds(): array
    {
        return once(fn () => $this->valuation->locationIds());
    }

    private function locations(): Collection
    {
        return once(fn () => Location::query()
            ->where('entity_id', $this->entityId())
            ->orderBy('name')
            ->get(['id', 'name']));
    }

    /**
     * Periode penjualan & barang masuk (WIB): [awal hari start_at, awal hari setelah end_at).
     * Default 3 bulan terakhir s/d hari ini.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function period(): array
    {
        $timezone = StockValuationReportService::REPORT_TIMEZONE;
        $startAt = $this->parseDate(request('start_at'));
        $endAt = $this->parseDate(request('end_at'));

        if ($startAt && $endAt) {
            if ($startAt->greaterThan($endAt)) {
                [$startAt, $endAt] = [$endAt, $startAt];
            }

            return [$startAt, $endAt->addDay()];
        }

        $today = CarbonImmutable::now($timezone)->startOfDay();

        return [$today->subMonthsNoOverflow(3)->addDay(), $today->addDay()];
    }

    /**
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

    public function periodLabel(): string
    {
        [$start, $end] = $this->period();

        return $start->locale('id')->translatedFormat('d F Y').' - '.$end->subDay()->locale('id')->translatedFormat('d F Y');
    }

    private function parseDate(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, StockValuationReportService::REPORT_TIMEZONE);

        return $date && $date->format('Y-m-d') === $value ? $date : null;
    }

    /**
     * Periode dalam jam lokal (kolom local_sales_at) dan UTC (kolom created_at movement).
     *
     * @return array{local: array{0: string, 1: string}, storage: array{0: string, 1: string}}
     */
    private function periodBounds(): array
    {
        [$start, $end] = $this->period();
        $storage = StockValuationReportService::STORAGE_TIMEZONE;

        return [
            'local' => [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')],
            'storage' => [
                $start->setTimezone($storage)->format('Y-m-d H:i:s'),
                $end->setTimezone($storage)->format('Y-m-d H:i:s'),
            ],
        ];
    }

    // ---------------------------------------------------------------------------------
    // Supplier
    // ---------------------------------------------------------------------------------

    /**
     * Supplier milik entity aktif; null untuk kunci 'none' (Tanpa Supplier). 404 bila tidak ada.
     */
    public function resolveSupplier(string $key): ?Supplier
    {
        if ($key === self::NONE) {
            return null;
        }

        return Supplier::query()
            ->where('entity_id', $this->entityId())
            ->findOrFail((int) $key);
    }

    /**
     * @return array<string, mixed>
     */
    public function identity(?Supplier $supplier): array
    {
        if ($supplier === null) {
            return [
                'key' => self::NONE,
                'code' => null,
                'initial' => null,
                'name' => self::NONE_LABEL,
                'phone' => null,
                'email' => null,
                'address' => null,
                'status' => null,
                'is_none' => true,
            ];
        }

        $phone = trim(($supplier->contact_phone_number_country_code ? '+'.ltrim((string) $supplier->contact_phone_number_country_code, '+').' ' : '').$supplier->contact_phone_number);
        $address = collect([$supplier->full_address, $supplier->city, $supplier->province, $supplier->postal_code])
            ->filter(fn ($part) => filled($part))
            ->implode(', ');

        return [
            'key' => (string) $supplier->id,
            'code' => $supplier->code,
            'initial' => $supplier->initial,
            'name' => $supplier->name,
            'phone' => $phone !== '' ? $phone : null,
            'email' => $supplier->contact_email ?: null,
            'address' => $address !== '' ? $address : null,
            'status' => $supplier->status,
            'is_none' => false,
        ];
    }

    /**
     * Batasi query produk (alias $alias) ke supplier tertentu atau ke "Tanpa Supplier".
     */
    private function whereSupplier(Builder $query, ?Supplier $supplier, string $alias = 'p'): Builder
    {
        if ($supplier !== null) {
            return $query->where("{$alias}.supplier_id", $supplier->id);
        }

        $entityId = $this->entityId();

        return $query->where(fn (Builder $q) => $q
            ->whereNull("{$alias}.supplier_id")
            ->orWhereNotExists(fn (Builder $exists) => $exists
                ->selectRaw('1')
                ->from('suppliers as vs')
                ->whereColumn('vs.id', "{$alias}.supplier_id")
                ->where('vs.entity_id', $entityId)
                ->whereNull('vs.deleted_at')));
    }

    // ---------------------------------------------------------------------------------
    // Daftar supplier
    // ---------------------------------------------------------------------------------

    public function getList(): LengthAwarePaginator
    {
        return $this->paginateRows($this->listRows());
    }

    /**
     * Semua supplier entity + "Tanpa Supplier", dengan stok saat ini.
     */
    public function listRows(): Collection
    {
        return $this->listRows ??= $this->buildListRows();
    }

    private function buildListRows(): Collection
    {
        $entityId = $this->entityId();
        $stats = $this->stockBase()
            ->leftJoin('suppliers as s', function ($join) use ($entityId) {
                $join->on('s.id', '=', 'p.supplier_id')
                    ->where('s.entity_id', '=', $entityId)
                    ->whereNull('s.deleted_at');
            })
            ->groupBy('s.id')
            ->select('s.id as supplier_id')
            ->selectRaw('COUNT(DISTINCT p.id) AS total_products')
            ->selectRaw('SUM(pls.stock) AS total_stock')
            ->selectRaw('SUM(pls.stock * CAST(p.cost_of_goods_sold AS SIGNED)) AS stock_value')
            ->selectRaw('SUM(pls.stock * CAST(p.sell_price AS SIGNED)) AS sell_value')
            ->get()
            ->keyBy(fn (object $row) => $row->supplier_id === null ? self::NONE : (string) $row->supplier_id);

        $search = Str::lower(trim((string) request('search', '')));

        $rows = Supplier::query()
            ->where('entity_id', $entityId)
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('name', 'like', "%{$search}%")
                ->orWhere('code', 'like', "%{$search}%")
                ->orWhere('initial', 'like', "%{$search}%")))
            ->get(['id', 'code', 'initial', 'name', 'status', 'city'])
            ->map(fn (Supplier $supplier) => $this->listRow((string) $supplier->id, $supplier->code, $supplier->initial, $supplier->name, $supplier->status, $supplier->city, $stats->get((string) $supplier->id)));

        if ($stats->has(self::NONE) && ($search === '' || Str::contains(Str::lower(self::NONE_LABEL), $search))) {
            $rows->push($this->listRow(self::NONE, null, null, self::NONE_LABEL, null, null, $stats->get(self::NONE)));
        }

        $totalValue = max(1, (int) $rows->sum('stock_value'));
        $rows = $rows->map(fn (array $row) => [...$row, 'share' => round($row['stock_value'] / $totalValue * 100, 2)]);

        $sort = in_array(request('sort'), self::LIST_SORTS, true) ? request('sort') : 'value';

        return match ($sort) {
            'name' => $rows->sortBy(fn (array $row) => Str::lower($row['name']))->values(),
            'stock' => $rows->sortByDesc('total_stock')->values(),
            'products' => $rows->sortByDesc('total_products')->values(),
            default => $rows->sortBy([['stock_value', 'desc'], ['total_stock', 'desc'], ['name', 'asc']])->values(),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function listRow(string $key, ?string $code, ?string $initial, ?string $name, ?string $status, ?string $city, ?object $stats): array
    {
        return [
            'key' => $key,
            'code' => $code,
            'initial' => $initial,
            'name' => (string) $name,
            'status' => $status,
            'city' => $city,
            'is_none' => $key === self::NONE,
            'total_products' => (int) ($stats->total_products ?? 0),
            'total_stock' => (int) ($stats->total_stock ?? 0),
            'stock_value' => (int) ($stats->stock_value ?? 0),
            'sell_value' => (int) ($stats->sell_value ?? 0),
        ];
    }

    /**
     * @return array<string, int|float>
     */
    public function getListSummary(): array
    {
        $rows = $this->listRows();
        $stockValue = (int) $rows->sum('stock_value');
        $noneValue = (int) ($rows->firstWhere('key', self::NONE)['stock_value'] ?? 0);

        return [
            'total_suppliers' => $rows->where('is_none', false)->count(),
            'suppliers_with_stock' => $rows->where('is_none', false)->where('total_stock', '<>', 0)->count(),
            'total_products' => (int) $rows->sum('total_products'),
            'total_stock' => (int) $rows->sum('total_stock'),
            'stock_value' => $stockValue,
            'sell_value' => (int) $rows->sum('sell_value'),
            // Porsi nilai stok yang suppliernya sudah tercatat (kualitas data).
            'coverage' => $stockValue > 0 ? round(($stockValue - $noneValue) / $stockValue * 100, 1) : 0,
        ];
    }

    /**
     * Baris stok saat ini (bukan 0) di lokasi terpilih, produk milik entity.
     */
    private function stockBase(): Builder
    {
        return DB::table('product_location_stocks as pls')
            ->join('products as p', 'p.id', '=', 'pls.product_id')
            ->whereNull('pls.deleted_at')
            ->whereIn('pls.location_id', $this->locationIds())
            ->where('pls.stock', '<>', 0)
            ->whereNull('p.deleted_at')
            ->where('p.entity_id', $this->entityId());
    }

    /**
     * Semua produk berstok + supplier-nya dengan kolom per lokasi (untuk sheet Detail Produk).
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function allStockRows(): Collection
    {
        $entityId = $this->entityId();

        return $this->stockBase()
            ->join('product_units as pu', 'pu.id', '=', 'pls.product_unit_id')
            ->leftJoin('product_categories as pc', 'pc.id', '=', 'p.product_category_id')
            ->leftJoin('suppliers as s', function ($join) use ($entityId) {
                $join->on('s.id', '=', 'p.supplier_id')
                    ->where('s.entity_id', '=', $entityId)
                    ->whereNull('s.deleted_at');
            })
            ->groupBy('p.id', 'p.sku', 'p.name', 'pc.name', 'pu.id', 'pu.name', 'p.cost_of_goods_sold', 'p.sell_price', 's.code', 's.name', 'pls.location_id')
            ->select([
                'p.id as product_id',
                'p.sku',
                'p.name',
                'pc.name as category_name',
                'pu.id as unit_id',
                'pu.name as unit_name',
                'p.cost_of_goods_sold',
                'p.sell_price',
                's.code as supplier_code',
                's.name as supplier_name',
                'pls.location_id',
            ])
            ->selectRaw('SUM(pls.stock) AS stock')
            ->get()
            ->groupBy(fn (object $row) => $row->product_id.'-'.$row->unit_id)
            ->map(function (Collection $group) {
                $first = $group->first();
                $perLocation = [];
                foreach ($group as $row) {
                    $perLocation[(int) $row->location_id] = (int) $row->stock;
                }
                $total = array_sum($perLocation);

                return [
                    'supplier_code' => $first->supplier_code,
                    'supplier_name' => $first->supplier_name ?? self::NONE_LABEL,
                    'sku' => $first->sku,
                    'name' => $first->name,
                    'category_name' => $first->category_name,
                    'unit_name' => $first->unit_name,
                    'locations' => $perLocation,
                    'total_stock' => $total,
                    'hpp' => (int) $first->cost_of_goods_sold,
                    'stock_value' => $total * (int) $first->cost_of_goods_sold,
                    'sell_price' => (int) $first->sell_price,
                    'sell_value' => $total * (int) $first->sell_price,
                ];
            })
            ->sortBy([['supplier_name', 'asc'], ['name', 'asc']])
            ->values();
    }

    // ---------------------------------------------------------------------------------
    // Kartu: stok
    // ---------------------------------------------------------------------------------

    /**
     * Stok per produk/satuan dengan kolom per lokasi, terakhir terjual, dan umur stok.
     */
    public function stockRows(?Supplier $supplier): Collection
    {
        return $this->remember('stock', $supplier, fn () => $this->buildStockRows($supplier));
    }

    private function remember(string $name, ?Supplier $supplier, callable $build): Collection
    {
        $key = $supplier ? (string) $supplier->id : self::NONE;

        return $this->cache[$key][$name] ??= $build();
    }

    private function buildStockRows(?Supplier $supplier): Collection
    {
        $raw = $this->whereSupplier($this->stockBase(), $supplier)
            ->join('product_units as pu', 'pu.id', '=', 'pls.product_unit_id')
            ->leftJoin('product_categories as pc', 'pc.id', '=', 'p.product_category_id')
            ->groupBy('p.id', 'p.sku', 'p.name', 'pc.name', 'pu.id', 'pu.name', 'p.cost_of_goods_sold', 'p.sell_price', 'p.created_at', 'pls.location_id')
            ->select([
                'p.id as product_id',
                'p.sku',
                'p.name',
                'pc.name as category_name',
                'pu.id as unit_id',
                'pu.name as unit_name',
                'p.cost_of_goods_sold',
                'p.sell_price',
                'p.created_at',
                'pls.location_id',
            ])
            ->selectRaw('SUM(pls.stock) AS stock')
            ->get();

        if ($raw->isEmpty()) {
            return collect();
        }

        $productIds = $raw->pluck('product_id')->unique()->values()->all();
        $lastSold = $this->lastSoldAt($productIds);
        $lastIn = $this->lastInAt($productIds);
        $today = CarbonImmutable::now(StockValuationReportService::REPORT_TIMEZONE)->startOfDay();

        $rows = $raw->groupBy(fn (object $row) => $row->product_id.'-'.$row->unit_id)
            ->map(function (Collection $group) use ($lastSold, $lastIn, $today) {
                $first = $group->first();
                $perLocation = [];
                foreach ($group as $row) {
                    $perLocation[(int) $row->location_id] = (int) $row->stock;
                }
                $total = array_sum($perLocation);
                $hpp = (int) $first->cost_of_goods_sold;
                $sellPrice = (int) $first->sell_price;
                $soldAt = $lastSold[$first->product_id] ?? null;
                $inAt = $lastIn[$first->product_id]
                    ?? ($first->created_at ? CarbonImmutable::parse($first->created_at, StockValuationReportService::STORAGE_TIMEZONE)->setTimezone(StockValuationReportService::REPORT_TIMEZONE) : null);

                return [
                    'product_id' => (int) $first->product_id,
                    'sku' => $first->sku,
                    'name' => $first->name,
                    'category_name' => $first->category_name,
                    'unit_name' => $first->unit_name,
                    'locations' => $perLocation,
                    'total_stock' => $total,
                    'hpp' => $hpp,
                    'stock_value' => $total * $hpp,
                    'sell_price' => $sellPrice,
                    'sell_value' => $total * $sellPrice,
                    'last_sold_at' => $soldAt?->format('Y-m-d'),
                    'idle_days' => $soldAt ? (int) $soldAt->startOfDay()->diffInDays($today) : null,
                    'last_in_at' => $inAt?->format('Y-m-d'),
                    'age_days' => $inAt ? (int) $inAt->startOfDay()->diffInDays($today) : null,
                ];
            })
            ->values();

        $sort = in_array(request('sort'), self::STOCK_SORTS, true) ? request('sort') : 'value';

        return match ($sort) {
            'stock' => $rows->sortByDesc('total_stock')->values(),
            // Paling lama tidak laku dulu; yang belum pernah terjual paling atas.
            'idle' => $rows->sortByDesc(fn (array $row) => $row['idle_days'] ?? PHP_INT_MAX)->values(),
            'age' => $rows->sortByDesc(fn (array $row) => $row['age_days'] ?? -1)->values(),
            'name' => $rows->sortBy(fn (array $row) => Str::lower($row['name']))->values(),
            default => $rows->sortByDesc('stock_value')->values(),
        };
    }

    /**
     * Tanggal (WIB) penjualan terakhir per produk di lokasi terpilih.
     *
     * @param  array<int, int>  $productIds
     * @return array<int, CarbonImmutable>
     */
    private function lastSoldAt(array $productIds): array
    {
        $result = [];

        foreach (array_chunk($productIds, 1000) as $chunk) {
            DB::table('sale_transaction_details')
                ->whereIn('product_id', $chunk)
                ->whereIn('location_id', $this->locationIds())
                ->where('status', 'ok')
                ->groupBy('product_id')
                ->select('product_id')
                ->selectRaw('MAX(local_sales_at) AS last_at')
                ->get()
                ->each(function (object $row) use (&$result) {
                    if ($row->last_at) {
                        $result[(int) $row->product_id] = CarbonImmutable::parse($row->last_at, StockValuationReportService::REPORT_TIMEZONE);
                    }
                });
        }

        return $result;
    }

    /**
     * Tanggal (WIB) barang masuk (pembelian/import) terakhir per produk di lokasi terpilih.
     *
     * @param  array<int, int>  $productIds
     * @return array<int, CarbonImmutable>
     */
    private function lastInAt(array $productIds): array
    {
        $result = [];

        foreach (array_chunk($productIds, 1000) as $chunk) {
            DB::table('product_stock_movements')
                ->whereIn('resource_type', self::PURCHASE_RESOURCE_TYPES)
                ->whereIn('product_id', $chunk)
                ->whereIn('location_id', $this->locationIds())
                ->whereColumn('stock_in', '>', 'stock_out')
                ->groupBy('product_id')
                ->select('product_id')
                ->selectRaw('MAX(created_at) AS last_at')
                ->get()
                ->each(function (object $row) use (&$result) {
                    if ($row->last_at) {
                        $result[(int) $row->product_id] = CarbonImmutable::parse($row->last_at, StockValuationReportService::STORAGE_TIMEZONE)
                            ->setTimezone(StockValuationReportService::REPORT_TIMEZONE);
                    }
                });
        }

        return $result;
    }

    // ---------------------------------------------------------------------------------
    // Kartu: penjualan
    // ---------------------------------------------------------------------------------

    private function salesBase(?Supplier $supplier): Builder
    {
        [$start, $end] = $this->periodBounds()['local'];

        $query = DB::table('sale_transaction_details as d')
            ->join('products as p', 'p.id', '=', 'd.product_id')
            ->where('d.status', 'ok')
            ->whereIn('d.location_id', $this->locationIds())
            ->where('d.local_sales_at', '>=', $start)
            ->where('d.local_sales_at', '<', $end)
            ->where('p.entity_id', $this->entityId());

        return $this->whereSupplier($query, $supplier);
    }

    public function salesRows(?Supplier $supplier): Collection
    {
        $qty = self::SOLD_QTY;

        return $this->remember('sales', $supplier, fn () => $this->salesBase($supplier)
            ->leftJoin('product_categories as pc', 'pc.id', '=', 'p.product_category_id')
            ->groupBy('p.id', 'p.sku', 'p.name', 'pc.name')
            ->select(['p.id as product_id', 'p.sku', 'p.name', 'pc.name as category_name'])
            ->selectRaw("SUM({$qty}) AS qty")
            ->selectRaw('SUM(d.total_amount) AS revenue')
            ->selectRaw("SUM(({$qty}) * CAST(d.cost_of_goods_sold AS SIGNED)) AS cogs")
            ->selectRaw('COUNT(DISTINCT d.sale_transaction_id) AS transactions')
            ->selectRaw('MAX(d.local_sales_at) AS last_sold_at')
            ->get()
            ->map(fn (object $row) => [
                'product_id' => (int) $row->product_id,
                'sku' => $row->sku,
                'name' => $row->name,
                'category_name' => $row->category_name,
                'qty' => (int) $row->qty,
                'revenue' => (int) $row->revenue,
                'cogs' => (int) $row->cogs,
                'profit' => (int) $row->revenue - (int) $row->cogs,
                'transactions' => (int) $row->transactions,
                'last_sold_at' => $row->last_sold_at ? substr((string) $row->last_sold_at, 0, 10) : null,
            ])
            ->sortBy([['revenue', 'desc'], ['qty', 'desc']])
            ->values());
    }

    /**
     * Penjualan per toko untuk grafik batang.
     *
     * @return Collection<int, array{location_id: int, name: string, qty: int, revenue: int}>
     */
    public function salesByLocation(?Supplier $supplier): Collection
    {
        $qty = self::SOLD_QTY;
        $names = $this->selectedLocations()->pluck('name', 'id');

        return $this->salesBase($supplier)
            ->groupBy('d.location_id')
            ->select('d.location_id')
            ->selectRaw("SUM({$qty}) AS qty")
            ->selectRaw('SUM(d.total_amount) AS revenue')
            ->get()
            ->map(fn (object $row) => [
                'location_id' => (int) $row->location_id,
                'name' => (string) ($names[(int) $row->location_id] ?? '-'),
                'qty' => (int) $row->qty,
                'revenue' => (int) $row->revenue,
            ])
            ->sortByDesc('revenue')
            ->values();
    }

    // ---------------------------------------------------------------------------------
    // Kartu: barang masuk
    // ---------------------------------------------------------------------------------

    private function incomingBase(?Supplier $supplier): Builder
    {
        [$start, $end] = $this->periodBounds()['storage'];

        $query = DB::table('product_stock_movements as m')
            ->join('products as p', 'p.id', '=', 'm.product_id')
            ->whereIn('m.resource_type', self::PURCHASE_RESOURCE_TYPES)
            ->whereColumn('m.stock_in', '>', 'm.stock_out')
            ->whereIn('m.location_id', $this->locationIds())
            ->where('m.created_at', '>=', $start)
            ->where('m.created_at', '<', $end)
            ->where('p.entity_id', $this->entityId());

        return $this->whereSupplier($query, $supplier);
    }

    public function incomingRows(?Supplier $supplier): Collection
    {
        $names = $this->selectedLocations()->pluck('name', 'id');

        return $this->remember('incoming', $supplier, fn () => $this->incomingBase($supplier)
            ->select(['m.id', 'm.created_at', 'm.location_id', 'm.buying_price', 'p.sku', 'p.name'])
            ->selectRaw('CAST(m.stock_in AS SIGNED) - CAST(m.stock_out AS SIGNED) AS qty')
            ->orderByDesc('m.created_at')
            ->orderByDesc('m.id')
            ->get()
            ->map(function (object $row) use ($names) {
                $qty = (int) $row->qty;
                $price = (int) $row->buying_price;

                return [
                    'id' => (int) $row->id,
                    'date' => CarbonImmutable::parse($row->created_at, StockValuationReportService::STORAGE_TIMEZONE)
                        ->setTimezone(StockValuationReportService::REPORT_TIMEZONE)
                        ->format('Y-m-d H:i'),
                    'sku' => $row->sku,
                    'name' => $row->name,
                    'location_name' => (string) ($names[(int) $row->location_id] ?? '-'),
                    'qty' => $qty,
                    'buying_price' => $price,
                    'value' => $qty * $price,
                ];
            }));
    }

    // ---------------------------------------------------------------------------------
    // Kartu: ringkasan
    // ---------------------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    public function cardSummary(?Supplier $supplier): array
    {
        $stock = $this->stockRows($supplier);
        $sales = $this->salesRows($supplier);
        $incoming = $this->incomingRows($supplier);

        $totalStock = (int) $stock->sum('total_stock');
        $soldQty = (int) $sales->sum('qty');
        $revenue = (int) $sales->sum('revenue');
        $profit = (int) $sales->sum('profit');
        $lastSold = $stock->pluck('last_sold_at')->merge($sales->pluck('last_sold_at'))->filter()->max();

        return [
            'period_label' => $this->periodLabel(),
            'total_products' => $stock->pluck('product_id')->unique()->count(),
            'total_stock' => $totalStock,
            'stock_value' => (int) $stock->sum('stock_value'),
            'sell_value' => (int) $stock->sum('sell_value'),
            'sold_qty' => $soldQty,
            'sold_products' => $sales->count(),
            'revenue' => $revenue,
            'profit' => $profit,
            'margin' => $revenue > 0 ? round($profit / $revenue * 100, 1) : 0,
            'incoming_qty' => (int) $incoming->sum('qty'),
            'incoming_value' => (int) $incoming->sum('value'),
            // Sell-through periode: terjual ÷ (terjual + sisa stok sekarang).
            'sell_through' => ($soldQty + max(0, $totalStock)) > 0
                ? round($soldQty / ($soldQty + max(0, $totalStock)) * 100, 1)
                : 0,
            'last_sold_at' => $lastSold,
            // Produk yang tidak terjual > 90 hari (atau belum pernah) tapi masih ada stok.
            'idle_products' => $stock->filter(fn (array $row) => $row['total_stock'] > 0 && ($row['idle_days'] === null || $row['idle_days'] > 90))->count(),
        ];
    }

    public function paginate(Collection $rows): LengthAwarePaginator
    {
        return $this->paginateRows($rows);
    }

    /**
     * Saring baris kartu dengan kata kunci produk (nama/SKU).
     */
    public function filterProducts(Collection $rows): Collection
    {
        $search = Str::lower(trim((string) request('q', '')));

        if ($search === '') {
            return $rows;
        }

        return $rows->filter(fn (array $row) => Str::contains(Str::lower((string) $row['name']), $search)
            || Str::contains(Str::lower((string) $row['sku']), $search))->values();
    }
}
