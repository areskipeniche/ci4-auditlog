<?php

declare(strict_types=1);

namespace AuditLog\Config;

use AuditLog\AuditLogService;
use CodeIgniter\Config\BaseService;

class Services extends BaseService
{
    public static function auditLog(bool $getShared = true): AuditLogService
    {
        if ($getShared) {
            return self::getSharedInstance('auditLog');
        }

        return new AuditLogService(config('AuditLog'));
    }
}
