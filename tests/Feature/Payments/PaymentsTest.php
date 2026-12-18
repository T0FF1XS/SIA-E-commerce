<?php

namespace Tests\Feature\Payments;

use App\Events\PaymentConfirmed;
use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaymentsTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    private function customer(): User
    {
        return User::where('email', 'customer@shop.test')->first();
    }

    private function onlinePayment(?User $user = null, string $reference = 'cs_test123'): Payment
    {
        $user ??= $this->customer();

        $order = Order::create([
            'user_id' => $user->id,
            'status' => Order::PENDING,
            'subtotal' => 500,
            'discount' => 0,
            'shipping_fee' => 150,
            'total' => 650,
            'payment_method' => 'online',
        ]);

        return Payment::create([
            'order_id' => $order->id,
            'method' => 'online',
            'status' => Payment::PENDING,
            'amount' => 650,
            'gateway_reference' => $reference,
            'checkout_url' => 'http://localhost:9000/pay/'.$reference,
        ]);
    }

    private function webhookBody(string $type, string $reference, float $amount = 650.0): string
    {
        return json_encode([
            'type' => $type,
            'data' => ['id' => $reference, 'reference' => 'PAY-1', 'amount' => $amount, 'status' => $type === 'checkout.paid' ? 'paid' : 'failed'],
        ]);
    }

    private function sign(string $body): string
    {
        return hash_hmac('sha256', $body, config('services.payment_gateway.webhook_secret'));
    }

    private function postWebhook(string $body, ?string $signature)
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

        if ($signature !== null) {
            $server['HTTP_X_MOCK_SIGNATURE'] = $signature;
        }

        return $this->call('POST', route('payments.webhook'), [], [], [], $server, $body);
    }

    public function test_online_checkout_creates_a_gateway_checkout_and_redirects_to_it(): void
    {
        Http::fake([
            '*/v1/checkouts' => Http::response([
                'id' => 'cs_fake123',
                'checkout_url' => 'http://localhost:9000/pay/cs_fake123',
                'status' => 'open',
            ], 201),
        ]);

        $customer = $this->customer();
        $product = Product::first();

        $this->actingAs($customer)->post(route('cart.add', $product), ['quantity' => 1]);

        $this->actingAs($customer)
            ->post(route('checkout.store'), ['payment_method' => 'online'])
            ->assertRedirect('http://localhost:9000/pay/cs_fake123');

        $order = Order::where('user_id', $customer->id)->firstOrFail();

        $this->assertSame(Order::PENDING, $order->status);
        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id,
            'method' => 'online',
            'status' => Payment::PENDING,
            'gateway_reference' => 'cs_fake123',
            'checkout_url' => 'http://localhost:9000/pay/cs_fake123',
        ]);

        Http::assertSentCount(1);
        Http::assertSent(function (HttpRequest $request) use ($order) {
            return str_ends_with($request->url(), '/v1/checkouts')
                && $request->hasHeader('Authorization', 'Bearer '.config('services.payment_gateway.secret'))
                && (float) $request['amount'] === (float) $order->total
                && $request['success_url'] === url('/payments/success')
                && $request['cancel_url'] === url('/payments/failed')
                && $request['webhook_url'] === url('/payments/webhook');
        });
    }

    public function test_online_checkout_keeps_the_order_when_the_gateway_is_down(): void
    {
        Http::fake(['*/v1/checkouts' => Http::response(['error' => 'down'], 500)]);

        $customer = $this->customer();

        $this->actingAs($customer)->post(route('cart.add', Product::first()), ['quantity' => 1]);

        $this->actingAs($customer)
            ->post(route('checkout.store'), ['payment_method' => 'online'])
            ->assertRedirect(route('orders.index'));

        $this->assertDatabaseHas('payments', [
            'method' => 'online',
            'status' => Payment::PENDING,
            'gateway_reference' => null,
        ]);
    }

    public function test_webhook_with_a_valid_signature_marks_the_payment_paid_and_fires_the_event(): void
    {
        Event::fake([PaymentConfirmed::class]);
        $payment = $this->onlinePayment();
        $body = $this->webhookBody('checkout.paid', 'cs_test123');

        $this->postWebhook($body, $this->sign($body))
            ->assertOk()
            ->assertJson(['received' => true]);

        $payment->refresh();
        $this->assertSame(Payment::PAID, $payment->status);
        $this->assertNotNull($payment->paid_at);

        Event::assertDispatchedTimes(PaymentConfirmed::class, 1);
        Event::assertDispatched(PaymentConfirmed::class, fn (PaymentConfirmed $event) => $event->payment->is($payment));
    }

    public function test_a_confirmed_payment_moves_the_order_to_paid(): void
    {
        $payment = $this->onlinePayment();
        $body = $this->webhookBody('checkout.paid', 'cs_test123');

        $this->postWebhook($body, $this->sign($body))->assertOk();

        $this->assertSame(Order::PAID, $payment->order->fresh()->status);
    }

    public function test_webhook_with_an_invalid_signature_is_rejected(): void
    {
        Event::fake([PaymentConfirmed::class]);
        $payment = $this->onlinePayment();
        $body = $this->webhookBody('checkout.paid', 'cs_test123');

        $this->postWebhook($body, 'not-the-real-signature')->assertUnauthorized();

        $this->assertSame(Payment::PENDING, $payment->fresh()->status);
        Event::assertNotDispatched(PaymentConfirmed::class);
    }

    public function test_webhook_without_a_signature_is_rejected(): void
    {
        Event::fake([PaymentConfirmed::class]);
        $payment = $this->onlinePayment();

        $this->postWebhook($this->webhookBody('checkout.paid', 'cs_test123'), null)->assertUnauthorized();

        $this->assertSame(Payment::PENDING, $payment->fresh()->status);
        Event::assertNotDispatched(PaymentConfirmed::class);
    }

    public function test_webhook_whose_body_was_changed_after_signing_is_rejected(): void
    {
        Event::fake([PaymentConfirmed::class]);
        $payment = $this->onlinePayment();
        $signature = $this->sign($this->webhookBody('checkout.failed', 'cs_test123'));

        $this->postWebhook($this->webhookBody('checkout.paid', 'cs_test123'), $signature)->assertUnauthorized();

        $this->assertSame(Payment::PENDING, $payment->fresh()->status);
        Event::assertNotDispatched(PaymentConfirmed::class);
    }

    public function test_a_repeated_webhook_updates_the_payment_only_once(): void
    {
        Event::fake([PaymentConfirmed::class]);
        $payment = $this->onlinePayment();
        $body = $this->webhookBody('checkout.paid', 'cs_test123');
        $signature = $this->sign($body);

        $this->postWebhook($body, $signature)->assertOk();
        $firstPaidAt = $payment->fresh()->paid_at;

        $this->travel(5)->minutes();

        $this->postWebhook($body, $signature)->assertOk();

        $payment->refresh();
        $this->assertSame(Payment::PAID, $payment->status);
        $this->assertTrue($firstPaidAt->equalTo($payment->paid_at));
        Event::assertDispatchedTimes(PaymentConfirmed::class, 1);
    }

    public function test_a_failed_webhook_marks_the_payment_failed_without_firing_the_event(): void
    {
        Event::fake([PaymentConfirmed::class]);
        $payment = $this->onlinePayment();
        $body = $this->webhookBody('checkout.failed', 'cs_test123');

        $this->postWebhook($body, $this->sign($body))->assertOk();

        $payment->refresh();
        $this->assertSame(Payment::FAILED, $payment->status);
        $this->assertNull($payment->paid_at);
        Event::assertNotDispatched(PaymentConfirmed::class);
    }

    public function test_a_finished_payment_is_not_changed_by_a_later_webhook(): void
    {
        Event::fake([PaymentConfirmed::class]);
        $payment = $this->onlinePayment();

        $failed = $this->webhookBody('checkout.failed', 'cs_test123');
        $this->postWebhook($failed, $this->sign($failed))->assertOk();

        $paid = $this->webhookBody('checkout.paid', 'cs_test123');
        $this->postWebhook($paid, $this->sign($paid))->assertOk();

        $this->assertSame(Payment::FAILED, $payment->fresh()->status);
        Event::assertNotDispatched(PaymentConfirmed::class);
    }

    public function test_a_webhook_for_an_unknown_checkout_is_acknowledged_and_ignored(): void
    {
        Event::fake([PaymentConfirmed::class]);
        $body = $this->webhookBody('checkout.paid', 'cs_does_not_exist');

        $this->postWebhook($body, $this->sign($body))->assertOk();

        Event::assertNotDispatched(PaymentConfirmed::class);
    }

    public function test_success_page_shows_the_order_number_and_status(): void
    {
        $payment = $this->onlinePayment();
        $payment->update(['status' => Payment::PAID, 'paid_at' => now()]);

        $this->actingAs($this->customer())
            ->get(route('payments.success', ['checkout_id' => 'cs_test123']))
            ->assertOk()
            ->assertSee($payment->order->number())
            ->assertSee('Paid')
            ->assertSee('₱650.00');
    }

    public function test_failed_page_shows_the_order_number_and_status(): void
    {
        $payment = $this->onlinePayment();
        $payment->update(['status' => Payment::FAILED]);

        $this->actingAs($this->customer())
            ->get(route('payments.failed', ['checkout_id' => 'cs_test123']))
            ->assertOk()
            ->assertSee($payment->order->number())
            ->assertSee('Failed')
            ->assertSee('did not go through');
    }

    public function test_return_pages_do_not_show_another_customers_payment(): void
    {
        $this->onlinePayment();
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->get(route('payments.success', ['checkout_id' => 'cs_test123']))->assertNotFound();
        $this->actingAs($stranger)->get(route('payments.failed', ['checkout_id' => 'cs_test123']))->assertNotFound();
    }

    public function test_return_pages_without_a_known_checkout_do_not_leak_other_payments(): void
    {
        $customer = $this->customer();
        $order = Order::create([
            'user_id' => $customer->id,
            'status' => Order::PENDING,
            'subtotal' => 100,
            'total' => 250,
            'payment_method' => 'cod',
        ]);
        Payment::create(['order_id' => $order->id, 'method' => 'cod', 'status' => Payment::PENDING, 'amount' => 250]);

        $this->actingAs($customer)->get(route('payments.success'))->assertRedirect(route('orders.index'));
        $this->actingAs($customer)->get(route('payments.failed', ['checkout_id' => 'cs_unknown']))->assertNotFound();
    }

    public function test_guests_are_sent_to_login_from_the_return_pages(): void
    {
        $this->get(route('payments.success', ['checkout_id' => 'cs_test123']))->assertRedirect(route('login'));
        $this->get(route('payments.failed', ['checkout_id' => 'cs_test123']))->assertRedirect(route('login'));
    }
}
