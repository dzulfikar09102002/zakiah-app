<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Index covering untuk Laporan Nilai Stok per Bulan (saldo awal/akhir dari ledger).
 * Tabel milik database bersama (zakiah-app + NewZakicaPOS): migration ini hanya MENAMBAH index,
 * dilewati bila index sudah ada, dan di MySQL dibuat online agar POS tetap bisa menulis.
 */
return new class extends Migration
{
    /**
     * @var array<string, array<int, string>>
     */
    private const INDEXES = [
        // Saldo qty per lokasi/produk/satuan s/d tanggal tertentu (index-only scan).
        'idx_zk_psm_saldo' => ['location_id', 'product_id', 'product_unit_id', 'created_at', 'stock_in', 'stock_out'],
        // HPP per tanggal: rata-rata tertimbang harga beli barang masuk s/d tanggal tertentu.
        'idx_zk_psm_hpp' => ['resource_type', 'product_id', 'created_at', 'stock_in', 'stock_out', 'buying_price'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('product_stock_movements')) {
            return;
        }

        foreach (self::INDEXES as $name => $columns) {
            if (Schema::hasIndex('product_stock_movements', $name)) {
                continue;
            }

            if (DB::getDriverName() === 'mysql') {
                $cols = implode(', ', array_map(fn (string $c) => "`{$c}`", $columns));
                DB::statement("ALTER TABLE `product_stock_movements` ADD INDEX `{$name}` ({$cols}), ALGORITHM=INPLACE, LOCK=NONE");
            } else {
                Schema::table('product_stock_movements', fn ($t) => $t->index($columns, $name));
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('product_stock_movements')) {
            return;
        }

        foreach (array_keys(self::INDEXES) as $name) {
            if (Schema::hasIndex('product_stock_movements', $name)) {
                Schema::table('product_stock_movements', fn ($t) => $t->dropIndex($name));
            }
        }
    }
};
