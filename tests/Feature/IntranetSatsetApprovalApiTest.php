<?php

namespace Tests\Feature;

use App\Models\Master\Approval;
use App\Models\Master\Status;
use App\Models\Master\Ticket;
use App\Models\User;
use App\Services\LrtjSpaceMobileNotificationService;
use App\Services\MobileSatsetTicketService;
use App\Services\SatsetApprovalDecisionService;
use App\Support\SppdAccess;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class IntranetSatsetApprovalApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('approval_audits');
        Schema::dropIfExists('ticket_histories');
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('approvals');
        Schema::dropIfExists('requests');
        Schema::dropIfExists('statuses');
        Schema::dropIfExists('users');

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('username')->nullable();
            $table->string('phone')->nullable();
            $table->string('password');
            $table->string('role')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('statuses', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code')->nullable();
            $table->timestamps();
        });

        Schema::create('requests', function (Blueprint $table) {
            $table->id();
            $table->string('ticket_no')->unique();
            $table->foreignId('requester_id');
            $table->foreignId('department_id')->nullable();
            $table->foreignId('category_id')->nullable();
            $table->string('title');
            $table->text('description')->nullable();
            $table->foreignId('priority_id')->nullable();
            $table->foreignId('impact_id')->nullable();
            $table->foreignId('urgency_id')->nullable();
            $table->foreignId('status_id')->nullable();
            $table->foreignId('ticket_category_id')->nullable();
            $table->foreignId('assigned_user_id')->nullable();
            $table->foreignId('assigned_department_id')->nullable();
            $table->json('payload')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id');
            $table->foreignId('approver_id');
            $table->integer('level');
            $table->string('status', 20)->default('Pending');
            $table->timestamp('decided_at')->nullable();
            $table->text('notes')->nullable();
            $table->string('last_action_source', 40)->nullable();
            $table->string('portal_reference_id', 120)->nullable();
            $table->string('portal_signature_id', 120)->nullable();
            $table->string('portal_signature_url', 2048)->nullable();
            $table->string('portal_qr_url', 2048)->nullable();
            $table->json('portal_qr_payload')->nullable();
            $table->timestamps();
        });

        Schema::create('ticket_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id');
            $table->foreignId('user_id');
            $table->foreignId('status_id')->nullable();
            $table->string('action')->nullable();
            $table->timestamps();
        });

        Schema::create('approval_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('approval_id');
            $table->foreignId('ticket_id');
            $table->foreignId('approver_id')->nullable();
            $table->string('source', 40);
            $table->string('status', 20);
            $table->text('comment')->nullable();
            $table->string('satset_reference_id', 120);
            $table->string('external_reference_id', 120)->nullable();
            $table->string('approver_email')->nullable();
            $table->string('approver_name')->nullable();
            $table->timestamp('acted_at');
            $table->timestamps();
        });

        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->string('title')->nullable();
            $table->text('message');
            $table->text('url')->nullable();
            $table->boolean('is_read')->default(false);
            $table->timestamps();
        });

        Status::forceCreate(['id' => 1, 'name' => 'Open', 'code' => 'OPEN']);
        Status::forceCreate(['id' => 2, 'name' => 'In Progress', 'code' => 'IN_PROGRESS']);
        Status::forceCreate(['id' => 3, 'name' => 'Closed', 'code' => 'CLOSED']);

        config([
            'satset.intranet_api.shared_secret' => 'portal-secret',
            'satset.lrtj_space_notifications.enabled' => false,
            'satset.lrtj_space_notifications.base_url' => 'https://portal.test',
            'satset.lrtj_space_notifications.endpoint' => '/api/mobile/v1/satset/notifications',
            'satset.lrtj_space_notifications.shared_secret' => 'portal-secret',
        ]);
    }

    public function test_portal_can_fetch_pending_satset_approvals_with_signature(): void
    {
        $approval = $this->approvalFixture();

        $response = $this->signedCall('GET', '/api/intranet/v1/satset/approvals?status=pending&approver_email=manager@lrtjakarta.co.id');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.data.0.approval_id', $approval->id)
            ->assertJsonPath('data.data.0.module', 'satset')
            ->assertJsonPath('data.data.0.ticket.ticket_no', 'TCK-ATKRTK-0001')
            ->assertJsonPath('data.data.0.approver.email', 'manager@lrtjakarta.co.id');
    }

    public function test_sppd_operator_cannot_review_a_legacy_ga_approval_from_portal(): void
    {
        $approval = $this->approvalFixture();
        $operator = $approval->approver;
        $operator->update(['role' => SppdAccess::ROLE]);
        $base = '/api/intranet/v1/satset/approvals';
        $query = '?approver_email='.urlencode($operator->email);

        $this->signedCall('GET', $base.$query)->assertOk()->assertJsonCount(0, 'data.data');
        $this->signedCall('GET', $base.'/'.$approval->id.$query)->assertForbidden();
        $this->signedCall('POST', $base.'/'.$approval->id.'/decision', [
            'status' => 'approved',
            'approver' => ['id' => $operator->id, 'email' => $operator->email],
        ])->assertForbidden();
        $this->assertSame('Pending', $approval->fresh()->status);
    }

    public function test_admin_and_ga_can_access_every_ticket_while_regular_user_cannot(): void
    {
        $ticket = $this->approvalFixture()->request;
        $gaUser = User::forceCreate([
            'name' => 'GA Officer',
            'email' => 'ga@lrtjakarta.co.id',
            'password' => 'secret',
            'role' => 'ga',
        ]);
        $adminUser = User::forceCreate([
            'name' => 'Administrator',
            'email' => 'admin@lrtjakarta.co.id',
            'password' => 'secret',
            'role' => 'admin',
        ]);
        $regularUser = User::forceCreate([
            'name' => 'Regular User',
            'email' => 'regular@lrtjakarta.co.id',
            'password' => 'secret',
            'role' => 'pelapor',
        ]);

        $tickets = app(MobileSatsetTicketService::class);

        $this->assertTrue($tickets->canAccess($gaUser, $ticket));
        $this->assertTrue($tickets->canAccess($adminUser, $ticket));
        $this->assertFalse($tickets->canAccess($regularUser, $ticket));
    }

    public function test_ticket_notification_is_sent_to_requester_admin_and_ga_users_only(): void
    {
        $ticket = $this->approvalFixture()->request;
        $gaUser = User::forceCreate([
            'name' => 'GA Officer',
            'email' => 'ga@lrtjakarta.co.id',
            'password' => 'secret',
            'role' => 'ga',
        ]);
        $adminUser = User::forceCreate([
            'name' => 'Administrator',
            'email' => 'admin@lrtjakarta.co.id',
            'password' => 'secret',
            'role' => 'admin',
        ]);
        User::forceCreate([
            'name' => 'Regular User',
            'email' => 'regular@lrtjakarta.co.id',
            'password' => 'secret',
            'role' => 'pelapor',
        ]);

        Http::fake([
            'https://portal.test/api/mobile/v1/satset/notifications' => Http::response(['success' => true]),
        ]);
        config(['satset.lrtj_space_notifications.enabled' => true]);

        app(LrtjSpaceMobileNotificationService::class)
            ->notifyTicketStatusChanged($ticket->fresh(['requester', 'status']), null, 'Open');

        Http::assertSentCount(3);
        Http::assertSent(fn ($request) => data_get(json_decode($request->body(), true), 'recipient_email') === 'requester@lrtjakarta.co.id');
        Http::assertSent(function ($request) {
            $payload = json_decode($request->body(), true);

            return data_get($payload, 'recipient_email') === 'ga@lrtjakarta.co.id'
                && data_get($payload, 'recipient_scope') === 'admin_ga_all_requests';
        });
        Http::assertSent(fn ($request) => data_get(json_decode($request->body(), true), 'recipient_email') === 'admin@lrtjakarta.co.id');
        Http::assertNotSent(fn ($request) => data_get(json_decode($request->body(), true), 'recipient_email') === 'regular@lrtjakarta.co.id');

        $this->assertDatabaseHas('notifications', [
            'user_id' => $gaUser->id,
            'title' => 'Status SatSet berubah',
        ]);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $adminUser->id,
            'title' => 'Status SatSet berubah',
        ]);
    }

    public function test_atk_rtk_can_be_approved_in_satset_and_receives_portal_qr(): void
    {
        config([
            'satset.portal_signatures.base_url' => 'https://portal.test',
            'satset.portal_signatures.endpoint' => '/api/v1/signatures',
            'satset.portal_signatures.shared_secret' => 'portal-secret',
            'satset.portal_signatures.verify_ssl' => true,
        ]);
        Http::fake([
            'https://portal.test/api/v1/signatures' => Http::response([
                'data' => ['signature' => [
                    'signature_id' => 'SIG-SATSET-ATK-1',
                    'verify_url' => 'https://portal.test/verify/SIG-SATSET-ATK-1',
                    'qr_url' => 'https://portal.test/verify/SIG-SATSET-ATK-1/qr.png',
                ]],
            ]),
        ]);

        $approval = $this->approvalFixture('atk_rtk');
        $ticket = $approval->request;
        $actor = $approval->approver;

        app(SatsetApprovalDecisionService::class)->decide(
            $ticket,
            $approval,
            $actor,
            'approved',
            'Disetujui dari Satset',
            'satset_web',
        );

        $this->assertDatabaseHas('approvals', [
            'id' => $approval->id,
            'status' => 'approved',
            'last_action_source' => 'satset_web',
            'portal_signature_id' => 'SIG-SATSET-ATK-1',
            'portal_signature_url' => 'https://portal.test/verify/SIG-SATSET-ATK-1',
            'portal_qr_url' => 'https://portal.test/verify/SIG-SATSET-ATK-1/qr.png',
        ]);

        Http::assertSent(function ($request) use ($approval) {
            $payload = json_decode($request->body(), true);

            return $request->url() === 'https://portal.test/api/v1/signatures'
                && data_get($payload, 'signature_type') === 'approval_decision'
                && data_get($payload, 'ticket.request_type') === 'atk_rtk'
                && data_get($payload, 'approval.id') === (string) $approval->id
                && data_get($payload, 'signer.email') === 'manager@lrtjakarta.co.id';
        });
    }

    public function test_consumption_can_be_approved_in_satset_and_receives_portal_qr(): void
    {
        config([
            'satset.portal_signatures.base_url' => 'https://portal.test',
            'satset.portal_signatures.endpoint' => '/api/v1/signatures',
            'satset.portal_signatures.shared_secret' => 'portal-secret',
            'satset.approval_resolver.base_url' => 'https://portal.test',
            'satset.approval_resolver.endpoint' => '/api/v1/approval/resolve',
            'satset.approval_resolver.shared_secret' => 'portal-secret',
        ]);
        Http::fake(function ($request) {
            if ($request->url() === 'https://portal.test/api/v1/signatures') {
                return Http::response([
                    'data' => ['signature' => [
                        'signature_id' => 'SIG-SATSET-CONS-1',
                        'verify_url' => 'https://portal.test/verify/SIG-SATSET-CONS-1',
                        'qr_url' => 'https://portal.test/verify/SIG-SATSET-CONS-1/qr.png',
                    ]],
                ]);
            }

            if ($request->url() === 'https://portal.test/api/v1/approval/resolve') {
                return Http::response([
                    'data' => ['user_group_members' => [[
                        'user_id' => 'bum-1',
                        'email' => 'bum.head@lrtjakarta.co.id',
                        'full_name' => 'BUM Head',
                    ]]],
                ]);
            }

            return Http::response([], 404);
        });

        $approval = $this->approvalFixture('consumption');

        app(SatsetApprovalDecisionService::class)->decide(
            $approval->request,
            $approval,
            $approval->approver,
            'approved',
            'Konsumsi disetujui dari Satset',
            'satset_mobile',
        );

        $this->assertDatabaseHas('approvals', [
            'id' => $approval->id,
            'status' => 'approved',
            'last_action_source' => 'satset_mobile',
            'portal_signature_id' => 'SIG-SATSET-CONS-1',
            'portal_qr_url' => 'https://portal.test/verify/SIG-SATSET-CONS-1/qr.png',
        ]);
        $this->assertDatabaseHas('approvals', [
            'request_id' => $approval->request_id,
            'level' => 2,
            'status' => 'Pending',
        ]);
    }

    public function test_satset_approval_is_not_committed_when_portal_qr_creation_fails(): void
    {
        config([
            'satset.portal_signatures.base_url' => 'https://portal.test',
            'satset.portal_signatures.endpoint' => '/api/v1/signatures',
            'satset.portal_signatures.shared_secret' => 'portal-secret',
        ]);
        Http::fake([
            'https://portal.test/api/v1/signatures' => Http::response(['message' => 'Signature service unavailable'], 503),
        ]);

        $approval = $this->approvalFixture('atk_rtk');

        try {
            app(SatsetApprovalDecisionService::class)->decide(
                $approval->request,
                $approval,
                $approval->approver,
                'approved',
                null,
                'satset_web',
            );
            $this->fail('Approval seharusnya gagal ketika QR Portal tidak dapat dibuat.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('portal_signature', $exception->errors());
        }

        $this->assertDatabaseHas('approvals', [
            'id' => $approval->id,
            'status' => 'Pending',
            'portal_signature_id' => null,
        ]);
    }

    public function test_portal_can_fetch_request_types_from_satset_master(): void
    {
        $this->signedCall('GET', '/api/intranet/v1/satset/request-types')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.0.code', 'general')
            ->assertJsonPath('data.1.code', 'consumption')
            ->assertJsonPath('data.2.code', 'atk_rtk')
            ->assertJsonPath('data.3.code', 'ga_request_finding');
    }

    public function test_portal_list_requires_logged_in_approver_email(): void
    {
        $this->approvalFixture();

        $this->signedCall('GET', '/api/intranet/v1/satset/approvals?status=pending')
            ->assertStatus(422);
    }

    public function test_portal_cannot_view_other_users_approval_detail(): void
    {
        $approval = $this->approvalFixture();

        $this->signedCall('GET', "/api/intranet/v1/satset/approvals/{$approval->id}?approver_email=other@lrtjakarta.co.id")
            ->assertForbidden();
    }

    public function test_portal_decision_updates_satset_status_and_writes_audit(): void
    {
        Http::fake([
            'https://portal.test/api/mobile/v1/satset/notifications' => Http::response(['success' => true]),
        ]);
        config(['satset.lrtj_space_notifications.enabled' => true]);

        $approval = $this->approvalFixture();

        $response = $this->signedCall('POST', "/api/intranet/v1/satset/approvals/{$approval->id}/decision", [
            'status' => 'approved',
            'comment' => 'Approved from portal',
            'portal_reference_id' => 'PORTAL-APP-1',
            'portal_signature_id' => 'SIG-KADIV-1',
            'portal_signature_url' => 'https://portal.test/signatures/SIG-KADIV-1',
            'portal_qr_url' => 'https://portal.test/signatures/SIG-KADIV-1/qr.png',
            'approver' => [
                'email' => 'manager@lrtjakarta.co.id',
                'name' => 'Manager Portal',
            ],
        ]);

        $response->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.last_action_source', 'portal_intranet')
            ->assertJsonPath('data.portal_signature_id', 'SIG-KADIV-1')
            ->assertJsonPath('data.portal_signature_url', 'https://portal.test/signatures/SIG-KADIV-1')
            ->assertJsonPath('data.portal_qr_url', 'https://portal.test/signatures/SIG-KADIV-1/qr.png')
            ->assertJsonPath('ticket.workflow_status', 'WAITING_BUM_REVIEW')
            ->assertJsonPath('ticket.status.name', 'In Progress');

        $this->assertDatabaseHas('approvals', [
            'id' => $approval->id,
            'status' => 'approved',
            'last_action_source' => 'portal_intranet',
            'portal_reference_id' => 'PORTAL-APP-1',
            'portal_signature_id' => 'SIG-KADIV-1',
            'portal_signature_url' => 'https://portal.test/signatures/SIG-KADIV-1',
            'portal_qr_url' => 'https://portal.test/signatures/SIG-KADIV-1/qr.png',
        ]);
        $this->assertDatabaseHas('requests', [
            'id' => $approval->request_id,
            'status_id' => 2,
        ]);
        $this->assertDatabaseHas('approval_audits', [
            'approval_id' => $approval->id,
            'source' => 'portal_intranet',
            'status' => 'approved',
            'comment' => 'Approved from portal',
            'satset_reference_id' => (string) $approval->id,
            'external_reference_id' => 'PORTAL-APP-1',
            'approver_email' => 'manager@lrtjakarta.co.id',
            'approver_name' => 'Manager Portal',
        ]);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $approval->request->requester_id,
            'title' => 'Approval SatSet disetujui',
            'message' => 'TCK-ATKRTK-0001 telah disetujui oleh Manager Portal.',
            'is_read' => false,
        ]);

        Http::assertSent(function ($request) {
            $payload = json_decode($request->body(), true);

            return $request->url() === 'https://portal.test/api/mobile/v1/satset/notifications'
                && data_get($payload, 'event_type') === 'ticket_approval_decided'
                && data_get($payload, 'recipient_email') === 'requester@lrtjakarta.co.id'
                && data_get($payload, 'approval_status') === 'approved'
                && data_get($payload, 'ticket_no') === 'TCK-ATKRTK-0001'
                && data_get($payload, 'status') === 'WAITING_BUM_REVIEW';
        });
    }

    public function test_consumption_manager_approval_creates_bum_level_two_approval_from_portal(): void
    {
        config([
            'satset.approval_resolver.base_url' => 'https://space.test',
            'satset.approval_resolver.endpoint' => '/api/v1/approval/resolve',
            'satset.approval_resolver.shared_secret' => 'resolver-secret',
            'satset.approval_resolver.verify_ssl' => true,
            'satset.approval_resolver.consumption_bum_position' => 'General Affair Department Head',
            'satset.approval_resolver.consumption_bum_group' => 'BUM',
        ]);

        Http::fake([
            'https://space.test/api/v1/approval/resolve' => Http::response([
                'data' => [
                    'user_group_members' => [
                        [
                            'user_id' => 'bum-1',
                            'email' => 'bum.head@lrtjakarta.co.id',
                            'full_name' => 'BUM Head',
                        ],
                    ],
                ],
            ]),
        ]);

        $approval = $this->approvalFixture('consumption');

        $this->signedCall('POST', "/api/intranet/v1/satset/approvals/{$approval->id}/decision", [
            'status' => 'approved',
            'comment' => 'Kadiv approved',
            'portal_reference_id' => 'PORTAL-KADIV-1',
            'approver' => [
                'email' => 'manager@lrtjakarta.co.id',
                'name' => 'Manager Portal',
            ],
        ])
            ->assertOk()
            ->assertJsonPath('ticket.workflow_status', 'WAITING_BUM_VERIFICATION');

        $this->assertNotNull(data_get(Ticket::findOrFail($approval->request_id)->payload, 'consumption_sla.ga_started_at'));

        $bumApprover = User::where('email', 'bum.head@lrtjakarta.co.id')->firstOrFail();

        $this->assertDatabaseHas('approvals', [
            'request_id' => $approval->request_id,
            'approver_id' => $bumApprover->id,
            'level' => 2,
            'status' => 'Pending',
        ]);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $bumApprover->id,
            'title' => 'Approval SatSet menunggu Anda',
            'is_read' => false,
        ]);

        Http::assertSent(function ($request) {
            $payload = json_decode($request->body(), true);

            return $request->url() === 'https://space.test/api/v1/approval/resolve'
                && data_get($payload, 'approval_level') === 2
                && data_get($payload, 'approval_scope') === 'bum_verification'
                && data_get($payload, 'criteria.position') === 'General Affair Department Head'
                && data_get($payload, 'criteria.user_group') === 'BUM';
        });
    }

    public function test_consumption_bum_level_two_decision_marks_bum_result(): void
    {
        $approval = $this->approvalFixture('consumption', 2, 'bum.head@lrtjakarta.co.id');

        $this->signedCall('POST', "/api/intranet/v1/satset/approvals/{$approval->id}/decision", [
            'status' => 'approved',
            'portal_reference_id' => 'PORTAL-BUM-1',
            'approver' => [
                'email' => 'bum.head@lrtjakarta.co.id',
                'name' => 'BUM Head',
            ],
        ])
            ->assertOk()
            ->assertJsonPath('ticket.workflow_status', 'APPROVED_BY_BUM');
    }

    public function test_portal_cannot_process_approval_twice(): void
    {
        $approval = $this->approvalFixture();
        $payload = [
            'status' => 'approved',
            'approver' => ['email' => 'manager@lrtjakarta.co.id'],
        ];

        $this->signedCall('POST', "/api/intranet/v1/satset/approvals/{$approval->id}/decision", $payload)->assertOk();

        $this->signedCall('POST', "/api/intranet/v1/satset/approvals/{$approval->id}/decision", $payload)
            ->assertStatus(409);
    }

    public function test_rejects_invalid_signature(): void
    {
        $this->approvalFixture();

        $this->getJson('/api/intranet/v1/satset/approvals', [
            'X-Satset-Timestamp' => (string) now()->timestamp,
            'X-Satset-Signature' => 'bad-signature',
        ])->assertUnauthorized();
    }

    private function approvalFixture(string $requestType = 'atk_rtk', int $level = 1, string $approverEmail = 'manager@lrtjakarta.co.id'): Approval
    {
        $requester = User::forceCreate([
            'name' => 'Requester',
            'email' => 'requester@lrtjakarta.co.id',
            'password' => 'secret',
        ]);
        $approver = User::forceCreate([
            'name' => $approverEmail === 'manager@lrtjakarta.co.id' ? 'Manager' : 'BUM Head',
            'email' => $approverEmail,
            'password' => 'secret',
            'role' => 'approver',
        ]);

        $ticket = Ticket::create([
            'ticket_no' => 'TCK-ATKRTK-0001',
            'requester_id' => $requester->id,
            'title' => $requestType === 'consumption' ? 'Permintaan Konsumsi' : 'Permintaan ATK/RTK',
            'description' => 'Need approval',
            'payload' => [
                'request_type' => $requestType,
                'workflow_status' => $level === 1 ? 'WAITING_MANAGER_APPROVAL' : 'WAITING_BUM_VERIFICATION',
                'total_estimated_amount' => 150000,
            ],
        ]);

        return Approval::create([
            'request_id' => $ticket->id,
            'approver_id' => $approver->id,
            'level' => $level,
            'status' => 'Pending',
        ]);
    }

    private function signedCall(string $method, string $uri, ?array $payload = null)
    {
        $body = $payload === null ? '' : json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $timestamp = (string) now()->timestamp;
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, 'portal-secret');

        return $this->call($method, $uri, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_SATSET_TIMESTAMP' => $timestamp,
            'HTTP_X_SATSET_SIGNATURE' => $signature,
        ], $body);
    }
}
