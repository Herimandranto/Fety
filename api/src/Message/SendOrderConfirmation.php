<?php

declare(strict_types=1);

namespace App\Message;

use Symfony\Component\Uid\Uuid;

/** E-mail the customer their paid order with the PDF tickets attached. */
final readonly class SendOrderConfirmation
{
    public function __construct(
        public Uuid $orderId,
    ) {
    }
}
