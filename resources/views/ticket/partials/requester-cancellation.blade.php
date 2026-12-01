@if(\App\Support\RequesterCancellationPolicy::cancelled($ticket))
    <div class="alert alert-secondary mb-4">
        <strong>Tiket dibatalkan oleh pengaju.</strong>
        <div class="small mt-1 text-break">Alasan: {{ data_get($ticket->payload, 'cancellation.reason') }}</div>
        <div class="small mt-1">Riwayat dan dokumen tetap tersimpan. Tiket ini tidak dapat diproses kembali.</div>
    </div>
@elseif((int) $ticket->requester_id === (int) auth()->id())
    @php($cancellationPolicy = \App\Support\RequesterCancellationPolicy::inspect(auth()->user(), $ticket))
    @if($cancellationPolicy['allowed'])
        <details class="border rounded-3 bg-white p-3 mb-4" @if($errors->getBag('cancellation')->any()) open @endif>
            <summary class="text-danger fw-semibold" style="cursor:pointer"><i class="bi bi-x-circle me-1" aria-hidden="true"></i>Batalkan Tiket Saya</summary>
            <p class="small text-muted mt-3 mb-2">{{ $cancellationPolicy['reason'] }} Setelah dibatalkan, persetujuan yang masih menunggu dihentikan dan tiket tidak dapat diproses kembali.</p>
            <form method="POST" action="{{ route('ticket.cancel', $ticket) }}" onsubmit="return confirm('Batalkan tiket ini? Pembatalan tidak dapat diurungkan. Riwayat dan dokumen tetap tersimpan.');">
                @csrf
                <label class="form-label small fw-bold" for="requesterCancelReason">Alasan pembatalan <span class="text-danger">*</span></label>
                <textarea name="reason" id="requesterCancelReason" class="form-control mb-2" rows="2" maxlength="1000" required>{{ old('reason') }}</textarea>
                @error('reason', 'cancellation')<div class="small text-danger mb-2">{{ $message }}</div>@enderror
                <button type="submit" class="btn btn-outline-danger">Konfirmasi Pembatalan Tiket</button>
            </form>
        </details>
    @else
        <div class="small text-muted border rounded-3 p-3 mb-4"><i class="bi bi-info-circle me-1" aria-hidden="true"></i>Pembatalan mandiri tidak tersedia. {{ $cancellationPolicy['reason'] }}</div>
    @endif
@endif
