<?php

declare(strict_types=1);

namespace Tests\Support\Models;

use AuditLog\AuditableModel;
use AuditLog\AuditableModelInterface;
use CodeIgniter\Shield\Models\UserModel as ShieldUserModel;

class AuditedShieldUserModel extends ShieldUserModel implements AuditableModelInterface
{
    use AuditableModel;

    protected function initialize(): void
    {
        parent::initialize();

        $this->allowedFields = [
            ...$this->allowedFields,
            'first_name',
        ];
    }
}
