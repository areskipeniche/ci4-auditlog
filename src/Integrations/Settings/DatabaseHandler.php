<?php

declare(strict_types=1);

namespace AuditLog\Integrations\Settings;

use AuditLog\AuditLogService;
use AuditLog\Database\RowLock;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Settings\Handlers\DatabaseHandler as SettingsDatabaseHandler;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * Audits writes made by CodeIgniter Settings' database handler.
 */
class DatabaseHandler extends SettingsDatabaseHandler
{
    private readonly AuditLogService $auditLog;

    private readonly BaseConnection $auditDatabase;

    private readonly string $settingsTable;

    public function __construct()
    {
        $settings = config('Settings');
        if ($settings->database['deferWrites'] ?? false) {
            throw new LogicException('The AuditLog Settings handler requires database.deferWrites to be disabled.');
        }

        parent::__construct();

        $this->auditLog      = service('auditLog');
        $this->auditDatabase = db_connect($settings->database['group'] ?? null);
        $this->settingsTable = $settings->database['table'];
    }

    public function set(string $class, string $property, $value = null, ?string $context = null): void
    {
        $this->runAuditedWrite(
            fn () => parent::set($class, $property, $value, $context),
            function () use ($class, $property, $value, $context): array {
                $snapshot = $this->storedSetting($class, $property, $context);

                return [[
                    'action'     => 'settings.set',
                    'old_values' => ['key' => $property, 'value' => $snapshot['value']],
                    'new_values' => ['key' => $property, 'value' => $value],
                    'context'    => ['class' => $class, 'context' => $context],
                    'cache'      => ['class' => $class, 'property' => $property, 'context' => $context] + $snapshot,
                ]];
            },
        );
    }

    /**
     * @param list<array{class: string, property: string, value: mixed}> $settings
     */
    public function setMany(array $settings, ?string $context = null): void
    {
        if ($settings === []) {
            return;
        }

        $prepared = [];
        foreach ($settings as $setting) {
            $prepared[$setting['class'] . '::' . $setting['property']] = $setting;
        }
        $settings = array_values($prepared);

        $this->runAuditedWrite(
            fn () => parent::setMany($settings, $context),
            function () use ($settings, $context): array {
                $events = [];
                foreach ($settings as $setting) {
                    $snapshot = $this->storedSetting($setting['class'], $setting['property'], $context);
                    $events[] = [
                        'action'     => 'settings.set',
                        'old_values' => [
                            'key'   => $setting['property'],
                            'value' => $snapshot['value'],
                        ],
                        'new_values' => ['key' => $setting['property'], 'value' => $setting['value']],
                        'context'    => ['class' => $setting['class'], 'context' => $context],
                        'cache'      => [
                            'class'    => $setting['class'],
                            'property' => $setting['property'],
                            'context'  => $context,
                        ] + $snapshot,
                    ];
                }

                return $events;
            },
        );
    }

    public function forget(string $class, string $property, ?string $context = null): void
    {
        $this->runAuditedWrite(
            fn () => parent::forget($class, $property, $context),
            function () use ($class, $property, $context): array {
                $snapshot = $this->storedSetting($class, $property, $context);

                return [[
                    'action'     => 'settings.forget',
                    'old_values' => ['key' => $property, 'value' => $snapshot['value']],
                    'new_values' => [],
                    'context'    => ['class' => $class, 'context' => $context],
                    'cache'      => ['class' => $class, 'property' => $property, 'context' => $context] + $snapshot,
                ]];
            },
        );
    }

    /**
     * @param list<array{class: string, property: string}> $settings
     */
    public function forgetMany(array $settings, ?string $context = null): void
    {
        if ($settings === []) {
            return;
        }

        $prepared = [];
        foreach ($settings as $setting) {
            $prepared[$setting['class'] . '::' . $setting['property']] = $setting;
        }
        $settings = array_values($prepared);

        $this->runAuditedWrite(
            fn () => parent::forgetMany($settings, $context),
            function () use ($settings, $context): array {
                $events = [];
                foreach ($settings as $setting) {
                    $snapshot = $this->storedSetting($setting['class'], $setting['property'], $context);
                    $events[] = [
                        'action'     => 'settings.forget',
                        'old_values' => [
                            'key'   => $setting['property'],
                            'value' => $snapshot['value'],
                        ],
                        'new_values' => [],
                        'context'    => ['class' => $setting['class'], 'context' => $context],
                        'cache'      => [
                            'class'    => $setting['class'],
                            'property' => $setting['property'],
                            'context'  => $context,
                        ] + $snapshot,
                    ];
                }

                return $events;
            },
        );
    }

    public function flush(): void
    {
        throw new LogicException('Settings flush is not supported by the audited database handler; use forgetMany() instead.');
    }

    /**
     * @return array{exists: bool, value: mixed}
     */
    private function storedSetting(string $class, string $property, ?string $context): array
    {
        $row = RowLock::fetchOne(
            $this->auditDatabase,
            $this->auditDatabase->table($this->settingsTable)
                ->select('value, type')
                ->where('class', $class)
                ->where('key', $property)
                ->where('context', $context),
        );

        return [
            'exists' => $row !== null,
            'value'  => $row === null ? null : $this->parseValue($row['value'], $row['type']),
        ];
    }

    /**
     * @param callable(): list<array{action: string, old_values: array<string, mixed>, new_values: array<string, mixed>, context: array<string, mixed>, cache: array{class: string, property: string, context: string|null, exists: bool, value: mixed}}> $prepareEvents
     */
    private function runAuditedWrite(callable $operation, callable $prepareEvents): void
    {
        if (! $this->auditDatabase->transBegin()) {
            throw new RuntimeException('Unable to start the Settings audit transaction.');
        }

        $events = [];

        try {
            $events = $prepareEvents();
            $operation();

            foreach ($events as $event) {
                $this->auditLog->recordCustomAction(
                    $event['action'],
                    $this->settingsTable,
                    null,
                    $event['new_values'],
                    $event['context'],
                    $this->auditDatabase,
                    $event['old_values'],
                );
            }

            if (! $this->auditDatabase->transStatus() || ! $this->auditDatabase->transCommit()) {
                throw new RuntimeException('The Settings change and its audit entries could not be committed.');
            }
        } catch (Throwable $exception) {
            if (! $this->auditDatabase->transRollback()) {
                throw new RuntimeException('Unable to roll back the Settings audit transaction.', 0, $exception);
            }

            foreach ($events as $event) {
                $cache = $event['cache'];
                if ($cache['exists']) {
                    $this->setStored($cache['class'], $cache['property'], $cache['value'], $cache['context']);
                } else {
                    $this->forgetStored($cache['class'], $cache['property'], $cache['context']);
                }
            }

            throw $exception;
        }
    }
}
