<?php

namespace App\Models\Master;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class ProcurementReceiving extends Model
{
    public const STATUS_LABELS = [
        'DRAFT' => 'Draf',
        'SUBMITTED' => 'Menunggu penerimaan',
        'PO_CREATED' => 'PO dibuat',
        'PO_SENT_TO_VENDOR' => 'PO dikirim',
        'DELIVERY_SCHEDULED' => 'Pengiriman dijadwalkan',
        'RECEIVED' => 'Diterima',
        'PARTIALLY_RECEIVED' => 'Diterima sebagian',
        'REJECTED' => 'Ditolak',
        'STORED' => 'Disimpan di gudang',
        'CLOSED' => 'Selesai',
    ];

    protected $fillable = [
        'reference_number',
        'vendor_name',
        'po_number',
        'do_number',
        'gr_number',
        'status',
        'received_date',
        'scheduled_delivery_date',
        'notes',
        'created_by',
    ];

    protected $casts = [
        'received_date' => 'date',
        'scheduled_delivery_date' => 'date',
    ];

    public function items()
    {
        return $this->hasMany(ProcurementReceivingItem::class, 'receiving_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
