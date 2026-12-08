<?php

namespace Tests\Feature;

use App\Services\IpsRepository;
use App\Services\IpsStagePolicy;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class IpsRepositoryTest extends TestCase
{
    private IpsRepository $ips;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ips.totals_cache_seconds' => 0]);
        config(['database.connections.ips_fixture' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'ips.connection' => 'ips_fixture']);
        $db = DB::connection('ips_fixture');
        $db->statement("ATTACH DATABASE ':memory:' AS dbo");
        $db->statement('CREATE TABLE dbo.L_MAILITMS (MAILITM_PID TEXT, MAILITM_FID TEXT, MAILITM_LOCAL_ID TEXT, MAILITM_WEIGHT NUMERIC, ORIG_COUNTRY_CD TEXT, DEST_COUNTRY_CD TEXT, STATE_IND_CD INTEGER, EVT_TYPE_CD INTEGER, EVT_GMT_DT TEXT, EVT_OFFICE_CD INTEGER, POSTAL_STATUS_CD INTEGER, EVT_RECPTCL_PID TEXT)');
        $db->statement('CREATE TABLE dbo.C_EVENT_TYPES (EVENT_TYPE_CD INTEGER, EVENT_TYPE_NM TEXT, RESULT_STATE_IND_CD INTEGER)');
        $db->statement("CREATE TABLE dbo.N_OWN_OFFICES (OWN_OFFICE_CD INTEGER, OFFICE_NM TEXT, OFFICE_FCD TEXT, VALID_IND TEXT DEFAULT '1')");
        $db->statement('CREATE TABLE dbo.L_MAILITM_EVENTS (MAILITM_PID TEXT, EVENT_TYPE_CD INTEGER, EVENT_GMT_DT TEXT, EVENT_LOCAL_OFFSET INTEGER, EVENT_OFFICE_CD INTEGER, NEXT_OFFICE_CD INTEGER, CUSTOMS_RELEASE_STATUS_CD TEXT)');
        $db->statement('CREATE TABLE dbo.L_MAILITM_CUSTOMERS (MAILITM_PID TEXT, SENDER_PAYEE_IND TEXT, CUSTOMER_NAME TEXT, CUSTOMER_FORENAME TEXT, CUSTOMER_PHONE_NO TEXT, CUSTOMER_CITY TEXT, CUSTOMER_ADDRESS TEXT)');
        $db->statement('CREATE TABLE dbo.L_MAILITM_DELIV_INFOS (MAILITM_PID TEXT, EVENT_TYPE_CD INTEGER, EVENT_GMT_DT TEXT, DELIVERY_AGENT_CD TEXT)');
        $db->table('dbo.N_OWN_OFFICES')->insert(['OWN_OFFICE_CD' => 1, 'OFFICE_NM' => 'Oficina de prueba', 'OFFICE_FCD' => 'BOLPBA']);
        foreach ([32, 37, 61, 74, 75] as $code) {
            $db->table('dbo.C_EVENT_TYPES')->insert(['EVENT_TYPE_CD' => $code, 'EVENT_TYPE_NM' => 'Evento '.$code]);
        }
        foreach ([
            ['PICKUP', 75, 0, 'BO'], ['ROUTE', 74, 0, 'BO'], ['OFFICE', 32, 0, 'BO'],
            ['DELIVERED', 37, 5, 'BO'], ['FOREIGN', 75, 0, 'US'], ['UPDATED', 61, 5, 'BO'],
            ['HISTORIC', 75, 0, 'BO'], ['STOPPED', 75, 0, 'BO'], ['HELD', 75, 1, 'BO'],
        ] as [$code, $event, $state, $country]) {
            $db->table('dbo.L_MAILITMS')->insert([
                'MAILITM_PID' => $code, 'MAILITM_FID' => $code, 'MAILITM_LOCAL_ID' => 'LOCAL-'.$code,
                'MAILITM_WEIGHT' => 1, 'ORIG_COUNTRY_CD' => 'US', 'DEST_COUNTRY_CD' => $country,
                'STATE_IND_CD' => $state, 'EVT_TYPE_CD' => $event, 'EVT_GMT_DT' => '2026-01-01 12:00:00', 'EVT_OFFICE_CD' => 1,
            ]);
        }
        $db->table('dbo.L_MAILITM_EVENTS')->insert([
            ['MAILITM_PID' => 'HISTORIC', 'EVENT_TYPE_CD' => 37],
            ['MAILITM_PID' => 'STOPPED', 'EVENT_TYPE_CD' => 76],
        ]);
        $this->ips = new IpsRepository;
    }

    public function test_pending_excludes_terminal_history_customs_and_foreign_destination(): void
    {
        $result = $this->ips->packages(['status' => 'pending']);
        $this->assertEqualsCanonicalizing(['PICKUP', 'ROUTE', 'OFFICE'], array_column($result['data'], 'codigo'));
    }

    public function test_legacy_attempts_with_a_local_receipt_are_deliverable_in_the_warehouse(): void
    {
        $db = DB::connection('ips_fixture');
        foreach ([
            'LEGACY-VALID' => ['', [[32, 1], [36, 1], [36, 1]]],
            'LEGACY-OTHER-OFFICE' => ['', [[32, 2], [36, 1]]],
            'LEGACY-STALE-RECEIPT' => ['', [[32, 1], [35, 1], [36, 1]]],
            'LEGACY-FOREIGN' => ['US', [[32, 1], [36, 1]]],
            'LEGACY-ON-ROUTE' => ['', [[32, 1], [74, 1]]],
        ] as $code => [$country, $events]) {
            $latest = end($events);
            $db->table('dbo.L_MAILITMS')->insert([
                'MAILITM_PID' => $code, 'MAILITM_FID' => $code, 'ORIG_COUNTRY_CD' => 'MY',
                'DEST_COUNTRY_CD' => $country, 'STATE_IND_CD' => 0, 'EVT_TYPE_CD' => $latest[0],
                'EVT_GMT_DT' => '2026-01-02 12:00:00', 'EVT_OFFICE_CD' => 1,
            ]);
            foreach ($events as $minute => [$event, $office]) {
                $db->table('dbo.L_MAILITM_EVENTS')->insert([
                    'MAILITM_PID' => $code, 'EVENT_TYPE_CD' => $event, 'EVENT_OFFICE_CD' => $office,
                    'EVENT_GMT_DT' => sprintf('2026-01-02 11:%02d:00', $minute),
                ]);
            }
        }

        $results = collect($this->ips->packages(['status' => 'warehouse', 'office_cd' => 1])['data'])->keyBy('codigo');
        $this->assertSame('BO', $results['LEGACY-VALID']['destination_country']);
        $this->assertTrue($results['LEGACY-VALID']['destination_country_inferred']);
        $this->assertContains('DELIVER_AFTER_ATTEMPT', $results['LEGACY-VALID']['allowed_actions']);
        $this->assertContains('EMH', $results['LEGACY-ON-ROUTE']['allowed_actions']);
        foreach (['LEGACY-OTHER-OFFICE', 'LEGACY-STALE-RECEIPT', 'LEGACY-FOREIGN'] as $code) {
            $this->assertFalse($results->has($code));
            $exact = $this->ips->packages(['status' => 'all', 'office_cd' => 1, 'q' => $code])['data'][0];
            $this->assertFalse($exact['destination_country_inferred']);
            $this->assertNotContains('DELIVER_AFTER_ATTEMPT', $exact['allowed_actions']);
        }
    }

    public function test_all_workbench_excludes_outbound_destination_packages(): void
    {
        $result = $this->ips->packages(['status' => 'all', 'office_cd' => 1]);
        $this->assertNotContains('FOREIGN', array_column($result['data'], 'codigo'));
    }

    public function test_postal_return_status_overrides_event13_label(): void
    {
        DB::connection('ips_fixture')->table('dbo.L_MAILITMS')->where('MAILITM_PID', 'FOREIGN')->update(['POSTAL_STATUS_CD' => 7]);
        $result = $this->ips->packages(['status' => 'all', 'q' => 'FOREIGN', 'office_cd' => 1]);
        $this->assertSame('returning', $result['data'][0]['stage']['key']);
        $this->assertSame('Devolución en curso', $result['data'][0]['stage']['label']);
        $this->assertSame([], $result['data'][0]['allowed_actions']);
    }

    public function test_exact_all_search_can_open_outbound_item_for_history_without_actions(): void
    {
        $result = $this->ips->packages(['status' => 'all', 'office_cd' => 1, 'q' => 'FOREIGN']);
        $this->assertSame('FOREIGN', $result['data'][0]['codigo']);
        $this->assertSame([], $result['data'][0]['allowed_actions']);
    }

    public function test_cached_total_never_caches_package_state_or_delivery_actions(): void
    {
        config(['ips.totals_cache_seconds' => 30, 'ips.totals_cache_store' => 'array']);
        $first = $this->ips->packages(['office_cd' => 1]);
        $db = DB::connection('ips_fixture');
        $db->table('dbo.L_MAILITMS')->where('MAILITM_PID', 'OFFICE')->update(['EVT_TYPE_CD' => 37, 'STATE_IND_CD' => 5]);
        $second = $this->ips->packages(['office_cd' => 1]);
        $package = collect($second['data'])->firstWhere('codigo', 'OFFICE');
        $this->assertSame($first['meta']['total'], $second['meta']['total']);
        $this->assertSame('delivered', $package['stage']['key']);
        $this->assertSame([], $package['allowed_actions']);
    }

    public function test_pagination_has_no_duplicate_on_tied_dates(): void
    {
        $first = $this->ips->packages(['status' => 'pending', 'per_page' => 2, 'page' => 1]);
        $second = $this->ips->packages(['status' => 'pending', 'per_page' => 2, 'page' => 2]);
        $this->assertTrue($first['meta']['has_more']);
        $this->assertFalse($second['meta']['has_more']);
        $this->assertCount(3, array_unique(array_merge(array_column($first['data'], 'codigo'), array_column($second['data'], 'codigo'))));
    }

    public function test_delivery_filter_uses_state_even_after_technical_update(): void
    {
        $result = $this->ips->packages(['status' => 'delivered']);
        $this->assertEqualsCanonicalizing(['DELIVERED', 'UPDATED'], array_column($result['data'], 'codigo'));
    }

    public function test_local_identifier_search_is_exact_and_dates_are_utc(): void
    {
        $result = $this->ips->packages(['q' => 'local-pickup']);
        $this->assertSame('PICKUP', $result['data'][0]['codigo']);
        $this->assertSame('2026-01-01T12:00:00.000+00:00', $result['data'][0]['event_at']);
        $this->assertCount(0, $this->ips->packages(['q' => "x' OR 1=1 --"])['data']);
    }

    public function test_missing_event_or_wrong_recipient_fails_verification(): void
    {
        $this->expectException(\App\Exceptions\IpsOperationException::class);
        $this->ips->verifyWrite('PICKUP', 37, '2026-01-01 12:00:00', 'Receptor');
    }

    public function test_customs_return_accepts_the_same_receptacle_uuid_regardless_of_case(): void
    {
        $db = DB::connection('ips_fixture');
        $date = '2026-01-02 12:00:00';
        $receptacle = '11111111-2222-4222-A222-ABCDEFABCDEF';
        $db->table('dbo.C_EVENT_TYPES')->insert(['EVENT_TYPE_CD' => 38, 'RESULT_STATE_IND_CD' => 0]);
        $db->table('dbo.L_MAILITMS')->where('MAILITM_PID', 'OFFICE')->update([
            'EVT_TYPE_CD' => 38, 'EVT_GMT_DT' => $date, 'EVT_RECPTCL_PID' => $receptacle,
        ]);
        $db->table('dbo.L_MAILITM_EVENTS')->insert([
            'MAILITM_PID' => 'OFFICE', 'EVENT_TYPE_CD' => 38, 'EVENT_GMT_DT' => $date,
        ]);

        $this->ips->verifyWrite('OFFICE', 38, $date, null, expectedReceptaclePid: strtolower($receptacle));

        $this->expectExceptionMessage('IPS no confirmó que el paquete quedó asociado al envase recibido.');
        $this->ips->verifyWrite('OFFICE', 38, $date, null, expectedReceptaclePid: '22222222-2222-4222-a222-abcdefabcdef');
    }

    protected function tearDown(): void
    {
        DB::purge('ips_fixture');
        parent::tearDown();
    }

    public function test_incoming_dispatch_uses_destination_and_customer_is_not_sender(): void
    {
        $db = DB::connection('ips_fixture');
        $db->table('dbo.L_MAILITMS')->where('MAILITM_PID', 'OFFICE')->update(['EVT_TYPE_CD' => 35]);
        $db->table('dbo.L_MAILITM_EVENTS')->insert(['MAILITM_PID' => 'OFFICE', 'EVENT_TYPE_CD' => 35, 'EVENT_GMT_DT' => '2026-01-01 12:00:00', 'EVENT_OFFICE_CD' => 1, 'NEXT_OFFICE_CD' => 2]);
        $db->table('dbo.L_MAILITM_CUSTOMERS')->insert([
            ['MAILITM_PID' => 'OFFICE', 'SENDER_PAYEE_IND' => 'S', 'CUSTOMER_NAME' => 'Sender', 'CUSTOMER_CITY' => 'Paris', 'CUSTOMER_PHONE_NO' => '111'],
            ['MAILITM_PID' => 'OFFICE', 'SENDER_PAYEE_IND' => 'A', 'CUSTOMER_NAME' => 'Recipient', 'CUSTOMER_CITY' => 'La Paz', 'CUSTOMER_PHONE_NO' => '222'],
        ]);
        $result = $this->ips->packages(['status' => 'reception', 'office_cd' => 2]);
        $this->assertSame('OFFICE', $result['data'][0]['codigo']);
        $this->assertSame(['EMG'], $result['data'][0]['allowed_actions']);
        $this->assertSame('Recipient', $result['data'][0]['recipient']);
        $this->assertSame('222', $result['data'][0]['phone']);
        $this->assertSame('La Paz', $result['data'][0]['city']);
        $this->assertCount(0, $this->ips->packages(['status' => 'reception', 'office_cd' => 1])['data']);
    }

    public function test_international_sack_arrival_is_pending_only_at_its_declared_destination(): void
    {
        $db = DB::connection('ips_fixture');
        $db->table('dbo.L_MAILITMS')->insert([
            'MAILITM_PID' => 'SACK', 'MAILITM_FID' => 'SACK', 'MAILITM_LOCAL_ID' => 'LOCAL-SACK',
            'MAILITM_WEIGHT' => 1, 'ORIG_COUNTRY_CD' => 'MY', 'DEST_COUNTRY_CD' => 'BO',
            'STATE_IND_CD' => 6, 'EVT_TYPE_CD' => 13, 'EVT_GMT_DT' => '2026-01-02 12:00:00', 'EVT_OFFICE_CD' => 1,
        ]);
        $db->table('dbo.L_MAILITM_EVENTS')->insert([
            'MAILITM_PID' => 'SACK', 'EVENT_TYPE_CD' => 13, 'EVENT_GMT_DT' => '2026-01-02 12:00:00',
            'EVENT_OFFICE_CD' => 1, 'NEXT_OFFICE_CD' => 2,
        ]);

        $destination = $this->ips->packages(['status' => 'pending', 'office_cd' => 2, 'q' => 'SACK']);
        $this->assertSame(['SACK'], array_column($destination['data'], 'codigo'));
        $this->assertSame(['EMG'], $destination['data'][0]['allowed_actions']);
        $this->assertSame([], $this->ips->packages(['status' => 'pending', 'office_cd' => 1, 'q' => 'SACK'])['data']);
        $this->assertSame([], $this->ips->packages(['status' => 'pending', 'office_cd' => 3, 'q' => 'SACK'])['data']);

        $db->table('dbo.L_MAILITM_EVENTS')->where('MAILITM_PID', 'SACK')->update(['NEXT_OFFICE_CD' => 1]);
        $sameOffice = $this->ips->packages(['status' => 'reception', 'office_cd' => 1, 'q' => 'SACK']);
        $this->assertSame(['SACK'], array_column($sameOffice['data'], 'codigo'));
        $this->assertSame(['EMG'], $sameOffice['data'][0]['allowed_actions']);
        $this->assertSame([], $this->ips->packages(['status' => 'reception', 'office_cd' => 2, 'q' => 'SACK'])['data']);
    }

    public function test_technical_update_preserves_operational_stage_and_expected_event(): void
    {
        $db = DB::connection('ips_fixture');
        $db->table('dbo.L_MAILITMS')->where('MAILITM_PID', 'OFFICE')->update(['EVT_TYPE_CD' => 61]);
        $db->table('dbo.L_MAILITM_EVENTS')->insert(['MAILITM_PID' => 'OFFICE', 'EVENT_TYPE_CD' => 32, 'EVENT_GMT_DT' => '2025-12-31 12:00:00', 'EVENT_OFFICE_CD' => 1]);
        $package = $this->ips->packages(['q' => 'OFFICE', 'office_cd' => 1])['data'][0];
        $this->assertSame(61, $package['event_cd']);
        $this->assertSame(32, $package['operational_event_cd']);
        $this->assertSame('received', $package['stage']['key']);
        $this->assertContains('EMI', $package['allowed_actions']);
        $this->assertNotContains('EMG', $package['allowed_actions']);

        $workflowPackage = $this->ips->packages(['q' => 'OFFICE', 'office_cd' => 1, 'event_cd' => 32]);
        $this->assertSame(['OFFICE'], array_column($workflowPackage['data'], 'codigo'));
        $this->assertSame(61, $workflowPackage['data'][0]['event_cd']);
        $this->assertSame(32, $workflowPackage['data'][0]['operational_event_cd']);
    }

    public static function destinationCustomsResults(): array
    {
        return [
            'legacy record without code' => [null, ['CUSTOMS_RETURN']],
            'authorized import' => ['IA9', ['CUSTOMS_RETURN']],
            'result without release authorization' => ['ZZZ', []],
        ];
    }

    #[DataProvider('destinationCustomsResults')]
    public function test_destination_customs_uses_the_recorded_outcome_after_a_technical_update(?string $status, array $actions): void
    {
        $db = DB::connection('ips_fixture');
        $db->table('dbo.L_MAILITMS')->where('MAILITM_PID', 'OFFICE')->update([
            'EVT_TYPE_CD' => 61, 'STATE_IND_CD' => 1,
        ]);
        foreach ([
            [1251, '2025-12-30 12:00:00', 2, 1, null],
            [34, '2025-12-31 12:00:00', 1, null, $status],
            [61, '2026-01-01 12:00:00', 1, null, null],
        ] as [$event, $date, $office, $nextOffice, $eventStatus]) {
            $db->table('dbo.L_MAILITM_EVENTS')->insert([
                'MAILITM_PID' => 'OFFICE', 'EVENT_TYPE_CD' => $event, 'EVENT_GMT_DT' => $date,
                'EVENT_OFFICE_CD' => $office, 'NEXT_OFFICE_CD' => $nextOffice,
                'CUSTOMS_RELEASE_STATUS_CD' => $eventStatus,
            ]);
        }

        $package = $this->ips->packages(['q' => 'OFFICE', 'office_cd' => 1])['data'][0];
        $this->assertSame(61, $package['event_cd']);
        $this->assertSame(34, $package['operational_event_cd']);
        $this->assertTrue($package['destination_customs_route']);
        $this->assertSame($status, $package['customs_release_status_cd']);
        $this->assertSame($actions, $package['allowed_actions']);

        $this->assertSame([], app(IpsStagePolicy::class)->actions($package, 2));
    }
}
