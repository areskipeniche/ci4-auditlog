<?php

declare(strict_types=1);

namespace AuditLog\Dashboard\Controllers;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use InvalidArgumentException;
use LengthException;
use LogicException;
use RuntimeException;

class DashboardController extends Controller
{
    private const FILTERS = ['action', 'table_name', 'record_id', 'actor_id', 'access_level', 'from', 'to'];

    private const EXPORT_FIELDS = [
        'id',
        'action',
        'table_name',
        'record_id',
        'actor_id',
        'access_level',
        'roles',
        'old_values',
        'new_values',
        'context',
        'created_at',
        'reverted_at',
        'reverted_by',
    ];

    public function index(): ResponseInterface
    {
        if ($denied = $this->authorize()) {
            return $denied;
        }

        $filters = [];

        try {
            $filters = $this->requestFilters();
            $page    = $this->positiveIntegerQuery('page', 1);
            $perPage = $this->positiveIntegerQuery('per_page', 25);
            $results = service('auditLog')->searchPage($filters, $page, $perPage);

            return $this->renderIndex($results, $filters, $perPage);
        } catch (InvalidArgumentException $exception) {
            return $this->renderIndex([
                'items'   => [],
                'total'   => 0,
                'page'    => 1,
                'perPage' => 25,
                'pages'   => 1,
            ], $filters, 25, $exception->getMessage(), 400);
        }
    }

    public function show(string $id): ResponseInterface
    {
        if ($denied = $this->authorize()) {
            return $denied;
        }

        $auditId = filter_var($id, FILTER_VALIDATE_INT);
        if ($auditId === false || $auditId < 1) {
            return $this->htmlResponse('Invalid audit entry ID.', 400);
        }

        $entry = service('auditLog')->findById($auditId);
        if ($entry === null) {
            return $this->htmlResponse('Audit entry not found.', 404);
        }

        $content = view('AuditLog\Dashboard\Views\show', [
            'entry'   => $entry,
            'changes' => $this->diffValues($entry['old_values'] ?? [], $entry['new_values'] ?? []),
            'baseUrl' => $this->dashboardBaseUrl(),
        ]);

        return $this->htmlResponse(view('AuditLog\Dashboard\Views\layout', [
            'title'   => 'Audit entry #' . $auditId,
            'content' => $content,
        ]));
    }

    public function exportCsv(): ResponseInterface
    {
        return $this->export('csv');
    }

    public function exportJson(): ResponseInterface
    {
        return $this->export('json');
    }

    private function export(string $format): ResponseInterface
    {
        if ($denied = $this->authorize()) {
            return $denied;
        }

        try {
            $filters  = $this->requestFilters();
            $rows     = $this->exportRows($filters);
            $filename = 'audit-log-' . date('Ymd-His') . '.' . $format;
            $content  = $format === 'csv'
                ? $this->encodeCsv($rows)
                : json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

            return $this->response
                ->setStatusCode(200)
                ->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
                ->setContentType($format === 'csv' ? 'text/csv' : 'application/json')
                ->setHeader('Cache-Control', 'no-store')
                ->setBody($content);
        } catch (LengthException $exception) {
            return $this->htmlResponse($exception->getMessage(), 413);
        } catch (InvalidArgumentException $exception) {
            return $this->htmlResponse($exception->getMessage(), 400);
        }
    }

    /**
     * @param array<string, string> $filters
     *
     * @return list<array<string, mixed>>
     */
    private function exportRows(array $filters): array
    {
        $maxRows = config('AuditLog')->dashboardExportMaxRows;
        if ($maxRows < 1) {
            throw new LogicException('The dashboard export row limit must be positive.');
        }

        $auditLog = service('auditLog');
        $firstPage = $auditLog->searchPage($filters, 1, 100);
        if ($firstPage['total'] > $maxRows) {
            throw new LengthException(sprintf(
                'The export contains %d rows, exceeding the configured limit of %d. Narrow the filters and try again.',
                $firstPage['total'],
                $maxRows,
            ));
        }

        $rows = $firstPage['items'];
        for ($page = 2; $page <= $firstPage['pages']; $page++) {
            $rows = [...$rows, ...$auditLog->searchPage($filters, $page, 100)['items']];
        }

        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function encodeCsv(array $rows): string
    {
        $stream = fopen('php://temp/maxmemory:5242880', 'w+');
        if ($stream === false) {
            throw new RuntimeException('Unable to create the audit CSV export.');
        }

        try {
            if (fputcsv($stream, self::EXPORT_FIELDS, ',', '"', '') === false) {
                throw new RuntimeException('Unable to write the audit CSV header.');
            }

            foreach ($rows as $row) {
                $values = [];
                foreach (self::EXPORT_FIELDS as $field) {
                    $values[] = $this->csvCell($row[$field] ?? null);
                }

                if (fputcsv($stream, $values, ',', '"', '') === false) {
                    throw new RuntimeException('Unable to write an audit CSV row.');
                }
            }

            rewind($stream);
            $content = stream_get_contents($stream);
            if ($content === false) {
                throw new RuntimeException('Unable to read the audit CSV export.');
            }

            return $content;
        } finally {
            fclose($stream);
        }
    }

    private function csvCell(mixed $value): string
    {
        if (is_array($value) || is_object($value)) {
            $value = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } elseif (is_bool($value)) {
            $value = $value ? 'true' : 'false';
        } elseif ($value === null) {
            return '';
        } else {
            $value = (string) $value;
        }

        if (preg_match('/^[\x00-\x20]*[=+\-@]/', $value) === 1) {
            return "'" . $value;
        }

        return $value;
    }

    /**
     * @param array{items: list<array<string, mixed>>, total: int, page: int, perPage: int, pages: int} $results
     * @param array<string, string> $filters
     */
    private function renderIndex(
        array $results,
        array $filters,
        int $perPage,
        ?string $error = null,
        int $status = 200,
    ): ResponseInterface {
        $content = view('AuditLog\Dashboard\Views\index', [
            ...$results,
            'baseUrl' => $this->dashboardBaseUrl(),
            'filters' => $filters,
            'perPage' => $perPage,
            'error'   => $error,
        ]);

        return $this->htmlResponse(view('AuditLog\Dashboard\Views\layout', [
            'title'   => 'Audit log',
            'content' => $content,
        ]), $status);
    }

    /**
     * @param array<string, mixed> $oldValues
     * @param array<string, mixed> $newValues
     *
     * @return list<array{field: string, status: string, hasOld: bool, old: mixed, hasNew: bool, new: mixed}>
     */
    private function diffValues(array $oldValues, array $newValues): array
    {
        $changes = [];
        $fields  = array_unique([...array_keys($oldValues), ...array_keys($newValues)]);

        foreach ($fields as $field) {
            $hasOld = array_key_exists($field, $oldValues);
            $hasNew = array_key_exists($field, $newValues);
            if ($hasOld && $hasNew && $oldValues[$field] === $newValues[$field]) {
                continue;
            }

            $changes[] = [
                'field'  => (string) $field,
                'status' => ! $hasOld ? 'added' : (! $hasNew ? 'removed' : 'changed'),
                'hasOld' => $hasOld,
                'old'    => $hasOld ? $oldValues[$field] : null,
                'hasNew' => $hasNew,
                'new'    => $hasNew ? $newValues[$field] : null,
            ];
        }

        return $changes;
    }

    private function dashboardBaseUrl(): string
    {
        $prefix = trim(config('AuditLog')->dashboardRoutePrefix, '/');
        if ($prefix === '') {
            throw new LogicException('The audit dashboard route prefix must not be empty.');
        }

        return site_url($prefix);
    }

    /**
     * @return array<string, string>
     */
    private function requestFilters(): array
    {
        $filters = [];
        foreach (self::FILTERS as $field) {
            $value = $this->request->getGet($field);
            if ($value === null || $value === '') {
                continue;
            }
            if (! is_string($value)) {
                throw new InvalidArgumentException(sprintf('The "%s" filter must be a single value.', $field));
            }

            $filters[$field] = trim($value);
        }

        return $filters;
    }

    private function positiveIntegerQuery(string $name, int $default): int
    {
        $value = $this->request->getGet($name);
        if ($value === null || $value === '') {
            return $default;
        }

        $integer = is_string($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;
        if ($integer === false || $integer < 1) {
            throw new InvalidArgumentException(sprintf('The "%s" parameter must be a positive integer.', $name));
        }

        return $integer;
    }

    private function authorize(): ?ResponseInterface
    {
        $config = config('AuditLog');
        if (! $config->dashboardEnabled) {
            return $this->htmlResponse('Not found.', 404);
        }
        if ($config->dashboardAuthorizer === null || ! ($config->dashboardAuthorizer)()) {
            return $this->htmlResponse('Forbidden.', 403);
        }

        return null;
    }

    private function htmlResponse(string $body, int $status = 200): ResponseInterface
    {
        return $this->response
            ->setStatusCode($status)
            ->setHeader('Cache-Control', 'no-store')
            ->setBody($body);
    }
}
