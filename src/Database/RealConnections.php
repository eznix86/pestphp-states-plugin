<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use LogicException;
use PDOException;
use ReflectionProperty;

final class RealConnections
{
    private const array DRIVERS = ['mysql', 'mariadb', 'pgsql'];

    private readonly DatabaseManager $db;

    private readonly Connection $original;

    private readonly Connection $main;

    /**
     * @var array<string, mixed>
     */
    private readonly array $config;

    /**
     * @var list<Connection>
     */
    private array $opened = [];

    private bool $released = false;

    public function __construct(private readonly Application $app, private readonly string $name)
    {
        $this->config = self::configOf($app, $name);
        $this->db = $app->make(DatabaseManager::class);
        $this->original = $this->db->connection($name);
        $this->main = $this->open(new ConnectionFactory($app));
        $this->tune($this->main, true);
        $this->use($this->main);
    }

    public static function assertSupported(Application $app, string $name): void
    {
        self::configOf($app, $name);
    }

    public function main(): Connection
    {
        return $this->main;
    }

    public function request(): Connection
    {
        $connection = $this->open(new ProbingFactory($this->app));
        $this->tune($connection, false);

        return $connection;
    }

    public function use(Connection $connection): void
    {
        $property = new ReflectionProperty(DatabaseManager::class, 'connections');
        $connections = $property->getValue($this->db);
        assert(is_array($connections));
        $connections[$this->name] = $connection;
        $property->setValue($this->db, $connections);
    }

    /**
     * @param  list<string>  $tables
     */
    public function reseed(array $tables, bool $guard = false): void
    {
        if ($tables === []) {
            return;
        }

        if ($guard) {
            $this->refuseData($tables);
        }

        try {
            $this->truncate($tables);
        } catch (PDOException $e) {
            if (! LockErrors::timedOut($e)) {
                throw $e;
            }

            throw new LogicException(sprintf('onConnection() empties [%s] before each replay, but another connection holds them. A transaction left open by the test (RefreshDatabase) blocks this: use DatabaseTruncation for this test.', implode(', ', $tables)), previous: $e);
        }
    }

    public function release(): void
    {
        if ($this->released) {
            return;
        }

        $this->released = true;
        $this->use($this->original);

        foreach ($this->opened as $connection) {
            $connection->disconnect();
        }

        $this->opened = [];
    }

    /**
     * @return array<string, mixed>
     */
    private static function configOf(Application $app, string $name): array
    {
        $config = $app->make(Repository::class)->get('database.connections.'.$name);

        if (! is_array($config)) {
            throw new LogicException(sprintf('onConnection() found no database connection named [%s] in config/database.php.', $name));
        }

        $driver = $config['driver'] ?? null;

        if (! is_string($driver) || ! in_array($driver, self::DRIVERS, true)) {
            throw new LogicException(sprintf('onConnection() needs MySQL, MariaDB or PostgreSQL, and [%s] uses %s. SQLite has no row locks to share: drop onConnection() to use the simulator.', $name, is_string($driver) ? $driver : 'an unknown driver'));
        }

        return array_filter($config, is_string(...), ARRAY_FILTER_USE_KEY);
    }

    private function open(ConnectionFactory $factory): Connection
    {
        $connection = (new DatabaseManager($this->app, $factory))->connectUsing($this->name, $this->config);

        if (! $connection instanceof Connection) {
            throw new LogicException(sprintf('onConnection() could not open [%s].', $this->name));
        }

        $connection->getPdo();
        $this->opened[] = $connection;

        return $connection;
    }

    private function tune(Connection $connection, bool $main): void
    {
        if ($connection->getDriverName() === 'pgsql') {
            $connection->getPdo()->exec(sprintf("set lock_timeout = '%dms'", $main ? 2000 : 100));

            return;
        }

        $rollsBack = $connection->scalar('select @@innodb_rollback_on_timeout');

        if (is_numeric($rollsBack) && (int) $rollsBack === 1) {
            throw new LogicException('onConnection() needs innodb_rollback_on_timeout = OFF, so a request that waits for a lock keeps its transaction.');
        }

        $connection->getPdo()->exec(sprintf('set session innodb_lock_wait_timeout = %d, session lock_wait_timeout = 2', $main ? 2 : 1));
    }

    /**
     * @param  list<string>  $tables
     */
    private function refuseData(array $tables): void
    {
        foreach ($tables as $table) {
            if ($this->main->table($table)->exists()) {
                throw new LogicException(sprintf('onConnection() empties [%s] before each replay, and [%s] holds rows. Point the connection at a test database.', implode(', ', $tables), $table));
            }
        }
    }

    /**
     * @param  list<string>  $tables
     */
    private function truncate(array $tables): void
    {
        $grammar = $this->main->getQueryGrammar();
        $quoted = array_map(fn (string $table): string => $grammar->wrapTable($table), $tables);

        if ($this->main->getDriverName() === 'pgsql') {
            $this->main->getPdo()->exec('truncate table '.implode(', ', $quoted).' restart identity cascade');

            return;
        }

        $this->main->getPdo()->exec('set foreign_key_checks = 0');

        try {
            foreach ($quoted as $table) {
                $this->main->getPdo()->exec('truncate table '.$table);
            }
        } finally {
            $this->main->getPdo()->exec('set foreign_key_checks = 1');
        }
    }
}
