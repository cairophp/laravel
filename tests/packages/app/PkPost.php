<?php

declare(strict_types=1);

namespace App\Pk;

use Illuminate\Database\Eloquent\Model;
use Spatie\Translatable\HasTranslations;

final class PkPost extends Model
{
    use HasTranslations;

    /** @var list<string> */
    public array $translatable = ['title'];
    protected $guarded = [];
}
