<?php

declare(strict_types=1);

namespace App\Dto\Ticket;

use Symfony\Component\Validator\Constraints as Assert;

/** Body of POST /api/events/{id}/scan: the content of the QR code (or the typed code). */
final readonly class ScanTicketRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 64)]
        public string $code = '',
    ) {
    }
}
