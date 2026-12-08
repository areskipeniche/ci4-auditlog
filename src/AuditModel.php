<?php

declare(strict_types=1);

namespace AuditLog;

use CodeIgniter\Database\ConnectionInterface;
use CodeIgniter\Model;
use CodeIgniter\Validation\ValidationInterface;

/**
 * Extend this model to record standard CI4 Model CRUD operations.
 */
abstract class AuditModel extends Model implements AuditableModelInterface
{
    use AuditableModel;

    public function __construct(?ConnectionInterface $db = null, ?ValidationInterface $validation = null)
    {
        $this->initializeAuditLog();
        parent::__construct($db, $validation);
    }
}
