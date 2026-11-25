<?php

declare(strict_types=1);

namespace App\Ticketing;

/**
 * What the door staff's scanner shows. Each case maps to its own HTTP status
 * so a scanner app can colour the screen from the status code alone.
 */
enum ScanResult: string
{
    case Admitted = 'admitted';
    case AlreadyUsed = 'already_used';
    case Cancelled = 'cancelled';
    /** Genuine ticket, but for another event (or another date of a tour). */
    case WrongEvent = 'wrong_event';
    case Unknown = 'unknown';

    public function httpStatus(): int
    {
        return match ($this) {
            self::Admitted => 200,
            self::AlreadyUsed, self::Cancelled => 409,
            self::WrongEvent => 422,
            self::Unknown => 404,
        };
    }

    public function message(): string
    {
        return match ($this) {
            self::Admitted => 'Entrée validée.',
            self::AlreadyUsed => 'Billet DÉJÀ UTILISÉ.',
            self::Cancelled => 'Billet annulé (commande remboursée ou événement annulé).',
            self::WrongEvent => 'Billet valide mais pour un autre événement.',
            self::Unknown => 'Billet inconnu.',
        };
    }
}
