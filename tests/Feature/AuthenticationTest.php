<?php

namespace Tests\Feature;

use App\Models\Merchant;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_creates_a_merchant_on_the_trial_plan_with_features(): void
    {
        Event::fake([Registered::class]);

        $this->post('/register', [
            'name' => 'Ana',
            'email' => 'ana@example.com',
            'password' => 'a-Strong-passw0rd',
            'password_confirmation' => 'a-Strong-passw0rd',
            'business_name' => 'Ana Boutique',
        ])->assertRedirect(route('dashboard'));

        $user = User::where('email', 'ana@example.com')->firstOrFail();
        $merchant = $user->merchant;

        $this->assertNotNull($merchant);
        $this->assertSame('pro', $merchant->subscription_tier);
        $this->assertTrue($merchant->subscription_expires_at->isFuture());
        $this->assertTrue($merchant->hasFeature('ai_extraction'));
        $this->assertTrue($merchant->hasFeature('inbox'));
        $this->assertTrue($user->hasRole('admin'));
        Event::assertDispatched(Registered::class);
    }

    public function test_registration_cannot_choose_its_own_plan(): void
    {
        $this->post('/register', [
            'name' => 'Ana',
            'email' => 'ana@example.com',
            'password' => 'a-Strong-passw0rd',
            'password_confirmation' => 'a-Strong-passw0rd',
            'business_name' => 'Ana Boutique',
            'subscription_tier' => 'ultimate',
        ]);

        $this->assertSame('pro', Merchant::firstOrFail()->subscription_tier);
    }

    public function test_demo_accounts_cannot_sign_in_in_production(): void
    {
        User::factory()->create(['email' => 'admin@nexus.test', 'password' => Hash::make('password')]);

        $this->app['env'] = 'production';

        $this->withoutMiddleware(PreventRequestForgery::class)->post('/login', ['email' => 'admin@nexus.test', 'password' => 'password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_demo_accounts_can_sign_in_locally(): void
    {
        $user = User::factory()->create(['email' => 'admin@nexus.test', 'password' => Hash::make('password')]);

        $this->post('/login', ['email' => 'admin@nexus.test', 'password' => 'password']);

        $this->assertAuthenticatedAs($user);
    }

    public function test_password_reset_flow(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'owner@example.com']);

        $this->post('/forgot-password', ['email' => 'owner@example.com'])->assertSessionHas('status');

        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function ($notification) use (&$token) {
            $token = $notification->token;

            return true;
        });

        $this->post('/reset-password', [
            'token' => $token,
            'email' => 'owner@example.com',
            'password' => 'brand-New-passw0rd',
            'password_confirmation' => 'brand-New-passw0rd',
        ])->assertRedirect(route('login'));

        $this->assertTrue(Hash::check('brand-New-passw0rd', $user->fresh()->password));
    }

    public function test_forgot_password_does_not_reveal_unknown_emails(): void
    {
        Notification::fake();

        $this->post('/forgot-password', ['email' => 'nobody@example.com'])
            ->assertSessionHas('status')
            ->assertSessionHasNoErrors();

        Notification::assertNothingSent();
    }

    public function test_seeder_refuses_to_run_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('db:seed', ['--force' => true]);

        $this->assertDatabaseMissing('users', ['email' => 'admin@nexus.test']);
    }
}
