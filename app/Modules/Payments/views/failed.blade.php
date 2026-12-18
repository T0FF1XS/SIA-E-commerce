@extends('layouts.app')

@section('title', 'Payment result')

@section('content')
<h1 class="text-2xl font-bold mb-6">Payment not completed</h1>

<div class="bg-white rounded shadow p-6 max-w-lg">
    <dl class="text-sm space-y-3">
        <div class="flex justify-between"><dt class="text-gray-500">Order number</dt><dd class="font-medium">{{ $order->number() }}</dd></div>
        <div class="flex justify-between"><dt class="text-gray-500">Amount</dt><dd class="font-medium">₱{{ number_format($payment->amount, 2) }}</dd></div>
        <div class="flex justify-between"><dt class="text-gray-500">Payment status</dt><dd class="font-medium">{{ ucfirst($payment->status) }}</dd></div>
        <div class="flex justify-between"><dt class="text-gray-500">Order status</dt><dd class="font-medium">{{ ucfirst($order->status) }}</dd></div>
    </dl>

    @if ($payment->status === 'paid')
        <p class="mt-6 text-sm text-green-700">This payment was actually confirmed, so no further action is needed.</p>
    @else
        <p class="mt-6 text-sm text-red-700">Your payment did not go through and you were not charged. Your order is still saved as pending.</p>
    @endif

    <div class="mt-6 flex gap-3">
        <a href="{{ route('orders.index') }}" class="bg-gray-900 text-white rounded px-4 py-2 text-sm">View my orders</a>
        <a href="{{ route('catalog.index') }}" class="border rounded px-4 py-2 text-sm">Continue shopping</a>
    </div>
</div>
@endsection
