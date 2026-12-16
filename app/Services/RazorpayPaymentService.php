<?php

namespace App\Services;

use App\Exceptions\RazorpayException;
use App\Models\Order;
use App\Models\RechargePackage;
use App\Models\TempOrder;
use App\Models\User;
use App\Models\UserWallet;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class RazorpayPaymentService
{
    /**
     * Create a Razorpay Order for the given package and persist a pending TempOrder.
     *
     * Amounts are always computed server-side (package amount + 18% GST);
     * client-supplied amounts are never trusted.
     *
     * @return array{key: string, order_id: string, amount: int, currency: string, temp_order_id: int}
     */
    public function createOrder(User $user, RechargePackage $package): array
    {
        $keyId = config('services.razorpay.key_id');
        $keySecret = config('services.razorpay.key_secret');

        if (blank($keyId) || blank($keySecret)) {
            throw new RazorpayException('Razorpay credentials are not configured on the server.', 500);
        }

        // Compute 18% GST (matching the existing recharge summary).
        $gst = round(((float) $package->amount * 18) / 100, 2);
        $totalPayable = round((float) $package->amount + $gst, 2);
        $amountInPaise = (int) round($totalPayable * 100);

        $receipt = 'rcpt_'.$user->id.'_'.uniqid();

        try {
            $rzpResponse = Http::withBasicAuth($keyId, $keySecret)
                ->acceptJson()
                ->timeout(15)
                ->post('https://api.razorpay.com/v1/orders', [
                    'amount' => $amountInPaise,
                    'currency' => 'INR',
                    'receipt' => $receipt,
                    'payment_capture' => 1,
                    'notes' => [
                        'user_id' => (string) $user->id,
                        'package_id' => (string) $package->id,
                        'phone' => (string) ($user->phone ?? ''),
                    ],
                ]);
        } catch (ConnectionException $exception) {
            Log::error('Razorpay order creation failed to connect.', [
                'exception' => $exception::class,
            ]);

            throw new RazorpayException('Unable to initiate payment order with Razorpay.', 502, $exception);
        }

        if (! $rzpResponse->successful() || blank($rzpResponse->json('id'))) {
            Log::error('Razorpay order creation failed', [
                'status' => $rzpResponse->status(),
                'body' => $rzpResponse->body(),
            ]);

            throw new RazorpayException('Unable to initiate payment order with Razorpay.', 502);
        }

        $razorpayOrderId = $rzpResponse->json('id');

        $tempOrder = TempOrder::create([
            'user_id' => $user->id,
            'phone' => $user->phone ?? '',
            'recharge_package_id' => $package->id,
            'amount' => $package->amount,
            'bonus_amount' => $package->bonus_amount ?? 0,
            'payable_amount' => $totalPayable,
            'status' => 'pending',
            'payment_gateway' => 'razorpay',
            'transaction_ref' => $razorpayOrderId, // stores `order_...`
        ]);

        return [
            'key' => $keyId,
            'order_id' => $razorpayOrderId,
            'amount' => $amountInPaise,
            'currency' => 'INR',
            'temp_order_id' => $tempOrder->id,
        ];
    }

    /**
     * Verify the Razorpay signature from the SDK callback and settle the payment.
     *
     * @return array{outcome: string, order: Order|null, wallet_balance: float}
     */
    public function verifyAndSettle(User $user, string $razorpayOrderId, string $razorpayPaymentId, string $razorpaySignature, ?int $tempOrderId = null): array
    {
        $keySecret = config('services.razorpay.key_secret');

        if (blank($keySecret)) {
            throw new RazorpayException('Razorpay secret is not configured on the server.', 500);
        }

        // 1. Verify HMAC-SHA256 signature: hash_hmac('sha256', "order_id|payment_id", secret)
        $expectedSignature = hash_hmac('sha256', $razorpayOrderId.'|'.$razorpayPaymentId, $keySecret);

        if (! hash_equals($expectedSignature, $razorpaySignature)) {
            Log::warning('Razorpay signature mismatch', [
                'user_id' => $user->id,
                'razorpay_order_id' => $razorpayOrderId,
                'razorpay_payment_id' => $razorpayPaymentId,
            ]);

            TempOrder::where('transaction_ref', $razorpayOrderId)
                ->where('user_id', $user->id)
                ->where('status', 'pending')
                ->update(['status' => 'failed']);

            throw new RazorpayException('Invalid payment signature.', 422);
        }

        // 2. Atomically settle TempOrder -> Order -> UserWallet (idempotent).
        $result = $this->settle($razorpayOrderId, $razorpayPaymentId, $user->id, $tempOrderId);

        if ($result === null) {
            throw new RazorpayException('Order not found.', 404);
        }

        return $result;
    }

    /**
     * Verify the Razorpay webhook signature over the raw request body.
     */
    public function verifyWebhookSignature(string $rawPayload, string $signature): void
    {
        $webhookSecret = config('services.razorpay.webhook_secret');

        if (blank($webhookSecret) || blank($signature)) {
            throw new RazorpayException('Webhook secret or signature missing', 400);
        }

        $expected = hash_hmac('sha256', $rawPayload, $webhookSecret);

        if (! hash_equals($expected, $signature)) {
            Log::warning('Razorpay webhook signature mismatch');

            throw new RazorpayException('Invalid webhook signature', 401);
        }
    }

    /**
     * Settle a payment identified only by Razorpay ids (webhook path, no authenticated user).
     *
     * @return bool whether a matching TempOrder was found
     */
    public function settleByRazorpayOrderId(string $razorpayOrderId, string $razorpayPaymentId): bool
    {
        return $this->settle($razorpayOrderId, $razorpayPaymentId) !== null;
    }

    /**
     * Idempotently settle a paid Razorpay order: mark the TempOrder successful,
     * create the permanent Order, and credit the wallet (amount + bonus).
     *
     * @return array{outcome: string, order: Order|null, wallet_balance: float}|null
     */
    private function settle(string $razorpayOrderId, string $razorpayPaymentId, ?int $userId = null, ?int $tempOrderId = null): ?array
    {
        return DB::transaction(function () use ($razorpayOrderId, $razorpayPaymentId, $userId, $tempOrderId): ?array {
            $query = TempOrder::where('transaction_ref', $razorpayOrderId)->lockForUpdate();

            if ($userId !== null) {
                $query->where('user_id', $userId);
            }

            if ($tempOrderId !== null) {
                $query->whereKey($tempOrderId);
            }

            $tempOrder = $query->first();

            if (! $tempOrder) {
                return null;
            }

            $existingOrder = Order::where('transaction_ref', $razorpayPaymentId)->first();

            // Idempotency guard: webhook, SDK callback, or a retry may race here.
            if ($tempOrder->status === 'success' || $existingOrder) {
                $existingWallet = UserWallet::where('user_id', $tempOrder->user_id)->first();

                return [
                    'outcome' => 'already_credited',
                    'order' => $existingOrder,
                    'wallet_balance' => (float) ($existingWallet?->balance ?? 0),
                ];
            }

            $tempOrder->status = 'success';
            $tempOrder->save();

            // Note: the `orders` table has no `status` column — do not pass it.
            $order = Order::create([
                'user_id' => $tempOrder->user_id,
                'phone' => $tempOrder->phone,
                'recharge_package_id' => $tempOrder->recharge_package_id,
                'amount' => $tempOrder->amount,
                'bonus_amount' => $tempOrder->bonus_amount ?? 0,
                'payable_amount' => $tempOrder->payable_amount ?? 0,
                'payment_gateway' => 'razorpay',
                'transaction_ref' => $razorpayPaymentId, // stores `pay_...`
            ]);

            $wallet = UserWallet::firstOrCreate(
                ['user_id' => $tempOrder->user_id],
                ['balance' => 0]
            );
            $wallet = UserWallet::whereKey($wallet->id)->lockForUpdate()->firstOrFail();

            $creditAmount = round(
                (float) $tempOrder->amount + (float) ($tempOrder->bonus_amount ?? 0),
                2
            );
            $wallet->balance = round((float) $wallet->balance + $creditAmount, 2);
            $wallet->save();

            $wallet->transactions()->create([
                'type' => 'recharge',
                'amount' => $creditAmount,
                'balance_after' => $wallet->balance,
                'source_type' => 'order',
                'source_id' => $order->id,
                'description' => 'Recharge via Razorpay (Package #'.$tempOrder->recharge_package_id.')',
            ]);

            return [
                'outcome' => 'credited',
                'order' => $order,
                'wallet_balance' => (float) $wallet->balance,
            ];
        });
    }
}
