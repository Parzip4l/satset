<?php

namespace App\Models\Master;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class StockMovement extends Model
{
    protected $fillable = [
        'item_id',
        'movement_type',
        'stock_location',
        'source_stock_location',
        'destination_stock_location',
        'qty',
        'balance_before',
        'balance_after',
        'balance_uom',
        'reference_type',
        'reference_id',
        'notes',
        'created_by',
    ];

    public function item()
    {
        return $this->belongsTo(ConsumableItem::class, 'item_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function transferReceipt()
    {
        return $this->hasOne(self::class, 'reference_id')
            ->where('reference_type', 'warehouse_transfer')
            ->where('movement_type', 'TRANSFER_IN');
    }
}
