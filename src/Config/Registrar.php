<?php

declare(strict_types=1);

namespace AuditLog\Config;

class Registrar
{
    public static function Generators(): array
    {
        return [
            'views' => [
                'shield:model' => 'AuditLog\Commands\Generators\Views\shield-user-model.tpl.php',
            ],
        ];
    }
}
