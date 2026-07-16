<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire;

use App\Enums\Currency;
use App\Livewire\Profile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\Concerns\CreatesFinancialActors;
use Tests\TestCase;

final class ProfilePageTest extends TestCase
{
    use CreatesFinancialActors;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFinancialActors(Currency::INR);
    }

    public function test_profile_page_updates_user_and_password_and_tokens(): void
    {
        $this->primaryUser->forceFill([
            'password' => Hash::make('password'),
        ])->save();

        Livewire::actingAs($this->primaryUser)
            ->test(Profile::class)
            ->assertSee('User Information')
            ->assertSee('Change Password')
            ->assertSee('API Token Information')
            ->assertSee('Recent Login')
            ->set('name', 'Updated Buyer')
            ->set('email', 'updated-buyer@example.com')
            ->call('updateProfile')
            ->assertHasNoErrors()
            ->assertSet('profileSuccess', 'Profile updated successfully.')
            ->set('current_password', 'password')
            ->set('password', 'new-password-123')
            ->set('password_confirmation', 'new-password-123')
            ->call('updatePassword')
            ->assertHasNoErrors()
            ->assertSet('passwordSuccess', 'Password changed successfully.')
            ->set('tokenName', 'profile-test')
            ->call('createToken')
            ->assertHasNoErrors()
            ->assertNotSet('plainTextToken', null)
            ->assertSee('profile-test');

        $this->primaryUser->refresh();
        $this->assertSame('Updated Buyer', $this->primaryUser->name);
        $this->assertSame('updated-buyer@example.com', $this->primaryUser->email);
        $this->assertTrue(Hash::check('new-password-123', $this->primaryUser->password));
        $this->assertSame(1, $this->primaryUser->tokens()->count());
    }
}
