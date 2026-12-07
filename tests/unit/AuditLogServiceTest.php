<?php

use AuditLog\AuditLogService;
use AuditLog\AuditModel;
use AuditLog\Config\AuditLog as AuditLogConfig;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\ConnectionInterface;
use CodeIgniter\Test\CIUnitTestCase;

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

    private function auditModel(): AuditModel
    {
        return new class ($this->createMock(ConnectionInterface::class)) extends AuditModel {
            protected $table         = 'products';
            protected $allowedFields = ['name'];
        };
    }
}
