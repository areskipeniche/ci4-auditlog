<?php

use AuditLog\AuditLogService;
use AuditLog\AuditModel;
use AuditLog\AuditableModel;
use AuditLog\Config\AuditLog as AuditLogConfig;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\ConnectionInterface;
use CodeIgniter\Model;
use CodeIgniter\Shield\Models\UserModel as ShieldUserModel;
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
        $this->assertSame(
            AuditedShieldUserModel::class,
            (new \ReflectionMethod(AuditedShieldUserModel::class, 'insert'))->getDeclaringClass()->getName(),
        );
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
