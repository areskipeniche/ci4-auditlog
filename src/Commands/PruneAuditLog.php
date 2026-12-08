<?php

declare(strict_types=1);

namespace AuditLog\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use LogicException;

class PruneAuditLog extends BaseCommand
{
    protected $group       = 'AuditLog';
    protected $name        = 'auditlog:prune';
    protected $description = 'Remove audit entries older than the configured retention period.';
    protected $usage       = 'auditlog:prune [--dry-run]';

    protected $options = [
        '--dry-run' => 'Count expired entries without deleting them.',
    ];

    public function run(array $params)
    {
        $auditLog = service('auditLog');

        try {
            if (array_key_exists('dry-run', $params)) {
                $count = $auditLog->countExpired();
                $entryLabel = $count === 1 ? 'entry' : 'entries';
                CLI::write(sprintf('Dry run: %d expired audit %s would be deleted.', $count, $entryLabel));

                return EXIT_SUCCESS;
            }

            $count = $auditLog->pruneExpired();
            $entryLabel = $count === 1 ? 'entry' : 'entries';
            CLI::write(sprintf('Deleted %d expired audit %s.', $count, $entryLabel));

            return EXIT_SUCCESS;
        } catch (LogicException $exception) {
            CLI::error($exception->getMessage());

            return EXIT_ERROR;
        }
    }
}
