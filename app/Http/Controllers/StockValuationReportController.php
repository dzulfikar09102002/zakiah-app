<?php

namespace App\Http\Controllers;

use App\Exports\StockValuationExport;
use App\Services\ReportPdfService;
use App\Services\StockValuationReportService;
use Illuminate\Http\JsonResponse;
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
            'pagination' => Inertia::defer(fn () => $this->service->getRows()),
            'summary' => Inertia::defer(fn () => $this->service->getSummary()),
        ]);
    }

    /**
     * Rincian per item untuk modal kartu Saldo Awal / Saldo Akhir (dimuat saat modal dibuka).
     */
    public function detail(): JsonResponse
    {
        return response()->json(['rows' => $this->service->getDetail()]);
    }

    public function pdf(ReportPdfService $pdf): HttpResponse
    {
        return $pdf->stream(
            'Laporan Nilai Stok',
            [
                ReportPdfService::column('product_name', 'Produk'),
                ReportPdfService::column('product_sku', 'SKU'),
                ReportPdfService::column('product_unit_name', 'Satuan'),
                ReportPdfService::column('opening_qty', 'Saldo Awal', 'number', true),
                ReportPdfService::column('opening_value', 'Nilai Awal', 'currency', true),
                ReportPdfService::column('qty_in', 'Masuk', 'number', true),
                ReportPdfService::column('qty_out', 'Keluar', 'number', true),
                ReportPdfService::column('closing_qty', 'Saldo Akhir', 'number', true),
                ReportPdfService::column('closing_value', 'Nilai Akhir', 'currency', true),
                ReportPdfService::column('closing_sell_value', 'Nilai Jual Akhir', 'currency', true),
            ],
            $this->service->rows()->take(ReportPdfService::MAX_ROWS + 1),
            [
                'Periode' => $this->service->periodLabel(),
                'Lokasi' => $pdf->locationsLabel(),
                'Harga' => 'HPP & harga jual produk saat ini',
            ],
            function (): array {
                $summary = $this->service->getSummary();

                return [
                    'Nilai Saldo Awal' => 'Rp '.number_format($summary['opening_value'], 0, ',', '.'),
                    'Nilai Saldo Akhir' => 'Rp '.number_format($summary['closing_value'], 0, ',', '.'),
                    'Est. Nilai Jual' => 'Rp '.number_format($summary['closing_sell_value'], 0, ',', '.'),
                    'Qty Akhir' => number_format($summary['closing_qty'], 0, ',', '.'),
                ];
            },
        );
    }

    public function export(ReportPdfService $pdf): BinaryFileResponse
    {
        $entity = (string) (auth()->user()?->entity?->name ?? 'Entity');
        $fileName = 'Nilai-Stok-'.str_replace(' ', '-', $entity).'-'.$this->service->periodSlug().'.xlsx';
        [$start, $end] = $this->service->period();

        return Excel::download(new StockValuationExport($this->service->rows(), [
            'Entitas' => $entity,
            'Lokasi' => $pdf->locationsLabel(),
            'Periode' => $this->service->periodLabel(),
            'Posisi saldo' => 'Saldo awal per '.$start->locale('id')->translatedFormat('d F Y').' 00:00 WIB, saldo akhir per '
                .$end->subDay()->locale('id')->translatedFormat('d F Y').' 23:59 WIB',
            'Catatan' => 'Nilai = qty × HPP produk saat ini (bukan HPP historis per tanggal periode)',
        ]), $fileName);
    }
}
