<?php

namespace App\Helpers\Services\ProductStockMovement;

use Illuminate\Support\Facades\DB;

/**
 * Rekon stok saat hitung fisik (opname / penyesuaian / sesi opname) disetujui.
 *
 * Hitung fisik adalah acuan: setelah disetujui, riwayat pergerakan DAN kolom
 * product_location_stocks.stock harus sama dengan hasil hitung. Selisih yang dicatat
 * dokumen (difference_stock) dihitung terhadap kolom stock, padahal kolom itu bisa
 * menyimpang dari riwayat (drift = Σ stock − Σ riwayat, lihat Rekonsiliasi Stok). Maka:
 *
 *   pergerakan = difference_stock + drift      → riwayat = hitung fisik
 *   kolom stock dikurangi drift setelahnya     → kolom stock = riwayat
 *
 * Drift dihitung saat disetujui, bukan saat dihitung. Sejak observer atomik, setiap
 * pergerakan menambah ke riwayat dan kolom bersamaan, jadi drift tidak berubah di antara
 * keduanya, dan penjualan setelah hitung tetap tidak terhapus.
 *
 * Wajib dipanggil di dalam DB::transaction yang sama dengan penulisan pergerakan.
 */
class StockCountReconciler
{
    /**
     * Kunci baris stok lalu ukur drift tiap (produk, satuan) di satu lokasi.
     * Baris stok dikunci FOR UPDATE (antre dengan POS yang juga mengunci baris ini sebelum
     * menulis), dan riwayat dibaca dengan locking read agar pergerakan yang baru saja
     * di-commit ikut terbaca walau transaksi ini sudah punya snapshot (REPEATABLE READ).
     *
     * @param  array<int, array{0: int, 1: int}>  $pairs  [product_id, product_unit_id]
     * @return array<string, int> drift per kunci "product_id-product_unit_id" (hanya yang ≠ 0)
     */
    public static function measure(int $locationId, array $pairs): array
    {
        $pairs = array_values(array_unique(array_map(
            fn (array $pair) => (int) $pair[0].'-'.(int) $pair[1],
            $pairs,
        )));

        if (count($pairs) === 0) {
            return [];
        }

        $stocks = [];
        $ledgers = [];

        foreach (array_chunk($pairs, 500) as $chunk) {
            [$tuples, $bindings] = self::tuples($chunk);

            foreach (DB::select(
                'SELECT product_id, product_unit_id, SUM(CAST(stock AS SIGNED)) AS stock FROM ('
                .'SELECT id, product_id, product_unit_id, stock FROM product_location_stocks '
                ."WHERE location_id = ? AND deleted_at IS NULL AND (product_id, product_unit_id) IN ({$tuples}) "
                .'ORDER BY id '.self::lock('FOR UPDATE').') s GROUP BY product_id, product_unit_id',
                [$locationId, ...$bindings],
            ) as $row) {
                $stocks[$row->product_id.'-'.$row->product_unit_id] = (int) $row->stock;
            }

            foreach (DB::select(
                'SELECT product_id, product_unit_id, SUM(CAST(stock_in AS SIGNED) - CAST(stock_out AS SIGNED)) AS ledger '
                .'FROM product_stock_movements '
                ."WHERE location_id = ? AND (product_id, product_unit_id) IN ({$tuples}) "
                .'GROUP BY product_id, product_unit_id '
                .self::lock('FOR SHARE'),
                [$locationId, ...$bindings],
            ) as $row) {
                $ledgers[$row->product_id.'-'.$row->product_unit_id] = (int) $row->ledger;
            }
        }

        $drifts = [];

        foreach ($pairs as $key) {
            $drift = ($stocks[$key] ?? 0) - ($ledgers[$key] ?? 0);

            if ($drift !== 0) {
                $drifts[$key] = $drift;
            }
        }

        return $drifts;
    }

    /**
     * Kurangi kolom stock sebesar drift pada baris stok pertama (baris yang juga diubah
     * observer / BulkStockMovementWriter). Dipanggil setelah pergerakan ditulis, sehingga
     * baris yang belum ada sudah dibuat oleh penulisan pergerakan itu.
     *
     * @param  array<string, int>  $drifts  hasil measure()
     */
    public static function clear(int $locationId, array $drifts): void
    {
        $now = now();

        foreach ($drifts as $key => $drift) {
            [$productId, $unitId] = array_map('intval', explode('-', $key));

            $id = DB::table('product_location_stocks')
                ->where('location_id', $locationId)
                ->where('product_id', $productId)
                ->where('product_unit_id', $unitId)
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->value('id');

            if ($id === null) {
                continue;
            }

            DB::update(
                'UPDATE product_location_stocks SET stock = stock - ?, updated_at = ? WHERE id = ?',
                [$drift, $now, $id],
            );
        }
    }

    public static function key(int $productId, int $unitId): string
    {
        return $productId.'-'.$unitId;
    }

    /**
     * @param  array<int, string>  $keys
     * @return array{0: string, 1: array<int, int>}
     */
    private static function tuples(array $keys): array
    {
        $bindings = [];

        foreach ($keys as $key) {
            array_push($bindings, ...array_map('intval', explode('-', $key)));
        }

        return [implode(',', array_fill(0, count($keys), '(?, ?)')), $bindings];
    }

    /**
     * SQLite (test) tidak mengenal klausa kunci baris; di sana tidak ada konkurensi.
     */
    private static function lock(string $clause): string
    {
        return DB::connection()->getDriverName() === 'mysql' ? $clause : '';
    }
}
