<?php

namespace Tests\Feature;

use App\Jobs\CheckTaskSchedulingConfigurationJob;
use App\Services\ReportService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Once the configuration is cached, Laravel no longer loads the .env file
 * and env() returns null outside of the config files.
 */
class CachedConfigurationTest extends TestCase
{
    use DatabaseTransactions;

    private array $originalServer;

    private array $originalEnv;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalServer = $_SERVER;
        $this->originalEnv = $_ENV;

        foreach ( [ 'DB_PREFIX', 'QUEUE_CONNECTION' ] as $name ) {
            unset( $_SERVER[ $name ], $_ENV[ $name ] );

            $this->assertNull( env( $name ) );
        }
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->originalServer;
        $_ENV = $this->originalEnv;

        parent::tearDown();
    }

    public function test_best_products_report_uses_the_configured_table_prefix(): void
    {
        $this->assertNotSame( '', config( 'database.connections.' . config( 'database.default' ) . '.prefix' ) );

        $report = app( ReportService::class )->getProductSalesDiff(
            ns()->date->copy()->startOfDay()->toDateTimeString(),
            ns()->date->copy()->endOfDay()->toDateTimeString(),
            'using_sales_desc'
        );

        $this->assertArrayHasKey( 'current', $report );
        $this->assertArrayHasKey( 'previous', $report );
    }

    public function test_sync_queue_is_not_reported_as_a_running_worker(): void
    {
        config( [ 'queue.default' => 'sync' ] );
        ns()->option->delete( 'ns_jobs_last_activity' );

        ( new CheckTaskSchedulingConfigurationJob )->handle();

        $this->assertNull( ns()->option->get( 'ns_jobs_last_activity' ) );
    }
}
