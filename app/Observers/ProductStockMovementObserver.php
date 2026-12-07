<?php

namespace App\Observers;

use App\Helpers\Services\Product\ProductCogsCalculator;
use App\Models\ProductStockMovement;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ProductStockMovementObserver
{
    /**
     * Setiap pergerakan stok langsung mengubah saldo stok lokasi.
     *
     * Saldo diubah atomik di SQL (stock = stock + masuk - keluar) pada baris yang dikunci,
     * sama seperti BulkStockMovementWriter dan NewZakicaPOS. Dengan begitu perubahan dari
     * aplikasi lain di waktu yang sama tidak tertimpa, walau pemanggil lupa memakai transaksi.
     */
    public function created(ProductStockMovement $productStockMovement): void
    {
        $price = (int) ($productStockMovement->original_buying_price ?? 0);
        $stockIn = (int) ($productStockMovement->stock_in ?? 0);
        $stockOut = (int) ($productStockMovement->stock_out ?? 0);

        DB::transaction(function () use ($productStockMovement, $price, $stockIn, $stockOut) {
            $id = $this->lockStockRow($productStockMovement);

            if ($id === null) {
                $this->createStockRow($productStockMovement, $price);
                $id = $this->lockStockRow($productStockMovement);
            }

            if ($id === null) {
                throw new RuntimeException('Baris stok lokasi tidak dapat dibuat untuk pergerakan stok #'.$productStockMovement->id);
            }

            DB::update(
                'UPDATE product_location_stocks SET '
                .'average_buy_price = ROUND((average_buy_price + ?) / 2), '
                .'lowest_buy_price = CASE WHEN lowest_buy_price > ? THEN ? ELSE lowest_buy_price END, '
                .'highest_buy_price = CASE WHEN highest_buy_price < ? THEN ? ELSE highest_buy_price END, '
                .'last_buy_price = ?, last_in_stock = ?, last_out_stock = ?, '
                .'stock = stock + ? - ?, updated_at = ? '
                .'WHERE id = ?',
                [$price, $price, $price, $price, $price, $price, $stockIn, $stockOut, $stockIn, $stockOut, now(), $id]
            );
        });

        (new ProductCogsCalculator($productStockMovement))->calculate();
    }

    private function lockStockRow(ProductStockMovement $movement): ?int
    {
        $id = DB::table('product_location_stocks')
            ->where('location_id', $movement->location_id)
            ->where('product_id', $movement->product_id)
            ->where('product_unit_id', $movement->product_unit_id)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * Baris baru berstok 0; saldo ditambahkan oleh UPDATE di atas. Checksum unik mencegah
     * baris ganda bila dua proses membuatnya bersamaan (yang kalah diabaikan).
     */
    private function createStockRow(ProductStockMovement $movement, int $price): void
    {
        $now = now();

        DB::table('product_location_stocks')->insertOrIgnore([
            'location_id' => $movement->location_id,
            'product_id' => $movement->product_id,
            'product_unit_id' => $movement->product_unit_id,
            'stock' => 0,
            'lowest_buy_price' => $price,
            'highest_buy_price' => $price,
            'average_buy_price' => $price,
            'checksum' => md5($movement->product_id.'-'.$movement->location_id.'-'.$movement->product_unit_id.'-'),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
