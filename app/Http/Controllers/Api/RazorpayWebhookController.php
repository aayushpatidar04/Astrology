<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\RazorpayException;
use App\Http\Controllers\Controller;
use App\Services\RazorpayPaymentService;
use Illuminate\Http\Request;

class RazorpayWebhookController extends Controller
{
    /**
     * Handle Razorpay server-to-server webhooks (e.g. `order.paid`).
     *
     * Public route (no auth) — authenticity is proven with the
     * HMAC-SHA256 `X-Razorpay-Signature` header over the raw body.
     */
    public function __invoke(Request $request, RazorpayPaymentService $razorpayService)
    {
        try {
            $razorpayService->verifyWebhookSignature(
                $request->getContent(),
                (string) $request->header('X-Razorpay-Signature', '')
            );
        } catch (RazorpayException $e) {
            return response()->json(['message' => $e->getMessage()], $e->statusCode);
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

        // Idempotent settlement — safe even if the SDK verify call already ran.
        $razorpayService->settleByRazorpayOrderId($orderId, $paymentId);

        return response()->json(['status' => 'ok']);
    }
}
