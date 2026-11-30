<?php

namespace Tests\Feature;

use App\Mail\TicketCreated;
use App\Models\Master\Ticket;
use App\Models\User;
use App\Services\LrtjSpaceApprovalResolverService;
use App\Services\LrtjSpaceMobileNotificationService;
use App\Services\LrtjSpacePortalSignatureService;
use App\Services\SatsetInitialApprovalService;
use App\Support\GaSubmissionDelivery;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;

class ConsumptionRequestWithoutReasonTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['approvals', 'ticket_histories', 'attachments', 'requests', 'consumable_items', 'category_department', 'departments', 'statuses', 'ticket_categories', 'urgencies', 'impacts', 'priorities', 'problem_categories', 'menus', 'users'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('username')->nullable();
            $table->string('phone')->nullable();
            $table->string('role')->nullable();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });
        Schema::create('problem_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->nullable();
            $table->string('name');
            $table->text('description')->nullable();
            $table->timestamps();
        });
        foreach (['priorities', 'impacts', 'urgencies'] as $tableName) {
            Schema::create($tableName, function (Blueprint $table): void {
                $table->id();
                $table->string('name');
                $table->timestamps();
            });
        }
        Schema::create('ticket_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->nullable();
            $table->string('name');
            $table->text('description')->nullable();
            $table->timestamps();
        });
        Schema::create('statuses', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('departments', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable();
            $table->timestamps();
        });
        Schema::create('category_department', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('category_id');
            $table->foreignId('department_id');
            $table->timestamps();
        });
        Schema::create('consumable_items', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->string('name');
            $table->string('large_uom')->nullable();
            $table->string('small_uom')->nullable();
            $table->integer('conversion_qty')->default(1);
            $table->decimal('unit_price', 15, 2)->default(0);
            $table->integer('small_stock')->default(0);
            $table->integer('current_stock')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('requests', function (Blueprint $table): void {
            $table->id();
            $table->string('ticket_no')->unique();
            $table->uuid('submission_token')->nullable()->unique();
            $table->foreignId('requester_id');
            $table->foreignId('department_id')->nullable();
            $table->foreignId('assigned_department_id')->nullable();
            $table->foreignId('category_id');
            $table->string('title');
            $table->text('description')->nullable();
            $table->foreignId('priority_id')->nullable();
            $table->foreignId('impact_id')->nullable();
            $table->foreignId('urgency_id')->nullable();
            $table->foreignId('ticket_category_id')->nullable();
            $table->foreignId('status_id')->nullable();
            $table->json('payload')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('ticket_histories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('ticket_id');
            $table->foreignId('user_id');
            $table->foreignId('status_id')->nullable();
            $table->string('action')->nullable();
            $table->timestamps();
        });
        Schema::create('approvals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('request_id');
            $table->foreignId('approver_id');
            $table->string('status');
            $table->unsignedInteger('level');
            $table->timestamps();
        });
        Schema::create('menus', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('parent_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->integer('order')->default(0);
            $table->timestamps();
        });
        Schema::create('attachments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('request_id');
            $table->foreignId('uploaded_by');
            $table->string('file_name');
            $table->string('file_path');
            $table->string('mime_type')->nullable();
            $table->integer('size')->nullable();
            $table->string('attachment_type')->nullable();
            $table->timestamp('uploaded_at')->nullable();
            $table->timestamps();
        });
    }

    public static function requesterRoles(): array
    {
        return [['pelapor'], [\App\Support\ItAccess::ROLE]];
    }

    public function test_consumption_other_is_saved_for_public_and_logged_in_requests_and_printed(): void
    {
        $data = $this->otherConsumptionRequest();
        $user = User::create(['name' => 'Pemohon Lainnya', 'email' => 'lainnya@lrtjakarta.co.id', 'password' => 'secret', 'role' => 'pelapor']);
        $this->actingAs($user)->post(route('ticket.store'), $data)
            ->assertRedirect(route('ticket.konsumsi.create'))->assertSessionHasNoErrors();
        $data['submission_token'] = (string) Str::uuid();
        $this->post(route('public.ticket.konsumsi.store'), $data)
            ->assertRedirect(route('public.ticket.konsumsi.create'))->assertSessionHasNoErrors();

        $this->assertDatabaseCount('requests', 2);
        foreach (Ticket::all() as $ticket) {
            $this->assertSame('Lainnya', $ticket->payload['consumption_type']);
            $this->assertSame('Air mineral, buah potong & coffee botol', $ticket->payload['consumption_other']);
            $ticket->setRelation('requester', $user->setRelation('division', null));
            $ticket->setRelation('approvals', collect());
            $this->view('ticket.consumption-form', ['ticket' => $ticket, 'payload' => $ticket->payload, 'managerApproval' => null, 'closedHistory' => null])
                ->assertSee('Lainnya: Air mineral, buah potong &amp; coffee botol', false)
                ->assertSee('<span class="box"></span><span class="check-label">Coffee</span>', false);
        }
    }

    public function test_consumption_other_is_required_and_limited_in_public_and_logged_in_forms(): void
    {
        $data = $this->otherConsumptionRequest();
        $this->actingAs(User::create(['name' => 'Pemohon', 'email' => 'validasi@lrtjakarta.co.id', 'password' => 'secret', 'role' => 'pelapor']));
        foreach (['', str_repeat('x', 501)] as $other) {
            $data['payload']['consumption_other'] = $other;
            foreach (['ticket.store', 'public.ticket.konsumsi.store'] as $route) {
                $this->postJson(route($route), $data)->assertUnprocessable()->assertJsonValidationErrors('payload.consumption_other');
            }
        }
        $this->assertDatabaseCount('requests', 0);
    }

    public function test_regular_consumption_discards_stale_other_text_and_form_has_updated_choices(): void
    {
        $data = $this->otherConsumptionRequest();
        $data['payload']['consumption_type'] = 'Snack';
        $this->actingAs(User::create(['name' => 'Pemohon', 'email' => 'snack@lrtjakarta.co.id', 'password' => 'secret', 'role' => 'pelapor']));
        $this->post(route('ticket.store'), $data)->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('consumption_other', Ticket::firstOrFail()->payload);
        $this->get(route('ticket.konsumsi.create'))->assertOk()
            ->assertSee('value="Lainnya"', false)->assertSee('value="Snack + Makan"', false)
            ->assertDontSee('value="Makan + Coffee"', false)->assertDontSee('value="Snack + Makan + Coffee"', false);
    }

    private function otherConsumptionRequest(): array
    {
        config(['satset.ticket_email_notifications.enabled' => false]);
        $this->mock(SatsetInitialApprovalService::class, function (MockInterface $mock) {
            $mock->shouldReceive('start')->zeroOrMoreTimes();
        });
        $this->mock(LrtjSpacePortalSignatureService::class, function (MockInterface $mock) {
            $mock->shouldReceive('createRequesterSignature')->zeroOrMoreTimes()->andReturn(['portal_signature_id' => 'test-signature']);
        });
        $now = ['created_at' => now(), 'updated_at' => now()];
        $categoryId = DB::table('problem_categories')->insertGetId(['code' => 'KONSUMSI', 'name' => 'Permintaan Konsumsi', ...$now]);
        DB::table('ticket_categories')->insert(['code' => 'BUM', 'name' => 'Layanan BUM', ...$now]);
        DB::table('statuses')->insert(['name' => 'Open', ...$now]);
        foreach (['priorities', 'impacts', 'urgencies'] as $table) {
            DB::table($table)->insert(['name' => 'Medium', ...$now]);
        }

        return [
            'submission_token' => (string) Str::uuid(), 'request_type' => 'consumption', 'category_id' => $categoryId,
            'reporter_name' => 'Pemohon Lainnya', 'reporter_email' => 'lainnya@lrtjakarta.co.id',
            'payload' => [
                'activity_name' => 'Rapat Koordinasi', 'event_type' => 'Meeting', 'event_date' => '2026-12-01', 'event_end_date' => '2026-12-01',
                'start_time' => '09:00', 'end_time' => '10:00', 'location' => 'Ruang Rapat', 'participant_count' => 10,
                'consumption_type' => 'Lainnya', 'consumption_other' => 'Air mineral, buah potong & coffee botol',
            ],
        ];
    }

    public function test_consumption_sla_receipt_reporting_and_reopen_have_independent_clocks(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        $this->travelTo(\Carbon\Carbon::parse('2026-11-30T12:00:00+07:00'));
        $ticket = $this->consumptionSlaTicket();
        $this->post(route('ticket.consumption.flow', $ticket), ['workflow_status' => 'RECEIVED', 'consumption_received_at' => '2026-11-30T11:00'])
            ->assertSessionHasNoErrors();
        $ticket->refresh();
        $sla = app(\App\Services\ConsumptionSlaService::class)->snapshot($ticket);
        $this->assertSame(120.0, $sla['ga']['elapsed_minutes']);
        $this->assertSame(60.0, $sla['reporting']['elapsed_minutes']);
        $this->assertSame('running', $sla['reporting']['state']);
        $receivedAt = data_get($ticket->payload, 'consumption_sla.received_at');

        $this->travel(1)->hours();
        $this->post(route('ticket.consumption.flow', $ticket), ['workflow_status' => 'RECEIVED', 'consumption_received_at' => '2026-11-30T12:00'])->assertSessionHasNoErrors();
        $this->assertSame($receivedAt, data_get($ticket->fresh()->payload, 'consumption_sla.received_at'));
        $this->post(route('ticket.consumption.evidence', $ticket), ['accountability_bundle_file' => UploadedFile::fake()->create('bundle.pdf', 5, 'application/pdf')])
            ->assertSessionHasNoErrors();
        $ticket->refresh();
        $sla = app(\App\Services\ConsumptionSlaService::class)->snapshot($ticket);
        $this->assertSame('completed', $sla['reporting']['state']);
        $this->assertSame(120.0, $sla['reporting']['elapsed_minutes']);

        $this->travel(2)->hours();
        $this->post(route('ticket.consumption.flow', $ticket), ['workflow_status' => 'CLOSED'])->assertSessionHasNoErrors();
        $sla = app(\App\Services\ConsumptionSlaService::class)->snapshot($ticket->fresh());
        $this->assertSame(120.0, $sla['ga']['elapsed_minutes']);
        $this->assertSame(120.0, $sla['reporting']['elapsed_minutes']);
        $this->post(route('ticket.consumption.reopen', $ticket), ['reason' => 'Perbaiki laporan kegiatan'])->assertSessionHasNoErrors();
        $sla = app(\App\Services\ConsumptionSlaService::class)->snapshot($ticket->fresh());
        $this->assertSame(120.0, $sla['ga']['elapsed_minutes']);
        $this->assertSame('running', $sla['reporting']['state']);
        $this->assertSame(240.0, $sla['reporting']['elapsed_minutes']);
    }

    public function test_consumption_sla_rejects_impossible_receipt_and_report_without_receipt(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-11-30T12:00:00+07:00'));
        $ticket = $this->consumptionSlaTicket();
        foreach (['2026-11-30T08:00', '2026-12-01T08:00'] as $time) {
            $this->postJson(route('ticket.consumption.flow', $ticket), ['workflow_status' => 'RECEIVED', 'consumption_received_at' => $time])
                ->assertUnprocessable()->assertJsonValidationErrors('consumption_received_at');
        }
        $this->postJson(route('ticket.consumption.flow', $ticket), ['workflow_status' => 'REPORTED'])
            ->assertUnprocessable()->assertJsonValidationErrors('workflow_status');
        $this->assertNull(data_get($ticket->fresh()->payload, 'consumption_sla.received_at'));
        $this->assertDatabaseCount('ticket_histories', 0);
    }

    private function consumptionSlaTicket(): Ticket
    {
        $data = $this->otherConsumptionRequest();
        $this->mock(LrtjSpaceMobileNotificationService::class, function (MockInterface $mock) {
            $mock->shouldReceive('notifyTicketStatusChanged')->zeroOrMoreTimes();
        });
        foreach (['Closed', 'In Progress'] as $name) DB::table('statuses')->insert(['name' => $name]);
        $ga = User::create(['name' => 'Tim GA', 'email' => 'ga.sla@example.test', 'password' => 'secret', 'role' => 'ga']);
        $this->actingAs($ga);
        $payload = \App\Services\ConsumptionSlaService::initialize(['request_type' => 'consumption', 'workflow_status' => 'APPROVED_BY_BUM']);
        $payload = \App\Services\ConsumptionSlaService::stamp($payload, 'ga_started_at', \Carbon\Carbon::parse('2026-11-30T09:00:00+07:00'));

        return Ticket::withoutEvents(fn () => Ticket::create([
            'ticket_no' => 'KONSUMSI-SLA-001', 'requester_id' => $ga->id, 'category_id' => $data['category_id'],
            'title' => 'Rapat SLA', 'payload' => $payload, 'created_at' => now()->subDay(),
        ]));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('requesterRoles')]
    public function test_public_consumption_request_can_be_submitted_without_reason(string $requesterRole): void
    {
        Mail::fake();
        if (! Schema::hasTable('jobs')) {
            (require database_path('migrations/0001_01_01_000002_create_jobs_table.php'))->up();
        }
        if (! Schema::hasTable('notifications')) {
            (require database_path('migrations/2025_07_28_112236_create_notifications_table.php'))->up();
        }

        $now = ['created_at' => now(), 'updated_at' => now()];
        DB::table('priorities')->insert(['name' => 'Medium', ...$now]);
        DB::table('impacts')->insert(['name' => 'Medium', ...$now]);
        DB::table('urgencies')->insert(['name' => 'Medium', ...$now]);
        DB::table('statuses')->insert(['name' => 'Open', ...$now]);
        DB::table('problem_categories')->insert(['code' => 'KONSUMSI', 'name' => 'Permintaan Konsumsi', 'description' => null, ...$now]);
        DB::table('ticket_categories')->insert(['code' => 'BUM', 'name' => 'Layanan BUM', 'description' => null, ...$now]);

        $approver = User::create([
            'name' => 'Manager Pemohon',
            'email' => 'manager@example.test',
            'username' => 'manager',
            'phone' => '0',
            'role' => 'manager',
            'password' => 'secret',
        ]);

        User::create([
            'name' => 'Petugas GA', 'email' => 'ga@example.test', 'username' => 'ga',
            'phone' => '0', 'role' => 'ga', 'password' => 'secret',
        ]);
        foreach (['portal_signatures', 'approval_resolver', 'lrtj_space_notifications'] as $service) {
            config([
                "satset.{$service}.base_url" => 'https://portal.example.test',
                "satset.{$service}.shared_secret" => 'timing-test',
            ]);
        }
        config(['satset.lrtj_space_notifications.enabled' => true]);
        Http::preventStrayRequests();
        Http::fake([
            'portal.example.test/api/v1/signatures' => Http::response(['data' => ['signature' => [
                'portal_signature_id' => 'signature-requester',
                'portal_signature_url' => 'https://portal.example.test/signatures/requester',
            ]]]),
            'portal.example.test/api/v1/approval/resolve' => Http::response([
                'data' => ['steps' => [['approver' => $approver->only(['email', 'name'])]]],
            ]),
            'portal.example.test/api/mobile/v1/satset/notifications' => Http::response(['ok' => true]),
        ]);

        $submissionToken = (string) Str::uuid();
        $requestData = [
            'submission_token' => $submissionToken,
            'reporter_name' => 'Pemohon Konsumsi',
            'reporter_email' => 'pemohon@lrtjakarta.co.id',
            'payload' => [
                'activity_name' => 'Meeting Evaluasi',
                'event_type' => 'Meeting',
                'event_date' => now()->addDay()->format('Y-m-d'),
                'event_end_date' => now()->addMonth()->addDay()->format('Y-m-d'),
                'start_time' => '09:00',
                'end_time' => '11:00',
                'location' => 'Ruang Rapat Utama',
                'participant_count' => 12,
                'consumption_type' => 'Makan + Coffee',
            ],
        ];

        $invalidDomainResponse = $this->from(route('public.ticket.konsumsi.create'))
            ->post(route('public.ticket.konsumsi.store'), [
                ...$requestData,
                'submission_token' => (string) Str::uuid(),
                'reporter_email' => 'pemohon@gmail.com',
            ]);

        $invalidDomainResponse->assertRedirect(route('public.ticket.konsumsi.create'))
            ->assertSessionHasErrors([
                'reporter_email' => 'Email harus menggunakan domain @lrtjakarta.co.id.',
            ]);
        $this->assertSame(0, DB::table('requests')->count());

        $invalidDateResponse = $this->from(route('public.ticket.konsumsi.create'))
            ->post(route('public.ticket.konsumsi.store'), [
                ...$requestData,
                'submission_token' => (string) Str::uuid(),
                'payload' => [
                    ...$requestData['payload'],
                    'event_end_date' => now()->format('Y-m-d'),
                ],
            ]);

        $invalidDateResponse->assertRedirect(route('public.ticket.konsumsi.create'))
            ->assertSessionHasErrors(['payload.event_end_date']);
        $this->assertSame(0, DB::table('requests')->count());

        $response = $this->post(route('public.ticket.konsumsi.store'), $requestData);

        $response->assertRedirect(route('public.ticket.konsumsi.create'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');
        $timing = $response->headers->get('Server-Timing');
        $this->assertStringContainsString('portal_qr;dur=', $timing);
        $this->assertStringContainsString('portal_approval;dur=', $timing);
        $this->assertMatchesRegularExpression('/notification_enqueue;dur=[\d.]+;desc="4 calls"/', $timing);
        $this->assertStringNotContainsString('portal_notification', $timing);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/satset/notifications'));
        $this->assertSame(4, DB::table('jobs')->where('queue', GaSubmissionDelivery::QUEUE)->count());
        $this->assertDatabaseCount('notifications', 4);

        $ticket = DB::table('requests')->first();
        $this->assertNotNull($ticket);
        $payload = json_decode($ticket->payload, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('Meeting Evaluasi', $payload['activity_name']);
        $this->assertSame($requestData['payload']['event_end_date'], $payload['event_end_date']);
        $this->assertArrayNotHasKey('request_reason', $payload);
        $this->assertDatabaseHas('approvals', ['request_id' => $ticket->id, 'approver_id' => $approver->id]);

        $duplicateResponse = $this->post(route('public.ticket.konsumsi.store'), $requestData);

        $duplicateResponse->assertRedirect(route('public.ticket.konsumsi.create'))
            ->assertSessionHas('success', fn (string $message) => str_contains($message, 'sudah tercatat'));
        $this->assertStringNotContainsString('portal_qr', $duplicateResponse->headers->get('Server-Timing'));
        $this->assertSame(1, DB::table('requests')->where('submission_token', $submissionToken)->count());
        $this->assertSame(1, DB::table('ticket_histories')->where('ticket_id', $ticket->id)->count());
        $this->assertSame(1, DB::table('approvals')->where('request_id', $ticket->id)->count());
        $this->assertSame(4, DB::table('jobs')->where('queue', GaSubmissionDelivery::QUEUE)->count());
        $this->artisan('queue:work', [
            'connection' => GaSubmissionDelivery::CONNECTION,
            '--queue' => GaSubmissionDelivery::QUEUE,
            '--sleep' => 0,
            '--stop-when-empty' => true,
        ])->assertSuccessful();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        Http::assertSentCount(6);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/satset/notifications')
            && $request['event_type'] === 'ticket_approval_requested' && $request['recipient_email'] === $approver->email);
        $this->assertDatabaseCount('notifications', 4);

        config(['satset.ticket_email_notifications.enabled' => true]);
        $reporter = User::where('email', $requestData['reporter_email'])->firstOrFail();
        $reporter->update(['role' => $requesterRole]);
        $loggedInResponse = $this->actingAs($reporter)->post(route('ticket.store'), [
            'submission_token' => (string) Str::uuid(),
            'request_type' => 'consumption',
            'category_id' => $ticket->category_id,
            'ticket_category_id' => $ticket->ticket_category_id,
            'priority_id' => $ticket->priority_id,
            'impact_id' => $ticket->impact_id,
            'urgency_id' => $ticket->urgency_id,
            'payload' => [
                ...$requestData['payload'],
                'activity_name' => 'Pelatihan Tujuh Hari',
            ],
        ]);

        $loggedInResponse->assertRedirect(route('ticket.konsumsi.create'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');
        $this->assertSame(2, DB::table('requests')->count());
        $loggedInPayload = json_decode(DB::table('requests')->latest('id')->value('payload'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($requestData['payload']['event_date'], $loggedInPayload['event_date']);
        $this->assertSame($requestData['payload']['event_end_date'], $loggedInPayload['event_end_date']);
        Mail::assertNothingSent();
        Mail::assertQueued(TicketCreated::class, fn (TicketCreated $mail) => $mail->hasTo($reporter->email)
            && $mail->connection === GaSubmissionDelivery::CONNECTION && $mail->queue === GaSubmissionDelivery::QUEUE);
    }

    public function test_team_ga_requests_requiring_approval_wait_for_manager(): void
    {
        config()->set('satset.approval_resolver.direct_ga_requester_emails', [
            'teamga@lrtjakarta.co.id',
        ]);

        $now = ['created_at' => now(), 'updated_at' => now()];
        $categoryId = DB::table('problem_categories')->insertGetId([
            'code' => 'KONSUMSI',
            'name' => 'Permintaan Konsumsi',
            'description' => null,
            ...$now,
        ]);
        $statusId = DB::table('statuses')->insertGetId(['name' => 'Open', ...$now]);

        $requester = User::create([
            'name' => 'Team GA',
            'email' => 'teamga@lrtjakarta.co.id',
            'username' => 'teamga',
            'phone' => '0',
            'role' => 'ga',
            'password' => 'secret',
        ]);
        $gaApprover = User::create([
            'name' => 'Kepala Bagian Umum',
            'email' => 'ga.head@lrtjakarta.co.id',
            'username' => 'ga.head',
            'phone' => '0',
            'role' => 'manager',
            'password' => 'secret',
        ]);

        $resolver = $this->mock(LrtjSpaceApprovalResolverService::class, function (MockInterface $mock) use ($gaApprover): void {
            $mock->shouldReceive('resolveFirstApprover')->twice()->andReturn($gaApprover);
        });
        $notifications = $this->mock(LrtjSpaceMobileNotificationService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('notifyApprovalRequested')->twice();
            $mock->shouldReceive('notifyTicketCreated')->zeroOrMoreTimes();
            $mock->shouldReceive('notifyTicketStatusChanged')->zeroOrMoreTimes();
        });
        $service = new SatsetInitialApprovalService($resolver, $notifications);

        $consumption = Ticket::create([
            'ticket_no' => 'KONSUMSI-TEAM-GA',
            'requester_id' => $requester->id,
            'category_id' => $categoryId,
            'title' => 'Permintaan Konsumsi Team GA',
            'status_id' => $statusId,
            'payload' => [
                'request_type' => 'consumption',
                'workflow_status' => 'WAITING_MANAGER_APPROVAL',
                'reporter_email' => 'teamga@lrtjakarta.co.id',
            ],
        ]);

        $approval = $service->create($consumption);

        $this->assertNotNull($approval);
        $this->assertSame(1, (int) $approval->level);
        $this->assertSame($gaApprover->id, (int) $approval->approver_id);
        $this->assertSame('WAITING_MANAGER_APPROVAL', data_get($consumption->fresh()->payload, 'workflow_status'));

        $atk = Ticket::create([
            'ticket_no' => 'ATK-TEAM-GA',
            'requester_id' => $requester->id,
            'category_id' => $categoryId,
            'title' => 'Permintaan ATK Team GA',
            'status_id' => $statusId,
            'payload' => [
                'request_type' => 'atk_rtk',
                'workflow_status' => 'WAITING_MANAGER_APPROVAL',
                'reporter_email' => 'teamga@lrtjakarta.co.id',
            ],
        ]);

        $this->assertSame(1, (int) $service->create($atk)->level);
        $this->assertSame('WAITING_MANAGER_APPROVAL', data_get($atk->fresh()->payload, 'workflow_status'));
    }

    public function test_team_ga_public_consumption_skips_portal_requester_lookup(): void
    {
        config()->set('satset.approval_resolver.direct_ga_requester_emails', [
            'teamga@lrtjakarta.co.id',
        ]);

        $now = ['created_at' => now(), 'updated_at' => now()];
        DB::table('priorities')->insert(['name' => 'Medium', ...$now]);
        DB::table('impacts')->insert(['name' => 'Medium', ...$now]);
        DB::table('urgencies')->insert(['name' => 'Medium', ...$now]);
        DB::table('statuses')->insert(['name' => 'Open', ...$now]);
        DB::table('problem_categories')->insert([
            'code' => 'KONSUMSI',
            'name' => 'Permintaan Konsumsi',
            'description' => null,
            ...$now,
        ]);
        DB::table('ticket_categories')->insert([
            'code' => 'BUM',
            'name' => 'Layanan BUM',
            'description' => null,
            ...$now,
        ]);

        $gaApprover = User::create([
            'name' => 'Kepala Bagian Umum',
            'email' => 'ga.head@lrtjakarta.co.id',
            'username' => 'ga.head',
            'phone' => '0',
            'role' => 'manager',
            'password' => 'secret',
        ]);

        $this->mock(LrtjSpacePortalSignatureService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('createRequesterSignature')->once()->andReturnNull();
        });
        $this->mock(LrtjSpaceApprovalResolverService::class, function (MockInterface $mock) use ($gaApprover): void {
            $mock->shouldReceive('resolveFirstApprover')->once()->andReturn($gaApprover);
            $mock->shouldNotReceive('resolveRequester');
        });
        $this->mock(LrtjSpaceMobileNotificationService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('notifyTicketCreated')->zeroOrMoreTimes();
            $mock->shouldReceive('notifyTicketStatusChanged')->zeroOrMoreTimes();
            $mock->shouldReceive('notifyApprovalRequested')->once();
        });

        $response = $this->post(route('public.ticket.konsumsi.store'), [
            'submission_token' => (string) Str::uuid(),
            'reporter_name' => 'Team GA',
            'reporter_email' => 'teamga@lrtjakarta.co.id',
            'payload' => [
                'activity_name' => 'Koordinasi GA',
                'event_type' => 'Meeting',
                'event_date' => now()->addDay()->format('Y-m-d'),
                'event_end_date' => now()->addDay()->format('Y-m-d'),
                'start_time' => '09:00',
                'end_time' => '11:00',
                'location' => 'Ruang GA',
                'participant_count' => 5,
                'consumption_type' => 'Snack',
            ],
        ]);

        $response->assertRedirect(route('public.ticket.konsumsi.create'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $ticket = Ticket::where('requester_id', User::where('email', 'teamga@lrtjakarta.co.id')->value('id'))->firstOrFail();
        $this->assertSame('WAITING_MANAGER_APPROVAL', data_get($ticket->payload, 'workflow_status'));
        $this->assertDatabaseHas('approvals', [
            'request_id' => $ticket->id,
            'approver_id' => $gaApprover->id,
            'level' => 1,
            'status' => 'Pending',
        ]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('requesterRoles')]
    public function test_atk_submission_returns_ticket_number_before_portal_approval_qr_and_notifications(string $requesterRole): void
    {
        config(['satset.portal_signatures.shared_secret' => 'atk-qr-test']);
        if (! Schema::hasTable('jobs')) {
            (require database_path('migrations/0001_01_01_000002_create_jobs_table.php'))->up();
        }
        $now = ['created_at' => now(), 'updated_at' => now()];
        $priorityId = DB::table('priorities')->insertGetId(['name' => 'Medium', ...$now]);
        $impactId = DB::table('impacts')->insertGetId(['name' => 'Medium', ...$now]);
        $urgencyId = DB::table('urgencies')->insertGetId(['name' => 'Medium', ...$now]);
        DB::table('statuses')->insert(['name' => 'Open', ...$now]);
        $categoryId = DB::table('problem_categories')->insertGetId([
            'code' => 'ATKRTK',
            'name' => 'Permintaan ATK/RTK',
            'description' => null,
            ...$now,
        ]);
        $ticketCategoryId = DB::table('ticket_categories')->insertGetId([
            'code' => 'BUM',
            'name' => 'Layanan BUM',
            'description' => null,
            ...$now,
        ]);
        $itemId = DB::table('consumable_items')->insertGetId([
            'code' => 'I.45',
            'name' => 'Lakban Bening Besar',
            'large_uom' => 'pack',
            'small_uom' => 'pcs',
            'conversion_qty' => 6,
            'unit_price' => 8800,
            'small_stock' => 10,
            'current_stock' => 2,
            'is_active' => true,
            ...$now,
        ]);
        $requester = User::create([
            'name' => 'Pemohon ATK',
            'email' => 'pemohon.atk@lrtjakarta.co.id',
            'username' => 'pemohon.atk',
            'phone' => '0',
            'role' => $requesterRole,
            'password' => 'secret',
        ]);

        $approver = User::create([
            'name' => 'Atasan ATK', 'email' => 'atasan.atk@lrtjakarta.co.id',
            'username' => 'atasan.atk', 'phone' => '0', 'role' => 'manager', 'password' => 'secret',
        ]);
        $signatures = $this->mock(LrtjSpacePortalSignatureService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('createRequesterSignature')->twice()->andReturn([
                'portal_signature_id' => 'atk-requester-qr',
                'portal_signature_url' => 'https://portal.example.test/verify/atk-requester',
            ]);
        });
        $resolver = $this->mock(LrtjSpaceApprovalResolverService::class, function (MockInterface $mock) use ($approver): void {
            $mock->shouldReceive('resolveFirstApprover')->once()->andReturn($approver);
        });
        $notifications = $this->mock(LrtjSpaceMobileNotificationService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('notifyTicketCreated')->withArgs(fn (Ticket $ticket, bool $background) => $background)->twice();
            $mock->shouldReceive('notifyTicketStatusChanged')->zeroOrMoreTimes();
            $mock->shouldReceive('notifyApprovalRequested')->once();
        });

        $data = [
            'submission_token' => (string) Str::uuid(),
            'request_type' => 'atk_rtk',
            'category_id' => $categoryId,
            'ticket_category_id' => $ticketCategoryId,
            'priority_id' => $priorityId,
            'impact_id' => $impactId,
            'urgency_id' => $urgencyId,
            'payload' => [
                'request_subject' => 'Permintaan Lakban',
                'item_type' => 'ATK',
                'items' => [['item_id' => $itemId, 'quantity' => 1]],
                'needed_date' => now()->addDay()->format('Y-m-d'),
                'delivery_location' => 'MCC',
                'recipient_pic' => 'Budi PIC MCC',
            ],
        ];

        $response = $this->actingAs($requester)->postJson(route('ticket.store'), $data)->assertCreated();

        $ticket = Ticket::where('requester_id', $requester->id)->firstOrFail();
        $response->assertJsonPath('ticket_no', $ticket->ticket_no)->assertJsonPath('detail_url', route('ticket.show', $ticket));
        $this->assertSame('Budi PIC MCC', data_get($ticket->payload, 'recipient_pic'));
        $this->assertNull(data_get($ticket->payload, 'portal_signatures.requester'));
        $this->assertDatabaseMissing('approvals', ['request_id' => $ticket->id]);

        $this->postJson(route('ticket.store'), $data)->assertOk()->assertJsonPath('ticket_no', $ticket->ticket_no);
        $this->post(route('ticket.store'), $data)->assertRedirect(route('ticket.atk-rtk.create'));
        $this->assertDatabaseCount('jobs', 2);

        config(['bum.atk_rtk_manager_approval_threshold' => 8000]);
        $public = $this->postJson(route('public.ticket.atk-rtk.store'), array_replace($data, [
            'submission_token' => (string) Str::uuid(),
            'reporter_name' => $requester->name,
            'reporter_email' => $requester->email,
        ]))->assertCreated()->assertJsonPath('detail_url', null);
        $publicTicket = Ticket::where('ticket_no', $public->json('ticket_no'))->firstOrFail();
        $public->assertJsonPath('message', 'Permintaan ATK/RTK berhasil disimpan. Satset sedang mencari atasan dari Portal.');
        $this->assertSame(SatsetInitialApprovalService::QUEUED, data_get($publicTicket->payload, 'manager_approval_setup'));
        $this->assertDatabaseMissing('approvals', ['request_id' => $publicTicket->id]);
        $this->assertDatabaseCount('jobs', 5);
        $timing = $public->headers->get('Server-Timing');
        foreach (['satset_sql', 'queue_check', 'ticket_persist', 'approval_enqueue', 'qr_enqueue', 'ticket_notification_enqueue'] as $metric) {
            $this->assertStringContainsString($metric.';dur=', $timing);
        }
        $this->assertStringNotContainsString('portal_approval', $timing);
        $resolver->shouldNotHaveReceived('resolveFirstApprover');
        $signatures->shouldNotHaveReceived('createRequesterSignature');
        $notifications->shouldNotHaveReceived('notifyTicketCreated');

        $ticket->updateQuietly(['payload' => array_replace($ticket->payload, ['bum_note' => 'Perubahan setelah submit'])]);
        $this->assertSame(1, DB::table('jobs')->where('queue', GaSubmissionDelivery::APPROVAL_QUEUE)->count());
        $this->artisan('queue:work', [
            'connection' => GaSubmissionDelivery::CONNECTION,
            '--queue' => GaSubmissionDelivery::APPROVAL_QUEUE.','.GaSubmissionDelivery::QUEUE,
            '--sleep' => 0,
            '--stop-when-empty' => true,
        ])->assertSuccessful();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertDatabaseHas('approvals', ['request_id' => $publicTicket->id, 'approver_id' => $approver->id, 'status' => 'Pending']);
        $this->assertNull(data_get($publicTicket->fresh()->payload, 'manager_approval_setup'));
        $this->assertSame('Perubahan setelah submit', data_get($ticket->fresh()->payload, 'bum_note'));
        foreach ([$ticket, $publicTicket] as $created) {
            $this->assertSame('atk-requester-qr', data_get($created->fresh()->payload, 'portal_signatures.requester.portal_signature_id'));
        }
    }

    public function test_atk_approval_lookup_can_be_retried_without_resubmitting_the_ticket(): void
    {
        if (! Schema::hasTable('jobs')) {
            (require database_path('migrations/0001_01_01_000002_create_jobs_table.php'))->up();
        }

        $requester = User::create(['name' => 'Pemohon', 'email' => 'pemohon@example.test', 'password' => 'secret']);
        $approver = User::create(['name' => 'Atasan', 'email' => 'atasan@example.test', 'password' => 'secret']);
        $ticket = Ticket::withoutEvents(fn () => Ticket::create([
            'ticket_no' => 'ATKRTK-RETRY',
            'requester_id' => $requester->id,
            'category_id' => 1,
            'title' => 'Permintaan ATK/RTK',
            'payload' => ['request_type' => 'atk_rtk', 'workflow_status' => 'WAITING_MANAGER_APPROVAL'],
        ]));
        $this->mock(LrtjSpaceApprovalResolverService::class, function (MockInterface $mock) use ($approver): void {
            $mock->shouldReceive('resolveFirstApprover')->once()->andReturn($approver);
        });
        $this->mock(LrtjSpaceMobileNotificationService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('notifyApprovalRequested')->once();
            $mock->shouldReceive('notifyTicketStatusChanged')->zeroOrMoreTimes();
        });

        DB::transaction(fn () => app(SatsetInitialApprovalService::class)->start($ticket));
        $job = app('queue')->connection(GaSubmissionDelivery::CONNECTION)->pop(GaSubmissionDelivery::APPROVAL_QUEUE);
        $job->fail(new \RuntimeException('Portal tidak dapat dihubungi.'));
        $this->assertSame(SatsetInitialApprovalService::FAILED, data_get($ticket->fresh()->payload, 'manager_approval_setup'));

        $url = route('ticket.approvals.sync-manager', $ticket);
        $this->actingAs($approver)->post($url)->assertForbidden();
        $this->actingAs($requester)->post($url)->assertRedirect(route('ticket.show', $ticket))
            ->assertSessionHas('success', 'Pencarian atasan dari Portal dijadwalkan ulang.');
        $this->assertDatabaseCount('jobs', 1);
        $this->assertSame(SatsetInitialApprovalService::QUEUED, data_get($ticket->fresh()->payload, 'manager_approval_setup'));

        $this->artisan('queue:work', [
            'connection' => GaSubmissionDelivery::CONNECTION,
            '--queue' => GaSubmissionDelivery::APPROVAL_QUEUE,
            '--sleep' => 0,
            '--stop-when-empty' => true,
        ])->assertSuccessful();
        $this->assertDatabaseHas('approvals', ['request_id' => $ticket->id, 'approver_id' => $approver->id]);
        $this->assertDatabaseCount('requests', 1);
        $this->assertNull(data_get($ticket->fresh()->payload, 'manager_approval_setup'));
    }

    public function test_requester_can_resolve_a_queued_manager_when_the_worker_is_unavailable(): void
    {
        if (! Schema::hasTable('jobs')) {
            (require database_path('migrations/0001_01_01_000002_create_jobs_table.php'))->up();
        }
        $requester = User::create(['name' => 'Pemohon', 'email' => 'pemohon@example.test', 'password' => 'secret']);
        $other = User::create(['name' => 'Lain', 'email' => 'lain@example.test', 'password' => 'secret']);
        $approver = User::create(['name' => 'Atasan', 'email' => 'atasan@example.test', 'password' => 'secret']);
        $ticket = Ticket::withoutEvents(fn () => Ticket::create([
            'ticket_no' => 'ATKRTK-RECOVER',
            'requester_id' => $requester->id,
            'category_id' => 1,
            'title' => 'Permintaan ATK/RTK',
            'payload' => ['request_type' => 'atk_rtk', 'workflow_status' => 'WAITING_MANAGER_APPROVAL'],
        ]));
        $this->mock(LrtjSpaceApprovalResolverService::class, function (MockInterface $mock) use ($approver): void {
            $mock->shouldReceive('resolveFirstApprover')->once()->andReturn($approver);
        });
        $this->mock(LrtjSpaceMobileNotificationService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('notifyApprovalRequested')->once();
        });
        DB::transaction(fn () => app(SatsetInitialApprovalService::class)->start($ticket));
        $statusUrl = route('ticket.approvals.manager-status', $ticket);
        $syncUrl = route('ticket.approvals.sync-manager', $ticket);
        $this->actingAs($other)->getJson($statusUrl)->assertForbidden();
        $this->post($syncUrl)->assertForbidden();
        $this->actingAs($requester)->getJson($statusUrl)->assertOk()
            ->assertJsonPath('setup', SatsetInitialApprovalService::QUEUED);
        $this->post($syncUrl)->assertRedirect(route('ticket.show', $ticket))
            ->assertSessionHas('success', 'Atasan berhasil disinkronkan. Status tiket diperbarui.');
        $this->getJson($statusUrl)->assertOk()->assertJsonPath('setup', null)
            ->assertJsonPath('workflow_status', 'WAITING_MANAGER_APPROVAL');
        $this->artisan('queue:work', [
            'connection' => GaSubmissionDelivery::CONNECTION,
            '--queue' => GaSubmissionDelivery::APPROVAL_QUEUE,
            '--sleep' => 0,
            '--stop-when-empty' => true,
        ])->assertSuccessful();
        $this->assertDatabaseCount('approvals', 1);
        $this->assertDatabaseHas('approvals', ['request_id' => $ticket->id, 'approver_id' => $approver->id, 'status' => 'Pending']);
    }

    public function test_public_ga_report_attachment_is_saved_and_can_be_viewed(): void
    {
        Mail::fake();
        Storage::fake('public');

        $now = ['created_at' => now(), 'updated_at' => now()];
        DB::table('priorities')->insert(['name' => 'Medium', ...$now]);
        DB::table('impacts')->insert(['name' => 'Medium', ...$now]);
        DB::table('urgencies')->insert(['name' => 'Medium', ...$now]);
        DB::table('statuses')->insert(['name' => 'Open', ...$now]);
        DB::table('problem_categories')->insert(['code' => 'GAQR', 'name' => 'GA Permintaan dan Temuan', 'description' => null, ...$now]);
        DB::table('ticket_categories')->insert(['code' => 'BUM', 'name' => 'Layanan BUM', 'description' => null, ...$now]);

        $file = UploadedFile::fake()->createWithContent(
            'kondisi-dinding.png',
            base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=')
        );

        $requestWithoutAttachment = [
            'submission_token' => (string) Str::uuid(),
            'reporter_name' => 'Pelapor Tanpa Bukti',
            'reporter_email' => 'tanpa.bukti@lrtjakarta.co.id',
            'payload' => [
                'report_type' => 'Temuan',
                'location' => 'Lantai 5',
                'description' => 'Dinding perlu dicat ulang.',
            ],
        ];

        $this->from(route('public.ticket.ga-permintaan-temuan.create'))
            ->post(route('public.ticket.ga-permintaan-temuan.store'), $requestWithoutAttachment)
            ->assertRedirect(route('public.ticket.ga-permintaan-temuan.create'))
            ->assertSessionHasErrors([
                'evidence_file' => 'Bukti foto atau dokumen wajib dilampirkan.',
            ]);
        $this->assertSame(0, DB::table('requests')->count());

        $response = $this->post(route('public.ticket.ga-permintaan-temuan.store'), [
            'submission_token' => (string) Str::uuid(),
            'reporter_name' => 'Pelapor GA',
            'reporter_email' => 'pelapor.ga@lrtjakarta.co.id',
            'payload' => [
                'report_type' => 'Temuan',
                'location' => 'Lantai 5',
                'detail_location' => 'Ruang Audit Internal',
                'description' => 'Dinding perlu dicat ulang.',
                'expected_action' => 'Pengecatan ulang',
                'reporter_phone' => '08123456789',
            ],
            'evidence_file' => $file,
        ]);

        $response->assertRedirect(route('public.ticket.ga-permintaan-temuan.create'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $ticket = \App\Models\Master\Ticket::query()->firstOrFail();
        $attachment = \App\Models\Master\Attachment::query()->firstOrFail();

        $this->assertSame($ticket->id, $attachment->request_id);
        $this->assertSame('ga_report_evidence', $attachment->attachment_type);
        $this->assertSame('kondisi-dinding.png', $attachment->file_name);
        Storage::disk('public')->assertExists($attachment->file_path);

        $reporter = User::where('email', 'pelapor.ga@lrtjakarta.co.id')->firstOrFail();
        $this->actingAs($reporter)
            ->get(route('ticket.attachments.show', [$ticket, $attachment]))
            ->assertOk()
            ->assertHeader('content-disposition', 'inline; filename=kondisi-dinding.png');

        Mail::assertNothingSent();

        $this->actingAs($reporter)
            ->from(route('ticket.ga-permintaan-temuan.create'))
            ->post(route('ticket.store'), [
                ...$requestWithoutAttachment,
                'submission_token' => (string) Str::uuid(),
                'request_type' => 'ga_request_finding',
                'category_id' => $ticket->category_id,
                'ticket_category_id' => $ticket->ticket_category_id,
                'priority_id' => $ticket->priority_id,
                'impact_id' => $ticket->impact_id,
                'urgency_id' => $ticket->urgency_id,
            ])
            ->assertRedirect(route('ticket.ga-permintaan-temuan.create'))
            ->assertSessionHasErrors([
                'evidence_file' => 'Bukti foto atau dokumen wajib dilampirkan.',
            ]);
        $this->assertSame(1, DB::table('requests')->count());
    }

    public function test_ga_team_can_reopen_closed_consumption_ticket_with_reason(): void
    {
        $now = ['created_at' => now(), 'updated_at' => now()];
        $openStatus = DB::table('statuses')->insertGetId(['name' => 'Open', ...$now]);
        $closedStatus = DB::table('statuses')->insertGetId(['name' => 'Closed', ...$now]);
        $categoryId = DB::table('problem_categories')->insertGetId([
            'code' => 'KONSUMSI',
            'name' => 'Permintaan Konsumsi',
            'description' => null,
            ...$now,
        ]);
        $ticketCategoryId = DB::table('ticket_categories')->insertGetId([
            'code' => 'BUM',
            'name' => 'Layanan BUM',
            'description' => null,
            ...$now,
        ]);

        $requester = User::create([
            'name' => 'Pemohon Konsumsi',
            'email' => 'pemohon.reopen@lrtjakarta.co.id',
            'username' => 'pemohon.reopen',
            'phone' => '0',
            'role' => 'user',
            'password' => 'secret',
        ]);
        $gaOfficer = User::create([
            'name' => 'Petugas GA',
            'email' => 'ga.reopen@lrtjakarta.co.id',
            'username' => 'ga.reopen',
            'phone' => '0',
            'role' => 'ga',
            'password' => 'secret',
        ]);
        $ticket = \App\Models\Master\Ticket::create([
            'ticket_no' => 'KONSUMSI-REOPEN-001',
            'requester_id' => $requester->id,
            'category_id' => $categoryId,
            'ticket_category_id' => $ticketCategoryId,
            'status_id' => $closedStatus,
            'title' => 'Permintaan konsumsi rapat',
            'payload' => [
                'request_type' => 'consumption',
                'workflow_status' => 'CLOSED',
                'consumption_type' => 'Snack + Makan + Coffee',
            ],
            'resolved_at' => now(),
            'closed_at' => now(),
        ]);

        $this->mock(LrtjSpaceMobileNotificationService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('notifyTicketStatusChanged')->once();
        });

        $this->actingAs($gaOfficer)
            ->from(route('ticket.show', $ticket))
            ->post(route('ticket.consumption.reopen', $ticket), [
                'reason' => 'Dokumen pertanggungjawaban perlu diperbaiki.',
            ])
            ->assertRedirect(route('ticket.show', $ticket))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Tiket konsumsi berhasil dibuka kembali.');

        $ticket->refresh();
        $this->assertSame($openStatus, $ticket->status_id);
        $this->assertSame('REOPENED', data_get($ticket->payload, 'workflow_status'));
        $this->assertSame('Dokumen pertanggungjawaban perlu diperbaiki.', data_get($ticket->payload, 'reopen_reason'));
        $this->assertNull($ticket->resolved_at);
        $this->assertNull($ticket->closed_at);
        $this->assertDatabaseHas('ticket_histories', [
            'ticket_id' => $ticket->id,
            'user_id' => $gaOfficer->id,
            'status_id' => $openStatus,
            'action' => 'Tiket konsumsi dibuka kembali. Alasan: Dokumen pertanggungjawaban perlu diperbaiki.',
        ]);
    }

    public function test_approver_still_sees_ticket_after_approval_is_completed(): void
    {
        $now = ['created_at' => now(), 'updated_at' => now()];
        $categoryId = DB::table('problem_categories')->insertGetId([
            'code' => 'KONSUMSI',
            'name' => 'Permintaan Konsumsi',
            'description' => null,
            ...$now,
        ]);
        $statusId = DB::table('statuses')->insertGetId(['name' => 'Closed', ...$now]);
        $requester = User::create([
            'name' => 'Pemohon Approval',
            'email' => 'pemohon.approval@lrtjakarta.co.id',
            'username' => 'pemohon.approval',
            'role' => 'user',
            'password' => 'secret',
        ]);
        $approver = User::create([
            'name' => 'Atasan Approver',
            'email' => 'atasan.approval@lrtjakarta.co.id',
            'username' => 'atasan.approval',
            'role' => 'user',
            'password' => 'secret',
        ]);

        $approvedTicket = Ticket::create([
            'ticket_no' => 'TCK-APPROVED-VISIBLE',
            'requester_id' => $requester->id,
            'category_id' => $categoryId,
            'status_id' => $statusId,
            'title' => 'Tiket yang sudah disetujui',
            'payload' => [
                'request_type' => 'consumption',
                'workflow_status' => 'CLOSED',
            ],
        ]);
        $unrelatedTicket = Ticket::create([
            'ticket_no' => 'TCK-UNRELATED-HIDDEN',
            'requester_id' => $requester->id,
            'category_id' => $categoryId,
            'status_id' => $statusId,
            'title' => 'Tiket tanpa relasi approver',
            'payload' => [
                'request_type' => 'consumption',
                'workflow_status' => 'CLOSED',
            ],
        ]);
        DB::table('approvals')->insert([
            'request_id' => $approvedTicket->id,
            'approver_id' => $approver->id,
            'status' => 'approved',
            'level' => 1,
            ...$now,
        ]);

        $this->actingAs($approver);
        $view = app(\App\Http\Controllers\Master\TicketController::class)
            ->ticketsIndex(\Illuminate\Http\Request::create('/ticket/tiket-saya', 'GET'));
        $visibleTicketNumbers = $view->getData()['tickets']->getCollection()->pluck('ticket_no');

        $this->assertTrue($visibleTicketNumbers->contains($approvedTicket->ticket_no));
        $this->assertFalse($visibleTicketNumbers->contains($unrelatedTicket->ticket_no));
        $this->assertTrue(\App\Support\TicketAccess::canView($approver, $approvedTicket));
        $this->assertFalse(\App\Support\TicketAccess::canView($approver, $unrelatedTicket));
        $this->assertStringContainsString('Approval Saya', view('partials.sidebar')->render());
    }

    public function test_requester_can_sync_pending_manager_approval_from_portal(): void
    {
        $now = ['created_at' => now(), 'updated_at' => now()];
        $openStatus = DB::table('statuses')->insertGetId(['name' => 'Open', ...$now]);
        $categoryId = DB::table('problem_categories')->insertGetId([
            'code' => 'KONSUMSI',
            'name' => 'Permintaan Konsumsi',
            'description' => null,
            ...$now,
        ]);

        $requester = User::create([
            'name' => 'Pemohon',
            'email' => 'pemohon.sync@lrtjakarta.co.id',
            'role' => 'user',
            'password' => 'secret',
        ]);
        $oldApprover = User::create([
            'name' => 'Atasan A',
            'email' => 'atasan.a@lrtjakarta.co.id',
            'role' => 'manager',
            'password' => 'secret',
        ]);
        $newApprover = User::create([
            'name' => 'Atasan B',
            'email' => 'atasan.b@lrtjakarta.co.id',
            'role' => 'manager',
            'password' => 'secret',
        ]);

        $ticket = \App\Models\Master\Ticket::create([
            'ticket_no' => 'KONSUMSI-SYNC-001',
            'requester_id' => $requester->id,
            'category_id' => $categoryId,
            'status_id' => $openStatus,
            'title' => 'Permintaan konsumsi',
            'payload' => [
                'request_type' => 'consumption',
                'workflow_status' => 'WAITING_MANAGER_APPROVAL',
                'supervisor_id' => $oldApprover->id,
                'supervisor_name' => $oldApprover->name,
            ],
        ]);
        $approvalId = DB::table('approvals')->insertGetId([
            'request_id' => $ticket->id,
            'approver_id' => $oldApprover->id,
            'status' => 'Pending',
            'level' => 1,
            ...$now,
        ]);

        $this->mock(LrtjSpaceApprovalResolverService::class, function (MockInterface $mock) use ($ticket, $newApprover): void {
            $mock->shouldReceive('resolveFirstApprover')
                ->once()
                ->withArgs(fn ($resolvedTicket) => (int) $resolvedTicket->id === (int) $ticket->id)
                ->andReturn($newApprover);
        });
        $this->mock(LrtjSpaceMobileNotificationService::class, function (MockInterface $mock) use ($approvalId): void {
            $mock->shouldReceive('notifyApprovalRequested')
                ->once()
                ->withArgs(fn ($notifiedTicket, $approval) => (int) $approval->id === (int) $approvalId);
            $mock->shouldReceive('notifyTicketStatusChanged')->zeroOrMoreTimes();
        });

        $this->actingAs($requester)
            ->post(route('ticket.approvals.sync-manager', $ticket))
            ->assertRedirect(route('ticket.show', $ticket))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn (string $message) => str_contains($message, 'Atasan B'));

        $ticket->refresh();
        $this->assertDatabaseHas('approvals', [
            'id' => $approvalId,
            'approver_id' => $newApprover->id,
            'status' => 'Pending',
        ]);
        $this->assertSame($newApprover->id, data_get($ticket->payload, 'supervisor_id'));
        $this->assertSame('Atasan B', data_get($ticket->payload, 'supervisor_name'));
        $this->assertNotNull(data_get($ticket->payload, 'manager_approval_synced_at'));
        $this->assertDatabaseHas('ticket_histories', [
            'ticket_id' => $ticket->id,
            'user_id' => $requester->id,
            'action' => 'Approval atasan disinkronkan dari Portal: Atasan A menjadi Atasan B.',
        ]);
    }
}
