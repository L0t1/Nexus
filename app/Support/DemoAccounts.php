<?php

namespace App\Support;

/**
 * The demo seeder creates accounts on the reserved .test domain with a
 * well-known password. They exist for local development and demos only and
 * can never sign in when the application runs in production.
 */
class DemoAccounts
{
    public const DOMAIN = 'nexus.test';

    public static function isDemoEmail(string $email): bool
    {
        return str_ends_with(strtolower(trim($email)), '@'.self::DOMAIN);
    }

    public static function isBlocked(string $email): bool
    {
        return self::isDemoEmail($email) && app()->environment('production');
    }
}
