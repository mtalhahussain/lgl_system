<?php

namespace App\Http\Controllers;

use App\Services\WhatsAppStatusService;
use App\Support\WhatsAppProfile;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class WhatsAppWebhookController extends Controller
{
    /**
     * Meta "messages" events. Only accepted with a valid X-Hub-Signature-256 (HMAC-SHA256 of the raw body
     * with WHATSAPP_APP_SECRET or a branch account's secret from WHATSAPP_BRANCH_APP_SECRETS); without a
     * configured secret every POST is refused. Statuses match our messages by Meta id, whichever account sent them.
     */
    public function receive(Request $request, WhatsAppStatusService $statuses): Response
    {
        $signature = (string) $request->header('X-Hub-Signature-256', '');
        $body = $request->getContent();
        $valid = false;
        foreach (WhatsAppProfile::webhookSecrets() as $secret) {
            $valid = $valid || (str_starts_with($signature, 'sha256=') && hash_equals(hash_hmac('sha256', $body, $secret), substr($signature, 7)));
        }
        abort_unless($valid, 403);

        $payload = json_decode($body, true);
        if (is_array($payload) && ($payload['object'] ?? null) === 'whatsapp_business_account') {
            $statuses->applyPayload($payload);
        }

        // Always 200 for a genuine call, otherwise Meta keeps retrying for days.
        return response('OK', 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    public function verify(Request $request): Response
    {
        // PHP normalizes dots in query parameter names to underscores.
        $mode = $request->query('hub_mode');
        $token = $request->query('hub_verify_token');
        $challenge = $request->query('hub_challenge');
        $matches = is_string($token) && collect(WhatsAppProfile::verifyTokens())->contains(fn ($expected) => hash_equals($expected, $token));

        abort_unless(
            $matches
            && $mode === 'subscribe'
            && is_string($challenge) && $challenge !== '',
            403
        );

        return response($challenge, 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
