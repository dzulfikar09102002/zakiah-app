<?php

namespace App\Helpers\Services\ProductAdjustmentStock;

use App\Helpers\Services\ProductStockMovement\StockCountReconciler;
use App\Models\ProductAdjustmentStock;
use App\Models\ProductAdjustmentStockDetail;
use App\Models\ProductLocationStock;
use App\Models\ProductStockMovement;
use Exception;
use Illuminate\Support\Facades\DB;

class ProductAdjustmentStockApprovalService
{
    private ProductAdjustmentStock $productAdjustmentStock;

    /**
     * Create a new class instance.
     */
    public function __construct(ProductAdjustmentStock $productAdjustmentStock)
    {
        //
        $this->productAdjustmentStock = $productAdjustmentStock;
    }

    public function adjustStock()
    {
        if ($this->productAdjustmentStock->status != 'approved') {
            return;
        }

        // start transcation
        DB::beginTransaction();
        try {
            $details = $this->productAdjustmentStock->productAdjustmentStockDetails()->get();
            $locationId = (int) $this->productAdjustmentStock->location_id;

            // Hitung fisik jadi acuan: drift kolom stok vs riwayat ikut dibereskan (lihat StockCountReconciler).
            $drifts = StockCountReconciler::measure(
                $locationId,
                $details->map(fn ($detail) => [(int) $detail->product_id, (int) $detail->product_unit_id])->all(),
            );
            $pending = $drifts;

            foreach ($details as $detail) {
                $key = StockCountReconciler::key((int) $detail->product_id, (int) $detail->product_unit_id);
                $detail->system_correction = $pending[$key] ?? 0;
                unset($pending[$key]);

                if ($detail->isDirty('system_correction')) {
                    $detail->save();
                }

                $this->createStockMovement($detail);
            }

            StockCountReconciler::clear($locationId, $drifts);

            DB::commit();
        } catch (Exception $e) {
            DB::rollBack();

            throw $e;
        }
    }

    public function createStockMovement(ProductAdjustmentStockDetail $detail)
    {
        // Selisih fisik vs stok sistem + koreksi drift sistem (riwayat ikut sama dengan hitung fisik).
        $quantity = (int) $detail->difference_stock + (int) ($detail->system_correction ?? 0);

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
