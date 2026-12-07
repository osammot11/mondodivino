<!doctype html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Call e esiti | MondoDiVino</title>
    <style>
        :root { --wine:#6B1E2B; --ink:#211A17; --line:#E2D8CB; --cream:#F6F1EA; --ok:#2F5D3A; }
        * { box-sizing:border-box; }
        body { margin:0; font:15px/1.45 -apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif; color:var(--ink); background:var(--cream); }
        header { background:var(--wine); color:#fff; padding:18px 20px; }
        header h1 { margin:0; font-size:20px; }
        header p { margin:4px 0 0; opacity:.85; font-size:13px; }
        main { max-width:860px; margin:0 auto; padding:16px; }
        .flash { background:#E4F0E6; border:1px solid #B9D6BF; padding:10px 14px; margin-bottom:14px; }
        .errors { background:#F7E3E3; border:1px solid #E2B5B5; padding:10px 14px; margin-bottom:14px; }
        .card { background:#fff; border:1px solid var(--line); margin-bottom:14px; padding:16px; scroll-margin-top:12px; }
        .top { display:flex; justify-content:space-between; gap:12px; flex-wrap:wrap; }
        .name { font-weight:700; font-size:17px; }
        .when { font-size:13px; color:#5B514B; }
        .badge { display:inline-block; font-size:11px; font-weight:700; letter-spacing:.04em; text-transform:uppercase; padding:3px 8px; border-radius:99px; background:#EEE6DA; }
        .badge--purchased { background:#DCEFE0; color:var(--ok); }
        .badge--offer_made { background:#FBEBD0; color:#7A4E0B; }
        .badge--no_show, .badge--not_interested { background:#F1E1E1; color:var(--wine); }
        dl { display:grid; grid-template-columns:repeat(auto-fit,minmax(180px,1fr)); gap:6px 16px; margin:12px 0; font-size:13.5px; }
        dt { font-size:11px; text-transform:uppercase; letter-spacing:.05em; color:#7A6F67; }
        dd { margin:0; word-break:break-word; }
        form { display:grid; grid-template-columns:repeat(auto-fit,minmax(150px,1fr)); gap:10px; border-top:1px solid var(--line); padding-top:12px; }
        label { display:grid; gap:4px; font-size:12px; color:#5B514B; }
        input, select { font:inherit; padding:8px 10px; border:1px solid #CFC3B4; background:#fff; width:100%; }
        button { font:inherit; font-weight:700; background:var(--wine); color:#fff; border:0; padding:10px 14px; cursor:pointer; align-self:end; }
        .empty { text-align:center; padding:40px 0; color:#7A6F67; }
        .consent-no { color:var(--wine); font-weight:600; }
    </style>
</head>
<body>
<header>
    <h1>Call e esiti</h1>
    <p>Dopo ogni call segna l’esito. Offerta e acquisto vengono inviati una sola volta a Meta e Brevo. Puoi correggere gli importi in seguito, ma l’acquisto non verrà inviato una seconda volta.</p>
</header>
<main>
    @if(session('team_status'))<div class="flash">{{ session('team_status') }}</div>@endif
    @if($errors->any())<div class="errors">{{ $errors->first() }}</div>@endif

    @forelse($bookings as $booking)
        @php
            $lead = $booking->lead;
            $profile = $lead->tasteProfile;
            $phone = $profile?->mobile_phone ?: $lead->phone;
            $canCall = $profile?->mobile_phone ? (bool) $profile->sms_consent : $lead->hasPhoneContactConsent();
            $rome = $booking->starts_at?->setTimezone('Europe/Rome');
            $local = $booking->starts_at && $booking->timezone ? $booking->starts_at->setTimezone($booking->timezone) : null;
        @endphp
        <article class="card" id="booking-{{ $booking->id }}">
            <div class="top">
                <div>
                    <div class="name">{{ trim($lead->first_name.' '.($profile?->last_name ?? '')) }}</div>
                    <div class="when">
                        @if($rome){{ $rome->format('d/m/Y H:i') }} ora italiana @if($local)· {{ $local->format('g:i A') }} {{ $booking->timezone }}@endif @else Data non disponibile @endif
                        · {{ $booking->status->value }}
                    </div>
                </div>
                <div>
                    @if($booking->outcome)
                        <span class="badge badge--{{ $booking->outcome->value }}">{{ $booking->outcome->label() }}</span>
                    @else
                        <span class="badge">Da segnare</span>
                    @endif
                </div>
            </div>
            <dl>
                <div><dt>Email</dt><dd>{{ $lead->email }}</dd></div>
                <div><dt>Telefono</dt><dd>@if($phone)<a href="tel:{{ preg_replace('/[^0-9+]/', '', $phone) }}">{{ $phone }}</a> @if($canCall)· consenso chiamate/SMS ✓@else· <span class="consent-no">senza consenso chiamate/SMS</span>@endif @else — @endif</dd></div>
                <div><dt>Stato USA</dt><dd>{{ $profile?->state ?? '—' }}</dd></div>
                <div><dt>Budget set</dt><dd>{{ $profile?->set_budget ?? '—' }}</dd></div>
                @if($booking->purchase_value !== null)
                    <div><dt>Acquisto</dt><dd>{{ $booking->purchase_value }} {{ $booking->currency }} @if($booking->order_reference)· {{ $booking->order_reference }}@endif</dd></div>
                @elseif($booking->offer_value !== null)
                    <div><dt>Offerta</dt><dd>{{ $booking->offer_value }} {{ $booking->currency }}</dd></div>
                @endif
            </dl>
            <form method="post" action="{{ route('team.calls.store', [$key, $booking]) }}">
                @csrf
                <label>Esito
                    <select name="outcome" required>
                        <option value="" disabled @selected(! $booking->outcome)>Scegli…</option>
                        @foreach($outcomes as $outcome)
                            <option value="{{ $outcome->value }}" @selected($booking->outcome === $outcome)>{{ $outcome->label() }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Valore offerta
                    <input name="offer_value" type="number" step="0.01" min="0" inputmode="decimal" value="{{ $booking->offer_value }}">
                </label>
                <label>Importo acquisto
                    <input name="purchase_value" type="number" step="0.01" min="0" inputmode="decimal" value="{{ $booking->purchase_value }}">
                </label>
                <label>Valuta
                    <select name="currency">
                        @foreach($currencies as $currency)
                            <option value="{{ $currency }}" @selected(($booking->currency ?? $defaultCurrency) === $currency)>{{ $currency }}</option>
                        @endforeach
                    </select>
                </label>
                <label>N. ordine (facoltativo)
                    <input name="order_reference" type="text" maxlength="120" value="{{ $booking->order_reference }}">
                </label>
                <button type="submit">Salva esito</button>
            </form>
        </article>
    @empty
        <p class="empty">Nessuna call negli ultimi 60 giorni.</p>
    @endforelse
</main>
</body>
</html>
