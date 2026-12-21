<?php

declare(strict_types=1);

namespace Semitexa\Platform\Settings\Application\Service;

use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\SatisfiesServiceContract;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Orm\Application\Service\OrmBackedStore;
use Semitexa\Orm\Exception\ConstraintViolationException;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\Settings\Domain\Contract\PersonalSettingClaimsInterface;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;

/**
 * The compare-and-set on a personal row of `platform_settings`. The value is
 * compared twice: decoded, against what the caller read, and then by its bytes
 * in the UPDATE that writes, so a change between the two loses the claim.
 */
#[SatisfiesServiceContract(of: PersonalSettingClaimsInterface::class)]
final class PersonalSettingClaims implements PersonalSettingClaimsInterface
{
    use OrmBackedStore;

    private const JSON = \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES;

    #[InjectAsReadonly]
    protected OrmManager $orm;

    #[InjectAsReadonly]
    protected TenantContextStoreInterface $tenantContextStore;

    #[InjectAsReadonly]
    protected SettingsStoreInterface $settings;

    public function claimForUser(string $moduleKey, string $key, mixed $expected, mixed $next, string $userId): bool
    {
        if (!$this->settings instanceof SettingsStore) {
            // It would compare and write a table the project does not read, and that nobody clears with the account.
            throw new \LogicException(sprintf('%s keeps the settings, so it needs its own %s: the shipped one writes platform_settings.', $this->settings::class, PersonalSettingClaimsInterface::class));
        }
        SettingScope::requireUserId($userId);
        SettingScope::validateModuleKey($moduleKey);
        SettingScope::validateKey($key);
        $encoded = json_encode($next, self::JSON);
        if ($encoded === 'null') {
            // It would read as nothing set, so the next one to expect that would win as well. Judged
            // as written: an object may serialize to null.
            throw new \InvalidArgumentException('A claim writes a value; null reads as nothing set. removeForUser() clears a setting.');
        }
        $scope = [
            'tenant_id' => TenantContextAccess::tenantIdOrDefault($this->tenantContextStore->tryGet()),
            'user_id' => $userId,
            'module_key' => $moduleKey,
            'setting_key' => $key,
        ];

        try {
            // Past the request's cache: what it read earlier is what is being checked.
            $stored = $this->orm()->getQueryAdapter()->execute(
                'SELECT value FROM `platform_settings`
                  WHERE tenant_id = :tenant_id AND user_id = :user_id
                    AND module_key = :module_key AND setting_key = :setting_key',
                $scope,
            )->rows[0]['value'] ?? null;
            $stored = is_scalar($stored) ? (string) $stored : null;

            // As the store reads it: an empty value is nothing set.
            $current = $stored === null || $stored === '' ? null : json_decode($stored, true, 512, \JSON_THROW_ON_ERROR);
            if ($current !== json_decode(json_encode($expected, self::JSON), true, 512, \JSON_THROW_ON_ERROR)) {
                return false;
            }

            return $stored === null
                ? $this->insert($scope, $encoded)
                : $this->replace($scope, $stored, $encoded);
        } finally {
            // Lost or won, what this request read before is out of date; and once more when a transaction
            // around this ends either way: a read inside it caches what that transaction still sees.
            $forget = static fn () => (new SettingsReadCache())->forget($scope['tenant_id'], $moduleKey, $key, $userId);
            $forget();
            $this->orm()->getTransactionManager()->afterCommit($forget);
            $this->orm()->getTransactionManager()->afterRollback($forget, evenIfCommitFailed: true);
        }
    }

    /** @param array{tenant_id: string, user_id: string, module_key: string, setting_key: string} $scope */
    private function insert(array $scope, string $value): bool
    {
        $now = self::now();
        try {
            $this->orm()->getQueryAdapter()->execute(
                'INSERT INTO `platform_settings`
                    (id, tenant_id, user_id, module_key, setting_key, value, created_at, updated_at)
                 VALUES (:id, :tenant_id, :user_id, :module_key, :setting_key, :value, :created_at, :updated_at)',
                $scope + [
                    // The id every first write of this scope uses, so two of them collide.
                    'id' => SettingScope::id($scope['tenant_id'], $scope['module_key'], $scope['setting_key'], $scope['user_id']),
                    'value' => $value,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            );
        } catch (ConstraintViolationException) {
            return false;
        }

        return true;
    }

    /** @param array{tenant_id: string, user_id: string, module_key: string, setting_key: string} $scope */
    private function replace(array $scope, string $stored, string $value): bool
    {
        return $this->orm()->getQueryAdapter()->execute(
            'UPDATE `platform_settings`
                SET value = :value, updated_at = :updated_at, updated_by = NULL
              WHERE tenant_id = :tenant_id AND user_id = :user_id
                AND module_key = :module_key AND setting_key = :setting_key
                AND HEX(value) = :stored',
            $scope + ['value' => $value, 'updated_at' => self::now(), 'stored' => SettingScope::bytes($stored)],
        )->rowCount === 1;
    }

    private static function now(): string
    {
        return (new \DateTimeImmutable())->format('Y-m-d H:i:s.u');
    }
}
