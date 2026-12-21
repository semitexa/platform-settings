<?php

declare(strict_types=1);

namespace Semitexa\Platform\Settings\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Support\CoroutineLocal;
use Semitexa\Core\Tenant\DefaultTenantContextStore;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\Settings\Application\Service\PersonalSettingClaims;
use Semitexa\Platform\Settings\Application\Service\SettingsStore;
use Semitexa\Platform\Settings\Domain\Contract\PersonalSettingClaimsInterface;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;

/** One person's setting changes only if it still is what the caller read (tk-settings-claim-for-user). The race itself is in SettingsWriteJoinsTransactionTest, which has MySQL. */
final class PersonalSettingClaimsTest extends TestCase
{
    private const LIST = ['en', 'uk'];

    /** What the process held outside a coroutine before the test: a tenant context, for one. */
    private mixed $registryBefore = null;

    protected function setUp(): void
    {
        $this->registryBefore = (new \ReflectionProperty(CoroutineLocal::class, 'cliStore'))->getValue();
        CoroutineLocal::resetCliStore();
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(CoroutineLocal::class, 'cliStore'))->setValue(null, $this->registryBefore);
    }

    #[Test]
    public function of_two_changes_to_the_value_both_read_the_first_wins(): void
    {
        [$store, $claims] = self::onSqlite();
        $store->setForUser('os', 'layouts', self::LIST, 'ann');

        self::assertTrue($claims->claimForUser('os', 'layouts', self::LIST, ['en'], 'ann'));
        self::assertFalse($claims->claimForUser('os', 'layouts', self::LIST, ['en', 'uk', 'de'], 'ann'));
        self::assertSame(['en'], $store->getForUser('os', 'layouts', 'ann'));
    }

    #[Test]
    public function of_two_first_writes_the_first_wins(): void
    {
        [$store, $claims] = self::onSqlite();

        self::assertTrue($claims->claimForUser('os', 'layouts', null, ['en'], 'ann'));
        self::assertFalse($claims->claimForUser('os', 'layouts', null, ['uk'], 'ann'));
        self::assertSame(['en'], $store->getForUser('os', 'layouts', 'ann'));
    }

    #[Test]
    public function a_change_to_a_value_removed_meanwhile_does_not_bring_it_back(): void
    {
        [$store, $claims] = self::onSqlite();
        $store->setForUser('os', 'layouts', self::LIST, 'ann');
        $store->removeForUser('os', 'layouts', 'ann');

        self::assertFalse($claims->claimForUser('os', 'layouts', self::LIST, ['en'], 'ann'));
        self::assertFalse($store->hasForUser('os', 'layouts', 'ann'));
    }

    #[Test]
    public function what_get_for_user_answers_is_what_can_be_expected(): void
    {
        [$store, $claims, $orm] = self::onSqlite();
        // An empty object reads back as an empty array, and a stored null or '' as nothing set.
        foreach (['object' => new \stdClass(), 'null' => null, 'float' => 1.0, 'text' => 'ґанок / "x"'] as $key => $value) {
            $store->setForUser('os', $key, $value, 'ann');
        }
        $store->setForUser('os', 'blank', 'x', 'ann');
        $orm->getQueryAdapter()->execute("UPDATE platform_settings SET value = '' WHERE setting_key = 'blank'");
        CoroutineLocal::resetCliStore();

        foreach (['object', 'null', 'float', 'text', 'blank'] as $key) {
            $read = $store->getForUser('os', $key, 'ann');
            self::assertTrue($claims->claimForUser('os', $key, $read, 'changed', 'ann'), $key);
            self::assertSame('changed', $store->getForUser('os', $key, 'ann'), $key);
        }
    }

    #[Test]
    public function a_claim_touches_no_other_person_no_shared_setting_and_no_other_site(): void
    {
        [$store, $claims] = self::onSqlite();
        $store->set('os', 'theme', 'dark');
        $store->setForUser('os', 'theme', 'dark', 'bob');

        self::assertTrue($claims->claimForUser('os', 'theme', null, 'light', 'ann'));
        self::assertSame(
            ['light', 'dark', 'dark'],
            [$store->getForUser('os', 'theme', 'ann'), $store->getForUser('os', 'theme', 'bob'), $store->get('os', 'theme')],
        );
    }

    #[Test]
    public function a_lost_claim_leaves_the_request_reading_the_value_that_won(): void
    {
        [$store, $claims, $orm] = self::onSqlite();
        $store->setForUser('os', 'theme', 'dark', 'ann');
        self::assertSame('dark', $store->getForUser('os', 'theme', 'ann'));
        // Another worker's write: this request's cache does not know of it.
        $orm->getQueryAdapter()->execute("UPDATE platform_settings SET value = '\"light\"'");

        self::assertFalse($claims->claimForUser('os', 'theme', 'dark', 'blue', 'ann'));
        self::assertSame('light', $store->getForUser('os', 'theme', 'ann'));
    }

    #[Test]
    public function a_claim_rolled_back_with_its_transaction_is_not_read_afterwards(): void
    {
        [$store, $claims, $orm] = self::onSqlite();
        $store->setForUser('os', 'theme', 'dark', 'ann');
        $inside = null;
        $undo = new \RuntimeException('undo');
        try {
            $orm->getTransactionManager()->run(static function () use ($store, $claims, $undo, &$inside): void {
                $claims->claimForUser('os', 'theme', 'dark', 'light', 'ann');
                $inside = $store->getForUser('os', 'theme', 'ann');
                throw $undo;
            });
        } catch (\RuntimeException $e) {
            self::assertSame($undo, $e);
        }

        self::assertSame(['light', 'dark'], [$inside, $store->getForUser('os', 'theme', 'ann')]);
    }

    /** Review, platform-settings#26: with a store of its own, the project's values are not in this table. */
    #[Test]
    public function with_another_store_the_shipped_claims_refuse(): void
    {
        [, $claims, $orm] = self::onSqlite();
        (new \ReflectionProperty($claims, 'settings'))->setValue($claims, $this->createStub(SettingsStoreInterface::class));
        $refused = null;
        try {
            $claims->claimForUser('os', 'theme', null, 'light', 'ann');
        } catch (\LogicException $e) {
            $refused = $e->getMessage();
        }

        self::assertStringContainsString('needs its own ' . PersonalSettingClaimsInterface::class, (string) $refused);
        self::assertSame([], $orm->getQueryAdapter()->execute('SELECT id FROM platform_settings')->rows);
    }

    /** Review, platform-settings#26: null reads as nothing set, so two first writers could both win. */
    #[Test]
    public function null_is_no_value_to_claim(): void
    {
        [$store, $claims] = self::onSqlite();
        $refused = [];
        $nothing = new class implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                return null;
            }
        };
        foreach ([null, $nothing] as $next) {
            try {
                $claims->claimForUser('os', 'theme', null, $next, 'ann');
            } catch (\InvalidArgumentException $e) {
                $refused[] = $e->getMessage();
            }
        }

        self::assertSame([array_fill(0, 2, 'A claim writes a value; null reads as nothing set. removeForUser() clears a setting.'), false], [$refused, $store->hasForUser('os', 'theme', 'ann')]);
    }

    /** Review, platform-settings#26: what a transaction reads after a lost claim may be its old snapshot. */
    #[Test]
    public function what_was_read_in_a_transaction_after_a_claim_is_read_again_once_it_commits(): void
    {
        [$store, $claims, $orm] = self::onSqlite();
        $store->setForUser('os', 'theme', 'light', 'ann');
        $lost = $orm->getTransactionManager()->run(static function () use ($store, $claims, $orm): bool {
            $won = $claims->claimForUser('os', 'theme', 'dark', 'blue', 'ann');
            $store->getForUser('os', 'theme', 'ann');
            // Stands in for a snapshot: what this request has cached is no longer what is stored.
            $orm->getQueryAdapter()->execute("UPDATE platform_settings SET value = '\"later\"'");

            return !$won;
        });

        self::assertSame([true, 'later'], [$lost, $store->getForUser('os', 'theme', 'ann')]);
    }

    #[Test]
    public function the_same_keys_are_refused_as_by_the_store(): void
    {
        [, $claims] = self::onSqlite();
        $refused = [];
        foreach ([['', 'k', 'ann'], ['os', '', 'ann'], ['os', 'k', '']] as [$module, $key, $user]) {
            try {
                $claims->claimForUser($module, $key, null, 1, $user);
            } catch (\InvalidArgumentException $e) {
                $refused[] = $e->getMessage();
            }
        }

        self::assertSame(['moduleKey must be 1-128 characters', 'key must be 1-255 characters', 'userId is required'], $refused);
    }

    /** @return array{SettingsStore, PersonalSettingClaims, OrmManager} */
    private static function onSqlite(): array
    {
        $orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $orm->getAdapter()->execute('CREATE TABLE platform_settings (id TEXT PRIMARY KEY, tenant_id TEXT, user_id TEXT,
            module_key TEXT NOT NULL, setting_key TEXT NOT NULL, value TEXT NOT NULL, created_at TEXT, updated_at TEXT, updated_by TEXT)');

        return self::over($orm);
    }

    /** @return array{SettingsStore, PersonalSettingClaims, OrmManager} */
    private static function over(OrmManager $orm): array
    {
        $tenants = new DefaultTenantContextStore();
        $store = (new \ReflectionClass(SettingsStore::class))->newInstanceWithoutConstructor();
        $claims = (new \ReflectionClass(PersonalSettingClaims::class))->newInstanceWithoutConstructor();
        foreach ([$store, $claims] as $service) {
            (new \ReflectionProperty($service, 'orm'))->setValue($service, $orm);
            (new \ReflectionProperty($service, 'tenantContextStore'))->setValue($service, $tenants);
        }
        (new \ReflectionProperty($claims, 'settings'))->setValue($claims, $store);

        return [$store, $claims, $orm];
    }
}
