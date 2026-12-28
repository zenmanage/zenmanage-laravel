<?php

declare(strict_types=1);

namespace Zenmanage\Laravel\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Zenmanage\Exception\ZenmanageException;
use Zenmanage\Laravel\Contracts\Client;
use Zenmanage\Laravel\Webhook\SignatureVerifier;

/**
 * Handles incoming Zenmanage environment webhook requests by refreshing
 * cached flag rules, so changes propagate immediately instead of waiting
 * for the cache TTL to lapse.
 */
class WebhookController
{
    public function __construct(
        private Client $client,
        private string $secret
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        if ('' === $this->secret) {
            return new JsonResponse(['message' => 'Webhook secret is not configured.'], 500);
        }

        $signatureHeader = $request->header('X-Zenmanage-Signature', '');
        $signature = '';
        if (true === is_string($signatureHeader)) {
            $signature = $signatureHeader;
        }

        if (false === SignatureVerifier::verify((string) $request->getContent(), $signature, $this->secret)) {
            return new JsonResponse(['message' => 'Invalid signature.'], 401);
        }

        try {
            $this->client->refreshRules();
        } catch (ZenmanageException) {
            // The API can't be reached, or the cache can't be written. Either way other requests still get the old rules,
            // so answer with an error for Zenmanage to retry the delivery.
            return new JsonResponse(['message' => 'Flag rules could not be refreshed.'], 503);
        }

        return new JsonResponse(['message' => 'Flag rules refreshed.'], 200);
    }
}
