<?php

use App\Services\StockValuationReportService;
use Illuminate\Support\Collection;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->withoutVite();
    $this->actingAs(createStockLedgerFixture());
});

function valuationRows(array $params): Collection
{
    request()->replace($params);

    return (new StockValuationReportService)->rows();
}

it('hitung saldo awal, masuk, keluar, dan saldo akhir mundur dari stok sekarang', function () {
    $kemeja = valuationRows(['start_at' => '2026-09-01', 'end_at' => '2026-09-30'])->firstWhere('product_sku', 'K-100');

    // Tulangan: stok 14, sejak 1 Sep WIB: −2 +10 −3 = +5 → awal 9; setelah Sep: −3 → akhir 17.
    // Mojosari: 4 tanpa movement. Gabungan: awal 13, akhir 21.
    expect($kemeja)->toMatchArray([
        'opening_qty' => 13,
        'qty_in' => 10,
        'qty_out' => 2,
        'closing_qty' => 21,
        'hpp' => 999,
        'opening_value' => 13 * 999,
        'closing_value' => 21 * 999,
    ]);
});

it('saldo akhir bulan sama dengan saldo awal bulan berikutnya', function () {
    $september = valuationRows(['start_at' => '2026-09-01', 'end_at' => '2026-09-30'])->firstWhere('product_sku', 'K-100');
    $oktober = valuationRows(['start_at' => '2026-10-01', 'end_at' => '2026-10-31'])->firstWhere('product_sku', 'K-100');

    expect($oktober['opening_qty'])->toBe($september['closing_qty'])
        ->and($oktober['opening_value'])->toBe($september['closing_value'])
        ->and($oktober['closing_qty'])->toBe(18);
});

it('memakai HPP produk terakhir dan melewati baris kosong', function () {
    $rows = valuationRows(['start_at' => '2026-09-01', 'end_at' => '2026-09-30']);
    $rok = $rows->firstWhere('product_sku', 'R-200');

    expect($rok)->toMatchArray(['opening_qty' => 6, 'closing_qty' => 6, 'hpp' => 700, 'opening_value' => 4200, 'closing_value' => 4200])
        ->and($rows->pluck('product_sku')->all())->not->toContain('X-300');
});

it('menghormati filter lokasi', function () {
    $hanyaMojosari = valuationRows(['start_at' => '2026-09-01', 'end_at' => '2026-09-30', 'select_all_location' => '0', 'locs' => [3]])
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
            ->missing('mode')
            ->has('locationOptions', 2));
});

it('mengunduh export excel', function () {
    $this->get(route('report-stock-valuation.export', ['start_at' => '2026-09-01', 'end_at' => '2026-09-30']))
        ->assertOk()
        ->assertDownload('Nilai-Stok-Toko-A-2026-09-01_2026-09-30.xlsx');
});

it('mencetak pdf', function () {
    $this->get(route('report-stock-valuation.pdf', ['start_at' => '2026-09-01', 'end_at' => '2026-09-30', 'raw' => 1]))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');
});

it('menerima rentang tanggal bebas dengan batas hari WIB', function () {
    // 1–14 Sep WIB: hanya penjualan 1 Sep 01:00 WIB (−2); pembelian 15 Sep belum masuk.
    // Nilai tetap memakai HPP produk terakhir (999), bukan harga beli per tanggal.
    $kemeja = valuationRows(['start_at' => '2026-09-01', 'end_at' => '2026-09-14'])->firstWhere('product_sku', 'K-100');

    expect($kemeja)->toMatchArray([
        'opening_qty' => 13,
        'qty_in' => 0,
        'qty_out' => 2,
        'closing_qty' => 11,
        'closing_value' => 11 * 999,
    ]);

    // Rentang terbalik ditukar; 15 Sep ikut sehingga pembelian masuk.
    $sampai15 = valuationRows(['start_at' => '2026-09-15', 'end_at' => '2026-09-01'])->firstWhere('product_sku', 'K-100');

    expect($sampai15)->toMatchArray(['opening_qty' => 13, 'qty_in' => 10, 'closing_qty' => 21]);
});

it('default periode adalah bulan berjalan', function () {
    $this->travelTo(Carbon\Carbon::parse('2026-11-27 10:00', 'Asia/Jakarta'));
    request()->replace([]);

    expect((new StockValuationReportService)->periodDates())
        ->toBe(['start_at' => '2026-11-01', 'end_at' => '2026-11-30']);
});

it('menghitung nilai jual saldo akhir dengan harga jual saat ini', function () {
    $rows = valuationRows(['start_at' => '2026-09-01', 'end_at' => '2026-09-30']);

    expect($rows->firstWhere('product_sku', 'K-100'))
        ->toMatchArray(['sell_price' => 2500, 'closing_sell_value' => 21 * 2500])
        ->and($rows->firstWhere('product_sku', 'C-400'))
        ->toMatchArray(['closing_qty' => 5, 'closing_sell_value' => 4000]);

    $summary = (new StockValuationReportService)->getSummary();

    // Kemeja 52.500 + Rok 6 × 1.000 + Celana 4.000.
    expect($summary['closing_sell_value'])->toBe(62500);
});

it('melewati produk tanpa stok dan tanpa mutasi', function () {
    expect(valuationRows(['start_at' => '2026-09-01', 'end_at' => '2026-09-30'])->pluck('product_sku')->all())
        ->not->toContain('H-500');
});

it('mengirim rincian per item untuk modal saldo awal dan akhir', function () {
    $response = $this->getJson(route('report-stock-valuation.detail', ['start_at' => '2026-09-01', 'end_at' => '2026-09-30']))
        ->assertOk();

    $rows = collect($response->json('rows'));
    $kemeja = $rows->firstWhere(1, 'K-100');

    // [produk, sku, satuan, hpp, qty awal, qty akhir]
    expect($kemeja[3])->toBe(999)
        ->and($kemeja[4])->toBe(13)
        ->and($kemeja[5])->toBe(21);

    // Total rincian = total kartu ringkasan.
    request()->replace(['start_at' => '2026-09-01', 'end_at' => '2026-09-30']);
    $summary = (new StockValuationReportService)->getSummary();

    expect($rows->sum(fn ($r) => $r[3] * $r[4]))->toBe($summary['opening_value'])
        ->and($rows->sum(fn ($r) => $r[3] * $r[5]))->toBe($summary['closing_value'])
        ->and($rows->sum(4))->toBe($summary['opening_qty']);
});
