<?php

namespace Iquesters\Event\Tests\Fakes;

use Illuminate\Support\Str;
use Iquesters\Event\Tests\Fixtures\User;
use Iquesters\Foundation\Support\Accounts;

/**
 * A stand-in for iquesters/user-management, which the event module's tests don't install: it finds
 * or makes the account of someone named by email or mobile (foundation Support\Accounts), not verified.
 */
class FakeAccounts
{
    public static function register(): void
    {
        Accounts::using(function (string $identifier, string $name) {
            $email = str_contains($identifier, '@');
            if (! $email && ! preg_match('/^\+?\d{10,15}$/', $identifier)) {
                throw new \InvalidArgumentException('Please enter an email address, or a WhatsApp number with its country code.');
            }
            $by = $email ? ['email' => strtolower($identifier)] : ['phone' => $identifier];

            return User::query()->where($by)->first()
                ?? User::query()->forceCreate($by + ['name' => $name, 'status' => 'active', 'password' => Str::random(40), 'email' => null, 'phone' => null]);
        }, fn (object $user) => $user->email ? substr($user->email, 0, 2).'**@'.Str::after($user->email, '@') : '******'.substr((string) $user->phone, -4));
    }

    /** As in an app without that module. */
    public static function forget(): void
    {
        Accounts::using(null, null);
    }
}
