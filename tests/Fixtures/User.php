<?php

namespace Iquesters\Event\Tests\Fixtures;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Iquesters\Organisation\Traits\HasOrganisations;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasApiTokens, HasOrganisations, HasRoles;

    protected $table = 'users';

    protected $guarded = [];

    protected $guard_name = 'web';

    /** @var array<int, string> the pictures of accounts in a test (user-management has pictureUrl()) */
    public static array $pictures = [];

    public function pictureUrl(): ?string
    {
        return self::$pictures[$this->getKey()] ?? null;
    }
}
