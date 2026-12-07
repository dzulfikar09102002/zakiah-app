<?php

use App\Models\Employee;
use App\Models\ProductStockMovement;
use App\Models\ProductTransferService;
use App\Models\SaleTransaction;
use App\Models\User;
use App\Services\SaleTransactionService;
use App\Services\StockReconciliationService;
use App\Services\StockTransferService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Jaminan integritas stok: setiap perubahan saldo lewat pergerakan stok, dan aksi dokumen
 * (tolak/batal transfer, void) tidak bisa mencatat pergerakan dua kali.
 */
beforeEach(function () {
    Schema::create('entities', function (Blueprint $table) {
        $table->id();
        $table->softDeletes();
        $table->timestamps();
    });
    Schema::create('employees', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->unsignedBigInteger('entity_id');
        $table->string('first_name')->nullable();
        $table->string('last_name')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
    Schema::create('locations', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('entity_id');
        $table->string('name');
        $table->string('timezone')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
    Schema::create('products', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('entity_id');
        $table->string('name');
        $table->string('sku')->nullable();
        $table->string('barcode')->nullable();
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
        $table->integer('last_in_stock')->default(0);
        $table->integer('last_out_stock')->default(0);
        $table->integer('last_buy_price')->default(0);
        $table->integer('average_buy_price')->default(0);
        $table->integer('lowest_buy_price')->default(0);
        $table->integer('highest_buy_price')->default(0);
        $table->char('checksum', 32)->unique();
        $table->softDeletes();
        $table->timestamps();
    });
    Schema::create('product_stock_movements', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('product_id');
        $table->unsignedBigInteger('location_id');
        $table->unsignedBigInteger('product_unit_id');
        $table->unsignedBigInteger('original_product_unit_id')->nullable();
        $table->string('resource_type');
        $table->unsignedBigInteger('resource_id');
        $table->unsignedInteger('original_stock_in')->default(0);
        $table->unsignedInteger('original_stock_out')->default(0);
        $table->unsignedInteger('original_buying_price')->default(0);
        $table->unsignedInteger('conversion_stock')->default(0);
        $table->unsignedInteger('stock_in');
        $table->unsignedInteger('stock_out');
        $table->unsignedInteger('buying_price');
        $table->timestamps();
    });
    Schema::create('product_transfer_services', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('entity_id');
        $table->string('code')->nullable();
        $table->unsignedBigInteger('from_location_id');
        $table->unsignedBigInteger('to_location_id');
        $table->string('status');
        $table->boolean('auto_approve')->default(false);
        $table->unsignedBigInteger('employee_rejected_by')->nullable();
        $table->timestamp('rejected_at')->nullable();
        $table->timestamp('local_rejected_at')->nullable();
        $table->text('rejected_note')->nullable();
        $table->unsignedBigInteger('employee_cancelled_by')->nullable();
        $table->timestamp('cancelled_at')->nullable();
        $table->timestamp('local_cancelled_at')->nullable();
        $table->text('cancelled_note')->nullable();
        $table->unsignedBigInteger('updated_by')->nullable();
        $table->timestamps();
    });
    Schema::create('product_transfer_service_details', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('product_transfer_service_id');
        $table->unsignedBigInteger('product_id');
        $table->unsignedBigInteger('product_unit_id');
        $table->unsignedBigInteger('original_product_unit_id')->nullable();
        $table->integer('quantity');
        $table->integer('buying_price')->default(0);
        $table->timestamps();
    });
    Schema::create('sale_transactions', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('entity_id');
        $table->unsignedBigInteger('location_id');
        $table->string('location_timezone')->default('Asia/Jakarta');
        $table->string('status')->default('ok');
        $table->integer('refunded_amount')->default(0);
        $table->unsignedBigInteger('void_by')->nullable();
        $table->timestamp('void_at')->nullable();
        $table->timestamp('local_void_at')->nullable();
        $table->string('void_reason')->nullable();
        $table->text('void_notes')->nullable();
        $table->timestamps();
    });
    Schema::create('sale_transaction_details', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('sale_transaction_id');
        $table->unsignedBigInteger('product_id');
        $table->unsignedBigInteger('product_unit_id');
        $table->integer('quantity');
        $table->integer('cancelled_quantity')->default(0);
        $table->string('status')->default('ok');
        $table->timestamps();
    });
    Schema::create('sale_refunds', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('sale_transaction_id');
        $table->timestamps();
    });

    $user = User::factory()->create();

    DB::table('entities')->insert(['id' => 1]);
    DB::table('employees')->insert(['id' => 5, 'user_id' => $user->id, 'entity_id' => 1]);
    DB::table('locations')->insert([
        ['id' => 2, 'entity_id' => 1, 'name' => 'Tulangan', 'timezone' => 'Asia/Jakarta'],
        ['id' => 3, 'entity_id' => 1, 'name' => 'Mojosari', 'timezone' => 'Asia/Jakarta'],
    ]);
    DB::table('products')->insert(['id' => 100, 'entity_id' => 1, 'name' => 'Atasan', 'cost_of_goods_sold' => 80000]);

    $this->actingAs($user);
});

function moveStock(int $in, int $out, int $price = 85000, int $locationId = 2): void
{
    $movement = new ProductStockMovement;
    $movement->product_id = 100;
    $movement->location_id = $locationId;
    $movement->product_unit_id = 1;
    $movement->resource_type = 'Test';
    $movement->resource_id = 1;
    $movement->original_stock_in = $in;
    $movement->original_stock_out = $out;
    $movement->original_buying_price = $price;
    $movement->conversion_stock = 1;
    $movement->stock_in = $in;
    $movement->stock_out = $out;
    $movement->buying_price = $price;
    $movement->save();
}

function stockOf(int $locationId = 2): int
{
    return (int) DB::table('product_location_stocks')
        ->where('product_id', 100)
        ->where('location_id', $locationId)
        ->value('stock');
}

function ledgerOf(int $locationId = 2): int
{
    return (int) DB::table('product_stock_movements')
        ->where('product_id', 100)
        ->where('location_id', $locationId)
        ->selectRaw('COALESCE(SUM(stock_in), 0) - COALESCE(SUM(stock_out), 0) AS net')
        ->value('net');
}

it('membuat baris stok baru dan mengubah saldo lewat pergerakan', function () {
    moveStock(in: 17, out: 0, price: 85000);
    moveStock(in: 0, out: 4, price: 85000);
    moveStock(in: 3, out: 0, price: 75000);

    $row = DB::table('product_location_stocks')->where('product_id', 100)->where('location_id', 2)->first();

    expect(DB::table('product_location_stocks')->count())->toBe(1)
        ->and((int) $row->stock)->toBe(16)
        ->and(stockOf())->toBe(ledgerOf())
        ->and((int) $row->lowest_buy_price)->toBe(75000)
        ->and((int) $row->highest_buy_price)->toBe(85000)
        ->and((int) $row->last_buy_price)->toBe(75000)
        ->and((int) $row->last_in_stock)->toBe(3)
        ->and((int) $row->last_out_stock)->toBe(0);
});

it('menambah ke saldo yang ada tanpa menimpa perubahan lain', function () {
    moveStock(in: 10, out: 0);

    // Perubahan dari aplikasi lain (mis. kasir) langsung di database.
    DB::table('product_location_stocks')->where('product_id', 100)->update(['stock' => DB::raw('stock - 2')]);

    moveStock(in: 0, out: 1);

    expect(stockOf())->toBe(7);
});

it('memakai baris stok aktif, bukan baris yang sudah dihapus', function () {
    DB::table('product_location_stocks')->insert([
        'id' => 1, 'product_id' => 100, 'location_id' => 2, 'product_unit_id' => 1,
        'stock' => 99, 'checksum' => 'deleted-row', 'deleted_at' => now(),
    ]);

    moveStock(in: 5, out: 0);

    expect((int) DB::table('product_location_stocks')->where('id', 1)->value('stock'))->toBe(99)
        ->and((int) DB::table('product_location_stocks')->whereNull('deleted_at')->value('stock'))->toBe(5);
});

function requestedTransfer(): ProductTransferService
{
    DB::table('product_transfer_services')->insert([
        'id' => 1, 'entity_id' => 1, 'code' => 'TRF-1', 'from_location_id' => 2, 'to_location_id' => 3, 'status' => 'requested',
    ]);
    DB::table('product_transfer_service_details')->insert([
        'id' => 1, 'product_transfer_service_id' => 1, 'product_id' => 100, 'product_unit_id' => 1, 'quantity' => 5, 'buying_price' => 85000,
    ]);

    moveStock(in: 20, out: 0);
    moveStock(in: 0, out: 5); // cadangan saat transfer diajukan

    return ProductTransferService::findOrFail(1);
}

it('menolak transfer hanya sekali walau tombol ditekan dua kali', function () {
    $first = requestedTransfer();
    $stale = ProductTransferService::findOrFail(1);
    $service = new StockTransferService;

    $service->reject($first, 'salah kirim');

    expect(fn () => $service->reject($stale, 'klik ganda'))->toThrow(ValidationException::class)
        ->and(stockOf())->toBe(20)
        ->and(stockOf())->toBe(ledgerOf());
});

it('tidak bisa membatalkan transfer yang sudah ditolak', function () {
    $transfer = requestedTransfer();
    $stale = ProductTransferService::findOrFail(1);
    $service = new StockTransferService;

    $service->reject($transfer, null);

    expect(fn () => $service->cancel($stale, null))->toThrow(ValidationException::class)
        ->and(stockOf())->toBe(20);
});

function sale(int $quantity = 3, int $cancelled = 0, int $refunded = 0): SaleTransaction
{
    DB::table('sale_transactions')->insert(['id' => 1, 'entity_id' => 1, 'location_id' => 2, 'refunded_amount' => $refunded]);
    DB::table('sale_transaction_details')->insert([
        'id' => 1, 'sale_transaction_id' => 1, 'product_id' => 100, 'product_unit_id' => 1,
        'quantity' => $quantity, 'cancelled_quantity' => $cancelled,
    ]);

    moveStock(in: 10, out: 0);
    moveStock(in: 0, out: $quantity);

    return SaleTransaction::findOrFail(1);
}

function employee(): Employee
{
    return Employee::findOrFail(5);
}

it('void mengembalikan stok sekali saja walau dikirim dua kali', function () {
    $sale = sale(quantity: 3);
    $stale = SaleTransaction::findOrFail(1);
    $service = new SaleTransactionService;

    $service->void($sale, employee(), ['reason' => 'salah input', 'notes' => '-']);

    expect(fn () => $service->void($stale, employee(), ['reason' => 'salah input', 'notes' => '-']))
        ->toThrow(ValidationException::class)
        ->and(stockOf())->toBe(10)
        ->and(stockOf())->toBe(ledgerOf());
});

it('menolak void transaksi yang sudah pernah di-refund', function () {
    $sale = sale(quantity: 3, cancelled: 1, refunded: 100000);
    DB::table('sale_refunds')->insert(['sale_transaction_id' => 1]);

    expect(fn () => (new SaleTransactionService)->void($sale, employee(), ['reason' => 'x', 'notes' => '-']))
        ->toThrow(ValidationException::class, 'sudah pernah di-refund')
        ->and(DB::table('sale_transactions')->value('status'))->toBe('ok')
        ->and(stockOf())->toBe(7);
});

function stockRowId(int $locationId = 2): int
{
    return (int) DB::table('product_location_stocks')
        ->where('product_id', 100)
        ->where('location_id', $locationId)
        ->value('id');
}

/** Tulangan: stok 7, riwayat 10 (kurang 3). Mojosari: stok 6, riwayat 4 (lebih 2). Gudang: stok 5 tanpa riwayat. */
function seedMismatches(): void
{
    DB::table('locations')->insert(['id' => 4, 'entity_id' => 1, 'name' => 'GUDANG UTAMA', 'timezone' => 'Asia/Jakarta']);

    moveStock(in: 10, out: 0, locationId: 2);
    moveStock(in: 4, out: 0, locationId: 3);
    DB::table('product_location_stocks')->where('location_id', 2)->update(['stock' => 7]);
    DB::table('product_location_stocks')->where('location_id', 3)->update(['stock' => 6]);
    DB::table('product_location_stocks')->insert([
        'product_id' => 100, 'location_id' => 4, 'product_unit_id' => 1, 'stock' => 5, 'checksum' => 'gudang',
    ]);
}

it('rekonsiliasi menampilkan selisih toko dan menyembunyikan gudang', function () {
    seedMismatches();
    $service = app(StockReconciliationService::class);

    $page = $service->paginate();
    $rows = collect($page->items())->keyBy('location_id');

    expect($page->perPage())->toBe(10);
    $summary = $service->summary();

    expect($rows->keys()->sort()->values()->all())->toBe([2, 3])
        ->and($rows[2]['difference'])->toBe(-3)
        ->and($rows[3]['difference'])->toBe(2)
        ->and($summary['items'])->toBe(2)
        ->and($summary['under_qty'])->toBe(3)
        ->and($summary['over_qty'])->toBe(2);

    request()->merge(['gudang' => '1']);
    expect(app(StockReconciliationService::class)->summary()['items'])->toBe(3);
});

it('menu rekonsiliasi hanya membaca: stok dan riwayat tidak berubah', function () {
    seedMismatches();
    $before = DB::table('product_stock_movements')->count();

    app(StockReconciliationService::class)->summary();
    app(StockReconciliationService::class)->paginate();

    expect(DB::table('product_stock_movements')->count())->toBe($before)
        ->and(stockOf(2))->toBe(7)
        ->and(stockOf(3))->toBe(6);
});

it('jejak stok memuat riwayat pergerakan', function () {
    seedMismatches();

    $trail = app(StockReconciliationService::class)->trail(stockRowId(2));

    expect($trail['stock'])->toBe(7)
        ->and($trail['ledger'])->toBe(10)
        ->and($trail['movements'])->toHaveCount(1)
        ->and($trail['movements'][0]['balance'])->toBe(10);
});
