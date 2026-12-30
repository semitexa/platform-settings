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
     */
    public static function forget(OrmManager $orm, string $userId): void
    {
        $remove = static fn () => self::remove($orm, 'user_id = :user_id', ['user_id' => $userId]);
        $remove();
        if (!SettingFirstWrite::insert($orm, self::OF_NO_SITE, self::MODULE, self::keyOf($userId), null, 'true')) {
            // Deleted before, under the same id: the day begins again.
            $orm->getQueryAdapter()->execute('UPDATE `platform_settings` SET updated_at = :now WHERE id = :id', ['now' => self::at('now'), 'id' => self::rowOf($userId)]);
        }
        $orm->getTransactionManager()->afterCommit(static function () use ($orm, $remove): void {
            $remove();
            self::remove(
                $orm,
                'tenant_id = :tenant_id AND module_key = :module_key AND updated_at < :before',
                ['tenant_id' => self::OF_NO_SITE, 'module_key' => self::MODULE, 'before' => self::at('-1 day')],
                'LIMIT 100', // the next deletion goes on
            );
        });
    }

    /**
     * Each row by its id. A DELETE with a condition on the user locks the whole table and the gaps between its rows, until the
     * account is gone: everybody's settings waited for it, and accounts deleted at once waited for each other (1213).
     *
     * Asked again as the row goes: a note may have had its day begin again since it was found.
     *
     * @param array<string, string> $values
     */
    private static function remove(OrmManager $orm, string $which, array $values, string $limit = ''): void
    {
        $db = $orm->getQueryAdapter();
        foreach ($db->execute("SELECT id FROM `platform_settings` WHERE {$which} ORDER BY id {$limit}", $values)->rows as $row) {
            $db->execute("DELETE FROM `platform_settings` WHERE id = :id AND {$which}", ['id' => $row['id'], ...$values]);
        }
    }

    /** What $userId has just stored under $rowId for the first time goes again if the account did meanwhile. */
    public static function takeBack(OrmManager $orm, string $userId, string $rowId): void
    {
        // After the commit: in a transaction this would be read as it was when that began.
        $orm->getTransactionManager()->afterCommit(static function () use ($orm, $userId, $rowId): void {
            $db = $orm->getQueryAdapter();
            // A note stays longer than its day where no other account is deleted.
            if ($db->execute('SELECT id FROM `platform_settings` WHERE id = :id AND updated_at >= :since', ['id' => self::rowOf($userId), 'since' => self::at('-1 day')])->rows !== []) {
                $db->execute('DELETE FROM `platform_settings` WHERE id = :id', ['id' => $rowId]);
            }
        });
    }

    private static function at(string $when): string
    {
        return (new \DateTimeImmutable($when))->format('Y-m-d H:i:s.u');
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
