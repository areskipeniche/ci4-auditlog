<?php

declare(strict_types=1);

namespace AuditLog;

use AuditLog\Config\AuditLog as AuditLogConfig;
use AuditLog\Database\RowLock;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;

class AuditLogService
{
    public function __construct(private readonly AuditLogConfig $config)
    {
    }

    public function shouldRecord(string $action, string $table): bool
    {
        return in_array($action, $this->config->enabledActions, true)
            && $table !== $this->config->tableName
            && ! in_array($table, $this->config->ignoredTables, true)
            && ! in_array($action, $this->config->disabledActionsByTable[$table] ?? [], true);
    }

    /**
     * @param array<string, mixed> $oldValues
     * @param array<string, mixed> $newValues
     * @param array<string, mixed> $context
     */
    public function record(
        string $action,
        string $table,
        int|string|null $recordId,
        array $oldValues,
        array $newValues,
        array $context,
        BaseConnection $db,
    ): int {
        if (! $this->shouldRecord($action, $table)) {
            return 0;
        }

        return $this->store($action, $table, $recordId, $oldValues, $newValues, $context, $db);
    }

    /**
     * Record a custom action. Add the action name to `enabledActions` first.
     *
     * @param array<string, mixed> $newValues
     * @param array<string, mixed> $context
     * @param array<string, mixed> $oldValues
     */
    public function recordCustomAction(
        string $action,
        string $table,
        int|string|null $recordId,
        array $newValues,
        array $context,
        BaseConnection $db,
        array $oldValues = [],
    ): int {
        if (in_array($action, ['create', 'read', 'update', 'delete', 'revert'], true)) {
            throw new InvalidArgumentException('Use audit callbacks for built-in actions.');
        }

        if (! preg_match('/^[a-z][a-z0-9_.-]{0,63}$/i', $action)) {
            throw new InvalidArgumentException('Action names must be 1-64 letters, numbers, dots, underscores, or hyphens.');
        }

        if (! $this->shouldRecord($action, $table)) {
            throw new InvalidArgumentException('The custom action is not enabled or its table is ignored.');
        }

        return $this->store($action, $table, $recordId, $oldValues, $newValues, $context, $db);
    }

    /**
     * Search the newest audit entries. The maximum page size is 500.
     *
     * @param array{action?: string, table_name?: string, record_id?: string, actor_id?: string, access_level?: string} $filters
     *
     * @return list<array<string, mixed>>
     */
    public function search(array $filters = [], int $limit = 100, ?BaseConnection $db = null): array
    {
        if ($limit < 1 || $limit > 500) {
            throw new InvalidArgumentException('The audit search limit must be between 1 and 500.');
        }

        $allowedFilters = ['action', 'table_name', 'record_id', 'actor_id', 'access_level'];
        if (array_diff(array_keys($filters), $allowedFilters) !== []) {
            throw new InvalidArgumentException('Unsupported audit search filter.');
        }

        $query = ($db ?? db_connect($this->config->searchDatabaseGroup))->table($this->config->tableName);
        foreach ($filters as $field => $value) {
            $query->where($field, $value);
        }

        $rows = $query->orderBy('id', 'DESC')->get($limit)->getResultArray();

        foreach ($rows as &$row) {
            foreach (['roles', 'old_values', 'new_values', 'context'] as $field) {
                $row[$field] = $this->decode($row[$field] ?? null);
            }
        }

        return $rows;
    }

    /**
     * Delete audit entries older than the configured retention period.
     *
     * @throws LogicException when retention cleanup is not configured.
     */
    public function pruneExpired(?BaseConnection $db = null): int
    {
        if ($this->config->retentionDays < 1) {
            throw new LogicException('Configure a positive retentionDays value before pruning audit entries.');
        }

        $cutoff = (new DateTimeImmutable())
            ->modify('-' . $this->config->retentionDays . ' days')
            ->format('Y-m-d H:i:s');

        $db ??= db_connect($this->config->searchDatabaseGroup);

        if (! $db->table($this->config->tableName)->where('created_at <', $cutoff)->delete()) {
            throw new RuntimeException('Unable to remove expired audit entries.');
        }

        return $db->affectedRows();
    }

    /**
     * Reverse a successful create, update, or delete using a matching auditable model.
     *
     * @throws RuntimeException when the record has changed since it was audited.
     */
    public function revert(int $auditId, AuditableModelInterface $model): int
    {
        if (! in_array('revert', $this->config->enabledActions, true)) {
            throw new RuntimeException('The revert action is disabled.');
        }

        $db = $model->auditDatabase();
        if (! $db->transBegin()) {
            throw new RuntimeException('Unable to start the audit reversal transaction.');
        }

        try {
            $audit = RowLock::fetchOne(
                $db,
                $db->table($this->config->tableName)->where('id', $auditId),
            );
            if ($audit === null) {
                throw new RuntimeException('Audit entry not found.');
            }
            if ($audit['table_name'] !== $model->auditTableName()) {
                throw new InvalidArgumentException('The model table does not match the audit entry.');
            }
            if ($audit['reverted_at'] !== null) {
                throw new RuntimeException('This audit entry has already been reverted.');
            }
            if (! in_array($audit['action'], ['create', 'update', 'delete'], true)) {
                throw new RuntimeException('Only create, update, and delete entries can be reverted.');
            }

            $recordId = $audit['record_id'];
            if ($recordId === null || $recordId === '') {
                throw new RuntimeException('The audit entry has no record identifier.');
            }

            $table      = $model->auditTableName();
            $primaryKey = $model->auditPrimaryKey();
            $builder    = $db->table($table);
            $current    = RowLock::fetchOne($db, $builder->where($primaryKey, $recordId));
            $oldValues  = $this->decode($audit['old_values']) ?? [];
            $newValues  = $this->decode($audit['new_values']) ?? [];

            if (in_array($audit['action'], ['update', 'delete'], true) && $oldValues === []) {
                throw new RuntimeException('This audit entry contains no restorable field values.');
            }
            if ($audit['action'] === 'update' && ! $this->hasChangedValues($oldValues, $newValues)) {
                throw new RuntimeException('This audit entry contains no reversible field changes.');
            }

            if ($audit['action'] !== 'delete' && ($current === null || ! $this->matches($current, $newValues))) {
                throw new RuntimeException('The record has changed since this audit entry; refusing to overwrite newer data.');
            }

            if ($audit['action'] === 'delete' && $current !== null
                && (! $model->auditIsSoftDeleted($current) || ! $this->matches($current, $newValues))) {
                throw new RuntimeException('A record with this identifier already exists or has changed; refusing to overwrite it.');
            }

            $before = $current;
            if ($audit['action'] === 'create') {
                $delete = $db->table($table)->where($primaryKey, $recordId);
                foreach ($newValues as $field => $value) {
                    $delete->where($field, $value);
                }
                if (! $delete->delete() || $db->affectedRows() === 0) {
                    throw new RuntimeException('Unable to remove the created record.');
                }
                $after = null;
            } elseif ($audit['action'] === 'update') {
                $update = $db->table($table)->where($primaryKey, $recordId);
                foreach ($newValues as $field => $value) {
                    $update->where($field, $value);
                }
                if (! $update->update($oldValues) || $db->affectedRows() === 0) {
                    throw new RuntimeException('Unable to restore the previous record values.');
                }
                $after = $db->table($table)->where($primaryKey, $recordId)->get()->getRowArray();
                if ($after === null) {
                    throw new RuntimeException('The record disappeared while its previous values were being restored.');
                }
            } elseif ($current !== null) {
                $update = $db->table($table)->where($primaryKey, $recordId);
                foreach ($newValues as $field => $value) {
                    $update->where($field, $value);
                }
                if (! $update->update($oldValues) || $db->affectedRows() === 0) {
                    throw new RuntimeException('Unable to restore the deleted record.');
                }
                $after = $db->table($table)->where($primaryKey, $recordId)->get()->getRowArray();
                if ($after === null) {
                    throw new RuntimeException('The soft-deleted record could not be restored.');
                }
            } else {
                if (! $db->table($table)->insert($oldValues)) {
                    throw new RuntimeException('Unable to reinsert the deleted record.');
                }
                $after = $db->table($table)->where($primaryKey, $recordId)->get()->getRowArray();
                if ($after === null) {
                    throw new RuntimeException('The deleted record could not be found after reinsertion.');
                }
            }

            $actor = $this->actor();
            $now   = date('Y-m-d H:i:s');

            $marked = $db->table($this->config->tableName)
                ->where('id', $auditId)
                ->where('reverted_at', null)
                ->update([
                    'reverted_at' => $now,
                    'reverted_by' => isset($actor['id']) ? (string) $actor['id'] : null,
                ]);
            if (! $marked || $db->affectedRows() === 0) {
                throw new RuntimeException('Unable to mark the audit entry as reverted.');
            }

            $revertLogId = $this->store(
                'revert',
                $table,
                $recordId,
                $before ?? [],
                $after ?? [],
                ['source_audit_id' => $auditId, 'source_action' => $audit['action']],
                $db,
            );

            if (! $db->transStatus() || ! $db->transCommit()) {
                throw new RuntimeException('The audit reversal transaction failed.');
            }

            return $revertLogId;
        } catch (Throwable $exception) {
            $db->transRollback();
            throw $exception;
        }
    }

    /**
     * @param array<string, mixed> $oldValues
     * @param array<string, mixed> $newValues
     * @param array<string, mixed> $context
     */
    private function store(
        string $action,
        string $table,
        int|string|null $recordId,
        array $oldValues,
        array $newValues,
        array $context,
        BaseConnection $db,
    ): int {
        $actor = $this->actor();

        $inserted = $db->table($this->config->tableName)->insert([
            'action'       => $action,
            'table_name'   => $table,
            'record_id'    => $recordId === null ? null : (string) $recordId,
            'actor_id'     => isset($actor['id']) ? (string) $actor['id'] : null,
            'access_level' => $actor['access_level'] ?? null,
            'roles'        => $this->encode($actor['roles'] ?? []),
            'old_values'   => $this->encode($this->sanitize($oldValues, $table)),
            'new_values'   => $this->encode($this->sanitize($newValues, $table)),
            'context'      => $this->encode($this->sanitize($context)),
            'created_at'   => date('Y-m-d H:i:s'),
            'reverted_at'  => null,
            'reverted_by'  => null,
        ]);

        if (! $inserted) {
            throw new RuntimeException('Unable to persist the audit entry.');
        }

        return (int) $db->insertID();
    }

    /**
     * @return array{id?: int|string|null, access_level?: string|null, roles?: list<string>}
     */
    private function actor(): array
    {
        if ($this->config->actorResolver === null) {
            return [];
        }

        $actor = ($this->config->actorResolver)();
        if (! is_array($actor)) {
            throw new RuntimeException('The audit actor resolver must return an array.');
        }

        $id          = $actor['id'] ?? null;
        $accessLevel = $actor['access_level'] ?? null;
        $roles       = $actor['roles'] ?? [];

        if ($id !== null && ! is_int($id) && ! is_string($id)) {
            throw new RuntimeException('The audit actor ID must be an integer, string, or null.');
        }
        if ($accessLevel !== null && ! is_string($accessLevel)) {
            throw new RuntimeException('The audit access level must be a string or null.');
        }
        if (! is_array($roles) || ! array_is_list($roles)) {
            throw new RuntimeException('The audit actor roles must be a list of strings.');
        }
        foreach ($roles as $role) {
            if (! is_string($role)) {
                throw new RuntimeException('The audit actor roles must contain only strings.');
            }
        }

        return ['id' => $id, 'access_level' => $accessLevel, 'roles' => $roles];
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private function sanitize(array $values, ?string $table = null): array
    {
        $excluded = array_map('strtolower', [
            ...$this->config->excludedFields,
            ...($table === null ? [] : ($this->config->excludedFieldsByTable[$table] ?? [])),
        ]);
        $allowed = $table !== null && array_key_exists($table, $this->config->allowedFieldsByTable)
            ? array_map('strtolower', $this->config->allowedFieldsByTable[$table])
            : null;
        $filtered = [];

        foreach ($values as $key => $value) {
            if (is_string($key)) {
                $normalizedKey = strtolower($key);
                if (in_array($normalizedKey, $excluded, true)
                    || ($allowed !== null && ! in_array($normalizedKey, $allowed, true))) {
                    continue;
                }
            }

            if (is_array($value)) {
                $filtered[$key] = $this->sanitizeNested($value, $excluded);
            } elseif (is_object($value)) {
                $filtered[$key] = $this->sanitizeNested(get_object_vars($value), $excluded);
            } elseif (is_resource($value)) {
                $filtered[$key] = '[resource]';
            } else {
                $filtered[$key] = $value;
            }
        }

        return $filtered;
    }

    /**
     * @param array<string, mixed> $values
     * @param list<string>         $excluded
     *
     * @return array<string, mixed>
     */
    private function sanitizeNested(array $values, array $excluded): array
    {
        $filtered = [];

        foreach ($values as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), $excluded, true)) {
                continue;
            }

            if (is_array($value)) {
                $filtered[$key] = $this->sanitizeNested($value, $excluded);
            } elseif (is_object($value)) {
                $filtered[$key] = $this->sanitizeNested(get_object_vars($value), $excluded);
            } elseif (is_resource($value)) {
                $filtered[$key] = '[resource]';
            } else {
                $filtered[$key] = $value;
            }
        }

        return $filtered;
    }

    /**
     * @param array<string, mixed> $current
     * @param array<string, mixed> $expected
     */
    private function matches(array $current, array $expected): bool
    {
        foreach ($expected as $key => $value) {
            if (! array_key_exists($key, $current) || ! $this->sameValue($current[$key], $value)) {
                return false;
            }
        }

        return true;
    }

    private function sameValue(mixed $left, mixed $right): bool
    {
        if ($left === null || $right === null) {
            return $left === $right;
        }

        if (is_scalar($left) && is_scalar($right)) {
            return (string) $left === (string) $right;
        }

        return $left === $right;
    }

    /**
     * @param array<string, mixed> $oldValues
     * @param array<string, mixed> $newValues
     */
    private function hasChangedValues(array $oldValues, array $newValues): bool
    {
        foreach ($oldValues as $field => $value) {
            if (array_key_exists($field, $newValues) && ! $this->sameValue($value, $newValues[$field])) {
                return true;
            }
        }

        return false;
    }

    private function encode(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @return array<string, mixed>|list<mixed>|null
     */
    private function decode(mixed $value): ?array
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : null;
    }
}
