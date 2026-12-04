<?php

use App\Services\SupplierCardService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;

/**
 * Data stok dari createStockLedgerFixture(), ditambah supplier & penjualan:
 * - Supplier 7 (entity 1): Kemeja (stok 14 Tulangan + 4 Mojosari) & Habis (stok 0).
 * - Supplier 9 (entity 1, sudah dihapus): Rok → masuk "Tanpa Supplier".
 * - Celana tanpa supplier_id → "Tanpa Supplier". Supplier 8 milik entity 2.
 */
beforeEach(function () {
    $this->withoutVite();
    $this->actingAs(createStockLedgerFixture());

    Schema::create('suppliers', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('entity_id');
        $table->string('code')->nullable();
        $table->string('initial')->nullable();
        $table->string('name');
        $table->string('contact_phone_number')->nullable();
        $table->string('contact_phone_number_country_code')->nullable();
        $table->string('contact_email')->nullable();
        $table->string('full_address')->nullable();
        $table->string('postal_code')->nullable();
        $table->string('city')->nullable();
        $table->string('province')->nullable();
        $table->string('country')->nullable();
        $table->string('status')->default('active');
        $table->softDeletes();
        $table->timestamps();
    });
    Schema::create('sale_transaction_details', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('sale_transaction_id');
        $table->unsignedBigInteger('product_id');
        $table->unsignedBigInteger('location_id');
        $table->string('status')->default('ok');
        $table->unsignedInteger('quantity');
        $table->unsignedInteger('cancelled_quantity')->default(0);
        $table->unsignedInteger('total_amount');
        $table->unsignedInteger('cost_of_goods_sold');
        $table->timestamp('local_sales_at');
    });

    DB::table('suppliers')->insert([
        ['id' => 7, 'entity_id' => 1, 'code' => 'SUP7', 'initial' => 'YIU', 'name' => 'Yiu Yie', 'contact_phone_number' => '8123', 'deleted_at' => null],
        ['id' => 8, 'entity_id' => 2, 'code' => 'SUP8', 'initial' => 'LN', 'name' => 'Lain', 'contact_phone_number' => null, 'deleted_at' => null],
        ['id' => 9, 'entity_id' => 1, 'code' => 'SUP9', 'initial' => 'DEL', 'name' => 'Dihapus', 'contact_phone_number' => null, 'deleted_at' => '2026-01-01 00:00:00'],
    ]);
    DB::table('products')->whereIn('id', [100, 500])->update(['supplier_id' => 7]);
    DB::table('products')->where('id', 200)->update(['supplier_id' => 9]);

    $sale = fn (int $trx, int $product, int $location, int $qty, int $total, int $cogs, string $at, int $cancelled = 0, string $status = 'ok') => [
        'sale_transaction_id' => $trx,
        'product_id' => $product,
        'location_id' => $location,
        'status' => $status,
        'quantity' => $qty,
        'cancelled_quantity' => $cancelled,
        'total_amount' => $total,
        'cost_of_goods_sold' => $cogs,
        'local_sales_at' => $at,
    ];

    DB::table('sale_transaction_details')->insert([
        $sale(1, 100, 2, 3, 5000, 1000, '2026-09-10 10:00:00', cancelled: 1),
        $sale(2, 100, 3, 1, 2500, 999, '2026-09-20 10:00:00'),
        $sale(3, 100, 2, 5, 12500, 999, '2026-09-21 10:00:00', status: 'void'),
        $sale(4, 400, 3, 2, 1600, 500, '2026-09-12 10:00:00'),
        $sale(5, 100, 2, 1, 2500, 999, '2026-10-02 10:00:00'),
    ]);
});

$september = ['start_at' => '2026-09-01', 'end_at' => '2026-09-30'];

function supplierCards(array $params = []): SupplierCardService
{
    request()->replace($params);

    return app(SupplierCardService::class);
}

it('merekap stok saat ini per supplier termasuk Tanpa Supplier', function () {
    $service = supplierCards();
    $rows = $service->listRows()->keyBy('key');

    expect($service->listRows()->pluck('key')->all())->toBe(['7', 'none'])
        ->and($rows[7])->toMatchArray(['name' => 'Yiu Yie', 'total_products' => 1, 'total_stock' => 18, 'stock_value' => 18 * 999, 'sell_value' => 18 * 2500])
        ->and($rows['none'])->toMatchArray(['is_none' => true, 'total_products' => 2, 'total_stock' => 11, 'stock_value' => 6 * 700 + 5 * 500, 'sell_value' => 6 * 1000 + 5 * 800]);

    expect($service->getListSummary())->toMatchArray([
        'total_suppliers' => 1,
        'suppliers_with_stock' => 1,
        'total_stock' => 29,
        'coverage' => round(17982 / (17982 + 6700) * 100, 1),
    ]);
});

it('menghormati filter lokasi dan pencarian di daftar', function () {
    $mojosari = supplierCards(['select_all_location' => '0', 'locs' => [3]])->listRows()->keyBy('key');

    expect($mojosari[7]['total_stock'])->toBe(4)
        ->and(supplierCards(['search' => 'yiu'])->listRows()->pluck('key')->all())->toBe(['7']);
});

it('menampilkan stok per toko, terakhir laku, dan umur stok di kartu', function () use ($september) {
    $this->travelTo(Carbon\Carbon::parse('2026-10-15 10:00', 'Asia/Jakarta'));
    $service = supplierCards($september);
    $rows = $service->stockRows($service->resolveSupplier('7'));

    expect($rows)->toHaveCount(1)
        ->and($rows->first())->toMatchArray([
            'sku' => 'K-100',
            'locations' => [2 => 14, 3 => 4],
            'total_stock' => 18,
            'stock_value' => 18 * 999,
            'last_sold_at' => '2026-10-02',
            'idle_days' => 13,
            'last_in_at' => '2026-09-15',
            'age_days' => 30,
        ]);
});

it('menghitung penjualan, barang masuk, dan sell-through periode', function () use ($september) {
    $service = supplierCards($september);
    $supplier = $service->resolveSupplier('7');

    expect($service->salesRows($supplier)->first())->toMatchArray([
        'qty' => 3,
        'revenue' => 7500,
        'cogs' => 2 * 1000 + 999,
        'profit' => 7500 - 2999,
        'transactions' => 2,
    ])->and($service->incomingRows($supplier)->all())->toHaveCount(1)
        ->and($service->incomingRows($supplier)->first())->toMatchArray(['qty' => 10, 'buying_price' => 2000, 'value' => 20000, 'location_name' => 'Tulangan']);

    expect($service->cardSummary($supplier))->toMatchArray([
        'total_stock' => 18,
        'sold_qty' => 3,
        'revenue' => 7500,
        'incoming_qty' => 10,
        'sell_through' => round(3 / 21 * 100, 1),
    ]);

    expect($service->salesByLocation($supplier)->pluck('revenue', 'name')->all())
        ->toBe(['Tulangan' => 5000, 'Mojosari' => 2500]);
});

it('kartu Tanpa Supplier memuat produk tanpa supplier dan supplier terhapus', function () use ($september) {
    $service = supplierCards($september);

    expect($service->stockRows(null)->pluck('sku')->sort()->values()->all())->toBe(['C-400', 'R-200'])
        ->and($service->salesRows(null)->pluck('sku')->all())->toBe(['C-400']);
});

it('menampilkan halaman daftar dan kartu supplier', function () use ($september) {
    $this->get(route('supplier-cards.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('reports/supplier-cards/index')
            ->has('locationOptions', 2)
            ->loadDeferredProps(fn (AssertableInertia $reload) => $reload
                ->has('pagination.data', 2)
                ->where('summary.total_stock', 29)));

    $this->get(route('supplier-cards.show', ['supplier' => 7, ...$september, 'tab' => 'sales']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('reports/supplier-cards/show')
            ->where('supplier.name', 'Yiu Yie')
            ->where('tab', 'sales')
            ->where('start_at', '2026-09-01')
            ->has('locations', 2)
            ->loadDeferredProps(fn (AssertableInertia $reload) => $reload
                ->has('pagination.data', 1)
                ->where('pagination.data.0.qty', 3)
                ->where('summary.sold_qty', 3)));

    $this->get(route('supplier-cards.show', ['supplier' => 'none']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('supplier.is_none', true));
});

it('menolak supplier entity lain atau yang sudah dihapus', function () {
    $this->get(route('supplier-cards.show', ['supplier' => 8]))->assertNotFound();
    $this->get(route('supplier-cards.show', ['supplier' => 9]))->assertNotFound();
});

it('mengunduh excel dan mencetak pdf', function () use ($september) {
    $this->travelTo(Carbon\Carbon::parse('2026-10-15 10:00', 'Asia/Jakarta'));

    $this->get(route('supplier-cards.export'))
        ->assertOk()
        ->assertDownload('Kartu-Supplier-Toko-A-2026-10-15.xlsx');
    $this->get(route('supplier-cards.show-export', ['supplier' => 7, ...$september]))
        ->assertOk()
        ->assertDownload('Kartu-Supplier-yiu-yie-2026-10-15.xlsx');

    $this->get(route('supplier-cards.pdf', ['raw' => 1]))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');
    $this->get(route('supplier-cards.show-pdf', ['supplier' => 'none', ...$september, 'raw' => 1]))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');
});
