<?php

namespace App\Http\Controllers;

use App\Services\AssetCategoryService;
use App\Services\ReportPdfService;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class AssetCategoryController extends Controller
{
    public function __construct(
        protected AssetCategoryService $service
    ) {}

    public function index(): Response
    {
        // Tabel & ringkasan memakai satu query yang sama (hasilnya disimpan di service).
        return Inertia::render('reports/stocks/assetsbycategories/index', [
            'locationOptions' => $this->service->getLocationOptions(),
            ...$this->service->periodDates(),
            'pagination' => Inertia::defer(fn () => $this->service->getCategoryAssets()),
            'summary' => Inertia::defer(fn () => $this->service->getAssetSummary()),
        ]);
    }

    public function pdf(ReportPdfService $pdf): HttpResponse
    {
        return $pdf->stream(
            'Laporan Nilai Aset Per Kategori',
            [
                ReportPdfService::column('name', 'Kategori'),
                ReportPdfService::column('total_products', 'Varian', 'number', true),
                ReportPdfService::column('opening_qty', 'Saldo Awal', 'number', true),
                ReportPdfService::column('opening_value', 'Nilai Awal', 'currency', true),
                ReportPdfService::column('qty_in', 'Masuk', 'number', true),
                ReportPdfService::column('qty_out', 'Keluar', 'number', true),
                ReportPdfService::column('closing_qty', 'Saldo Akhir', 'number', true),
                ReportPdfService::column('closing_value', 'Nilai Akhir', 'currency', true),
                ReportPdfService::column('closing_sell_value', 'Est. Nilai Jual', 'currency', true),
            ],
            $this->service->rows()->take(ReportPdfService::MAX_ROWS + 1),
            [
                'Periode' => $this->service->periodLabel(),
                'Lokasi' => $pdf->locationsLabel(),
                'Harga' => 'HPP & harga jual produk saat ini',
            ],
            function (): array {
                $summary = $this->service->getAssetSummary();

                return [
                    'Nilai Saldo Awal' => 'Rp '.number_format($summary['opening_value'], 0, ',', '.'),
                    'Nilai Saldo Akhir' => 'Rp '.number_format($summary['closing_value'], 0, ',', '.'),
                    'Est. Nilai Jual' => 'Rp '.number_format($summary['closing_sell_value'], 0, ',', '.'),
                    'Qty Akhir' => number_format($summary['closing_qty'], 0, ',', '.'),
                ];
            },
        );
    }
}
