<?php

namespace Tests\Support;

use App\Libraries\Mailer;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Config as DatabaseConfig;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\Services;
use ReflectionClass;

/**
 * Base for tests that need the real Ledgerly schema (MySQL-only SQL, no table prefix).
 *
 * Uses a separate MySQL database, never the app's own: DB_TEST_NAME from .env / the environment,
 * default "ledgerly_test" (create it once: CREATE DATABASE ledgerly_test). Host, port, user and password
 * are the app's DB_* settings. The App migrations run once per test run; every test starts with empty
 * business tables (plans and migrations are kept).
 */
abstract class LedgerlyDatabaseTestCase extends CIUnitTestCase
{
    private static bool $migrated = false;

    protected BaseConnection $testDb;

    protected function setUp(): void
    {
        parent::setUp();
        // Rate limits live in the cache: a fresh one per test, kept out of the dev app's cache. The throttler
        // service holds on to the cache it was built with, so it is rebuilt too.
        $this->mockCache();
        Services::resetSingle('throttler');

        $config        = config(Database::class);
        $config->tests = [
            ...$config->default,
            'database' => env('DB_TEST_NAME', 'ledgerly_test'),
            'DBPrefix' => '',
        ];
        if ($config->tests['database'] === $config->default['database']) {
            $this->fail('DB_TEST_NAME must not be the app database.');
        }
        self::forgetConnections();
        $this->testDb = db_connect('tests');

        if (! self::$migrated) {
            service('migrations')->setNamespace('App')->latest('tests');
            self::$migrated = true;
        }
        $this->emptyTables();
        // Emails (sign-up codes, password resets) are collected, never sent.
        Mailer::$outbox = [];
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Mailer::$outbox = null;
        // The next test class may expect the stock (SQLite) 'tests' connection.
        self::forgetConnections();
        $config        = config(Database::class);
        $config->tests = (new Database())->tests;
    }

    private function emptyTables(): void
    {
        $this->testDb->query('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($this->testDb->listTables() as $table) {
            if (! in_array($table, ['migrations', 'plans'], true)) {
                $this->testDb->table($table)->truncate();
            }
        }
        $this->testDb->query('SET FOREIGN_KEY_CHECKS = 1');
    }

    private static function forgetConnections(): void
    {
        // Close them first: a forgotten connection stays open (models keep a reference), and with one left per
        // test the suite runs into MySQL's max_connections.
        $config = new ReflectionClass(DatabaseConfig::class);
        foreach ($config->getStaticPropertyValue('instances') as $connection) {
            $connection->close();
        }
        $config->setStaticPropertyValue('instances', []);
    }
}
