<?php

declare(strict_types=1);

namespace Semitexa\Platform\Settings\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Auth\Event\UserDeleted;
use Semitexa\Core\Environment;
use Semitexa\Core\Support\CoroutineLocal;
use Semitexa\Core\Tenant\DefaultTenantContextStore;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\Settings\Application\Service\PersonalSettingClaims;
use Semitexa\Platform\Settings\Application\Service\SettingsStore;
use Semitexa\Platform\Settings\Application\Service\UserDeletedSettingsListener;

/**
 * A setting written inside the caller's transaction rolls back with it
 * (tk-getadapter-writes-escape-transactions).
 *
 * The store's raw SQL went through getAdapter(), which under the Swoole pool
 * takes a connection of its own and autocommits: a caller that rolled back
 * still found the setting saved. In CLI the pool is one connection, so only a
 * coroutine pool on MySQL shows it; elsewhere this test skips.
 */
final class SettingsWriteJoinsTransactionTest extends TestCase
{
    /** Unique per run: the test deletes only its own rows in a database others use (review). */
    private static string $module = '';

    protected function setUp(): void
    {
        self::$module = 'tx-probe-' . bin2hex(random_bytes(6));
        CoroutineLocal::resetCliStore();
    }

    protected function tearDown(): void
    {
        CoroutineLocal::resetCliStore();
    }

    #[Test]
    public function a_setting_written_in_a_rolled_back_transaction_is_not_saved(): void
    {
        $this->requireMysql();
        $outcome = null;
        $failure = null;
        $hooks = \Swoole\Runtime::getHookFlags();
        \Swoole\Runtime::enableCoroutine(SWOOLE_HOOK_ALL);
        try {
            \Swoole\Coroutine\run(function () use (&$outcome, &$failure): void {
                $orm = new OrmManager();
                $count = static fn (): int => count($orm->getQueryAdapter()->execute(
                    'SELECT id FROM `platform_settings` WHERE module_key = :m',
                    ['m' => self::$module],
                )->rows);
                try {
                    $store = (new \ReflectionClass(SettingsStore::class))->newInstanceWithoutConstructor();
                    (new \ReflectionProperty(SettingsStore::class, 'orm'))->setValue($store, $orm);
                    // Only the deliberate rollback is caught, by identity: a write
                    // or a transaction start that fails fails the test (review).
                    $probe = new \RuntimeException('deliberate rollback');
                    $rolledBack = static function (\RuntimeException $e) use ($probe): void {
                        if ($e !== $probe) {
                            throw $e;
                        }
                    };
                    try {
                        $orm->getTransactionManager()->run(static function () use ($store, $probe): void {
                            $store->set(self::$module, 'inserted', 'a');
                            throw $probe;
                        });
                    } catch (\RuntimeException $e) {
                        $rolledBack($e);
                    }
                    $outcome['insert'] = $count();
                    $outcome['insert_read'] = $store->get(self::$module, 'inserted');

                    // The UPDATE path: a row that exists, changed and rolled back.
                    $store->set(self::$module, 'updated', 'before');
                    try {
                        $orm->getTransactionManager()->run(static function () use ($store, $probe, &$outcome): void {
                            $store->set(self::$module, 'updated', 'after');
                            // Read through the store inside: both caches now hold "after".
                            $outcome['inside'] = [$store->get(self::$module, 'updated'), $store->getAll(self::$module)['updated'] ?? null];
                            throw $probe;
                        });
                    } catch (\RuntimeException $e) {
                        $rolledBack($e);
                    }
                    $outcome['after'] = [$store->get(self::$module, 'updated'), $store->getAll(self::$module)['updated'] ?? null];
                    $outcome['update'] = $orm->getQueryAdapter()->execute(
                        'SELECT value FROM `platform_settings` WHERE module_key = :m AND setting_key = :k',
                        ['m' => self::$module, 'k' => 'updated'],
                    )->rows[0]['value'] ?? null;
                } catch (\Throwable $e) {
                    $failure = $e;
                } finally {
                    try {
                        // Only this run's rows: its own key, the tenant and the global scope it wrote in (review).
                        $orm->getQueryAdapter()->execute(
                            'DELETE FROM `platform_settings` WHERE module_key = :m AND tenant_id = :t AND user_id IS NULL',
                            ['m' => self::$module, 't' => TenantContextAccess::tenantIdOrDefault(null)],
                        );
                    } catch (\Throwable $e) {
                        $failure ??= $e;
                    } finally {
                        $orm->shutdown();
                    }
                }
            });
        } finally {
            // Hooks off outside a coroutine (switched on there they broke PDO in
            // later tests), and every later Co\run() hooking as it did before.
            \Swoole\Runtime::enableCoroutine(0);
            \Swoole\Coroutine::set(['hook_flags' => $hooks ?: SWOOLE_HOOK_ALL]);
        }

        if ($failure !== null) {
            throw $failure;
        }
        self::assertSame(0, $outcome['insert'], 'the inserted setting rolled back with the transaction');
        self::assertSame('"before"', $outcome['update'], 'the updated setting rolled back with the transaction');
        self::assertNull($outcome['insert_read'], 'a read after the rollback finds no inserted setting');
        self::assertSame(['after', 'after'], $outcome['inside'], 'inside, the store reads what it wrote');
        self::assertSame(['before', 'before'], $outcome['after'], 'after the rollback, neither cache serves the rolled-back value');
    }

    /**
     * What SQLite cannot show: MySQL compares the column without case or
     * accents, and only its pooled connections write at the same time.
     */
    #[Test]
    public function on_mysql_values_differ_by_bytes_and_a_race_has_one_winner(): void
    {
        $this->requireMysql();
        $module = self::$module;
        $outcome = [];
        $failure = null;
        $hooks = \Swoole\Runtime::getHookFlags();
        \Swoole\Runtime::enableCoroutine(SWOOLE_HOOK_ALL);
        try {
            \Swoole\Coroutine\run(static function () use ($module, &$outcome, &$failure): void {
                $orm = new OrmManager();
                $tenants = new DefaultTenantContextStore();
                $store = (new \ReflectionClass(SettingsStore::class))->newInstanceWithoutConstructor();
                $claims = (new \ReflectionClass(PersonalSettingClaims::class))->newInstanceWithoutConstructor();
                foreach ([$store, $claims] as $service) {
                    (new \ReflectionProperty($service, 'orm'))->setValue($service, $orm);
                    (new \ReflectionProperty($service, 'tenantContextStore'))->setValue($service, $tenants);
                }
                (new \ReflectionProperty($claims, 'settings'))->setValue($claims, $store);
                try {
                    $store->set($module, 'theme', 'Dark');
                    $store->setForUser($module, 'theme', 'Dark', 'ann');
                    $outcome['case'] = [
                        $store->claim($module, 'theme', 'dark', 'x'),
                        $claims->claimForUser($module, 'theme', 'dark', 'x', 'ann'),
                        $store->claim($module, 'theme', 'Dark', 'ґ'),
                        $claims->claimForUser($module, 'theme', 'Dark', 'ґ', 'ann'),
                        $claims->claimForUser($module, 'theme', 'ґ', 'y', 'ann'),
                    ];

                    foreach ([['first', null, 'ann'], ['next', 'start', 'ann'], ['site', null, null]] as [$key, $expected, $user]) {
                        if ($expected !== null) {
                            $store->setForUser($module, $key, $expected, 'ann');
                        }
                        $wins = [];
                        $group = new \Swoole\Coroutine\WaitGroup();
                        for ($i = 0; $i < 6; $i++) {
                            $group->add();
                            \Swoole\Coroutine::create(static function () use ($store, $claims, $module, $key, $expected, $user, $i, $group, &$wins, &$failure): void {
                                try {
                                    if ($user === null
                                        ? $store->claim($module, $key, $expected, 'writer-' . $i)
                                        : $claims->claimForUser($module, $key, $expected, 'writer-' . $i, $user)) {
                                        $wins[] = 'writer-' . $i;
                                    }
                                } catch (\Throwable $e) {
                                    $failure = $e;
                                } finally {
                                    $group->done();
                                }
                            });
                        }
                        $group->wait();
                        $kept = $user === null ? $store->get($module, $key) : $store->getForUser($module, $key, $user);
                        $outcome[$key] = [count($wins), ($wins[0] ?? null) === $kept];
                    }

                    // One whose transaction began before the winner's write does not see it until the end of it.
                    $orm->getTransactionManager()->run(static function () use ($orm, $store, $module, &$outcome, &$failure): void {
                        $orm->getQueryAdapter()->execute('SELECT 1 FROM `platform_settings` LIMIT 1');
                        $before = $store->get($module, 'lock');
                        $group = new \Swoole\Coroutine\WaitGroup(1);
                        \Swoole\Coroutine::create(static function () use ($store, $module, $group, &$failure): void {
                            try {
                                $store->set($module, 'lock', 'winner');
                            } catch (\Throwable $e) {
                                $failure = $e;
                            } finally {
                                $group->done();
                            }
                        });
                        $group->wait();
                        $outcome['lost'] = [$before, $store->claim($module, 'lock', null, 'mine'), $store->get($module, 'lock')];
                    });
                    $outcome['lost'][] = $store->get($module, 'lock');
                } catch (\Throwable $e) {
                    $failure = $e;
                } finally {
                    try {
                        $orm->getQueryAdapter()->execute(
                            'DELETE FROM `platform_settings` WHERE module_key = :m AND tenant_id = :t',
                            ['m' => $module, 't' => TenantContextAccess::tenantIdOrDefault($tenants->tryGet())],
                        );
                    } catch (\Throwable $e) {
                        $failure ??= $e;
                    } finally {
                        $orm->shutdown();
                    }
                }
            });
        } finally {
            \Swoole\Runtime::enableCoroutine(0);
            \Swoole\Coroutine::set(['hook_flags' => $hooks ?: SWOOLE_HOOK_ALL]);
        }

        if ($failure !== null) {
            throw $failure;
        }
        self::assertSame(
            [
                'case' => [false, false, true, true, true],
                'first' => [1, true],
                'next' => [1, true],
                'site' => [1, true],
                'lost' => [null, false, null, 'winner'],
            ],
            $outcome,
        );
    }

    /** A rolled-back savepoint drops what its reads cached, and the outer commit keeps it dropped (review). */
    #[Test]
    public function a_rolled_back_savepoint_leaves_no_cached_value_behind(): void
    {
        $orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $orm->getAdapter()->execute('CREATE TABLE platform_settings (id TEXT PRIMARY KEY, tenant_id TEXT, user_id TEXT,
            module_key TEXT NOT NULL, setting_key TEXT NOT NULL, value TEXT NOT NULL, created_at TEXT, updated_at TEXT, updated_by TEXT)');
        $store = (new \ReflectionClass(SettingsStore::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(SettingsStore::class, 'orm'))->setValue($store, $orm);
        $store->set(self::$module, 'k', 'before');
        $probe = new \RuntimeException('deliberate rollback');
        $seen = [];

        $orm->getTransactionManager()->run(static function () use ($orm, $store, $probe, &$seen): void {
            try {
                $orm->getTransactionManager()->run(static function () use ($store, $probe, &$seen): void {
                    $store->set(self::$module, 'k', 'after');
                    $seen['inside'] = [$store->get(self::$module, 'k'), $store->getAll(self::$module)['k'] ?? null];
                    throw $probe;
                });
            } catch (\RuntimeException $e) {
                if ($e !== $probe) {
                    throw $e;
                }
            }
            $seen['outer'] = [$store->get(self::$module, 'k'), $store->getAll(self::$module)['k'] ?? null];
        });
        $seen['committed'] = [$store->get(self::$module, 'k'), $store->getAll(self::$module)['k'] ?? null];

        self::assertSame(['after', 'after'], $seen['inside']);
        self::assertSame(['before', 'before'], $seen['outer'], 'the savepoint rollback dropped both caches');
        self::assertSame(['before', 'before'], $seen['committed']);
    }

    /**
     * A commit that threw may have gone through or not; a value read and cached
     * during it must not outlive it (tk-failed-commit-keeps-cached-write). The
     * cache drop ran on a rollback only, so a failed COMMIT left the uncommitted
     * value cached. A deferred foreign key makes this COMMIT fail.
     */
    #[Test]
    public function a_failed_commit_leaves_no_cached_value_behind(): void
    {
        $orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $db = $orm->getAdapter();
        $db->execute('CREATE TABLE platform_settings (id TEXT PRIMARY KEY, tenant_id TEXT, user_id TEXT,
            module_key TEXT NOT NULL, setting_key TEXT NOT NULL, value TEXT NOT NULL, created_at TEXT, updated_at TEXT, updated_by TEXT)');
        $db->execute('PRAGMA foreign_keys = ON');
        $db->execute('CREATE TABLE fk_parent (id INTEGER PRIMARY KEY)');
        $db->execute('CREATE TABLE fk_child (parent_id INTEGER REFERENCES fk_parent(id) DEFERRABLE INITIALLY DEFERRED)');
        $store = (new \ReflectionClass(SettingsStore::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(SettingsStore::class, 'orm'))->setValue($store, $orm);
        $store->set(self::$module, 'k', 'before');
        $inside = null;

        try {
            $orm->getTransactionManager()->run(static function ($tx) use ($store, &$inside): void {
                $store->set(self::$module, 'k', 'after');
                $inside = [$store->get(self::$module, 'k'), $store->getAll(self::$module)['k'] ?? null];
                $tx->execute('INSERT INTO fk_child (parent_id) VALUES (404)');
            });
            self::fail('the deferred foreign key must fail the COMMIT');
        } catch (\PDOException) {
        }

        self::assertSame(['after', 'after'], $inside, 'cached during the transaction');
        self::assertSame(['before', 'before'], [$store->get(self::$module, 'k'), $store->getAll(self::$module)['k'] ?? null], 'neither cache serves what did not commit');
    }

    /**
     * tk-deleted-account-request-writes-settings, on two connections: the account is on its way out and not gone yet when a
     * request of it writes, or it went already. In a transaction the writer sees the table as it was when that began, and
     * so not that the account went.
     */
    #[Test]
    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function on_mysql_a_personal_setting_written_beside_the_deletion_of_its_user_is_gone(bool $inATransaction, bool $afterIt): void
    {
        $this->requireMysql();
        $user = 'late-' . bin2hex(random_bytes(6));
        $module = self::$module;
        $stored = $failure = null;
        $hooks = \Swoole\Runtime::getHookFlags();
        \Swoole\Runtime::enableCoroutine(SWOOLE_HOOK_ALL);
        try {
            \Swoole\Coroutine\run(static function () use ($user, $module, $inATransaction, $afterIt, &$stored, &$failure): void {
                [$deleting, $writing] = [new OrmManager(), new OrmManager(connectionName: 'late-writes')];
                $keys = static fn (): array => array_column($deleting->getAdapter()->execute('SELECT setting_key FROM platform_settings WHERE user_id = :id', ['id' => $user])->rows, 'setting_key');
                try {
                    [$settings, $listener] = [new SettingsStore(), new UserDeletedSettingsListener()];
                    foreach ([[$settings, 'orm', $writing], [$settings, 'tenantContextStore', new DefaultTenantContextStore()], [$listener, 'settings', $settings], [$listener, 'orm', $deleting]] as [$service, $property, $value]) {
                        (new \ReflectionProperty($service, $property))->setValue($service, $value);
                    }
                    $settings->setForUser($module, 'locale', 'uk', $user);
                    $stored = [$keys()];
                    [$ready, $go, $done] = [new \Swoole\Coroutine\Channel(1), new \Swoole\Coroutine\Channel(1), new \Swoole\Coroutine\Channel(1)];
                    $request = static function () use ($settings, $user, $module, $ready, $go): void {
                        $settings->getForUser($module, 'note', $user);
                        $ready->push(true);
                        $go->pop(10);
                        $settings->setForUser($module, 'note', 'call the doctor', $user);
                    };
                    \Swoole\Coroutine::create(static function () use ($request, $writing, $inATransaction, $done): void {
                        try {
                            $inATransaction ? $writing->getTransactionManager()->run($request) : $request();
                            $done->push(true);
                        } catch (\Throwable $e) {
                            $done->push($e);
                        }
                    });
                    $ready->pop(10);
                    $deleting->getTransactionManager()->run(static function () use ($listener, $user, $go, $afterIt): void {
                        $listener->handle(new UserDeleted($user, 'default'));
                        $afterIt || $go->push(true);
                        \Swoole\Coroutine::sleep(0.2);
                    });
                    $afterIt && $go->push(true);
                    $came = $done->pop(10);
                    $came === true || throw ($came instanceof \Throwable ? $came : new \LogicException('The write did not end.'));
                    $stored[] = $keys();
                } catch (\Throwable $e) {
                    $failure = $e;
                } finally {
                    $deleting->getAdapter()->execute('DELETE FROM platform_settings WHERE user_id = :id OR setting_key = :went', ['id' => $user, 'went' => 'deleted-user.' . substr(hash('sha256', $user), 0, 32)]);
                    $deleting->shutdown();
                    $writing->shutdown();
                }
            });
        } finally {
            \Swoole\Runtime::enableCoroutine(0);
            \Swoole\Coroutine::set(['hook_flags' => $hooks ?: SWOOLE_HOOK_ALL]);
        }
        if ($failure !== null) {
            throw $failure;
        }

        self::assertSame([['locale'], []], $stored, 'before and after');
    }

    /** The deletion of an account may take its time: other packages remove what is theirs in the same transaction. */
    #[Test]
    public function on_mysql_an_account_that_goes_keeps_nobody_else_waiting(): void
    {
        $this->requireMysql();
        [$leaving, $staying] = ['late-' . bin2hex(random_bytes(6)), 'stays-' . bin2hex(random_bytes(6))];
        $module = self::$module;
        $came = $kept = $failure = null;
        $hooks = \Swoole\Runtime::getHookFlags();
        \Swoole\Runtime::enableCoroutine(SWOOLE_HOOK_ALL);
        try {
            \Swoole\Coroutine\run(static function () use ($leaving, $staying, $module, &$came, &$kept, &$failure): void {
                [$deleting, $writing] = [new OrmManager(), new OrmManager(connectionName: 'late-writes')];
                try {
                    [$settings, $listener] = [new SettingsStore(), new UserDeletedSettingsListener()];
                    foreach ([[$settings, 'orm', $writing], [$settings, 'tenantContextStore', new DefaultTenantContextStore()], [$listener, 'settings', $settings], [$listener, 'orm', $deleting]] as [$service, $property, $value]) {
                        (new \ReflectionProperty($service, $property))->setValue($service, $value);
                    }
                    $settings->setForUser($module, 'locale', 'uk', $leaving);
                    $settings->setForUser($module, 'locale', 'uk', $staying);
                    $done = new \Swoole\Coroutine\Channel(1);
                    $deleting->getTransactionManager()->run(static function () use ($listener, $settings, $module, $leaving, $staying, $done, &$came): void {
                        $listener->handle(new UserDeleted($leaving, 'default'));
                        \Swoole\Coroutine::create(static function () use ($settings, $module, $staying, $done): void {
                            $settings->setForUser($module, 'locale', 'en', $staying);
                            $settings->setForUser($module, 'note', 'milk', $staying);
                            $done->push('stored before the account was gone');
                        });
                        $came = $done->pop(3);
                    });
                    $came === false && $done->pop(10);
                    $kept = array_column($deleting->getAdapter()->execute('SELECT user_id, setting_key FROM platform_settings WHERE user_id IN (:leaving, :staying) ORDER BY setting_key', ['leaving' => $leaving, 'staying' => $staying])->rows, 'user_id', 'setting_key');
                } catch (\Throwable $e) {
                    $failure = $e;
                } finally {
                    $deleting->getAdapter()->execute('DELETE FROM platform_settings WHERE user_id IN (:leaving, :staying) OR setting_key = :went', ['leaving' => $leaving, 'staying' => $staying, 'went' => 'deleted-user.' . substr(hash('sha256', $leaving), 0, 32)]);
                    $deleting->shutdown();
                    $writing->shutdown();
                }
            });
        } finally {
            \Swoole\Runtime::enableCoroutine(0);
            \Swoole\Coroutine::set(['hook_flags' => $hooks ?: SWOOLE_HOOK_ALL]);
        }
        if ($failure !== null) {
            throw $failure;
        }

        self::assertSame(['stored before the account was gone', ['locale' => $staying, 'note' => $staying]], [$came, $kept]);
    }

    /** Two accounts that go at once: each removes from the same table and notes itself there, in a transaction. */
    #[Test]
    public function on_mysql_accounts_deleted_at_once_do_not_wait_for_each_other_for_ever(): void
    {
        $this->requireMysql();
        $outcome = [];
        $failure = null;
        $hooks = \Swoole\Runtime::getHookFlags();
        \Swoole\Runtime::enableCoroutine(SWOOLE_HOOK_ALL);
        try {
            \Swoole\Coroutine\run(static function () use (&$outcome, &$failure): void {
                $orm = new OrmManager();
                $users = array_map(static fn (int $i): string => 'gone-' . $i . '-' . bin2hex(random_bytes(6)), range(0, 5));
                $notes = array_map(static fn (string $user): string => 'deleted-user.' . substr(hash('sha256', $user), 0, 32), $users);
                try {
                    $listener = new UserDeletedSettingsListener();
                    (new \ReflectionProperty($listener, 'settings'))->setValue($listener, new SettingsStore());
                    (new \ReflectionProperty($listener, 'orm'))->setValue($listener, $orm);
                    $group = new \Swoole\Coroutine\WaitGroup();
                    foreach ($users as $user) {
                        $group->add();
                        \Swoole\Coroutine::create(static function () use ($orm, $listener, $user, $group, &$outcome): void {
                            try {
                                $orm->getTransactionManager()->run(static function () use ($listener, $user): void {
                                    \Swoole\Coroutine::sleep(0.02);
                                    $listener->handle(new UserDeleted($user, 'default'));
                                });
                                $outcome[] = 'gone';
                            } catch (\Throwable $e) {
                                $outcome[] = $e->getMessage();
                            } finally {
                                $group->done();
                            }
                        });
                    }
                    $group->wait();
                    foreach ($notes as $note) {
                        $outcome[] = count($orm->getAdapter()->execute('SELECT id FROM platform_settings WHERE setting_key = :went', ['went' => $note])->rows);
                    }
                } catch (\Throwable $e) {
                    $failure = $e;
                } finally {
                    foreach ($notes as $note) {
                        $orm->getAdapter()->execute('DELETE FROM platform_settings WHERE setting_key = :went', ['went' => $note]);
                    }
                    $orm->shutdown();
                }
            });
        } finally {
            \Swoole\Runtime::enableCoroutine(0);
            \Swoole\Coroutine::set(['hook_flags' => $hooks ?: SWOOLE_HOOK_ALL]);
        }
        if ($failure !== null) {
            throw $failure;
        }

        self::assertSame([...array_fill(0, 6, 'gone'), ...array_fill(0, 6, 1)], $outcome);
    }

    private function requireMysql(): void
    {
        $orm = new OrmManager();
        try {
            $cliHost = Environment::getEnvValue('DB_CLI_HOST');
            $host = !file_exists('/.dockerenv') && $cliHost !== null && $cliHost !== '' ? $cliHost : Environment::getEnvValue('DB_HOST');
            if ($orm->getDriver() !== 'mysql' || $host === null || $host === '') {
                self::markTestSkipped('needs the MySQL pool: the escape shows only on a second connection');
            }
            // Configured and not answering, or no table: a failure, not a skip.
            $orm->getAdapter()->execute('SELECT 1 FROM `platform_settings` LIMIT 1');
        } finally {
            $orm->shutdown();
        }
    }
}
