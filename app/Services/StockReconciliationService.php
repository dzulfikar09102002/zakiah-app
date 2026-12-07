<?php

namespace App\Services;

use App\Models\Location;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Monitoring Rekonsiliasi Stok: baris stok yang saldonya tidak sama dengan jumlah riwayat
 * pergerakannya. Hanya membaca; rekonsiliasi dilakukan manual (mis. lewat stock opname).
 *
 * Perhitungan dua tahap agar cepat: (1) cari id baris yang selisih tanpa join, memakai index
 * saldo pergerakan (location_id, product_id, product_unit_id); (2) ambil nama produk/lokasi
 * hanya untuk baris yang selisih. Hasil disimpan di cache dengan pola stale-while-revalidate.
 */
class StockReconciliationService
{
    public const SORTS = ['difference', 'updated', 'name'];

    /** Hasil dianggap segar selama ini (detik); setelahnya tetap ditampilkan sambil dihitung ulang di belakang. */
    public const FRESH_SECONDS = 120;

    /** Hasil lama dibuang total setelah ini (detik); kunjungan berikutnya menghitung langsung. */
    public const STALE_SECONDS = 3600;

    public const REFRESH_HEADER = 'X-Reconciliation-Refresh';

    /** Label jenis pergerakan (nama class tanpa namespace). */
    private const TYPE_LABELS = [
        'SaleTransactionDetail' => 'Penjualan',
        'SaleTransaction' => 'Penjualan',
        'SaleRefundDetail' => 'Refund',
        'SaleRefundDamaged' => 'Barang rusak (refund)',
        'ProductImportService' => 'Impor stok',
        'ManualImport' => 'Impor stok',
        'ProductTransferServiceDetail' => 'Pindah stok',
        'ProductOpnameServiceDetail' => 'Stok opname',
        'ProductAdjustmentStockDetail' => 'Penyesuaian',
        'InjectStock' => 'Inject stok',
        'Product' => 'Produk',
    ];

    /** @var array<string, array{computed_at: string, rows: array<int, array<string, mixed>>}> */
    private array $memo = [];

    private ?string $computedAt = null;

    private function entityId(): ?int
    {
        return auth()->user()?->entity?->id;
    }

    /**
     * Lokasi milik entity yang aktif sebagai opsi filter. Gudang (nama diawali "GUDANG")
     * hanya penampung stok fiktif sistem lama, jadi disembunyikan kecuali diminta.
     */
    public function getLocationOptions(): Collection
    {
        return $this->allowedLocations()
            ->map(fn (Location $location) => [
                'label' => Str::title(Str::lower($location->name)),
                'value' => $location->id,
            ])
            ->values();
    }

    public function includeWarehouse(): bool
    {
        return request('gudang') === '1';
    }

    /**
     * @return array<int, int>
     */
    public function locationIds(): array
    {
        $allowed = $this->allowedLocations()->pluck('id')->map(fn ($id) => (int) $id)->all();

        $selectAll = request('select_all_location', '1') == '1';
        $locs = array_map('intval', (array) request('locs', []));
        $excludeLocs = array_map('intval', (array) request('exclude_locs', []));

        $ids = $selectAll
            ? array_diff($allowed, $excludeLocs)
            : array_intersect($allowed, $locs);

        $ids = array_values($ids);
        sort($ids);

        return $ids;
    }

    /**
     * Semua selisih di lokasi terpilih (tanpa filter cari/arah), dari cache bila ada.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function mismatches(): Collection
    {
        $locationIds = $this->locationIds();

        if ($locationIds === []) {
            return collect();
        }

        $key = 'stock-reconciliation:'.$this->entityId().':'.md5(implode(',', $locationIds));

        if (request()->header(self::REFRESH_HEADER) === '1' && ! isset($this->memo[$key])) {
            Cache::forget($key);
            Cache::forget("illuminate:cache:flexible:created:{$key}");
        }

        $cached = $this->memo[$key] ??= Cache::flexible(
            $key,
            [self::FRESH_SECONDS, self::STALE_SECONDS],
            fn () => [
                'computed_at' => now()->toDateTimeString(),
                'rows' => $this->compute($locationIds),
            ],
        );

        $this->computedAt = $cached['computed_at'];

        return collect($cached['rows']);
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, array<string, mixed>>
     */
    private function compute(array $locationIds): array
    {
        // Tahap 1: id baris yang selisih. Subquery memakai index saldo pergerakan.
        $mismatch = DB::table('product_location_stocks as s')
            ->whereNull('s.deleted_at')
            ->whereIn('s.location_id', $locationIds)
            ->select('s.id')
            ->selectSub(function ($q) {
                $q->from('product_stock_movements as m')
                    ->selectRaw('COALESCE(SUM(m.stock_in), 0) - COALESCE(SUM(m.stock_out), 0)')
                    ->whereColumn('m.location_id', 's.location_id')
                    ->whereColumn('m.product_id', 's.product_id')
                    ->whereColumn('m.product_unit_id', 's.product_unit_id');
            }, 'ledger')
            ->whereRaw('s.stock <> COALESCE((SELECT SUM(m2.stock_in) - SUM(m2.stock_out) FROM product_stock_movements m2 WHERE m2.location_id = s.location_id AND m2.product_id = s.product_id AND m2.product_unit_id = s.product_unit_id), 0)')
            ->pluck('ledger', 's.id');

        if ($mismatch->isEmpty()) {
            return [];
        }

        // Tahap 2: detail hanya untuk baris yang selisih.
        $rows = [];

        foreach ($mismatch->keys()->chunk(1000) as $ids) {
            DB::table('product_location_stocks as s')
                ->join('products as p', 'p.id', '=', 's.product_id')
                ->join('locations as l', 'l.id', '=', 's.location_id')
                ->whereIn('s.id', $ids->all())
                ->get([
                    's.id',
                    's.product_id',
                    's.location_id',
                    's.stock',
                    's.last_buy_price',
                    's.updated_at',
                    'p.name as product_name',
                    'p.sku',
                    'p.barcode',
                    'l.name as location_name',
                ])
                ->each(function (object $row) use ($mismatch, &$rows) {
                    $ledger = (int) $mismatch[$row->id];
                    $difference = (int) $row->stock - $ledger;

                    $rows[] = [
                        'id' => (int) $row->id,
                        'product_id' => (int) $row->product_id,
                        'location_id' => (int) $row->location_id,
                        'product_name' => (string) $row->product_name,
                        'sku' => $row->sku,
                        'barcode' => $row->barcode,
                        'location_name' => Str::title(Str::lower($row->location_name)),
                        'stock' => (int) $row->stock,
                        'ledger' => $ledger,
                        'difference' => $difference,
                        'value' => abs($difference) * (int) $row->last_buy_price,
                        'updated_at' => $row->updated_at,
                    ];
                });
        }

        return $rows;
    }

    /**
     * Selisih setelah filter cari + arah, dengan urutan terpilih.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function filtered(): Collection
    {
        $rows = $this->mismatches();

        $search = Str::lower(trim((string) request('search', '')));
        if ($search !== '') {
            $rows = $rows->filter(fn (array $row) => Str::contains(
                Str::lower($row['product_name'].' '.$row['sku'].' '.$row['barcode']),
                $search,
            ));
        }

        $rows = match (request('direction')) {
            'over' => $rows->where('difference', '>', 0),
            'under' => $rows->where('difference', '<', 0),
            default => $rows,
        };

        return match ($this->sort()) {
            'updated' => $rows->sortByDesc('updated_at'),
            'name' => $rows->sortBy([['product_name', 'asc'], ['location_name', 'asc']]),
            default => $rows->sortBy([
                fn (array $a, array $b) => abs($b['difference']) <=> abs($a['difference']),
                ['product_name', 'asc'],
            ]),
        };
    }

    public function paginate(): LengthAwarePaginator
    {
        $rows = $this->filtered()->values();
        $perPage = max(1, min((int) request('per_page', 10), 100));
        $page = LengthAwarePaginator::resolveCurrentPage();

        return (new LengthAwarePaginator(
            $rows->forPage($page, $perPage)
                ->map(fn (array $row) => Arr::except($row, ['barcode']))
                ->values(),
            $rows->count(),
            $perPage,
            $page,
            ['path' => request()->url(), 'pageName' => 'page'],
        ))->withQueryString();
    }

    public function sort(): string
    {
        $sort = request('sort', 'difference');

        return in_array($sort, self::SORTS, true) ? $sort : 'difference';
    }

    /**
     * Ringkasan untuk kartu atas + sebaran per lokasi. Filter cari/arah tidak dipakai
     * agar kedua sisi selalu terlihat.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $rows = $this->mismatches();

        $locations = $rows->groupBy('location_id')
            ->map(fn (Collection $items) => [
                'location_id' => $items->first()['location_id'],
                'location_name' => $items->first()['location_name'],
                'items' => $items->count(),
                'over_items' => $items->where('difference', '>', 0)->count(),
                'under_items' => $items->where('difference', '<', 0)->count(),
                'over_qty' => $items->where('difference', '>', 0)->sum('difference'),
                'under_qty' => -$items->where('difference', '<', 0)->sum('difference'),
                'value' => $items->sum('value'),
            ])
            ->sortByDesc('items')
            ->values();

        return [
            'items' => $locations->sum('items'),
            'over_items' => $locations->sum('over_items'),
            'under_items' => $locations->sum('under_items'),
            'over_qty' => $locations->sum('over_qty'),
            'under_qty' => $locations->sum('under_qty'),
            'value' => $locations->sum('value'),
            'locations' => $locations->all(),
            'checked_locations' => count($this->locationIds()),
            'computed_at' => $this->computedAt,
        ];
    }

    /**
     * Riwayat pergerakan terakhir satu baris stok, dengan saldo berjalan menurut riwayat.
     *
     * @return array<string, mixed>
     */
    public function trail(int $stockId): array
    {
        $stock = DB::table('product_location_stocks as s')
            ->join('locations as l', 'l.id', '=', 's.location_id')
            ->where('l.entity_id', $this->entityId())
            ->where('s.id', $stockId)
            ->first(['s.product_id', 's.location_id', 's.product_unit_id', 's.stock']);

        abort_if($stock === null, 404);

        $scope = fn () => DB::table('product_stock_movements')
            ->where('location_id', $stock->location_id)
            ->where('product_id', $stock->product_id)
            ->where('product_unit_id', $stock->product_unit_id);

        $ledger = (int) $scope()->selectRaw('COALESCE(SUM(stock_in), 0) - COALESCE(SUM(stock_out), 0) AS net')->value('net');

        // Saldo berjalan dihitung mundur dari total riwayat.
        $balance = $ledger;
        $movements = $scope()
            ->orderByDesc('id')
            ->limit(50)
            ->get(['id', 'resource_type', 'stock_in', 'stock_out', 'created_at'])
            ->map(function (object $row) use (&$balance) {
                $item = [
                    'id' => (int) $row->id,
                    'type' => $this->typeLabel($row->resource_type),
                    'stock_in' => (int) $row->stock_in,
                    'stock_out' => (int) $row->stock_out,
                    'balance' => $balance,
                    'created_at' => $row->created_at,
                ];
                $balance -= (int) $row->stock_in - (int) $row->stock_out;

                return $item;
            });

        return [
            'stock' => (int) $stock->stock,
            'ledger' => $ledger,
            'total_movements' => $scope()->count(),
            'movements' => $movements->all(),
        ];
    }

    public function typeLabel(?string $resourceType): string
    {
        $short = Str::afterLast((string) $resourceType, '\\');

        return self::TYPE_LABELS[$short] ?? ($short !== '' ? $short : 'Lainnya');
    }

    private function isWarehouse(Location $location): bool
    {
        return Str::startsWith(Str::upper(trim($location->name)), 'GUDANG');
    }

    /**
     * @return Collection<int, Location>
     */
    private function allowedLocations(): Collection
    {
        return Location::query()
            ->where('entity_id', $this->entityId())
            ->orderBy('name')
            ->get(['id', 'name'])
            ->reject(fn (Location $location) => ! $this->includeWarehouse() && $this->isWarehouse($location))
            ->values();
    }
}
