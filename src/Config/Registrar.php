<?php

declare(strict_types=1);

namespace AuditLog\Config;

class Registrar
{
    public static function Generators(): array
    {
        if (! config('AuditLog')->overrideModelGenerators) {
            return [];
        }

        return [
            'views' => [
                'make:model'  => 'AuditLog\Commands\Generators\Views\model.tpl.php',
                'shield:model' => 'AuditLog\Commands\Generators\Views\shield-user-model.tpl.php',
            ],
        ];
    }
}
