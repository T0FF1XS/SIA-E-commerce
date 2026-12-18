<?php

namespace App\Modules\Payments\Services;

use App\Contracts\PaymentServiceInterface;
use App\Events\PaymentConfirmed;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Gateway\GatewayClient;
use App\Modules\Payments\Models\Payment;
use Illuminate\Support\Facades\Log;
use Throwable;

class PaymentService implements PaymentServiceInterface
{
    private const WEBHOOK_STATUSES = [
        'checkout.paid' => Payment::PAID,
        'checkout.failed' => Payment::FAILED,
    ];

    public function __construct(private GatewayClient $gateway) {}

    public function createPayment(Order $order, string $method): Payment
    {
        $payment = Payment::create([
            'order_id' => $order->id,
            'method' => $method,
            'status' => Payment::PENDING,
            'amount' => $order->total,
        ]);

        if ($method === 'online') {
            try {
                $checkout = $this->gateway->createCheckout($payment);

                $payment->update([
                    'gateway_reference' => $checkout['id'],
                    'checkout_url' => $checkout['checkout_url'],
                ]);
            } catch (Throwable $e) {
                Log::warning('Could not create checkout', ['payment' => $payment->id, 'error' => $e->getMessage()]);
            }
        }

        return $payment;
    }

    public function handleWebhook(array $payload): void
    {
        $reference = $payload['data']['id'] ?? null;
        $status = self::WEBHOOK_STATUSES[$payload['type'] ?? ''] ?? null;

        if (! is_string($reference) || $reference === '' || $status === null) {
            Log::warning('Ignored malformed payment webhook', $payload);

            return;
        }

        $payment = Payment::where('gateway_reference', $reference)->first();

        if (! $payment) {
            Log::warning('Payment webhook for unknown checkout', ['reference' => $reference]);

            return;
        }

        $updated = Payment::whereKey($payment->id)
            ->where('status', Payment::PENDING)
            ->update([
                'status' => $status,
                'paid_at' => $status === Payment::PAID ? now() : null,
            ]);

        if ($updated === 0) {
            return;
        }

        if ($status === Payment::PAID) {
            PaymentConfirmed::dispatch($payment->refresh());
        }
    }
}
