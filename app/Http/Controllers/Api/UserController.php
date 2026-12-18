<?php

namespace App\Http\Controllers\Api;

use App\Events\CallSignal;
use App\Events\IncomingAstrologerRequest;
use App\Events\MessageSent;
use App\Exceptions\RazorpayException;
use App\Http\Controllers\Controller;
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
use App\Services\AstrologerWalletService;
use App\Services\ChatSessionSettlementService;
use App\Services\FirebaseNotificationService;
use App\Services\RazorpayPaymentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class UserController extends Controller
{
    protected array $middleware = [
        'auth',
        'role' => 'User',
    ];

    private function sendNotification(?string $fcmToken, string $title, string $body, array $data): bool
    {
        if (blank($fcmToken)) {
            return false;
        }

        try {
            app(FirebaseNotificationService::class)->sendNotification($fcmToken, $title, $body, $data);

            return true;
        } catch (Throwable $exception) {
            Log::warning('Firebase notification delivery failed.', [
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    public function astrologers(Request $request)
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

        $astrologers = $query->latest()
            ->paginate(12)
            ->through(function ($astrologer) {
                return [
                    'id' => $astrologer->id,
                    'user_id' => $astrologer->user->id,
                    'name' => $astrologer->user->name,
                    'profile_image' => $astrologer->profile_image,
                    'expertise' => $astrologer->expertise,
                    'experience_years' => $astrologer->experience_years,
                    'online' => $astrologer->online,
                    'bio' => $astrologer->bio,
                    'status' => $astrologer->status,
                    'charged_text_price' => $astrologer->charged_text_price,
                    'charged_call_price' => $astrologer->charged_call_price,
                    'average_rating' => $astrologer->average_rating,
                    'reviews_count' => $astrologer->reviews_count,
                    'has_rated' => $astrologer->hasRated(Auth::id()),
                ];
            });

        return response()->json([
            'status' => 'success',
            'message' => 'Astrologers fetched successfully!',
            'astrologers' => $astrologers,
        ]);
    }

    public function startChat($astrologerId)
    {
        // Compatibility endpoint: this legacy route takes an astrologer user ID.
        $astrologer = Astrologer::human()->where('user_id', $astrologerId)->firstOrFail();
        $chat = $this->findOrCreateChat(Auth::user(), $astrologer);

        return $this->startChatSession($chat->id);
    }

    public function createChat(Request $request)
    {
        $validated = $request->validate([
            'astrologer_id' => ['required', 'integer', 'exists:astrologers,id'],
        ]);

        $astrologer = Astrologer::human()->with('user')->findOrFail($validated['astrologer_id']);
        $chat = $this->findOrCreateChat(Auth::user(), $astrologer);

        return response()->json([
            'status' => 'success',
            'message' => 'Chat created or retrieved successfully.',
            'chat' => [
                'id' => $chat->id,
                'name' => $chat->name,
                'astrologer' => [
                    'id' => $astrologer->id,
                    'user_id' => $astrologer->user_id,
                    'name' => $astrologer->user->name,
                    'profile_image' => $astrologer->profile_image,
                    'online' => $astrologer->online,
                ],
            ],
        ], $chat->wasRecentlyCreated ? 201 : 200);
    }

    public function startChatSession($chatId)
    {
        $user = Auth::user();
        $chat = Chat::with('participants.user.astrologer')
            ->whereKey($chatId)
            ->whereHas('participants', fn ($participants) => $participants->where('user_id', $user->id))
            ->firstOrFail();

        $astrologerUser = $chat->participants
            ->firstWhere('user_id', '!=', $user->id)
            ?->user;

        abort_unless($astrologerUser?->hasRole('Astrologer') && $astrologerUser->astrologer, 404);

        $astrologer = $astrologerUser->astrologer;
        if (! in_array($astrologer->status, ['active'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'This astrologer is not verified.',
            ], 403);
        }

        if (! $astrologer->online) {
            return response()->json([
                'status' => 'error',
                'message' => 'This astrologer is offline.',
            ], 409);
        }

        $wallet = $user->ensureWallet();
        $minimumBalance = (float) $astrologer->charged_text_price * 4;
        if ((float) $wallet->balance < $minimumBalance) {
            return response()->json([
                'status' => 'error',
                'message' => 'You need at least four minutes of wallet balance to start a chat.',
            ], 422);
        }

        $session = ChatSession::startFor($chat, $user->id, $astrologerUser->id);
        if ($session->wasRecentlyCreated) {
            broadcast(new IncomingAstrologerRequest(
                $astrologerUser->id,
                'chat',
                $chat->id,
                $user->id,
                $user->name
            ));

            // Record a pending live request for the admin portal (real-time tracking).
            app(AdminLiveRequestService::class)->recordStart(
                AdminLiveRequest::TYPE_CHAT,
                $user,
                $astrologerUser,
                $chat->id,
                (string) $chat->id
            );
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Chat request sent successfully.',
            'chat' => [
                'id' => $chat->id,
                'name' => $chat->name,
            ],
            'session_reference' => $session->session_reference,
        ]);
    }

    private function findOrCreateChat(User $user, Astrologer $astrologer): Chat
    {
        abort_unless($astrologer->user?->hasRole('Astrologer'), 404);

        return DB::transaction(function () use ($user, $astrologer): Chat {
            $participantIds = [$user->id, $astrologer->user_id];
            $chat = Chat::query()
                ->has('participants', '=', 2)
                ->whereHas('participants', fn ($participants) => $participants->where('user_id', $user->id))
                ->whereHas('participants', fn ($participants) => $participants->where('user_id', $astrologer->user_id))
                ->whereDoesntHave('participants', fn ($participants) => $participants->whereNotIn('user_id', $participantIds))
                ->first();

            if ($chat) {
                return $chat;
            }

            $chat = Chat::create([
                'name' => 'chat_'.$user->id.'_'.$astrologer->user_id,
            ]);
            $chat->participants()->createMany([
                ['user_id' => $user->id],
                ['user_id' => $astrologer->user_id],
            ]);

            return $chat;
        });
    }

    public function chats()
    {
        $userId = Auth::id();

        // Fetch chats where user is a participant
        $chats = Chat::with(['participants.user.details', 'participants.user.astrologer', 'lastMessage'])
            ->whereHas('participants', function ($q) use ($userId) {
                $q->where('user_id', $userId);
            })
            ->latest('updated_at')
            ->get()
            ->map(function ($chat) {
                return [
                    'id' => $chat->id,
                    'title' => $chat->title ?? 'Chat',
                    'participants' => $chat->participants->map(function ($p) {
                        $profileImage = null;

                        if ($p->user->hasRole('User')) {
                            $profileImage = $p->user->details->profile_image ?? null;
                        } elseif ($p->user->hasRole('Astrologer')) {
                            $profileImage = $p->user->astrologer->profile_image ?? null;
                        }

                        return [
                            'id' => $p->user->id,
                            'name' => $p->user->name,
                            'profile_image' => $profileImage,
                        ];
                    }),
                    'last_message' => $chat->lastMessage ? [
                        'id' => $chat->lastMessage->id,
                        'chat_id' => $chat->lastMessage->chat_id,
                        'sender_id' => $chat->lastMessage->user_id,
                        'sender_name' => $chat->lastMessage->user->name,
                        'message' => $chat->lastMessage->message,
                        'created_at' => $chat->lastMessage->created_at,
                    ] : null,
                ];
            });

        return response()->json([
            'status' => 'success',
            'message' => 'Chats fetched successfully!',
            'chats' => $chats,
        ]);
    }

    public function messages($chatId)
    {
        $userId = Auth::id();

        // Ensure the user is a participant in this chat
        $chat = Chat::whereHas('participants', function ($q) use ($userId) {
            $q->where('user_id', $userId);
        })
            ->findOrFail($chatId);

        // Fetch messages with sender info
        $messages = $chat->messages()
            ->with(['user.details', 'user.astrologer']) // eager load sender relationship
            ->orderBy('created_at', 'desc')
            ->paginate(50); // paginate for mobile scrolling

        // Transform response
        $messagesData = $messages->through(function ($msg) {
            $profileImage = null;

            // Check role and pick image accordingly
            if ($msg->user->hasRole('User')) {
                $profileImage = $msg->user->details->profile_image ?? null;
            } elseif ($msg->user->hasRole('Astrologer')) {
                $profileImage = $msg->user->astrologer->profile_image ?? null;
            }

            return [
                'id' => $msg->id,
                'sender' => [
                    'id' => $msg->user->id,
                    'name' => $msg->user->name,
                    'profile_image' => $profileImage,
                ],
                'message' => $msg->message,
                'created_at' => $msg->created_at->toDateTimeString(),
            ];
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Messages fetched successfully!',
            'chat_id' => $chat->id,
            'messages' => $messagesData,
        ]);
    }

    public function storeReview(StoreReviewRequest $request, $astrologerId)
    {
        $astrologer = Astrologer::findOrFail($astrologerId);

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

        return response()->json([
            'status' => 'success',
            'message' => 'Review submitted successfully.',
        ]);
    }

    public function recharge()
    {
        $user = Auth::user()->load('wallet');

        $firstTimeOffers = collect();
        $regularOffers = collect();
        $specialOffers = collect();

        if ($user) {
            if (! $user->orders()->exists()) {
                $firstTimeOffers = RechargePackage::where('type', 'first_time')->get();
                $specialOffers = RechargePackage::where('type', 'special')->get();
            } else {
                $regularOffers = RechargePackage::where('type', 'regular')->get();
                $specialOffers = RechargePackage::where('type', 'special')->get();
            }
        }

        return response()->json([
            'firstTimeOffers' => $firstTimeOffers,
            'regularOffers' => $regularOffers,
            'specialOffers' => $specialOffers,
            'walletBalance' => $user->wallet?->balance,
        ]);
    }

    public function wallet()
    {
        $wallet = Auth::user()->ensureWallet();

        return response()->json([
            'status' => 'success',
            'message' => 'Wallet fetched successfully!',
            'wallet' => $wallet,
        ]);
    }

    public function endChat(Request $request, $chatId)
    {
        $validated = $request->validate([
            'seconds' => ['required', 'integer', 'min:0'],
            'reason' => ['nullable', 'string', 'max:255'],
            'session_reference' => ['nullable', 'uuid'],
        ]);

        $sessionReference = $validated['session_reference'] ?? null;
        if ($sessionReference) {
            $existingSession = ChatSession::where('session_reference', $sessionReference)->first();
            if ($existingSession?->ended_at) {
                abort_unless(
                    $existingSession->chat_id === (int) $chatId
                        && $existingSession->user_id === Auth::id(),
                    403
                );

                return response()->json([
                    'success' => true,
                    'deduction' => (float) $existingSession->deduction,
                ]);
            }
        }

        $chat = Chat::with('participants.user.roles')->findOrFail($chatId);

        // Find the paying participant (role: User)
        $userParticipant = $chat->participants
            ->filter(function ($p) {
                return $p->user->hasRole('User');
            })->first();

        $astrologerParticipant = $chat->participants
            ->filter(function ($p) {
                return $p->user->hasRole('Astrologer');
            })->first();

        if (! $userParticipant || ! $astrologerParticipant) {
            return response()->json(['error' => 'Participants missing'], 404);
        }

        abort_unless($userParticipant->user_id === Auth::id(), 403);

        $user = $userParticipant->user->load('wallet');
        $astrologer = $astrologerParticipant->user->astrologer;
        $elapsedSeconds = (int) $validated['seconds'];
        $chargedRate = (float) ($astrologer?->charged_text_price ?? 0);

        $deduction = app(ChatSessionSettlementService::class)->settle(
            $chat,
            $user,
            $astrologer,
            $astrologerParticipant->user->id,
            $elapsedSeconds,
            $sessionReference,
            $validated['reason'] ?? null
        );

        // Mark live request as ended for admin portal.
        $liveRequest = AdminLiveRequest::where('chat_id', $chat->id)
            ->whereIn('status', [AdminLiveRequest::STATUS_PENDING, AdminLiveRequest::STATUS_RESPONDED])
            ->latest('started_at')
            ->first();
        if ($liveRequest) {
            app(AdminLiveRequestService::class)->markEnded($liveRequest->id, $elapsedSeconds);
        }

        return response()->json([
            'success' => true,
            'deduction' => $deduction,
        ]);
    }

    /**
     * Step 1: Create Razorpay Order (`POST /api/user/razorpay/create-order`)
     */
    public function razorpayCreateOrder(Request $request, RazorpayPaymentService $razorpayService)
    {
        $validated = $request->validate([
            'package_id' => ['required', 'integer', 'exists:recharge_packages,id'],
        ]);

        $package = RechargePackage::findOrFail($validated['package_id']);

        try {
            $order = $razorpayService->createOrder(Auth::user(), $package);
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
     * Step 2: Verify Razorpay signature & credit wallet (`POST /api/user/razorpay/verify`)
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
                Auth::user(),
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

        if (! $astrologerUser->astrologer->online) {
            return response()->json([
                'status' => 'error',
                'message' => 'This astrologer is offline. Please choose someone who is available.',
            ], 409);
        }

        $user = Auth::user()->load('wallet');
        $minimumBalance = $astrologerUser->astrologer->charged_call_price * 4;
        if ($user->wallet?->balance < $minimumBalance) {
            return response()->json([
                'status' => 'error',
                'message' => 'You need at least 4 minutes balance to start a call.',
            ], 422);
        }

        if ($astrologerUser->is_busy) {
            return response()->json([
                'status' => 'error',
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

        // Record a pending live request for the admin portal (real-time tracking).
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

        $this->sendNotification(
            $astrologerUser->device_token,
            'Incoming Call',
            Auth::user()->name . ' has started a call. Tap to join.',
            [
                'type' => 'incoming_call',
                'chat_id' => $chat->id,
                'caller_id' => Auth::id(),
            ]
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Call started successfully.',
            'call_history' => $callHistory,
        ]);
    }

    public function callEnd(Request $request, $chatId)
    {
        $validated = $request->validate([
            'elapsed_seconds' => ['nullable', 'integer', 'min:0'],
            'deduction' => ['nullable', 'numeric', 'min:0'],
            'status' => ['required', 'in:answered,ended,missed,rejected,failed'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $chat = Chat::with('participants.user.roles')->findOrFail($chatId);

        $userParticipant = $chat->participants
            ->filter(fn ($p) => $p->user->hasRole('User'))
            ->first();

        $astrologerParticipant = $chat->participants
            ->filter(fn ($p) => $p->user->hasRole('Astrologer'))
            ->first();

        if (! $userParticipant || ! $astrologerParticipant) {
            return response()->json(['error' => 'Participants missing'], 404);
        }

        abort_unless(in_array(Auth::id(), [$userParticipant->user_id, $astrologerParticipant->user_id], true), 403);

        $user = $userParticipant->user->load('wallet');
        $astrologer = $astrologerParticipant->user->astrologer;
        $chargedRate = (float) ($astrologer?->charged_call_price ?? 0);
        $elapsedSeconds = (int) ($validated['elapsed_seconds'] ?? 0);
        if (isset($validated['deduction']) && ! isset($validated['elapsed_seconds']) && $chargedRate > 0) {
            $elapsedSeconds = (int) round(($validated['deduction'] / $chargedRate) * 60);
        }

        $deduction = DB::transaction(function () use (
            $user,
            $astrologer,
            $astrologerParticipant,
            $chargedRate,
            $elapsedSeconds,
            $validated
        ): float {
            $callHistory = CallHistory::where('user_id', $user->id)
                ->where('astrologer_id', $astrologerParticipant->user->id)
                ->whereNull('ended_at')
                ->latest()
                ->lockForUpdate()
                ->first();

            if (! $callHistory) {
                return 0;
            }

            $user->ensureWallet();
            $userWallet = \App\Models\UserWallet::where('user_id', $user->id)->lockForUpdate()->firstOrFail();
            $requestedDeduction = round(($elapsedSeconds / 60) * $chargedRate, 2);
            $deduction = min($requestedDeduction, (float) $userWallet->balance);

            if ($deduction > 0) {
                $userWallet->decrement('balance', $deduction);
            }

            $callHistory->update([
                'ended_at' => now(),
                'duration' => $elapsedSeconds,
                'cost' => $deduction,
                'status' => $validated['status'],
                'notes' => $validated['reason'] ?? null,
            ]);

            if ($astrologer && $validated['status'] === 'answered') {
                $earning = min(
                    $deduction,
                    round(($elapsedSeconds / 60) * (float) $astrologer->asked_call_price, 2)
                );
                app(AstrologerWalletService::class)->recordEarning(
                    $astrologer,
                    'call_history',
                    $callHistory->id,
                    'Call session earnings',
                    $earning
                );
            }

            return $deduction;
        });

        // Mark live request as ended/rejected for admin portal.
        $liveRequest = AdminLiveRequest::where('chat_id', $chat->id)
            ->whereIn('status', [AdminLiveRequest::STATUS_PENDING, AdminLiveRequest::STATUS_RESPONDED])
            ->latest('started_at')
            ->first();
        if ($liveRequest) {
            if (in_array($validated['status'], ['rejected', 'missed', 'failed'])) {
                app(AdminLiveRequestService::class)->markRejected($liveRequest->id);
            } else {
                app(AdminLiveRequestService::class)->markEnded($liveRequest->id, $elapsedSeconds);
            }
        }

        return response()->json([
            'success' => true,
            'deduction' => $deduction,
        ]);
    }

    public function chatSessions()
    {
        $sessions = ChatSession::with(['chat', 'user', 'astrologer.astrologer', 'astrologer.details'])
            ->where('user_id', Auth::id())
            ->latest()
            ->paginate(20);

        return response()->json([
            'status' => 'success',
            'message' => 'Chat sessions fetched successfully!',
            'sessions' => $sessions,
        ]);
    }

    public function callHistory()
    {
        $history = CallHistory::with(['user', 'astrologer.astrologer'])
            ->where('user_id', Auth::id())
            ->latest()
            ->get();

        return response()->json([
            'status' => 'success',
            'message' => 'Call history fetched successfully!',
            'history' => $history,
        ]);
    }

    public function signal(Request $request)
    {
        broadcast(new CallSignal(
            (int) $request->roomId,
            $request->type,
            $request->data,
            Auth::id()
        ))->toOthers();

        return response()->json(['status' => 'ok']);
    }

    public function updateCallStatus(Request $request)
    {
        $chat = Chat::with('participants.user.roles')->findOrFail($request->chatId);

        $userParticipant = $chat->participants->filter(fn ($p) => $p->user->hasRole('User'))->first();
        $astrologerParticipant = $chat->participants->filter(fn ($p) => $p->user->hasRole('Astrologer'))->first();

        $callHistory = CallHistory::where('user_id', $userParticipant->user->id)
            ->where('astrologer_id', $astrologerParticipant->user->id)
            ->latest()
            ->first();

        if ($callHistory) {
            $updateData = ['status' => $request->status];

            if (in_array($request->status, ['ended', 'failed'])) {
                $updateData['ended_at'] = now();
                $updateData['duration'] = 0;
                $updateData['cost'] = 0;
            }

            $callHistory->update($updateData);
            $callHistory->refresh();

            // Sync live-request tracking for the admin portal.
            $liveRequest = AdminLiveRequest::where('chat_id', $chat->id)
                ->where('type', AdminLiveRequest::TYPE_CALL)
                ->whereIn('status', [AdminLiveRequest::STATUS_PENDING, AdminLiveRequest::STATUS_RESPONDED])
                ->latest('started_at')
                ->first();

            if ($liveRequest) {
                if ($request->status === 'answered') {
                    app(AdminLiveRequestService::class)->markResponded($liveRequest->id);
                } elseif ($request->status === 'missed') {
                    app(AdminLiveRequestService::class)->markRejected($liveRequest->id);
                } elseif (in_array($request->status, ['ended', 'failed'])) {
                    app(AdminLiveRequestService::class)->markEnded($liveRequest->id, $callHistory->duration);
                }
            }
        }

        return response()->json([
            'success' => true,
            'call_history' => $callHistory ? $callHistory->toArray() : null,
        ]);
    }

    public function transactions()
    {
        $transactions = Order::where('user_id', Auth::id())->latest()->get();

        return response()->json([
            'status' => 'success',
            'message' => 'Transactions fetched successfully!',
            'transactions' => $transactions,
        ]);
    }

    public function updateProfile(ProfileUpdateRequest $request)
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return response()->json([
            'status' => 'success',
            'message' => 'Profile updated successfully.',
            'user' => $request->user(),
        ]);
    }

    public function destroyProfile(Request $request)
    {
        $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();
        Auth::logout();
        $user->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Account deleted successfully.',
        ]);
    }
}
