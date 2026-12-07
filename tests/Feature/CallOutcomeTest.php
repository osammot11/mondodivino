<?php

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Enums\CallOutcome;
use App\Enums\FunnelStatus;
use App\Enums\TasteProfileStatus;
use App\Jobs\SendMetaConversionEvent;
use App\Jobs\SyncBookingToBrevo;
use App\Jobs\SyncCallOutcomeToBrevo;
use App\Models\Booking;
use App\Models\CalcomWebhookEvent;
use App\Models\HvcoLead;
use App\Models\TasteProfile;
use App\Services\BrevoClient;
use App\Services\CalcomWebhookProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CallOutcomeTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'team-key-0123456789abcdefghijkl';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config([
            'app.url' => 'http://localhost',
            'funnel.team_key' => self::KEY,
            'funnel.purchase_currency' => 'EUR',
            'services.meta.pixel_id' => '1234567890',
            'services.meta.access_token' => 'meta-secret-token',
            'services.brevo.api_key' => 'test-key',
            'services.brevo.list_id' => 42,
            'services.brevo.base_url' => 'https://api.brevo.test/v3',
        ]);
    }

    private function booking(bool $metaConsent = true): Booking
    {
        $lead = HvcoLead::create([
            'email' => 'reader@example.com', 'first_name' => 'Ava', 'phone' => '+1 555 123 4567',
            'landing_variant' => 'main', 'locale' => 'en_US', 'consent_text' => 'Approved consent.',
            'consent_at' => now(), 'funnel_status' => FunnelStatus::CallBooked,
            'meta_tracking_consented_at' => $metaConsent ? now() : null,
        ]);
        $profile = TasteProfile::create([
            'hvco_lead_id' => $lead->id, 'status' => TasteProfileStatus::Completed,
            'age_confirmed' => true, 'started_at' => now()->subMinute(), 'completed_at' => now(),
        ]);

        return Booking::create([
            'hvco_lead_id' => $lead->id, 'taste_profile_id' => $profile->id,
            'provider' => 'calcom', 'provider_booking_uid' => 'uid-1',
            'status' => BookingStatus::Booked, 'starts_at' => now()->subHour(),
            'timezone' => 'America/New_York', 'provider_updated_at' => now()->subDay(),
        ]);
    }

    public function test_page_requires_the_configured_key_and_loads_no_tracking(): void
    {
        $this->booking();

        $this->get('/team/calls/wrong-key')->assertNotFound();
        config(['funnel.team_key' => 'short']);
        $this->get('/team/calls/short')->assertNotFound();
        config(['funnel.team_key' => self::KEY]);

        $this->get('/team/calls/'.self::KEY)
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('Ava')
            ->assertSee('reader@example.com')
            ->assertSee('senza consenso chiamate/SMS')
            ->assertDontSee('meta-tracking.js');
    }

    public function test_purchase_sends_offer_and_purchase_once_to_meta_and_brevo(): void
    {
        Queue::fake();
        $booking = $this->booking();

        $this->post('/team/calls/'.self::KEY."/{$booking->id}", [
            'outcome' => 'purchased', 'purchase_value' => '640.50', 'currency' => 'EUR', 'order_reference' => '#1042',
        ])->assertRedirect();

        $booking->refresh();
        $this->assertSame(CallOutcome::Purchased, $booking->outcome);
        $this->assertSame('640.50', $booking->purchase_value);
        $this->assertNotNull($booking->offer_made_at);
        $this->assertSame(FunnelStatus::Customer, $booking->lead->fresh()->funnel_status);

        Queue::assertPushed(SendMetaConversionEvent::class, fn ($job) => $job->event['event_name'] === 'Purchase'
            && $job->event['event_id'] === "purchase_{$booking->id}"
            && $job->event['action_source'] === 'phone_call'
            && $job->event['custom_data']['value'] === 640.5
            && $job->event['custom_data']['currency'] === 'EUR'
            && $job->event['custom_data']['order_id'] === '#1042'
            && ! isset($job->event['user_data']['client_ip_address']));
        Queue::assertPushed(SendMetaConversionEvent::class, fn ($job) => $job->event['event_name'] === 'OfferMade');
        Queue::assertPushed(SyncCallOutcomeToBrevo::class, 2);

        // Correcting the amount must not send a second Purchase.
        $this->post('/team/calls/'.self::KEY."/{$booking->id}", [
            'outcome' => 'purchased', 'purchase_value' => '650', 'currency' => 'EUR',
        ])->assertRedirect();

        $this->assertSame('650.00', $booking->fresh()->purchase_value);
        Queue::assertPushed(SendMetaConversionEvent::class, 2);
        Queue::assertPushed(SyncCallOutcomeToBrevo::class, 2);
        $this->assertDatabaseCount('funnel_events', 2);
    }

    public function test_purchase_requires_an_amount(): void
    {
        Queue::fake();
        $booking = $this->booking();

        $this->post('/team/calls/'.self::KEY."/{$booking->id}", ['outcome' => 'purchased'])
            ->assertSessionHasErrors('purchase_value');
        Queue::assertNothingPushed();
    }

    public function test_offer_without_meta_consent_reaches_brevo_only(): void
    {
        Queue::fake();
        $booking = $this->booking(metaConsent: false);

        $this->post('/team/calls/'.self::KEY."/{$booking->id}", ['outcome' => 'offer_made', 'offer_value' => '480'])
            ->assertRedirect();

        $this->assertSame(FunnelStatus::OfferMade, $booking->lead->fresh()->funnel_status);
        Queue::assertNotPushed(SendMetaConversionEvent::class);
        Queue::assertPushed(SyncCallOutcomeToBrevo::class, fn ($job) => $job->eventName === 'offer_made');
    }

    public function test_manual_no_show_updates_booking_and_enters_brevo_recovery(): void
    {
        Queue::fake();
        $booking = $this->booking();

        $this->post('/team/calls/'.self::KEY."/{$booking->id}", ['outcome' => 'no_show'])->assertRedirect();

        $this->assertSame(BookingStatus::NoShow, $booking->fresh()->status);
        $this->assertSame(FunnelStatus::NoShow, $booking->lead->fresh()->funnel_status);
        Queue::assertPushed(SyncBookingToBrevo::class, fn ($job) => $job->eventName === 'call_no_show');
        Queue::assertNotPushed(SendMetaConversionEvent::class);
    }

    public function test_late_calcom_webhook_does_not_demote_a_customer(): void
    {
        Queue::fake();
        $booking = $this->booking();
        $this->post('/team/calls/'.self::KEY."/{$booking->id}", ['outcome' => 'purchased', 'purchase_value' => '500'])->assertRedirect();

        $event = CalcomWebhookEvent::create([
            'payload_hash' => str_repeat('a', 64), 'event_type' => 'MEETING_ENDED', 'booking_uid' => 'uid-1',
            'normalized_payload' => [
                'event_type' => 'MEETING_ENDED', 'booking_uid' => 'uid-1', 'event_timestamp' => now()->toIso8601String(),
                'event_type_id' => null, 'starts_at' => null, 'ends_at' => null, 'timezone' => null,
                'attendee_name' => null, 'attendee_email' => null, 'meeting_url' => null,
                'reschedule_url' => null, 'cancel_url' => null,
            ],
        ]);
        app(CalcomWebhookProcessor::class)->process($event->id);

        $this->assertSame(FunnelStatus::Customer, $booking->lead->fresh()->funnel_status);
    }

    public function test_brevo_outcome_sync_sends_attributes_and_event(): void
    {
        Http::fake(['https://api.brevo.test/v3/*' => Http::response([], 201)]);
        $booking = $this->booking();
        $booking->update(['outcome' => CallOutcome::Purchased, 'purchase_value' => 640, 'currency' => 'EUR', 'purchased_at' => now()]);
        $booking->lead->update(['funnel_status' => FunnelStatus::Customer]);

        app(BrevoClient::class)->syncCallOutcome($booking->fresh('lead'), 'purchase', 'outcome:purchase:1');

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/contacts')
            && $r['attributes']['FUNNEL_STATUS'] === 'CUSTOMER'
            && $r['attributes']['PURCHASE_VALUE'] === 640.0
            && $r['attributes']['PURCHASE_CURRENCY'] === 'EUR');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/events')
            && $r['event_name'] === 'purchase'
            && $r['event_properties']['value'] === 640.0);
    }
}
