<?php

namespace Tests\Feature;

use App\Exceptions\IpsOperationException;
use App\Models\User;
use App\Services\IpsRepository;
use App\Services\IpsWorkflowService;
use App\Services\Postal\CdsRepository;
use App\Services\SqlServerSearchService;
use App\Services\TrackingSearchCacheService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class IpsApiTest extends TestCase
{
    use RefreshDatabase;

    private function token(array $abilities, bool $admin = true): string
    {
        $user = User::factory()->create();
        if ($admin) {
            $user->assignRole(Role::findOrCreate('admin', 'web'));
        }

        return $user->createToken('test', $abilities)->plainTextToken;
    }

    private function delivery(): array
    {
        $now = now('UTC');
        return [
            'occurred_at' => $now->copy()->setTimezone('America/La_Paz')->format('Y-m-d\TH:i:sP'),
            'office_cd' => 1, 'expected_event_cd' => 75,
            'expected_event_at' => $now->copy()->subMinute()->format('Y-m-d\TH:i:sP'),
            'signatory' => 'Receptor de prueba',
        ];
    }

    public function test_anonymous_cannot_read_ips(): void
    {
        $this->getJson('/api/v1/ips/paquetes')->assertUnauthorized();
    }

    public function test_dispatched_package_detail_returns_reception_actions_and_open_domestic_sacks(): void
    {
        $item = (object) ['MAILITM_PID' => 'package-pid'];
        $ips = Mockery::mock(IpsRepository::class)->makePartial();
        $ips->shouldReceive('find')->once()->with('TEST01')->andReturn($item);
        $ips->shouldReceive('enrich')->once();
        $ips->shouldReceive('present')->once()->with($item)->andReturn([
            'codigo' => 'TEST01', 'operational_event_cd' => 35, 'operational_office_cd' => 2,
            'next_office_cd' => 1, 'state_cd' => 0, 'destination_country' => 'BO',
        ]);
        $ips->shouldReceive('openDomesticReceptaclesFor')->once()->with($item)
            ->andReturn(collect([(object) ['DOM_REC_FID' => 'SACK01']]));
        $connection = Mockery::mock(\Illuminate\Database\Connection::class);
        $connection->shouldReceive('table->leftJoin->where->orderByDesc->orderByDesc->get')->andReturn(collect());
        $ips->shouldReceive('connection')->andReturn($connection);
        $this->app->instance(IpsRepository::class, $ips);

        $this->withToken($this->token(['ips.read']))
            ->getJson('/api/v1/ips/paquetes/TEST01?office_cd=1')
            ->assertOk()
            ->assertJsonPath('data.package.allowed_actions', ['EMG'])
            ->assertJsonPath('data.package.domestic_receptacles.0.DOM_REC_FID', 'SACK01');
    }

    public function test_read_token_cannot_deliver(): void
    {
        $this->withToken($this->token(['ips.read']))
            ->postJson('/api/v1/ips/paquetes/TEST01/entrega', $this->delivery())->assertForbidden();
        $this->assertDatabaseCount('ips_operations', 0);
    }

    public function test_exact_lookup_exposes_a_separate_action_for_receiving_a_customs_package_at_another_office(): void
    {
        $ips = Mockery::mock(IpsRepository::class);
        $ips->shouldReceive('detail')->once()->with('TEST01')->andReturn(['package' => [
            'codigo' => 'TEST01', 'operational_event_cd' => 1251, 'operational_office_cd' => 6,
            'next_office_cd' => 14, 'state_cd' => 1, 'destination_country' => 'BO',
        ]]);
        $this->app->instance(IpsRepository::class, $ips);

        $this->withToken($this->token(['ips.read']))->getJson('/api/v1/ips/paquetes/TEST01?office_cd=1')
            ->assertOk()->assertJsonPath('data.package.allowed_actions', [])
            ->assertJsonPath('data.package.cross_office_customs_receipt_action', 'CUSTOMS_HOLD');
    }

    public function test_exact_lookup_flags_a_foreign_destination_only_at_the_routed_national_office(): void
    {
        $ips = Mockery::mock(IpsRepository::class);
        $ips->shouldReceive('detail')->twice()->with('TEST01')->andReturn(['package' => [
            'codigo' => 'TEST01', 'operational_event_cd' => 13, 'operational_office_cd' => 6,
            'next_office_cd' => 1, 'receipt_office_cds' => [1], 'state_cd' => 6,
            'origin_country' => 'TR', 'destination_country' => 'ES',
        ]]);
        $this->app->instance(IpsRepository::class, $ips);

        $this->withToken($this->token(['ips.read']))->getJson('/api/v1/ips/paquetes/TEST01?office_cd=1')
            ->assertOk()->assertJsonPath('data.package.bolivian_destination_confirmation_required', true)
            ->assertJsonPath('data.package.destination_country', 'ES');
        $this->getJson('/api/v1/ips/paquetes/TEST01?office_cd=2')
            ->assertOk()->assertJsonMissingPath('data.package.bolivian_destination_confirmation_required');
    }

    public function test_cross_office_customs_receipt_requires_a_linked_actor_and_passes_the_confirmation_to_ips(): void
    {
        $workflow = Mockery::mock(IpsWorkflowService::class);
        $workflow->shouldReceive('execute')->once()->with('event', Mockery::on(fn ($input) =>
            $input['event'] === 'CUSTOMS_HOLD' && $input['office_cd'] === 1 && $input['actor_user_pid'] === 73
            && $input['physical_receipt_confirmed'] === true && $input['cross_office_customs_receipt_confirmed'] === true
        ))->andReturn(['codigo' => 'TEST01', 'event' => 'CUSTOMS_HOLD', 'event_cd' => 34]);
        $this->app->instance(IpsWorkflowService::class, $workflow);
        $payload = array_replace($this->delivery(), [
            'event' => 'CUSTOMS_HOLD', 'expected_event_cd' => 1251,
            'physical_receipt_confirmed' => true, 'cross_office_customs_receipt_confirmed' => true,
        ]);
        $this->withToken($this->token(['ips.events']))->withHeader('Idempotency-Key', 'customs-cross-office-01');
        $this->postJson('/api/v1/ips/paquetes/TEST01/eventos', $payload)->assertUnprocessable()->assertJsonValidationErrors('actor_user_pid');
        $this->postJson('/api/v1/ips/paquetes/TEST01/eventos', $payload + ['actor_user_pid' => 73])
            ->assertOk()->assertJsonPath('data.event_cd', 34);
    }

    public function test_web_session_with_fake_bearer_does_not_bypass_token_permissions(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAs($user)->withToken('not-a-real-token')
            ->getJson('/api/v1/ips/paquetes')->assertForbidden();
    }

    public function test_non_admin_cannot_read_even_with_ability(): void
    {
        $this->withToken($this->token(['ips.read'], false))->getJson('/api/v1/ips/paquetes')->assertForbidden();
    }

    public function test_event_permission_cannot_bypass_delivery_permission(): void
    {
        $this->withToken($this->token(['ips.events']))->withHeader('Idempotency-Key', 'delivery-test-01')
            ->postJson('/api/v1/ips/paquetes/TEST01/eventos', $this->delivery() + ['event' => 'EMI'])
            ->assertForbidden();
    }

    public function test_office_receipt_with_route_mismatch_reaches_the_workflow_and_replays_without_a_second_write(): void
    {
        $workflow = Mockery::mock(IpsWorkflowService::class);
        $workflow->shouldReceive('execute')->once()->with('event', Mockery::on(fn ($input) => $input['event'] === 'EMG'
            && $input['office_cd'] === 18 && $input['actor_user_pid'] === 73
            && $input['physical_receipt_confirmed'] === true && $input['route_mismatch_confirmed'] === true))
            ->andReturn(['codigo' => 'TEST01', 'event' => 'EMG', 'event_cd' => 32]);
        $this->app->instance(IpsWorkflowService::class, $workflow);
        $payload = array_replace($this->delivery(), [
            'event' => 'EMG', 'office_cd' => 18, 'expected_event_cd' => 13, 'actor_user_pid' => 73,
            'physical_receipt_confirmed' => true, 'route_mismatch_confirmed' => true,
        ]);
        $this->withToken($this->token(['ips.events']))->withHeader('Idempotency-Key', 'receipt-route-test-01');

        $first = $this->postJson('/api/v1/ips/paquetes/TEST01/eventos', $payload)
            ->assertOk()->assertJsonPath('status', 'succeeded')->assertJsonPath('data.event_cd', 32);
        $this->postJson('/api/v1/ips/paquetes/TEST01/eventos', $payload)
            ->assertOk()->assertHeader('Idempotency-Replayed', 'true')
            ->assertJsonPath('operation_id', $first->json('operation_id'));
    }

    public function test_office_receipt_rejects_customs_return_confirmation_without_server_error(): void
    {
        $workflow = Mockery::mock(IpsWorkflowService::class);
        $workflow->shouldNotReceive('execute');
        $this->app->instance(IpsWorkflowService::class, $workflow);
        $this->withToken($this->token(['ips.events']))->withHeader('Idempotency-Key', 'receipt-invalid-test-01')
            ->postJson('/api/v1/ips/paquetes/TEST01/eventos', array_replace($this->delivery(), [
                'event' => 'EMG', 'physical_receipt_confirmed' => true, 'customs_return_confirmed' => true,
            ]))->assertUnprocessable()->assertJsonValidationErrors('customs_return_confirmed');
        $this->assertDatabaseCount('ips_operations', 0);
    }

    public function test_delivery_rejects_the_former_combined_customs_return_shortcut(): void
    {
        $workflow = Mockery::mock(IpsWorkflowService::class);
        $workflow->shouldNotReceive('execute');
        $this->app->instance(IpsWorkflowService::class, $workflow);
        $this->withToken($this->token(['ips.deliver']))->withHeader('Idempotency-Key', 'reject-combined-delivery-01')
            ->postJson('/api/v1/ips/paquetes/TEST01/entrega', $this->delivery() + ['customs_return_confirmed' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('customs_return_confirmed');
        $this->assertDatabaseCount('ips_operations', 0);
    }

    public function test_delivery_with_attempt_return_replays_both_movements_under_one_key(): void
    {
        $workflow = Mockery::mock(IpsWorkflowService::class);
        $workflow->shouldReceive('execute')->once()->with('event', Mockery::on(fn ($input) => $input['event'] === 'EMI'
            && $input['expected_event_cd'] === 36 && $input['delivery_attempt_return_confirmed'] === true))
            ->andReturn(['codigo' => 'TEST01', 'event' => 'EMI', 'event_cd' => 37, 'delivery_attempt_return_event_cd' => 75]);
        $this->app->instance(IpsWorkflowService::class, $workflow);
        $this->withToken($this->token(['ips.deliver']))->withHeader('Idempotency-Key', 'delivery-after-attempt-01');
        $payload = array_replace($this->delivery(), ['expected_event_cd' => 36, 'delivery_attempt_return_confirmed' => true]);

        $first = $this->postJson('/api/v1/ips/paquetes/TEST01/entrega', $payload)
            ->assertOk()->assertJsonPath('data.delivery_attempt_return_event_cd', 75)->assertJsonPath('data.event_cd', 37);
        $this->travel(3)->minutes();
        $this->postJson('/api/v1/ips/paquetes/TEST01/entrega', $payload)
            ->assertOk()->assertHeader('Idempotency-Replayed', 'true')->assertExactJson($first->json());
        $this->assertDatabaseCount('ips_operations', 1);
    }

    public function test_delivery_permission_alone_cannot_record_customs_return(): void
    {
        $this->withToken($this->token(['ips.deliver']))->withHeader('Idempotency-Key', 'customs-return-permission-test')
            ->postJson('/api/v1/ips/paquetes/TEST01/entrega', $this->delivery() + ['customs_counter_delivery_confirmed' => true])
            ->assertForbidden();
        $this->assertDatabaseCount('ips_operations', 0);
    }

    public function test_customs_counter_delivery_replays_both_movements_under_one_key(): void
    {
        $workflow = Mockery::mock(IpsWorkflowService::class);
        $workflow->shouldReceive('execute')->once()->with('event', Mockery::on(fn ($input) => $input['event'] === 'EMI'
            && $input['expected_event_cd'] === 34 && $input['customs_counter_delivery_confirmed'] === true))
            ->andReturn(['event_cd' => 37, 'customs_return_event_cd' => 38]);
        $this->app->instance(IpsWorkflowService::class, $workflow);
        $this->withToken($this->token(['ips.events', 'ips.deliver']))->withHeader('Idempotency-Key', 'customs-counter-delivery-test');
        $payload = array_replace($this->delivery(), [
            'expected_event_cd' => 34, 'actor_user_pid' => 73, 'delivery_mode' => 'NO_DOMICILIARIA',
            'customs_counter_delivery_confirmed' => true,
        ]);

        $first = $this->postJson('/api/v1/ips/paquetes/TEST01/entrega', $payload)
            ->assertOk()->assertJsonPath('data.customs_return_event_cd', 38)->assertJsonPath('data.event_cd', 37);
        $this->postJson('/api/v1/ips/paquetes/TEST01/entrega', $payload)
            ->assertOk()->assertHeader('Idempotency-Replayed', 'true')->assertExactJson($first->json());
        $this->assertDatabaseCount('ips_operations', 1);
    }

    public function test_delivery_requires_only_idempotency_before_autofill(): void
    {
        $this->withToken($this->token(['ips.deliver']))->postJson('/api/v1/ips/paquetes/TEST01/entrega', [])
            ->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key'])
            ->assertJsonMissingValidationErrors(['signatory', 'expected_event_cd', 'expected_event_at', 'occurred_at', 'office_cd']);
    }

    public function test_delivery_rejects_future_or_timezone_less_timestamp(): void
    {
        $this->withToken($this->token(['ips.deliver']))->withHeader('Idempotency-Key', 'delivery-test-01');
        $this->postJson('/api/v1/ips/paquetes/TEST01/entrega', array_replace($this->delivery(), ['occurred_at' => '2099-01-01T12:00:00+00:00']))
            ->assertUnprocessable()->assertJsonValidationErrors(['occurred_at']);
        $this->postJson('/api/v1/ips/paquetes/TEST01/entrega', array_replace($this->delivery(), ['occurred_at' => '2026-01-01 12:00:00']))
            ->assertUnprocessable()->assertJsonValidationErrors(['occurred_at']);
    }

    public function test_delivery_is_durable_and_replayed_without_second_write(): void
    {
        $workflow = Mockery::mock(IpsWorkflowService::class);
        $workflow->shouldReceive('execute')->once()->with('event', Mockery::on(fn ($v) => $v['event'] === 'EMI'))
            ->andReturn(['codigo' => 'TEST01', 'event' => 'EMI', 'event_cd' => 37]);
        $this->app->instance(IpsWorkflowService::class, $workflow);
        $this->withToken($this->token(['ips.deliver']))->withHeader('Idempotency-Key', 'delivery-test-01');
        $first = $this->postJson('/api/v1/ips/paquetes/TEST01/entrega', $this->delivery())
            ->assertOk()->assertJsonPath('status', 'succeeded')->assertHeader('Idempotency-Replayed', 'false');
        $this->postJson('/api/v1/ips/paquetes/TEST01/entrega', $this->delivery())
            ->assertOk()->assertJsonPath('operation_id', $first->json('operation_id'))->assertHeader('Idempotency-Replayed', 'true');
        $this->assertDatabaseCount('ips_operations', 1);
        $this->assertDatabaseHas('ips_operations', ['status' => 'succeeded']);
    }

    public function test_delivery_accepts_ips_web_client_minimal_payload(): void
    {
        $totals = app(\App\Services\IpsPackageTotalsCache::class);
        $this->assertSame(1, $totals->remember(['status' => 'pending'], fn () => 1));
        $workflow = Mockery::mock(IpsWorkflowService::class);
        $workflow->shouldReceive('execute')->once()->with('event', Mockery::on(fn ($v) => $v['event'] === 'EMI' &&
            $v['codigo'] === 'TEST01' && isset($v['occurred_at']) && ! array_key_exists('office_cd', $v)
        ))->andReturn(['codigo' => 'TEST01', 'event' => 'EMI', 'event_cd' => 37]);
        $this->app->instance(IpsWorkflowService::class, $workflow);

        $this->withToken($this->token(['ips.deliver']))->withHeader('Idempotency-Key', 'delivery-minimal-01')
            ->postJson('/api/v1/ips/paquetes/TEST01/entrega', [])
            ->assertOk()->assertJsonPath('status', 'succeeded')->assertHeader('Idempotency-Replayed', 'false');
        $this->postJson('/api/v1/ips/paquetes/TEST01/entrega', [])
            ->assertOk()->assertJsonPath('status', 'succeeded')->assertHeader('Idempotency-Replayed', 'true');
        $this->assertSame(0, $totals->remember(['status' => 'pending'], fn () => 0));
    }

    public function test_reused_key_with_different_payload_is_conflict(): void
    {
        $workflow = Mockery::mock(IpsWorkflowService::class);
        $workflow->shouldReceive('execute')->once()->andReturn(['codigo' => 'TEST01', 'event' => 'EMI']);
        $this->app->instance(IpsWorkflowService::class, $workflow);
        $this->withToken($this->token(['ips.deliver']))->withHeader('Idempotency-Key', 'delivery-test-01');
        $this->postJson('/api/v1/ips/paquetes/TEST01/entrega', $this->delivery())->assertOk();
        $this->postJson('/api/v1/ips/paquetes/TEST01/entrega', array_replace($this->delivery(), ['signatory' => 'Otra persona']))->assertConflict();
    }

    public function test_uncertain_result_is_not_retried_or_reported_as_delivered(): void
    {
        $workflow = Mockery::mock(IpsWorkflowService::class);
        $workflow->shouldReceive('execute')->once()->andThrow(new \RuntimeException('secret connection detail'));
        $this->app->instance(IpsWorkflowService::class, $workflow);
        $this->withToken($this->token(['ips.deliver']))->withHeader('Idempotency-Key', 'delivery-test-01');
        $this->postJson('/api/v1/ips/paquetes/TEST01/entrega', $this->delivery())->assertStatus(503)
            ->assertJsonPath('status', 'uncertain')->assertDontSee('secret connection detail');
        $this->postJson('/api/v1/ips/paquetes/TEST01/entrega', $this->delivery())->assertConflict()->assertJsonPath('status', 'uncertain');
    }

    public function test_business_rejection_is_recorded_without_claiming_success(): void
    {
        $workflow = Mockery::mock(IpsWorkflowService::class);
        $workflow->shouldReceive('execute')->once()->andThrow(new IpsOperationException('El paquete ya fue entregado.'));
        $this->app->instance(IpsWorkflowService::class, $workflow);
        $this->withToken($this->token(['ips.deliver']))->withHeader('Idempotency-Key', 'delivery-test-01');
        $this->postJson('/api/v1/ips/paquetes/TEST01/entrega', $this->delivery())->assertConflict()->assertJsonPath('status', 'rejected');
        $this->assertDatabaseHas('ips_operations', ['status' => 'rejected']);
    }

    public function test_operation_status_is_visible_only_to_its_owner(): void
    {
        $workflow = Mockery::mock(IpsWorkflowService::class);
        $workflow->shouldReceive('execute')->once()->andReturn(['codigo' => 'TEST01']);
        $this->app->instance(IpsWorkflowService::class, $workflow);
        $ownerToken = $this->token(['ips.deliver', 'ips.operations']);
        $this->withToken($ownerToken)->withHeader('Idempotency-Key', 'delivery-test-01');
        $id = $this->postJson('/api/v1/ips/paquetes/TEST01/entrega', $this->delivery())->json('operation_id');
        $this->getJson('/api/v1/ips/operaciones/'.$id)->assertOk()->assertJsonPath('data.status', 'succeeded');
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token(['ips.operations']))->getJson('/api/v1/ips/operaciones/'.$id)->assertNotFound();
    }

    public function test_pending_route_forces_pending_filter_and_handles_outage(): void
    {
        $ips = Mockery::mock(IpsRepository::class);
        $ips->shouldReceive('packages')->once()->with(Mockery::on(fn ($f) => $f['status'] === 'pending'))
            ->andThrow(new \RuntimeException('secret SQL'));
        $this->app->instance(IpsRepository::class, $ips);
        $this->withToken($this->token(['ips.read']))->getJson('/api/v1/ips/paquetes/pendientes-entrega?status=all')
            ->assertStatus(503)->assertDontSee('secret SQL');
    }

    public function test_create_requires_full_package_and_cannot_start_with_delivery(): void
    {
        $this->withToken($this->token(['ips.create']))->withHeader('Idempotency-Key', 'create-test-01');
        $this->postJson('/api/v1/ips/paquetes', ['codigo' => 'TEST01', 'event' => 'EMA'])
            ->assertUnprocessable()->assertJsonValidationErrors(['mail_class', 'origin_country', 'weight_kg', 'sender', 'recipient']);
    }

    public function test_l_letter_arrival_can_be_created_and_replayed_without_a_second_write(): void
    {
        $workflow = Mockery::mock(IpsWorkflowService::class);
        $workflow->shouldReceive('execute')->once()->with('create', Mockery::on(fn ($input) =>
            $input['event'] === 'EMG' && $input['codigo'] === 'LW945318163DE'
            && $input['physical_receipt_confirmed'] === true && ! isset($input['receptacle_pid'])
        ))->andReturn(['codigo' => 'LW945318163DE', 'event' => 'EMG', 'event_cd' => 32]);
        $this->app->instance(IpsWorkflowService::class, $workflow);
        $customer = ['name' => 'Prueba', 'address' => 'Calle', 'city' => 'Ciudad', 'country' => 'DE'];
        $payload = [
            'codigo' => 'LW945318163DE', 'event' => 'EMG', 'office_cd' => 1, 'actor_user_pid' => 73,
            'occurred_at' => now('America/La_Paz')->format('Y-m-d\TH:i:sP'),
            'mail_class' => 'U', 'origin_country' => 'DE', 'destination_country' => 'BO',
            'weight_kg' => 0.140, 'physical_receipt_confirmed' => true,
            'sender' => $customer, 'recipient' => array_replace($customer, ['country' => 'BO']),
        ];
        $this->withToken($this->token(['ips.create']))->withHeader('Idempotency-Key', 'letter-arrival-test-01');
        $this->postJson('/api/v1/ips/paquetes', $payload)->assertCreated()->assertJsonPath('data.event_cd', 32);
        $this->postJson('/api/v1/ips/paquetes', $payload)->assertCreated()->assertHeader('Idempotency-Replayed', 'true');
        $this->assertDatabaseCount('ips_operations', 1);
    }

    public function test_web_routes_require_admin_and_old_cds_route_is_gone(): void
    {
        $this->get('/operaciones')->assertRedirect('/login');
        $this->actingAs(User::factory()->create())->get('/operaciones')->assertForbidden();
        $this->get('/cds/datos')->assertNotFound();
        $this->assertNull(config('database.connections.sqlsrv2'));
    }

    public function test_existing_tracking_routes_remain_registered(): void
    {
        $uris = collect(app('router')->getRoutes())->map->uri();
        $this->assertTrue($uris->contains('api/tracking/eventos'));
        $this->assertTrue($uris->contains('api/tracking/eventos/batch'));
        $this->assertTrue($uris->contains('api/tracking/eventos-todos'));
        $this->assertTrue($uris->contains('api/tracking/paquetes'));
    }

    public function test_tracking_package_list_includes_cds_declarations_by_default_with_permission(): void
    {
        config(['postal.cds_enabled' => true]);
        $row = (object) [
            'MAILITM_PID' => 10,
            'MAILITM_FID' => 'EY592031552US',
            'MAILITM_LOCAL_ID' => 'CBBA',
            'MAILITM_WEIGHT' => 2.5,
            'MAILITM_VALUE' => 295,
            'MAIL_CLASS_NM' => 'EMS',
            'MAILITM_CONTENT_NM' => null,
            'POSTAL_STATUS_NM' => 'En tránsito',
            'ORIG_COUNTRY_CD' => 'US',
            'ORIG_COUNTRY_NM' => 'Estados Unidos',
            'DEST_COUNTRY_CD' => null,
            'DEST_COUNTRY_NM' => null,
        ];
        $search = Mockery::mock(SqlServerSearchService::class);
        $search->shouldReceive('listPackages')->once()->with(1, 50, null)->andReturn([
            'page' => 1,
            'per_page' => 50,
            'rows' => collect([$row]),
        ]);
        $search->shouldReceive('trackingRowsForPackageRows')->once()->andReturn(collect());
        $this->app->instance(SqlServerSearchService::class, $search);

        $cds = Mockery::mock(CdsRepository::class);
        $cds->shouldReceive('declarationIndex')
            ->once()
            ->with(['EY592031552US', 'CBBA'], 1000, true)
            ->andReturn([
                'packages' => [(object) [
                    'MAIL_OBJECT_PID' => 501,
                    'MAIL_OBJECT_ID' => 'EY592031552US',
                    'MAIL_OBJECT_LOCAL_ID' => 'CBBA',
                    'MAIL_OBJECT_LOCAL_ID2' => null,
                    'MAIL_STATE_NM' => 'Sent to customs',
                    'POSTING_DATE' => '2026-09-28 17:07:00',
                ]],
                'declarations' => [[
                    'id' => 601,
                    'package_id' => 501,
                    'declaration_number' => 'CN23-1',
                    'state' => 'Sent to customs',
                    'workflow_stage' => 'Enviada a Aduana',
                    'data_status' => 'ok',
                    'content_summary' => '1 artículo(s) · 1 documento(s)',
                    'piece_count' => 1,
                    'document_count' => 1,
                    'data' => [
                        'fields' => [
                            'SNm' => 'Remitente',
                            'RNm' => 'Destinatario',
                            'RCty' => 'Cercado',
                            'RSta' => 'Cochabamba',
                            'RZip' => '0000',
                            'RCtr' => 'BO',
                        ],
                        'pieces' => [['Desc' => 'Libro', 'Amt' => '10']],
                        'documents' => [['type' => 'CN23', 'fields' => ['Ref' => 'CN23-1']]],
                    ],
                ]],
                'truncated' => false,
            ]);
        $this->app->instance(CdsRepository::class, $cds);

        $response = $this->withToken($this->token(['sqlserver.read', 'cds.read']))
            ->getJson('/api/tracking/paquetes');
        $response->assertOk()
            ->assertJsonPath('meta.declaracion_cds_incluida', true)
            ->assertJsonPath('meta.cds_truncado', false)
            ->assertJsonPath('data.0.declaracion_cds.estado', 'declarada')
            ->assertJsonPath('data.0.declaracion_cds.objetos.0.declaraciones.0.numero', 'CN23-1')
            ->assertJsonPath('data.0.declaracion_cds.objetos.0.declaraciones.0.destino_declarado.departamento', 'Cochabamba')
            ->assertJsonPath('data.0.declaracion_cds.objetos.0.declaraciones.0.destino_declarado.ciudad', 'Cercado')
            ->assertJsonPath('data.0.destinos_declarados.0.codigo_objeto', 'EY592031552US')
            ->assertJsonPath('data.0.destinos_declarados.0.departamento', 'Cochabamba')
            ->assertJsonPath('data.0.destinos_declarados.0.ciudad', 'Cercado')
            ->assertJsonPath('data.0.declaracion_cds.objetos.0.declaraciones.0.articulos.0.Desc', 'Libro')
            ->assertJsonPath('data.0.declaracion_cds.objetos.0.declaraciones.0.documentos.0.type', 'CN23');
    }

    public function test_tracking_package_declaration_requires_cds_read_ability(): void
    {
        $this->mock(CdsRepository::class)->shouldNotReceive('declarationIndex');

        $this->withToken($this->token(['sqlserver.read']))
            ->getJson('/api/tracking/paquetes?include_declaration=1')
            ->assertForbidden()
            ->assertJsonPath('message', 'El token no tiene permiso para consultar declaraciones de CDS.');
    }

    public function test_tracking_package_list_keeps_legacy_shape_without_cds_permission(): void
    {
        $search = Mockery::mock(SqlServerSearchService::class);
        $search->shouldReceive('listPackages')->once()->with(1, 50, null)->andReturn([
            'page' => 1,
            'per_page' => 50,
            'rows' => collect(),
        ]);
        $search->shouldReceive('trackingRowsForPackageRows')->once()->andReturn(collect());
        $this->app->instance(SqlServerSearchService::class, $search);
        $this->mock(CdsRepository::class)->shouldNotReceive('declarationIndex');

        $this->withToken($this->token(['sqlserver.read']))
            ->getJson('/api/tracking/paquetes')
            ->assertOk()
            ->assertJsonPath('meta.declaracion_cds_incluida', false)
            ->assertJsonPath('meta.cds_truncado', false);
    }

    public function test_tracking_batch_endpoint_returns_grouped_events_for_requested_codes(): void
    {
        $service = Mockery::mock(SqlServerSearchService::class);
        $service->shouldReceive('searchManyEvents')
            ->once()
            ->with(['LX001NL', 'LX002NL'])
            ->andReturn([
                'LX001NL' => [
                    'codigo' => 'LX001NL',
                    'packageRows' => collect([(object) [
                        'MAILITM_PID' => 10,
                        'MAILITM_FID' => 'LX001NL',
                        'ORIG_COUNTRY_CD' => 'NL',
                        'ORIG_COUNTRY_NM' => 'Paises Bajos',
                        'DEST_COUNTRY_CD' => 'BO',
                        'DEST_COUNTRY_NM' => 'Bolivia',
                    ]]),
                    'trackingRows' => collect([(object) [
                        'MAILITM_PID' => 10,
                        'MAILITM_FID' => 'LX001NL',
                        'EVENT_TYPE_CD' => 31,
                        'EVENT_TYPE_NM_ES' => 'Enviado a control aduanero',
                        'EVENT_GMT_DT' => '2026-09-10 14:21:16',
                        'OFFICE_FCD' => 'LPB',
                        'OFFICE_NM' => 'LA PAZ',
                        'SOURCE_DB' => 'IPS5Db',
                    ]]),
                ],
                'LX002NL' => [
                    'codigo' => 'LX002NL',
                    'packageRows' => collect(),
                    'trackingRows' => collect(),
                ],
            ]);
        $this->app->instance(SqlServerSearchService::class, $service);

        $this->withToken($this->token(['sqlserver.read']))
            ->postJson('/api/tracking/eventos/batch', ['codigos' => [' lx001nl ', 'LX002NL']])
            ->assertOk()
            ->assertJsonPath('tipo', 'tracking_eventos_batch')
            ->assertJsonPath('total_codigos', 2)
            ->assertJsonPath('resultado.0.codigo', 'LX001NL')
            ->assertJsonPath('resultado.0.eventos_externos.0.codigo_evento', 31)
            ->assertJsonPath('resultado.1.codigo', 'LX002NL')
            ->assertJsonCount(0, 'resultado.1.eventos_externos');
    }

    public function test_public_tracking_exposes_only_a_validated_destination_city_from_local_id(): void
    {
        $search = Mockery::mock(TrackingSearchCacheService::class);
        $search->shouldReceive('search')->times(3)->andReturnUsing(function (string $code): array {
            if ($code === 'EC258057494BE') {
                return [
                    'data' => [
                        'codigo' => $code,
                        'packageRows' => collect([
                            (object) [
                                'MAILITM_LOCAL_ID' => null,
                                'ORIG_COUNTRY_CD' => 'BE',
                                'ORIG_COUNTRY_NM' => 'Belgica',
                                'DEST_COUNTRY_CD' => null,
                                'DEST_COUNTRY_NM' => null,
                                'POSTAL_STATUS_CD' => 0,
                                'POSTAL_STATUS_NM' => 'Normal',
                            ],
                            (object) [
                                'MAILITM_LOCAL_ID' => null,
                                'ORIG_COUNTRY_CD' => 'BE',
                                'ORIG_COUNTRY_NM' => 'Belgica',
                                'DEST_COUNTRY_CD' => 'BO',
                                'DEST_COUNTRY_NM' => 'Bolivia',
                                'POSTAL_STATUS_CD' => 0,
                                'POSTAL_STATUS_NM' => 'Normal',
                            ],
                        ]),
                        'trackingRows' => collect([(object) [
                            'EVENT_TYPE_CD' => 37,
                            'EVENT_GMT_DT' => '2026-09-21 14:55:22',
                            'OFFICE_FCD' => 'BOTJAB',
                            'OFFICE_NM' => 'TARIJA',
                        ]]),
                    ],
                    'cache_status' => 'miss',
                    'stale_fallback' => false,
                ];
            }

            $localId = $code === 'EC257727105BE' ? ' CBBA ' : 'URB';

            return [
                'data' => [
                    'codigo' => $code,
                    'packageRows' => collect([(object) [
                        'MAILITM_LOCAL_ID' => $localId,
                        'ORIG_COUNTRY_CD' => 'BE',
                        'ORIG_COUNTRY_NM' => 'Belgica',
                        'DEST_COUNTRY_CD' => 'BO',
                        'DEST_COUNTRY_NM' => 'Bolivia',
                        'POSTAL_STATUS_CD' => 0,
                        'POSTAL_STATUS_NM' => 'Normal',
                    ]]),
                    'trackingRows' => collect(),
                ],
                'cache_status' => 'miss',
                'stale_fallback' => false,
            ];
        });
        $this->app->instance(TrackingSearchCacheService::class, $search);
        $token = $this->token(['sqlserver.read']);

        $response = $this->withToken($token)->getJson('/api/tracking/eventos?codigo=EC257727105BE');
        $response->assertOk()
            ->assertJsonPath('meta.destination_city', 'Cochabamba')
            ->assertJsonPath('meta.destination_city_source', 'ips_local_id')
            ->assertJsonMissingPath('meta.recipient_name');

        $this->withToken($token)->getJson('/api/tracking/eventos?codigo=EC257727106BE')
            ->assertOk()
            ->assertJsonPath('meta.destination_city', null)
            ->assertJsonPath('meta.destination_city_source', null);

        $this->withToken($token)->getJson('/api/tracking/eventos?codigo=EC258057494BE')
            ->assertOk()
            ->assertJsonPath('meta.destination_country_code', 'BO')
            ->assertJsonPath('meta.destination_city', 'Tarija')
            ->assertJsonPath('meta.destination_city_source', 'ips_delivered_office');
    }

    public function test_disabled_writes_return_503_without_connecting_to_ips(): void
    {
        config(['ips.writes_enabled' => false, 'ips.connection' => 'connection_that_does_not_exist']);
        $this->withToken($this->token(['ips.deliver']))->withHeader('Idempotency-Key', 'disabled-write-01')
            ->postJson('/api/v1/ips/paquetes/TEST01/entrega', $this->delivery())->assertStatus(503)
            ->assertJsonPath('status', 'rejected')->assertJsonPath('message', 'Escrituras IPS deshabilitadas. Revise ips:diagnose y la configuración de integración.');
    }

    public function test_admin_operations_screen_renders_forms_without_external_calls(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('admin', 'web'));
        $user->givePermissionTo([
            \Spatie\Permission\Models\Permission::findByName('ips.read', 'web'),
            \Spatie\Permission\Models\Permission::findByName('ips.create', 'web'),
        ]);
        $ips = Mockery::mock(IpsRepository::class);
        $ips->shouldReceive('catalog')->once()->andReturn([
            'offices' => [], 'countries' => [], 'mail_classes' => [], 'non_delivery_reasons' => [], 'non_delivery_measures' => [],
        ]);
        $ips->shouldReceive('packages')->once()->andReturn(['data' => [], 'meta' => ['page' => 1, 'has_more' => false]]);
        $this->app->instance(IpsRepository::class, $ips);
        $this->actingAs($user)->get('/operaciones')->assertOk()->assertSee('Crear paquete en IPS')->assertDontSee('CDSDb');
    }
}
