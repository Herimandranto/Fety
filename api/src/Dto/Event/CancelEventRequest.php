<?php

declare(strict_types=1);

namespace App\Dto\Event;

use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/events/{id}/cancel. The reason is shown to ticket holders.
 *
 * Needs its own serialization group: the Event resource's default
 * denormalization group ("event:write") would otherwise filter it out.
 */
final readonly class CancelEventRequest
{
    public function __construct(
        #[Groups(['event:cancel'])]
        #[Assert\NotBlank(message: 'Indiquez la raison de l\'annulation : elle sera communiquée aux participants.')]
        #[Assert\Length(min: 5, max: 500)]
        public string $reason = '',
    ) {
    }
}
