<?php

use App\Models\Order;
use App\Models\RechargePackage;
use App\Models\TempOrder;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;

function createRazorpayTestUser(): User
{
    $user = User::factory()->create(['phone' => '9999999999']);
    $user->assignRole(Role::findOrCreate('User', 'web'));
    $user->ensureWallet()->update(['balance' => 0]);

    config([
        'services.razorpay.key_id' => 'rzp_test_key',
        'services.razorpay.key_secret' => 'test_secret',
        'services.razorpay.webhook_secret' => 'whsec_test',
    ]);

    return $user;
}

function createRazorpayTestPackage(): RechargePackage
{
    return RechargePackage::create([
        'amount' => 100,
        'bonus_amount' => 20,
        'type' => 'regular',
    ]);
}

test('razorpay create-order creates a pending temp order with GST-inclusive paise amount', function () {
    $user = createRazorpayTestUser();
    $package = createRazorpayTestPackage();

    Http::fake([
        'https://api.razorpay.com/*' => Http::response(['id' => 'order_TEST123'], 200),
    ]);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/user/razorpay/create-order', ['package_id' => $package->id])
        ->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('key', 'rzp_test_key')
        ->assertJsonPath('order_id', 'order_TEST123')
        ->assertJsonPath('amount', 11800) // ₹100 + 18% GST = ₹118.00
        ->assertJsonPath('currency', 'INR')
        ->assertJsonPath('temp_order_id', TempOrder::first()->id);

    Http::assertSent(fn ($request) => $request['amount'] === 11800 && $request['currency'] === 'INR');

    $tempOrder = TempOrder::firstOrFail();
    expect($tempOrder->status)->toBe('pending')
        ->and($tempOrder->payment_gateway)->toBe('razorpay')
        ->and($tempOrder->transaction_ref)->toBe('order_TEST123')
        ->and((float) $tempOrder->payable_amount)->toBe(118.0);
});

test('razorpay create-order fails when credentials are not configured', function () {
    $user = createRazorpayTestUser();
    $package = createRazorpayTestPackage();

    config([
        'services.razorpay.key_id' => '',
        'services.razorpay.key_secret' => '',
    ]);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/user/razorpay/create-order', ['package_id' => $package->id])
        ->assertStatus(500)
        ->assertJsonPath('status', 'error');

    expect(TempOrder::count())->toBe(0);
});

test('razorpay verify credits wallet once and is idempotent on retry', function () {
    $user = createRazorpayTestUser();
    $package = createRazorpayTestPackage();

    $tempOrder = TempOrder::create([
        'user_id' => $user->id,
        'phone' => '9999999999',
        'recharge_package_id' => $package->id,
        'amount' => 100,
        'bonus_amount' => 20,
        'payable_amount' => 118,
        'status' => 'pending',
        'payment_gateway' => 'razorpay',
        'transaction_ref' => 'order_TEST123',
    ]);

    $signature = hash_hmac('sha256', 'order_TEST123|pay_TEST123', 'test_secret');

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/api/user/razorpay/verify', [
            'temp_order_id' => $tempOrder->id,
            'razorpay_order_id' => 'order_TEST123',
            'razorpay_payment_id' => 'pay_TEST123',
            'razorpay_signature' => $signature,
        ])
        ->assertOk()
        ->assertJsonPath('status', 'success');

    expect((float) $response->json('wallet_balance'))->toBe(120.0) // amount + bonus (GST excluded)
        ->and((float) $user->wallet->fresh()->balance)->toBe(120.0)
        ->and($tempOrder->fresh()->status)->toBe('success')
        ->and(Order::count())->toBe(1)
        ->and(Order::first()->transaction_ref)->toBe('pay_TEST123')
        ->and(Order::first()->payment_gateway)->toBe('razorpay')
        ->and($user->wallet->transactions()->where('type', 'recharge')->count())->toBe(1);

    // Retry (e.g. webhook + SDK verify racing) must not double-credit.
    $this->postJson('/api/user/razorpay/verify', [
        'temp_order_id' => $tempOrder->id,
        'razorpay_order_id' => 'order_TEST123',
        'razorpay_payment_id' => 'pay_TEST123',
        'razorpay_signature' => $signature,
    ])
        ->assertOk()
        ->assertJsonPath('message', 'Payment verified! Your wallet has been credited.');

    expect((float) $user->wallet->fresh()->balance)->toBe(120.0)
        ->and(Order::count())->toBe(1);
});

test('razorpay verify rejects an invalid signature and marks the temp order failed', function () {
    $user = createRazorpayTestUser();
    $package = createRazorpayTestPackage();

    $tempOrder = TempOrder::create([
        'user_id' => $user->id,
        'phone' => '9999999999',
        'recharge_package_id' => $package->id,
        'amount' => 100,
        'bonus_amount' => 20,
        'payable_amount' => 118,
        'status' => 'pending',
        'payment_gateway' => 'razorpay',
        'transaction_ref' => 'order_TEST123',
    ]);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/user/razorpay/verify', [
            'razorpay_order_id' => 'order_TEST123',
            'razorpay_payment_id' => 'pay_TEST123',
            'razorpay_signature' => 'invalid-signature',
        ])
        ->assertStatus(422)
        ->assertJsonPath('message', 'Invalid payment signature.');

    expect($tempOrder->fresh()->status)->toBe('failed')
        ->and(Order::count())->toBe(0)
        ->and((float) $user->wallet->fresh()->balance)->toBe(0.0);
});

test('razorpay webhook verifies signature and settles the payment', function () {
    $user = createRazorpayTestUser();
    $package = createRazorpayTestPackage();

    $tempOrder = TempOrder::create([
        'user_id' => $user->id,
        'phone' => '9999999999',
        'recharge_package_id' => $package->id,
        'amount' => 100,
        'bonus_amount' => 20,
        'payable_amount' => 118,
        'status' => 'pending',
        'payment_gateway' => 'razorpay',
        'transaction_ref' => 'order_WH1',
    ]);

    $payload = json_encode([
        'event' => 'order.paid',
        'payload' => ['payment' => ['entity' => ['id' => 'pay_WH1', 'order_id' => 'order_WH1']]],
    ]);

    $callWebhook = fn (string $signature) => $this->call(
        'POST',
        '/api/webhooks/razorpay',
        [],
        [],
        [],
        ['CONTENT_TYPE' => 'application/json', 'HTTP_X_RAZORPAY_SIGNATURE' => $signature],
        $payload
    );

    // Bad signature → 401, nothing settled.
    $callWebhook('bad-signature')->assertStatus(401);
    expect($tempOrder->fresh()->status)->toBe('pending')
        ->and(Order::count())->toBe(0);

    // Valid signature → settled and credited.
    $signature = hash_hmac('sha256', $payload, 'whsec_test');
    $callWebhook($signature)
        ->assertOk()
        ->assertJsonPath('status', 'ok');

    expect($tempOrder->fresh()->status)->toBe('success')
        ->and(Order::count())->toBe(1)
        ->and((float) $user->wallet->fresh()->balance)->toBe(120.0);
});
