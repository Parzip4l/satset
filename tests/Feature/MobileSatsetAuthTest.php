<?php

namespace Tests\Feature;

use App\Support\SppdAccess;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MobileSatsetAuthTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('mobile_satset_tokens');
        Schema::dropIfExists('users');

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('username')->nullable();
            $table->string('phone')->nullable();
            $table->string('role')->default('pelapor');
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('mobile_satset_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->string('token_hash', 64)->unique();
            $table->string('client_name', 80)->default('lrtj-space');
            $table->string('device_id', 120)->nullable();
            $table->string('device_name', 150)->nullable();
            $table->string('platform', 30)->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
    }

    public function test_signed_sso_exchange_returns_mobile_satset_token(): void
    {
        config(['satset.mobile_sso.shared_secret' => 'test-shared-secret']);
        $body = json_encode([
            'email' => 'user@lrtjakarta.co.id',
            'name' => 'User LRTJ',
            'device_id' => 'device-1',
            'platform' => 'ios',
            'role' => 'GA',
        ]);
        $timestamp = now()->timestamp;
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, 'test-shared-secret');

        $response = $this->call('POST', '/api/mobile/v1/satset/auth/sso-exchange', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_SATSET_TIMESTAMP' => $timestamp,
            'HTTP_X_SATSET_SIGNATURE' => $signature,
        ], $body);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.role', 'ga')
            ->assertJsonStructure(['data' => ['access_token', 'expires_at', 'user' => ['email']]]);

        $this->assertDatabaseHas('users', [
            'email' => 'user@lrtjakarta.co.id',
            'role' => 'ga',
        ]);
    }

    public function test_mobile_satset_bearer_token_can_access_me(): void
    {
        $token = $this->exchangeToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/mobile/v1/satset/me')
            ->assertOk()
            ->assertJsonPath('data.email', 'user@lrtjakarta.co.id');
    }

    public function test_sso_cannot_grant_or_remove_local_superadmin_role(): void
    {
        config(['satset.mobile_sso.shared_secret' => 'test-shared-secret']);
        \App\Models\User::create(['name' => 'Super', 'email' => 'super@example.test', 'role' => 'superadmin', 'password' => 'password']);
        foreach ([['super@example.test', 'pelapor', 'superadmin'], ['new@example.test', 'superadmin', 'pelapor']] as [$email, $role, $expected]) {
            $body = json_encode(['email' => $email, 'name' => 'User', 'role' => $role]);
            $timestamp = now()->timestamp;
            $this->call('POST', '/api/mobile/v1/satset/auth/sso-exchange', [], [], [], [
                'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_SATSET_TIMESTAMP' => $timestamp,
                'HTTP_X_SATSET_SIGNATURE' => hash_hmac('sha256', $timestamp.'.'.$body, 'test-shared-secret'),
            ], $body)->assertOk();
            $this->assertDatabaseHas('users', ['email' => $email, 'role' => $expected]);
        }
    }

    public function test_sso_preserves_the_local_sppd_role_and_allows_mobile_request_submission(): void
    {
        config(['satset.mobile_sso.shared_secret' => 'test-shared-secret']);
        \App\Models\User::create(['name' => 'Operator', 'email' => 'sppd@example.test', 'role' => SppdAccess::ROLE, 'password' => 'password']);
        foreach ([['sppd@example.test', 'ga', SppdAccess::ROLE], ['new@example.test', SppdAccess::ROLE, 'pelapor']] as [$email, $role, $expected]) {
            $body = json_encode(['email' => $email, 'name' => 'User', 'role' => $role]);
            $timestamp = now()->timestamp;
            $response = $this->call('POST', '/api/mobile/v1/satset/auth/sso-exchange', [], [], [], [
                'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_SATSET_TIMESTAMP' => $timestamp,
                'HTTP_X_SATSET_SIGNATURE' => hash_hmac('sha256', $timestamp.'.'.$body, 'test-shared-secret'),
            ], $body)->assertOk()->assertJsonPath('data.user.role', $expected);
            $this->assertDatabaseHas('users', ['email' => $email, 'role' => $expected]);

            if ($expected === SppdAccess::ROLE) {
                $headers = ['Authorization' => 'Bearer '.$response->json('data.access_token')];
                $this->postJson('/api/mobile/v1/satset/tickets/consumption', [], $headers)
                    ->assertUnprocessable()->assertJsonValidationErrors('payload.activity_name');
                $this->getJson('/api/mobile/v1/satset/it/operations', $headers)->assertForbidden();
                $this->postJson('/api/mobile/v1/satset/auth/logout', [], $headers)->assertOk();
            }
        }
    }

    public function test_mobile_sso_preserves_local_it_manager_and_does_not_grant_it_role_from_claims(): void
    {
        config(['satset.mobile_sso.shared_secret' => 'test-shared-secret']);
        \App\Models\User::create(['name' => 'IT Manager', 'email' => 'it@example.test', 'role' => \App\Support\ItAccess::ROLE, 'password' => 'password']);
        foreach ([['it@example.test', 'pelapor', \App\Support\ItAccess::ROLE], ['new@example.test', \App\Support\ItAccess::ROLE, 'pelapor']] as [$email, $role, $expected]) {
            $body = json_encode(['email' => $email, 'name' => 'User', 'role' => $role]);
            $timestamp = now()->timestamp;
            $response = $this->call('POST', '/api/mobile/v1/satset/auth/sso-exchange', [], [], [], [
                'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_SATSET_TIMESTAMP' => $timestamp,
                'HTTP_X_SATSET_SIGNATURE' => hash_hmac('sha256', $timestamp.'.'.$body, 'test-shared-secret'),
            ], $body)->assertOk()->assertJsonPath('data.user.role', $expected);
            $this->assertDatabaseHas('users', ['email' => $email, 'role' => $expected]);
            $this->postJson('/api/mobile/v1/satset/tickets/consumption', [], ['Authorization' => 'Bearer '.$response->json('data.access_token')])
                ->assertUnprocessable()->assertJsonValidationErrors('payload.activity_name');
        }
    }

    public function test_mobile_consumption_rejects_end_date_before_start(): void
    {
        $token = $this->exchangeToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/mobile/v1/satset/tickets/consumption', [
                'payload' => $this->consumptionPayload([
                    'event_date' => '2026-10-22',
                    'event_end_date' => '2026-10-21',
                ]),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['payload.event_end_date']);
    }

    public function test_mobile_consumption_rejects_an_end_time_before_start(): void
    {
        $token = $this->exchangeToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/mobile/v1/satset/tickets/consumption', [
                'payload' => $this->consumptionPayload([
                    'start_time' => '10:00',
                    'end_time' => '09:00',
                ]),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['payload.end_time']);
    }

    public function test_mobile_consumption_requires_text_for_other_type_in_nested_and_flat_payloads(): void
    {
        $token = $this->exchangeToken();
        $payload = $this->consumptionPayload(['consumption_type' => 'Lainnya']);
        foreach ([['payload' => $payload], $payload] as $data) {
            $this->withHeader('Authorization', 'Bearer '.$token)
                ->postJson('/api/mobile/v1/satset/tickets/consumption', $data)
                ->assertUnprocessable()->assertJsonValidationErrors('payload.consumption_other');
        }
    }

    private function exchangeToken(): string
    {
        config(['satset.mobile_sso.shared_secret' => 'test-shared-secret']);
        $body = json_encode(['email' => 'user@lrtjakarta.co.id', 'name' => 'User LRTJ']);
        $timestamp = now()->timestamp;
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, 'test-shared-secret');

        return $this->call('POST', '/api/mobile/v1/satset/auth/sso-exchange', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_SATSET_TIMESTAMP' => $timestamp,
            'HTTP_X_SATSET_SIGNATURE' => $signature,
        ], $body)->json('data.access_token');
    }

    private function consumptionPayload(array $overrides = []): array
    {
        return array_merge([
            'activity_name' => 'Meeting Operasional',
            'event_type' => 'Meeting',
            'event_date' => '2026-10-22',
            'event_end_date' => '2026-10-22',
            'start_time' => '09:00',
            'end_time' => '10:00',
            'location' => 'Ruang Rapat',
            'participant_count' => 10,
            'consumption_type' => 'Snack',
        ], $overrides);
    }
}
