<?php

namespace App\Services;

use App\Models\Master\Status;
use App\Models\Master\Ticket;
use App\Models\User;
use App\Services\It\TicketWorkflow;
use App\Support\ItAccess;
use App\Support\RequesterCancellationPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class RequesterTicketCancellation
{
    public function cancel(User $actor, Ticket $ticket, string $reason, ?int $lockVersion = null): Ticket
    {
        abort_unless((int) $ticket->requester_id === (int) $actor->id, 403, 'Hanya pengaju asli yang dapat membatalkan tiket.');
        $reason = trim($reason);
        Validator::make(['reason' => $reason], ['reason' => 'required|string|max:1000'])->validate();
        if (ItAccess::isIt($ticket)) {
            return app(TicketWorkflow::class)->action($actor, $ticket, 'cancel', ['reason' => $reason, 'lock_version' => $lockVersion]);
        }

        return DB::transaction(function () use ($actor, $ticket, $reason) {
            $current = Ticket::whereKey($ticket->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $current->requester_id === (int) $actor->id, 403);
            if (RequesterCancellationPolicy::cancelled($current)) {
                return $current;
            }
            $policy = RequesterCancellationPolicy::inspect($actor, $current);
            abort_unless($policy['allowed'], 409, $policy['reason']);
            $pending = $current->approvals()->whereRaw('LOWER(status) = ?', ['pending'])->lockForUpdate()->get();
            $status = Status::whereRaw('LOWER(name) IN (?, ?)', ['cancelled', 'canceled'])->first();
            if (! $status) {
                $attributes = ['name' => 'Cancelled'];
                if (Schema::hasColumn('statuses', 'code')) {
                    $attributes['code'] = 'CANCEL';
                }
                $status = Status::firstOrCreate(Schema::hasColumn('statuses', 'code') ? ['code' => 'CANCEL'] : ['name' => 'Cancelled'], $attributes);
            }
            $payload = $current->payload ?? [];
            $payload['cancellation'] = [
                'by_requester' => true, 'actor_id' => $actor->id, 'actor_name' => $actor->name,
                'reason' => $reason, 'cancelled_at' => now()->toIso8601String(),
                'previous_workflow_status' => $payload['workflow_status'] ?? null,
                'cancelled_approval_ids' => $pending->modelKeys(),
            ];
            $payload['workflow_status'] = 'CANCELLED';
            $payload = ConsumptionSlaService::stamp($payload, 'cancelled_at');
            $current->applyRequesterCancellation(['payload' => $payload, 'status_id' => $status->id, 'closed_at' => now(), 'resolved_at' => null]);
            $columns = array_flip(Schema::getColumnListing('approvals'));
            foreach ($pending as $approval) {
                $approval->update(array_intersect_key([
                    'status' => 'cancelled', 'notes' => 'Dibatalkan oleh pengaju: '.$reason,
                    'decided_at' => now(), 'last_action_source' => 'requester_cancel',
                ], $columns));
            }
            $current->histories()->create(['user_id' => $actor->id, 'status_id' => $status->id, 'action' => 'Tiket dibatalkan oleh pengaju. Alasan: '.Str::limit($reason, 180)]);

            return $current->fresh();
        }, 3);
    }
}
