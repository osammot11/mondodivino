<?php

namespace App\Enums;

enum CallOutcome: string
{
    case OfferMade = 'offer_made';
    case Purchased = 'purchased';
    case NotInterested = 'not_interested';
    case NoShow = 'no_show';

    public function label(): string
    {
        return match ($this) {
            self::OfferMade => 'Offerta fatta',
            self::Purchased => 'Ha acquistato',
            self::NotInterested => 'Non interessato',
            self::NoShow => 'Non si è presentato',
        };
    }
}
