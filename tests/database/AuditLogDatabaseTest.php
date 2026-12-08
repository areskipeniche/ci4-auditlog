<?php

use AuditLog\AuditModel;
use AuditLog\Config\AuditLog as AuditLogConfig;
use AuditLog\Integrations\Settings\DatabaseHandler as SettingsAuditDatabaseHandler;
use CodeIgniter\Database\Config as Database;
use CodeIgniter\Config\Services;
use CodeIgniter\Settings\Config\Settings as SettingsConfig;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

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

    protected function setUp(): void
    {
        parent::setUp();

        $auditConfig = config(AuditLogConfig::class);
        $this->originalAuditConfig = [
            'searchDatabaseGroup' => $auditConfig->searchDatabaseGroup,
            'disabledActionsByTable' => $auditConfig->disabledActionsByTable,
            'allowedFieldsByTable' => $auditConfig->allowedFieldsByTable,
            'retentionDays' => $auditConfig->retentionDays,
            'enabledActions' => $auditConfig->enabledActions,
            'dashboardEnabled' => $auditConfig->dashboardEnabled,
            'dashboardAuthorizer' => $auditConfig->dashboardAuthorizer,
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
        $auditConfig = config(AuditLogConfig::class);
        $auditConfig->searchDatabaseGroup = $this->originalAuditConfig['searchDatabaseGroup'];
        $auditConfig->disabledActionsByTable = $this->originalAuditConfig['disabledActionsByTable'];
        $auditConfig->allowedFieldsByTable = $this->originalAuditConfig['allowedFieldsByTable'];
        $auditConfig->retentionDays = $this->originalAuditConfig['retentionDays'];
        $auditConfig->enabledActions = $this->originalAuditConfig['enabledActions'];
        $auditConfig->dashboardEnabled = $this->originalAuditConfig['dashboardEnabled'];
        $auditConfig->dashboardAuthorizer = $this->originalAuditConfig['dashboardAuthorizer'];
        Services::resetSingle('auditLog');

        if ($this->originalSettingsDatabaseConfig !== null) {
            config(SettingsConfig::class)->database = $this->originalSettingsDatabaseConfig;
        }

        $forge = Database::forge('tests');
        $forge->dropTable('audit_test_products', true);
        $forge->dropTable('audit_test_settings', true);

        parent::tearDown();
    }

    public function testAuditSnapshotsSearchFieldPoliciesAndReversalUseModelDatabase(): void
    {
        $config = config(AuditLogConfig::class);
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

    public function testPerTableReadControlsAndRetentionCleanup(): void
    {
        $config = config(AuditLogConfig::class);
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

        $this->assertSame(1, service('auditLog')->pruneExpired());
        $this->assertSame([], service('auditLog')->search(['action' => 'create']));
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

        $config = config(AuditLogConfig::class);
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

    public function testDashboardIsDisabledAndRequiresTheApplicationAuthorizationGate(): void
    {
        $this->withRoutes([
            ['GET', 'admin/auditlog', 'DashboardController::index', ['namespace' => 'AuditLog\Dashboard\Controllers']],
            ['GET', 'admin/auditlog/(:num)', 'DashboardController::show/$1', ['namespace' => 'AuditLog\Dashboard\Controllers']],
        ]);
        $config = config(AuditLogConfig::class);

        $this->assertFalse($config->dashboardEnabled);
        $this->call('GET', 'admin/auditlog')->assertStatus(404);

        $config->dashboardEnabled    = true;
        $config->dashboardAuthorizer = static fn (): bool => false;
        $this->call('GET', 'admin/auditlog')->assertStatus(403);

        $config->dashboardAuthorizer = static fn (): bool => true;
        $this->productModel()->insert(['name' => 'visible in dashboard']);
        $response = $this->call('GET', 'admin/auditlog');

        $response->assertStatus(200);
        $response->assertSee('audit_test_products');
        $this->assertStringContainsString('no-store', $response->response()->getHeaderLine('Cache-Control'));

        $entry = service('auditLog')->search(['table_name' => 'audit_test_products'])[0];
        $detail = $this->call('GET', 'admin/auditlog/' . $entry['id']);
        $detail->assertStatus(200);
        $detail->assertSee('visible in dashboard');

        $this->productModel()->insert(['name' => '<b>unsafe markup</b>']);
        $escapedEntry = service('auditLog')->search(['table_name' => 'audit_test_products'])[0];
        $escapedDetail = $this->call('GET', 'admin/auditlog/' . $escapedEntry['id']);
        $this->assertStringNotContainsString('<b>unsafe markup</b>', $escapedDetail->response()->getBody());
        $this->assertStringContainsString('&lt;b&gt;unsafe markup&lt;/b&gt;', $escapedDetail->response()->getBody());

        $invalidFilter = $this->call('GET', 'admin/auditlog', ['from' => '2026-02-31']);
        $invalidFilter->assertStatus(400);
        $invalidFilter->assertSee('YYYY-MM-DD');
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
