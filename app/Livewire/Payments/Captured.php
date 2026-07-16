<?php

declare(strict_types=1);

namespace App\Livewire\Payments;

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('layouts.app')]
#[Title('Captured Payments')]
final class Captured extends Component
{
    public function render(): View
    {
        return view('livewire.payments.captured');
    }
}
