<?php

namespace App\Support;

use App\Models\Master\StockMovement;
use App\Models\Master\Ticket;
use App\Models\User;
use App\Services\It\TicketWorkflow;
use Illuminate\Support\Facades\Schema;

final class RequesterCancellationPolicy
{
    public static function cancelled(Ticket $ticket): bool
    {
        return (bool) data_get($ticket->payload, 'cancellation.by_requester');
    }

    public static function assertActive(Ticket $ticket): void
    {
        abort_if(self::cancelled($ticket), 409, 'Tiket sudah dibatalkan oleh pengaju dan tidak dapat diproses kembali.');
    }

    public static function inspect(?User $user, Ticket $ticket): array
    {
        $deny = fn (string $reason) => ['allowed' => false, 'reason' => $reason];
        if (! $user || (int) $ticket->requester_id !== (int) $user->id) {
            return $deny('Hanya pengaju asli yang dapat membatalkan tiket ini.');
        }
        if (ItAccess::isIt($ticket)) {
            $detail = $ticket->itDetail;
            $allowed = $detail && $detail->catalog_key && $detail->configuration_version_id
                && in_array($detail->status, TicketWorkflow::REQUESTER_CANCELLABLE, true);

            return $allowed ? ['allowed' => true, 'reason' => 'Dapat dibatalkan sebelum penanganan IT dimulai.']
                : $deny('Pembatalan mengikuti policy IT dan tidak tersedia setelah penanganan dimulai.');
        }
        $payload = $ticket->payload ?? [];
        $state = strtoupper((string) ($payload['workflow_status'] ?? ''));
        $status = strtolower((string) $ticket->status?->name);
        if (self::cancelled($ticket) || $ticket->closed_at || $ticket->resolved_at
            || in_array($state, ['CANCELLED', 'CLOSED', 'HANDED_OVER', 'ISSUED', 'REJECTED', 'REJECTED_BY_MANAGER', 'REJECTED_BY_BUM'], true)
            || in_array($status, ['closed', 'resolved', 'cancelled', 'canceled', 'rejected', 'selesai'], true)) {
            return $deny('Tiket yang sudah selesai, ditolak, terbit, atau dibatalkan tidak dapat dibatalkan kembali.');
        }

        $type = $payload['request_type'] ?? 'general';
        $allowedStates = match ($type) {
            'consumption' => ['WAITING_MANAGER_APPROVAL', 'WAITING_BUM_VERIFICATION', 'APPROVED_BY_BUM'],
            'atk_rtk' => ['WAITING_MANAGER_APPROVAL', 'WAITING_BUM_REVIEW', 'STOCK_CHECKED', 'WAITING_PROCUREMENT', 'READY_TO_HANDOVER'],
            'goods_procurement' => ['WAITING_MANAGER_APPROVAL', 'WAITING_PROCUREMENT_REVIEW', 'WAITING_PROCUREMENT'],
            'sppd' => ['WAITING_MANAGER_APPROVAL', 'WAITING_HR_APPROVAL', 'WAITING_DIRECTOR_APPROVAL', 'REVISION_REQUESTED'],
            'ga_request_finding' => ['WAITING_BUM_REVIEW', 'SUBMITTED'],
            'general' => ['', 'SUBMITTED', 'OPEN'],
            default => [],
        };
        if (! in_array($state, $allowedStates, true)) {
            return $deny('Tahap proses saat ini tidak lagi mengizinkan pembatalan mandiri. Hubungi petugas yang menangani tiket.');
        }
        if ($type === 'general' && ! in_array($status, ['open', 'new', 'submitted'], true)) {
            return $deny('Tiket hanya dapat dibatalkan sebelum penanganan dimulai.');
        }
        if ($type === 'consumption' && (filled($payload['order_date'] ?? null) || filled($payload['receipt_date'] ?? null)
            || filled(data_get($payload, 'consumption_sla.received_at')) || (float) ($payload['actual_cost'] ?? 0) > 0)) {
            return $deny('Konsumsi yang sudah dipesan, diterima, atau memiliki biaya aktual tidak dapat dibatalkan mandiri.');
        }
        if ($type === 'atk_rtk' && (filled($payload['handover_date'] ?? null) || ! empty($payload['fulfilled_items']) || (int) ($payload['fulfilled_qty'] ?? 0) > 0)) {
            return $deny('Barang yang sudah diserahterimakan tidak dapat dibatalkan.');
        }
        if ($type === 'goods_procurement' && (filled($payload['po_number'] ?? null)
            || collect($payload['items'] ?? [])->contains(fn ($row) => (int) ($row['fulfilled_quantity'] ?? 0) > 0)
            || collect($payload['fulfillments'] ?? [])->contains(fn ($row) => in_array($row['method'] ?? null, ['stock', 'funds'], true)))) {
            return $deny('Pengadaan yang sudah memiliki PO atau penyerahan barang/dana tidak dapat dibatalkan mandiri.');
        }
        if (in_array($type, ['atk_rtk', 'goods_procurement'], true) && $ticket->exists && Schema::hasTable('stock_movements')
            && StockMovement::where('reference_id', $ticket->id)->whereIn('reference_type', ['atk_rtk_request', 'goods_procurement'])->where('movement_type', 'OUT')->exists()) {
            return $deny('Tiket sudah memiliki pengeluaran stok dan tidak dapat dibatalkan mandiri.');
        }
        if ($type === 'ga_request_finding' && (! empty($payload['ga_follow_ups']) || filled($payload['ga_followed_up_at'] ?? null))) {
            return $deny('Laporan yang sudah ditindaklanjuti tidak dapat dibatalkan mandiri.');
        }

        return ['allowed' => true, 'reason' => 'Pembatalan diperbolehkan sebelum pemenuhan atau tindakan lanjutan dimulai. Alasan wajib diisi.'];
    }
}
