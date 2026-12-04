<?php

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Tabel domain minimal yang dibaca setiap halaman login (HandleInertiaRequests memuat
 * user->entity lewat employees). Skema aslinya ada di MySQL, bukan di database/migrations,
 * jadi tes yang membuka halaman ber-login membuatnya di SQLite memori.
 */
function createEntitySchema(): void
{
    if (! Schema::hasTable('entities')) {
        Schema::create('entities', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    if (! Schema::hasTable('employees')) {
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('entity_id');
            $table->unsignedBigInteger('role_id')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }
}

/**
 * Data stok minimal untuk Laporan Nilai Stok & Nilai Aset per Kategori (skema asli ada di MySQL,
 * bukan di database/migrations). created_at movement disimpan dalam UTC, laporan memakai batas
 * hari WIB: September 2026 = [2026-08-31 17:00 UTC, 2026-09-30 17:00 UTC).
 *
 * Entity 1: lokasi Tulangan (2) & Mojosari (3); kategori Atasan (Kemeja, Rok) & Bawahan (Celana).
 * Entity 2: satu produk di lokasi 9 yang tidak boleh ikut terhitung.
 */
function createStockLedgerFixture(): User
{
    createEntitySchema();

    Schema::create('locations', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('entity_id');
        $table->string('name');
        $table->string('status')->default('active');
        $table->softDeletes();
        $table->timestamps();
    });
    Schema::create('product_units', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->timestamps();
    });
    Schema::create('product_categories', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('search_name')->nullable();
        $table->timestamps();
    });
    Schema::create('products', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('entity_id');
        $table->string('name');
        $table->string('sku')->nullable();
        $table->string('barcode')->nullable();
        $table->unsignedBigInteger('product_category_id')->nullable();
        $table->unsignedBigInteger('supplier_id')->nullable();
        $table->integer('cost_of_goods_sold')->default(0);
        $table->integer('sell_price')->default(0);
        $table->softDeletes();
        $table->timestamps();
    });
    Schema::create('product_location_stocks', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('product_id');
        $table->unsignedBigInteger('location_id');
        $table->unsignedBigInteger('product_unit_id');
        $table->integer('stock')->default(0);
        $table->softDeletes();
        $table->timestamps();
    });
    Schema::create('product_stock_movements', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('product_id');
        $table->unsignedBigInteger('location_id');
        $table->unsignedBigInteger('product_unit_id');
        $table->string('resource_type');
        $table->unsignedBigInteger('resource_id')->default(1);
        $table->unsignedInteger('stock_in')->default(0);
        $table->unsignedInteger('stock_out')->default(0);
        $table->unsignedInteger('buying_price')->default(0);
        $table->timestamp('created_at')->nullable();
        $table->timestamp('updated_at')->nullable();
    });

    $user = User::factory()->create();

    DB::table('entities')->insert([['id' => 1, 'name' => 'Toko A'], ['id' => 2, 'name' => 'Toko B']]);
    DB::table('employees')->insert(['user_id' => $user->id, 'entity_id' => 1]);
    DB::table('locations')->insert([
        ['id' => 2, 'entity_id' => 1, 'name' => 'TULANGAN'],
        ['id' => 3, 'entity_id' => 1, 'name' => 'MOJOSARI'],
        ['id' => 9, 'entity_id' => 2, 'name' => 'LAIN'],
    ]);
    DB::table('product_units')->insert(['id' => 1, 'name' => 'PCS']);
    DB::table('product_categories')->insert([
        ['id' => 1, 'name' => 'Atasan', 'search_name' => 'atasan'],
        ['id' => 2, 'name' => 'Bawahan', 'search_name' => 'bawahan'],
        ['id' => 3, 'name' => 'Kosong', 'search_name' => 'kosong'],
    ]);
    DB::table('products')->insert([
        ['id' => 100, 'entity_id' => 1, 'name' => 'Kemeja', 'sku' => 'K-100', 'product_category_id' => 1, 'cost_of_goods_sold' => 999, 'sell_price' => 2500],
        ['id' => 200, 'entity_id' => 1, 'name' => 'Rok', 'sku' => 'R-200', 'product_category_id' => 1, 'cost_of_goods_sold' => 700, 'sell_price' => 1000],
        ['id' => 300, 'entity_id' => 2, 'name' => 'Milik entity lain', 'sku' => 'X-300', 'product_category_id' => 1, 'cost_of_goods_sold' => 1, 'sell_price' => 1],
        ['id' => 400, 'entity_id' => 1, 'name' => 'Celana', 'sku' => 'C-400', 'product_category_id' => 2, 'cost_of_goods_sold' => 500, 'sell_price' => 800],
        ['id' => 500, 'entity_id' => 1, 'name' => 'Habis', 'sku' => 'H-500', 'product_category_id' => 3, 'cost_of_goods_sold' => 100, 'sell_price' => 200],
    ]);

    // Kemeja @ Tulangan: stok sekarang 14, sengaja dipecah jadi dua baris (duplikat).
    DB::table('product_location_stocks')->insert([
        ['product_id' => 100, 'location_id' => 2, 'product_unit_id' => 1, 'stock' => 4],
        ['product_id' => 100, 'location_id' => 2, 'product_unit_id' => 1, 'stock' => 10],
        ['product_id' => 100, 'location_id' => 3, 'product_unit_id' => 1, 'stock' => 4],
        ['product_id' => 200, 'location_id' => 2, 'product_unit_id' => 1, 'stock' => 0],
        ['product_id' => 200, 'location_id' => 3, 'product_unit_id' => 1, 'stock' => 6],
        ['product_id' => 300, 'location_id' => 9, 'product_unit_id' => 1, 'stock' => 50],
        ['product_id' => 400, 'location_id' => 3, 'product_unit_id' => 1, 'stock' => 5],
        ['product_id' => 500, 'location_id' => 2, 'product_unit_id' => 1, 'stock' => 0],
    ]);

    $movement = fn (string $at, string $type, int $in, int $out, int $price = 0, int $product = 100, int $location = 2) => [
        'product_id' => $product,
        'location_id' => $location,
        'product_unit_id' => 1,
        'resource_type' => $type,
        'stock_in' => $in,
        'stock_out' => $out,
        'buying_price' => $price,
        'created_at' => $at,
    ];

    DB::table('product_stock_movements')->insert([
        $movement('2026-08-10 03:00:00', 'App\\Models\\ProductImportService', 10, 0, 1000),
        $movement('2026-08-31 16:30:00', 'App\\Models\\SaleTransactionDetail', 0, 1), // 23:30 WIB 31 Agt
        $movement('2026-08-31 18:00:00', 'App\\Models\\SaleTransactionDetail', 0, 2), // 01:00 WIB 1 Sep
        $movement('2026-09-15 03:00:00', 'ProductImportService', 10, 0, 2000),          // versi tanpa namespace
        $movement('2026-10-05 03:00:00', 'App\\Models\\SaleTransactionDetail', 0, 3),
        $movement('2026-09-10 03:00:00', 'App\\Models\\SaleTransactionDetail', 0, 50, 0, 300, 9),
    ]);

    return $user;
}
