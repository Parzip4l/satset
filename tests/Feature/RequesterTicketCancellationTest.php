<?php

namespace Tests\Feature;

use App\Models\Master\ConsumableItem;
use App\Models\Master\Status;
use App\Models\Master\Ticket;
use App\Models\User;
use App\Services\ConsumableStockService;
use App\Services\LrtjSpaceMobileNotificationService;
use App\Services\SatsetApprovalDecisionService;
use App\Services\SatsetInitialApprovalService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class RequesterTicketCancellationTest extends TestCase
{
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['users', 'statuses'] as $name) {
            Schema::create($name, function (Blueprint $table) use ($name) {
                $table->id();
                $table->string('name');
                if ($name === 'users') {
                    $table->string('email')->unique();
                    $table->string('password');
                    $table->string('role')->nullable();
                } else {
                    $table->string('code')->unique();
                }
                $table->timestamps();
            });
        }
        Schema::create('requests', function (Blueprint $table) {
            $table->id();
            $table->string('ticket_no');
            $table->string('title')->nullable();
            $table->foreignId('requester_id');
            $table->foreignId('status_id')->nullable();
            $table->json('payload')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id');
            $table->foreignId('approver_id');
            $table->string('status');
            $table->integer('level')->default(1);
            $table->text('notes')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('last_action_source')->nullable();
            $table->string('portal_reference_id')->nullable();
            $table->timestamps();
        });
        Schema::create('ticket_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id');
            $table->foreignId('user_id');
            $table->foreignId('status_id')->nullable();
            $table->string('action');
            $table->timestamps();
        });
        (require database_path('migrations/2026_06_17_000001_create_consumable_inventory_tables.php'))->up();
        (require database_path('migrations/2026_07_22_000003_add_two_warehouse_fields_to_consumable_inventory.php'))->up();
        Status::create(['name' => 'Open', 'code' => 'OPEN']);
        $this->owner = User::create(['name' => 'Pengaju', 'email' => 'pengaju@example.test', 'password' => 'password', 'role' => 'pelapor']);
        $this->mock(LrtjSpaceMobileNotificationService::class, function ($mock) {
            $mock->shouldReceive('notifyTicketCreated')->zeroOrMoreTimes();
            $mock->shouldReceive('notifyTicketStatusChanged')->zeroOrMoreTimes();
        });
    }

    public static function allowedStages(): array
    {
        return [
            ['consumption', 'WAITING_MANAGER_APPROVAL'], ['consumption', 'WAITING_BUM_VERIFICATION'], ['consumption', 'APPROVED_BY_BUM'],
            ['atk_rtk', 'STOCK_CHECKED'], ['atk_rtk', 'READY_TO_HANDOVER'], ['goods_procurement', 'WAITING_PROCUREMENT_REVIEW'],
            ['ga_request_finding', 'WAITING_BUM_REVIEW'], ['sppd', 'WAITING_DIRECTOR_APPROVAL'], ['sppd', 'REVISION_REQUESTED'], ['general', 'SUBMITTED'],
        ];
    }

    #[DataProvider('allowedStages')]
    public function test_owner_can_cancel_eligible_stage_with_reason_and_audit_once(string $type, string $stage): void
    {
        $ticket = $this->ticket($type, $stage);
        $pending = $ticket->approvals()->create(['approver_id' => $this->owner->id, 'status' => 'Pending']);
        $approved = $ticket->approvals()->create(['approver_id' => $this->owner->id, 'status' => 'approved', 'level' => 2]);
        $reason = str_repeat('Alasan pembatalan. ', 40);
        $this->actingAs($this->owner)->postJson(route('ticket.cancel', $ticket), ['reason' => $reason])
            ->assertOk()->assertJsonPath('data.workflow_status', 'CANCELLED');
        $ticket->refresh();
        $this->assertSame(trim($reason), data_get($ticket->payload, 'cancellation.reason'));
        $this->assertEquals($this->owner->id, data_get($ticket->payload, 'cancellation.actor_id'));
        $this->assertSame($stage, data_get($ticket->payload, 'cancellation.previous_workflow_status'));
        $this->assertSame('cancelled', $pending->fresh()->status);
        $this->assertSame('approved', $approved->fresh()->status);
        $this->assertSame('Cancelled', $ticket->status->name);
        $this->assertNull($ticket->resolved_at);
        $this->assertNotNull($ticket->closed_at);
        $this->assertLessThanOrEqual(255, mb_strlen($ticket->histories->first()->action));
        $this->postJson(route('ticket.cancel', $ticket), ['reason' => 'Retry jaringan'])->assertOk();
        $this->assertDatabaseCount('ticket_histories', 1);
        $this->assertDatabaseCount('requests', 1);
    }

    public static function blockedStages(): array
    {
        return [
            ['consumption', 'ORDERED_TO_VENDOR', []], ['consumption', 'RECEIVED', []], ['consumption', 'WAITING_ACCOUNTABILITY', []],
            ['consumption', 'APPROVED_BY_BUM', ['order_date' => '2026-12-01']],
            ['consumption', 'APPROVED_BY_BUM', ['actual_cost' => 100000]],
            ['atk_rtk', 'HANDED_OVER', []], ['atk_rtk', 'STOCK_CHECKED', ['fulfilled_qty' => 1]],
            ['goods_procurement', 'PARTIALLY_FULFILLED', []],
            ['goods_procurement', 'WAITING_PROCUREMENT', ['fulfillments' => [['method' => 'funds', 'amount' => 50000]]]],
            ['sppd', 'ISSUED', []], ['ga_request_finding', 'IN_PROGRESS', []],
            ['ga_request_finding', 'WAITING_BUM_REVIEW', ['ga_follow_ups' => [['notes' => 'Sedang diperbaiki']]]],
            ['general', 'IN_PROGRESS', []], ['atk_rtk', 'CLOSED', []],
        ];
    }

    #[DataProvider('blockedStages')]
    public function test_owner_cannot_cancel_after_work_or_commitments(string $type, string $stage, array $extra): void
    {
        $ticket = $this->ticket($type, $stage, $extra);
        $original = $ticket->payload;
        $this->actingAs($this->owner)->postJson(route('ticket.cancel', $ticket), ['reason' => 'Batalkan'])->assertStatus(409);
        $this->assertSame($original, $ticket->fresh()->payload);
        $this->assertDatabaseCount('ticket_histories', 0);
    }

    public function test_other_user_including_admin_cannot_cancel_someone_elses_ticket(): void
    {
        $ticket = $this->ticket();
        foreach (['pelapor', 'admin', 'ga'] as $role) {
            $other = User::create(['name' => 'Bukan pengaju', 'email' => $role.'@example.test', 'password' => 'password', 'role' => $role]);
            $this->actingAs($other)->postJson(route('ticket.cancel', $ticket), ['reason' => 'Tidak berhak'])->assertForbidden();
        }
        $this->assertSame('WAITING_MANAGER_APPROVAL', $ticket->fresh()->payload['workflow_status']);
    }

    public function test_reason_is_required_and_overlong_reason_is_rejected_without_side_effects(): void
    {
        $ticket = $this->ticket();
        $this->actingAs($this->owner);
        foreach (['', '   ', str_repeat('a', 1001)] as $reason) {
            $this->postJson(route('ticket.cancel', $ticket), ['reason' => $reason])->assertUnprocessable()->assertJsonValidationErrors('reason');
        }
        $this->assertDatabaseCount('ticket_histories', 0);
    }

    public function test_stock_transfer_remains_intact_when_related_request_is_cancelled(): void
    {
        $ticket = $this->ticket('atk_rtk', 'STOCK_CHECKED');
        $item = ConsumableItem::create(['code' => 'ATK-1', 'name' => 'Pulpen', 'category' => 'ATK', 'unit' => 'box', 'large_uom' => 'box', 'small_uom' => 'pcs', 'conversion_qty' => 12, 'current_stock' => 5, 'small_stock' => 0]);
        app(ConsumableStockService::class)->transferBigToSmall($item, 1, 'warehouse_transfer', null);
        $this->actingAs($this->owner)->postJson(route('ticket.cancel', $ticket), ['reason' => 'Tidak jadi dibutuhkan'])->assertOk();
        $this->assertSame(4, $item->fresh()->current_stock);
        $this->assertSame(12, $item->fresh()->small_stock);
        $this->assertDatabaseCount('stock_movements', 2);
    }

    public function test_recorded_stock_issue_blocks_cancellation_even_when_payload_is_still_early(): void
    {
        $ticket = $this->ticket('atk_rtk', 'STOCK_CHECKED');
        $item = ConsumableItem::create(['code' => 'ATK-1', 'name' => 'Pulpen', 'category' => 'ATK', 'unit' => 'pcs', 'small_stock' => 5]);
        app(ConsumableStockService::class)->decreaseSmall($item, 1, 'atk_rtk_request', $ticket->id);
        $this->actingAs($this->owner)->postJson(route('ticket.cancel', $ticket), ['reason' => 'Terlambat'])->assertStatus(409);
        $this->assertSame(4, $item->fresh()->small_stock);
        $this->assertDatabaseCount('ticket_histories', 0);
    }

    public function test_stale_model_cannot_restore_or_process_cancelled_ticket(): void
    {
        $ticket = $this->ticket();
        $stale = Ticket::findOrFail($ticket->id);
        $this->actingAs($this->owner)->postJson(route('ticket.cancel', $ticket), ['reason' => 'Tidak jadi'])->assertOk();
        try {
            $stale->update(['payload' => ['request_type' => 'consumption', 'workflow_status' => 'RECEIVED']]);
            $this->fail('Stale update must fail.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertSame('CANCELLED', $ticket->fresh()->payload['workflow_status']);
        $this->assertDatabaseCount('ticket_histories', 1);
    }

    public function test_old_approval_and_delayed_initial_approval_cannot_reactivate_cancelled_ticket(): void
    {
        $ticket = $this->ticket('atk_rtk');
        $approval = $ticket->approvals()->create(['approver_id' => $this->owner->id, 'status' => 'Pending']);
        $this->actingAs($this->owner)->postJson(route('ticket.cancel', $ticket), ['reason' => 'Tidak jadi'])->assertOk();
        $this->assertNull(app(SatsetInitialApprovalService::class)->create($ticket));
        try {
            app(SatsetApprovalDecisionService::class)->decide($ticket, $approval, $this->owner, 'rejected', null, 'portal_intranet');
            $this->fail('Cancelled approval must not be accepted.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertSame('cancelled', $approval->fresh()->status);
        $this->assertSame('CANCELLED', $ticket->fresh()->payload['workflow_status']);
        $this->assertDatabaseCount('approvals', 1);
    }

    public function test_requester_cannot_forge_cancellation_metadata_via_normal_update(): void
    {
        $ticket = $this->ticket();
        $this->actingAs($this->owner);
        try {
            $ticket->update(['payload' => ['workflow_status' => 'CANCELLED', 'cancellation' => ['by_requester' => true, 'actor_id' => 999]]]);
            $this->fail('Forged metadata must fail.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertSame('WAITING_MANAGER_APPROVAL', $ticket->fresh()->payload['workflow_status']);
    }

    public function test_mobile_bearer_endpoint_requires_authentication_and_checks_owner(): void
    {
        (require database_path('migrations/2026_08_11_000001_create_mobile_satset_tokens_table.php'))->up();
        $ticket = $this->ticket();
        $url = '/api/mobile/v1/satset/tickets/'.$ticket->getRouteKey().'/cancel';
        $this->postJson($url, ['reason' => 'Tidak jadi'])->assertUnauthorized();
        $other = User::create(['name' => 'Lainnya', 'email' => 'other@example.test', 'password' => 'password', 'role' => 'pelapor']);
        foreach ([$other, $this->owner] as $actor) {
            $token = 'cancel-mobile-'.$actor->id;
            \App\Models\MobileSatsetToken::create(['user_id' => $actor->id, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addHour()]);
            $response = $this->withToken($token)->postJson($url, ['reason' => 'Tidak jadi']);
            $actor->is($this->owner) ? $response->assertOk() : $response->assertForbidden();
        }
        $this->assertSame('CANCELLED', $ticket->fresh()->payload['workflow_status']);
    }

    public function test_failed_audit_rolls_back_ticket_and_pending_approvals(): void
    {
        $ticket = $this->ticket();
        $approval = $ticket->approvals()->create(['approver_id' => $this->owner->id, 'status' => 'Pending']);
        $event = 'eloquent.creating: '.\App\Models\Master\TicketHistory::class;
        \Illuminate\Support\Facades\Event::listen($event, fn () => throw new \RuntimeException('Audit storage failed'));
        try {
            app(\App\Services\RequesterTicketCancellation::class)->cancel($this->owner, $ticket, 'Tidak jadi');
            $this->fail('Audit failure must abort cancellation.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Audit storage failed', $exception->getMessage());
        } finally {
            \Illuminate\Support\Facades\Event::forget($event);
        }
        $this->assertSame('WAITING_MANAGER_APPROVAL', $ticket->fresh()->payload['workflow_status']);
        $this->assertNull($ticket->fresh()->closed_at);
        $this->assertSame('Pending', $approval->fresh()->status);
        $this->assertDatabaseCount('ticket_histories', 0);
    }

    public function test_cancellation_form_and_reason_render_only_for_the_correct_state(): void
    {
        $ticket = $this->ticket();
        $this->actingAs($this->owner);
        $render = fn () => view('ticket.partials.requester-cancellation', ['ticket' => $ticket, 'errors' => new \Illuminate\Support\ViewErrorBag])->render();
        $this->assertStringContainsString('Konfirmasi Pembatalan Tiket', $render());
        $ticket->forceFill(['payload' => ['request_type' => 'consumption', 'workflow_status' => 'RECEIVED']]);
        $this->assertStringNotContainsString('<form', $render());
        $ticket->forceFill(['payload' => ['cancellation' => ['by_requester' => true, 'reason' => '<script>alert(1)</script>']]]);
        $this->assertStringContainsString('&lt;script&gt;', $render());
        $this->assertStringNotContainsString('<script>', $render());
        $this->assertStringNotContainsString('<form', $render());
    }

    private function ticket(string $type = 'consumption', string $stage = 'WAITING_MANAGER_APPROVAL', array $extra = []): Ticket
    {
        return Ticket::create(['ticket_no' => 'CANCEL-001', 'title' => 'Pengajuan', 'requester_id' => $this->owner->id, 'status_id' => Status::where('name', 'Open')->value('id'), 'payload' => array_merge(['request_type' => $type, 'workflow_status' => $stage], $extra)]);
    }
}
