<?php

declare(strict_types=1);

namespace Semitexa\Platform\Settings\Application\Service;

use Semitexa\Orm\OrmManager;

/**
 * Whose settings went with their account a short while ago. A request that was on its way when the account was deleted
 * writes a personal setting after that, and nobody would remove it: personal data of an account that is gone. Only a
 * first write can leave one, since any other finds no row. It looks here when it is stored, and takes itself back.
 *
 * Kept a day, which no request outlives, in the table of the settings: its rows are of no site and of no user, and have
 * a check sum instead of the id.
 *
 * @internal
 */
final class DeletedUsers
{
    private const string OF_NO_SITE = '';
    private const string MODULE = 'platform-settings';
    private const string KEY = 'deleted-user.';

    /**
     * Removes what is stored for the user, and once more when a transaction around it is through: what was stored
     * meanwhile may not have seen yet that the account goes. Who stores after that sees it.
     *
     * In this order: the first statement locks the table's rows, so accounts deleted at once go one after another. One
     * that has written before it would wait for the others while they wait for it.
     */
    public static function forget(OrmManager $orm, string $userId): void
    {
        $remove = static function () use ($orm, $userId): void {
            $orm->getQueryAdapter()->execute('DELETE FROM `platform_settings` WHERE user_id = :user_id', ['user_id' => $userId]);
        };
        $remove();
        SettingFirstWrite::insert($orm, self::OF_NO_SITE, self::MODULE, self::keyOf($userId), null, 'true');
        $orm->getTransactionManager()->afterCommit(static function () use ($orm, $remove): void {
            $remove();
            $orm->getQueryAdapter()->execute(
                'DELETE FROM `platform_settings` WHERE tenant_id = :tenant_id AND module_key = :module_key AND updated_at < :before',
                ['tenant_id' => self::OF_NO_SITE, 'module_key' => self::MODULE, 'before' => (new \DateTimeImmutable('-1 day'))->format('Y-m-d H:i:s.u')],
            );
        });
    }

    /** What $userId has just stored under $rowId for the first time goes again if the account did meanwhile. */
    public static function takeBack(OrmManager $orm, string $userId, string $rowId): void
    {
        // After the commit: in a transaction this would be read as it was when that began.
        $orm->getTransactionManager()->afterCommit(static function () use ($orm, $userId, $rowId): void {
            $db = $orm->getQueryAdapter();
            if ($db->execute('SELECT id FROM `platform_settings` WHERE id = :id', ['id' => self::rowOf($userId)])->rows !== []) {
                $db->execute('DELETE FROM `platform_settings` WHERE id = :id', ['id' => $rowId]);
            }
        });
    }

    private static function keyOf(string $userId): string
    {
        return self::KEY . substr(hash('sha256', $userId), 0, 32);
    }

    private static function rowOf(string $userId): string
    {
        return SettingScope::id(self::OF_NO_SITE, self::MODULE, self::keyOf($userId), null);
    }
}
