<?php

namespace App\Http\Controllers;

use App\Services\DailySaleService;
use App\Services\SaleTransactionService;
use App\Services\SsoTicketService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

class SaleTransactionController extends Controller
{
    public function __construct(
        private SaleTransactionService $service
    ) {}

    public function index(DailySaleService $dailySaleService)
    {
        $pagination = Inertia::defer(fn () => $this->service->getSaleTransactions());
        $locationOptions = $dailySaleService->getLocationOptions();
        $orderTypeOptions = $this->service->getOrderTypeOptions();

        return Inertia::render('revenue/sale-transactions/index', compact('pagination', 'locationOptions', 'orderTypeOptions'));
    }

    public function show(int $id)
    {
        $saleTransaction = $this->service->findSaleTransaction($id);
        abort_if($saleTransaction == null, 404);

        $hasRefund = $this->service->hasRefund($saleTransaction);
        $saleTransaction = $this->service->getDetail($saleTransaction);

        return Inertia::render('revenue/sale-transactions/show', compact('saleTransaction', 'hasRefund'));
    }

    /**
     * Buka struk penjualan di NewZakicaPOS lewat SSO (tanpa login ulang, langsung cetak).
     */
    public function struk(Request $request, int $id, SsoTicketService $sso): RedirectResponse
    {
        $saleTransaction = $this->service->findSaleTransaction($id);
        abort_if($saleTransaction == null, 404);
        abort_if($sso->newZakicaUrl() === null, 503, 'Alamat NewZakicaPOS belum dikonfigurasi (NEWZAKICA_URL).');

        return redirect()->away($sso->newZakicaStrukUrl(
            $request->user(),
            'penjualan',
            $saleTransaction->id,
            $saleTransaction->location_id,
        ));
    }

    public function void(Request $request, int $id)
    {
        $data = $request->validate([
            'reason' => 'required|string',
            'notes' => 'required|string',
        ]);

        $saleTransaction = $this->service->findSaleTransaction($id);
        abort_if($saleTransaction == null, 404);

        $employee = $request->user()->employee;
        if ($employee == null) {
            return back()->withErrors(['reason' => 'Akun Anda tidak terhubung dengan karyawan']);
        }

        $this->service->void($saleTransaction, $employee, $data);

        return to_route('sale-transactions.show', $saleTransaction->id)->with('success', 'Transaksi berhasil dibatalkan');
    }
}
