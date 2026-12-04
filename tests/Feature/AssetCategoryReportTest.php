<?php

use App\Services\AssetCategoryService;
use App\Services\StockValuationReportService;
use Illuminate\Support\Collection;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->withoutVite();
    $this->actingAs(createStockLedgerFixture());
});

function assetRows(array $params): Collection
{
    request()->replace($params);

    return app(AssetCategoryService::class)->rows();
}

it('merekap saldo, mutasi, nilai HPP terakhir, dan nilai jual per kategori', function () {
    $rows = assetRows(['start_at' => '2026-09-01', 'end_at' => '2026-09-30']);

    // Atasan = Kemeja (awal 13, akhir 21, HPP 999, jual 2500) + Rok (6, HPP 700, jual 1000).
    expect($rows->firstWhere('name', 'Atasan'))->toMatchArray([
        'total_products' => 2,
        'opening_qty' => 19,
        'opening_value' => 13 * 999 + 6 * 700,
        'qty_in' => 10,
        'qty_out' => 2,
        'closing_qty' => 27,
        'closing_value' => 21 * 999 + 6 * 700,
        'closing_sell_value' => 21 * 2500 + 6 * 1000,
    ])->and($rows->firstWhere('name', 'Bawahan'))->toMatchArray([
        'total_products' => 1,
        'opening_qty' => 5,
        'opening_value' => 2500,
        'closing_qty' => 5,
        'closing_value' => 2500,
        'closing_sell_value' => 4000,
    ]);

    // Kategori tanpa stok/mutasi dan produk entity lain tidak muncul.
    expect($rows->pluck('name')->all())->toBe(['Atasan', 'Bawahan']);
});

it('totalnya sama dengan Laporan Nilai Stok', function () {
    request()->replace(['start_at' => '2026-09-01', 'end_at' => '2026-09-30']);

    $asset = app(AssetCategoryService::class)->getAssetSummary();
    $valuation = (new StockValuationReportService)->getSummary();

    foreach (['opening_qty', 'opening_value', 'qty_in', 'qty_out', 'closing_qty', 'closing_value', 'closing_sell_value'] as $key) {
        expect($asset[$key])->toBe($valuation[$key], $key);
    }

    expect($asset)->toMatchArray(['total_categories' => 2, 'total_products' => 3]);
});

it('menghormati filter lokasi dan tanggal', function () {
    $mojosari = assetRows(['start_at' => '2026-09-01', 'end_at' => '2026-09-30', 'select_all_location' => '0', 'locs' => [3]]);

    expect($mojosari->firstWhere('name', 'Atasan'))->toMatchArray(['opening_qty' => 10, 'qty_in' => 0, 'closing_qty' => 10]);

    // 1–14 Sep: pembelian 15 Sep belum masuk; nilai tetap pakai HPP terakhir.
    $awalSep = assetRows(['start_at' => '2026-09-01', 'end_at' => '2026-09-14'])->firstWhere('name', 'Atasan');

    expect($awalSep)->toMatchArray(['qty_in' => 0, 'closing_qty' => 17, 'closing_value' => 11 * 999 + 6 * 700]);
});

it('mencari berdasarkan nama kategori', function () {
    expect(assetRows(['start_at' => '2026-09-01', 'end_at' => '2026-09-30', 'search' => 'bawah'])->pluck('name')->all())
        ->toBe(['Bawahan']);
});

it('menampilkan halaman dengan filter tanggal', function () {
    $this->get(route('reports.assets-by-category.index', ['start_at' => '2026-09-01', 'end_at' => '2026-09-30']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('reports/stocks/assetsbycategories/index')
            ->where('start_at', '2026-09-01')
            ->where('end_at', '2026-09-30')
            ->has('locationOptions', 2)
            ->missing('pagination')
            ->loadDeferredProps(fn (AssertableInertia $reload) => $reload
                ->has('pagination.data', 2)
                ->where('summary.total_categories', 2)));
});

it('mencetak pdf', function () {
    $this->get(route('reports.assets-by-category.pdf', ['start_at' => '2026-09-01', 'end_at' => '2026-09-30', 'raw' => 1]))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');
});
