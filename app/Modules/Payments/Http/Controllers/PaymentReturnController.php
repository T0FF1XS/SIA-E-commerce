<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Payments\Models\Payment;
use Illuminate\Http\Request;

class PaymentReturnController extends Controller
{
    public function success(Request $request)
    {
        return $this->show($request, 'payments::success');
    }

    public function failed(Request $request)
    {
        return $this->show($request, 'payments::failed');
    }

    private function show(Request $request, string $view)
    {
        $reference = (string) $request->query('checkout_id', '');

        if ($reference === '') {
            return redirect()->route('orders.index')->with('error', 'We could not find that payment.');
        }

        $payment = Payment::with('order')->where('gateway_reference', $reference)->first();

        abort_unless($payment && $payment->order && $payment->order->user_id === $request->user()->id, 404);

        return view($view, ['payment' => $payment, 'order' => $payment->order]);
    }
}
