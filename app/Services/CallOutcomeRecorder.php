<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Enums\CallOutcome;
use App\Enums\FunnelStatus;
use App\Jobs\SyncBookingToBrevo;
use App\Jobs\SyncCallOutcomeToBrevo;
use App\Models\Booking;
use App\Models\FunnelEvent;
use Illuminate\Support\Facades\DB;

/**
 * Records what happened on a call (offer made, purchase, not interested, no-show)
 * and sends each milestone once to Brevo and Meta.
 *
 * Meta and Brevo events are keyed by booking, so editing an amount later updates
 * the local record without sending a second Purchase.
 */
class CallOutcomeRecorder
{
    public function __construct(private readonly MetaTracking $metaTracking) {}

    /**
     * @param  array{outcome: string, offer_value?: ?string, purchase_value?: ?string, currency?: ?string, order_reference?: ?string}  $data
     */
    public function record(Booking $booking, array $data): void
    {
        $outcome = CallOutcome::from($data['outcome']);
        $queued = [];

        DB::transaction(function () use ($booking, $data, $outcome, &$queued): void {
            $booking = Booking::with('lead')->whereKey($booking->id)->lockForUpdate()->firstOrFail();
            $lead = $booking->lead;
            $now = now();
            $currency = strtoupper((string) ($data['currency'] ?? '')) ?: (string) config('funnel.purchase_currency', 'EUR');

            $booking->fill([
                'outcome' => $outcome,
                'currency' => $currency,
                'outcome_recorded_at' => $now,
            ]);
            if (array_key_exists('offer_value', $data)) {
                $booking->offer_value = $data['offer_value'] !== null && $data['offer_value'] !== '' ? $data['offer_value'] : null;
            }

            if (in_array($outcome, [CallOutcome::OfferMade, CallOutcome::Purchased], true)) {
                $booking->offer_made_at ??= $now;
            }
            if ($outcome === CallOutcome::Purchased) {
                $booking->purchase_value = $data['purchase_value'];
                $booking->offer_value ??= $data['purchase_value'];
                $booking->order_reference = $data['order_reference'] ?? $booking->order_reference;
                $booking->purchased_at ??= $now;
            }
            if ($outcome === CallOutcome::NoShow && $booking->status !== BookingStatus::NoShow) {
                $booking->status = BookingStatus::NoShow;
                $booking->no_show_at = $now;
                if ($this->firstTime("manual:no_show:{$booking->id}", $lead->id, 'call_no_show', $booking)) {
                    $queued[] = ['booking', 'call_no_show', "manual:no_show:{$booking->id}"];
                }
            }
            $booking->save();

            $status = match ($outcome) {
                CallOutcome::Purchased => FunnelStatus::Customer,
                CallOutcome::OfferMade => FunnelStatus::OfferMade,
                CallOutcome::NoShow => FunnelStatus::NoShow,
                CallOutcome::NotInterested => FunnelStatus::CallCompleted,
            };
            if ($lead->funnel_status !== FunnelStatus::Customer) {
                $lead->update(['funnel_status' => $status]);
            }

            if ($booking->offer_made_at && $this->firstTime("outcome:offer:{$booking->id}", $lead->id, 'offer_made', $booking)) {
                $queued[] = ['outcome', 'offer_made', "outcome:offer:{$booking->id}"];
                $queued[] = ['meta', 'OfferMade', "offer_{$booking->id}"];
            }
            if ($booking->purchased_at && $this->firstTime("outcome:purchase:{$booking->id}", $lead->id, 'purchase', $booking)) {
                $queued[] = ['outcome', 'purchase', "outcome:purchase:{$booking->id}"];
                $queued[] = ['meta', 'Purchase', "purchase_{$booking->id}"];
            }
        });

        $booking = Booking::with('lead.tasteProfile')->findOrFail($booking->id);
        foreach ($queued as [$kind, $name, $key]) {
            match ($kind) {
                'booking' => SyncBookingToBrevo::dispatch($booking->id, $name, $key),
                'outcome' => SyncCallOutcomeToBrevo::dispatch($booking->id, $name, $key),
                'meta' => $this->sendMeta($booking, $name, $key),
            };
        }
    }

    private function firstTime(string $key, int $leadId, string $name, Booking $booking): bool
    {
        return FunnelEvent::firstOrCreate(['event_key' => $key], [
            'hvco_lead_id' => $leadId,
            'name' => $name,
            'metadata' => array_filter([
                'booking_id' => $booking->id,
                'value' => $name === 'purchase' ? $booking->purchase_value : $booking->offer_value,
                'currency' => $booking->currency,
            ], fn ($v) => $v !== null),
            'occurred_at' => now(),
        ])->wasRecentlyCreated;
    }

    private function sendMeta(Booking $booking, string $eventName, string $eventId): void
    {
        $purchase = $eventName === 'Purchase';
        $value = $purchase ? $booking->purchase_value : $booking->offer_value;

        $this->metaTracking->trackForLead(
            $booking->lead,
            $eventName,
            $eventId,
            array_filter([
                'content_name' => 'Italian Wine Set',
                'content_category' => 'Private Italian Wine Selection Session',
                'value' => $value !== null ? (float) $value : null,
                'currency' => $value !== null ? $booking->currency : null,
                'order_id' => $purchase ? $booking->order_reference : null,
            ], fn ($v) => $v !== null),
            url('/private-session'),
            ($purchase ? $booking->purchased_at : $booking->offer_made_at)?->timestamp,
            'phone_call',
        );
    }
}
