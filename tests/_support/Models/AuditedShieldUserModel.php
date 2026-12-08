<?php

declare(strict_types=1);

namespace Tests\Support\Models;

use AuditLog\AuditableModel;
use AuditLog\AuditableModelInterface;
use AuditLog\Integrations\Shield\AuditableUser;
use CodeIgniter\Shield\Models\UserModel as ShieldUserModel;

class AuditedShieldUserModel extends ShieldUserModel implements AuditableModelInterface
{
    use AuditableModel;

    protected $returnType = AuditableUser::class;

    protected function initialize(): void
    {
        parent::initialize();

        $this->allowedFields = [
            ...$this->allowedFields,
            'first_name',
        ];
    }
}
