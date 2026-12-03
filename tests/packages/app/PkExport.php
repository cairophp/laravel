<?php

declare(strict_types=1);

namespace App\Pk;

use Maatwebsite\Excel\Concerns\FromArray;

final class PkExport implements FromArray
{
    public function __construct(private readonly int $id)
    {
    }

    /** @return list<list<int|string>> */
    public function array(): array
    {
        return [['id', 'name'], [$this->id, "User {$this->id}"]];
    }
}
