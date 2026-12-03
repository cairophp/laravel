<?php

declare(strict_types=1);

namespace App\Pk;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Scout\Searchable;
use PHPOpenSourceSaver\JWTAuth\Contracts\JWTSubject;
use Spatie\Permission\Traits\HasRoles;

/** The users table through the traits of the packages under test. */
final class PkUser extends Authenticatable implements JWTSubject
{
    use HasApiTokens;
    use HasRoles;
    use Searchable;

    protected $table = 'users';
    protected $guarded = [];
    protected string $guard_name = 'web';

    /** @return array<string, mixed> */
    public function toSearchableArray(): array
    {
        return ['id' => $this->id, 'name' => $this->name];
    }

    public function getJWTIdentifier(): mixed
    {
        return $this->getKey();
    }

    /** @return array<string, mixed> */
    public function getJWTCustomClaims(): array
    {
        return [];
    }
}
