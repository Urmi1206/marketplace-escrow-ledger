<?php

declare(strict_types=1);

namespace App\Livewire\Payments;

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('layouts.app')]
#[Title('Released Payments')]
final class Released extends Component
{
    public function render(): View
    {
        return view('livewire.payments.released');
    }
}
