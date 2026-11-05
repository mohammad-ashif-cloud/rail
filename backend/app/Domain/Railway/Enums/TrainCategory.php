<?php

namespace App\Domain\Railway\Enums;

/**
 * Service category shown on the Live Radar. Independent of LocationType: the category says what kind
 * of train it is, never how reliable its position is.
 */
enum TrainCategory: string
{
    case VandeBharat = 'vande_bharat';
    case Rajdhani = 'rajdhani';
    case Shatabdi = 'shatabdi';
    case Duronto = 'duronto';
    case GaribRath = 'garib_rath';
    case SamparkKranti = 'sampark_kranti';
    case Superfast = 'superfast';
    case Express = 'express';
    case Passenger = 'passenger';
    /** A known service type outside the categories above (Jan Shatabdi, suburban, mountain railway). */
    case Other = 'other';
    /** No reliable metadata. */
    case Unknown = 'unknown';
}
