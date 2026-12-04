<?php

namespace App\Http\Controllers;

use App\Exports\MultiSheetExport;
use App\Exports\Sheets\ArraySheet;
use App\Models\Supplier;
use App\Services\ReportPdfService;
use App\Services\SupplierCardService;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Kartu Supplier: daftar supplier dengan stok saat ini, lalu kartu per supplier
 * (identitas, ringkasan, stok per toko, penjualan, barang masuk).
 */
class SupplierCardController extends Controller
{
    public const TABS = ['stock', 'sales', 'incoming'];

    public function __construct(
        protected SupplierCardService $service
    ) {}

    public function index(): Response
    {
        return Inertia::render('reports/supplier-cards/index', [
            'locationOptions' => $this->service->getLocationOptions(),
            'pagination' => Inertia::defer(fn () => $this->service->getList()),
            'summary' => Inertia::defer(fn () => $this->service->getListSummary()),
        ]);
    }

    public function show(string $supplier): Response
    {
        $model = $this->service->resolveSupplier($supplier);
        $tab = $this->tab();

        return Inertia::render('reports/supplier-cards/show', [
            'supplier' => $this->service->identity($model),
            'tab' => $tab,
            'locationOptions' => $this->service->getLocationOptions(),
            'locations' => $this->service->selectedLocations(),
            ...$this->service->periodDates(),
            'summary' => Inertia::defer(fn () => $this->service->cardSummary($model)),
            'salesByLocation' => Inertia::defer(fn () => $this->service->salesByLocation($model)),
            'pagination' => Inertia::defer(fn () => $this->service->paginate(
                $this->service->filterProducts($this->tabRows($model, $tab))
            )),
        ]);
    }

    public function pdf(ReportPdfService $pdf): HttpResponse
    {
        $summary = $this->service->getListSummary();

        return $pdf->stream(
            'Kartu Supplier - Rekap Stok',
            [
                ReportPdfService::column('code', 'Kode'),
                ReportPdfService::column('name', 'Supplier'),
                ReportPdfService::column('total_products', 'Varian', 'number', true),
                ReportPdfService::column('total_stock', 'Stok', 'number', true),
                ReportPdfService::column('stock_value', 'Nilai Stok (HPP)', 'currency', true),
                ReportPdfService::column('sell_value', 'Est. Nilai Jual', 'currency', true),
                ReportPdfService::column('share', 'Porsi (%)'),
            ],
            $this->service->listRows()
                ->filter(fn (array $row) => $row['total_stock'] !== 0)
                ->map(fn (array $row) => [...$row, 'code' => $row['code'] ?? '-', 'share' => number_format($row['share'], 1, ',', '.')])
                ->values(),
            [
                'Lokasi' => $pdf->locationsLabel(),
                'Posisi Stok' => now()->locale('id')->translatedFormat('d F Y H:i'),
                'Harga' => 'HPP & harga jual produk saat ini',
            ],
            [
                'Supplier Berstok' => number_format($summary['suppliers_with_stock'], 0, ',', '.'),
                'Total Stok' => number_format($summary['total_stock'], 0, ',', '.'),
                'Nilai Stok' => 'Rp '.number_format($summary['stock_value'], 0, ',', '.'),
                'Est. Nilai Jual' => 'Rp '.number_format($summary['sell_value'], 0, ',', '.'),
            ],
            'portrait',
        );
    }

    public function export(): BinaryFileResponse
    {
        $locations = $this->service->selectedLocations();

        $recap = $this->service->listRows()->map(fn (array $row) => [
            $row['code'] ?? '-',
            $row['name'],
            $row['initial'] ?? '',
            $row['total_products'],
            $row['total_stock'],
            $row['stock_value'],
            $row['sell_value'],
            $row['share'],
        ])->all();

        $detail = $this->service->allStockRows()->map(fn (array $row) => [
            $row['supplier_code'] ?? '-',
            $row['supplier_name'],
            (string) $row['sku'],
            $row['name'],
            $row['category_name'] ?? '-',
            $row['unit_name'],
            ...$locations->map(fn (array $location) => $row['locations'][$location['id']] ?? 0)->all(),
            $row['total_stock'],
            $row['hpp'],
            $row['stock_value'],
            $row['sell_price'],
            $row['sell_value'],
        ])->all();

        $locationCount = $locations->count();

        return Excel::download(new MultiSheetExport([
            new ArraySheet(
                'Rekap Supplier',
                ['Kode', 'Supplier', 'Inisial', 'Varian', 'Stok', 'Nilai Stok (HPP)', 'Est. Nilai Jual', 'Porsi Nilai (%)'],
                $recap,
                [4, 5, 6, 7],
            ),
            new ArraySheet(
                'Detail Produk',
                ['Kode Supplier', 'Supplier', 'SKU', 'Produk', 'Kategori', 'Satuan', ...$locations->pluck('name')->all(), 'Total Stok', 'HPP', 'Nilai Stok', 'Harga Jual', 'Est. Nilai Jual'],
                $detail,
                range(7, 11 + $locationCount),
                [3],
            ),
        ]), 'Kartu-Supplier-'.$this->entitySlug().'-'.now()->format('Y-m-d').'.xlsx');
    }

    public function showPdf(ReportPdfService $pdf, string $supplier): HttpResponse
    {
        $model = $this->service->resolveSupplier($supplier);
        $identity = $this->service->identity($model);
        $summary = $this->service->cardSummary($model);
        $locations = $this->service->selectedLocations();

        $stockColumns = [
            ReportPdfService::column('sku', 'SKU'),
            ReportPdfService::column('name', 'Produk'),
            ...$locations->map(fn (array $location) => ReportPdfService::column('loc_'.$location['id'], $location['name'], 'number', true))->all(),
            ReportPdfService::column('total_stock', 'Total', 'number', true),
            ReportPdfService::column('stock_value', 'Nilai HPP', 'currency', true),
            ReportPdfService::column('last_sold_at', 'Terakhir Laku'),
        ];

        $stockRows = $this->service->stockRows($model)->map(function (array $row) use ($locations) {
            foreach ($locations as $location) {
                $row['loc_'.$location['id']] = $row['locations'][$location['id']] ?? 0;
            }
            $row['last_sold_at'] = $row['last_sold_at'] ?? 'Belum pernah';

            return $row;
        });

        return $pdf->stream(
            'Kartu Supplier - '.$identity['name'],
            $stockColumns,
            $stockRows->take(ReportPdfService::MAX_ROWS + 1),
            array_filter([
                'Supplier' => trim(($identity['code'] ? $identity['code'].' · ' : '').$identity['name']),
                'Kontak' => collect([$identity['phone'], $identity['email']])->filter()->implode(' · ') ?: null,
                'Lokasi' => $pdf->locationsLabel(),
                'Periode Jual/Masuk' => $summary['period_label'],
                'Posisi Stok' => now()->locale('id')->translatedFormat('d F Y H:i'),
            ]),
            [
                'Stok' => number_format($summary['total_stock'], 0, ',', '.').' unit',
                'Nilai Stok' => 'Rp '.number_format($summary['stock_value'], 0, ',', '.'),
                'Terjual' => number_format($summary['sold_qty'], 0, ',', '.').' unit',
                'Omzet' => 'Rp '.number_format($summary['revenue'], 0, ',', '.'),
                'Sell-through' => number_format($summary['sell_through'], 1, ',', '.').'%',
            ],
            'landscape',
            [
                [
                    'title' => 'Penjualan ('.$summary['period_label'].')',
                    'columns' => [
                        ReportPdfService::column('sku', 'SKU'),
                        ReportPdfService::column('name', 'Produk'),
                        ReportPdfService::column('qty', 'Qty', 'number', true),
                        ReportPdfService::column('revenue', 'Omzet', 'currency', true),
                        ReportPdfService::column('cogs', 'HPP', 'currency', true),
                        ReportPdfService::column('profit', 'Laba Kotor', 'currency', true),
                        ReportPdfService::column('last_sold_at', 'Terakhir Laku'),
                    ],
                    'rows' => $this->service->salesRows($model)->take(ReportPdfService::MAX_ROWS + 1),
                ],
            ],
        );
    }

    public function showExport(string $supplier): BinaryFileResponse
    {
        $model = $this->service->resolveSupplier($supplier);
        $identity = $this->service->identity($model);
        $summary = $this->service->cardSummary($model);
        $locations = $this->service->selectedLocations();
        $locationCount = $locations->count();

        $overview = [
            ['Supplier', $identity['name']],
            ['Kode', $identity['code'] ?? '-'],
            ['Kontak', collect([$identity['phone'], $identity['email']])->filter()->implode(' · ') ?: '-'],
            ['Alamat', $identity['address'] ?? '-'],
            ['Periode penjualan & barang masuk', $summary['period_label']],
            ['Varian berstok', $summary['total_products']],
            ['Total stok (unit)', $summary['total_stock']],
            ['Nilai stok (HPP)', $summary['stock_value']],
            ['Est. nilai jual', $summary['sell_value']],
            ['Barang masuk (unit)', $summary['incoming_qty']],
            ['Nilai barang masuk', $summary['incoming_value']],
            ['Terjual (unit)', $summary['sold_qty']],
            ['Omzet', $summary['revenue']],
            ['Laba kotor', $summary['profit']],
            ['Margin (%)', $summary['margin']],
            ['Sell-through (%)', $summary['sell_through']],
            ['Produk tidak laku > 90 hari', $summary['idle_products']],
            ['Terakhir terjual', $summary['last_sold_at'] ?? '-'],
        ];

        $stock = $this->service->stockRows($model)->map(fn (array $row) => [
            (string) $row['sku'],
            $row['name'],
            $row['category_name'] ?? '-',
            $row['unit_name'],
            ...$locations->map(fn (array $location) => $row['locations'][$location['id']] ?? 0)->all(),
            $row['total_stock'],
            $row['hpp'],
            $row['stock_value'],
            $row['sell_price'],
            $row['sell_value'],
            $row['last_sold_at'] ?? 'Belum pernah',
            $row['idle_days'],
            $row['last_in_at'] ?? '-',
            $row['age_days'],
        ])->all();

        $sales = $this->service->salesRows($model)->map(fn (array $row) => [
            (string) $row['sku'],
            $row['name'],
            $row['category_name'] ?? '-',
            $row['qty'],
            $row['transactions'],
            $row['revenue'],
            $row['cogs'],
            $row['profit'],
            $row['last_sold_at'] ?? '-',
        ])->all();

        $incoming = $this->service->incomingRows($model)->map(fn (array $row) => [
            $row['date'],
            (string) $row['sku'],
            $row['name'],
            $row['location_name'],
            $row['qty'],
            $row['buying_price'],
            $row['value'],
        ])->all();

        $fileName = 'Kartu-Supplier-'.Str::slug($identity['name']).'-'.now()->format('Y-m-d').'.xlsx';

        return Excel::download(new MultiSheetExport([
            new ArraySheet('Ringkasan', ['Keterangan', 'Nilai'], $overview, [2]),
            new ArraySheet(
                'Stok',
                ['SKU', 'Produk', 'Kategori', 'Satuan', ...$locations->pluck('name')->all(), 'Total Stok', 'HPP', 'Nilai Stok', 'Harga Jual', 'Est. Nilai Jual', 'Terakhir Terjual', 'Hari Tidak Laku', 'Terakhir Masuk', 'Umur Stok (hari)'],
                $stock,
                [...range(5, 9 + $locationCount), 11 + $locationCount, 13 + $locationCount],
                [1],
            ),
            new ArraySheet('Penjualan', ['SKU', 'Produk', 'Kategori', 'Qty', 'Transaksi', 'Omzet', 'HPP', 'Laba Kotor', 'Terakhir Terjual'], $sales, [4, 5, 6, 7, 8], [1]),
            new ArraySheet('Barang Masuk', ['Tanggal', 'SKU', 'Produk', 'Toko', 'Qty', 'Harga Beli', 'Nilai'], $incoming, [5, 6, 7], [2]),
        ]), $fileName);
    }

    private function tab(): string
    {
        return in_array(request('tab'), self::TABS, true) ? request('tab') : 'stock';
    }

    private function tabRows(?Supplier $supplier, string $tab): Collection
    {
        return match ($tab) {
            'sales' => $this->service->salesRows($supplier),
            'incoming' => $this->service->incomingRows($supplier),
            default => $this->service->stockRows($supplier),
        };
    }

    private function entitySlug(): string
    {
        return str_replace(' ', '-', (string) (auth()->user()?->entity?->name ?? 'Entity'));
    }
}
