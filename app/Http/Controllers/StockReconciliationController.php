<?php

namespace App\Http\Controllers;

use App\Services\StockReconciliationService;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Monitoring Rekonsiliasi Stok: barang yang stok sistemnya beda dengan riwayat pergerakan,
 * beserta jejaknya. Hanya membaca; rekonsiliasi dilakukan manual.
 */
class StockReconciliationController extends Controller
{
    public function __construct(
        protected StockReconciliationService $service
    ) {}

    public function index(): Response
    {
        return Inertia::render('stock-reconciliations/index', [
            'locationOptions' => $this->service->getLocationOptions(),
            'includeWarehouse' => $this->service->includeWarehouse(),
            'sort' => $this->service->sort(),
            'summary' => Inertia::defer(fn () => $this->service->summary()),
            'pagination' => Inertia::defer(fn () => $this->service->paginate()),
        ]);
    }

    public function logs(int $stock): JsonResponse
    {
        return response()->json($this->service->trail($stock));
    }
}
