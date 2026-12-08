<?php

use AuditLog\AuditLogService;
use AuditLog\AuditModel;
use AuditLog\AuditableModel;
use AuditLog\AuditableModelInterface;
use AuditLog\Config\AuditLog as AuditLogConfig;
use AuditLog\Config\Registrar;
use AuditLog\Database\RowLock;
use AuditLog\Integrations\Shield\AuditableUser;
use AuditLog\Integrations\Shield\ShieldAuditLogger;
use AuditLog\Integrations\Shield\ShieldEventListener;
use AuditLog\Integrations\Settings\DatabaseHandler as SettingsAuditDatabaseHandler;
use CodeIgniter\Config\Services;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\BaseResult;
use CodeIgniter\Database\ConnectionInterface;
use CodeIgniter\Entity\Entity;
use CodeIgniter\Model;
use CodeIgniter\Shield\Models\UserModel as ShieldUserModel;
use CodeIgniter\Settings\Handlers\DatabaseHandler as SettingsDatabaseHandler;
use CodeIgniter\Settings\Config\Settings as SettingsConfig;
use CodeIgniter\Test\CIUnitTestCase;
use Tests\Support\Models\AuditedShieldUserModel;

/**
 * @internal
 */
final class AuditLogServiceTest extends CIUnitTestCase
{
    public function testAuditServiceIsAvailableThroughCodeIgniterServices(): void
    {
        $this->assertInstanceOf(AuditLogService::class, service('auditLog', false));
        $this->assertInstanceOf(AuditLogConfig::class, config('AuditLog'));
    }

    public function testMigrationIsVisibleToCodeIgniterNamespaceDiscovery(): void
    {
        $files = service('locator')->listNamespaceFiles('AuditLog', '/Database/Migrations/');

        $this->assertNotEmpty($files);
        $this->assertStringContainsString('CreateAuditLogs.php', $files[0]);
    }

    public function testEnabledActionsAndIgnoredTablesControlRecording(): void
    {
        $config                 = new AuditLogConfig();
        $config->enabledActions = ['read', 'export'];
        $config->ignoredTables  = ['audit_logs'];
        $config->tableName      = 'audit_entries';
        $service                = new AuditLogService($config);

        $this->assertTrue($service->shouldRecord('read', 'products'));
        $this->assertFalse($service->shouldRecord('create', 'products'));
        $this->assertFalse($service->shouldRecord('read', 'audit_logs'));
        $this->assertFalse($service->shouldRecord('read', 'audit_entries'));
    }

    public function testRecordSkipsActionsThatAreNotEnabled(): void
    {
        $service = new AuditLogService(new AuditLogConfig());

        $this->assertSame(
            0,
            $service->record('custom', 'products', null, [], [], [], $this->createMock(BaseConnection::class)),
        );
    }

    public function testRecordReportsAuditPersistenceFailures(): void
    {
        $config  = new AuditLogConfig();
        $service = new AuditLogService($config);
        $builder = $this->createMock(BaseBuilder::class);
        $builder->expects($this->once())
            ->method('insert')
            ->willReturn(false);
        $db = $this->createMock(BaseConnection::class);
        $db->expects($this->once())
            ->method('table')
            ->with($config->tableName)
            ->willReturn($builder);

        try {
            $service->record('create', 'products', 1, [], [], [], $db);
            $this->fail('A failed audit insert must be reported.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Unable to persist the audit entry.', $exception->getMessage());
        }
    }

    public function testCustomActionsRejectReservedAndMalformedNames(): void
    {
        $service = new AuditLogService(new AuditLogConfig());
        $db = $this->createMock(BaseConnection::class);

        foreach ([
            ['action' => 'create', 'message' => 'Use audit callbacks'],
            ['action' => 'invalid action', 'message' => 'Action names must be'],
        ] as $case) {
            try {
                $service->recordCustomAction($case['action'], 'products', null, [], [], $db);
                $this->fail('Invalid custom action names must be rejected.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertStringContainsString($case['message'], $exception->getMessage());
            }
        }
    }

    public function testActionsCanBeDisabledForIndividualTables(): void
    {
        $config                        = new AuditLogConfig();
        $config->disabledActionsByTable = ['users' => ['read']];
        $service                       = new AuditLogService($config);

        $this->assertFalse($service->shouldRecord('read', 'users'));
        $this->assertTrue($service->shouldRecord('update', 'users'));
        $this->assertTrue($service->shouldRecord('read', 'products'));
    }

    public function testShieldAuditEventsEnableOnlyTheirMappedActions(): void
    {
        $config  = new AuditLogConfig();
        $service = new AuditLogService($config);

        $this->assertFalse($service->shouldRecord('shield.login', 'users'));

        $config->shieldAuditEvents = ['login', 'groupChanges'];
        $service                  = new AuditLogService($config);

        $this->assertTrue($service->shouldRecord('shield.login', 'users'));
        $this->assertTrue($service->shouldRecord('shield.group_changes', 'users'));
        $this->assertFalse($service->shouldRecord('shield.logout', 'users'));
    }

    public function testUnsupportedShieldAuditEventsAreRejected(): void
    {
        $config                    = new AuditLogConfig();
        $config->shieldAuditEvents = ['unknown'];

        $this->expectException(\InvalidArgumentException::class);
        new AuditLogService($config);
    }

    public function testUnsupportedRequestContextFieldsAreRejected(): void
    {
        $config = new AuditLogConfig();
        $config->requestContextFields = ['authorization'];

        $this->expectException(\InvalidArgumentException::class);
        new AuditLogService($config);
    }

    public function testShieldAuditLoggerRejectsUnsupportedEventsAndSkipsDisabledOnes(): void
    {
        $db = $this->createMock(BaseConnection::class);

        try {
            ShieldAuditLogger::record('unsupported', null, db: $db);
            $this->fail('Unknown Shield events must not be recorded.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('Unsupported Shield audit event', $exception->getMessage());
        }

        $config = config('AuditLog');
        $previousShieldEvents = $config->shieldAuditEvents;
        $config->shieldAuditEvents = [];
        Services::resetSingle('auditLog');

        try {
            ShieldAuditLogger::record('login', 42, db: $db);
            $this->assertFalse(service('auditLog')->shouldRecord('shield.login', 'users'));
        } finally {
            $config->shieldAuditEvents = $previousShieldEvents;
            Services::resetSingle('auditLog');
        }
    }

    public function testShieldEventListenerValidatesEnabledEventPayloads(): void
    {
        $config = config('AuditLog');
        $previousShieldEvents = $config->shieldAuditEvents;

        try {
            $config->shieldAuditEvents = [];
            ShieldEventListener::failedLogin('ignored while disabled');
            ShieldEventListener::login(null);

            $config->shieldAuditEvents = ['failedLogin'];
            try {
                ShieldEventListener::failedLogin('malformed credentials');
                $this->fail('Enabled failed-login events must provide credentials as an array.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertStringContainsString('credentials as an array', $exception->getMessage());
            }

            $config->shieldAuditEvents = ['login'];
            try {
                ShieldEventListener::login(null);
                $this->fail('Enabled login events must provide a persisted user.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertStringContainsString('must provide a persisted user', $exception->getMessage());
            }

            $invalidUser = new class {
                public array $id = [];
            };
            try {
                ShieldEventListener::login($invalidUser);
                $this->fail('Shield event user IDs must be integers or strings.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertStringContainsString('user ID must be an integer or string', $exception->getMessage());
            }
        } finally {
            $config->shieldAuditEvents = $previousShieldEvents;
            Services::resetSingle('auditLog');
        }
    }

    public function testSearchAndFindByIdRejectInvalidBounds(): void
    {
        $service = new AuditLogService(new AuditLogConfig());

        foreach ([0, 501] as $limit) {
            try {
                $service->search([], $limit);
                $this->fail('Search limits outside 1-500 must be rejected.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertStringContainsString('between 1 and 500', $exception->getMessage());
            }
        }

        foreach ([0, -1] as $page) {
            try {
                $service->searchPage([], $page);
                $this->fail('Search pages must be positive.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertStringContainsString('positive integer', $exception->getMessage());
            }
        }

        try {
            $service->searchPage([], 1, 101);
            $this->fail('Search page sizes above 100 must be rejected.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('between 1 and 100', $exception->getMessage());
        }

        try {
            $service->findById(0);
            $this->fail('Audit entry IDs must be positive.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('must be positive', $exception->getMessage());
        }

        foreach ([
            ['filters' => ['unsupported' => 'filter'], 'message' => 'Unsupported audit search filter'],
            ['filters' => ['from' => ['not-a-date']], 'message' => 'from date must use YYYY-MM-DD'],
            [
                'filters' => ['from' => '2026-07-02', 'to' => '2026-07-01'],
                'message' => 'start date must not be after',
            ],
        ] as $case) {
            try {
                $service->search($case['filters']);
                $this->fail('Invalid audit search filters must be rejected.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertStringContainsString($case['message'], $exception->getMessage());
            }
        }
    }

    public function testModelGeneratorOverridesCanBeDisabled(): void
    {
        $config                         = config('AuditLog');
        $previous                       = $config->overrideModelGenerators;
        $config->overrideModelGenerators = false;

        try {
            $this->assertSame([], Registrar::Generators());
        } finally {
            $config->overrideModelGenerators = $previous;
        }
    }

    public function testPruningRequiresExplicitRetentionConfiguration(): void
    {
        $service = new AuditLogService(new AuditLogConfig());

        $this->expectException(\LogicException::class);
        $service->pruneExpired($this->createMock(BaseConnection::class));
    }

    public function testCountingExpiredEntriesRequiresExplicitRetentionConfiguration(): void
    {
        $service = new AuditLogService(new AuditLogConfig());

        $this->expectException(\LogicException::class);
        $service->countExpired($this->createMock(BaseConnection::class));
    }

    public function testPruningReportsDatabaseDeleteFailures(): void
    {
        $config = new AuditLogConfig();
        $config->retentionDays = 1;
        $service = new AuditLogService($config);

        $builder = $this->createMock(BaseBuilder::class);
        $builder->method('where')->willReturnSelf();
        $builder->method('delete')->willReturn(false);
        $db = $this->createMock(BaseConnection::class);
        $db->expects($this->once())
            ->method('table')
            ->with($config->tableName)
            ->willReturn($builder);

        try {
            $service->pruneExpired($db);
            $this->fail('A failed delete must not be reported as a successful prune.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Unable to remove expired audit entries.', $exception->getMessage());
        }
    }

    public function testSettingsIntegrationExtendsTheOfficialDatabaseHandler(): void
    {
        $this->assertTrue(is_subclass_of(SettingsAuditDatabaseHandler::class, SettingsDatabaseHandler::class));
    }

    public function testSettingsHandlerRejectsDeferredWrites(): void
    {
        $config = config(SettingsConfig::class);
        $originalDatabase = $config->database;
        $config->database = [...$originalDatabase, 'deferWrites' => true];

        try {
            new SettingsAuditDatabaseHandler();
            $this->fail('The audited Settings handler must reject deferred writes.');
        } catch (\LogicException $exception) {
            $this->assertStringContainsString('database.deferWrites to be disabled', $exception->getMessage());
        } finally {
            $config->database = $originalDatabase;
        }
    }

    public function testSettingsHandlerReportsTransactionFailuresAndRestoresCachedValues(): void
    {
        $handlerClass = new class extends SettingsAuditDatabaseHandler {
            public array $restoredValues = [];

            public function __construct()
            {
            }

            protected function setStored(string $class, string $property, $value, ?string $context): void
            {
                $this->restoredValues[] = [$class, $property, $value, $context];
                parent::setStored($class, $property, $value, $context);
            }
        };
        $createHandler = static function (BaseConnection $database) use ($handlerClass) {
            $handler = (new \ReflectionClass($handlerClass))->newInstanceWithoutConstructor();
            $databaseProperty = new \ReflectionProperty(SettingsAuditDatabaseHandler::class, 'auditDatabase');
            $databaseProperty->setValue($handler, $database);
            $tableProperty = new \ReflectionProperty(SettingsAuditDatabaseHandler::class, 'settingsTable');
            $tableProperty->setValue($handler, 'settings');

            return $handler;
        };
        $runAuditedWrite = new \ReflectionMethod(SettingsAuditDatabaseHandler::class, 'runAuditedWrite');

        $failedBeginDatabase = $this->createMock(BaseConnection::class);
        $failedBeginDatabase->expects($this->once())
            ->method('transBegin')
            ->willReturn(false);
        $handler = $createHandler($failedBeginDatabase);

        try {
            $runAuditedWrite->invoke($handler, static fn (): null => null, static fn (): array => []);
            $this->fail('A failed transaction start must stop the Settings write.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Unable to start the Settings audit transaction.', $exception->getMessage());
        }

        $failedRollbackDatabase = $this->createMock(BaseConnection::class);
        $failedRollbackDatabase->expects($this->once())
            ->method('transBegin')
            ->willReturn(true);
        $failedRollbackDatabase->expects($this->once())
            ->method('transRollback')
            ->willReturn(false);
        $handler = $createHandler($failedRollbackDatabase);

        try {
            $runAuditedWrite->invoke(
                $handler,
                static fn (): null => null,
                static function (): never {
                    throw new \LogicException('settings operation failed');
                },
            );
            $this->fail('A failed rollback must be reported.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Unable to roll back the Settings audit transaction.', $exception->getMessage());
            $this->assertInstanceOf(\LogicException::class, $exception->getPrevious());
        }

        $rollbackDatabase = $this->createMock(BaseConnection::class);
        $rollbackDatabase->expects($this->once())
            ->method('transBegin')
            ->willReturn(true);
        $rollbackDatabase->expects($this->once())
            ->method('transRollback')
            ->willReturn(true);
        $handler = $createHandler($rollbackDatabase);

        $event = [
            'action'     => 'settings.set',
            'old_values' => ['key' => 'feature', 'value' => false],
            'new_values' => ['key' => 'feature', 'value' => true],
            'context'    => ['class' => 'Tests\\Config\\Feature', 'context' => null],
            'cache'      => [
                'class'    => 'Tests\\Config\\Feature',
                'property' => 'feature',
                'context'  => null,
                'exists'   => true,
                'value'    => false,
            ],
        ];

        try {
            $runAuditedWrite->invoke(
                $handler,
                static function (): never {
                    throw new \LogicException('settings operation failed');
                },
                static fn (): array => [$event],
            );
            $this->fail('The failed Settings write must be rethrown after rollback.');
        } catch (\LogicException $exception) {
            $this->assertSame('settings operation failed', $exception->getMessage());
        }

        $this->assertSame([['Tests\\Config\\Feature', 'feature', false, null]], $handler->restoredValues);
    }

    public function testRowLockUsesEachSupportedDriversLockSyntax(): void
    {
        $queries = [
            'MySQLi'  => 'SELECT * FROM `records` WHERE `id` = 1 FOR UPDATE',
            'Postgre' => 'SELECT * FROM "records" WHERE "id" = 1 FOR UPDATE',
            'OCI8'    => 'SELECT * FROM "records" WHERE "id" = 1 FOR UPDATE',
            'SQLSRV'  => 'SELECT * FROM [records] WITH (UPDLOCK, ROWLOCK) WHERE [id] = 1',
            'SQLite3' => 'SELECT * FROM "records" WHERE "id" = 1',
        ];

        foreach ($queries as $driver => $expectedSql) {
            $db = $this->createMock(BaseConnection::class);
            $db->method('__get')->with('DBDriver')->willReturn($driver);

            $result = $this->createMock(BaseResult::class);
            $result->method('getRowArray')->willReturn(['id' => 1]);
            $db->expects($this->once())
                ->method('query')
                ->with($expectedSql)
                ->willReturn($result);

            $builder = $this->createMock(BaseBuilder::class);
            $builder->method('getCompiledSelect')->willReturn(
                str_replace([' FOR UPDATE', ' WITH (UPDLOCK, ROWLOCK)'], '', $expectedSql),
            );

            $this->assertSame(['id' => 1], RowLock::fetchOne($db, $builder), $driver);
        }
    }

    public function testRowLockRejectsUnsupportedDriversMalformedSqlServerQueriesAndFailedQueries(): void
    {
        $unsupportedDb = $this->createMock(BaseConnection::class);
        $unsupportedDb->method('__get')->with('DBDriver')->willReturn('Unsupported');
        $builder = $this->createMock(BaseBuilder::class);
        $builder->method('getCompiledSelect')->willReturn('SELECT * FROM records WHERE id = 1');

        try {
            RowLock::fetchOne($unsupportedDb, $builder);
            $this->fail('Unsupported database drivers must not perform audited writes.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('do not support row locking', $exception->getMessage());
        }

        $sqlServerDb = $this->createMock(BaseConnection::class);
        $sqlServerDb->method('__get')->with('DBDriver')->willReturn('SQLSRV');
        $malformedBuilder = $this->createMock(BaseBuilder::class);
        $malformedBuilder->method('getCompiledSelect')->willReturn('SELECT 1');

        try {
            RowLock::fetchOne($sqlServerDb, $malformedBuilder);
            $this->fail('A SQL Server query without a FROM clause cannot be row-locked.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(
                'Unable to add a SQL Server row lock to the audit query.',
                $exception->getMessage(),
            );
        }

        $failedQueryDb = $this->createMock(BaseConnection::class);
        $failedQueryDb->method('__get')->with('DBDriver')->willReturn('SQLite3');
        $failedQueryDb->expects($this->once())
            ->method('query')
            ->with('SELECT * FROM records WHERE id = 1')
            ->willReturn(false);

        try {
            RowLock::fetchOne($failedQueryDb, $builder);
            $this->fail('A failed database query must not be treated as a successful row lock.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Unable to lock the row for an audited operation.', $exception->getMessage());
        }
    }

    public function testCustomActionsMustBeExplicitlyEnabled(): void
    {
        $service = new AuditLogService(new AuditLogConfig());

        $this->expectException(\InvalidArgumentException::class);
        $service->recordCustomAction(
            'export',
            'products',
            null,
            [],
            [],
            $this->createMock(BaseConnection::class),
        );
    }

    public function testAuditedMassUpdatesAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->auditModel()->update(null, ['name' => 'changed']);
    }

    public function testAuditedDeletesRequireValidExplicitIds(): void
    {
        $model = $this->auditModel();

        foreach ([
            ['id' => null, 'message' => 'explicit record IDs'],
            ['id' => true, 'message' => 'integers or strings'],
            ['id' => 1.5, 'message' => 'integers or strings'],
        ] as $case) {
            try {
                $model->delete($case['id']);
                $this->fail('Audited deletes must reject missing or invalid record IDs.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertStringContainsString($case['message'], $exception->getMessage());
            }
        }

        try {
            $model->update(true, ['name' => 'invalid ID']);
            $this->fail('Audited updates must reject non-scalar record IDs.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('integers or strings', $exception->getMessage());
        }
    }

    public function testAuditedBatchUpdatesAndReplaceAreRejected(): void
    {
        $model = $this->auditModel();

        try {
            $model->updateBatch([['id' => 1, 'name' => 'changed']], 'id');
            $this->fail('Audited batch updates cannot capture safe before and after snapshots.');
        } catch (\LogicException $exception) {
            $this->assertStringContainsString('updateBatch()', $exception->getMessage());
        }

        try {
            $model->replace(['id' => 1, 'name' => 'changed']);
            $this->fail('Audited replace operations cannot capture safe before and after snapshots.');
        } catch (\LogicException $exception) {
            $this->assertStringContainsString('replace()', $exception->getMessage());
        }
    }

    public function testSoftDeleteDetectionRequiresConfiguredDeletedField(): void
    {
        $model = new class extends AuditModel {
            protected $table = 'products';
            protected $useSoftDeletes = true;
            protected $deletedField = 'deleted_at';
        };
        $regularModel = $this->auditModel();

        $this->assertTrue($model->auditIsSoftDeleted(['deleted_at' => '2026-01-01 00:00:00']));
        $this->assertFalse($model->auditIsSoftDeleted(['deleted_at' => null]));
        $this->assertFalse($regularModel->auditIsSoftDeleted(['deleted_at' => '2026-01-01 00:00:00']));
    }

    public function testAuditedBatchInsertsAreRejected(): void
    {
        $this->expectException(\LogicException::class);
        $this->auditModel()->insertBatch([['name' => 'one']]);
    }

    public function testAuditableTraitPreservesExistingCallbacks(): void
    {
        $model = new class ($this->createMock(ConnectionInterface::class)) extends Model {
            use AuditableModel;

            protected $table        = 'products';
            protected $afterInsert  = ['existingInsertCallback'];
            protected $afterUpdate  = ['existingUpdateCallback'];
            protected $afterFind    = ['existingFindCallback'];
            protected $afterDelete  = ['existingDeleteCallback'];

            protected function initialize(): void
            {
                parent::initialize();

                $this->afterInsert[] = 'initializedInsertCallback';
            }

            /**
             * @return array<string, list<string>>
             */
            public function callbacks(): array
            {
                return [
                    'afterFind'    => $this->afterFind,
                    'afterInsert'  => $this->afterInsert,
                    'beforeUpdate' => $this->beforeUpdate,
                    'afterUpdate'  => $this->afterUpdate,
                    'beforeDelete' => $this->beforeDelete,
                    'afterDelete'  => $this->afterDelete,
                ];
            }
        };

        $this->assertSame([
            'afterFind'    => ['existingFindCallback', 'auditRead'],
            'afterInsert'  => ['existingInsertCallback', 'initializedInsertCallback', 'auditCreate'],
            'beforeUpdate' => ['captureUpdate'],
            'afterUpdate'  => ['existingUpdateCallback', 'auditUpdate'],
            'beforeDelete' => ['captureDelete'],
            'afterDelete'  => ['existingDeleteCallback', 'auditDelete'],
        ], $model->callbacks());
    }

    public function testAuditableTraitComposesWithShieldUserModel(): void
    {
        $this->assertTrue(is_subclass_of(AuditedShieldUserModel::class, ShieldUserModel::class));
        $this->assertContains(AuditableModel::class, class_uses(AuditedShieldUserModel::class));
        $this->assertContains(AuditableModelInterface::class, class_implements(AuditedShieldUserModel::class));
        $this->assertContains(AuditableModelInterface::class, class_implements(AuditModel::class));
        $this->assertSame(
            AuditedShieldUserModel::class,
            (new \ReflectionMethod(AuditedShieldUserModel::class, 'insert'))->getDeclaringClass()->getName(),
        );
    }

    public function testTraitBasedModelsCanBePassedToRevert(): void
    {
        $parameter = (new \ReflectionMethod(AuditLogService::class, 'revert'))->getParameters()[1];

        $this->assertSame(AuditableModelInterface::class, $parameter->getType()->getName());
    }

    public function testRevertRequiresTheEnabledActionAndStartedTransaction(): void
    {
        $disabledConfig = new AuditLogConfig();
        $disabledConfig->enabledActions = array_values(array_filter(
            $disabledConfig->enabledActions,
            static fn (string $action): bool => $action !== 'revert',
        ));
        $disabledService = new AuditLogService($disabledConfig);
        $unusedModel = $this->createMock(AuditableModelInterface::class);

        try {
            $disabledService->revert(1, $unusedModel);
            $this->fail('Reversal must be disabled when the action is not enabled.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('The revert action is disabled.', $exception->getMessage());
        }

        $db = $this->createMock(BaseConnection::class);
        $db->expects($this->once())
            ->method('transBegin')
            ->willReturn(false);
        $model = $this->createMock(AuditableModelInterface::class);
        $model->expects($this->once())
            ->method('auditDatabase')
            ->willReturn($db);

        try {
            (new AuditLogService(new AuditLogConfig()))->revert(1, $model);
            $this->fail('Reversal must fail when its transaction cannot start.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Unable to start the audit reversal transaction.', $exception->getMessage());
        }
    }

    public function testRevertReportsDeletedRecordInsertFailures(): void
    {
        $config = new AuditLogConfig();
        $service = new AuditLogService($config);
        $auditRow = [
            'id'          => 9,
            'table_name'  => 'products',
            'reverted_at' => null,
            'action'      => 'delete',
            'record_id'   => '3',
            'old_values'  => '{"name":"before"}',
            'new_values'  => '[]',
        ];
        $auditResult = $this->createMock(BaseResult::class);
        $auditResult->method('getRowArray')->willReturn($auditRow);
        $currentResult = $this->createMock(BaseResult::class);
        $currentResult->method('getRowArray')->willReturn(null);

        $auditQuery = $this->createMock(BaseBuilder::class);
        $auditQuery->method('where')->willReturnSelf();
        $auditQuery->method('getCompiledSelect')->willReturn('SELECT audit row');
        $currentQuery = $this->createMock(BaseBuilder::class);
        $currentQuery->method('where')->willReturnSelf();
        $currentQuery->method('getCompiledSelect')->willReturn('SELECT current row');
        $insertQuery = $this->createMock(BaseBuilder::class);
        $insertQuery->expects($this->once())
            ->method('insert')
            ->with(['name' => 'before'])
            ->willReturn(false);

        $tableNames = [$config->tableName, 'products', 'products'];
        $builders = [$auditQuery, $currentQuery, $insertQuery];
        $tableIndex = 0;
        $db = $this->createMock(BaseConnection::class);
        $db->method('__get')
            ->with('DBDriver')
            ->willReturn('SQLite3');
        $db->expects($this->once())
            ->method('transBegin')
            ->willReturn(true);
        $db->expects($this->exactly(3))
            ->method('table')
            ->willReturnCallback(function (string $table) use (&$tableIndex, $tableNames, $builders): BaseBuilder {
                $this->assertSame($tableNames[$tableIndex], $table);

                return $builders[$tableIndex++];
            });
        $db->expects($this->exactly(2))
            ->method('query')
            ->willReturnOnConsecutiveCalls($auditResult, $currentResult);
        $db->expects($this->once())
            ->method('transRollback');

        $model = $this->createMock(AuditableModelInterface::class);
        $model->method('auditDatabase')->willReturn($db);
        $model->method('auditTableName')->willReturn('products');
        $model->method('auditPrimaryKey')->willReturn('id');

        try {
            $service->revert(9, $model);
            $this->fail('A failed insert must abort deleted-record restoration.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Unable to reinsert the deleted record.', $exception->getMessage());
        }
    }

    public function testAuditReadRecordsPrimaryKeyFromCodeIgniterEntity(): void
    {
        $service = $this->getMockBuilder(AuditLogService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['shouldRecord', 'record'])
            ->getMock();
        $service->expects($this->once())
            ->method('shouldRecord')
            ->with('read', 'products')
            ->willReturn(true);
        $service->expects($this->once())
            ->method('record')
            ->with(
                'read',
                'products',
                '42',
                [],
                [],
                ['method' => 'find', 'record_ids' => ['42']],
                $this->isInstanceOf(BaseConnection::class),
            )
            ->willReturn(1);
        Services::injectMock('auditLog', $service);

        $model = new class ($this->createMock(BaseConnection::class)) extends Model {
            use AuditableModel;

            protected $table = 'products';

            /**
             * @param array<string, mixed> $event
             *
             * @return array<string, mixed>
             */
            public function triggerAuditRead(array $event): array
            {
                return $this->auditRead($event);
            }
        };

        $event = ['data' => new Entity(['id' => 42]), 'method' => 'find'];

        $this->assertSame($event, $model->triggerAuditRead($event));
    }

    public function testReadAndCreateCallbacksHandleObjectRowsAndMissingIds(): void
    {
        $db = $this->createMock(BaseConnection::class);
        $service = $this->getMockBuilder(AuditLogService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['shouldRecord', 'record'])
            ->getMock();
        $service->expects($this->exactly(2))
            ->method('shouldRecord')
            ->willReturnMap([
                ['read', 'products', true],
                ['create', 'products', true],
            ]);
        $recordCalls = [];
        $service->expects($this->exactly(2))
            ->method('record')
            ->willReturnCallback(static function (...$arguments) use (&$recordCalls): int {
                $recordCalls[] = $arguments;

                return 1;
            });
        Services::injectMock('auditLog', $service);
        $model = $this->auditableCallbackModel($db);

        $readEvent = [
            'data' => [
                (object) ['id' => 7],
                'not a row',
                ['name' => 'without primary key'],
                new Entity(['id' => 8]),
            ],
        ];
        $this->assertSame($readEvent, $model->triggerAuditRead($readEvent));
        $createEvent = ['result' => true, 'id' => null, 'data' => ['name' => 'fallback']];
        $this->assertSame($createEvent, $model->triggerAuditCreate($createEvent));

        $this->assertSame([
            ['read', 'products', null, [], [], ['method' => 'unknown', 'record_ids' => ['7', '8']], $db],
            ['create', 'products', null, [], ['name' => 'fallback'], [], $db],
        ], $recordCalls);
        Services::resetSingle('auditLog');
    }

    public function testUpdateAndDeleteCallbacksHandleDisabledAndMissingIds(): void
    {
        $model = $this->auditableCallbackModel($this->createMock(BaseConnection::class));
        $event = ['id' => null];

        $disabledService = $this->getMockBuilder(AuditLogService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['shouldRecord'])
            ->getMock();
        $disabledService->expects($this->exactly(2))
            ->method('shouldRecord')
            ->willReturn(false);
        Services::injectMock('auditLog', $disabledService);
        $this->assertSame($event, $model->triggerCaptureUpdate($event));
        $this->assertSame($event, $model->triggerCaptureDelete($event));

        $notRequiredService = $this->getMockBuilder(AuditLogService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['shouldRecord'])
            ->getMock();
        $notRequiredService->expects($this->exactly(4))
            ->method('shouldRecord')
            ->willReturnOnConsecutiveCalls(true, false, true, false);
        Services::injectMock('auditLog', $notRequiredService);
        $this->assertSame($event, $model->triggerCaptureUpdate($event));
        $this->assertSame($event, $model->triggerCaptureDelete($event));

        $requiredService = $this->getMockBuilder(AuditLogService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['shouldRecord'])
            ->getMock();
        $requiredService->expects($this->exactly(4))
            ->method('shouldRecord')
            ->willReturn(true);
        Services::injectMock('auditLog', $requiredService);

        foreach ([
            fn () => $model->triggerCaptureUpdate($event),
            fn () => $model->triggerCaptureDelete($event),
        ] as $callback) {
            try {
                $callback();
                $this->fail('Audited update and delete callbacks require explicit IDs.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertStringContainsString('explicit record IDs', $exception->getMessage());
            }
        }

        Services::resetSingle('auditLog');
    }

    public function testWriteTransactionHandlesDisabledOperationsAndFailures(): void
    {
        $execute = function (bool $shouldRecord, BaseConnection $db, callable $operation): mixed {
            $service = $this->getMockBuilder(AuditLogService::class)
                ->disableOriginalConstructor()
                ->onlyMethods(['shouldRecord'])
                ->getMock();
            $service->expects($this->once())
                ->method('shouldRecord')
                ->with('create', 'products')
                ->willReturn($shouldRecord);
            Services::injectMock('auditLog', $service);

            $model = new class ($db) extends AuditModel {
                protected $table = 'products';
            };

            return (new \ReflectionMethod($model, 'runWriteTransaction'))
                ->invoke($model, 'create', $operation);
        };

        $unusedDb = $this->createMock(BaseConnection::class);
        $unusedDb->expects($this->never())->method('transBegin');
        $this->assertSame(7, $execute(false, $unusedDb, static fn (): int => 7));

        $failedBeginDb = $this->createMock(BaseConnection::class);
        $failedBeginDb->expects($this->once())->method('transBegin')->willReturn(false);
        try {
            $execute(true, $failedBeginDb, static fn (): bool => true);
            $this->fail('A failed transaction start must stop the write.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Unable to start the audit transaction.', $exception->getMessage());
        }

        $failedOperationDb = $this->createMock(BaseConnection::class);
        $failedOperationDb->expects($this->once())->method('transBegin')->willReturn(true);
        $failedOperationDb->expects($this->once())->method('transRollback');
        $this->assertFalse($execute(true, $failedOperationDb, static fn (): bool => false));

        $failedStatusDb = $this->createMock(BaseConnection::class);
        $failedStatusDb->expects($this->once())->method('transBegin')->willReturn(true);
        $failedStatusDb->expects($this->once())->method('transStatus')->willReturn(false);
        $failedStatusDb->expects($this->atLeastOnce())->method('transRollback');
        try {
            $execute(true, $failedStatusDb, static fn (): bool => true);
            $this->fail('A failed transaction status must abort the write.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('The operation could not be committed with its audit entry.', $exception->getMessage());
        }

        $failedCommitDb = $this->createMock(BaseConnection::class);
        $failedCommitDb->expects($this->once())->method('transBegin')->willReturn(true);
        $failedCommitDb->expects($this->once())->method('transStatus')->willReturn(true);
        $failedCommitDb->expects($this->once())->method('transCommit')->willReturn(false);
        $failedCommitDb->expects($this->once())->method('transRollback');
        try {
            $execute(true, $failedCommitDb, static fn (): bool => true);
            $this->fail('A failed transaction commit must be reported.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('The operation and its audit entry could not be committed.', $exception->getMessage());
        }

        $exceptionDb = $this->createMock(BaseConnection::class);
        $exceptionDb->expects($this->once())->method('transBegin')->willReturn(true);
        $exceptionDb->expects($this->once())->method('transRollback');
        try {
            $execute(true, $exceptionDb, static function (): never {
                throw new \LogicException('operation failure');
            });
            $this->fail('Operation errors must roll back and be rethrown.');
        } catch (\LogicException $exception) {
            $this->assertSame('operation failure', $exception->getMessage());
        } finally {
            Services::resetSingle('auditLog');
        }
    }

    public function testShieldModelGeneratorUsesAuditableTemplate(): void
    {
        $this->assertSame(
            'AuditLog\Commands\Generators\Views\shield-user-model.tpl.php',
            config('Generators')->views['shield:model'],
        );

        $template = view(config('Generators')->views['shield:model'], [], ['debug' => false]);
        $source   = str_replace(
            ['<@php', '{namespace}', '{class}'],
            ['<?php', 'Tests\Support\Models', 'GeneratedShieldUserModel'],
            $template,
        );

        token_get_all($source, TOKEN_PARSE);
        $this->assertStringContainsString('use AuditLog\AuditableModel;', $source);
        $this->assertStringContainsString('implements AuditableModelInterface', $source);
        $this->assertStringContainsString('use AuditLog\Integrations\Shield\AuditableUser;', $source);
        $this->assertStringContainsString('protected $returnType = AuditableUser::class;', $source);
    }

    public function testDefaultModelGeneratorUsesAuditModelAndKeepsOptions(): void
    {
        $templateName = config('Generators')->views['make:model'];
        $this->assertSame('AuditLog\Commands\Generators\Views\model.tpl.php', $templateName);

        $template = view($templateName, ['dbGroup' => 'reporting'], ['debug' => false]);
        $source   = str_replace(
            ['<@php', '{namespace}', '{class}', '{dbGroup}', '{table}', '{return}'],
            ['<?php', 'Tests\Support\Models', 'GeneratedProductModel', 'reporting', 'products', "'array'"],
            $template,
        );

        token_get_all($source, TOKEN_PARSE);
        $this->assertStringContainsString('class GeneratedProductModel extends AuditModel', $source);
        $this->assertStringContainsString("protected \$DBGroup          = 'reporting';", $source);
        $this->assertStringContainsString("protected \$table            = 'products';", $source);
        $this->assertStringContainsString("protected \$returnType       = 'array';", $source);
    }

    private function auditableCallbackModel(BaseConnection $db): AuditModel
    {
        return new class ($db) extends AuditModel {
            protected $table = 'products';
            protected $allowedFields = ['name'];

            /**
             * @param array<string, mixed> $event
             *
             * @return array<string, mixed>
             */
            public function triggerAuditRead(array $event): array
            {
                return $this->auditRead($event);
            }

            /**
             * @param array<string, mixed> $event
             *
             * @return array<string, mixed>
             */
            public function triggerAuditCreate(array $event): array
            {
                return $this->auditCreate($event);
            }

            /**
             * @param array<string, mixed> $event
             *
             * @return array<string, mixed>
             */
            public function triggerCaptureUpdate(array $event): array
            {
                return $this->captureUpdate($event);
            }

            /**
             * @param array<string, mixed> $event
             *
             * @return array<string, mixed>
             */
            public function triggerCaptureDelete(array $event): array
            {
                return $this->captureDelete($event);
            }
        };
    }

    private function auditModel(): AuditModel
    {
        return new class ($this->createMock(ConnectionInterface::class)) extends AuditModel {
            protected $table         = 'products';
            protected $allowedFields = ['name'];
        };
    }
}
