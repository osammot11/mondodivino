<?php

namespace App\Http\Controllers;

use App\Enums\CallOutcome;
use App\Models\Booking;
use App\Services\CallOutcomeRecorder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Private page where Luca records each call's outcome. Access is a long random
 * key in the URL (FUNNEL_TEAM_KEY); the page loads no tracking scripts.
 */
class TeamCallsController extends Controller
{
    public function index(Request $request, string $key): Response
    {
        $this->authorizeKey($key);

        $bookings = Booking::with('lead.tasteProfile')
            ->where(fn ($q) => $q->where('starts_at', '>=', now()->subDays(60))->orWhereNull('starts_at'))
            ->orderByDesc('starts_at')
            ->limit(200)
            ->get();

        return response()
            ->view('team.calls', [
                'bookings' => $bookings,
                'key' => $key,
                'outcomes' => CallOutcome::cases(),
                'currencies' => $this->currencies(),
                'defaultCurrency' => (string) config('funnel.purchase_currency', 'EUR'),
            ])
            ->header('X-Robots-Tag', 'noindex, nofollow')
            ->header('Referrer-Policy', 'no-referrer')
            ->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, string $key, Booking $booking, CallOutcomeRecorder $recorder): RedirectResponse
    {
        $this->authorizeKey($key);

        $data = $request->validate([
            'outcome' => ['required', Rule::enum(CallOutcome::class)],
            'offer_value' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'purchase_value' => ['nullable', 'required_if:outcome,purchased', 'numeric', 'min:0.01', 'max:100000'],
            'currency' => ['nullable', Rule::in($this->currencies())],
            'order_reference' => ['nullable', 'string', 'max:120'],
        ], [
            'purchase_value.required_if' => 'Inserisci l’importo dell’acquisto.',
        ]);

        $recorder->record($booking, $data);

        return redirect()
            ->to(route('team.calls.index', $key).'#booking-'.$booking->id)
            ->with('team_status', "Esito salvato per {$booking->lead->first_name}.");
    }

    private function authorizeKey(string $key): void
    {
        $expected = (string) config('funnel.team_key');
        abort_if(strlen($expected) < 24 || ! hash_equals($expected, $key), 404);
    }

    private function currencies(): array
    {
        return array_values(array_unique(['EUR', 'USD', (string) config('funnel.purchase_currency', 'EUR')]));
    }
}
