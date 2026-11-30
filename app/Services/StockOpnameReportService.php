<?php

namespace App\Services;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Collection;

class StockOpnameReportService
{
    public function make(Collection $opnames, string $period): string
    {
        $opnames->loadMissing(['items.item', 'creator']);
        $rows = $opnames->flatMap(fn ($opname) => $opname->items->map(function ($line) use ($opname) {
            $isSmall = $line->stock_location === 'small_warehouse';

            return [
                'reference' => 'SO-'.$opname->id,
                'item_code' => $line->item?->code ?? '-',
                'item_name' => $line->item?->name ?? 'Barang tidak tersedia',
                'warehouse' => $isSmall ? 'Gudang Kecil' : 'Gudang Besar',
                'uom' => ($isSmall ? $line->item?->small_uom : $line->item?->large_uom) ?: '-',
                // Use the recorded count, not the current warehouse balance.
                'system_stock' => (int) $line->system_stock,
                'physical_stock' => (int) $line->physical_stock,
                'variance' => (int) $line->variance,
                'creator' => $opname->creator?->name ?? 'Sistem',
                'date' => $opname->created_at?->format('d/m/Y H:i') ?? '-',
                'notes' => $line->notes,
                'document_notes' => $opname->notes,
            ];
        }))->values();
        $logo = public_path('assets/images/logo-lrtj.png');

        return Pdf::loadView('bum.opname-report', [
            'period' => $period,
            'opnames' => $opnames,
            'rows' => $rows,
            'summary' => [
                'documents' => $opnames->count(),
                'counted' => $rows->count(),
                'matched' => $rows->where('variance', 0)->count(),
                'different' => $rows->where('variance', '!=', 0)->count(),
            ],
            'logoDataUri' => is_file($logo) ? 'data:image/png;base64,'.base64_encode(file_get_contents($logo)) : null,
        ])->setPaper('a4', 'landscape')->output();
    }
}
