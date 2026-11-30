<?php

namespace App\Services;

use App\Models\Master\Ticket;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Throwable;

class ConsumptionSlaService
{
    public static function initialize(array $payload): array
    {
        $payload['consumption_sla'] = [
            'ga_target_minutes' => config('bum.consumption_sla.ga_target_minutes'),
            'reporting_target_minutes' => config('bum.consumption_sla.reporting_target_minutes'),
        ];

        return $payload;
    }

    public static function stamp(array $payload, string $milestone, ?CarbonInterface $at = null): array
    {
        if (($payload['request_type'] ?? null) !== 'consumption') {
            return $payload;
        }
        if (! isset($payload['consumption_sla'])) {
            $payload = self::initialize($payload);
        }
        $payload['consumption_sla'][$milestone] ??= ($at ?? now())->toIso8601String();

        return $payload;
    }

    public static function reopen(array $payload): array
    {
        $previous = data_get($payload, 'consumption_sla.reported_at') ?: data_get($payload, 'accountability_submitted_at');
        if ($previous) {
            $payload['consumption_sla']['previous_reports'][] = $previous;
        }
        $payload['consumption_sla']['reported_at'] = null;
        $payload['consumption_sla']['report_reopened_at'] = now()->toIso8601String();

        return $payload;
    }

    public function snapshot(Ticket $ticket): array
    {
        $payload = $ticket->payload ?? [];
        $approvals = $ticket->relationLoaded('approvals') ? $ticket->approvals : collect();
        $histories = $ticket->relationLoaded('histories') ? $ticket->histories : collect();
        $attachments = $ticket->relationLoaded('attachments') ? $ticket->attachments : collect();
        $gaStart = $this->date(data_get($payload, 'consumption_sla.ga_started_at'))
            ?? $this->firstDate($approvals->filter(fn ($approval) => (int) $approval->level === 1 && strtolower((string) $approval->status) === 'approved')
                ->map(fn ($approval) => $approval->decided_at ?: $approval->updated_at));
        $received = $this->date(data_get($payload, 'consumption_sla.received_at'))
            ?? $this->firstDate($histories->where('action', 'Update konsumsi rapat: RECEIVED')->pluck('created_at'));
        $reopened = $this->date(data_get($payload, 'consumption_sla.report_reopened_at'));
        $reportCandidates = collect([
            data_get($payload, 'consumption_sla.reported_at'),
            data_get($payload, 'accountability_submitted_at'),
        ])->merge($histories->filter(fn ($history) => in_array($history->action, [
            'Pertanggungjawaban konsumsi rapat diupload.', 'Update konsumsi rapat: REPORTED',
        ], true))->pluck('created_at'))
            ->merge($attachments->where('attachment_type', 'accountability_bundle')->pluck('uploaded_at'));
        $reported = $received ? $this->firstDate($reportCandidates, $received, $reopened) : null;
        $cancelled = in_array(data_get($payload, 'workflow_status'), ['CANCELLED', 'REJECTED_BY_MANAGER', 'REJECTED_BY_BUM'], true);
        $closed = data_get($payload, 'workflow_status') === 'CLOSED';

        return [
            'ga' => $this->clock($gaStart, $received, data_get($payload, 'consumption_sla.ga_target_minutes', config('bum.consumption_sla.ga_target_minutes')), $cancelled, $closed),
            'reporting' => $this->clock($received, $reported, data_get($payload, 'consumption_sla.reporting_target_minutes', config('bum.consumption_sla.reporting_target_minutes')), $cancelled, $closed),
        ];
    }

    public function summarize(Collection $tickets): array
    {
        $snapshots = $tickets->filter(fn ($ticket) => data_get($ticket->payload, 'request_type') === 'consumption'
            && ! in_array(data_get($ticket->payload, 'workflow_status'), ['CANCELLED', 'REJECTED_BY_MANAGER', 'REJECTED_BY_BUM'], true))
            ->map(fn ($ticket) => $this->snapshot($ticket));
        $summary = [];
        foreach (['ga', 'reporting'] as $key) {
            $clocks = $snapshots->pluck($key);
            $completed = $clocks->where('state', 'completed');
            $minutes = $completed->pluck('elapsed_minutes');
            $summary[$key] = [
                'completed' => $completed->count(),
                'running' => $clocks->where('state', 'running')->count(),
                'unavailable' => $clocks->where('state', 'unavailable')->count(),
                'avg_hours' => $minutes->isEmpty() ? null : round($minutes->avg() / 60, 1),
                'met' => $completed->where('outcome', 'met')->count(),
                'breached' => $clocks->where('outcome', 'breached')->count(),
            ];
        }

        return $summary;
    }

    private function clock(?CarbonImmutable $start, ?CarbonImmutable $end, mixed $target, bool $cancelled, bool $closed): array
    {
        $now = CarbonImmutable::now();
        $invalid = ($end && ! $start) || ($start && $end && $end->lessThan($start)) || ($start && $start->greaterThan($now)) || ($end && $end->greaterThan($now));
        $state = $invalid || ($closed && (! $start || ! $end)) ? 'unavailable'
            : ($end ? 'completed' : ($cancelled ? 'cancelled' : ($start ? 'running' : 'not_started')));
        $seconds = $start && in_array($state, ['running', 'completed'], true) ? max(0, (int) $start->diffInSeconds($end ?? $now)) : null;
        $target = is_numeric($target) && (float) $target > 0 ? (float) $target : null;
        $outcome = $target && $seconds !== null ? ($seconds > $target * 60 ? 'breached' : ($end ? 'met' : 'within_target')) : null;

        return [
            'state' => $state,
            'state_label' => ['running' => 'Berjalan', 'completed' => 'Selesai', 'not_started' => 'Belum dimulai', 'cancelled' => 'Dibatalkan', 'unavailable' => 'Data waktu belum lengkap'][$state],
            'started_at' => $start?->toIso8601String(),
            'completed_at' => $end?->toIso8601String(),
            'elapsed_minutes' => $seconds === null ? null : round($seconds / 60, 2),
            'duration' => $seconds === null ? '-' : $this->duration($seconds),
            'target_minutes' => $target,
            'outcome' => $outcome,
        ];
    }

    private function duration(int $seconds): string
    {
        if ($seconds > 0 && $seconds < 60) {
            return '< 1 menit';
        }
        $minutes = (int) floor($seconds / 60);
        $parts = [];
        if ($minutes >= 1440) {
            $parts[] = intdiv($minutes, 1440).' hari';
        }
        if ($minutes % 1440 >= 60) {
            $parts[] = intdiv($minutes % 1440, 60).' jam';
        }
        if ($minutes % 60 || ! $parts) {
            $parts[] = ($minutes % 60).' menit';
        }

        return implode(' ', $parts);
    }

    private function firstDate(Collection $values, ?CarbonImmutable $after = null, ?CarbonImmutable $reopened = null): ?CarbonImmutable
    {
        return $values->map(fn ($value) => $this->date($value))
            ->filter(fn ($date) => $date && (! $after || $date->greaterThanOrEqualTo($after)) && (! $reopened || $date->greaterThanOrEqualTo($reopened)))
            ->sortBy(fn ($date) => $date->timestamp)->first();
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if (! $value) {
            return null;
        }
        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
