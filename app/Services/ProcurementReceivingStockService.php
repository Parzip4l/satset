<?php

namespace App\Services;

use App\Models\Master\ConsumableItem;
use App\Models\Master\ProcurementReceiving;
use App\Models\Master\StockMovement;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProcurementReceivingStockService
{
    public function __construct(private ConsumableStockService $stockService) {}

    public function postedQuantities(array $receivingIds): Collection
    {
        return StockMovement::where('reference_type', 'procurement_receiving')
            ->whereIn('reference_id', $receivingIds)
            ->where('movement_type', 'IN')
            ->where('stock_location', 'big_warehouse')
            ->select('reference_id', 'item_id')
            ->selectRaw('SUM(qty) AS posted_qty')
            ->groupBy('reference_id', 'item_id')
            ->get()
            ->mapWithKeys(fn ($movement) => [$movement->reference_id.':'.$movement->item_id => (int) $movement->posted_qty]);
    }

    public function synchronize(ProcurementReceiving $receiving, ?int $actorId): int
    {
        return DB::transaction(function () use ($receiving, $actorId) {
            $receiving = ProcurementReceiving::whereKey($receiving->id)->lockForUpdate()->firstOrFail();
            $lines = $receiving->items()->orderBy('item_id')->orderBy('id')->lockForUpdate()->get();
            $posted = $this->postedQuantities([$receiving->id]);
            $totalAdded = 0;

            // The stock card is the posting record, including for older receipts whose
            // saved received quantity was never added to inventory. Locking the receipt
            // serializes retries; item ordering also matches warehouse transfer locks.
            foreach ($lines->groupBy('item_id') as $itemId => $itemLines) {
                $received = (int) $itemLines->sum('qty_received');
                $alreadyPosted = $posted->get($receiving->id.':'.$itemId, 0);
                $field = 'items.'.$itemLines->first()->id.'.qty_received';
                if ($received < $alreadyPosted) {
                    throw ValidationException::withMessages([$field => 'Jumlah Terima tidak boleh kurang dari '.$alreadyPosted.' yang sudah masuk stok. Gunakan koreksi stok untuk pembetulan barang yang sudah dibukukan.']);
                }
                $delta = $received - $alreadyPosted;
                if ($delta === 0) {
                    continue;
                }

                $item = ConsumableItem::whereKey($itemId)->lockForUpdate()->firstOrFail();
                if ($delta > 2147483647 - (int) $item->current_stock) {
                    throw ValidationException::withMessages([$field => 'Jumlah penerimaan melebihi kapasitas stok Gudang Besar.']);
                }
                $this->stockService->increase($item, $delta, 'procurement_receiving', $receiving->id, 'Penerimaan '.$receiving->reference_number, $actorId);
                $totalAdded += $delta;
            }

            return $totalAdded;
        }, 3);
    }
}
