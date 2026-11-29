<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

class WhatsAppWebhookController extends Controller
{
    public function verify(Request $request): Response
    {
        // PHP normalizes dots in query parameter names to underscores.
        $mode = $request->query('hub_mode');
        $token = $request->query('hub_verify_token');
        $challenge = $request->query('hub_challenge');
        $expected = config('whatsapp.verify_token');

        abort_unless(
            is_string($expected) && $expected !== ''
            && $mode === 'subscribe'
            && is_string($token) && hash_equals($expected, $token)
            && is_string($challenge) && $challenge !== '',
            403
        );

        return response($challenge, 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
