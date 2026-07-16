<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

final class ExampleTest extends TestCase
{
    public function test_home_redirects_guests_to_login(): void
    {
        $this->get('/')
            ->assertRedirect('/dashboard');

        $this->get('/dashboard')
            ->assertRedirect(route('login'));
    }

    public function test_login_page_is_reachable(): void
    {
        $this->get(route('login'))
            ->assertOk();
    }
}
