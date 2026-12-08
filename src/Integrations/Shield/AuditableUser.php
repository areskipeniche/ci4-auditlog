<?php

declare(strict_types=1);

namespace AuditLog\Integrations\Shield;

use CodeIgniter\Shield\Entities\User;
use RuntimeException;
use Throwable;

class AuditableUser extends User
{
    public function addGroup(string ...$groups): self
    {
        return $this->changeMembership(
            'groupChanges',
            'groups',
            'addGroup',
            fn () => parent::addGroup(...$groups),
        );
    }

    public function removeGroup(string ...$groups): self
    {
        return $this->changeMembership(
            'groupChanges',
            'groups',
            'removeGroup',
            fn () => parent::removeGroup(...$groups),
        );
    }

    public function syncGroups(string ...$groups): self
    {
        return $this->changeMembership(
            'groupChanges',
            'groups',
            'syncGroups',
            fn () => parent::syncGroups(...$groups),
        );
    }

    public function addPermission(string ...$permissions): self
    {
        return $this->changeMembership(
            'permissionChanges',
            'permissions',
            'addPermission',
            fn () => parent::addPermission(...$permissions),
        );
    }

    public function removePermission(string ...$permissions): self
    {
        return $this->changeMembership(
            'permissionChanges',
            'permissions',
            'removePermission',
            fn () => parent::removePermission(...$permissions),
        );
    }

    public function syncPermissions(string ...$permissions): self
    {
        return $this->changeMembership(
            'permissionChanges',
            'permissions',
            'syncPermissions',
            fn () => parent::syncPermissions(...$permissions),
        );
    }

    /**
     * @param callable(): mixed $change
     */
    private function changeMembership(string $event, string $field, string $operation, callable $change): self
    {
        if (! in_array($event, config('AuditLog')->shieldAuditEvents, true)) {
            $change();

            return $this;
        }

        $userId = $this->id;

        if (! is_int($userId) && ! is_string($userId)) {
            throw new RuntimeException('Shield membership changes can only be audited for persisted users.');
        }

        $db = db_connect(config('Auth')->DBGroup);

        if (! $db->transBegin()) {
            throw new RuntimeException('Unable to start a transaction for the Shield membership change.');
        }

        $oldValues = null;

        try {
            $oldValues = $this->membershipValues($field);
            $change();
            $newValues = $this->membershipValues($field);

            if ($oldValues !== $newValues) {
                ShieldAuditLogger::record(
                    $event,
                    $userId,
                    [$field => $newValues],
                    ['operation' => $operation],
                    [$field => $oldValues],
                    $db,
                );
            }

            if (! $db->transCommit()) {
                throw new RuntimeException('Unable to commit the Shield membership audit transaction.');
            }
        } catch (Throwable $exception) {
            $db->transRollback();

            if ($oldValues !== null) {
                if ($field === 'groups') {
                    $this->setGroupsCache($oldValues);
                } else {
                    $this->setPermissionsCache($oldValues);
                }
            }

            throw $exception;
        }

        return $this;
    }

    /**
     * @return list<string>
     */
    private function membershipValues(string $field): array
    {
        $values = $field === 'groups' ? $this->getGroups() : $this->getPermissions();
        $values = array_values(array_unique(array_map(strval(...), $values ?? [])));
        sort($values, SORT_STRING);

        return $values;
    }
}
