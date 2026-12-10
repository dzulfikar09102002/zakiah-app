<?php

namespace App\Services;

use App\Models\Location;
use App\Services\Concerns\PaginatesAggregatedRows;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Laporan Nilai Stok per periode (rentang tanggal atau bulan): saldo awal, masuk, keluar,
 * saldo akhir (qty & nilai HPP), plus nilai jual saldo akhir.
 *
 * Saldo dihitung MUNDUR dari stok saat ini (product_location_stocks.stock), bukan maju dari
 * jumlah seluruh ledger, karena ledger product_stock_movements tidak sepenuhnya cocok dengan
 * stok aktual. Dengan cara ini saldo akhir bulan berjalan selalu sama dengan laporan Sisa Stok:
 *   saldo pada waktu T = stok sekarang − Σ(masuk − keluar) movement sejak T.
 *
 * Nilai memakai HPP produk TERAKHIR (products.cost_of_goods_sold, dijaga ProductCogsCalculator)
 * untuk saldo awal maupun akhir, dan nilai jual memakai harga jual produk saat ini. Qty akurat
 * per tanggal; harga selalu harga terkini (riwayat HPP/harga jual tidak dihitung ulang).
 */
class StockValuationReportService
{
    use PaginatesAggregatedRows;

    /**
     * Ekspresi per baris ledgerQuery(): qty saldo awal/akhir, masuk, keluar, HPP, dan harga jual.
     */
    public const OPENING_QTY = '(pls.stock - COALESCE(m.net_from_start, 0))';

    public const CLOSING_QTY = '(pls.stock - COALESCE(m.net_after_end, 0))';

    public const QTY_IN = 'COALESCE(m.qty_in, 0)';

    public const QTY_OUT = 'COALESCE(m.qty_out, 0)';

    public const HPP = 'CAST(p.cost_of_goods_sold AS SIGNED)';

    public const SELL_PRICE = 'CAST(p.sell_price AS SIGNED)';

    /**
     * Zona waktu kolom product_stock_movements.created_at (POS menyimpan dalam UTC).
     */
    public const STORAGE_TIMEZONE = 'UTC';

    public const REPORT_TIMEZONE = 'Asia/Jakarta';

    /**
     * Hasil agregasi disimpan sebentar supaya ringkasan, tabel, pindah halaman, modal rincian,
     * dan export dengan filter yang sama tidak mengulang scan ledger yang berat.
     */
    public const CACHE_SECONDS = 60;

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
     * Dari start_at + end_at (Y-m-d); default bulan berjalan.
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

        $start = CarbonImmutable::now(self::REPORT_TIMEZONE)->startOfMonth();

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
        return $this->paginateRows($this->rows());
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
            'closing_sell_value' => (int) $rows->sum('closing_sell_value'),
        ];
    }

    public function rows(): Collection
    {
        return $this->rows ??= collect(Cache::remember(
            $this->cacheKey(),
            self::CACHE_SECONDS,
            fn () => $this->query()->get()->map(fn ($row) => $this->transform($row))->all(),
        ));
    }

    /**
     * Rincian per item untuk modal Saldo Awal / Saldo Akhir, dalam bentuk ringkas
     * [produk, sku, satuan, hpp, qty awal, qty akhir] agar payload ribuan baris tetap kecil.
     * Urutan dan isinya sama dengan rows(), jadi totalnya selalu sama dengan kartu ringkasan.
     *
     * @return array<int, array{0: string, 1: string, 2: string, 3: int, 4: int, 5: int}>
     */
    public function getDetail(): array
    {
        return $this->rows()
            ->map(fn (array $row) => [
                (string) $row['product_name'],
                (string) $row['product_sku'],
                (string) $row['product_unit_name'],
                $row['hpp'],
                $row['opening_qty'],
                $row['closing_qty'],
            ])
            ->values()
            ->all();
    }

    private function cacheKey(): string
    {
        return 'stock-valuation:'.md5((string) json_encode([
            auth()->user()?->entity?->id,
            $this->locationIds(),
            $this->storageRange(),
            (string) request('search', ''),
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    private function transform(object $row): array
    {
        $openingQty = (int) $row->opening_qty;
        $closingQty = (int) $row->closing_qty;
        $hpp = (int) $row->hpp;
        $sellPrice = (int) $row->sell_price;

        return [
            'product_name' => $row->product_name,
            'product_sku' => $row->product_sku,
            'category_name' => $row->category_name,
            'product_unit_name' => $row->product_unit_name,
            'opening_qty' => $openingQty,
            'hpp' => $hpp,
            'opening_value' => $openingQty * $hpp,
            'qty_in' => (int) $row->qty_in,
            'qty_out' => (int) $row->qty_out,
            'closing_qty' => $closingQty,
            'closing_value' => $closingQty * $hpp,
            'sell_price' => $sellPrice,
            'closing_sell_value' => $closingQty * $sellPrice,
        ];
    }

    private function query(): Builder
    {
        $openingQty = 'SUM('.self::OPENING_QTY.')';
        $qtyIn = 'SUM('.self::QTY_IN.')';
        $qtyOut = 'SUM('.self::QTY_OUT.')';
        $closingQty = 'SUM('.self::CLOSING_QTY.')';

        return $this->ledgerQuery()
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
                'p.sell_price',
                'p.cost_of_goods_sold as hpp',
            ])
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
                'p.sell_price',
                'p.cost_of_goods_sold',
            )
            ->havingRaw("{$openingQty} <> 0 OR {$qtyIn} <> 0 OR {$qtyOut} <> 0 OR {$closingQty} <> 0")
            ->orderBy('p.name')
            ->orderBy('pu.name');
    }

    /**
     * Query dasar per baris stok (lokasi × produk × satuan) untuk periode & lokasi terpilih,
     * dipakai bersama oleh laporan ini (per produk) dan Nilai Aset per Kategori.
     *
     * Alias yang tersedia: pls (stok sekarang), p (produk), pu (satuan), pc (kategori),
     * m (mutasi sejak awal periode). Pakai konstanta OPENING_QTY dsb.
     * untuk ekspresi per baris; belum ada select/group.
     */
    public function ledgerQuery(): Builder
    {
        $entityId = auth()->user()?->entity?->id;
        $locationIds = $this->locationIds();
        [$startAt, $endAt] = $this->storageRange();

        // Movement sejak awal periode, dipecah: di dalam periode vs setelah periode.
        $movements = DB::table('product_stock_movements')
            ->whereIn('location_id', $locationIds)
            ->where('created_at', '>=', $startAt)
            ->select('location_id', 'product_id', 'product_unit_id')
            ->selectRaw('SUM(CAST(stock_in AS SIGNED) - CAST(stock_out AS SIGNED)) AS net_from_start')
            ->selectRaw('SUM(CASE WHEN created_at < ? THEN stock_in ELSE 0 END) AS qty_in', [$endAt])
            ->selectRaw('SUM(CASE WHEN created_at < ? THEN stock_out ELSE 0 END) AS qty_out', [$endAt])
            ->selectRaw('SUM(CASE WHEN created_at >= ? THEN CAST(stock_in AS SIGNED) - CAST(stock_out AS SIGNED) ELSE 0 END) AS net_after_end', [$endAt])
            ->groupBy('location_id', 'product_id', 'product_unit_id');

        // Stok sekarang per lokasi/produk/satuan. Dijumlah dulu karena bisa ada baris ganda
        // (lihat DuplicateLocationStockTest); tanpa ini movement ikut terhitung berkali-kali.
        $stocks = DB::table('product_location_stocks')
            ->whereNull('deleted_at')
            ->whereIn('location_id', $locationIds)
            ->select('location_id', 'product_id', 'product_unit_id')
            ->selectRaw('SUM(CAST(stock AS SIGNED)) AS stock')
            ->groupBy('location_id', 'product_id', 'product_unit_id');

        return DB::query()
            ->fromSub($stocks, 'pls')
            ->join('products as p', 'p.id', '=', 'pls.product_id')
            ->join('product_units as pu', 'pu.id', '=', 'pls.product_unit_id')
            ->leftJoin('product_categories as pc', 'pc.id', '=', 'p.product_category_id')
            ->leftJoinSub($movements, 'm', function (JoinClause $join) {
                $join->on('m.location_id', '=', 'pls.location_id')
                    ->on('m.product_id', '=', 'pls.product_id')
                    ->on('m.product_unit_id', '=', 'pls.product_unit_id');
            })
            // Sebagian besar baris stok bernilai 0 tanpa mutasi di periode ini. Baris itu tidak
            // mengubah total apa pun, jadi dibuang sebelum GROUP BY (agregasi jauh lebih ringan).
            ->where(fn (Builder $q) => $q->where('pls.stock', '<>', 0)->orWhereNotNull('m.product_id'))
            ->whereNull('p.deleted_at')
            ->where('p.entity_id', $entityId);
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
    public function locationIds(): array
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
