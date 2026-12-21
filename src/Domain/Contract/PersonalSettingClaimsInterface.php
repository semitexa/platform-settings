<?php

declare(strict_types=1);

namespace Semitexa\Platform\Settings\Domain\Contract;

/**
 * Changing one person's setting only if nobody changed it since it was read:
 * two tabs, or a key press and a page, that each read a value, change it and
 * write it back would otherwise drop one of the two changes.
 *
 * Its own contract rather than one more method on SettingsStoreInterface: that
 * one is implemented by test doubles across the framework and its consumers,
 * and a method added to it would break every one of them.
 */
interface PersonalSettingClaimsInterface
{
    /**
     * Writes $next if the setting still is $expected; true when THIS call wrote
     * it. On false nothing was written: read again and decide again, outside a
     * transaction, which would go on reading the value it started with.
     *
     * $expected is what SettingsStoreInterface::getForUser() answered, null
     * meaning that nothing is set. So a first write has one winner, and a
     * change made to a value that was removed meanwhile does not bring it back.
     * (SettingsStoreInterface::claim(), for a module's own setting, differs: on
     * an absent setting it writes $next whatever was expected.)
     *
     * @param mixed $next JSON-serializable, as for setForUser()
     */
    public function claimForUser(string $moduleKey, string $key, mixed $expected, mixed $next, string $userId): bool;
}
