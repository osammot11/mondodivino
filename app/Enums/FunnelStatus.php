<?php

namespace App\Enums;

enum FunnelStatus: string
{
    case HvcoLead = 'HVCO_LEAD';
    case TasteProfileComplete = 'TASTE_PROFILE_COMPLETE';
    case CallBooked = 'CALL_BOOKED';
    case CallCompleted = 'CALL_COMPLETED';
    case NoShow = 'NO_SHOW';
    case OfferMade = 'OFFER_MADE';
    case Customer = 'CUSTOMER';

    /**
     * Statuses set from the call outcome. Later call webhooks must not demote them.
     */
    public function isPostCall(): bool
    {
        return in_array($this, [self::OfferMade, self::Customer], true);
    }
}
