<?php

declare(strict_types=1);

namespace AuditLog;

use AuditLog\Database\RowLock;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Entity\Entity;
use InvalidArgumentException;
use LogicException;
use Throwable;

trait AuditableModel
{
    /**
     * @var array<string, array<string, mixed>>
     */
    private array $auditSnapshots = [];

    public function __construct(mixed ...$arguments)
    {
        parent::__construct(...$arguments);
        $this->initializeAuditLog();
    }

    public function insert($row = null, bool $returnID = true)
    {
        return $this->runWriteTransaction(
            'create',
            fn () => parent::insert($row, $returnID),
        );
    }

    public function update($id = null, $row = null): bool
    {
        if ($id === null && service('auditLog')->shouldRecord('update', $this->table)) {
            throw new InvalidArgumentException('Audited updates require explicit record IDs.');
        }
        if (service('auditLog')->shouldRecord('update', $this->table)) {
            $this->validateAuditIds($id);
        }

        return $this->runWriteTransaction(
            'update',
            fn () => parent::update($id, $row),
        );
    }

    public function delete($id = null, bool $purge = false)
    {
        if ($id === null && service('auditLog')->shouldRecord('delete', $this->table)) {
            throw new InvalidArgumentException('Audited deletes require explicit record IDs.');
        }
        if (service('auditLog')->shouldRecord('delete', $this->table)) {
            $this->validateAuditIds($id);
        }

        return $this->runWriteTransaction(
            'delete',
            fn () => parent::delete($id, $purge),
        );
    }

    public function insertBatch(?array $set = null, ?bool $escape = null, int $batchSize = 100, bool $testing = false)
    {
        if (service('auditLog')->shouldRecord('create', $this->table)) {
            throw new LogicException('insertBatch() is not supported on audited models.');
        }

        return parent::insertBatch($set, $escape, $batchSize, $testing);
    }

    public function updateBatch(?array $set = null, ?string $index = null, int $batchSize = 100, bool $returnSQL = false)
    {
        if (service('auditLog')->shouldRecord('update', $this->table)) {
            throw new LogicException('updateBatch() is not supported on audited models.');
        }

        return parent::updateBatch($set, $index, $batchSize, $returnSQL);
    }

    /**
     * @param array<string, mixed> $event
     *
     * @return array<string, mixed>
     */
    protected function auditRead(array $event): array
    {
        $service = service('auditLog');

        if (! $service->shouldRecord('read', $this->table)) {
            return $event;
        }

        $rows = $event['data'] ?? null;
        $rows = is_array($rows) && array_is_list($rows) ? $rows : [$rows];
        $ids  = [];

        foreach ($rows as $row) {
            $values = $row instanceof Entity
                ? $row->toRawArray()
                : (is_object($row) ? get_object_vars($row) : $row);
            if (is_array($values) && isset($values[$this->primaryKey])) {
                $ids[] = (string) $values[$this->primaryKey];
            }
        }

        if ($ids !== []) {
            $service->record(
                'read',
                $this->table,
                count($ids) === 1 ? $ids[0] : null,
                [],
                [],
                ['method' => $event['method'] ?? 'unknown', 'record_ids' => $ids],
                $this->db,
            );
        }

        return $event;
    }

    /**
     * @param array<string, mixed> $event
     *
     * @return array<string, mixed>
     */
    protected function auditCreate(array $event): array
    {
        if (($event['result'] ?? false) && service('auditLog')->shouldRecord('create', $this->table)) {
            $id   = $event['id'] ?? null;
            $data = $this->findAuditRow($id) ?? ($event['data'] ?? []);

            service('auditLog')->record(
                'create',
                $this->table,
                $this->stringifyId($id),
                [],
                is_array($data) ? $data : [],
                [],
                $this->db,
            );
        }

        return $event;
    }

    /**
     * @param array<string, mixed> $event
     *
     * @return array<string, mixed>
     */
    protected function captureUpdate(array $event): array
    {
        $this->auditSnapshots = [];
        if (! service('auditLog')->shouldRecord('update', $this->table)) {
            return $event;
        }

        $ids = $event['id'] ?? null;

        if ($ids === null) {
            if (service('auditLog')->shouldRecord('update', $this->table)) {
                throw new InvalidArgumentException('Audited updates require explicit record IDs.');
            }

            return $event;
        }

        foreach ((array) $ids as $id) {
            $row = $this->findAuditRow($id, true);
            if ($row !== null) {
                $this->auditSnapshots[(string) $id] = $row;
            }
        }

        return $event;
    }

    /**
     * @param array<string, mixed> $event
     *
     * @return array<string, mixed>
     */
    protected function auditUpdate(array $event): array
    {
        try {
            if (($event['result'] ?? false) && service('auditLog')->shouldRecord('update', $this->table)) {
                foreach ($this->auditSnapshots as $id => $oldValues) {
                    $newValues = $this->findAuditRow($id);
                    if ($newValues !== null && $newValues !== $oldValues) {
                        service('auditLog')->record('update', $this->table, $id, $oldValues, $newValues, [], $this->db);
                    }
                }
            }
        } finally {
            $this->auditSnapshots = [];
        }

        return $event;
    }

    /**
     * @param array<string, mixed> $event
     *
     * @return array<string, mixed>
     */
    protected function captureDelete(array $event): array
    {
        $this->auditSnapshots = [];
        if (! service('auditLog')->shouldRecord('delete', $this->table)) {
            return $event;
        }

        $ids = $event['id'] ?? null;

        if ($ids === null) {
            if (service('auditLog')->shouldRecord('delete', $this->table)) {
                throw new InvalidArgumentException('Audited deletes require explicit record IDs.');
            }

            return $event;
        }

        foreach ((array) $ids as $id) {
            $row = $this->findAuditRow($id, true);
            if ($row !== null) {
                $this->auditSnapshots[(string) $id] = $row;
            }
        }

        return $event;
    }

    /**
     * @param array<string, mixed> $event
     *
     * @return array<string, mixed>
     */
    protected function auditDelete(array $event): array
    {
        try {
            if (($event['result'] ?? false) && service('auditLog')->shouldRecord('delete', $this->table)) {
                foreach ($this->auditSnapshots as $id => $oldValues) {
                    $softDelete = ! ($event['purge'] ?? false) && $this->useSoftDeletes;
                    service('auditLog')->record(
                        'delete',
                        $this->table,
                        $id,
                        $oldValues,
                        $softDelete ? ($this->findAuditRow($id) ?? []) : [],
                        ['soft_delete' => $softDelete],
                        $this->db,
                    );
                }
            }
        } finally {
            $this->auditSnapshots = [];
        }

        return $event;
    }

    /**
     * Record an application-specific action for this model.
     *
     * @param array<string, mixed> $newValues
     * @param array<string, mixed> $context
     */
    public function auditAction(string $action, int|string|null $recordId, array $newValues = [], array $context = []): int
    {
        return service('auditLog')->recordCustomAction(
            $action,
            $this->table,
            $recordId === null ? null : (string) $recordId,
            $newValues,
            $context,
            $this->db,
        );
    }

    public function auditTableName(): string
    {
        return $this->table;
    }

    public function auditPrimaryKey(): string
    {
        return $this->primaryKey;
    }

    public function auditDatabase(): BaseConnection
    {
        return $this->db;
    }

    /**
     * @param array<string, mixed> $row
     */
    public function auditIsSoftDeleted(array $row): bool
    {
        return $this->useSoftDeletes
            && $this->deletedField !== ''
            && ($row[$this->deletedField] ?? null) !== null;
    }

    /**
     * @param array<string, mixed> $row
     */
    public function replace(?array $row = null, bool $returnSQL = false)
    {
        if (service('auditLog')->shouldRecord('create', $this->table)
            || service('auditLog')->shouldRecord('update', $this->table)) {
            throw new LogicException('replace() is not supported on audited models.');
        }

        return parent::replace($row, $returnSQL);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findAuditRow(int|string|null $id, bool $forUpdate = false): ?array
    {
        if ($id === null || $this->primaryKey === '') {
            return null;
        }

        $builder = $this->db->table($this->table)->where($this->primaryKey, $id);
        $row     = $forUpdate
            ? RowLock::fetchOne($this->db, $builder)
            : $builder->get()->getRowArray();

        return $row === null ? null : $row;
    }

    private function stringifyId(mixed $id): ?string
    {
        return is_scalar($id) ? (string) $id : null;
    }

    private function validateAuditIds(mixed $ids): void
    {
        foreach (is_array($ids) ? $ids : [$ids] as $id) {
            if (! is_int($id) && ! is_string($id)) {
                throw new InvalidArgumentException('Audited record IDs must be integers or strings.');
            }
        }
    }

    protected function initializeAuditLog(): void
    {
        $this->registerAuditCallbacks();
    }

    private function registerAuditCallbacks(): void
    {
        foreach ([
            'afterFind'    => ['auditRead'],
            'afterInsert'  => ['auditCreate'],
            'beforeUpdate' => ['captureUpdate'],
            'afterUpdate'  => ['auditUpdate'],
            'beforeDelete' => ['captureDelete'],
            'afterDelete'  => ['auditDelete'],
        ] as $property => $callbacks) {
            $this->{$property} = array_values(array_unique([...$this->{$property}, ...$callbacks]));
        }
    }

    private function runWriteTransaction(string $action, callable $operation): mixed
    {
        if (! service('auditLog')->shouldRecord($action, $this->table)) {
            return $operation();
        }

        if (! $this->db->transBegin()) {
            throw new \RuntimeException('Unable to start the audit transaction.');
        }

        try {
            $result = $operation();
            if ($result === false || ! $this->db->transStatus()) {
                $this->db->transRollback();

                if ($result !== false) {
                    throw new \RuntimeException('The operation could not be committed with its audit entry.');
                }

                return $result;
            }

            if (! $this->db->transCommit()) {
                throw new \RuntimeException('The operation and its audit entry could not be committed.');
            }

            return $result;
        } catch (Throwable $exception) {
            $this->db->transRollback();
            throw $exception;
        }
    }
}
