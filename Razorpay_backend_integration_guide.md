# Razorpay Backend Integration Guide (`aayushpatidar04/Astrology`)

This guide contains the exact changes required in the Laravel 12 backend repository (`https://github.com/aayushpatidar04/Astrology`) to support the **Razorpay Flutter SDK (`razorpay_flutter`)** in the **My Astro Sathi** mobile app.

---

## 1. Overview & Compatibility With Existing Schema

- **Why PhonePe routes cannot be reused directly**: The existing `GET /api/user/phonepe/webview/{package_id}` endpoint creates a PhonePe Hosted Checkout session and returns a browser `redirect_url`. By contrast, `razorpay_flutter` opens a **native in-app checkout sheet** that requires:
  1. `POST /api/user/razorpay/create-order` — creates a Razorpay Order (`order_...`) on the server and returns `{ key, order_id, amount, currency }` (where `amount` is in **paise**).
  2. `POST /api/user/razorpay/verify` — verifies the HMAC-SHA256 `razorpay_signature` returned by the SDK, creates the permanent `Order`, and credits `UserWallet` + `user_wallet_transactions`.
- **Zero database migrations needed**:
  - `temp_orders` already has `payment_gateway` (`VARCHAR`), `transaction_ref` (`VARCHAR`), and `status` (`ENUM('pending','failed','expired','success')`).
  - `orders` already has `payment_gateway` (`VARCHAR`) and `transaction_ref` (`VARCHAR`). *(Note: `orders.status` was dropped in `2026_03_26_103450_add_column_to_orders_table.php`, so do **not** pass `status` into `Order::create()`).*
- **Zero new Composer packages needed**: Laravel's built-in `Illuminate\Support\Facades\Http` (`Http::withBasicAuth(...)`) and PHP's native `hash_hmac('sha256', ...)` handle Razorpay Order creation and signature verification directly.

---

## 2. Razorpay Credentials Setup

### Step 2.1 — Generate Keys in Razorpay Dashboard
1. Log in to [Razorpay Dashboard](https://dashboard.razorpay.com/).
2. Toggle **Test Mode** (top bar) for testing, or **Live Mode** when going to production.
3. Navigate to **Account & Settings → Website and app settings → API Keys → Generate Key**.
4. Copy the **Key ID** (`rzp_test_...` or `rzp_live_...`) and **Key Secret**.

> **Security Rule**: Put `RAZORPAY_KEY_SECRET` **only** in the Laravel server `.env` file. Never expose `RAZORPAY_KEY_SECRET` in the Flutter mobile app or commit it to Git.

### Step 2.2 — Add Variables to Laravel `.env`

```dotenv
RAZORPAY_KEY_ID=rzp_test_xxxxxxxxxxxxxxxx
RAZORPAY_KEY_SECRET=xxxxxxxxxxxxxxxxxxxxxxxx
RAZORPAY_WEBHOOK_SECRET=optional_webhook_secret_from_dashboard
```

### Step 2.3 — Register in `config/services.php`

Add a `razorpay` entry to `config/services.php`:

```php
    'razorpay' => [
        'key_id' => env('RAZORPAY_KEY_ID'),
        'key_secret' => env('RAZORPAY_KEY_SECRET'),
        'webhook_secret' => env('RAZORPAY_WEBHOOK_SECRET'),
    ],
```

After updating `.env` and `config/services.php`, clear config cache on the server:

```bash
php artisan config:clear
```

---

## 3. Add API Routes (`routes/api.php`)

Inside `Route::middleware('auth:sanctum')->group(...)` → `Route::middleware('role:User')->group(...)` in `routes/api.php`, add the two Razorpay endpoints:

```php
    Route::middleware('role:User')->group(function () {
        // ... existing routes ...
        Route::get('/recharge', [UserController::class, 'recharge']);
        Route::get('/wallet', [UserController::class, 'wallet']);

        // Razorpay Flutter SDK endpoints
        Route::post('/user/razorpay/create-order', [UserController::class, 'razorpayCreateOrder']);
        Route::post('/user/razorpay/verify', [UserController::class, 'razorpayVerifyPayment']);

        // Tip: Keep `/user/phonepe/webview/{package_id}` temporarily only if older
        // Play Store app builds are still active; remove once all users update.
    });
```

*(Optional, recommended for production)* Add a public webhook route **outside** `auth:sanctum` in `routes/api.php` so wallets still get credited even if a user closes the app mid-UPI payment:

```php
Route::post('/webhooks/razorpay', [UserController::class, 'razorpayWebhook']);
```

---

## 4. Controller Implementation (`app/Http/Controllers/Api/UserController.php`)

Ensure `App\Models\UserWallet` is imported at the top of `app/Http/Controllers/Api/UserController.php`:

```php
use App\Models\UserWallet;
```

Add the following methods to `App\Http\Controllers\Api\UserController`:

```php
    /**
     * Step 1: Create Razorpay Order (`POST /api/user/razorpay/create-order`)
     */
    public function razorpayCreateOrder(Request $request)
    {
        $validated = $request->validate([
            'package_id' => ['required', 'integer', 'exists:recharge_packages,id'],
        ]);

        $keyId = config('services.razorpay.key_id');
        $keySecret = config('services.razorpay.key_secret');

        if (blank($keyId) || blank($keySecret)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Razorpay credentials are not configured on the server.',
            ], 500);
        }

        $user = Auth::user();
        $package = RechargePackage::findOrFail($validated['package_id']);

        // Compute 18% GST (matching existing recharge summary)
        $gst = round(((float) $package->amount * 18) / 100, 2);
        $totalPayable = round((float) $package->amount + $gst, 2);
        $amountInPaise = (int) round($totalPayable * 100);

        $receipt = 'rcpt_' . $user->id . '_' . uniqid();

        // Create Order on Razorpay Orders API
        $rzpResponse = Http::withBasicAuth($keyId, $keySecret)
            ->acceptJson()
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

        if (! $rzpResponse->successful() || blank($rzpResponse->json('id'))) {
            Log::error('Razorpay order creation failed', [
                'status' => $rzpResponse->status(),
                'body' => $rzpResponse->body(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Unable to initiate payment order with Razorpay.',
            ], 502);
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

        return response()->json([
            'status' => 'success',
            'key' => $keyId,
            'order_id' => $razorpayOrderId,
            'amount' => $amountInPaise,
            'currency' => 'INR',
            'temp_order_id' => $tempOrder->id,
        ]);
    }

    /**
     * Step 2: Verify Signature & Credit Wallet (`POST /api/user/razorpay/verify`)
     */
    public function razorpayVerifyPayment(Request $request)
    {
        $validated = $request->validate([
            'package_id' => ['nullable', 'integer'],
            'temp_order_id' => ['nullable', 'integer'],
            'razorpay_order_id' => ['required', 'string'],
            'razorpay_payment_id' => ['required', 'string'],
            'razorpay_signature' => ['required', 'string'],
        ]);

        $keySecret = config('services.razorpay.key_secret');
        if (blank($keySecret)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Razorpay secret is not configured on the server.',
            ], 500);
        }

        $orderId = $validated['razorpay_order_id'];
        $paymentId = $validated['razorpay_payment_id'];
        $signature = $validated['razorpay_signature'];

        // 1. Verify HMAC-SHA256 signature
        $expectedSignature = hash_hmac('sha256', $orderId . '|' . $paymentId, $keySecret);
        if (! hash_equals($expectedSignature, $signature)) {
            Log::warning('Razorpay signature mismatch', [
                'user_id' => Auth::id(),
                'razorpay_order_id' => $orderId,
                'razorpay_payment_id' => $paymentId,
            ]);

            TempOrder::where('transaction_ref', $orderId)
                ->where('user_id', Auth::id())
                ->where('status', 'pending')
                ->update(['status' => 'failed']);

            return response()->json([
                'status' => 'error',
                'message' => 'Invalid payment signature.',
            ], 422);
        }

        $user = Auth::user();

        // 2. Atomically settle TempOrder -> Order -> UserWallet (idempotent)
        return DB::transaction(function () use ($user, $orderId, $paymentId) {
            $tempOrder = TempOrder::where('transaction_ref', $orderId)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Idempotency guard: if webhook or retry already credited this order
            if ($tempOrder->status === 'success' ||
                Order::where('transaction_ref', $paymentId)->exists()) {
                $existingWallet = UserWallet::where('user_id', $user->id)->first();

                return response()->json([
                    'status' => 'success',
                    'message' => 'Payment verified! Your wallet has been credited.',
                    'wallet_balance' => (float) ($existingWallet?->balance ?? 0),
                ]);
            }

            $tempOrder->status = 'success';
            $tempOrder->save();

            // Note: `orders` table does not have a `status` column
            $order = Order::create([
                'user_id' => $user->id,
                'phone' => $user->phone ?? $tempOrder->phone,
                'recharge_package_id' => $tempOrder->recharge_package_id,
                'amount' => $tempOrder->amount,
                'bonus_amount' => $tempOrder->bonus_amount ?? 0,
                'payable_amount' => $tempOrder->payable_amount ?? 0,
                'payment_gateway' => 'razorpay',
                'transaction_ref' => $paymentId, // stores `pay_...`
            ]);

            $wallet = UserWallet::firstOrCreate(
                ['user_id' => $user->id],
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
                'description' => 'Recharge via Razorpay (Package #' . $tempOrder->recharge_package_id . ')',
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Payment successful! Wallet credited.',
                'order' => $order,
                'wallet_balance' => (float) $wallet->balance,
            ]);
        });
    }
```

### Optional Step 4.1 — Server-to-Server Webhook (`POST /api/webhooks/razorpay`)

If you configure a webhook in **Razorpay Dashboard → Account & Settings → Webhooks** pointing to `https://myastrosathi.com/api/webhooks/razorpay` with event **`order.paid`** (and `RAZORPAY_WEBHOOK_SECRET` set in `.env`), add this method to `App\Http\Controllers\Api\UserController` (note: remove class-level `$middleware` auth enforcement or put the webhook method in `MainController` so unauthenticated Razorpay webhook calls are accepted):

```php
    public function razorpayWebhook(Request $request)
    {
        $webhookSecret = config('services.razorpay.webhook_secret');
        $signature = (string) $request->header('X-Razorpay-Signature', '');
        $rawPayload = $request->getContent();

        if (blank($webhookSecret) || blank($signature)) {
            return response()->json(['message' => 'Webhook secret or signature missing'], 400);
        }

        $expected = hash_hmac('sha256', $rawPayload, $webhookSecret);
        if (! hash_equals($expected, $signature)) {
            return response()->json(['message' => 'Invalid webhook signature'], 401);
        }

        $event = $request->input('event');
        if ($event !== 'order.paid' && $event !== 'payment.captured') {
            return response()->json(['status' => 'ignored']);
        }

        $paymentEntity = $request->input('payload.payment.entity', []);
        $orderId = $paymentEntity['order_id'] ?? null;
        $paymentId = $paymentEntity['id'] ?? null;

        if (blank($orderId) || blank($paymentId)) {
            return response()->json(['status' => 'missing_ids'], 422);
        }

        DB::transaction(function () use ($orderId, $paymentId) {
            $tempOrder = TempOrder::where('transaction_ref', $orderId)
                ->lockForUpdate()
                ->first();

            if (! $tempOrder || $tempOrder->status === 'success' ||
                Order::where('transaction_ref', $paymentId)->exists()) {
                return;
            }

            $tempOrder->status = 'success';
            $tempOrder->save();

            $order = Order::create([
                'user_id' => $tempOrder->user_id,
                'phone' => $tempOrder->phone,
                'recharge_package_id' => $tempOrder->recharge_package_id,
                'amount' => $tempOrder->amount,
                'bonus_amount' => $tempOrder->bonus_amount ?? 0,
                'payable_amount' => $tempOrder->payable_amount ?? 0,
                'payment_gateway' => 'razorpay',
                'transaction_ref' => $paymentId,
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
                'description' => 'Recharge via Razorpay (Package #' . $tempOrder->recharge_package_id . ')',
            ]);
        });

        return response()->json(['status' => 'ok']);
    }
```

---

## 5. API Contract Summary (Flutter ↔ Laravel)

### `POST /api/user/razorpay/create-order`
- **Headers**: `Authorization: Bearer <sanctum_token>`, `Accept: application/json`, `Content-Type: application/json`
- **Request Body**:
  ```json
  {
    "package_id": 1
  }
  ```
- **Response (`200 OK`)**:
  ```json
  {
    "status": "success",
    "key": "rzp_test_xxxxxxxxxxxxxxxx",
    "order_id": "order_P9xYz123456789",
    "amount": 11800,
    "currency": "INR",
    "temp_order_id": 42
  }
  ```
  *(Note: `amount` is in paise — e.g., ₹100 + 18% GST = ₹118.00 = `11800` paise).*

### `POST /api/user/razorpay/verify`
- **Headers**: `Authorization: Bearer <sanctum_token>`, `Accept: application/json`, `Content-Type: application/json`
- **Request Body**:
  ```json
  {
    "package_id": 1,
    "temp_order_id": 42,
    "razorpay_order_id": "order_P9xYz123456789",
    "razorpay_payment_id": "pay_P9xZz987654321",
    "razorpay_signature": "a1b2c3d4..."
  }
  ```
- **Response (`200 OK`)**:
  ```json
  {
    "status": "success",
    "message": "Payment successful! Wallet credited.",
    "wallet_balance": 250.0
  }
  ```

---

## 6. Testing & Going Live Checklist

1. **Test Mode Testing**:
   - Use `rzp_test_...` keys in Laravel `.env` (and/or `RazorpayConfig.keyId` in Flutter).
   - In the Razorpay Checkout sheet:
     - **UPI Test Success**: enter `success@razorpay`
     - **UPI Test Failure**: enter `failure@razorpay`
     - **Netbanking / Wallet**: pick any bank and tap **Success** or **Failure** on Razorpay's mock bank page.
2. **Going Live**:
   - Complete KYC activation in Razorpay Dashboard and switch to **Live Mode**.
   - Generate Live API Keys (`rzp_live_...` + Live Key Secret).
   - Replace `RAZORPAY_KEY_ID` and `RAZORPAY_KEY_SECRET` in Laravel `.env` and run `php artisan config:clear`.
   - Because the Flutter app automatically uses the `key` returned by `/api/user/razorpay/create-order`, updating `.env` on the server switches the app from Test to Live automatically (also update `RazorpayConfig.keyId` in Flutter for future releases).
