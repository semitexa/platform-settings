<?php

declare(strict_types=1);

namespace Semitexa\Platform\Settings\Application\Service;

/**
 * What every writer of `platform_settings` has to agree on: which keys are
 * valid, the id of a scope's row, and how two stored values are compared.
 *
 * @internal
 */
final class SettingScope
{
    private const MODULE_KEY_MAX = 128;
    private const KEY_MAX = 255;

    /**
     * Deterministic id for a setting scope — the same (module, key, user) always
     * hashes to the same 32-char id, so concurrent first-writers collide on the
     * primary key instead of creating duplicate rows. Fits the Varchar(36) id
     * column; distinct in shape from the legacy UUIDv7 ids, which stay valid.
     */
    public static function id(string $tenantId, string $moduleKey, string $key, ?string $userId): string
    {
        return substr(hash('sha256', $tenantId . "\0" . ($userId ?? '') . "\0" . $moduleKey . "\0" . $key), 0, 32);
    }

    /**
     * A value as HEX(value) gives it, to compare by bytes: the column's
     * collation takes "Dark" for "dark", and a claim must not.
     */
    public static function bytes(string $value): string
    {
        return strtoupper(bin2hex($value));
    }

    public static function requireUserId(string $userId): void
    {
        if ($userId === '') {
            throw new \InvalidArgumentException('userId is required');
        }
    }

    public static function validateModuleKey(string $moduleKey): void
    {
        if ($moduleKey === '' || strlen($moduleKey) > self::MODULE_KEY_MAX) {
            throw new \InvalidArgumentException('moduleKey must be 1-' . self::MODULE_KEY_MAX . ' characters');
        }
    }

    public static function validateKey(string $key): void
    {
        if ($key === '' || strlen($key) > self::KEY_MAX) {
            throw new \InvalidArgumentException('key must be 1-' . self::KEY_MAX . ' characters');
        }
    }
}
