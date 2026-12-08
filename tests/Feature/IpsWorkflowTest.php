<?php

namespace Tests\Feature;

use App\Exceptions\IpsOperationException;
use App\Services\IpsRepository;
use App\Services\IpsWorkflowService;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class IpsWorkflowTest extends TestCase
{
    public static function assignedOfficeCases(): array
    {
        return [
            ['EMG', ['office_cd' => 1]],
            ['EMG', ['office_cd' => 2, 'offices' => [['office_cd' => 1]]]],
            ['EMG', ['office_cd' => null, 'offices' => [['office_cd' => 1]]]],
            ['EMI', ['office_cd' => 1]],
            ['EMI', ['office_cd' => 2, 'offices' => [['office_cd' => '1']]]],
        ];
    }

    #[DataProvider('assignedOfficeCases')]
    public function test_receipt_and_delivery_accept_any_office_assigned_to_the_actor(string $event, array $actor): void
    {
        $previous = $event === 'EMG' ? 35 : 75;
        $expected = $event === 'EMG' ? 32 : 37;
        $repo = $this->repository($this->item([
            'EVT_TYPE_CD' => $previous, 'EVT_OFFICE_CD' => $event === 'EMG' ? 2 : 1, 'NEXT_OFFICE_CD' => 1,
        ]), $event);
        $repo->shouldReceive('user')->once()->with(73)->andReturn($actor);
        $repo->shouldReceive('callProcedure')->once()->with('SP_SET_MAILITM', Mockery::on(
            fn ($parameters) => $parameters['Office'] === 1 && $parameters['User'] === 73 && $parameters['EventType'] === $expected
        ));
        $repo->shouldReceive('verifyWrite')->once();

        $result = (new IpsWorkflowService($repo))->execute('event', $this->input([
            'event' => $event, 'expected_event_cd' => $previous, 'actor_user_pid' => 73, 'physical_receipt_confirmed' => true,
        ]));

        $this->assertSame(1, $result['office_cd']);
        $this->assertSame($expected, $result['event_cd']);
    }

    public function test_unassigned_office_is_rejected_even_when_office_restrictions_are_disabled(): void
    {
        $repo = $this->repository($this->item(['EVT_TYPE_CD' => 35, 'EVT_OFFICE_CD' => 2, 'NEXT_OFFICE_CD' => 1]), 'EMG');
        $repo->shouldReceive('user')->once()->with(73)->andReturn([
            'office_cd' => 2, 'offices' => [['office_cd' => 3]], 'restrict_user_offices' => false,
        ]);
        $repo->shouldNotReceive('callProcedure');

        try {
            (new IpsWorkflowService($repo))->execute('event', $this->input([
                'event' => 'EMG', 'expected_event_cd' => 35, 'actor_user_pid' => 73, 'physical_receipt_confirmed' => true,
            ]));
            $this->fail('La oficina debe estar asignada al actor.');
        } catch (IpsOperationException $exception) {
            $this->assertSame(403, $exception->status);
        }
    }

    private function repository(?object $item = null, string $code = 'EMI', bool $terminal = false, bool $compatible = true, string $trackingCode = 'TEST01', ?Connection $connection = null): IpsRepository
    {
        $repo = Mockery::mock(IpsRepository::class);
        if ($connection === null) {
            $connection = Mockery::mock(Connection::class);
            $connection->shouldReceive('transaction')->once()->andReturnUsing(fn ($callback) => $callback());
        }
        $repo->shouldReceive('connection')->andReturn($connection);
        $repo->shouldReceive('assertReady')->once();
        $repo->shouldReceive('lockCode')->once()->with($trackingCode);
        $repo->shouldReceive('find')->once()->with($trackingCode, true)->andReturn($item);
        if ($item && $code === 'EMI') {
            $repo->shouldReceive('ownOffice')->once()->with((int) $item->EVT_OFFICE_CD)->andReturn((object) ['OFFICE_NM' => 'LA PAZ LC/AO']);
        }
        $definition = config('ips.events.'.$code);
        $repo->shouldReceive('event')->once()->with($definition['id'])->andReturn((object) [
            'EVENT_TYPE_CD' => $definition['id'], 'INB_OTB_IND' => $definition['direction'],
            'RESULT_STATE_IND_CD' => match ($code) {
                'EMI' => 5,
                'CUSTOMS_HOLD' => 1,
                default => 0,
            },
        ]);
        $repo->shouldReceive('reference')->andReturn(true);
        $repo->shouldReceive('eventExists')->andReturn($terminal);
        $repo->shouldReceive('compatible')->andReturn($compatible);
        $repo->shouldReceive('enrich')->andReturnNull();
        $repo->shouldReceive('present')->andReturnUsing(fn ($row) => (new IpsRepository)->present($row));

        return $repo;
    }

    private function item(array $changes = []): object
    {
        return (object) array_replace([
            'MAILITM_PID' => '11111111-1111-4111-8111-111111111111', 'MAILITM_FID' => 'TEST01',
            'MAILITM_LOCAL_ID' => null, 'STATE_IND_CD' => 0, 'EVT_TYPE_CD' => 75,
            'EVT_GMT_DT' => '2026-01-01 12:00:00', 'EVT_OFFICE_CD' => 1, 'DEST_COUNTRY_CD' => 'BO',
            'ORIG_COUNTRY_CD' => 'US', 'MAILITM_WEIGHT' => '1.250', 'MAIL_CLASS_CD' => 'C',
            'DESTINATION_RECEIPT_CONFIRMED' => true,
            'EVT_INNRBAG_PID' => null, 'EVT_RECPTCL_PID' => null,
        ], $changes);
    }

    private function input(array $changes = []): array
    {
        return array_replace([
            'codigo' => 'TEST01', 'event' => 'EMI', 'office_cd' => 1, 'signatory' => 'Receptor',
            'occurred_at' => '2026-01-02T12:00:00-04:00', 'expected_event_cd' => 75,
            'expected_event_at' => '2026-01-01T12:00:00+00:00',
        ], $changes);
    }

    public function test_delivery_uses_ips_procedure_preserves_metadata_and_converts_to_utc(): void
    {
        $repo = $this->repository($this->item());
        $repo->shouldReceive('callProcedure')->once()->with('SP_SET_MAILITM', Mockery::on(fn ($p) => $p['EventType'] === 37 && $p['EventGmtDt'] === '2026-01-02 16:00:00' &&
            $p['EventLocalOffset'] == -4 && $p['Signatory'] === 'Receptor' &&
            $p['Weight'] === '1.250' && $p['DelivInfoValid'] === '1' && (int) $p['StateInd'] === 5
        ));
        $repo->shouldReceive('verifyWrite')->once()->with('11111111-1111-4111-8111-111111111111', 37, '2026-01-02 16:00:00', 'Receptor', null, null, null, null);
        $result = (new IpsWorkflowService($repo))->execute('event', $this->input());
        $this->assertSame(37, $result['event_cd']);
        $this->assertSame('2026-01-02T16:00:00+00:00', $result['event_at']);
    }

    public static function deliveryAfterAttemptOutcomes(): array
    {
        return ['both movements confirmed' => [false], 'delivery verification failed' => [true]];
    }

    #[DataProvider('deliveryAfterAttemptOutcomes')]
    public function test_return_and_delivery_use_the_same_transaction(bool $failDelivery): void
    {
        $connection = DB::connection('sqlite');
        $connection->statement('CREATE TABLE simulated_ips_events (code INTEGER, occurred_at TEXT)');
        $item = $this->item(['EVT_TYPE_CD' => 36]);
        $repo = $this->repository($item, connection: $connection);
        $repo->shouldReceive('event')->once()->with(75)->andReturn((object) [
            'EVENT_TYPE_CD' => 75, 'INB_OTB_IND' => 'I', 'RESULT_STATE_IND_CD' => 0,
        ]);
        $repo->shouldReceive('callProcedure')->twice()->with('SP_SET_MAILITM', Mockery::type('array'))
            ->andReturnUsing(function ($procedure, $parameters) use ($connection) {
                $this->assertSame(1, $connection->transactionLevel());
                $connection->table('simulated_ips_events')->insert([
                    'code' => $parameters['EventType'], 'occurred_at' => $parameters['EventGmtDt'],
                ]);
            });
        $repo->shouldReceive('verifyWrite')->once()->ordered()->with($item->MAILITM_PID, 75, '2026-01-02 15:59:59', null);
        $verification = $repo->shouldReceive('verifyWrite')->once()->ordered()->with(
            $item->MAILITM_PID, 37, '2026-01-02 16:00:00', 'Receptor', null, null, null, null
        );
        if ($failDelivery) {
            $verification->andThrow(new IpsOperationException('Entrega sin confirmar.', 502));
        }
        try {
            $result = (new IpsWorkflowService($repo))->execute('event', $this->input([
                'expected_event_cd' => 36, 'delivery_mode' => 'NO_DOMICILIARIA', 'delivery_attempt_return_confirmed' => true,
            ]));
            $this->assertFalse($failDelivery);
            $this->assertSame(75, $result['delivery_attempt_return_event_cd']);
            $this->assertSame(37, $result['event_cd']);
        } catch (IpsOperationException $e) {
            $this->assertTrue($failDelivery);
            $this->assertSame(502, $e->status);
        }
        $this->assertSame($failDelivery ? [] : [75, 37], $connection->table('simulated_ips_events')->orderBy('occurred_at')->pluck('code')->all());
    }

    public function test_delivery_after_attempt_requires_confirmation_before_writing(): void
    {
        $repo = $this->repository($this->item(['EVT_TYPE_CD' => 36]));
        $repo->shouldNotReceive('callProcedure');
        $this->expectException(IpsOperationException::class);
        (new IpsWorkflowService($repo))->execute('event', $this->input(['expected_event_cd' => 36, 'delivery_mode' => 'NO_DOMICILIARIA']));
    }

    public static function customsDeliveryOutcomes(): array
    {
        return [[31, false], [34, false], [34, true]];
    }

    #[DataProvider('customsDeliveryOutcomes')]
    public function test_customs_return_and_counter_delivery_commit_or_roll_back_together(int $previousEvent, bool $failDelivery): void
    {
        $connection = DB::connection('sqlite');
        $connection->statement('CREATE TABLE simulated_customs_delivery (code INTEGER, occurred_at TEXT, state INTEGER, signatory TEXT)');
        $code = 'LX088737892NL';
        $item = $this->item([
            'MAILITM_FID' => $code, 'EVT_TYPE_CD' => $previousEvent, 'STATE_IND_CD' => 1, 'DEST_COUNTRY_CD' => null,
            'RETENTION_REASON_CD' => 65, 'DESTINATION_RECEIPT_CONFIRMED' => false,
        ]);
        $repo = $this->repository($item, trackingCode: $code, connection: $connection);
        $repo->shouldReceive('user')->once()->with(73)->andReturn(['office_cd' => 1]);
        $repo->shouldReceive('event')->once()->with(38)->andReturn((object) [
            'EVENT_TYPE_CD' => 38, 'INB_OTB_IND' => 'I', 'RESULT_STATE_IND_CD' => 0,
        ]);
        $repo->shouldReceive('callProcedure')->twice()->with('SP_SET_MAILITM', Mockery::type('array'))
            ->andReturnUsing(function ($procedure, $parameters) use ($connection) {
                $this->assertSame(1, $connection->transactionLevel());
                $this->assertSame('BO', $parameters['DestCountry']);
                $connection->table('simulated_customs_delivery')->insert([
                    'code' => $parameters['EventType'], 'occurred_at' => $parameters['EventGmtDt'],
                    'state' => $parameters['StateInd'], 'signatory' => $parameters['Signatory'],
                ]);
            });
        $repo->shouldReceive('verifyWrite')->once()->ordered()
            ->with($item->MAILITM_PID, 38, '2026-01-02 15:59:59', null, null, null, null, 'BO');
        $delivery = $repo->shouldReceive('verifyWrite')->once()->ordered()
            ->with($item->MAILITM_PID, 37, '2026-01-02 16:00:00', 'Receptor', null, null, null, null);
        if ($failDelivery) {
            $delivery->andThrow(new IpsOperationException('Entrega sin confirmar.', 502));
        }

        try {
            $result = (new IpsWorkflowService($repo))->execute('event', $this->input([
                'codigo' => $code, 'expected_event_cd' => $previousEvent, 'actor_user_pid' => 73,
                'delivery_mode' => 'NO_DOMICILIARIA', 'customs_counter_delivery_confirmed' => true,
            ]));
            $this->assertFalse($failDelivery);
            $this->assertSame(38, $result['customs_return_event_cd']);
            $this->assertSame(37, $result['event_cd']);
        } catch (IpsOperationException $exception) {
            $this->assertTrue($failDelivery, $exception->getMessage());
            $this->assertSame(502, $exception->status);
        }

        $movements = $connection->table('simulated_customs_delivery')->orderBy('occurred_at')->get()
            ->map(fn ($event) => [$event->code, $event->state, $event->signatory])->all();
        $this->assertSame($failDelivery ? [] : [[38, 0, null], [37, 5, 'Receptor']], $movements);
    }

    public function test_delivery_autofills_ips_web_client_fields_from_current_package(): void
    {
        Carbon::setTestNow('2026-01-02 16:00:00');
        $repo = $this->repository($this->item());
        $repo->shouldReceive('callProcedure')->once()->with('SP_SET_MAILITM', Mockery::on(fn ($p) => $p['EventType'] === 37 &&
            $p['Office'] === 1 && $p['EventGmtDt'] === '2026-01-02 16:00:00' &&
            $p['DelivLocation'] === 'LA PAZ LC/AO' && $p['Signatory'] === null
        ));
        $repo->shouldReceive('verifyWrite')->once()->with('11111111-1111-4111-8111-111111111111', 37, '2026-01-02 16:00:00', null, null, null, null, null);

        $result = (new IpsWorkflowService($repo))->execute('event', ['codigo' => 'TEST01', 'event' => 'EMI']);

        $this->assertSame(1, $result['office_cd']);
        Carbon::setTestNow();
    }

    public function test_existing_delivery_blocks_another_delivery(): void
    {
        $repo = $this->repository($this->item(), terminal: true);
        $repo->shouldNotReceive('callProcedure');
        $this->expectException(IpsOperationException::class);
        (new IpsWorkflowService($repo))->execute('event', $this->input());
    }

    public function test_stale_expected_state_blocks_write(): void
    {
        $repo = $this->repository($this->item(['EVT_TYPE_CD' => 74]));
        $repo->shouldNotReceive('callProcedure');
        $this->expectExceptionMessage('El estado cambió');
        (new IpsWorkflowService($repo))->execute('event', $this->input());
    }

    public function test_old_timestamp_blocks_write(): void
    {
        $repo = $this->repository($this->item());
        $repo->shouldNotReceive('callProcedure');
        $this->expectExceptionMessage('posterior');
        (new IpsWorkflowService($repo))->execute('event', $this->input(['occurred_at' => '2025-12-31T12:00:00+00:00']));
    }

    public function test_customs_or_transit_is_not_eligible_for_delivery(): void
    {
        $repo = $this->repository($this->item(['EVT_TYPE_CD' => 31]));
        $repo->shouldNotReceive('callProcedure');
        $this->expectExceptionMessage('Primero debes recibir');
        (new IpsWorkflowService($repo))->execute('event', $this->input(['expected_event_cd' => 31]));
    }

    public function test_legacy_customs_return_saves_the_confirmed_country_and_preserves_the_receptacle(): void
    {
        $receptacle = '0c1f439a-c4be-4a45-9d19-d3c540ae116a';
        $item = $this->item([
            'EVT_TYPE_CD' => 34, 'STATE_IND_CD' => 1, 'DEST_COUNTRY_CD' => null,
            'LEGACY_CUSTOMS_RETURN' => true, 'EVT_RECPTCL_PID' => strtoupper($receptacle),
        ]);
        $repo = $this->repository($item, 'CUSTOMS_RETURN');
        $repo->shouldReceive('user')->once()->with(73)->andReturn(['office_cd' => 1]);
        $repo->shouldReceive('customsReturnOfficeCds')->once()->with(strtoupper($receptacle))->andReturn([]);
        $repo->shouldNotReceive('assertOpenCustomsReturnReceptacle');
        $repo->shouldReceive('callProcedure')->once()->with('SP_SET_MAILITM', Mockery::on(fn ($p) =>
            $p['EventType'] === 38 && $p['DestCountry'] === 'BO' && $p['ReceptaclePId'] === $receptacle
        ));
        $repo->shouldReceive('verifyWrite')->once()->with($item->MAILITM_PID, 38, '2026-01-02 16:00:00', 'Receptor', null, $receptacle, null, 'BO');

        $result = (new IpsWorkflowService($repo))->execute('event', $this->input([
            'event' => 'CUSTOMS_RETURN', 'expected_event_cd' => 34, 'receptacle_pid' => $receptacle,
            'actor_user_pid' => 73, 'physical_receipt_confirmed' => true, 'customs_return_destination_confirmed' => true,
        ]));

        $this->assertSame(38, $result['event_cd']);
    }

    public function test_customs_hold_records_event_34_and_keeps_the_package_in_customs(): void
    {
        $code = 'LX088737892NL';
        $item = $this->item([
            'MAILITM_FID' => $code, 'EVT_TYPE_CD' => 31, 'EVT_OFFICE_CD' => 6, 'STATE_IND_CD' => 1,
            'DEST_COUNTRY_CD' => null, 'DESTINATION_RECEIPT_CONFIRMED' => false,
        ]);
        $repo = $this->repository($item, 'CUSTOMS_HOLD', trackingCode: $code);
        $repo->shouldReceive('user')->once()->with(73)->andReturn(['office_cd' => 1]);
        $repo->shouldReceive('callProcedure')->once()->with('SP_SET_MAILITM', Mockery::on(fn ($p) =>
            $p['EventType'] === 34 && $p['StateInd'] === 1 && $p['RetentionReason'] === 65
            && $p['CustomsReleaseStatus'] === null && $p['Office'] === 1 && $p['DestCountry'] === null
        ));
        $repo->shouldReceive('verifyWrite')->once();
        $repo->shouldReceive('verifyCustomsHold')->once()->with($item->MAILITM_PID, '2026-01-02 16:00:00', 1);

        $result = (new IpsWorkflowService($repo))->execute('event', $this->input([
            'codigo' => $code, 'event' => 'CUSTOMS_HOLD', 'expected_event_cd' => 31, 'actor_user_pid' => 73,
            'physical_receipt_confirmed' => true,
        ]));

        $this->assertSame(34, $result['event_cd']);
        $this->assertSame(65, $result['retention_reason_cd']);
    }

    public function test_customs_return_and_dispatch_allow_receipt_in_the_destination_office(): void
    {
        $receptacle = '0c1f439a-c4be-4a45-9d19-d3c540ae116a';
        $item = $this->item([
            'EVT_TYPE_CD' => 31, 'EVT_OFFICE_CD' => 6, 'STATE_IND_CD' => 1,
            'EVT_RECPTCL_PID' => $receptacle, 'DESTINATION_RECEIPT_CONFIRMED' => false,
        ]);
        $steps = [
            'CUSTOMS_RETURN' => [38, 6, ['receptacle_pid' => $receptacle, 'physical_receipt_confirmed' => true]],
            'EDN' => [35, 6, ['next_office_cd' => 14]],
            'EMG' => [32, 14, ['physical_receipt_confirmed' => true]],
        ];

        foreach ($steps as $action => [$event, $office, $fields]) {
            $previousAt = Carbon::parse($item->EVT_GMT_DT, 'UTC');
            $occurredAt = $previousAt->copy()->addHour();
            $repo = $this->repository($item, $action);
            $repo->shouldReceive('user')->once()->with(73)->andReturn(['office_cd' => $office]);
            if ($action === 'CUSTOMS_RETURN') {
                $repo->shouldReceive('customsReturnOfficeCds')->once()->with($receptacle)->andReturn([6]);
                $repo->shouldReceive('assertOpenCustomsReturnReceptacle')->once()->with($receptacle, 6)->andReturn((object) []);
            }
            if ($action === 'EDN') {
                $repo->shouldReceive('isNextOffice')->once()->with(6, 14)->andReturn(true);
            }
            $repo->shouldReceive('callProcedure')->once()->with('SP_SET_MAILITM', Mockery::on(fn ($parameters) =>
                $parameters['EventType'] === $event && $parameters['Office'] === $office
                && $parameters['NextOffice'] === ($fields['next_office_cd'] ?? null)
            ));
            $repo->shouldReceive('verifyWrite')->once()->with(
                $item->MAILITM_PID, $event, $occurredAt->toDateTimeString(), null,
                $fields['next_office_cd'] ?? null, $fields['receptacle_pid'] ?? null, null, null
            );
            $result = (new IpsWorkflowService($repo))->execute('event', $this->input($fields + [
                'event' => $action, 'office_cd' => $office, 'actor_user_pid' => 73, 'signatory' => null,
                'expected_event_cd' => $item->EVT_TYPE_CD, 'expected_event_at' => $previousAt->toIso8601String(),
                'occurred_at' => $occurredAt->toIso8601String(),
            ]));
            $this->assertSame($event, $result['event_cd']);
            $this->assertSame($office, $result['office_cd']);

            $item->EVT_TYPE_CD = $result['event_cd'];
            $item->EVT_OFFICE_CD = $result['office_cd'];
            $item->EVT_GMT_DT = $result['event_at'];
            $item->STATE_IND_CD = 0;
            $item->NEXT_OFFICE_CD = $result['next_office_cd'] ?? null;
        }
    }

    public static function differentOfficeReceiptEvents(): array
    {
        return [[32, null], [35, 14], [38, null]];
    }

    #[DataProvider('differentOfficeReceiptEvents')]
    public function test_confirmed_cross_office_receipt_registers_event_32_only_at_the_operators_office(int $previous, ?int $next): void
    {
        $item = $this->item(['EVT_TYPE_CD' => $previous, 'EVT_OFFICE_CD' => 6, 'NEXT_OFFICE_CD' => $next]);
        $repo = $this->repository($item, 'EMG');
        $repo->shouldReceive('user')->once()->with(73)->andReturn(['office_cd' => 1]);
        $repo->shouldReceive('callProcedure')->once()->with('SP_SET_MAILITM', Mockery::on(fn ($p) =>
            $p['EventType'] === 32 && $p['Office'] === 1 && $p['NextOffice'] === null
        ));
        $repo->shouldReceive('verifyWrite')->once();

        $result = (new IpsWorkflowService($repo))->execute('event', $this->input([
            'event' => 'EMG', 'expected_event_cd' => $previous, 'actor_user_pid' => 73,
            'physical_receipt_confirmed' => true, 'route_mismatch_confirmed' => true,
        ]));

        $this->assertSame(32, $result['event_cd']);
    }

    public static function conflictingNationalSackDestinations(): array
    {
        return [
            'verified at the routed office' => ['TR', 1, true, true],
            'physical receipt without verifying the country' => ['TR', 1, false, false],
            'verified at a different office' => ['TR', 3, true, false],
            'outbound mail from Bolivia' => ['BO', 1, true, false],
        ];
    }

    #[DataProvider('conflictingNationalSackDestinations')]
    public function test_only_a_verified_inbound_sack_receipt_can_correct_the_country(string $origin, int $office, bool $verified, bool $succeeds): void
    {
        $item = $this->item([
            'EVT_TYPE_CD' => 13, 'EVT_OFFICE_CD' => 6, 'NEXT_OFFICE_CD' => 1,
            'STATE_IND_CD' => 6, 'ORIG_COUNTRY_CD' => $origin, 'DEST_COUNTRY_CD' => 'ES', 'RECEIPT_OFFICE_CDS' => [1],
        ]);
        $repo = $this->repository($item, 'EMG');
        $input = $this->input([
            'event' => 'EMG', 'expected_event_cd' => 13, 'office_cd' => $office,
            'actor_user_pid' => 73, 'physical_receipt_confirmed' => true,
        ]);
        if ($verified) {
            $input['bolivian_destination_confirmed'] = true;
        }
        if ($succeeds) {
            $repo->shouldReceive('user')->once()->with(73)->andReturn(['office_cd' => 1]);
            $repo->shouldReceive('callProcedure')->once()->with('SP_SET_MAILITM', Mockery::on(fn ($p) =>
                $p['EventType'] === 32 && $p['DestCountry'] === 'BO' && $p['Office'] === 1
            ));
            $repo->shouldReceive('verifyWrite')->once()->withArgs(fn (...$args) => $args[1] === 32 && $args[7] === 'BO');
        } else {
            $repo->shouldNotReceive('callProcedure');
            $this->expectException(IpsOperationException::class);
        }

        $result = (new IpsWorkflowService($repo))->execute('event', $input);
        $this->assertSame(32, $result['event_cd']);
    }

    public function test_cross_office_customs_hold_keeps_retention_at_the_actual_office(): void
    {
        $item = $this->item(['EVT_TYPE_CD' => 1251, 'EVT_OFFICE_CD' => 6, 'NEXT_OFFICE_CD' => 14, 'STATE_IND_CD' => 1]);
        $repo = $this->repository($item, 'CUSTOMS_HOLD');
        $repo->shouldReceive('user')->once()->with(73)->andReturn(['office_cd' => 1]);
        $repo->shouldReceive('callProcedure')->once()->with('SP_SET_MAILITM', Mockery::on(fn ($p) =>
            $p['EventType'] === 34 && $p['Office'] === 1 && $p['StateInd'] === 1
            && $p['RetentionReason'] === 65 && $p['CustomsReleaseStatus'] === null
        ));
        $repo->shouldReceive('verifyWrite')->once();
        $repo->shouldReceive('verifyCustomsHold')->once();

        $result = (new IpsWorkflowService($repo))->execute('event', $this->input([
            'event' => 'CUSTOMS_HOLD', 'expected_event_cd' => 1251, 'actor_user_pid' => 73,
            'physical_receipt_confirmed' => true, 'cross_office_customs_receipt_confirmed' => true,
        ]));

        $this->assertSame(65, $result['retention_reason_cd']);
    }

    public function test_cross_office_customs_return_records_a_released_item_without_opening_a_sack_in_the_wrong_office(): void
    {
        $receptacle = '0c1f439a-c4be-4a45-9d19-d3c540ae116a';
        $item = $this->item([
            'EVT_TYPE_CD' => 34, 'EVT_OFFICE_CD' => 6, 'STATE_IND_CD' => 1,
            'CUSTOMS_RELEASE_STATUS_CD' => 'IA9', 'EVT_RECPTCL_PID' => $receptacle,
        ]);
        $repo = $this->repository($item, 'CUSTOMS_RETURN');
        $repo->shouldReceive('user')->once()->with(73)->andReturn(['office_cd' => 1]);
        $repo->shouldReceive('customsReturnOfficeCds')->once()->with($receptacle)->andReturn([6]);
        $repo->shouldNotReceive('assertOpenCustomsReturnReceptacle');
        $repo->shouldReceive('callProcedure')->once()->with('SP_SET_MAILITM', Mockery::on(fn ($p) =>
            $p['EventType'] === 38 && $p['Office'] === 1 && $p['StateInd'] === 0 && $p['ReceptaclePId'] === $receptacle
        ));
        $repo->shouldReceive('verifyWrite')->once();

        $result = (new IpsWorkflowService($repo))->execute('event', $this->input([
            'event' => 'CUSTOMS_RETURN', 'expected_event_cd' => 34, 'actor_user_pid' => 73,
            'physical_receipt_confirmed' => true, 'cross_office_customs_receipt_confirmed' => true,
            'receptacle_pid' => $receptacle,
        ]));

        $this->assertSame(38, $result['event_cd']);
    }

    public function test_delivery_in_another_office_is_rejected(): void
    {
        $repo = $this->repository($this->item());
        $repo->shouldNotReceive('callProcedure');
        $this->expectExceptionMessage('Primero debes recibir');
        (new IpsWorkflowService($repo))->execute('event', $this->input(['office_cd' => 2]));
    }

    public function test_ips_state_compatibility_is_enforced(): void
    {
        $repo = $this->repository($this->item(), compatible: false);
        $repo->shouldNotReceive('callProcedure');
        $this->expectExceptionMessage('catálogo de estados');
        (new IpsWorkflowService($repo))->execute('event', $this->input());
    }

    public function test_failed_delivery_keeps_reason_and_does_not_report_emi(): void
    {
        $repo = $this->repository($this->item(['EVT_TYPE_CD' => 74]), 'EMH');
        $repo->shouldReceive('callProcedure')->once()->with('SP_SET_MAILITM', Mockery::on(fn ($p) => $p['EventType'] === 36 && $p['Signatory'] === null && $p['NonDeliveryReason'] === 1 && $p['NonDeliveryMeasure'] === 'A'
        ));
        $repo->shouldReceive('verifyWrite')->once();
        $result = (new IpsWorkflowService($repo))->execute('event', $this->input(['event' => 'EMH', 'expected_event_cd' => 74, 'non_delivery_reason' => 1, 'non_delivery_measure' => 'A']));
        $this->assertSame(36, $result['event_cd']);
    }

    public function test_new_package_creates_both_customer_records(): void
    {
        $repo = $this->repository(code: 'EMA');
        $repo->shouldReceive('callProcedure')->once()->with('SP_SET_MAILITM', Mockery::on(fn ($p) => $p['FId'] === 'TEST01' && $p['EventType'] === 1 && $p['OrigCountry'] === 'BO'
        ));
        $repo->shouldReceive('callProcedure')->once()->with('SP_SET_MAILITM_CUSTOMERS', Mockery::on(fn ($p) => $p['SenderRecipientInd'] === 'S'));
        $repo->shouldReceive('callProcedure')->once()->with('SP_SET_MAILITM_CUSTOMERS', Mockery::on(fn ($p) => $p['SenderRecipientInd'] === 'A'));
        $repo->shouldReceive('verifyWrite')->once();
        $customer = ['name' => 'Prueba', 'address' => 'Calle', 'city' => 'Ciudad', 'country' => 'BO'];
        $result = (new IpsWorkflowService($repo))->execute('create', $this->input([
            'event' => 'EMA', 'mail_class' => 'C', 'origin_country' => 'BO', 'destination_country' => 'US',
            'weight_kg' => 1.25, 'sender' => $customer, 'recipient' => $customer,
        ]));
        $this->assertSame(1, $result['event_cd']);
    }

    private function letterInput(): array
    {
        $customer = ['name' => 'Prueba', 'address' => 'Calle', 'city' => 'Ciudad', 'country' => 'DE'];
        return $this->input([
            'codigo' => 'LW945318163DE', 'event' => 'EMG', 'mail_class' => 'U',
            'origin_country' => 'DE', 'destination_country' => 'BO', 'weight_kg' => 0.140,
            'actor_user_pid' => 73, 'physical_receipt_confirmed' => true,
            'sender' => $customer, 'recipient' => array_replace($customer, ['country' => 'BO']),
        ]);
    }

    public function test_unregistered_l_letter_can_be_created_on_physical_arrival_and_then_delivered(): void
    {
        $repo = $this->repository(code: 'EMG', trackingCode: 'LW945318163DE');
        $repo->shouldReceive('user')->once()->with(73)->andReturn(['office_cd' => 2, 'offices' => [['office_cd' => 1]]]);
        $repo->shouldReceive('callProcedure')->once()->with('SP_SET_MAILITM', Mockery::on(fn ($p) =>
            $p['FId'] === 'LW945318163DE' && $p['EventType'] === 32 && $p['Office'] === 1
            && $p['User'] === 73 && $p['DestCountry'] === 'BO' && $p['ReceptaclePId'] === null
        ));
        $repo->shouldReceive('callProcedure')->twice()->with('SP_SET_MAILITM_CUSTOMERS', Mockery::type('array'));
        $repo->shouldReceive('verifyWrite')->once();
        $result = (new IpsWorkflowService($repo))->execute('create', $this->letterInput());
        $this->assertSame(32, $result['event_cd']);
        $policy = app(\App\Services\IpsStagePolicy::class);
        $this->assertContains('EMI', $policy->actions([
            'event_cd' => 32, 'state_cd' => 0, 'office_cd' => 1, 'destination_country' => 'BO',
        ], 1));
    }

    public static function invalidLetterCreations(): array
    {
        return [
            [['physical_receipt_confirmed' => false], 'físicamente'],
            [['codigo' => 'CP556326695CN'], 'envíos L'],
            [['origin_country' => 'BO'], 'envíos L'],
            [['destination_country' => 'US'], 'envíos L'],
            [['actor_user_pid' => null], 'usuario IPS'],
        ];
    }

    #[DataProvider('invalidLetterCreations')]
    public function test_invalid_letter_creation_never_writes(array $changes, string $message): void
    {
        $input = array_replace($this->letterInput(), $changes);
        $repo = $this->repository(code: 'EMG', trackingCode: $input['codigo']);
        $repo->shouldNotReceive('callProcedure');
        $this->expectExceptionMessage($message);
        (new IpsWorkflowService($repo))->execute('create', $input);
    }

    public function test_letter_creation_requires_the_office_to_belong_to_the_linked_actor(): void
    {
        $repo = $this->repository(code: 'EMG', trackingCode: 'LW945318163DE');
        $repo->shouldReceive('user')->once()->with(73)->andReturn(['office_cd' => 2]);
        $repo->shouldNotReceive('callProcedure');
        $this->expectExceptionMessage('usuario IPS vinculado');
        (new IpsWorkflowService($repo))->execute('create', $this->letterInput());
    }

    public function test_l_letter_delivery_records_emi_and_the_recipient_in_ips(): void
    {
        $repo = $this->repository($this->item(['MAILITM_FID' => 'LW945318163DE', 'EVT_TYPE_CD' => 32]), trackingCode: 'LW945318163DE');
        $repo->shouldReceive('callProcedure')->once()->with('SP_SET_MAILITM', Mockery::on(fn ($p) =>
            $p['FId'] === 'LW945318163DE' && $p['EventType'] === 37
            && $p['Signatory'] === 'Receptor' && (int) $p['StateInd'] === 5
        ));
        $repo->shouldReceive('verifyWrite')->once();
        $result = (new IpsWorkflowService($repo))->execute('event', $this->input([
            'codigo' => 'LW945318163DE', 'expected_event_cd' => 32, 'delivery_mode' => 'NO_DOMICILIARIA',
        ]));
        $this->assertSame(37, $result['event_cd']);
    }

    public static function deliveryWithoutReceipt(): array
    {
        return [[35, 0], [31, 1], [34, 1], [38, 0], [74, 0], [75, 0]];
    }

    #[DataProvider('deliveryWithoutReceipt')]
    public function test_ips_never_writes_delivery_without_destination_reception(int $event, int $state): void
    {
        $repo = $this->repository($this->item([
            'EVT_TYPE_CD' => $event, 'STATE_IND_CD' => $state, 'DESTINATION_RECEIPT_CONFIRMED' => false,
        ]));
        $repo->shouldNotReceive('callProcedure');
        $this->expectExceptionMessage('Primero debes recibir');
        (new IpsWorkflowService($repo))->execute('event', $this->input(['expected_event_cd' => $event]));
    }

    public function test_receipt_requires_physical_confirmation_and_uses_linked_actor(): void
    {
        $repo = $this->repository($this->item(['EVT_TYPE_CD'=>35, 'EVT_OFFICE_CD'=>2, 'NEXT_OFFICE_CD'=>1]), 'EMG');
        $repo->shouldReceive('user')->with(73)->andReturn(['office_cd'=>1]);
        $repo->shouldReceive('callProcedure')->once()->with('SP_SET_MAILITM', Mockery::on(fn ($p) => $p['EventType'] === 32 && $p['User'] === 73 && $p['Office'] === 1 && $p['Signatory'] === null));
        $repo->shouldReceive('verifyWrite')->once();
        $result = (new IpsWorkflowService($repo))->execute('event', $this->input(['event'=>'EMG','expected_event_cd'=>35,'actor_user_pid'=>73,'physical_receipt_confirmed'=>true]));
        $this->assertSame(73, $result['actor_user_pid']);
    }

    public function test_receipt_without_confirmation_never_writes(): void
    {
        $repo = $this->repository($this->item(['EVT_TYPE_CD'=>35, 'EVT_OFFICE_CD'=>2, 'NEXT_OFFICE_CD'=>1]), 'EMG');
        $repo->shouldNotReceive('callProcedure');
        $this->expectExceptionMessage('físicamente');
        (new IpsWorkflowService($repo))->execute('event', $this->input(['event'=>'EMG','expected_event_cd'=>35]));
    }

    public function test_same_office_sack_receipt_registers_only_event_32(): void
    {
        $repo = $this->repository($this->item([
            'EVT_TYPE_CD' => 13, 'STATE_IND_CD' => 6, 'NEXT_OFFICE_CD' => 1, 'RECEIPT_OFFICE_CDS' => [1],
        ]), 'EMG');
        $repo->shouldReceive('user')->once()->with(73)->andReturn(['office_cd' => 1]);
        $repo->shouldReceive('callProcedure')->once()->with('SP_SET_MAILITM', Mockery::on(fn ($parameters) =>
            $parameters['EventType'] === 32 && $parameters['Office'] === 1 && $parameters['NextOffice'] === null
        ));
        $repo->shouldReceive('verifyWrite')->once();

        $result = (new IpsWorkflowService($repo))->execute('event', $this->input([
            'event' => 'EMG', 'expected_event_cd' => 13, 'actor_user_pid' => 73, 'physical_receipt_confirmed' => true,
        ]));

        $this->assertSame(32, $result['event_cd']);
        $this->assertSame(1, $result['office_cd']);
    }

    public function test_wrong_linked_actor_office_never_writes(): void
    {
        $repo = $this->repository($this->item());
        $repo->shouldReceive('user')->with(73)->andReturn(['office_cd'=>2]);
        $repo->shouldNotReceive('callProcedure');
        $this->expectExceptionMessage('usuario IPS vinculado');
        (new IpsWorkflowService($repo))->execute('event', $this->input(['actor_user_pid'=>73]));
    }
}
