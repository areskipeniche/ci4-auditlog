<?php

declare(strict_types=1);

namespace AuditLog\Tests\Support;

final class DashboardCsvIoFailures
{
    public static ?string $operation = null;

    public static int $writeCalls = 0;
}

namespace AuditLog\Dashboard\Controllers;

use AuditLog\Tests\Support\DashboardCsvIoFailures;

function fopen(...$arguments): mixed
{
    if (DashboardCsvIoFailures::$operation === 'fopen') {
        return false;
    }

    return \fopen(...$arguments);
}

function fputcsv(...$arguments): int|false
{
    $writeCall = ++DashboardCsvIoFailures::$writeCalls;
    if (DashboardCsvIoFailures::$operation === 'header' && $writeCall === 1) {
        return false;
    }
    if (DashboardCsvIoFailures::$operation === 'row' && $writeCall === 2) {
        return false;
    }

    return \fputcsv(...$arguments);
}

function stream_get_contents(...$arguments): string|false
{
    if (DashboardCsvIoFailures::$operation === 'read') {
        return false;
    }

    return \stream_get_contents(...$arguments);
}
