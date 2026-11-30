<?php

namespace Tests\Unit;

use App\Models\Master\Ticket;
use App\Services\ConsumptionSlaService;
use Carbon\Carbon;
use Tests\TestCase;

class ConsumptionSlaServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-30T12:00:00+07:00'));
    }

    public function test_ga_and_reporting_durations_stop_at_different_milestones(): void
    {
        $ticket = $this->ticket(['ga_started_at' => '2026-11-29T08:00:00+07:00', 'received_at' => '2026-11-29T10:00:00+07:00', 'reported_at' => '2026-11-30T10:00:00+07:00']);
        $result = app(ConsumptionSlaService::class)->snapshot($ticket);
        $this->assertSame(120.0, $result['ga']['elapsed_minutes']);
        $this->assertSame(1440.0, $result['reporting']['elapsed_minutes']);
        $this->assertSame('completed', $result['ga']['state']);
        $this->assertSame('completed', $result['reporting']['state']);
        $this->travel(5)->days();
        $this->assertSame($result, app(ConsumptionSlaService::class)->snapshot($ticket));
    }

    public function test_user_wait_does_not_increase_ga_duration_and_submission_before_receipt_is_ignored(): void
    {
        $ticket = $this->ticket(['ga_started_at' => '2026-11-30T08:00:00+07:00', 'received_at' => '2026-11-30T10:00:00+07:00']);
        $ticket->setRelation('attachments', collect([(object) ['attachment_type' => 'accountability_bundle', 'uploaded_at' => '2026-11-30T09:00:00+07:00']]));
        $result = app(ConsumptionSlaService::class)->snapshot($ticket);
        $this->assertSame(120.0, $result['ga']['elapsed_minutes']);
        $this->assertSame(120.0, $result['reporting']['elapsed_minutes']);
        $this->assertSame('running', $result['reporting']['state']);
        $this->travel(2)->hours();
        $result = app(ConsumptionSlaService::class)->snapshot($ticket);
        $this->assertSame(120.0, $result['ga']['elapsed_minutes']);
        $this->assertSame(240.0, $result['reporting']['elapsed_minutes']);
    }

    public function test_repeated_upload_does_not_change_completion_but_reopen_resumes_user_duration(): void
    {
        $ticket = $this->ticket(['ga_started_at' => '2026-11-30T08:00:00+07:00', 'received_at' => '2026-11-30T09:00:00+07:00', 'reported_at' => '2026-11-30T10:00:00+07:00']);
        $payload = ConsumptionSlaService::stamp($ticket->payload, 'reported_at');
        $this->assertSame('2026-11-30T10:00:00+07:00', $payload['consumption_sla']['reported_at']);
        $payload['accountability_submitted_at'] = '2026-11-30T11:00:00+07:00';
        $ticket->payload = ConsumptionSlaService::reopen($payload);
        $result = app(ConsumptionSlaService::class)->snapshot($ticket);
        $this->assertSame('running', $result['reporting']['state']);
        $this->assertSame(180.0, $result['reporting']['elapsed_minutes']);
        $this->assertSame(60.0, $result['ga']['elapsed_minutes']);
        $this->travel(1)->hours();
        $ticket->payload = ConsumptionSlaService::stamp($ticket->payload, 'reported_at');
        $this->assertSame(240.0, app(ConsumptionSlaService::class)->snapshot($ticket)['reporting']['elapsed_minutes']);
    }

    public function test_historical_approval_receipt_and_attachment_timestamps_can_be_reconstructed(): void
    {
        $ticket = $this->ticket([]);
        $ticket->setRelation('approvals', collect([(object) ['level' => 1, 'status' => 'approved', 'decided_at' => '2026-11-30T08:00:00+07:00', 'updated_at' => '2026-11-30T09:00:00+07:00']]));
        $ticket->setRelation('histories', collect([(object) ['action' => 'Update konsumsi rapat: RECEIVED', 'created_at' => '2026-11-30T10:00:00+07:00']]));
        $ticket->setRelation('attachments', collect([(object) ['attachment_type' => 'accountability_bundle', 'uploaded_at' => '2026-11-30T11:00:00+07:00']]));
        $result = app(ConsumptionSlaService::class)->snapshot($ticket);
        $this->assertSame(120.0, $result['ga']['elapsed_minutes']);
        $this->assertSame(60.0, $result['reporting']['elapsed_minutes']);
    }

    public function test_missing_or_invalid_times_are_not_replaced_with_closed_or_created_dates(): void
    {
        $ticket = $this->ticket([], 'CLOSED');
        $result = app(ConsumptionSlaService::class)->snapshot($ticket);
        $this->assertSame('unavailable', $result['ga']['state']);
        $this->assertNull($result['reporting']['elapsed_minutes']);
        $ticket = $this->ticket(['ga_started_at' => '2026-11-30T11:00:00+07:00', 'received_at' => '2026-11-30T10:00:00+07:00']);
        $this->assertSame('unavailable', app(ConsumptionSlaService::class)->snapshot($ticket)['ga']['state']);
        $ticket = $this->ticket([]);
        $this->assertSame('not_started', app(ConsumptionSlaService::class)->snapshot($ticket)['ga']['state']);
    }

    public function test_targets_are_pinned_and_summary_excludes_cancelled_and_unfinished_clocks(): void
    {
        config(['bum.consumption_sla.ga_target_minutes' => 60, 'bum.consumption_sla.reporting_target_minutes' => 180]);
        $payload = ConsumptionSlaService::initialize(['request_type' => 'consumption']);
        config(['bum.consumption_sla.ga_target_minutes' => 600]);
        $complete = $this->ticket(array_merge($payload['consumption_sla'], ['ga_started_at' => '2026-11-30T08:00:00+07:00', 'received_at' => '2026-11-30T10:00:00+07:00', 'reported_at' => '2026-11-30T11:00:00+07:00']));
        $result = app(ConsumptionSlaService::class)->snapshot($complete);
        $this->assertSame('breached', $result['ga']['outcome']);
        $this->assertSame('met', $result['reporting']['outcome']);
        $cancelled = $this->ticket($complete->payload['consumption_sla'], 'CANCELLED');
        $running = $this->ticket(['ga_started_at' => '2026-11-30T09:00:00+07:00']);
        $summary = app(ConsumptionSlaService::class)->summarize(collect([$complete, $cancelled, $running]));
        $this->assertSame(1, $summary['ga']['completed']);
        $this->assertSame(1, $summary['ga']['running']);
        $this->assertSame(2.0, $summary['ga']['avg_hours']);
        $this->assertSame(1.0, $summary['reporting']['avg_hours']);
    }

    private function ticket(array $milestones, string $status = 'RECEIVED'): Ticket
    {
        $ticket = (new Ticket)->forceFill(['id' => 1, 'created_at' => '2026-11-28T08:00:00+07:00', 'closed_at' => '2026-11-30T12:00:00+07:00', 'payload' => ['request_type' => 'consumption', 'workflow_status' => $status, 'consumption_sla' => $milestones]]);
        foreach (['approvals', 'histories', 'attachments'] as $relation) {
            $ticket->setRelation($relation, collect());
        }

        return $ticket;
    }
}
