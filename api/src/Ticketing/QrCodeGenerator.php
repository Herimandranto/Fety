<?php

declare(strict_types=1);

namespace App\Ticketing;

use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;

/**
 * The QR code holds the ticket code only (80 random bits): nothing personal,
 * nothing to tamper with — the scanner asks the server whether it is valid.
 */
final readonly class QrCodeGenerator
{
    public function dataUri(string $content, int $size = 280): string
    {
        // Medium correction: still readable on a cracked phone screen or a creased printout.
        $qrCode = new QrCode(data: $content, errorCorrectionLevel: ErrorCorrectionLevel::Medium, size: $size, margin: 8);

        return (new PngWriter())->write($qrCode)->getDataUri();
    }
}
