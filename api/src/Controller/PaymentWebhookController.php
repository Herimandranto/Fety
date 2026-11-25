<?php

declare(strict_types=1);

namespace App\Controller;

use App\Payment\InvalidWebhook;
use App\Payment\PaymentGateways;
use App\Payment\PaymentInbox;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Server-to-server notifications from payment providers.
 *
 * Plain controller rather than an API Platform operation: the signature is
 * computed on the RAW body, which must reach the verifier byte for byte.
 * Public route (no JWT): authenticity comes from the signature.
 */
final class PaymentWebhookController extends AbstractController
{
    #[Route('/api/webhooks/{provider}', name: 'api_payment_webhook', requirements: ['provider' => '[a-z]+'], methods: ['POST'])]
    public function __invoke(string $provider, Request $request, PaymentGateways $gateways, PaymentInbox $inbox, LoggerInterface $logger): JsonResponse
    {
        if (!$gateways->has($provider)) {
            throw new NotFoundHttpException();
        }

        try {
            $notification = $gateways->get($provider)->parseWebhook($request);
        } catch (InvalidWebhook $e) {
            $logger->warning('Rejected {provider} webhook: {reason}', ['provider' => $provider, 'reason' => $e->getMessage()]);

            throw new BadRequestHttpException('Invalid signature.', $e);
        }

        if (null === $notification) {
            return $this->json(['received' => true, 'ignored' => true]);
        }

        // 200 for duplicates too: the provider must stop retrying.
        $isNew = $inbox->receive($notification);

        return $this->json(['received' => true, 'duplicate' => !$isNew]);
    }
}
