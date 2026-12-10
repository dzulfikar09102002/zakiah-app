<?php

namespace App\Helpers\Services\ProductStockMovement;

use App\Helpers\Services\Product\ProductCogsCalculator;
use App\Models\ProductStockMovement;
use Illuminate\Support\Facades\DB;

/**
 * Menulis banyak pergerakan stok sekaligus dengan hasil yang sama seperti
 * ProductStockMovementObserver + ProductCogsCalculator per baris: pergerakan
 * di-insert massal, baris stok yang belum ada dibuat, saldo diupdate atomik
 * (urut id) di akhir, lalu HPP dihitung sekali per produk.
 */
class BulkStockMovementWriter
{
    private const COLUMNS = [
        'product_id', 'location_id', 'product_unit_id', 'original_product_unit_id',
        'resource_id', 'resource_type',
        'original_stock_in', 'original_stock_out', 'original_buying_price', 'conversion_stock',
        'stock_in', 'stock_out', 'buying_price',
    ];

    /**
     * @param  array<int, array<string, mixed>>  $movements
     */
    public static function write(array $movements): void
    {
        if (count($movements) === 0) {
            return;
        }

        // SQL massal di bawah khusus MySQL 8 (VALUES ROW, FOR UPDATE). Di database lain (test
        // SQLite) tulis per baris lewat model: observer memberi hasil yang sama.
        if (DB::connection()->getDriverName() !== 'mysql') {
            DB::transaction(function () use ($movements) {
                foreach ($movements as $movement) {
                    $data = new ProductStockMovement;
                    foreach (self::COLUMNS as $column) {
                        $data->{$column} = $movement[$column] ?? 0;
                    }
                    $data->original_product_unit_id = $movement['original_product_unit_id'] ?? null;
                    $data->save();
                }
            });

            return;
        }

        DB::transaction(fn () => self::writeAll($movements));
    }

    /**
     * @param  array<int, array<string, mixed>>  $movements
     */
    private static function writeAll(array $movements): void
    {
        $now = now();
        $rows = [];
        foreach ($movements as $movement) {
            $row = [];
            foreach (self::COLUMNS as $column) {
                $row[$column] = $movement[$column] ?? 0;
            }
            $row['original_product_unit_id'] = $movement['original_product_unit_id'] ?? null;
            $row['created_at'] = $now;
            $row['updated_at'] = $now;
            $rows[] = $row;
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            ProductStockMovement::insert($chunk);
        }

        $groups = [];
        foreach ($rows as $row) {
            $key = $row['location_id'].'-'.$row['product_id'].'-'.$row['product_unit_id'];
            $groups[$key][] = $row;
        }

        $ids = self::stockIds($groups);
        $missing = array_diff_key($groups, $ids);
        if (count($missing) > 0) {
            $inserts = [];
            foreach ($missing as $moves) {
                $first = $moves[0];
                $inserts[] = [
                    'location_id' => $first['location_id'],
                    'product_id' => $first['product_id'],
                    'product_unit_id' => $first['product_unit_id'],
                    'stock' => 0,
                    'lowest_buy_price' => $first['original_buying_price'],
                    'highest_buy_price' => $first['original_buying_price'],
                    'average_buy_price' => $first['original_buying_price'],
                    'checksum' => md5($first['product_id'].'-'.$first['location_id'].'-'.$first['product_unit_id'].'-'),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            foreach (array_chunk($inserts, 500) as $chunk) {
                DB::table('product_location_stocks')->insert($chunk);
            }
            $ids = self::stockIds($groups);
        }

        $byId = [];
        foreach ($groups as $key => $moves) {
            $byId[$ids[$key]] = $moves;
        }
        ksort($byId);

        $single = array_filter($byId, fn ($moves) => count($moves) === 1);
        foreach (array_chunk($single, 500, true) as $chunk) {
            $values = [];
            $bindings = [];
            foreach ($chunk as $id => $moves) {
                $move = $moves[0];
                $values[] = 'ROW(?, ?, ?, ?, ?)';
                array_push($bindings, $id, $move['original_buying_price'], $move['stock_in'], $move['stock_out'],
                    (int) $move['stock_in'] - (int) $move['stock_out']);
            }
            $bindings[] = $now;
            DB::update(
                'UPDATE product_location_stocks t JOIN (VALUES '.implode(',', $values).') AS v(id, price, stock_in, stock_out, delta) ON t.id = v.id SET '
                .'t.average_buy_price = ROUND((t.average_buy_price + v.price) / 2), '
                .'t.lowest_buy_price = IF(t.lowest_buy_price > v.price, v.price, t.lowest_buy_price), '
                .'t.highest_buy_price = IF(t.highest_buy_price < v.price, v.price, t.highest_buy_price), '
                .'t.last_buy_price = v.price, t.last_in_stock = v.stock_in, t.last_out_stock = v.stock_out, '
                .'t.stock = t.stock + v.delta, '
                ."t.checksum = MD5(CONCAT(t.product_id, '-', t.location_id, '-', t.product_unit_id, '-', IFNULL(t.deleted_at, ''))), "
                .'t.updated_at = ?',
                $bindings
            );
        }

        foreach ($byId as $id => $moves) {
            if (count($moves) === 1) {
                continue;
            }
            $avg = 'average_buy_price';
            $bindings = [];
            foreach ($moves as $move) {
                $avg = "ROUND(({$avg} + ?) / 2)";
                $bindings[] = $move['original_buying_price'];
            }
            $prices = array_column($moves, 'original_buying_price');
            $last = $moves[count($moves) - 1];
            $delta = array_sum(array_map(fn ($m) => (int) $m['stock_in'] - (int) $m['stock_out'], $moves));
            array_push($bindings, min($prices), min($prices), max($prices), max($prices),
                $last['original_buying_price'], $last['stock_in'], $last['stock_out'], $delta, $now, $id);
            DB::update(
                "UPDATE product_location_stocks SET average_buy_price = {$avg}, "
                .'lowest_buy_price = IF(lowest_buy_price > ?, ?, lowest_buy_price), '
                .'highest_buy_price = IF(highest_buy_price < ?, ?, highest_buy_price), '
                .'last_buy_price = ?, last_in_stock = ?, last_out_stock = ?, stock = stock + ?, '
                ."checksum = MD5(CONCAT(product_id, '-', location_id, '-', product_unit_id, '-', IFNULL(deleted_at, ''))), "
                .'updated_at = ? WHERE id = ?',
                $bindings
            );
        }

        $products = [];
        foreach ($rows as $row) {
            if ($row['stock_out'] <= $row['stock_in']) {
                $products[$row['product_id']] = true;
            }
        }
        $types = ProductCogsCalculator::RESOURCE_TYPES;
        foreach (array_chunk(array_keys($products), 500) as $ids) {
            $idMarks = implode(',', array_fill(0, count($ids), '?'));
            $typeMarks = implode(',', array_fill(0, count($types), '?'));
            DB::update(
                'UPDATE products p JOIN (SELECT product_id, SUM(buying_price * stock_in) / SUM(stock_in) AS cogs FROM product_stock_movements '
                ."WHERE product_id IN ({$idMarks}) AND resource_type IN ({$typeMarks}) AND stock_in > stock_out GROUP BY product_id) c "
                .'ON c.product_id = p.id SET p.cost_of_goods_sold = c.cogs, p.updated_at = ? WHERE c.cogs IS NOT NULL',
                array_merge($ids, $types, [$now])
            );
        }
    }

    /**
     * @param  array<string, array<int, array<string, mixed>>>  $groups
     * @return array<string, int>
     */
    private static function stockIds(array $groups): array
    {
        $ids = [];
        foreach (array_chunk(array_keys($groups), 500) as $keys) {
            $tuples = [];
            $bindings = [];
            foreach ($keys as $key) {
                $first = $groups[$key][0];
                $tuples[] = '(?, ?, ?)';
                array_push($bindings, $first['location_id'], $first['product_id'], $first['product_unit_id']);
            }
            $found = DB::select(
                'SELECT id, location_id, product_id, product_unit_id FROM product_location_stocks WHERE (location_id, product_id, product_unit_id) IN ('
                .implode(',', $tuples).') AND deleted_at IS NULL ORDER BY id FOR UPDATE',
                $bindings
            );
            foreach ($found as $stock) {
                $key = $stock->location_id.'-'.$stock->product_id.'-'.$stock->product_unit_id;
                $ids[$key] ??= (int) $stock->id;
            }
        }

        return $ids;
    }
}
