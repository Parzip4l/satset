<?php

namespace App\Http\Controllers;

use App\Models\Master\Ticket;
use App\Services\RequesterTicketCancellation;
use App\Support\ItAccess;
use App\Support\Sppd;
use Illuminate\Http\Request;

class RequesterTicketCancellationController extends Controller
{
    public function __invoke(Request $request, Ticket $ticket, RequesterTicketCancellation $cancellations)
    {
        abort_unless($request->user() && (int) $ticket->requester_id === (int) $request->user()->id, 403, 'Hanya pengaju asli yang dapat membatalkan tiket.');
        $data = $request->validateWithBag('cancellation', [
            'reason' => 'required|string|max:1000',
            'lock_version' => 'nullable|integer|min:1',
        ], ['reason.required' => 'Alasan pembatalan wajib diisi.']);
        $updated = $cancellations->cancel($request->user(), $ticket, trim($data['reason']), $data['lock_version'] ?? null);
        if ($request->expectsJson()) {
            return response()->json(['success' => true, 'message' => 'Tiket berhasil dibatalkan.', 'data' => ['id' => $updated->id, 'ticket_no' => $updated->ticket_no, 'workflow_status' => 'CANCELLED']]);
        }
        $route = Sppd::is($updated) ? 'sppd.show' : (ItAccess::isIt($updated) ? 'it.show' : 'ticket.show');

        return redirect()->route($route, $updated)->with('success', 'Tiket berhasil dibatalkan. Riwayat dan dokumen tetap tersimpan.');
    }
}
