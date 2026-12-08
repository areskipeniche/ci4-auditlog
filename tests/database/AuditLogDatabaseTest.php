<?php

use AuditLog\AuditModel;
use AuditLog\AuditLogService;
use AuditLog\Integrations\Shield\AuditableUser;
use AuditLog\Integrations\Settings\DatabaseHandler as SettingsAuditDatabaseHandler;
use CodeIgniter\Database\Config as Database;
use CodeIgniter\Config\Factories;
use CodeIgniter\Config\Services;
use CodeIgniter\Events\Events;
use CodeIgniter\HTTP\CLIRequest;
use CodeIgniter\Shield\Entities\User as ShieldUser;
use CodeIgniter\Settings\Config\Settings as SettingsConfig;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\App;
use AuditLog\Tests\Support\DashboardCsvIoFailures;

require_once __DIR__ . '/../_support/DashboardCsvIoFailures.php';

/**
 * @internal
 */
final class AuditLogDatabaseTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace = ['Tests\Support', 'AuditLog'];

    private array $originalAuditConfig = [];

    private ?array $originalSettingsDatabaseConfig = null;

    private ?array $originalShieldAuthConfig = null;

    protected function setUp(): void
    {
        parent::setUp();

        $auditConfig = config('AuditLog');
        $this->originalAuditConfig = [
            'searchDatabaseGroup' => $auditConfig->searchDatabaseGroup,
            'disabledActionsByTable' => $auditConfig->disabledActionsByTable,
            'allowedFieldsByTable' => $auditConfig->allowedFieldsByTable,
            'retentionDays' => $auditConfig->retentionDays,
            'requestContextFields' => $auditConfig->requestContextFields,
            'enabledActions' => $auditConfig->enabledActions,
            'shieldAuditEvents' => $auditConfig->shieldAuditEvents,
            'dashboardEnabled' => $auditConfig->dashboardEnabled,
            'dashboardRoutePrefix' => $auditConfig->dashboardRoutePrefix,
            'dashboardAuthorizer' => $auditConfig->dashboardAuthorizer,
            'dashboardExportMaxRows' => $auditConfig->dashboardExportMaxRows,
            'actorResolver' => $auditConfig->actorResolver,
        ];
        $auditConfig->searchDatabaseGroup = 'tests';
        Services::resetSingle('auditLog');

        $forge = Database::forge('tests');
        $forge->dropTable('audit_test_products', true);
        $forge->addField('id');
        $forge->addField([
            'name'   => ['type' => 'varchar', 'constraint' => 100],
            'secret' => ['type' => 'varchar', 'constraint' => 100, 'null' => true],
        ]);
        $forge->createTable('audit_test_products');
        $this->db->table($auditConfig->tableName)->truncate();
    }

    protected function tearDown(): void
    {
        $auditConfig = config('AuditLog');
        $auditConfig->searchDatabaseGroup = $this->originalAuditConfig['searchDatabaseGroup'];
        $auditConfig->disabledActionsByTable = $this->originalAuditConfig['disabledActionsByTable'];
        $auditConfig->allowedFieldsByTable = $this->originalAuditConfig['allowedFieldsByTable'];
        $auditConfig->retentionDays = $this->originalAuditConfig['retentionDays'];
        $auditConfig->requestContextFields = $this->originalAuditConfig['requestContextFields'];
        $auditConfig->enabledActions = $this->originalAuditConfig['enabledActions'];
        $auditConfig->shieldAuditEvents = $this->originalAuditConfig['shieldAuditEvents'];
        $auditConfig->dashboardEnabled = $this->originalAuditConfig['dashboardEnabled'];
        $auditConfig->dashboardRoutePrefix = $this->originalAuditConfig['dashboardRoutePrefix'];
        $auditConfig->dashboardAuthorizer = $this->originalAuditConfig['dashboardAuthorizer'];
        $auditConfig->dashboardExportMaxRows = $this->originalAuditConfig['dashboardExportMaxRows'];
        $auditConfig->actorResolver = $this->originalAuditConfig['actorResolver'];
        Services::resetSingle('auditLog');

        if ($this->originalSettingsDatabaseConfig !== null) {
            config(SettingsConfig::class)->database = $this->originalSettingsDatabaseConfig;
        }

        if ($this->originalShieldAuthConfig !== null) {
            $authConfig = config('Auth');
            $authConfig->DBGroup = $this->originalShieldAuthConfig['DBGroup'];
            $authConfig->tables['groups_users'] = $this->originalShieldAuthConfig['groups_users'];
            $authConfig->tables['permissions_users'] = $this->originalShieldAuthConfig['permissions_users'];
            Factories::reset('models');
        }

        $forge = Database::forge('tests');
        $forge->dropTable('audit_test_products', true);
        $forge->dropTable('audit_test_settings', true);
        $forge->dropTable('audit_test_shield_groups_users', true);
        $forge->dropTable('audit_test_shield_permissions_users', true);

        parent::tearDown();
    }

    public function testAuditSnapshotsSearchFieldPoliciesAndReversalUseModelDatabase(): void
    {
        $config = config('AuditLog');
        $config->allowedFieldsByTable['audit_test_products'] = ['name'];
        Services::resetSingle('auditLog');

        $model = $this->productModel();
        $id    = $model->insert(['name' => 'before', 'secret' => 'not logged']);

        $create = service('auditLog')->search([
            'action'     => 'create',
            'table_name' => 'audit_test_products',
        ])[0];
        $this->assertSame(['name' => 'before'], $create['new_values']);

        $model->update($id, ['name' => 'after']);
        $update = service('auditLog')->search([
            'action'     => 'update',
            'table_name' => 'audit_test_products',
        ])[0];

        $this->assertSame(['name' => 'before'], $update['old_values']);
        $this->assertSame(['name' => 'after'], $update['new_values']);

        service('auditLog')->revert((int) $update['id'], $model);

        $this->assertSame('before', $model->builder()->where('id', $id)->get()->getRowArray()['name']);
    }

    public function testRevertCreatedAndDeletedRowsSafely(): void
    {
        $model = $this->productModel();
        $createdId = $model->insert(['name' => 'created']);
        $createEntry = service('auditLog')->search([
            'action'     => 'create',
            'table_name' => 'audit_test_products',
            'record_id'  => (string) $createdId,
        ])[0];

        service('auditLog')->revert((int) $createEntry['id'], $model);
        $this->assertNull($model->builder()->where('id', $createdId)->get()->getRowArray());

        $deletedId = $model->insert(['name' => 'deleted']);
        $model->delete($deletedId);
        $deleteEntry = service('auditLog')->search([
            'action'     => 'delete',
            'table_name' => 'audit_test_products',
            'record_id'  => (string) $deletedId,
        ])[0];

        service('auditLog')->revert((int) $deleteEntry['id'], $model);
        $this->assertSame(
            ['id' => $deletedId, 'name' => 'deleted', 'secret' => null],
            $model->builder()->where('id', $deletedId)->get()->getRowArray(),
        );
    }

    public function testRevertRejectsRecordsChangedAfterTheirAuditEntry(): void
    {
        $model = $this->productModel();
        $id = $model->insert(['name' => 'before']);
        $model->update($id, ['name' => 'audited']);
        $entry = service('auditLog')->search([
            'action'     => 'update',
            'table_name' => 'audit_test_products',
            'record_id'  => (string) $id,
        ])[0];

        $this->db->table('audit_test_products')->where('id', $id)->update(['name' => 'changed later']);

        try {
            service('auditLog')->revert((int) $entry['id'], $model);
            $this->fail('Reverting must refuse to overwrite a record changed after the audit entry.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(
                'The record has changed since this audit entry; refusing to overwrite newer data.',
                $exception->getMessage(),
            );
        }

        $this->assertSame('changed later', $this->db->table('audit_test_products')->where('id', $id)->get()->getRowArray()['name']);
    }

    public function testRevertMatchesAndRestoresNullableValues(): void
    {
        $model = $this->productModel();
        $id = $model->insert(['name' => 'nullable', 'secret' => 'before']);
        $this->db->table('audit_test_products')->where('id', $id)->update(['secret' => null]);
        $config = config('AuditLog');
        $previousExcludedFields = $config->excludedFields;
        $config->excludedFields = array_values(array_diff($previousExcludedFields, ['secret']));
        Services::resetSingle('auditLog');

        try {
            service('auditLog')->record(
                'update',
                'audit_test_products',
                $id,
                ['secret' => 'before'],
                ['secret' => null],
                [],
                $this->db,
            );
            $entry = service('auditLog')->search([
                'action'     => 'update',
                'table_name' => 'audit_test_products',
                'record_id'  => (string) $id,
            ])[0];

            service('auditLog')->revert((int) $entry['id'], $model);

            $row = $this->db->table('audit_test_products')->where('id', $id)->get()->getRowArray();
            $this->assertSame('before', $row['secret']);
        } finally {
            $config->excludedFields = $previousExcludedFields;
            Services::resetSingle('auditLog');
        }
    }

    public function testRevertRejectsMissingAndRecreatedRecords(): void
    {
        $model = $this->productModel();
        $updatedId = $model->insert(['name' => 'will disappear']);
        $model->update($updatedId, ['name' => 'updated']);
        $updateEntry = service('auditLog')->search([
            'action'     => 'update',
            'table_name' => 'audit_test_products',
            'record_id'  => (string) $updatedId,
        ])[0];
        $this->db->table('audit_test_products')->where('id', $updatedId)->delete();

        try {
            service('auditLog')->revert((int) $updateEntry['id'], $model);
            $this->fail('Reverting an update must reject a missing current row.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(
                'The record has changed since this audit entry; refusing to overwrite newer data.',
                $exception->getMessage(),
            );
        }

        $deletedId = $model->insert(['name' => 'deleted then recreated']);
        $model->delete($deletedId);
        $deleteEntry = service('auditLog')->search([
            'action'     => 'delete',
            'table_name' => 'audit_test_products',
            'record_id'  => (string) $deletedId,
        ])[0];
        $this->db->table('audit_test_products')->insert([
            'id'   => $deletedId,
            'name' => 'new record',
        ]);

        try {
            service('auditLog')->revert((int) $deleteEntry['id'], $model);
            $this->fail('Reverting a deletion must not overwrite a recreated record.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(
                'A record with this identifier already exists or has changed; refusing to overwrite it.',
                $exception->getMessage(),
            );
        }
    }

    public function testRevertRollsBackWhenItsAuditEntryCannotBeMarked(): void
    {
        $model = $this->productModel();
        $recordId = $model->insert(['name' => 'transactional revert']);
        $entry = service('auditLog')->search([
            'action'     => 'create',
            'table_name' => 'audit_test_products',
            'record_id'  => (string) $recordId,
        ])[0];
        $triggerName = 'ignore_audit_revert_marker';
        $db = $model->auditDatabase();
        $db->query(sprintf(
            'CREATE TRIGGER %s BEFORE UPDATE ON %s WHEN OLD.id = %d BEGIN SELECT RAISE(IGNORE); END',
            $triggerName,
            $db->prefixTable(config('AuditLog')->tableName),
            $entry['id'],
        ));

        try {
            service('auditLog')->revert((int) $entry['id'], $model);
            $this->fail('The failed audit marker update must abort reversal.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Unable to mark the audit entry as reverted.', $exception->getMessage());
        } finally {
            $db->query('DROP TRIGGER IF EXISTS ' . $triggerName);
        }

        $this->assertNotNull($db->table('audit_test_products')->where('id', $recordId)->get()->getRowArray());
        $this->assertNull(service('auditLog')->findById((int) $entry['id'])['reverted_at']);
    }

    public function testRevertReportsFailedCreateAndUpdateMutations(): void
    {
        $model = $this->productModel();
        $db = $model->auditDatabase();
        $assertRejected = function (int $auditId, string $message) use ($model): void {
            try {
                service('auditLog')->revert($auditId, $model);
            } catch (\RuntimeException $exception) {
                $this->assertSame($message, $exception->getMessage());

                return;
            }

            $this->fail('A failed row mutation must abort reversal.');
        };

        $createdId = $model->insert(['name' => 'protected create']);
        $createEntry = service('auditLog')->search([
            'action'     => 'create',
            'table_name' => 'audit_test_products',
            'record_id'  => (string) $createdId,
        ])[0];
        $deleteTrigger = 'ignore_created_product_delete';
        $db->query(sprintf(
            'CREATE TRIGGER %s BEFORE DELETE ON %s WHEN OLD.id = %d BEGIN SELECT RAISE(IGNORE); END',
            $deleteTrigger,
            $db->prefixTable('audit_test_products'),
            $createdId,
        ));

        try {
            $assertRejected((int) $createEntry['id'], 'Unable to remove the created record.');
        } finally {
            $db->query('DROP TRIGGER IF EXISTS ' . $deleteTrigger);
        }

        $this->assertNotNull($db->table('audit_test_products')->where('id', $createdId)->get()->getRowArray());

        $updatedId = $model->insert(['name' => 'before update']);
        $model->update($updatedId, ['name' => 'after update']);
        $updateEntry = service('auditLog')->search([
            'action'     => 'update',
            'table_name' => 'audit_test_products',
            'record_id'  => (string) $updatedId,
        ])[0];
        $updateTrigger = 'ignore_audit_product_update';
        $db->query(sprintf(
            'CREATE TRIGGER %s BEFORE UPDATE ON %s WHEN OLD.id = %d BEGIN SELECT RAISE(IGNORE); END',
            $updateTrigger,
            $db->prefixTable('audit_test_products'),
            $updatedId,
        ));

        try {
            $assertRejected((int) $updateEntry['id'], 'Unable to restore the previous record values.');
        } finally {
            $db->query('DROP TRIGGER IF EXISTS ' . $updateTrigger);
        }

        $this->assertSame(
            'after update',
            $db->table('audit_test_products')->where('id', $updatedId)->get()->getRowArray()['name'],
        );
    }

    public function testRevertRejectsRowsThatDisappearDuringUpdateRestore(): void
    {
        $model = $this->productModel();
        $db = $model->auditDatabase();
        $recordId = $model->insert(['name' => 'before disappearance']);
        $model->update($recordId, ['name' => 'audited disappearance']);
        $entry = service('auditLog')->search([
            'action'     => 'update',
            'table_name' => 'audit_test_products',
            'record_id'  => (string) $recordId,
        ])[0];
        $triggerName = 'delete_product_after_audit_restore';
        $db->query(sprintf(
            'CREATE TRIGGER %s AFTER UPDATE ON %s WHEN OLD.id = %d BEGIN DELETE FROM %s WHERE id = NEW.id; END',
            $triggerName,
            $db->prefixTable('audit_test_products'),
            $recordId,
            $db->prefixTable('audit_test_products'),
        ));

        try {
            service('auditLog')->revert((int) $entry['id'], $model);
            $this->fail('Reversal must detect a row that disappears during restoration.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(
                'The record disappeared while its previous values were being restored.',
                $exception->getMessage(),
            );
        } finally {
            $db->query('DROP TRIGGER IF EXISTS ' . $triggerName);
        }

        $this->assertSame(
            'audited disappearance',
            $db->table('audit_test_products')->where('id', $recordId)->get()->getRowArray()['name'],
        );
    }

    public function testRevertRejectsDeletedRowsThatCannotBeFoundAfterReinsertion(): void
    {
        $model = $this->productModel();
        $db = $model->auditDatabase();
        $recordId = $model->insert(['name' => 'deleted for reinsertion']);
        $model->delete($recordId);
        $entry = service('auditLog')->search([
            'action'     => 'delete',
            'table_name' => 'audit_test_products',
            'record_id'  => (string) $recordId,
        ])[0];
        $triggerName = 'ignore_deleted_product_reinsert';
        $db->query(sprintf(
            'CREATE TRIGGER %s BEFORE INSERT ON %s WHEN NEW.id = %d BEGIN SELECT RAISE(IGNORE); END',
            $triggerName,
            $db->prefixTable('audit_test_products'),
            $recordId,
        ));

        try {
            service('auditLog')->revert((int) $entry['id'], $model);
            $this->fail('Reversal must detect a missing row after reinsertion.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(
                'The deleted record could not be found after reinsertion.',
                $exception->getMessage(),
            );
        } finally {
            $db->query('DROP TRIGGER IF EXISTS ' . $triggerName);
        }

        $this->assertNull($db->table('audit_test_products')->where('id', $recordId)->get()->getRowArray());
    }

    public function testRevertRollsBackWhenTheTransactionStatusHasFailed(): void
    {
        $model = new class extends AuditModel {
            protected $DBGroup = 'tests';
            protected $table = 'audit_test_products';
            protected $allowedFields = ['name', 'secret'];
            protected $returnType = 'array';

            public function auditIsSoftDeleted(array $row): bool
            {
                try {
                    return $this->db->query('SELECT * FROM missing_audit_transaction_table') === false;
                } catch (\Throwable) {
                    return true;
                }
            }
        };
        $recordId = $model->insert(['name' => 'current value']);
        $auditId = service('auditLog')->record(
            'delete',
            'audit_test_products',
            $recordId,
            ['name' => 'original value'],
            ['name' => 'current value'],
            ['soft_delete' => true],
            $model->auditDatabase(),
        );
        $db = $model->auditDatabase();

        try {
            service('auditLog')->revert($auditId, $model);
            $this->fail('A failed database transaction must abort the reversal.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('The audit reversal transaction failed.', $exception->getMessage());
        } finally {
            $db->resetTransStatus();
        }

        $this->assertSame(
            'current value',
            $db->table('audit_test_products')->where('id', $recordId)->get()->getRowArray()['name'],
        );
        $this->assertNull(service('auditLog')->findById($auditId)['reverted_at']);
    }

    public function testRevertRestoresSoftDeletedRowsAndReportsRestoreFailures(): void
    {
        $db = db_connect('tests');
        $makeReverter = function () use ($db): \AuditLog\AuditableModelInterface {
            $model = $this->createMock(\AuditLog\AuditableModelInterface::class);
            $model->method('auditDatabase')->willReturn($db);
            $model->method('auditTableName')->willReturn('audit_test_products');
            $model->method('auditPrimaryKey')->willReturn('id');
            $model->method('auditIsSoftDeleted')->willReturn(true);

            return $model;
        };
        $recordDelete = function (string $currentValue, string $oldValue) use ($db): array {
            $recordId = $this->productModel()->insert(['name' => $currentValue]);
            $auditId = service('auditLog')->record(
                'delete',
                'audit_test_products',
                $recordId,
                ['name' => $oldValue],
                ['name' => $currentValue],
                ['soft_delete' => true],
                $db,
            );

            return [$recordId, $auditId];
        };
        $assertRejected = function (int $auditId, string $message) use ($makeReverter): void {
            try {
                service('auditLog')->revert($auditId, $makeReverter());
            } catch (\RuntimeException $exception) {
                $this->assertSame($message, $exception->getMessage());

                return;
            }

            $this->fail('A failed soft-delete restoration must abort reversal.');
        };

        [$restoredId, $restoredAuditId] = $recordDelete('deleted value', 'original value');
        service('auditLog')->revert($restoredAuditId, $makeReverter());
        $this->assertSame(
            'original value',
            $db->table('audit_test_products')->where('id', $restoredId)->get()->getRowArray()['name'],
        );

        [$failedId, $failedAuditId] = $recordDelete('unchanged after failure', 'not applied');
        $ignoreTrigger = 'ignore_soft_delete_restore';
        $db->query(sprintf(
            'CREATE TRIGGER %s BEFORE UPDATE ON %s WHEN OLD.id = %d BEGIN SELECT RAISE(IGNORE); END',
            $ignoreTrigger,
            $db->prefixTable('audit_test_products'),
            $failedId,
        ));

        try {
            $assertRejected($failedAuditId, 'Unable to restore the deleted record.');
        } finally {
            $db->query('DROP TRIGGER IF EXISTS ' . $ignoreTrigger);
        }

        [$missingId, $missingAuditId] = $recordDelete('deleted during restore', 'not applied');
        $deleteTrigger = 'delete_soft_record_after_restore';
        $db->query(sprintf(
            'CREATE TRIGGER %s AFTER UPDATE ON %s WHEN OLD.id = %d BEGIN DELETE FROM %s WHERE id = NEW.id; END',
            $deleteTrigger,
            $db->prefixTable('audit_test_products'),
            $missingId,
            $db->prefixTable('audit_test_products'),
        ));

        try {
            $assertRejected($missingAuditId, 'The soft-deleted record could not be restored.');
        } finally {
            $db->query('DROP TRIGGER IF EXISTS ' . $deleteTrigger);
        }
    }

    public function testRevertRejectsInvalidAuditEntryStates(): void
    {
        $model = $this->productModel();
        $createAudit = function (string $name) use ($model): int {
            $recordId = $model->insert(['name' => $name]);
            $entry    = service('auditLog')->search([
                'action'     => 'create',
                'table_name' => 'audit_test_products',
                'record_id'  => (string) $recordId,
            ])[0];

            return (int) $entry['id'];
        };
        $assertRejected = function (int $auditId, string $message) use ($model): void {
            try {
                service('auditLog')->revert($auditId, $model);
            } catch (\RuntimeException | \InvalidArgumentException $exception) {
                $this->assertStringContainsString($message, $exception->getMessage());

                return;
            }

            $this->fail('Invalid audit entries must not be reverted.');
        };

        $assertRejected(999999, 'Audit entry not found');

        $auditId = $createAudit('wrong table');
        $this->db->table(config('AuditLog')->tableName)
            ->where('id', $auditId)
            ->update(['table_name' => 'audit_test_other']);
        $assertRejected($auditId, 'model table does not match');

        $auditId = $createAudit('already reverted');
        $this->db->table(config('AuditLog')->tableName)
            ->where('id', $auditId)
            ->update(['reverted_at' => date('Y-m-d H:i:s')]);
        $assertRejected($auditId, 'already been reverted');

        $auditId = $createAudit('unsupported action');
        $this->db->table(config('AuditLog')->tableName)
            ->where('id', $auditId)
            ->update(['action' => 'approve']);
        $assertRejected($auditId, 'Only create, update, and delete');

        $auditId = $createAudit('missing record ID');
        $this->db->table(config('AuditLog')->tableName)
            ->where('id', $auditId)
            ->update(['record_id' => null]);
        $assertRejected($auditId, 'no record identifier');

        $auditId = $createAudit('missing restore values');
        $this->db->table(config('AuditLog')->tableName)
            ->where('id', $auditId)
            ->update([
                'action'     => 'update',
                'old_values' => '[]',
                'new_values' => '[]',
            ]);
        $assertRejected($auditId, 'no restorable field values');

        $recordId = $model->insert(['name' => 'same values']);
        $model->update($recordId, ['name' => 'same values changed']);
        $updateEntry = service('auditLog')->search([
            'action'     => 'update',
            'table_name' => 'audit_test_products',
            'record_id'  => (string) $recordId,
        ])[0];
        $sameSnapshot = json_encode(['name' => 'same values changed'], JSON_THROW_ON_ERROR);
        $this->db->table(config('AuditLog')->tableName)
            ->where('id', $updateEntry['id'])
            ->update([
                'old_values' => $sameSnapshot,
                'new_values' => $sameSnapshot,
            ]);
        $assertRejected((int) $updateEntry['id'], 'no reversible field changes');

        $auditId = $createAudit('array snapshot values');
        $this->db->table(config('AuditLog')->tableName)
            ->where('id', $auditId)
            ->update([
                'action'     => 'update',
                'old_values' => json_encode(['name' => ['before']], JSON_THROW_ON_ERROR),
                'new_values' => json_encode(['name' => ['after']], JSON_THROW_ON_ERROR),
            ]);
        $assertRejected($auditId, 'record has changed since this audit entry');
    }

    public function testPerTableReadControlsAndRetentionCleanup(): void
    {
        $config = config('AuditLog');
        $config->disabledActionsByTable['audit_test_products'] = ['read'];
        $config->retentionDays = 1;
        Services::resetSingle('auditLog');

        $model = $this->productModel();
        $id    = $model->insert(['name' => 'retained']);
        $model->find($id);

        $reads = service('auditLog')->search([
            'action'     => 'read',
            'table_name' => 'audit_test_products',
        ]);
        $this->assertSame([], $reads);

        $this->db->table($config->tableName)
            ->where('action', 'create')
            ->update(['created_at' => '2000-01-01 00:00:00']);

        $this->assertSame(1, service('auditLog')->countExpired());
        $this->assertCount(1, service('auditLog')->search(['action' => 'create']));
        $this->assertSame(1, service('auditLog')->pruneExpired());
        $this->assertSame([], service('auditLog')->search(['action' => 'create']));
    }

    public function testBatchAndReplaceOperationsPassThroughWhenActionsAreDisabled(): void
    {
        $config = config('AuditLog');
        $config->disabledActionsByTable['audit_test_products'] = ['create', 'update'];
        Services::resetSingle('auditLog');
        $model = $this->productModel();

        $this->assertNotFalse($model->insertBatch([
            ['name' => 'first batch row'],
            ['name' => 'second batch row'],
        ]));
        $rows = $this->db->table('audit_test_products')->orderBy('id')->get()->getResultArray();
        $this->assertCount(2, $rows);

        $firstId = (int) $rows[0]['id'];
        $this->assertNotFalse($model->updateBatch([
            ['id' => $firstId, 'name' => 'updated in batch'],
        ], 'id'));
        $this->assertSame(
            'updated in batch',
            $this->db->table('audit_test_products')->where('id', $firstId)->get()->getRowArray()['name'],
        );

        $this->assertTrue($model->replace(['id' => $firstId, 'name' => 'replaced row']));
        $this->assertSame(
            'replaced row',
            $this->db->table('audit_test_products')->where('id', $firstId)->get()->getRowArray()['name'],
        );
        $this->assertSame([], service('auditLog')->search(['table_name' => 'audit_test_products']));
    }

    public function testPruneCommandSupportsDryRunAndDeletesExpiredEntries(): void
    {
        $config = config('AuditLog');
        $config->retentionDays = 1;
        Services::resetSingle('auditLog');

        $id = $this->productModel()->insert(['name' => 'expired']);
        $this->db->table($config->tableName)
            ->where('record_id', (string) $id)
            ->update(['created_at' => '2000-01-01 00:00:00']);

        $dryRun = service('commands')->run('auditlog:prune', ['dry-run' => null]);
        $this->assertSame(EXIT_SUCCESS, $dryRun);
        $this->assertSame(1, service('auditLog')->countExpired());

        $pruned = service('commands')->run('auditlog:prune', []);
        $this->assertSame(EXIT_SUCCESS, $pruned);
        $this->assertSame(0, service('auditLog')->countExpired());

        $config->retentionDays = 0;
        $notConfigured = service('commands')->run('auditlog:prune', []);
        $this->assertSame(EXIT_ERROR, $notConfigured);
    }

    public function testShieldAuthenticationEventsAreAuditedWithoutStoringPasswords(): void
    {
        $config                    = config('AuditLog');
        $config->shieldAuditEvents = ['login', 'logout', 'failedLogin', 'register'];
        Services::resetSingle('auditLog');

        Events::trigger('login', new ShieldUser(['id' => 51]));
        Events::trigger('logout', new ShieldUser(['id' => 51]));
        Events::trigger('register', new ShieldUser(['id' => 52]));
        Events::trigger('failedLogin', [
            'email'    => 'person@example.test',
            'username' => 'person',
            'password' => 'must-not-be-recorded',
            'token'    => 'must-not-be-recorded-either',
        ]);

        $login = service('auditLog')->search(['action' => 'shield.login'])[0];
        $this->assertSame('users', $login['table_name']);
        $this->assertSame('51', $login['record_id']);
        $this->assertSame([], $login['new_values']);

        $logout = service('auditLog')->search(['action' => 'shield.logout'])[0];
        $this->assertSame('51', $logout['record_id']);

        $register = service('auditLog')->search(['action' => 'shield.register'])[0];
        $this->assertSame('52', $register['record_id']);

        $failedLogin = service('auditLog')->search(['action' => 'shield.failed_login'])[0];
        $this->assertNull($failedLogin['record_id']);
        $this->assertSame([
            'source' => 'codeigniter-shield',
            'identifier' => [
                'email'    => 'person@example.test',
                'username' => 'person',
            ],
        ], $failedLogin['context']);
        $this->assertStringNotContainsString('must-not-be-recorded', json_encode($failedLogin));
    }

    public function testConfiguredRequestMetadataIsOptInAndValidatesRequestIds(): void
    {
        $config = config('AuditLog');
        $config->requestContextFields = [];
        Services::resetSingle('auditLog');
        $recordContext = [];
        $route = static function () use (&$recordContext): string {
            service('auditLog')->record(
                'create',
                'audit_test_products',
                'request-context',
                [],
                ['name' => 'request-context'],
                $recordContext,
                db_connect('tests'),
            );

            return 'recorded';
        };
        $this->withRoutes([
            ['GET', 'audit-test-context', $route],
        ]);

        $superglobals = service('superglobals');
        $oldUserAgent = $superglobals->server('HTTP_USER_AGENT');
        $oldRemoteIp  = $superglobals->server('REMOTE_ADDR');
        $superglobals->setServer('HTTP_USER_AGENT', 'AuditLogTest/1.0');
        $superglobals->setServer('REMOTE_ADDR', '203.0.113.10');

        try {
            $this->call('GET', 'audit-test-context')->assertStatus(200);
            $entry = service('auditLog')->search(['record_id' => 'request-context'])[0];
            $this->assertArrayNotHasKey('request_metadata', $entry['context']);

            $config->requestContextFields = ['ip_address', 'user_agent', 'request_id'];
            Services::resetSingle('auditLog');
            $this->withHeaders([
                'User-Agent'   => 'AuditLogTest/1.0',
                'X-Request-ID' => 'request-123',
            ])->call('GET', 'audit-test-context')->assertStatus(200);

            $entry = service('auditLog')->search(['record_id' => 'request-context'])[0];
            $metadata = $entry['context']['request_metadata'];
            $this->assertSame('AuditLogTest/1.0', $metadata['user_agent']);
            $this->assertSame('request-123', $metadata['request_id']);
            $this->assertSame('203.0.113.10', $metadata['ip_address']);

            $this->withHeaders([
                'User-Agent'   => 'AuditLogTest/1.0',
                'X-Request-ID' => 'invalid id',
            ])->call('GET', 'audit-test-context')->assertStatus(200);
            $entry = service('auditLog')->search(['record_id' => 'request-context'])[0];
            $this->assertArrayNotHasKey('request_id', $entry['context']['request_metadata']);

            $recordContext = ['request_metadata' => 'invalid'];
            $this->withHeaders([
                'User-Agent'   => 'AuditLogTest/1.0',
                'X-Request-ID' => 'invalid id',
            ])->call('GET', 'audit-test-context')->assertStatus(200);
            $entry = service('auditLog')->search(['record_id' => 'request-context'])[0];
            $metadata = $entry['context']['request_metadata'];
            $this->assertSame('AuditLogTest/1.0', $metadata['user_agent']);
            $this->assertSame('203.0.113.10', $metadata['ip_address']);
            $this->assertArrayNotHasKey('request_id', $metadata);
        } finally {
            $oldUserAgent === null
                ? $superglobals->unsetServer('HTTP_USER_AGENT')
                : $superglobals->setServer('HTTP_USER_AGENT', $oldUserAgent);
            $oldRemoteIp === null
                ? $superglobals->unsetServer('REMOTE_ADDR')
                : $superglobals->setServer('REMOTE_ADDR', $oldRemoteIp);
        }
    }

    public function testRequestMetadataIsNotCapturedForCliRequests(): void
    {
        $config = config('AuditLog');
        $previousFields = $config->requestContextFields;
        $previousRequest = service('request');
        $config->requestContextFields = ['request_id'];
        Services::resetSingle('auditLog');
        Services::injectMock('request', new CLIRequest(config(App::class)));

        try {
            service('auditLog')->record(
                'create',
                'audit_test_products',
                'cli-context',
                [],
                ['name' => 'CLI event'],
                [],
                db_connect('tests'),
            );
            $entry = service('auditLog')->search(['record_id' => 'cli-context'])[0];
            $this->assertArrayNotHasKey('request_metadata', $entry['context']);
        } finally {
            $config->requestContextFields = $previousFields;
            Services::injectMock('request', $previousRequest);
            Services::resetSingle('auditLog');
        }
    }

    public function testStoreSanitizesNestedSensitiveValuesAndResources(): void
    {
        $resource = fopen('php://temp', 'w+');
        $this->assertIsResource($resource);

        try {
            service('auditLog')->record(
                'create',
                'audit_test_products',
                'sanitized-values',
                [],
                [
                    'profile' => [
                        'password' => 'nested-password',
                        'settings' => (object) [
                            'secret'  => 'nested-secret',
                            'visible' => 'keep',
                        ],
                        'preferences' => [
                            'theme' => ['color' => 'blue'],
                        ],
                        'resource' => $resource,
                    ],
                    'object'   => (object) [
                        'password' => 'object-password',
                        'visible'  => 'keep',
                    ],
                    'resource' => $resource,
                ],
                [],
                db_connect('tests'),
            );
        } finally {
            fclose($resource);
        }

        $entry = service('auditLog')->search(['record_id' => 'sanitized-values'])[0];
        $this->assertSame([
            'profile' => [
                'settings' => ['visible' => 'keep'],
                'preferences' => ['theme' => ['color' => 'blue']],
                'resource' => '[resource]',
            ],
            'object'  => ['visible' => 'keep'],
            'resource' => '[resource]',
        ], $entry['new_values']);
    }

    public function testShieldGroupAndPermissionChangesAreAuditedTransactionally(): void
    {
        $auditConfig                    = config('AuditLog');
        $auditConfig->shieldAuditEvents = ['groupChanges', 'permissionChanges'];
        Services::resetSingle('auditLog');

        $settingsConfig                     = config(SettingsConfig::class);
        $this->originalSettingsDatabaseConfig = $settingsConfig->database;
        $settingsConfig->database = [
            ...$settingsConfig->database,
            'table'       => 'audit_test_settings',
            'group'       => 'tests',
            'deferWrites' => false,
        ];

        $authConfig                = config('Auth');
        $originalAuthDbGroup       = $authConfig->DBGroup;
        $originalGroupTable        = $authConfig->tables['groups_users'];
        $originalPermissionTable   = $authConfig->tables['permissions_users'];
        $this->originalShieldAuthConfig = [
            'DBGroup'         => $originalAuthDbGroup,
            'groups_users'    => $originalGroupTable,
            'permissions_users' => $originalPermissionTable,
        ];
        $groupTable                = 'audit_test_shield_groups_users';
        $permissionTable           = 'audit_test_shield_permissions_users';
        $authConfig->DBGroup       = 'tests';
        $authConfig->tables['groups_users']      = $groupTable;
        $authConfig->tables['permissions_users'] = $permissionTable;

        Factories::reset('models');
        $forge = Database::forge('tests');
        $forge->dropTable($groupTable, true);
        $forge->dropTable($permissionTable, true);
        $forge->dropTable('audit_test_settings', true);

        $forge->addField('id');
        $forge->addField([
            'class'      => ['type' => 'varchar', 'constraint' => 255],
            'key'        => ['type' => 'varchar', 'constraint' => 255],
            'value'      => ['type' => 'text', 'null' => true],
            'type'       => ['type' => 'varchar', 'constraint' => 31],
            'context'    => ['type' => 'varchar', 'constraint' => 255, 'null' => true],
            'created_at' => ['type' => 'datetime'],
            'updated_at' => ['type' => 'datetime'],
        ]);
        $forge->createTable('audit_test_settings');
        $forge->addField('id');
        $forge->addField([
            'user_id'    => ['type' => 'integer'],
            'group'      => ['type' => 'varchar', 'constraint' => 255],
            'created_at' => ['type' => 'datetime'],
        ]);
        $forge->createTable($groupTable);

        $forge->addField('id');
        $forge->addField([
            'user_id'    => ['type' => 'integer'],
            'permission' => ['type' => 'varchar', 'constraint' => 255],
            'created_at' => ['type' => 'datetime'],
        ]);
        $forge->createTable($permissionTable);

        try {
            try {
                (new AuditableUser())->addGroup('admin');
                $this->fail('Membership changes for unpersisted users must be rejected.');
            } catch (\RuntimeException $exception) {
                $this->assertSame(
                    'Shield membership changes can only be audited for persisted users.',
                    $exception->getMessage(),
                );
            }

            $auditConfig->shieldAuditEvents = ['permissionChanges'];
            $unloggedUser = new AuditableUser(['id' => 55]);
            $this->assertSame($unloggedUser, $unloggedUser->addGroup('admin'));
            $this->assertSame([], service('auditLog')->search([
                'action'    => 'shield.group_changes',
                'record_id' => '55',
            ]));
            $auditConfig->shieldAuditEvents = ['groupChanges', 'permissionChanges'];

            $database = Database::connect('tests');
            $transEnabled = $database->transEnabled;
            $database->transEnabled = false;

            try {
                (new AuditableUser(['id' => 57]))->addGroup('admin');
                $this->fail('Membership changes must stop when the transaction cannot start.');
            } catch (\RuntimeException $exception) {
                $this->assertSame(
                    'Unable to start a transaction for the Shield membership change.',
                    $exception->getMessage(),
                );
            } finally {
                $database->transEnabled = $transEnabled;
            }

            $user = new AuditableUser(['id' => 53]);
            $user->addGroup('admin');
            $user->addPermission('admin.access');

            $groupChange = service('auditLog')->search([
                'action'     => 'shield.group_changes',
                'table_name' => 'users',
                'record_id'  => '53',
            ])[0];
            $this->assertSame(['groups' => []], $groupChange['old_values']);
            $this->assertSame(['groups' => ['admin']], $groupChange['new_values']);
            $this->assertSame('addGroup', $groupChange['context']['operation']);

            $user->syncGroups('user');
            $user->addGroup('user');
            $groupSync = service('auditLog')->search([
                'action'     => 'shield.group_changes',
                'table_name' => 'users',
                'record_id'  => '53',
            ])[0];
            $this->assertSame(['groups' => ['admin']], $groupSync['old_values']);
            $this->assertSame(['groups' => ['user']], $groupSync['new_values']);
            $this->assertSame('syncGroups', $groupSync['context']['operation']);
            $this->assertCount(2, service('auditLog')->search([
                'action'    => 'shield.group_changes',
                'record_id' => '53',
            ]));

            $user->removeGroup('user');
            $groupRemoval = service('auditLog')->search([
                'action'     => 'shield.group_changes',
                'table_name' => 'users',
                'record_id'  => '53',
            ])[0];
            $this->assertSame(['groups' => ['user']], $groupRemoval['old_values']);
            $this->assertSame(['groups' => []], $groupRemoval['new_values']);
            $this->assertSame('removeGroup', $groupRemoval['context']['operation']);

            $permissionChange = service('auditLog')->search([
                'action'     => 'shield.permission_changes',
                'table_name' => 'users',
                'record_id'  => '53',
            ])[0];
            $this->assertSame(['permissions' => []], $permissionChange['old_values']);
            $this->assertSame(['permissions' => ['admin.access']], $permissionChange['new_values']);
            $this->assertSame('addPermission', $permissionChange['context']['operation']);

            $user->removePermission('admin.access');
            $permissionRemoval = service('auditLog')->search([
                'action'     => 'shield.permission_changes',
                'table_name' => 'users',
                'record_id'  => '53',
            ])[0];
            $this->assertSame(['permissions' => ['admin.access']], $permissionRemoval['old_values']);
            $this->assertSame(['permissions' => []], $permissionRemoval['new_values']);
            $this->assertSame('removePermission', $permissionRemoval['context']['operation']);

            $user->syncPermissions('admin.access');
            $permissionSync = service('auditLog')->search([
                'action'     => 'shield.permission_changes',
                'table_name' => 'users',
                'record_id'  => '53',
            ])[0];
            $this->assertSame(['permissions' => []], $permissionSync['old_values']);
            $this->assertSame(['permissions' => ['admin.access']], $permissionSync['new_values']);
            $this->assertSame('syncPermissions', $permissionSync['context']['operation']);

            $triggerName = 'audit_test_fail_shield_log';
            $this->db->query(sprintf(
                "CREATE TRIGGER %s BEFORE INSERT ON %s WHEN NEW.action IN ('shield.group_changes', 'shield.permission_changes') BEGIN SELECT RAISE(ABORT, 'forced audit failure'); END",
                $triggerName,
                '"' . $this->db->prefixTable($auditConfig->tableName) . '"',
            ));

            try {
                $failedUser = new AuditableUser(['id' => 54]);

                try {
                    $failedUser->addGroup('user');
                    $this->fail('The failed audit insert should abort the membership change.');
                } catch (\RuntimeException $exception) {
                    $this->assertSame('Unable to persist the audit entry.', $exception->getMessage());
                }

                $this->assertSame([], $failedUser->getGroups());
                $this->assertSame([], model(\CodeIgniter\Shield\Models\GroupModel::class)->getForUser($failedUser));
                $this->assertSame([], service('auditLog')->search([
                    'action'    => 'shield.group_changes',
                    'record_id' => '54',
                ]));

                $failedPermissionUser = new AuditableUser(['id' => 56]);

                try {
                    $failedPermissionUser->addPermission('admin.access');
                    $this->fail('The failed permission audit insert should abort the membership change.');
                } catch (\RuntimeException $exception) {
                    $this->assertSame('Unable to persist the audit entry.', $exception->getMessage());
                }

                $this->assertSame([], $failedPermissionUser->getPermissions());
                $this->assertSame(
                    0,
                    $this->db->table($permissionTable)->where('user_id', 56)->countAllResults(),
                );
                $this->assertSame([], service('auditLog')->search([
                    'action'    => 'shield.permission_changes',
                    'record_id' => '56',
                ]));
            } finally {
                $this->db->query('DROP TRIGGER IF EXISTS ' . $triggerName);
                $this->db->resetTransStatus();
            }
        } finally {
            $forge->dropTable($groupTable, true);
            $forge->dropTable($permissionTable, true);
            $authConfig->DBGroup = $originalAuthDbGroup;
            $authConfig->tables['groups_users'] = $originalGroupTable;
            $authConfig->tables['permissions_users'] = $originalPermissionTable;
            Factories::reset('models');
            $this->originalShieldAuthConfig = null;
        }
    }

    public function testSettingsDatabaseHandlerAuditsSynchronousWrites(): void
    {
        $settingsConfig = config(SettingsConfig::class);
        $this->originalSettingsDatabaseConfig = $settingsConfig->database;
        $settingsConfig->database = [
            ...$settingsConfig->database,
            'table'       => 'audit_test_settings',
            'group'       => 'tests',
            'deferWrites' => false,
        ];

        $config = config('AuditLog');
        $config->enabledActions = [...$config->enabledActions, 'settings.set', 'settings.forget'];
        Services::resetSingle('auditLog');

        $forge = Database::forge('tests');
        $forge->addField('id');
        $forge->addField([
            'class'      => ['type' => 'varchar', 'constraint' => 255],
            'key'        => ['type' => 'varchar', 'constraint' => 255],
            'value'      => ['type' => 'text', 'null' => true],
            'type'       => ['type' => 'varchar', 'constraint' => 31],
            'context'    => ['type' => 'varchar', 'constraint' => 255, 'null' => true],
            'created_at' => ['type' => 'datetime'],
            'updated_at' => ['type' => 'datetime'],
        ]);
        $forge->createTable('audit_test_settings');

        $handler = new SettingsAuditDatabaseHandler();
        $handler->set('Tests\\Config\\Feature', 'enabled', false);
        $handler->set('Tests\\Config\\Feature', 'enabled', true);
        $handler->forget('Tests\\Config\\Feature', 'enabled');

        $entries = service('auditLog')->search([
            'table_name' => 'audit_test_settings',
        ]);

        $this->assertSame(['settings.forget', 'settings.set', 'settings.set'], array_column($entries, 'action'));
        $this->assertSame(false, $entries[1]['old_values']['value']);
        $this->assertSame(true, $entries[1]['new_values']['value']);

        $handler->setMany([
            ['class' => 'Tests\\Config\\Feature', 'property' => 'first', 'value' => 'one'],
            ['class' => 'Tests\\Config\\Feature', 'property' => 'second', 'value' => 'two'],
        ], 'batch');
        $handler->setMany([], 'batch');
        $handler->forgetMany([], 'batch');
        $handler->forgetMany([
            ['class' => 'Tests\\Config\\Feature', 'property' => 'first'],
            ['class' => 'Tests\\Config\\Feature', 'property' => 'second'],
        ], 'batch');

        $batchEntries = array_values(array_filter(
            service('auditLog')->search(['table_name' => 'audit_test_settings']),
            static fn (array $entry): bool => ($entry['context']['context'] ?? null) === 'batch',
        ));
        $this->assertSame(
            ['settings.forget', 'settings.forget', 'settings.set', 'settings.set'],
            array_column($batchEntries, 'action'),
        );
        $this->assertSame('two', $batchEntries[0]['old_values']['value']);
        $this->assertSame('one', $batchEntries[1]['old_values']['value']);
        $this->assertSame('two', $batchEntries[2]['new_values']['value']);
        $this->assertSame('one', $batchEntries[3]['new_values']['value']);

        try {
            $handler->flush();
            $this->fail('The audited Settings handler must reject flush().');
        } catch (\LogicException $exception) {
            $this->assertStringContainsString('use forgetMany() instead', $exception->getMessage());
        }

        $triggerName = 'audit_test_fail_settings_log';
        $this->db->query(sprintf(
            "CREATE TRIGGER %s BEFORE INSERT ON %s WHEN NEW.action = 'settings.set' BEGIN SELECT RAISE(ABORT, 'forced audit failure'); END",
            $triggerName,
            '"' . $this->db->prefixTable($config->tableName) . '"',
        ));

        try {
            try {
                $handler->set('Tests\\Config\\Feature', 'rollback', 'must-not-persist');
                $this->fail('A failed audit insert should roll back the Settings write.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Unable to persist the audit entry.', $exception->getMessage());
            }

            $this->assertFalse($handler->has('Tests\\Config\\Feature', 'rollback'));
            $this->assertSame(
                0,
                $this->db->table('audit_test_settings')
                    ->where('class', 'Tests\\Config\\Feature')
                    ->where('key', 'rollback')
                    ->countAllResults(),
            );
        } finally {
            $this->db->query('DROP TRIGGER IF EXISTS ' . $triggerName);
            $this->db->resetTransStatus();
        }
    }

    public function testAuditSearchPaginationDateFiltersAndFindById(): void
    {
        $model = $this->productModel();
        $model->insert(['name' => 'first']);
        $model->insert(['name' => 'second']);
        $model->insert(['name' => 'third']);

        $service = service('auditLog');
        $filters = [
            'table_name' => 'audit_test_products',
            'from'       => date('Y-m-d'),
            'to'         => date('Y-m-d'),
        ];
        $firstPage = $service->searchPage($filters, 1, 2);
        $lastPage  = $service->searchPage($filters, 2, 2);

        $this->assertSame(3, $firstPage['total']);
        $this->assertSame(2, $firstPage['pages']);
        $this->assertCount(2, $firstPage['items']);
        $this->assertCount(1, $lastPage['items']);
        $this->assertSame(
            $firstPage['items'][0],
            $service->findById((int) $firstPage['items'][0]['id']),
        );
        $this->assertSame([], $service->search(['table_name' => 'audit_test_products', 'from' => '2999-01-01']));
    }

    public function testFindByIdHandlesScalarAndCorruptJsonExplicitly(): void
    {
        $model = $this->productModel();
        $recordId = $model->insert(['name' => 'decode values']);
        $entry = service('auditLog')->search([
            'action'     => 'create',
            'table_name' => 'audit_test_products',
            'record_id'  => (string) $recordId,
        ])[0];
        $tableName = config('AuditLog')->tableName;

        $this->db->table($tableName)->where('id', $entry['id'])->update(['context' => '']);
        $this->assertNull(service('auditLog')->findById((int) $entry['id'])['context']);

        $this->db->table($tableName)->where('id', $entry['id'])->update(['context' => 'null']);
        $this->assertNull(service('auditLog')->findById((int) $entry['id'])['context']);

        $this->db->table($tableName)->where('id', $entry['id'])->update(['context' => '{invalid']);
        $this->expectException(\JsonException::class);
        service('auditLog')->findById((int) $entry['id']);
    }

    public function testModelCanRecordEnabledApplicationSpecificActions(): void
    {
        $config = config('AuditLog');
        $config->enabledActions = [...$config->enabledActions, 'approve'];
        Services::resetSingle('auditLog');

        $model = $this->productModel();
        $recordId = $model->insert(['name' => 'needs review']);
        $auditId = $model->auditAction(
            'approve',
            $recordId,
            ['status' => 'approved'],
            ['reason' => 'review complete'],
        );

        $entry = service('auditLog')->findById($auditId);
        $this->assertNotNull($entry);
        $this->assertSame('approve', $entry['action']);
        $this->assertSame((string) $recordId, $entry['record_id']);
        $this->assertSame(['status' => 'approved'], $entry['new_values']);
        $this->assertSame(['reason' => 'review complete'], $entry['context']);
    }

    public function testActorResolverStoresValidActorAndRejectsInvalidValues(): void
    {
        $config = config('AuditLog');

        try {
            $config->actorResolver = static fn (): array => [
                'id'           => 44,
                'access_level' => 'admin',
                'roles'        => ['admin', 'auditor'],
            ];
            Services::resetSingle('auditLog');
            service('auditLog')->record(
                'create',
                'audit_test_products',
                'actor-valid',
                [],
                ['name' => 'actor metadata'],
                [],
                db_connect('tests'),
            );
            $entry = service('auditLog')->search(['record_id' => 'actor-valid'])[0];
            $this->assertSame('44', $entry['actor_id']);
            $this->assertSame('admin', $entry['access_level']);
            $this->assertSame(['admin', 'auditor'], $entry['roles']);

            $invalidResolvers = [
                ['resolver' => static fn () => null, 'message' => 'must return an array'],
                ['resolver' => static fn (): array => ['id' => true], 'message' => 'actor ID'],
                ['resolver' => static fn (): array => ['access_level' => 1], 'message' => 'access level'],
                ['resolver' => static fn (): array => ['roles' => 'admin'], 'message' => 'roles must be a list'],
                ['resolver' => static fn (): array => ['roles' => ['admin' => 'admin']], 'message' => 'roles must be a list'],
                ['resolver' => static fn (): array => ['roles' => [1]], 'message' => 'roles must contain only strings'],
            ];

            foreach ($invalidResolvers as $index => $case) {
                $config->actorResolver = $case['resolver'];
                Services::resetSingle('auditLog');

                try {
                    service('auditLog')->record(
                        'create',
                        'audit_test_products',
                        'actor-invalid-' . $index,
                        [],
                        ['name' => 'invalid actor'],
                        [],
                        db_connect('tests'),
                    );
                    $this->fail('Invalid actor metadata must not be stored.');
                } catch (\RuntimeException $exception) {
                    $this->assertStringContainsString($case['message'], $exception->getMessage());
                }
            }
        } finally {
            $config->actorResolver = $this->originalAuditConfig['actorResolver'];
            Services::resetSingle('auditLog');
        }
    }

    public function testDashboardIsDisabledAndRequiresTheApplicationAuthorizationGate(): void
    {
        $config = config('AuditLog');
        $config->dashboardRoutePrefix = 'admin/security/audit';
        $routePrefix = $config->dashboardRoutePrefix;

        $this->withRoutes([
            ['GET', $routePrefix, 'DashboardController::index', ['namespace' => 'AuditLog\Dashboard\Controllers']],
            ['GET', $routePrefix . '/export/csv', 'DashboardController::exportCsv', ['namespace' => 'AuditLog\Dashboard\Controllers']],
            ['GET', $routePrefix . '/export/json', 'DashboardController::exportJson', ['namespace' => 'AuditLog\Dashboard\Controllers']],
            ['GET', $routePrefix . '/(:segment)', 'DashboardController::show/$1', ['namespace' => 'AuditLog\Dashboard\Controllers']],
        ]);

        $this->assertFalse($config->dashboardEnabled);
        $this->call('GET', $routePrefix)->assertStatus(404);

        $config->dashboardEnabled    = true;
        $config->dashboardAuthorizer = static fn (): bool => false;
        $this->call('GET', $routePrefix)->assertStatus(403);
        $this->call('GET', $routePrefix . '/export/csv')->assertStatus(403);
        $this->call('GET', $routePrefix . '/1')->assertStatus(403);

        $config->dashboardAuthorizer = static fn (): bool => true;
        $this->productModel()->insert(['name' => 'visible in dashboard']);
        $response = $this->call('GET', $routePrefix);

        $response->assertStatus(200);
        $response->assertSee('audit_test_products');
        $response->assertSee($routePrefix);
        $response->assertSee($routePrefix . '/export/csv');
        $this->assertStringContainsString('no-store', $response->response()->getHeaderLine('Cache-Control'));
        $this->call('GET', $routePrefix, ['page' => 1, 'per_page' => 5])->assertStatus(200);
        $this->call('GET', $routePrefix . '/not-an-id')->assertStatus(400);

        $entry = service('auditLog')->search(['table_name' => 'audit_test_products'])[0];
        $detail = $this->call('GET', $routePrefix . '/' . $entry['id']);
        $detail->assertStatus(200);
        $detail->assertSee('Adicionado');
        $detail->assertSee('visible in dashboard');
        $this->call('GET', $routePrefix . '/999999')->assertStatus(404);

        $model = $this->productModel();
        $id    = $model->insert(['name' => 'before-change']);
        $model->update($id, ['name' => 'after-change']);
        $updateEntry = service('auditLog')->search([
            'action'     => 'update',
            'table_name' => 'audit_test_products',
        ])[0];
        $updateDetail = $this->call('GET', $routePrefix . '/' . $updateEntry['id']);
        $updateDetail->assertSee('Alterado');
        $updateDetail->assertSee('before-change');
        $updateDetail->assertSee('after-change');

        $model->delete($id);
        $deleteEntry = service('auditLog')->search([
            'action'     => 'delete',
            'table_name' => 'audit_test_products',
        ])[0];
        $deleteDetail = $this->call('GET', $routePrefix . '/' . $deleteEntry['id']);
        $deleteDetail->assertSee('Removido');

        $this->productModel()->insert(['name' => '<b>unsafe markup</b>']);
        $escapedEntry = service('auditLog')->search(['table_name' => 'audit_test_products'])[0];
        $escapedDetail = $this->call('GET', $routePrefix . '/' . $escapedEntry['id']);
        $this->assertStringNotContainsString('<b>unsafe markup</b>', $escapedDetail->response()->getBody());
        $this->assertStringContainsString('&lt;b&gt;unsafe markup&lt;/b&gt;', $escapedDetail->response()->getBody());

        $invalidFilter = $this->call('GET', $routePrefix, ['from' => '2026-02-31']);
        $invalidFilter->assertStatus(400);
        $invalidFilter->assertSee('YYYY-MM-DD');
        $invalidPage = $this->call('GET', $routePrefix, ['page' => 0]);
        $invalidPage->assertStatus(400);
        $invalidPage->assertSee('positive integer');
        $invalidFilterShape = $this->call('GET', $routePrefix, ['action' => ['update']]);
        $invalidFilterShape->assertStatus(400);
        $invalidFilterShape->assertSee('single value');
    }

    public function testDashboardExportsFilteredRowsAsCsvAndJsonWithinConfiguredLimit(): void
    {
        $config = config('AuditLog');
        $config->dashboardEnabled = true;
        $config->dashboardAuthorizer = static fn (): bool => true;
        $config->dashboardRoutePrefix = 'admin/audit-export';
        $routePrefix = $config->dashboardRoutePrefix;
        $this->withRoutes([
            ['GET', $routePrefix . '/export/csv', 'DashboardController::exportCsv', ['namespace' => 'AuditLog\Dashboard\Controllers']],
            ['GET', $routePrefix . '/export/json', 'DashboardController::exportJson', ['namespace' => 'AuditLog\Dashboard\Controllers']],
        ]);

        $model = $this->productModel();
        $model->insert(['name' => '=HYPERLINK("https://example.test")']);
        $model->insert(['name' => 'ordinary']);
        $model->insert(['name' => 'third']);
        service('auditLog')->record(
            'create',
            'audit_test_products',
            '=HYPERLINK("https://example.test")',
            [],
            [],
            [],
            db_connect('tests'),
        );

        $filters = [
            'table_name' => 'audit_test_products',
            'page'       => 2,
            'per_page'   => 1,
        ];
        $jsonResponse = $this->call('GET', $routePrefix . '/export/json', $filters);
        $jsonResponse->assertStatus(200);
        $this->assertStringContainsString('application/json', $jsonResponse->response()->getHeaderLine('Content-Type'));
        $jsonRows = json_decode($jsonResponse->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(4, $jsonRows);
        $this->assertSame('audit_test_products', $jsonRows[0]['table_name']);

        $csvResponse = $this->call('GET', $routePrefix . '/export/csv', $filters);
        $csvResponse->assertStatus(200);
        $this->assertStringContainsString('text/csv', $csvResponse->response()->getHeaderLine('Content-Type'));
        $this->assertStringContainsString('attachment; filename="audit-log-', $csvResponse->response()->getHeaderLine('Content-Disposition'));
        $this->assertStringContainsString("'=HYPERLINK", $csvResponse->response()->getBody());
        $this->assertStringContainsString('no-store', $csvResponse->response()->getHeaderLine('Cache-Control'));

        $config->dashboardExportMaxRows = 2;
        $limitedResponse = $this->call('GET', $routePrefix . '/export/json', $filters);
        $limitedResponse->assertStatus(413);
        $limitedResponse->assertSee('Narrow the filters');

        $invalidFilter = $this->call('GET', $routePrefix . '/export/csv', ['from' => 'not-a-date']);
        $invalidFilter->assertStatus(400);
        $invalidFilter->assertSee('YYYY-MM-DD');
    }

    public function testDashboardCsvExportPaginatesAndFormatsBooleanCells(): void
    {
        $config = config('AuditLog');
        $config->dashboardEnabled = true;
        $config->dashboardAuthorizer = static fn (): bool => true;
        $config->dashboardRoutePrefix = 'admin/audit-export-pages';
        $config->dashboardExportMaxRows = 150;
        $routePrefix = $config->dashboardRoutePrefix;
        $this->withRoutes([
            ['GET', $routePrefix . '/export/csv', 'DashboardController::exportCsv', ['namespace' => 'AuditLog\Dashboard\Controllers']],
        ]);

        $row = [
            'id'          => 1,
            'action'      => 'create',
            'table_name'  => 'products',
            'record_id'   => '1',
            'actor_id'    => false,
            'access_level' => null,
            'roles'       => [],
            'old_values'  => [],
            'new_values'  => [],
            'context'     => [],
            'created_at'  => '2026-01-01 00:00:00',
            'reverted_at' => null,
            'reverted_by' => null,
        ];
        $secondRow = [...$row, 'id' => 101, 'record_id' => '101', 'context' => (object) ['source' => 'second-page']];
        $pages = [
            1 => ['items' => [$row], 'total' => 101, 'page' => 1, 'perPage' => 100, 'pages' => 2],
            2 => ['items' => [$secondRow], 'total' => 101, 'page' => 2, 'perPage' => 100, 'pages' => 2],
        ];
        $service = $this->getMockBuilder(AuditLogService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['searchPage'])
            ->getMock();
        $requestedPages = [];
        $service->expects($this->exactly(2))
            ->method('searchPage')
            ->willReturnCallback(function (array $filters, int $page, int $perPage) use (&$requestedPages, $pages): array {
                $this->assertSame([], $filters);
                $this->assertSame(100, $perPage);
                $requestedPages[] = $page;

                return $pages[$page];
            });
        Services::injectMock('auditLog', $service);

        try {
            $response = $this->call('GET', $routePrefix . '/export/csv');
            $response->assertStatus(200);
            $this->assertSame([1, 2], $requestedPages);
            $this->assertStringContainsString(',false,', $response->response()->getBody());
            $this->assertStringContainsString('second-page', $response->response()->getBody());
        } finally {
            Services::resetSingle('auditLog');
        }
    }

    public function testDashboardRejectsInvalidExportLimitsAndEmptyRoutePrefixes(): void
    {
        $config = config('AuditLog');
        $config->dashboardEnabled = true;
        $config->dashboardAuthorizer = static fn (): bool => true;
        $config->dashboardRoutePrefix = 'admin/audit-config-validation';
        $config->dashboardExportMaxRows = 0;
        $routePrefix = $config->dashboardRoutePrefix;
        $this->withRoutes([
            ['GET', $routePrefix, 'DashboardController::index', ['namespace' => 'AuditLog\Dashboard\Controllers']],
            ['GET', $routePrefix . '/export/json', 'DashboardController::exportJson', ['namespace' => 'AuditLog\Dashboard\Controllers']],
        ]);

        $service = $this->getMockBuilder(AuditLogService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['searchPage'])
            ->getMock();
        $service->expects($this->once())
            ->method('searchPage')
            ->willReturn([
                'items'   => [],
                'total'   => 0,
                'page'    => 1,
                'perPage' => 25,
                'pages'   => 1,
            ]);
        Services::injectMock('auditLog', $service);

        try {
            $this->call('GET', $routePrefix . '/export/json');
            $this->fail('A non-positive export limit must be rejected.');
        } catch (\LogicException $exception) {
            $this->assertSame('The dashboard export row limit must be positive.', $exception->getMessage());
        }

        $config->dashboardExportMaxRows = 150;
        $config->dashboardRoutePrefix = '';
        try {
            $this->call('GET', $routePrefix);
            $this->fail('An empty dashboard route prefix must be rejected.');
        } catch (\LogicException $exception) {
            $this->assertSame('The audit dashboard route prefix must not be empty.', $exception->getMessage());
        } finally {
            Services::resetSingle('auditLog');
        }
    }

    public function testDashboardCsvExportReportsStreamFailures(): void
    {
        $config = config('AuditLog');
        $config->dashboardEnabled = true;
        $config->dashboardAuthorizer = static fn (): bool => true;
        $config->dashboardRoutePrefix = 'admin/audit-export-io-failures';
        $config->dashboardExportMaxRows = 10;
        $routePrefix = $config->dashboardRoutePrefix;
        $this->withRoutes([
            ['GET', $routePrefix . '/export/csv', 'DashboardController::exportCsv', ['namespace' => 'AuditLog\Dashboard\Controllers']],
        ]);

        $service = $this->getMockBuilder(AuditLogService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['searchPage'])
            ->getMock();
        $service->expects($this->exactly(4))
            ->method('searchPage')
            ->willReturn([
                'items'   => [['id' => 1, 'action' => 'create']],
                'total'   => 1,
                'page'    => 1,
                'perPage' => 100,
                'pages'   => 1,
            ]);
        Services::injectMock('auditLog', $service);

        try {
            foreach ([
                ['operation' => 'fopen', 'message' => 'Unable to create the audit CSV export.'],
                ['operation' => 'header', 'message' => 'Unable to write the audit CSV header.'],
                ['operation' => 'row', 'message' => 'Unable to write an audit CSV row.'],
                ['operation' => 'read', 'message' => 'Unable to read the audit CSV export.'],
            ] as $case) {
                DashboardCsvIoFailures::$operation = $case['operation'];
                DashboardCsvIoFailures::$writeCalls = 0;

                try {
                    $this->call('GET', $routePrefix . '/export/csv');
                    $this->fail('CSV stream failures must be reported.');
                } catch (\RuntimeException $exception) {
                    $this->assertSame($case['message'], $exception->getMessage());
                }
            }
        } finally {
            DashboardCsvIoFailures::$operation = null;
            DashboardCsvIoFailures::$writeCalls = 0;
            Services::resetSingle('auditLog');
        }
    }

    private function productModel(): AuditModel
    {
        return new class extends AuditModel {
            protected $DBGroup = 'tests';
            protected $table = 'audit_test_products';
            protected $allowedFields = ['name', 'secret'];
            protected $returnType = 'array';
        };
    }
}
