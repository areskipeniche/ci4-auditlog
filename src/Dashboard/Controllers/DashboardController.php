<?php

declare(strict_types=1);

namespace AuditLog\Dashboard\Controllers;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use InvalidArgumentException;
use LogicException;

class DashboardController extends Controller
{
    private const FILTERS = ['action', 'table_name', 'record_id', 'actor_id', 'access_level', 'from', 'to'];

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
