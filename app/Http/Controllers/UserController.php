<?php

namespace App\Http\Controllers;

use App\Events\CallSignal;
use App\Events\IncomingAstrologerRequest;
use App\Events\MessageSent;
use App\Exceptions\RazorpayException;
use App\Http\Requests\ProfileUpdateRequest;
use App\Http\Requests\StoreReviewRequest;
use App\Models\AdminLiveRequest;
use App\Models\Astrologer;
use App\Models\CallHistory;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\Order;
use App\Models\RechargePackage;
use App\Models\User;
use App\Services\AdminLiveRequestService;
use App\Services\RazorpayPaymentService;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;
use Inertia\Response;
use Pusher\PushNotifications\PushNotifications;

class UserController extends Controller
{
    protected array $middleware = [
        'auth',
        'role:User',
    ];

    public function chatWithAstrologers(Request $request)
    {
        $query = Astrologer::human()->with('user', 'reviews');

        if ($search = trim($request->input('search'))) {
            if ($search !== '' && $search !== 'null' && $search !== 'undefined') {
                $query->where(function($q) use ($search) {
                    $q->whereHas('user', function($uq) use ($search) {
                        $uq->where('name', 'like', "%{$search}%");
                    })->orWhere('bio', 'like', "%{$search}%");
                });
            }
        }

        if ($specialization = trim($request->input('specialization'))) {
            if ($specialization !== '' && $specialization !== 'null' && $specialization !== 'undefined') {
                $query->where(function($q) use ($specialization) {
                    $q->whereJsonContains('expertise', $specialization)
                      ->orWhere('expertise', 'like', "%{$specialization}%");
                });
            }
        }

        if ($online = $request->input('online')) {
            if ($online !== '' && $online !== null && $online !== 'null' && $online !== 'undefined') {
                $query->where('online', (bool) $online);
            }
        }

        if ($minPrice = $request->input('min_price')) {
            $query->where('charged_text_price', '>=', $minPrice);
        }

        if ($maxPrice = $request->input('max_price')) {
            $query->where('charged_text_price', '<=', $maxPrice);
        }

        $astrologers = $query->paginate(20)->withQueryString();

        return Inertia::render('Astrologers/Index', [
            'user' => Auth::user()?->load(['details', 'wallet']),
            'astrologers' => $astrologers,
            'filters' => $request->only(['search', 'specialization', 'online', 'min_price', 'max_price']),
        ]);
    }

    public function startChat($astrologerId)
    {
        $user = auth()->user()->load('wallet');
        $astrologer = Astrologer::human()->findOrFail($astrologerId);

        if (! $astrologer->online) {
            return redirect()->route('user.chat-with-astrologers')
                ->with('error', 'This astrologer is offline. Please choose someone who is available.');
        }

        // Calculate minimum required balance (4 minutes)
        $ratePerMinute = $astrologer->charged_text_price;
        $minRequiredBalance = $ratePerMinute * 4;

        if ($user->wallet?->balance < $minRequiredBalance) {
            return redirect()->route('user.chat-with-astrologers')
                ->with('error', 'You need at least 4 minutes balance to start a chat.');
        }

        // Check if chat already exists between user and astrologer
        $chat = Chat::whereHas('participants', function ($q) use ($user) {
            $q->where('user_id', $user->id);
        })->whereHas('participants', function ($q) use ($astrologer) {
            $q->where('user_id', $astrologer->user_id);
        })->first();

        if (! $chat) {
            $chat = Chat::create([
                'name' => 'chat_' . $user->id . '_' . $astrologer->user_id,
            ]);

            $chat->participants()->createMany([
                ['user_id' => $user->id],
                ['user_id' => $astrologer->user_id],
            ]);
        }

        // Redirect to chat window (user side)
        return redirect()->route('user.chat.show', $chat->id);
    }

    public function startChatSession(int $chatId)
    {
        $chat = Chat::with('participants.user.astrologer')
            ->whereKey($chatId)
            ->whereHas('participants', fn ($participants) => $participants->where('user_id', Auth::id()))
            ->firstOrFail();

        $astrologerUser = $chat->participants
            ->firstWhere('user_id', '!=', Auth::id())
            ?->user;

        abort_unless($astrologerUser?->hasRole('Astrologer') && $astrologerUser->astrologer, 422);

        if (! in_array($astrologerUser->astrologer->status, ['active'])) {
            return response()->json([
                'message' => 'This astrologer is not activated.',
            ], 403);
        }

        if (! $astrologerUser->astrologer->online) {
            return response()->json([
                'message' => 'This astrologer is offline. Please choose someone who is available.',
            ], 409);
        }

        broadcast(new IncomingAstrologerRequest(
            $astrologerUser->id,
            'chat',
            $chat->id,
            Auth::id(),
            Auth::user()->name
        ));

        // Record pending live request for admin portal (real-time tracking).
        app(AdminLiveRequestService::class)->recordStart(
            AdminLiveRequest::TYPE_CHAT,
            Auth::user(),
            $astrologerUser,
            $chat->id,
            (string) $chat->id
        );

        return response()->json(['status' => 'requested']);
    }

    public function showChat($id)
    {
        $chat = Chat::with(['participants.user.astrologer', 'messages.user'])
            ->findOrFail($id);

        $user = auth()->user()->load('wallet');
        abort_unless($chat->participants->contains('user_id', $user->id), 403);

        $astrologer = $chat->participants
            ->where('user_id', '!=', $user->id)
            ->first()
            ->user
            ->astrologer;

        $ratePerMinute = $astrologer->charged_text_price;
        $minRequiredBalance = $ratePerMinute * 4; // 4 minutes minimum

        if ($user->wallet?->balance < $minRequiredBalance) {
            // Redirect to recharge page or show a message
            return redirect()->route('user.chat-with-astrologers')
                ->with('error', 'You need at least 4 minutes balance to start a chat.');
        }

        $session = ChatSession::startFor($chat, $user->id, $astrologer->user_id);

        return Inertia::render('User/ChatWindow', [
            'auth'     => ['user' => $user],
            'chat'     => $chat,
            'messages' => $chat->messages,
            'sessionReference' => $session->session_reference,
        ]);
    }

    public function start(Request $request)
    {
        $validated = $request->validate([
            'roomId' => ['required', 'integer', 'exists:chats,id'],
        ]);

        $chat = Chat::with('participants.user.astrologer')
            ->whereKey($validated['roomId'])
            ->whereHas('participants', fn ($participants) => $participants->where('user_id', Auth::id()))
            ->firstOrFail();

        $astrologerUser = $chat->participants
            ->firstWhere('user_id', '!=', Auth::id())
            ?->user;

        abort_unless($astrologerUser?->hasRole('Astrologer') && $astrologerUser->astrologer, 422);

        if (! in_array($astrologerUser->astrologer->status, ['active'])) {
            return response()->json([
                'message' => 'This astrologer is not activated.',
            ], 403);
        }

        if (! $astrologerUser->astrologer->online) {
            return response()->json([
                'message' => 'This astrologer is offline. Please choose someone who is available.',
            ], 409);
        }

        $user = Auth::user()->load('wallet');
        $minimumBalance = $astrologerUser->astrologer->charged_call_price * 4;
        if ($user->wallet?->balance < $minimumBalance) {
            return response()->json([
                'message' => 'You need at least 4 minutes balance to start a call.',
            ], 422);
        }

        if ($astrologerUser->is_busy) {
            return response()->json([
                'message' => 'This astrologer is busy. Please try again later.',
            ], 409);
        }

        $callHistory = CallHistory::create([
            'user_id' => Auth::id(),
            'astrologer_id' => $astrologerUser->id,
            'call_type' => 'voice',
            'status' => 'ringing',
            'started_at' => now(),
        ]);

        broadcast(new IncomingAstrologerRequest(
            $astrologerUser->id,
            'call',
            $chat->id,
            Auth::id(),
            Auth::user()->name
        ));

        // Record pending live request for admin portal (real-time tracking).
        app(AdminLiveRequestService::class)->recordStart(
            AdminLiveRequest::TYPE_CALL,
            Auth::user(),
            $astrologerUser,
            $chat->id,
            (string) $chat->id
        );

        broadcast(new CallSignal(
            $chat->id,
            'call_started',
            null,
            Auth::id()
        ))->toOthers();

        $beamsInstanceId = config('services.pusher_beams.instance_id');
        $beamsSecretKey = config('services.pusher_beams.secret_key');
        if ($beamsInstanceId && $beamsSecretKey) {
            try {
                $beamsClient = new PushNotifications([
                    'instanceId' => $beamsInstanceId,
                    'secretKey' => $beamsSecretKey,
                ]);

                $beamsClient->publishToUsers(
                    [(string) $astrologerUser->id],
                    [
                        'web' => [
                            'notification' => [
                                'title' => 'Incoming Call',
                                'body' => 'A user has started a call. Tap to join.',
                                'icon' => asset($user->details?->profile_image ?: '/images/favicon.png'),
                                'deep_link' => route('astrologer.calls', ['id' => Auth::id()]),
                                'data' => [
                                    'type' => 'incoming_call',
                                    'chatId' => $chat->id,
                                    'callerId' => Auth::id(),
                                ],
                            ],
                        ],
                    ]
                );
            } catch (\Exception $exception) {
                report($exception);
            }
        }

        return response()->json(['status' => 'ok', 'call_history' => $callHistory]);
    }

    public function storeMessage(Request $request, $id)
    {
        $request->validate([
            'message' => 'required|string|max:1000',
        ]);

        $chat = Chat::findOrFail($id);

        $message = ChatMessage::create([
            'chat_id' => $chat->id,
            'user_id' => Auth::id(),
            'message' => $request->message,
        ]);

        broadcast(new MessageSent($message))->toOthers();
        $beamsClient = new PushNotifications([
            'instanceId' => config('services.pusher_beams.instance_id'),
            'secretKey' => config('services.pusher_beams.secret_key'),
        ]);

        $recipientId = $chat->participants()
            ->where('user_id', '!=', Auth::id())
            ->value('user_id');

        if ($recipientId) {
            $beamsClient->publishToUsers(
                [(string) $recipientId],
                [
                    "web" => [
                        "notification" => [
                            "title" => "New Chat Message!",
                            "body" => $request->message,
                            // "icon" => "https://myastrosathi.intouchsoftware.co.in/images/favicon.png",
                            "icon" => asset(Auth::user()->load('details')->details->profile_image),
                            "deep_link" => route('astrologer.chats', ['id' => $chat->id]),
                            "data" => [],
                        ]
                    ]
                ]
            );
        }

        // Return JSON instead of redirect
        return response()->json([
            'success' => true,
            'message' => $message,
        ]);
    }

    public function chatSessions()
    {
        $sessions = ChatSession::with(['chat', 'user', 'astrologer.astrologer'])->where('user_id', auth()->id())->latest()->get();
        return Inertia::render('User/ChatSession', [
            'sessions' => $sessions,
        ]);
    }

    public function recharge()
    {
        $user = auth()->user()->load('wallet');

        $firstTimeOffers = collect();
        $regularOffers   = collect();
        $specialOffers   = collect();

        if ($user) {
            if (!$user->orders()->exists()) {
                $firstTimeOffers = RechargePackage::where('type', 'first_time')->get();
                $specialOffers   = RechargePackage::where('type', 'special')->get();
            } else {
                $regularOffers   = RechargePackage::where('type', 'regular')->get();
                $specialOffers   = RechargePackage::where('type', 'special')->get();
            }
        }

        return Inertia::render('User/Recharge', [
            'firstTimeOffers' => $firstTimeOffers,
            'regularOffers'   => $regularOffers,
            'specialOffers'   => $specialOffers,
            'walletBalance'   => $user->wallet?->balance,
        ]);
    }

    /**
     * Step 1: Create Razorpay Order for the selected recharge package.
     * Amounts are computed server-side; client-sent amounts are ignored.
     */
    public function razorpayCreateOrder(Request $request, RazorpayPaymentService $razorpayService)
    {
        $validated = $request->validate([
            'package_id' => ['required', 'integer', 'exists:recharge_packages,id'],
        ]);

        $package = RechargePackage::findOrFail($validated['package_id']);

        try {
            $order = $razorpayService->createOrder(auth()->user(), $package);
        } catch (RazorpayException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], $e->statusCode);
        }

        return response()->json([
            'status' => 'success',
            'key' => $order['key'],
            'order_id' => $order['order_id'],
            'amount' => $order['amount'],
            'currency' => $order['currency'],
            'temp_order_id' => $order['temp_order_id'],
        ]);
    }

    /**
     * Step 2: Verify Razorpay signature (Checkout.js handler) & credit wallet.
     */
    public function razorpayVerifyPayment(Request $request, RazorpayPaymentService $razorpayService)
    {
        $validated = $request->validate([
            'package_id' => ['nullable', 'integer'],
            'temp_order_id' => ['nullable', 'integer'],
            'razorpay_order_id' => ['required', 'string'],
            'razorpay_payment_id' => ['required', 'string'],
            'razorpay_signature' => ['required', 'string'],
        ]);

        try {
            $result = $razorpayService->verifyAndSettle(
                auth()->user(),
                $validated['razorpay_order_id'],
                $validated['razorpay_payment_id'],
                $validated['razorpay_signature'],
                $validated['temp_order_id'] ?? null
            );
        } catch (RazorpayException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], $e->statusCode);
        }

        if ($result['outcome'] === 'already_credited') {
            return response()->json([
                'status' => 'success',
                'message' => 'Payment verified! Your wallet has been credited.',
                'wallet_balance' => $result['wallet_balance'],
            ]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Payment successful! Wallet credited.',
            'order' => $result['order'],
            'wallet_balance' => $result['wallet_balance'],
        ]);
    }

    public function talkToAstrologers(Request $request)
    {
        $query = Astrologer::human()->with('user', 'reviews');

        if ($search = trim($request->input('search'))) {
            if ($search !== '' && $search !== 'null' && $search !== 'undefined') {
                $query->where(function($q) use ($search) {
                    $q->whereHas('user', function($uq) use ($search) {
                        $uq->where('name', 'like', "%{$search}%");
                    })->orWhere('bio', 'like', "%{$search}%");
                });
            }
        }

        if ($specialization = trim($request->input('specialization'))) {
            if ($specialization !== '' && $specialization !== 'null' && $specialization !== 'undefined') {
                $query->where(function($q) use ($specialization) {
                    $q->whereJsonContains('expertise', $specialization)
                      ->orWhere('expertise', 'like', "%{$specialization}%");
                });
            }
        }

        if ($online = $request->input('online')) {
            if ($online !== '' && $online !== null && $online !== 'null' && $online !== 'undefined') {
                $query->where('online', (bool) $online);
            }
        }

        if ($minPrice = $request->input('min_price')) {
            $query->where('charged_call_price', '>=', $minPrice);
        }

        if ($maxPrice = $request->input('max_price')) {
            $query->where('charged_call_price', '<=', $maxPrice);
        }

        $astrologers = $query->paginate(20)->withQueryString();

        return Inertia::render('Astrologers/Index2', [
            'user' => Auth::user()?->load(['details', 'wallet']),
            'astrologers' => $astrologers,
            'filters' => $request->only(['search', 'specialization', 'online', 'min_price', 'max_price']),
        ]);
    }

    public function showCall($id)
    {
        $user = auth()->user()->load('wallet');
        $astrologer = Astrologer::human()->with('user')->findOrFail($id);

        if (! $astrologer->online) {
            return redirect()->route('user.talk-to-astrologers')
                ->with('error', 'This astrologer is offline. Please choose someone who is available.');
        }

        $ratePerMinute = $astrologer->charged_call_price;
        $minRequiredBalance = $ratePerMinute * 4; // 4 minutes minimum

        if ($user->wallet?->balance < $minRequiredBalance) {
            return redirect()->route('user.talk-to-astrologers')
                ->with('error', 'You need at least 4 minutes balance to start a call.');
        }

        $chat = Chat::whereHas('participants', function ($q) use ($user) {
            $q->where('user_id', $user->id);
        })
            ->whereHas('participants', function ($q) use ($astrologer) {
                $q->where('user_id', $astrologer->user->id);
            })
            ->first();

        if (! $chat) {
            $chat = Chat::create([
                'name' => 'chat_' . $user->id . '_' . $astrologer->user->id,
            ]);
            $chat->participants()->createMany([
                ['user_id' => $user->id],
                ['user_id' => $astrologer->user->id],
            ]);
        }

        $history = CallHistory::where('user_id', $user->id)->where('astrologer_id', $astrologer->user_id)->get();
        return Inertia::render('User/CallWindow', [
            'auth'     => ['user' => $user],
            'chat' => $chat,
            'history'     => $history,
            'astrologer' => $astrologer,
        ]);
    }

    public function callHistory()
    {
        $history = CallHistory::with(['user', 'astrologer.astrologer'])->where('user_id', auth()->id())->latest()->get();
        return Inertia::render('User/CallHistory', [
            'history' => $history,
        ]);
    }

    public function transactions()
    {
        $transactions = Order::where('user_id', Auth::id())->latest()->get();
        return Inertia::render('User/Transactions', [
            'transactions' => $transactions
        ]);
    }

    public function storeReview(StoreReviewRequest $request, Astrologer $astrologer)
    {
        \App\Models\AstrologerReview::updateOrCreate(
            [
                'astrologer_id' => $astrologer->id,
                'user_id' => Auth::id(),
            ],
            [
                'rating' => $request->validated('rating'),
                'review' => $request->validated('review'),
            ]
        );

        if ($request->wantsJson()) {
            return response()->json(['message' => 'Review submitted successfully.']);
        }

        return back()->with('success', 'Review submitted successfully.');
    }

    public function editProfile(Request $request): Response
    {
        return Inertia::render('User/Profile/Edit', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => session('status'),
        ]);
    }
    /**
     * Update the user's profile information.
     */
    public function updateProfile(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return Redirect::route('user.profile.edit');
    }
    /**
     * Delete the user's account.
     */
    public function destroyProfile(Request $request): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
