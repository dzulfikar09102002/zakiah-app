<?php

namespace App\Http\Controllers;

use App\Exports\StockValuationExport;
use App\Services\ReportPdfService;
use App\Services\StockValuationReportService;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class StockValuationReportController extends Controller
{
    public function __construct(
        protected StockValuationReportService $service
    ) {}

    public function index(): Response
    {
        return Inertia::render('reports/stocks/valuations/index', [
            'locationOptions' => $this->service->getLocationOptions(),
            ...$this->service->periodDates(),
            'mode' => $this->service->isPerLocation() ? 'location' : 'combined',
            'pagination' => Inertia::defer(fn () => $this->service->getRows()),
            'summary' => Inertia::defer(fn () => $this->service->getSummary()),
        ]);
    }

    public function pdf(ReportPdfService $pdf): HttpResponse
    {
        $columns = [
            ReportPdfService::column('product_name', 'Produk'),
            ReportPdfService::column('product_sku', 'SKU'),
        ];

        if ($this->service->isPerLocation()) {
            $columns[] = ReportPdfService::column('location_name', 'Lokasi');
        }

        $columns = [
            ...$columns,
            ReportPdfService::column('product_unit_name', 'Satuan'),
            ReportPdfService::column('opening_qty', 'Saldo Awal', 'number', true),
            ReportPdfService::column('opening_value', 'Nilai Awal', 'currency', true),
            ReportPdfService::column('qty_in', 'Masuk', 'number', true),
            ReportPdfService::column('qty_out', 'Keluar', 'number', true),
            ReportPdfService::column('closing_qty', 'Saldo Akhir', 'number', true),
            ReportPdfService::column('closing_value', 'Nilai Akhir', 'currency', true),
        ];

        return $pdf->stream(
            'Laporan Nilai Stok',
            $columns,
            $this->service->rows()->take(ReportPdfService::MAX_ROWS + 1),
            [
                'Periode' => $this->service->periodLabel(),
                'Lokasi' => $pdf->locationsLabel(),
                'Tampilan' => $this->service->isPerLocation() ? 'Per toko' : 'Gabungan semua toko',
                'Harga' => 'HPP per tanggal',
            ],
            function (): array {
                $summary = $this->service->getSummary();

                return [
                    'Nilai Saldo Awal' => 'Rp '.number_format($summary['opening_value'], 0, ',', '.'),
                    'Nilai Saldo Akhir' => 'Rp '.number_format($summary['closing_value'], 0, ',', '.'),
                    'Qty Awal' => number_format($summary['opening_qty'], 0, ',', '.'),
                    'Qty Akhir' => number_format($summary['closing_qty'], 0, ',', '.'),
                ];
            },
        );
    }

    public function export(): BinaryFileResponse
    {
        $entityName = str_replace(' ', '-', (string) (auth()->user()?->entity?->name ?? 'Entity'));
        $fileName = 'Nilai-Stok-'.$entityName.'-'.$this->service->periodSlug().'.xlsx';

        return Excel::download(
            new StockValuationExport($this->service->rows(), $this->service->isPerLocation()),
            $fileName
        );
    }
}
