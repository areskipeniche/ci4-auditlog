<?php

declare(strict_types=1);

namespace AuditLog\Integrations\Shield;

use InvalidArgumentException;

final class ShieldEventListener
{
    public static function login(mixed $user): void
    {
        self::recordUserEvent('login', $user);
    }

    public static function logout(mixed $user): void
    {
        self::recordUserEvent('logout', $user);
    }

    public static function register(mixed $user): void
    {
        self::recordUserEvent('register', $user);
    }

    public static function failedLogin(mixed $credentials): void
    {
        if (! self::isEnabled('failedLogin')) {
            return;
        }

        if (! is_array($credentials)) {
            throw new InvalidArgumentException('Shield failedLogin event must provide credentials as an array.');
        }

        $identifier = [];

        foreach (['email', 'username', 'identifier'] as $field) {
            $value = $credentials[$field] ?? null;

            if (is_string($value) && $value !== '' && strlen($value) <= 255) {
                $identifier[$field] = $value;
            }
        }

        ShieldAuditLogger::record('failedLogin', null, context: ['identifier' => $identifier]);
    }

    private static function recordUserEvent(string $event, mixed $user): void
    {
        if (! self::isEnabled($event)) {
            return;
        }

        if (! is_object($user) || ! isset($user->id)) {
            throw new InvalidArgumentException('Shield ' . $event . ' event must provide a persisted user.');
        }

        $userId = $user->id;

        if (! is_int($userId) && ! is_string($userId)) {
            throw new InvalidArgumentException('Shield ' . $event . ' event user ID must be an integer or string.');
        }

        ShieldAuditLogger::record($event, $userId);
    }

    private static function isEnabled(string $event): bool
    {
        return in_array($event, config('AuditLog')->shieldAuditEvents, true);
    }
}
