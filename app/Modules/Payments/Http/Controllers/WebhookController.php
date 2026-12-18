<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Contracts\PaymentServiceInterface;
use App\Http\Controllers\Controller;
use App\Modules\Payments\Gateway\GatewayClient;
use Illuminate\Http\Request;

class WebhookController extends Controller
{
    public function __invoke(Request $request, PaymentServiceInterface $payments, GatewayClient $gateway)
    {
        $signature = (string) $request->header('X-Mock-Signature', '');

        if (! hash_equals($gateway->expectedSignature($request->getContent()), $signature)) {
            return response()->json(['error' => 'Invalid signature'], 401);
        }

        $payments->handleWebhook($request->json()->all());

        return response()->json(['received' => true]);
    }
}
