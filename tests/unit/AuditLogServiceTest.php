<?php

use AuditLog\AuditLogService;
use AuditLog\AuditModel;
use AuditLog\AuditableModel;
use AuditLog\AuditableModelInterface;
use AuditLog\Config\AuditLog as AuditLogConfig;
use AuditLog\Config\Registrar;
use AuditLog\Database\RowLock;
use AuditLog\Integrations\Shield\AuditableUser;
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

    public function testSettingsIntegrationExtendsTheOfficialDatabaseHandler(): void
    {
        $this->assertTrue(is_subclass_of(SettingsAuditDatabaseHandler::class, SettingsDatabaseHandler::class));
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

    private function auditModel(): AuditModel
    {
        return new class ($this->createMock(ConnectionInterface::class)) extends AuditModel {
            protected $table         = 'products';
            protected $allowedFields = ['name'];
        };
    }
}
