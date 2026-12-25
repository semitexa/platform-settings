<?php

declare(strict_types=1);

namespace Semitexa\Platform\Settings\Application\Service;

use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Exception\ConstraintViolationException;

/**
 * The first write of a setting, performed by one of those who try it at once:
 * the row's id is made of its scope, so the others collide with it. The unique
 * index over the scope lets them all in, since MySQL takes no NULL for equal
 * to another and a site's own setting has one for the user.
 *
 * @internal
 */
final class SettingFirstWrite
{
    /**
     * Any other failure reaches the caller: a deadlock has rolled back their transaction (Fable review).
     *
     * @return bool false: somebody else was first, and the row is theirs
     */
    public static function insert(DatabaseAdapterInterface $db, string $tenantId, string $moduleKey, string $key, ?string $userId, string $value): bool
    {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s.u');
        $row = [
            'id' => SettingScope::id($tenantId, $moduleKey, $key, $userId),
            'tenant_id' => $tenantId,
            'module_key' => $moduleKey,
            'setting_key' => $key,
            'value' => $value,
            'created_at' => $now,
            'updated_at' => $now,
        ] + ($userId === null ? [] : ['user_id' => $userId]);

        try {
            $db->execute(sprintf(
                'INSERT INTO `platform_settings` (%s) VALUES (:%s)',
                implode(', ', array_keys($row)),
                implode(', :', array_keys($row)),
            ), $row);
        } catch (ConstraintViolationException) {
            return false;
        }

        return true;
    }
}
