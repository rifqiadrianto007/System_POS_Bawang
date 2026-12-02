<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\StockAddition;
use App\Models\StockMovement;
use App\Models\Transaction;
use App\Models\TransactionItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

final class StockAdditionHistoryService
{
    public function __construct(private readonly AverageCostService $averageCost) {}

    public function update(StockAddition $addition, array $attributes, int $ownerId): StockAddition
    {
        return DB::transaction(function () use ($addition, $attributes, $ownerId): StockAddition {
            $addition = StockAddition::query()->lockForUpdate()->findOrFail($addition->id);
            $oldPurchase = Purchase::query()->lockForUpdate()->findOrFail($addition->purchase_id);
            if ($oldPurchase->sorted_finished_at !== null) {
                throw new LogicException('Riwayat batch yang sudah selesai disortir tidak dapat diubah.');
            }

            $batchId = (int) ($attributes['batch_id'] ?? $addition->purchase_id);
            $productId = (int) ($attributes['product_id'] ?? $addition->product_id);
            $purchase = $batchId === $oldPurchase->id ? $oldPurchase : Purchase::query()->lockForUpdate()->findOrFail($batchId);
            if ($purchase->sorted_finished_at !== null) {
                throw new LogicException('Batch yang sudah selesai disortir tidak menerima perubahan riwayat Tambah stok.');
            }
            $product = Product::query()->lockForUpdate()->findOrFail($productId);
            if ($purchase->jenis !== $product->jenis) {
                throw ValidationException::withMessages(['product_id' => 'Jenis produk harus sama dengan jenis batch.']);
            }

            $weight = $this->averageCost->toMilli((string) ($attributes['weight_kg'] ?? $addition->weight_kg));
            $gross = $this->averageCost->toMilli((string) $purchase->gross_weight_kg);
            $used = $this->averageCost->toMilli((string) DB::table('stock_additions')->where('purchase_id', $purchase->id)
                ->when($addition->purchase_id === $purchase->id, fn ($query) => $query->where('id', '<>', $addition->id))
                ->sum('weight_kg'));
            if ($weight > $gross - $used) {
                throw ValidationException::withMessages(['weight_kg' => 'Berat Tambah tidak boleh melebihi sisa batch.']);
            }

            $oldProductId = (int) $addition->product_id;
            $before = ['batch_id' => (int) $addition->purchase_id, 'product_id' => $oldProductId,
                'weight_kg' => (string) $addition->weight_kg, 'added_at' => $addition->added_at->format('Y-m-d')];
            $this->reverseAdditionMovement($addition, $ownerId, 'Koreksi riwayat Tambah stok');
            $addition->forceFill([
                'purchase_id' => $purchase->id,
                'product_id' => $product->id,
                'weight_kg' => $this->averageCost->formatWeight($weight),
                'added_at' => $attributes['added_at'] ?? $addition->added_at->format('Y-m-d'),
            ])->save();
            $this->recordMovement($addition, $purchase, $product, $weight, $ownerId);
            $this->recalculateProductShortfalls($oldProductId, $ownerId);
            if ($product->id !== $oldProductId) {
                $this->recalculateProductShortfalls((int) $product->id, $ownerId);
            }
            $this->refreshLastUnitCost($product->id);
            if ($oldProductId !== $product->id) {
                $this->refreshLastUnitCost($oldProductId);
            }

            AuditLog::query()->create(['user_id' => $ownerId, 'action' => 'stock.addition_updated', 'entity_type' => StockAddition::class,
                'entity_id' => $addition->id, 'payload' => ['before' => $before,
                    'after' => ['batch_id' => $purchase->id, 'product_id' => $product->id, 'weight_kg' => $this->averageCost->formatWeight($weight),
                        'added_at' => $addition->added_at->format('Y-m-d')]]]);

            return $addition->fresh(['product', 'purchase']);
        });
    }

    public function delete(StockAddition $addition, int $ownerId): void
    {
        DB::transaction(function () use ($addition, $ownerId): void {
            $addition = StockAddition::query()->lockForUpdate()->findOrFail($addition->id);
            $purchase = Purchase::query()->lockForUpdate()->findOrFail($addition->purchase_id);
            if ($purchase->sorted_finished_at !== null) {
                throw new LogicException('Riwayat batch yang sudah selesai disortir tidak dapat dihapus.');
            }
            $productId = (int) $addition->product_id;
            $before = ['batch_id' => $purchase->id, 'product_id' => $productId, 'weight_kg' => (string) $addition->weight_kg,
                'added_at' => $addition->added_at->format('Y-m-d')];
            $this->reverseAdditionMovement($addition, $ownerId, 'Penghapusan riwayat Tambah stok');
            $addition->delete();
            $this->recalculateProductShortfalls($productId, $ownerId);
            $this->refreshLastUnitCost($productId);
            AuditLog::query()->create(['user_id' => $ownerId, 'action' => 'stock.addition_deleted', 'entity_type' => StockAddition::class,
                'entity_id' => $addition->id, 'payload' => $before]);
        });
    }

    private function reverseAdditionMovement(StockAddition $addition, int $ownerId, string $note): void
    {
        $movement = StockMovement::query()->where('ref_type', StockAddition::class)->where('ref_id', $addition->id)
            ->where('type', 'in_sort')->latest('id')->lockForUpdate()->first();
        if ($movement === null) {
            throw new LogicException('Pergerakan ledger untuk riwayat Tambah stok tidak ditemukan.');
        }
        StockMovement::query()->create(['product_id' => $movement->product_id, 'lot_id' => null, 'type' => 'in_sort_reversal',
            'weight_kg' => bcsub('0', (string) $movement->weight_kg, 3), 'value_delta' => -(int) $movement->value_delta,
            'ref_type' => StockAddition::class, 'ref_id' => $addition->id, 'occurred_at' => now(), 'created_by' => $ownerId, 'note' => $note]);
    }

    private function recordMovement(StockAddition $addition, Purchase $purchase, Product $product, int $weight, int $ownerId): void
    {
        StockMovement::query()->create(['product_id' => $product->id, 'lot_id' => null, 'type' => 'in_sort',
            'weight_kg' => $this->averageCost->formatWeight($weight), 'value_delta' => $this->averageCost->valueForWeight($weight, (int) $purchase->price_per_kg),
            'ref_type' => StockAddition::class, 'ref_id' => $addition->id, 'occurred_at' => now(), 'created_by' => $ownerId,
            'note' => 'Perubahan riwayat Tambah stok dari batch']);
    }

    public function recalculateProductShortfalls(int $productId, int $ownerId): void
    {
        $capacity = $this->averageCost->toMilli((string) StockAddition::query()->where('product_id', $productId)->sum('weight_kg'));
        $unitCost = $this->averageCost->weightedInboundUnitCost($productId) ?? 0;
        $items = TransactionItem::query()->join('transactions', 'transactions.id', '=', 'transaction_items.transaction_id')
            ->where('transaction_items.product_id', $productId)->where('transactions.status', 'completed')
            ->where('transaction_items.shortfall_kg', '>', 0)->orderBy('transactions.occurred_at')->orderBy('transaction_items.id')
            ->select('transaction_items.*')->lockForUpdate()->get();
        foreach ($items as $item) {
            $shortfall = $this->averageCost->toMilli((string) $item->shortfall_kg);
            $resolved = min($capacity, $shortfall);
            $capacity -= $resolved;
            $unitDelta = $unitCost - (int) $item->shortfall_unit_cost;
            $delta = $this->averageCost->valueForWeight($resolved, abs($unitDelta)) * ($unitDelta < 0 ? -1 : 1);
            $oldCogs = (int) $item->cogs;
            $newCogs = $oldCogs + ($delta - $this->existingBackfillDelta($item));
            $item->forceFill(['cogs' => $newCogs, 'shortfall_resolved_kg' => $this->averageCost->formatWeight($resolved)])->save();
            $movementDelta = $newCogs - $oldCogs;
            if ($movementDelta !== 0) {
                StockMovement::query()->create(['product_id' => $productId, 'lot_id' => null, 'type' => 'sale_cogs_adjustment',
                    'weight_kg' => '0.000', 'value_delta' => -$movementDelta, 'ref_type' => TransactionItem::class, 'ref_id' => $item->id,
                    'occurred_at' => now(), 'created_by' => $ownerId, 'note' => 'Hitung ulang HPP setelah perubahan riwayat Tambah stok']);
                AuditLog::query()->create(['user_id' => $ownerId, 'action' => 'transaction.hpp_recalculated',
                    'entity_type' => TransactionItem::class, 'entity_id' => $item->id,
                    'payload' => ['product_id' => $productId, 'cogs_before' => $oldCogs, 'cogs_after' => $newCogs,
                        'shortfall_resolved_kg' => $this->averageCost->formatWeight($resolved)]]);
            }
            $transaction = Transaction::query()->lockForUpdate()->find($item->transaction_id);
            if ($transaction !== null) {
                $hasUnresolved = $transaction->items()->whereRaw('shortfall_resolved_kg < shortfall_kg')->exists();
                $transaction->forceFill(['hpp_provisional' => $hasUnresolved])->save();
            }
        }
    }

    private function existingBackfillDelta(TransactionItem $item): int
    {
        return -(int) StockMovement::query()->where('type', 'sale_cogs_adjustment')->where('ref_type', TransactionItem::class)
            ->where('ref_id', $item->id)->sum('value_delta');
    }

    private function refreshLastUnitCost(int $productId): void
    {
        $stock = $this->averageCost->stock($productId);
        if ($this->averageCost->toMilli($stock['stock_kg']) > 0 && $stock['avg_cost'] !== null) {
            Product::query()->whereKey($productId)->update(['last_unit_cost' => $stock['avg_cost']]);
            return;
        }

        $latestBatchCost = DB::table('stock_additions')->join('purchases', 'purchases.id', '=', 'stock_additions.purchase_id')
            ->where('stock_additions.product_id', $productId)->orderByDesc('stock_additions.id')->value('purchases.price_per_kg');
        if ($latestBatchCost !== null) {
            Product::query()->whereKey($productId)->update(['last_unit_cost' => (int) $latestBatchCost]);
            return;
        }

        $fallback = TransactionItem::query()->where('product_id', $productId)->where('shortfall_kg', '>', 0)
            ->orderByDesc('id')->value('shortfall_unit_cost');
        if ($fallback !== null) {
            Product::query()->whereKey($productId)->update(['last_unit_cost' => (int) $fallback]);
        }
    }
}
