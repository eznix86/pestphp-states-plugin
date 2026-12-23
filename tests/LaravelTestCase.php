<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests;

use Eznix86\PestStates\StatesServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase;
use RuntimeException;

abstract class LaravelTestCase extends TestCase
{
    private static mixed $lock = null;

    use RefreshDatabase {
        beginDatabaseTransaction as private beginRefreshedTransaction;
        refreshTestDatabase as private refreshFreshDatabase;
    }

    /**
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [StatesServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $driver = getenv('DB_CONNECTION') ?: 'sqlite';
        self::lockDatabase($driver);

        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', match ($driver) {
            'mysql' => [
                'driver' => 'mysql',
                'host' => '127.0.0.1',
                'port' => (int) (getenv('DB_PORT') ?: 3307),
                'database' => 'pest_states_test',
                'username' => getenv('DB_USERNAME') ?: 'root',
                'password' => getenv('DB_PASSWORD') ?: '',
            ],
            'mariadb' => [
                'driver' => 'mariadb',
                'host' => '127.0.0.1',
                'port' => (int) (getenv('DB_PORT') ?: 3306),
                'database' => 'pest_states_test',
                'username' => getenv('DB_USERNAME') ?: 'root',
                'password' => getenv('DB_PASSWORD') ?: '',
            ],
            'pgsql' => [
                'driver' => 'pgsql',
                'host' => '127.0.0.1',
                'port' => (int) (getenv('DB_PORT') ?: 5432),
                'database' => 'pest_states_test',
                'username' => getenv('DB_USERNAME') ?: 'postgres',
                'password' => getenv('DB_PASSWORD') ?: '',
            ],
            default => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true],
        });
    }

    private static function lockDatabase(string $driver): void
    {
        if (self::$lock !== null || $driver === 'sqlite' || getenv('PEST_STATES_NESTED') !== false) {
            return;
        }

        $port = getenv('DB_PORT') ?: ['mysql' => '3307', 'mariadb' => '3306', 'pgsql' => '5432'][$driver] ?? '0';
        $lock = fopen(sys_get_temp_dir().'/pest-states-'.$driver.'-'.$port.'.lock', 'c');

        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('The test database is in use by another run, and its lock could not be taken.');
        }

        self::$lock = $lock;
    }

    protected function refreshTestDatabase(): void
    {
        if (getenv('PEST_STATES_NESTED') === false || (getenv('DB_CONNECTION') ?: 'sqlite') === 'sqlite') {
            $this->refreshFreshDatabase();

            return;
        }

        if (! RefreshDatabaseState::$migrated) {
            $this->artisan('migrate');
            RefreshDatabaseState::$migrated = true;
        }

        $this->beginDatabaseTransaction();
    }

    public function beginDatabaseTransaction(): void
    {
        $this->truncateTables();

        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->beginRefreshedTransaction();
        }
    }

    protected function truncateTables(): void
    {
        $connection = DB::connection();

        if ($connection->getDriverName() === 'sqlite') {
            return;
        }

        $tables = array_values(array_column(array_filter(
            $connection->getSchemaBuilder()->getTables(),
            fn (array $table): bool => $table['name'] !== 'migrations' && in_array($table['schema'], [$connection->getDatabaseName(), 'public'], true),
        ), 'name'));

        if ($tables === []) {
            return;
        }

        if ($connection->getDriverName() === 'pgsql') {
            $connection->unprepared('truncate '.implode(', ', array_map(fn (string $t): string => '"'.$t.'"', $tables)).' restart identity cascade');

            return;
        }

        $connection->unprepared('set foreign_key_checks = 0');

        try {
            array_map(fn (string $t) => $connection->unprepared('truncate table `'.$t.'`'), $tables);
        } finally {
            $connection->unprepared('set foreign_key_checks = 1');
        }
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Fixtures/Laravel/migrations');
    }
}
