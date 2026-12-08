<?php

declare(strict_types=1);

namespace AuditLog\Config;

use CodeIgniter\Config\BaseConfig;
use Closure;

class AuditLog extends BaseConfig
{
    public const REQUEST_CONTEXT_FIELDS = ['ip_address', 'user_agent', 'request_id'];

    public const SHIELD_AUDIT_ACTIONS = [
        'login'             => 'shield.login',
        'logout'            => 'shield.logout',
        'failedLogin'       => 'shield.failed_login',
        'register'          => 'shield.register',
        'groupChanges'      => 'shield.group_changes',
        'permissionChanges' => 'shield.permission_changes',
    ];

    public string $tableName = 'audit_logs';

    /**
     * Database group used by search and retention cleanup when no connection is passed.
     */
    public ?string $searchDatabaseGroup = null;

    /**
     * Disable selected actions for specific tables.
     *
     * @var array<string, list<string>>
     */
    public array $disabledActionsByTable = [];

    /**
     * @var list<string>
     */
    public array $enabledActions = ['create', 'read', 'update', 'delete', 'revert'];

    /**
     * @var list<string>
     */
    public array $ignoredTables = ['audit_logs'];

    /**
     * @var list<string>
     */
    public array $excludedFields = [
        'password',
        'password_hash',
        'password_confirmation',
        'token',
        'access_token',
        'refresh_token',
        'secret',
        'secret_key',
        'authorization',
        'api_key',
        'client_secret',
        'private_key',
        'remember_token',
    ];

    /**
     * Additional sensitive fields to exclude for specific tables.
     *
     * @var array<string, list<string>>
     */
    public array $excludedFieldsByTable = [];

    /**
     * Optional top-level field allowlists for snapshots by table.
     *
     * @var array<string, list<string>>
     */
    public array $allowedFieldsByTable = [];

    /**
     * Number of days to retain audit entries. Zero disables cleanup.
     */
    public int $retentionDays = 0;

    /**
     * Request metadata fields to add to audit context. Empty by default for privacy.
     *
     * @var list<'ip_address'|'user_agent'|'request_id'>
     */
    public array $requestContextFields = [];

    /**
     * Whether package templates should override the CI4 model generators.
     */
    public bool $overrideModelGenerators = true;

    /**
     * Whether the optional read-only audit dashboard is enabled. Disabled by default.
     */
    public bool $dashboardEnabled = false;

    /**
     * Route prefix used for dashboard links; register matching routes in the application.
     */
    public string $dashboardRoutePrefix = 'admin/auditlog';

    /**
     * Application-defined authorization gate required by the dashboard.
     *
     * @var Closure(): bool|null
     */
    public ?Closure $dashboardAuthorizer = null;

    /**
     * Maximum rows returned by one dashboard export.
     */
    public int $dashboardExportMaxRows = 10000;

    /**
     * Return an array with optional `id`, `access_level`, and `roles` keys.
     *
     * @var Closure(): array{id?: int|string|null, access_level?: string|null, roles?: list<string>}|null
     */
    public ?Closure $actorResolver = null;

    /**
     * Shield events and user membership changes to audit.
     *
     * @var list<'login'|'logout'|'failedLogin'|'register'|'groupChanges'|'permissionChanges'>
     */
    public array $shieldAuditEvents = [];
}
