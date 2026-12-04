<?php

declare(strict_types=1);

namespace App\Pk;

use Spatie\LaravelData\Data;

final class PkData extends Data
{
    public function __construct(public int $id, public string $name)
    {
    }
}
