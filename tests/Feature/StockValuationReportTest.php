<?php

use App\Models\User;
use App\Services\StockValuationReportService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;

/**
 * Skema minimal tabel domain (skema asli ada di MySQL, bukan di database/migrations).
 * created_at movement disimpan dalam UTC, laporan memakai batas bulan WIB:
 * September 2026 = [2026-08-31 17:00 UTC, 2026-09-30 17:00 UTC).
 */
beforeEach(function () {
    $this->withoutVite();
    createEntitySchema();

    Schema::create('locations', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('entity_id');
        $table->string('name');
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
        $table->timestamps();
    });
    Schema::create('products', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('entity_id');
        $table->string('name');
        $table->string('sku')->nullable();
        $table->string('barcode')->nullable();
        $table->unsignedBigInteger('product_category_id')->nullable();
        $table->integer('cost_of_goods_sold')->default(0);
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
    DB::table('product_categories')->insert(['id' => 1, 'name' => 'Atasan']);
    DB::table('products')->insert([
        ['id' => 100, 'entity_id' => 1, 'name' => 'Kemeja', 'sku' => 'K-100', 'product_category_id' => 1, 'cost_of_goods_sold' => 999],
        ['id' => 200, 'entity_id' => 1, 'name' => 'Rok', 'sku' => 'R-200', 'product_category_id' => 1, 'cost_of_goods_sold' => 700],
        ['id' => 300, 'entity_id' => 2, 'name' => 'Milik entity lain', 'sku' => 'X-300', 'product_category_id' => 1, 'cost_of_goods_sold' => 1],
    ]);

    // Kemeja @ Tulangan: stok sekarang 14, sengaja dipecah jadi dua baris (duplikat).
    DB::table('product_location_stocks')->insert([
        ['product_id' => 100, 'location_id' => 2, 'product_unit_id' => 1, 'stock' => 4],
        ['product_id' => 100, 'location_id' => 2, 'product_unit_id' => 1, 'stock' => 10],
        ['product_id' => 100, 'location_id' => 3, 'product_unit_id' => 1, 'stock' => 4],
        ['product_id' => 200, 'location_id' => 2, 'product_unit_id' => 1, 'stock' => 0],
        ['product_id' => 200, 'location_id' => 3, 'product_unit_id' => 1, 'stock' => 6],
        ['product_id' => 300, 'location_id' => 9, 'product_unit_id' => 1, 'stock' => 50],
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

    $this->actingAs($user);
});

function valuationRows(array $params): Collection
{
    request()->replace($params);

    return (new StockValuationReportService)->rows();
}

it('hitung saldo awal, masuk, keluar, dan saldo akhir mundur dari stok sekarang', function () {
    $kemeja = valuationRows(['month' => '2026-09'])->firstWhere('product_sku', 'K-100');

    // Tulangan: stok 14, sejak 1 Sep WIB: −2 +10 −3 = +5 → awal 9; setelah Sep: −3 → akhir 17.
    // Mojosari: 4 tanpa movement. Gabungan: awal 13, akhir 21.
    expect($kemeja)->toMatchArray([
        'opening_qty' => 13,
        'qty_in' => 10,
        'qty_out' => 2,
        'closing_qty' => 21,
        'opening_hpp' => 1000,
        'opening_value' => 13000,
        'closing_hpp' => 1500,
        'closing_value' => 31500,
    ]);
});

it('saldo akhir bulan sama dengan saldo awal bulan berikutnya', function () {
    $september = valuationRows(['month' => '2026-09'])->firstWhere('product_sku', 'K-100');
    $oktober = valuationRows(['month' => '2026-10'])->firstWhere('product_sku', 'K-100');

    expect($oktober['opening_qty'])->toBe($september['closing_qty'])
        ->and($oktober['opening_value'])->toBe($september['closing_value'])
        ->and($oktober['closing_qty'])->toBe(18);
});

it('memakai HPP produk bila belum ada catatan pembelian dan melewati baris kosong', function () {
    $rows = valuationRows(['month' => '2026-09']);
    $rok = $rows->firstWhere('product_sku', 'R-200');

    expect($rok)->toMatchArray(['opening_qty' => 6, 'closing_qty' => 6, 'opening_hpp' => 700, 'closing_value' => 4200])
        ->and($rows->pluck('product_sku')->all())->not->toContain('X-300');
});

it('memecah per toko dan menghormati filter lokasi', function () {
    $perToko = valuationRows(['month' => '2026-09', 'mode' => 'location'])
        ->where('product_sku', 'K-100')
        ->keyBy('location_name');

    expect($perToko['Tulangan'])->toMatchArray(['opening_qty' => 9, 'qty_out' => 2, 'closing_qty' => 17])
        ->and($perToko['Mojosari'])->toMatchArray(['opening_qty' => 4, 'closing_qty' => 4]);

    $hanyaMojosari = valuationRows(['month' => '2026-09', 'select_all_location' => '0', 'locs' => [3]])
        ->firstWhere('product_sku', 'K-100');

    expect($hanyaMojosari)->toMatchArray(['opening_qty' => 4, 'closing_qty' => 4]);
});

it('menampilkan halaman laporan nilai stok', function () {
    $this->get(route('report-stock-valuation.index', ['start_at' => '2026-09-01', 'end_at' => '2026-09-30']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('reports/stocks/valuations/index')
            ->where('start_at', '2026-09-01')
            ->where('end_at', '2026-09-30')
            ->where('mode', 'combined')
            ->has('locationOptions', 2));
});

it('mengunduh export excel', function () {
    $this->get(route('report-stock-valuation.export', ['month' => '2026-09']))
        ->assertOk()
        ->assertDownload('Nilai-Stok-Toko-A-2026-09-01_2026-09-30.xlsx');
});

it('mencetak pdf', function () {
    $this->get(route('report-stock-valuation.pdf', ['month' => '2026-09', 'mode' => 'location', 'raw' => 1]))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');
});

it('menerima rentang tanggal bebas dengan batas hari WIB', function () {
    // 1–14 Sep WIB: hanya penjualan 1 Sep 01:00 WIB (−2); pembelian 15 Sep belum masuk.
    $kemeja = valuationRows(['start_at' => '2026-09-01', 'end_at' => '2026-09-14'])->firstWhere('product_sku', 'K-100');

    expect($kemeja)->toMatchArray([
        'opening_qty' => 13,
        'qty_in' => 0,
        'qty_out' => 2,
        'closing_qty' => 11,
        'closing_hpp' => 1000,
        'closing_value' => 11000,
    ]);

    // Rentang terbalik ditukar; 15 Sep ikut sehingga pembelian @2000 masuk.
    $sampai15 = valuationRows(['start_at' => '2026-09-15', 'end_at' => '2026-09-01'])->firstWhere('product_sku', 'K-100');

    expect($sampai15)->toMatchArray(['opening_qty' => 13, 'qty_in' => 10, 'closing_qty' => 21, 'closing_hpp' => 1500]);
});

it('rentang tanggal lebih diutamakan daripada bulan', function () {
    request()->replace(['month' => '2026-10', 'start_at' => '2026-09-01', 'end_at' => '2026-09-30']);

    expect((new StockValuationReportService)->periodDates())
        ->toBe(['start_at' => '2026-09-01', 'end_at' => '2026-09-30']);
});
