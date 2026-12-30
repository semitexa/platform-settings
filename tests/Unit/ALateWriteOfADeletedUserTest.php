<?php

declare(strict_types=1);

namespace Semitexa\Platform\Settings\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Auth\Event\UserDeleted;
use Semitexa\Core\Support\CoroutineLocal;
use Semitexa\Core\Tenant\DefaultTenantContextStore;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\Settings\Application\Service\PersonalSettingClaims;
use Semitexa\Platform\Settings\Application\Service\SettingsStore;
use Semitexa\Platform\Settings\Application\Service\UserDeletedSettingsListener;

/**
 * tk-deleted-account-request-writes-settings. An account goes with its settings, and a request of it that was on its way
 * stored one after that: a note, a language, a window's place. Nobody removed it any more. On MySQL, beside the deletion:
 * {@see SettingsWriteJoinsTransactionTest}.
 */
final class ALateWriteOfADeletedUserTest extends TestCase
{
    private OrmManager $orm;

    private SettingsStore $settings;

    /** What the tests before this one left in the caches of the process. */
    private mixed $registryBefore = null;

    protected function setUp(): void
    {
        $this->registryBefore = (new \ReflectionProperty(CoroutineLocal::class, 'cliStore'))->getValue();
        CoroutineLocal::resetCliStore();
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $this->orm->getAdapter()->execute('CREATE TABLE platform_settings (id TEXT PRIMARY KEY, tenant_id TEXT, user_id TEXT, module_key TEXT NOT NULL, setting_key TEXT NOT NULL, value TEXT NOT NULL, created_at TEXT, updated_at TEXT, updated_by TEXT)');
        $this->settings = self::store($this->orm);
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(CoroutineLocal::class, 'cliStore'))->setValue(null, $this->registryBefore);
    }

    /** @return iterable<string, array{\Closure(SettingsStore, PersonalSettingClaims, OrmManager): void}> */
    public static function writes(): iterable
    {
        $set = static function (SettingsStore $settings): void { $settings->setForUser('os', 'note', 'call the doctor', 'ann'); };
        yield 'set' => [$set];
        yield 'claimed' => [static function (SettingsStore $settings, PersonalSettingClaims $claims): void { $claims->claimForUser('os', 'note', null, 'call the doctor', 'ann'); }];
        yield 'set in a transaction' => [static function (SettingsStore $settings, PersonalSettingClaims $claims, OrmManager $orm) use ($set): void { $orm->getTransactionManager()->run(static fn () => $set($settings)); }];
    }

    /** @param \Closure(SettingsStore, PersonalSettingClaims, OrmManager): void $write */
    #[Test]
    #[DataProvider('writes')]
    public function what_a_request_stores_after_its_account_went_goes_too(\Closure $write): void
    {
        $claims = self::claims($this->orm, $this->settings);
        $this->settings->setForUser('os', 'locale', 'uk', 'ann');
        $this->delete('ann');

        $write($this->settings, $claims, $this->orm);
        $this->settings->setForUser('os', 'note', 'buy milk', 'bob');
        $this->settings->set('os', 'skin', 'chill');

        self::assertSame(['bob: "buy milk"', 'site: "chill"'], $this->stored());
        self::assertNull($this->settings->getForUser('os', 'note', 'ann'));
    }

    /** The account that goes, and one written by a request that looked before that was to be seen. */
    #[Test]
    public function what_was_stored_while_the_account_went_goes_with_it(): void
    {
        $this->orm->getTransactionManager()->run(function (): void {
            $this->delete('ann');
            $this->orm->getQueryAdapter()->execute("INSERT INTO platform_settings (id, tenant_id, user_id, module_key, setting_key, value) VALUES ('late', 'default', 'ann', 'os', 'note', '\"x\"')");
            self::assertSame(['ann: "x"'], $this->stored(), 'nobody has removed it yet');
        });

        self::assertSame([], $this->stored());
    }

    #[Test]
    public function an_account_that_stayed_after_all_keeps_what_it_stores(): void
    {
        $this->settings->setForUser('os', 'locale', 'uk', 'ann');
        try {
            $this->orm->getTransactionManager()->run(function (): void {
                $this->delete('ann');

                throw new \RuntimeException('another listener refuses');
            });
        } catch (\RuntimeException) {
        }

        $this->settings->setForUser('os', 'note', 'buy milk', 'ann');

        self::assertSame(['ann: "buy milk"', 'ann: "uk"'], $this->stored());
    }

    /** No request is a day on its way. Then nothing is left of the account, not even that it was there. */
    #[Test]
    public function that_an_account_went_is_kept_for_a_day(): void
    {
        $this->delete('ann');
        $kept = json_encode($this->ofNoSite(), \JSON_THROW_ON_ERROR);
        self::assertStringContainsString('deleted-user.', $kept);
        self::assertStringNotContainsString('ann', $kept, 'its id is not in it');

        $this->aDayLater();
        $this->delete('bob');
        self::assertCount(1, $this->ofNoSite(), 'the one of now');
        $this->delete('bob');
        self::assertCount(1, $this->ofNoSite(), 'twice is once');

        $this->settings->setForUser('os', 'note', 'a new account has the id', 'ann');
        self::assertSame(['ann: "a new account has the id"'], $this->stored());
    }

    /** Nobody else was deleted meanwhile, so nothing has removed the note. */
    #[Test]
    public function a_note_older_than_its_day_counts_no_more(): void
    {
        $this->delete('ann');
        $this->aDayLater();

        $this->settings->setForUser('os', 'note', 'a new account has the id', 'ann');
        self::assertSame(['ann: "a new account has the id"'], $this->stored());

        $this->delete('ann');
        $this->settings->setForUser('os', 'locale', 'uk', 'ann');
        self::assertSame([], $this->stored(), 'and that one went as well: the day begins again');
    }

    /** The account went again, in another request, between the two statements that clean up after a third one. */
    #[Test]
    public function a_note_whose_day_begins_again_while_the_old_ones_go_stays(): void
    {
        $this->delete('ann');
        $this->delete('bob');
        $this->aDayLater();
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s.u');
        $this->orm->getAdapter()->execute("CREATE TRIGGER again AFTER DELETE ON platform_settings BEGIN UPDATE platform_settings SET updated_at = '{$now}'; END");
        $this->delete('cid');

        self::assertCount(2, $this->ofNoSite(), 'the one of cid, and the one that was renewed as the first went');
    }

    private function aDayLater(): void
    {
        $this->orm->getAdapter()->execute('UPDATE platform_settings SET updated_at = :at', ['at' => (new \DateTimeImmutable('-25 hours'))->format('Y-m-d H:i:s.u')]);
    }

    private function delete(string $user): void
    {
        self::listener($this->orm)->handle(new UserDeleted($user, 'default'));
    }

    private static function listener(OrmManager $orm): UserDeletedSettingsListener
    {
        $listener = new UserDeletedSettingsListener();
        (new \ReflectionProperty($listener, 'settings'))->setValue($listener, self::store($orm));
        (new \ReflectionProperty($listener, 'orm'))->setValue($listener, $orm);

        return $listener;
    }

    private static function store(OrmManager $orm): SettingsStore
    {
        $store = new SettingsStore();
        (new \ReflectionProperty($store, 'orm'))->setValue($store, $orm);
        (new \ReflectionProperty($store, 'tenantContextStore'))->setValue($store, new DefaultTenantContextStore());

        return $store;
    }

    private static function claims(OrmManager $orm, SettingsStore $settings): PersonalSettingClaims
    {
        $claims = new PersonalSettingClaims();
        foreach (['orm' => $orm, 'settings' => $settings, 'tenantContextStore' => new DefaultTenantContextStore()] as $property => $value) {
            (new \ReflectionProperty($claims, $property))->setValue($claims, $value);
        }

        return $claims;
    }

    /** @return list<string> whose and what, without the rows of no site */
    private function stored(): array
    {
        $rows = $this->orm->getAdapter()->execute("SELECT user_id, value FROM platform_settings WHERE tenant_id <> '' ORDER BY user_id IS NULL, user_id, value")->rows;

        return array_values(array_map(static fn (array $row): string => (is_string($row['user_id']) ? $row['user_id'] : 'site') . ': ' . (is_string($row['value']) ? $row['value'] : ''), $rows));
    }

    /** @return list<array<string, mixed>> */
    private function ofNoSite(): array
    {
        return array_values($this->orm->getAdapter()->execute("SELECT * FROM platform_settings WHERE tenant_id = ''")->rows);
    }
}
