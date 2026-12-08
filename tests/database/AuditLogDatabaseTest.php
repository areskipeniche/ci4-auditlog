<?php

use AuditLog\AuditModel;
use AuditLog\Integrations\Shield\AuditableUser;
use AuditLog\Integrations\Settings\DatabaseHandler as SettingsAuditDatabaseHandler;
use CodeIgniter\Database\Config as Database;
use CodeIgniter\Config\Factories;
use CodeIgniter\Config\Services;
use CodeIgniter\Events\Events;
use CodeIgniter\Shield\Entities\User as ShieldUser;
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
            'enabledActions' => $auditConfig->enabledActions,
            'shieldAuditEvents' => $auditConfig->shieldAuditEvents,
            'dashboardEnabled' => $auditConfig->dashboardEnabled,
            'dashboardRoutePrefix' => $auditConfig->dashboardRoutePrefix,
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
        $auditConfig = config('AuditLog');
        $auditConfig->searchDatabaseGroup = $this->originalAuditConfig['searchDatabaseGroup'];
        $auditConfig->disabledActionsByTable = $this->originalAuditConfig['disabledActionsByTable'];
        $auditConfig->allowedFieldsByTable = $this->originalAuditConfig['allowedFieldsByTable'];
        $auditConfig->retentionDays = $this->originalAuditConfig['retentionDays'];
        $auditConfig->enabledActions = $this->originalAuditConfig['enabledActions'];
        $auditConfig->shieldAuditEvents = $this->originalAuditConfig['shieldAuditEvents'];
        $auditConfig->dashboardEnabled = $this->originalAuditConfig['dashboardEnabled'];
        $auditConfig->dashboardRoutePrefix = $this->originalAuditConfig['dashboardRoutePrefix'];
        $auditConfig->dashboardAuthorizer = $this->originalAuditConfig['dashboardAuthorizer'];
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
                "CREATE TRIGGER %s BEFORE INSERT ON %s WHEN NEW.action = 'shield.group_changes' BEGIN SELECT RAISE(ABORT, 'forced audit failure'); END",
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
        $config = config('AuditLog');
        $config->dashboardRoutePrefix = 'admin/security/audit';
        $routePrefix = $config->dashboardRoutePrefix;

        $this->withRoutes([
            ['GET', $routePrefix, 'DashboardController::index', ['namespace' => 'AuditLog\Dashboard\Controllers']],
            ['GET', $routePrefix . '/(:num)', 'DashboardController::show/$1', ['namespace' => 'AuditLog\Dashboard\Controllers']],
        ]);

        $this->assertFalse($config->dashboardEnabled);
        $this->call('GET', $routePrefix)->assertStatus(404);

        $config->dashboardEnabled    = true;
        $config->dashboardAuthorizer = static fn (): bool => false;
        $this->call('GET', $routePrefix)->assertStatus(403);

        $config->dashboardAuthorizer = static fn (): bool => true;
        $this->productModel()->insert(['name' => 'visible in dashboard']);
        $response = $this->call('GET', $routePrefix);

        $response->assertStatus(200);
        $response->assertSee('audit_test_products');
        $response->assertSee($routePrefix);
        $this->assertStringContainsString('no-store', $response->response()->getHeaderLine('Cache-Control'));

        $entry = service('auditLog')->search(['table_name' => 'audit_test_products'])[0];
        $detail = $this->call('GET', $routePrefix . '/' . $entry['id']);
        $detail->assertStatus(200);
        $detail->assertSee('Adicionado');
        $detail->assertSee('visible in dashboard');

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
