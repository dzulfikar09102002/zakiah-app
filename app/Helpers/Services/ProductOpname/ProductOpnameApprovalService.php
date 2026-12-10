<?php

namespace App\Helpers\Services\ProductOpname;

use App\Helpers\Services\ProductStockMovement\BulkStockMovementWriter;
use App\Helpers\Services\ProductStockMovement\StockCountReconciler;
use App\Models\ProductLocationStock;
use App\Models\ProductOpnameService;
use App\Models\ProductOpnameServiceDetail;
use App\Models\ProductStockMovement;
use Exception;
use Illuminate\Support\Facades\DB;

class ProductOpnameApprovalService
{
    private ProductOpnameService $productOpnameService;

    /**
     * Create a new class instance.
     */
    public function __construct(ProductOpnameService $productOpnameService)
    {
        //
        $this->productOpnameService = $productOpnameService;
    }

    public function moveStock()
    {
        if ($this->productOpnameService->status != 'approved') {
            return;
        }

        // start transcation
        DB::beginTransaction();
        try {
            $details = $this->productOpnameService->productOpnameServiceDetails()->get();
            $locationId = (int) $this->productOpnameService->location_id;

            // Hitung fisik jadi acuan: drift kolom stok vs riwayat ikut dibereskan (lihat StockCountReconciler).
            $drifts = StockCountReconciler::measure(
                $locationId,
                $details->map(fn ($detail) => [(int) $detail->product_id, (int) $detail->product_unit_id])->all(),
            );
            $pending = $drifts;

            $movements = [];
            foreach ($details as $detail) {
                $key = StockCountReconciler::key((int) $detail->product_id, (int) $detail->product_unit_id);
                $detail->system_correction = $pending[$key] ?? 0;
                unset($pending[$key]);

                if ($detail->isDirty('system_correction')) {
                    $detail->save();
                }

                $movement = $this->stockMovement($detail);
                if ($movement !== null) {
                    $movements[] = $movement;
                }
            }
            BulkStockMovementWriter::write($movements);
            StockCountReconciler::clear($locationId, $drifts);

            DB::commit();
        } catch (Exception $e) {
            DB::rollBack();

            throw $e;
        }
    }

    /**
     * Baris pergerakan (untuk BulkStockMovementWriter) dari satu detail, atau null bila 0.
     *
     * @return array<string, mixed>|null
     */
    public static function movementFor(ProductOpnameServiceDetail $detail): ?array
    {
        return (new self(new ProductOpnameService))->stockMovement($detail);
    }

    private function stockMovement(ProductOpnameServiceDetail $detail): ?array
    {
        $quantity = self::quantity($detail);

        if ($quantity === 0) {
            return null;
        }

        $productLocationStock = ProductLocationStock::where([
            'location_id' => $detail->location_id,
            'product_id' => $detail->product_id,
            'product_unit_id' => $detail->product_unit_id,
        ])->first();

        $stockIn = $quantity > 0 ? $quantity : 0;
        $stockOut = $quantity < 0 ? abs($quantity) : 0;
        $buyingPrice = $productLocationStock?->last_buy_price ?? 0;

        return [
            'product_id' => $detail->product_id,
            'location_id' => $detail->location_id,
            'product_unit_id' => $detail->product_unit_id,
            'original_product_unit_id' => $detail->product_unit_id,
            'resource_id' => $detail->id,
            'resource_type' => $detail::class,
            'original_stock_in' => $stockIn,
            'original_stock_out' => $stockOut,
            'original_buying_price' => $buyingPrice,
            'conversion_stock' => 1,
            'stock_in' => $stockIn * 1,
            'stock_out' => $stockOut * 1,
            'buying_price' => $buyingPrice * 1,
        ];
    }

    /**
     * Selisih fisik vs stok sistem + koreksi drift sistem, sehingga riwayat = hitung fisik.
     */
    public static function quantity(ProductOpnameServiceDetail $detail): int
    {
        return (int) $detail->difference_stock + (int) ($detail->system_correction ?? 0);
    }

    public function createStockMovement(ProductOpnameServiceDetail $detail)
    {
        $quantity = self::quantity($detail);

        if ($quantity === 0) {
            return;
        }

        $productLocationStock = ProductLocationStock::where([
            'location_id' => $detail->location_id,
            'product_id' => $detail->product_id,
            'product_unit_id' => $detail->product_unit_id,
        ])->first();

        $data = new ProductStockMovement;

        $data->product_id = $detail->product_id;
        $data->location_id = $detail->location_id;
        $data->product_unit_id = $detail->product_unit_id;

        $data->original_product_unit_id = $detail->product_unit_id;

        $data->resource_id = $detail->id;
        $data->resource_type = $detail::class;

        if ($quantity < 0) {
            $data->original_stock_out = abs($quantity);
        }

        if ($quantity > 0) {
            $data->original_stock_in = $quantity;
        }
        $data->original_buying_price = $productLocationStock?->last_buy_price ?? 0;
        $data->conversion_stock = 1; // should find conversion, not for now

        $data->stock_in = $data->original_stock_in * $data->conversion_stock;
        $data->stock_out = $data->original_stock_out * $data->conversion_stock;
        $data->buying_price = $data->original_buying_price * $data->conversion_stock;

        $data->save();
    }
}
