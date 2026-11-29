<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Registration;
use App\Models\ScannerLink;
use App\Models\User;
use App\Notifications\RegistrationConfirmation;
use Database\Seeders\FestivalSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Markdown;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class EventRolesAndTicketsTest extends TestCase
{
    use RefreshDatabase;

    public function test_attendees_cannot_access_admin_or_organizer_dashboards_and_return_home(): void
    {
        $attendee = User::factory()->create(['role' => 'attendee']);

        $this->post(route('login'), [
            'email' => $attendee->email,
            'password' => 'password',
        ])->assertRedirect(route('dashboard'));

        $this->get('/admin')->assertForbidden();
        $this->get(route('admin.users.index'))->assertForbidden();
        $this->get('/organizer')->assertForbidden();
        $this->get('/dashboard')->assertRedirect(route('home'));
    }

    public function test_logout_redirects_to_landing_page(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('logout'))
            ->assertRedirect(route('home'));

        $this->assertGuest();
    }

    public function test_organizers_can_only_manage_and_view_registrations_for_their_events(): void
    {
        $organizer = User::factory()->create(['role' => 'organizer']);
        $otherOrganizer = User::factory()->create(['role' => 'organizer']);
        $attendee = User::factory()->create(['role' => 'attendee']);
        $ownedEvent = $this->createEvent($organizer);
        $otherEvent = $this->createEvent($otherOrganizer, 'Other event');
        $registration = Registration::create([
            'event_id' => $otherEvent->id,
            'user_id' => $attendee->id,
            'barcode' => 'EVT-OTHER123456',
            'status' => 'registered',
        ]);

        $this->actingAs($organizer)
            ->get(route('organizer.dashboard'))
            ->assertOk()
            ->assertSee($ownedEvent->title)
            ->assertSee('Scanner link needed')
            ->assertDontSee($otherEvent->title);

        $this->actingAs($organizer)
            ->get(route('dashboard'))
            ->assertRedirect(route('organizer.dashboard'));

        $this->actingAs($organizer)->get(route('admin.dashboard'))->assertForbidden();
        $this->actingAs($organizer)->get(route('admin.users.index'))->assertForbidden();

        $this->actingAs($organizer)
            ->get(route('organizer.events.edit', $ownedEvent))
            ->assertOk()
            ->assertSee('method="POST"', false)
            ->assertSee('name="_method" value="PUT"', false);

        $this->actingAs($organizer)
            ->get(route('organizer.events.edit', $otherEvent))
            ->assertForbidden();

        $this->actingAs($organizer)
            ->put(route('organizer.events.update', $otherEvent), $this->eventData())
            ->assertForbidden();

        $this->actingAs($organizer)
            ->get(route('registrations.show', $registration))
            ->assertForbidden();

        $this->actingAs($organizer)
            ->put(route('organizer.events.update', $ownedEvent), $this->eventData(['title' => 'Updated event']))
            ->assertRedirect(route('organizer.dashboard'));

        $this->assertDatabaseHas('events', [
            'id' => $ownedEvent->id,
            'organizer_id' => $organizer->id,
            'title' => 'Updated event',
        ]);
    }

    public function test_organizers_can_unfeature_their_event(): void
    {
        $organizer = User::factory()->create(['role' => 'organizer']);
        $event = $this->createEvent($organizer);
        $event->update(['is_featured' => true]);

        $this->actingAs($organizer)
            ->get(route('organizer.events.edit', $event))
            ->assertOk()
            ->assertSee('name="is_featured" value="0"', false);

        $this->put(route('organizer.events.update', $event), $this->eventData(['is_featured' => '0']))
            ->assertRedirect(route('organizer.dashboard'));

        $this->assertDatabaseHas('events', [
            'id' => $event->id,
            'is_featured' => false,
        ]);
    }

    public function test_admins_and_organizers_can_navigate_between_their_dashboard_and_landing_page(): void
    {
        foreach (['admin', 'organizer'] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $dashboardUrl = route($role.'.dashboard');

            $this->actingAs($user)
                ->get($dashboardUrl)
                ->assertOk()
                ->assertSee('Landing Page')
                ->assertSee('href="'.route('home').'"', false);

            $this->get(route('home'))
                ->assertOk()
                ->assertSee('Dashboard')
                ->assertSee('href="'.$dashboardUrl.'"', false);

            $this->assertAuthenticatedAs($user);
        }
    }

    public function test_organizers_can_create_events_assigned_to_themselves(): void
    {
        $organizer = User::factory()->create(['role' => 'organizer']);
        $otherOrganizer = User::factory()->create(['role' => 'organizer']);
        $registrationOpensAt = now()->addDay()->format('Y-m-d H:i:s');
        $registrationClosesAt = now()->addDays(2)->format('Y-m-d H:i:s');

        $this->actingAs($organizer)
            ->get(route('organizer.events.create'))
            ->assertOk()
            ->assertSee('action="'.route('organizer.events.store').'"', false)
            ->assertSee('name="registration_opens_at"', false)
            ->assertSee('name="registration_closes_at"', false)
            ->assertSee('value="published" selected', false)
            ->assertDontSee('name="organizer_id"', false);

        $this->post(route('organizer.events.store'), array_merge(
            $this->eventData([
                'title' => 'Organizer-created event',
                'registration_opens_at' => $registrationOpensAt,
                'registration_closes_at' => $registrationClosesAt,
            ]),
            ['organizer_id' => $otherOrganizer->id]
        ))->assertRedirect(route('organizer.dashboard'));

        $this->assertDatabaseHas('events', [
            'title' => 'Organizer-created event',
            'organizer_id' => $organizer->id,
            'status' => 'published',
            'registration_opens_at' => $registrationOpensAt,
            'registration_closes_at' => $registrationClosesAt,
        ]);

        $this->get(route('events.index'))->assertOk()->assertSee('Organizer-created event');
    }

    public function test_registration_routes_enforce_the_scheduled_registration_window(): void
    {
        Notification::fake();
        $this->travelTo(now()->startOfMinute());

        $organizer = User::factory()->create(['role' => 'organizer']);
        $attendee = User::factory()->create(['role' => 'attendee']);
        $event = $this->createEvent($organizer);
        $opensAt = now()->copy()->addHour();
        $closesAt = now()->copy()->addHours(2);
        $event->update([
            'registration_opens_at' => $opensAt,
            'registration_closes_at' => $closesAt,
        ]);

        $this->actingAs($attendee)
            ->from(route('events.show', $event))
            ->get(route('registrations.create', $event))
            ->assertRedirect(route('events.show', $event))
            ->assertSessionHas('error', 'Registration is not open for this event.');

        $this->post(route('registrations.store', $event))
            ->assertRedirect(route('events.show', $event))
            ->assertSessionHas('error', 'Registration is not open for this event.');
        $this->assertDatabaseCount('registrations', 0);

        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertSee('Registration opens on '.$opensAt->format('M d, Y g:i A'));

        $this->travelTo($opensAt);
        $this->post(route('registrations.store', $event))->assertRedirect();
        $this->assertDatabaseCount('registrations', 1);

        $this->travelTo($closesAt);
        $this->post(route('registrations.store', $event))
            ->assertRedirect(route('events.show', $event))
            ->assertSessionHas('error', 'Registration is not open for this event.');
        $this->assertDatabaseCount('registrations', 1);
    }

    public function test_registration_close_must_follow_opening_time(): void
    {
        $organizer = User::factory()->create(['role' => 'organizer']);

        $this->actingAs($organizer)
            ->post(route('organizer.events.store'), $this->eventData([
                'title' => 'Invalid registration window',
                'registration_opens_at' => now()->addDays(3)->format('Y-m-d H:i:s'),
                'registration_closes_at' => now()->addDays(2)->format('Y-m-d H:i:s'),
            ]))
            ->assertSessionHasErrors('registration_closes_at');

        $this->assertDatabaseMissing('events', ['title' => 'Invalid registration window']);
    }

    public function test_organizers_can_delete_owned_events_without_registrations(): void
    {
        $organizer = User::factory()->create(['role' => 'organizer']);
        $event = $this->createEvent($organizer);

        $this->actingAs($organizer)
            ->delete(route('organizer.events.destroy', $event))
            ->assertRedirect(route('organizer.dashboard'))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('events', ['id' => $event->id]);
    }

    public function test_organizers_cannot_delete_events_with_registrations_or_other_organizers_events(): void
    {
        $organizer = User::factory()->create(['role' => 'organizer']);
        $otherOrganizer = User::factory()->create(['role' => 'organizer']);
        $attendee = User::factory()->create(['role' => 'attendee']);
        $ownedEvent = $this->createEvent($organizer);
        $otherEvent = $this->createEvent($otherOrganizer, 'Other organizer event');
        Registration::create([
            'event_id' => $ownedEvent->id,
            'user_id' => $attendee->id,
            'barcode' => 'EVT-DELETEPROTECT',
            'status' => 'registered',
        ]);

        $this->actingAs($organizer)
            ->from(route('organizer.dashboard'))
            ->delete(route('organizer.events.destroy', $ownedEvent))
            ->assertRedirect(route('organizer.dashboard'))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('events', ['id' => $ownedEvent->id]);
        $this->assertDatabaseHas('registrations', ['event_id' => $ownedEvent->id]);

        $this->actingAs($organizer)
            ->delete(route('organizer.events.destroy', $otherEvent))
            ->assertForbidden();

        $this->assertDatabaseHas('events', ['id' => $otherEvent->id]);
    }

    public function test_admin_can_delete_attendee_and_unassigned_organizer_accounts(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        foreach (['attendee', 'organizer'] as $role) {
            $user = User::factory()->create(['role' => $role]);

            $this->actingAs($admin)
                ->delete(route('admin.users.destroy', $user))
                ->assertSessionHas('success');

            $this->assertDatabaseMissing('users', ['id' => $user->id]);
        }
    }

    public function test_admin_cannot_delete_admins_organizers_with_events_or_users_with_registrations(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $protectedAdmin = User::factory()->create(['role' => 'admin']);
        $organizer = User::factory()->create(['role' => 'organizer']);
        $attendee = User::factory()->create(['role' => 'attendee']);
        $event = $this->createEvent($organizer);
        Registration::create([
            'event_id' => $event->id,
            'user_id' => $attendee->id,
            'barcode' => 'EVT-USERPROTECT',
            'status' => 'registered',
        ]);

        $this->actingAs($admin)
            ->from(route('admin.users.index'))
            ->delete(route('admin.users.destroy', $protectedAdmin))
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHas('error');

        $this->delete(route('admin.users.destroy', $organizer))
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHas('error');

        $this->delete(route('admin.users.destroy', $attendee))
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('users', ['id' => $protectedAdmin->id]);
        $this->assertDatabaseHas('users', ['id' => $organizer->id]);
        $this->assertDatabaseHas('users', ['id' => $attendee->id]);

        $this->get(route('admin.users.index'))
            ->assertOk()
            ->assertSee('Cannot delete')
            ->assertSee('Has registrations');
    }

    public function test_organizer_dashboard_shows_attendance_analytics_and_scanner_action_for_owned_events(): void
    {
        $organizer = User::factory()->create(['role' => 'organizer']);
        $otherOrganizer = User::factory()->create(['role' => 'organizer']);
        $event = $this->createEvent($organizer);
        $otherEvent = $this->createEvent($otherOrganizer, 'Other organizer event');
        $attendee = User::factory()->create(['role' => 'attendee']);
        $checkedInAttendee = User::factory()->create(['role' => 'attendee']);

        Registration::create([
            'event_id' => $event->getKey(),
            'user_id' => $attendee->getKey(),
            'barcode' => 'EVT-ANALYTICS123',
            'status' => 'registered',
        ]);
        Registration::create([
            'event_id' => $event->getKey(),
            'user_id' => $checkedInAttendee->getKey(),
            'barcode' => 'EVT-CHECKIN12345',
            'status' => 'checked_in',
            'checked_in_at' => now(),
        ]);
        Registration::create([
            'event_id' => $otherEvent->getKey(),
            'user_id' => User::factory()->create(['role' => 'attendee'])->getKey(),
            'barcode' => 'EVT-OTHERANALYT',
            'status' => 'registered',
        ]);
        $scannerLink = ScannerLink::create([
            'event_id' => $event->getKey(),
            'organizer_id' => $organizer->getKey(),
            'hash' => 'organizer-dashboard-scanner-link',
            'is_active' => true,
        ]);

        $filters = [
            'event_id' => $event->getKey(),
            'date_from' => now()->subDays(6)->toDateString(),
            'date_to' => now()->toDateString(),
        ];
        $response = $this->actingAs($organizer)
            ->get(route('organizer.dashboard', $filters + ['granularity' => 'daily']));

        $response->assertOk()
            ->assertSee('Registrations Over Time')
            ->assertSee('Registrations vs. Check-ins')
            ->assertSee('Scan tickets')
            ->assertSee($scannerLink->getScannerUrl(), false)
            ->assertDontSee($otherEvent->getAttribute('title'));

        $response->assertViewHas('totalRegistered', 2)
            ->assertViewHas('totalCheckedIn', 1)
            ->assertViewHas('attendanceRate', 50.0)
            ->assertViewHas('attendanceEvents', fn ($events) => $events->count() === 1
                && $events->first()->getAttribute('registrations_count') === 2
                && $events->first()->getAttribute('checked_in_count') === 1)
            ->assertViewHas('registrationTrend', function (array $trend): bool {
                return \count($trend) === 7
                && array_sum(array_column($trend, 'registrations')) === 2;
            });

        $this->get(route('organizer.dashboard', $filters + ['granularity' => 'weekly']))
            ->assertOk()
            ->assertViewHas('registrationTrend', function (array $trend): bool {
                return \count($trend) >= 1
                && array_sum(array_column($trend, 'registrations')) === 2;
            });
    }

    public function test_scanner_link_requires_the_assigned_organizer_to_be_signed_in(): void
    {
        $organizer = User::factory()->create(['role' => 'organizer']);
        $otherOrganizer = User::factory()->create(['role' => 'organizer']);
        $attendee = User::factory()->create(['role' => 'attendee']);
        $event = $this->createEvent($organizer);
        $registration = Registration::create([
            'event_id' => $event->id,
            'user_id' => $attendee->id,
            'barcode' => 'EVT-SCAN1234567',
            'status' => 'registered',
        ]);
        $scannerLink = ScannerLink::create([
            'event_id' => $event->id,
            'organizer_id' => $organizer->id,
            'hash' => 'unique-test-scanner-hash',
            'is_active' => true,
        ]);

        $this->get(route('scanner.scan', $scannerLink->hash))->assertRedirect(route('login'));
        $this->actingAs($attendee)->get(route('scanner.scan', $scannerLink->hash))->assertForbidden();
        $this->actingAs($otherOrganizer)->get(route('scanner.scan', $scannerLink->hash))->assertForbidden();
        $this->actingAs($organizer)->get(route('scanner.scan', $scannerLink->hash))->assertOk();
        $this->actingAs($organizer)
            ->postJson(route('scanner.scan.post', $scannerLink->hash), ['barcode' => $registration->barcode])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->actingAs($organizer)
            ->postJson(route('scanner.scan.post', $scannerLink->hash), ['barcode' => $registration->barcode])
            ->assertStatus(409)
            ->assertJsonPath('success', false);

        $this->assertDatabaseHas('registrations', [
            'id' => $registration->id,
            'status' => 'checked_in',
        ]);
    }

    public function test_admin_scanner_page_renders_array_flash_data(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $event = $this->createEvent(User::factory()->create(['role' => 'organizer']));
        $expiresAt = '2030-01-02 15:04:00';
        $hash = 'array-flash-scanner-hash';

        $this->actingAs($admin)
            ->withSession(['scanner_link' => [
                'hash' => $hash,
                'expires_at' => $expiresAt,
            ]])
            ->get(route('admin.event.scanners', $event))
            ->assertOk()
            ->assertSee(route('scanner.scan', ['hash' => $hash]), false)
            ->assertSee('Jan 02, 2030 3:04 PM');
    }

    public function test_generated_scanner_link_is_shown_on_the_admin_scanner_page(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $event = $this->createEvent(User::factory()->create(['role' => 'organizer']));

        $this->actingAs($admin)
            ->from(route('admin.event.scanners', $event))
            ->post(route('admin.scanners.generate', $event))
            ->assertRedirect(route('admin.event.scanners', $event));

        $scannerLink = ScannerLink::firstOrFail();

        $this->get(route('admin.event.scanners', $event))
            ->assertOk()
            ->assertSee($scannerLink->getScannerUrl(), false);
    }

    public function test_admin_can_revoke_a_scanner_url(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $organizer = User::factory()->create(['role' => 'organizer']);
        $event = $this->createEvent($organizer);
        $scannerLink = ScannerLink::create([
            'event_id' => $event->id,
            'organizer_id' => $organizer->id,
            'hash' => 'revoke-scanner-link-test',
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.event.scanners', $event))
            ->assertOk()
            ->assertSee('aria-label="Revoke scanner link '.$scannerLink->id.'"', false)
            ->assertSee('>Revoke', false);

        $this->delete(route('admin.scanners.revoke', $scannerLink))
            ->assertRedirect();

        $this->assertFalse($scannerLink->fresh()->isValid());
        $this->assertFalse($scannerLink->fresh()->is_active);

        $this->actingAs($organizer)
            ->delete(route('admin.scanners.revoke', $scannerLink))
            ->assertForbidden();
    }

    public function test_registration_confirmation_includes_a_scannable_qr_image(): void
    {
        Notification::fake();

        $attendee = User::factory()->create(['role' => 'attendee']);
        $event = $this->createEvent(User::factory()->create(['role' => 'organizer']));

        $this->actingAs($attendee)
            ->post(route('registrations.store', $event))
            ->assertRedirect();

        $registration = Registration::firstOrFail();
        $this->get(route('registrations.show', $registration))
            ->assertOk()
            ->assertSee('data:image/png;base64,', false);

        Notification::assertSentTo(
            $attendee,
            RegistrationConfirmation::class,
            function (RegistrationConfirmation $notification) use ($attendee): bool {
                $mail = $notification->toMail($attendee);
                $attachment = $mail->rawAttachments[0] ?? null;
                $email = new Email;
                $renderedMail = app(Markdown::class)->render(
                    $mail->markdown,
                    array_merge($mail->data(), ['message' => new Message($email)])
                )->toHtml();

                return $attachment !== null
                    && $attachment['options']['mime'] === 'image/png'
                    && str_starts_with($attachment['data'], "\x89PNG\r\n\x1a\n")
                    && str_contains($renderedMail, 'src="cid:')
                    && count($email->getAttachments()) === 1
                    && str_contains($renderedMail, $notification->registration->barcode);
            }
        );
    }

    public function test_my_registrations_shows_qr_image_with_barcode_code_below_it(): void
    {
        $attendee = User::factory()->create(['role' => 'attendee']);
        $event = $this->createEvent(User::factory()->create(['role' => 'organizer']));
        $registration = Registration::create([
            'event_id' => $event->id,
            'user_id' => $attendee->id,
            'barcode' => 'EVT-MYREG123456',
            'status' => 'registered',
        ]);

        $this->actingAs($attendee)
            ->get(route('registrations.index'))
            ->assertOk()
            ->assertSeeInOrder([
                'src="data:image/png;base64,',
                'alt="QR code for '.$event->title.'"',
                '<code class="barcode-display">'.$registration->barcode.'</code>',
            ], false);
    }

    public function test_registration_confirmation_does_not_require_a_queue_worker(): void
    {
        Queue::fake();

        $attendee = User::factory()->create(['role' => 'attendee']);
        $event = $this->createEvent(User::factory()->create(['role' => 'organizer']));

        $this->actingAs($attendee)
            ->post(route('registrations.store', $event))
            ->assertRedirect();

        Queue::assertNothingPushed();
    }

    public function test_registration_confirmation_hides_admin_navigation(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $event = $this->createEvent(User::factory()->create(['role' => 'organizer']));
        $registration = Registration::create([
            'event_id' => $event->id,
            'user_id' => $admin->id,
            'barcode' => 'EVT-ADMIN123456',
            'status' => 'registered',
        ]);

        $this->actingAs($admin)
            ->get(route('registrations.show', $registration))
            ->assertOk()
            ->assertDontSee('Admin Dashboard')
            ->assertDontSee('User Management')
            ->assertDontSee('id="sidebar"', false);
    }

    public function test_admin_registration_metric_excludes_cancelled_registrations(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $organizer = User::factory()->create(['role' => 'organizer']);
        $event = $this->createEvent($organizer);
        $registeredAttendee = User::factory()->create(['role' => 'attendee']);
        $cancelledAttendee = User::factory()->create(['role' => 'attendee']);

        Registration::create([
            'event_id' => $event->id,
            'user_id' => $registeredAttendee->id,
            'barcode' => 'EVT-ACTIVE123456',
            'status' => 'registered',
        ]);
        Registration::create([
            'event_id' => $event->id,
            'user_id' => $cancelledAttendee->id,
            'barcode' => 'EVT-CANCEL12345',
            'status' => 'cancelled',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertViewHas('events', fn ($events) => $events->firstWhere('id', $event->id)->registrations_count === 1);
    }

    public function test_admin_can_assign_an_event_to_an_organizer(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $organizer = User::factory()->create(['role' => 'organizer']);
        $attendee = User::factory()->create(['role' => 'attendee']);

        $this->actingAs($admin)
            ->get(route('admin.users.index'))
            ->assertOk()
            ->assertSee($organizer->name)
            ->assertSee('Make Organizer')
            ->assertSee(route('admin.users.index'), false);

        $this->actingAs($admin)
            ->get(route('dashboard'))
            ->assertRedirect(route('admin.dashboard'));

        $this->actingAs($admin)
            ->post(route('admin.users.make-organizer', $attendee))
            ->assertRedirect();

        $this->assertDatabaseHas('users', [
            'id' => $attendee->id,
            'role' => 'organizer',
        ]);

        $this->actingAs($admin)
            ->post(route('events.store'), $this->eventData([
                'organizer_id' => $organizer->id,
                'status' => 'draft',
            ]))
            ->assertRedirect(route('events.index'));

        $this->assertDatabaseHas('events', [
            'title' => 'Test event',
            'organizer_id' => $organizer->id,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.users.index'))
            ->assertOk()
            ->assertSee('Reassign events first')
            ->assertSee('1 event assigned. Reassign them before changing this role or deleting the account.');
    }

    public function test_admin_dashboard_and_user_management_are_separate_pages(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $attendee = User::factory()->create(['role' => 'attendee']);

        $this->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Manage all events in the system')
            ->assertSee(route('admin.users.index'), false)
            ->assertDontSee('Search users');

        $this->actingAs($admin)
            ->get(route('admin.users.index'))
            ->assertOk()
            ->assertSee('User Management')
            ->assertSee($attendee->email)
            ->assertDontSee('Manage all events in the system');
    }

    public function test_admin_user_management_searches_and_filters_only_attendees_and_organizers(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $attendee = User::factory()->create([
            'name' => 'Avery Attendee',
            'email' => 'avery@example.test',
            'role' => 'attendee',
        ]);
        $organizer = User::factory()->create([
            'name' => 'Morgan Organizer',
            'email' => 'morgan@example.test',
            'role' => 'organizer',
        ]);
        $protectedAdmin = User::factory()->create([
            'name' => 'Protected Admin',
            'email' => 'protected@example.test',
            'role' => 'admin',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.users.index', ['user_search' => 'avery', 'user_role' => 'attendee']))
            ->assertOk()
            ->assertSee($attendee->name)
            ->assertDontSee($organizer->name)
            ->assertDontSee($protectedAdmin->name)
            ->assertSee('Admin accounts are protected; accounts with event registrations cannot be deleted.');
    }

    public function test_admin_only_sees_and_counts_attendees_after_email_verification(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $verifiedAttendee = User::factory()->create([
            'name' => 'Verified Attendee',
            'role' => 'attendee',
        ]);
        $unverifiedAttendee = User::factory()->unverified()->create([
            'name' => 'Pending Attendee',
            'role' => 'attendee',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertViewHas('attendeeCount', 1);

        $this->get(route('admin.users.index'))
            ->assertOk()
            ->assertSee($verifiedAttendee->email)
            ->assertDontSee($unverifiedAttendee->email)
            ->assertViewHas('attendeeCount', 1);
    }

    public function test_admin_cannot_change_another_admin_role(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $otherAdmin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->post(route('admin.users.make-organizer', $otherAdmin))
            ->assertSessionHas('error');

        $this->actingAs($admin)
            ->post(route('admin.users.remove-organizer', $otherAdmin))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('users', [
            'id' => $otherAdmin->id,
            'role' => 'admin',
        ]);
    }

    public function test_attendee_does_not_see_dashboard_sidebar(): void
    {
        $attendee = User::factory()->create(['role' => 'attendee']);

        $this->actingAs($attendee)
            ->get(route('registrations.index'))
            ->assertOk()
            ->assertDontSee('id="sidebar"', false)
            ->assertDontSee('Attendee Dashboard');
    }

    public function test_admin_scanner_links_are_bound_to_the_assigned_organizer(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $organizer = User::factory()->create(['role' => 'organizer']);
        $otherOrganizer = User::factory()->create(['role' => 'organizer']);
        $event = $this->createEvent($organizer);

        $this->actingAs($admin)
            ->from(route('admin.event.scanners', $event))
            ->post(route('admin.scanners.generate', $event), [
                'organizer_id' => $otherOrganizer->id,
                'expires_at' => now()->addDay()->format('Y-m-d H:i:s'),
            ])
            ->assertRedirect(route('admin.event.scanners', $event));

        $scannerLink = ScannerLink::firstOrFail();
        $this->assertSame($organizer->id, $scannerLink->organizer_id);

        $this->actingAs($organizer)->get($scannerLink->getScannerUrl())->assertOk();
        $this->actingAs($otherOrganizer)->get($scannerLink->getScannerUrl())->assertForbidden();

        $this->actingAs($admin)
            ->post(route('admin.users.remove-organizer', $organizer))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('users', [
            'id' => $organizer->id,
            'role' => 'organizer',
        ]);
    }

    public function test_festival_seeder_assigns_upcoming_events_to_the_configured_organizer(): void
    {
        $organizer = User::factory()->create(['role' => 'organizer']);
        config(['app.demo_organizer_email' => $organizer->email]);

        $this->seed(FestivalSeeder::class);

        $events = Event::where('organizer_id', $organizer->id)->get();

        $this->assertCount(10, $events);
        $this->assertTrue($events->every(fn (Event $event) => $event->start_date->isFuture()));

        $this->seed(FestivalSeeder::class);

        $this->assertSame(10, Event::where('organizer_id', $organizer->id)->count());
    }

    private function createEvent(User $organizer, string $title = 'Test event'): Event
    {
        return Event::create($this->eventData([
            'title' => $title,
            'organizer_id' => $organizer->id,
        ]));
    }

    private function eventData(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Test event',
            'description' => 'Event details',
            'start_date' => now()->addDays(10)->format('Y-m-d H:i:s'),
            'end_date' => now()->addDays(10)->addHours(4)->format('Y-m-d H:i:s'),
            'location' => 'Jakarta',
            'city' => 'Jakarta',
            'category' => 'music',
            'status' => 'published',
            'max_attendees' => 100,
            'is_featured' => false,
        ], $overrides);
    }
}
