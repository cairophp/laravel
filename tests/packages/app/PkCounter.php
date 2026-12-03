<?php

declare(strict_types=1);

namespace App\Pk;

use Livewire\Component;

/** A Livewire component that shows the number it was mounted with. */
final class PkCounter extends Component
{
    public int $n = 0;

    public function render(): string
    {
        return '<div>count-{{ $n }}-end</div>';
    }
}
