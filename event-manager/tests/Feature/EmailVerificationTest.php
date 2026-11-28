<?php

namespace Tests\Feature;

use App\Models\PendingRegistration;
use App\Models\User;
use App\Notifications\VerifyPendingRegistration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class EmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_account_is_created_only_after_the_signed_verification_link_is_opened(): void
    {
        Notification::fake();

        $this->post(route('register'), [
            'name' => 'New Attendee',
            'email' => 'attendee@example.test',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ])->assertRedirect(route('registration.pending'));

        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'attendee@example.test']);
        $pending = PendingRegistration::where('email', 'attendee@example.test')->firstOrFail();
        $this->assertDatabaseHas('pending_registrations', ['email' => 'attendee@example.test']);
        $this->get(route('registration.pending'))
            ->assertOk()
            ->assertSee('attendee@example.test')
            ->assertSee('Your account will be created after you open the verification link.');

        $verificationUrl = null;
        Notification::assertSentOnDemand(
            VerifyPendingRegistration::class,
            function (VerifyPendingRegistration $notification, array $channels) use (&$verificationUrl): bool {
                $verificationUrl = $notification->verificationUrl;

                return $channels === ['mail'];
            }
        );

        $this->assertNotNull($verificationUrl);
        $this->get($verificationUrl)->assertRedirect(route('dashboard'));

        $this->assertAuthenticated();
        $user = User::where('email', 'attendee@example.test')->firstOrFail();
        $this->assertTrue($user->hasVerifiedEmail());
        $this->assertDatabaseMissing('pending_registrations', ['id' => $pending->id]);
    }

    public function test_invalid_signed_registration_token_does_not_create_an_account(): void
    {
        Notification::fake();

        $this->post(route('register'), [
            'name' => 'New Attendee',
            'email' => 'attendee@example.test',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);

        $pending = PendingRegistration::where('email', 'attendee@example.test')->firstOrFail();
        $invalidUrl = URL::temporarySignedRoute(
            'registration.verify',
            now()->addMinutes(60),
            [
                'pendingRegistration' => $pending->getKey(),
                'token' => 'invalid-token',
            ]
        );

        $this->get($invalidUrl)
            ->assertRedirect(route('register'))
            ->assertSessionHasErrors('email');

        $this->assertDatabaseMissing('users', ['email' => 'attendee@example.test']);
        $this->assertDatabaseHas('pending_registrations', ['id' => $pending->id]);
    }

    public function test_existing_unverified_accounts_can_still_use_their_verification_link(): void
    {
        $user = User::factory()->unverified()->create();
        $this->actingAs($user);

        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            [
                'id' => $user->getKey(),
                'hash' => sha1($user->getEmailForVerification()),
            ]
        );

        $this->get($verificationUrl)->assertRedirect();

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $this->get(route('registrations.index'))->assertOk();
    }
}
