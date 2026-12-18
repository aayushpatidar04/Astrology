<?php

namespace App\Http\Controllers;

use App\Events\AstrologerStatusChanged;
use App\Events\AstrologerStatusUpdated;
use App\Events\MessageSent;
use App\Http\Requests\ProfileUpdateRequest;
use App\Models\AdminLiveRequest;
use App\Models\CallHistory;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\User;
use App\Services\AdminLiveRequestService;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class AstrologerController extends Controller
{
    protected array $middleware = [
        'auth',
        'role:Astrologer',
    ];

    public function dashboard()
    {
        return Inertia::render('Dashboard/Astrologer/Dashboard', [
            'user' => Auth::user()?->load(['astrologer', 'wallet']),
        ]);
    }

    public function status(Request $request)
    {
        $request->validate([
            'online' => 'required|boolean'
        ]);
        try {
            $astrologer = Auth::user()->astrologer;

            if (! $astrologer) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Astrologer profile not found',
                ], 404);
            }

            $astrologer->update([
                'online' => $request->online,
            ]);

            broadcast(new AstrologerStatusChanged($astrologer->user_id, $request->online))->toOthers();
            broadcast(new AstrologerStatusUpdated(
                $astrologer->id,
                (bool) Auth::user()->is_busy,
                (bool) $astrologer->online
            ))->toOthers();

            return response()->json([
                'status' => 'success',
                'online' => $astrologer->online,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update status',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function getStatus(Request $request, $id = null)
    {
        $astrologer = $id ? \App\Models\Astrologer::find($id) : Auth::user()?->astrologer;

        if (! $astrologer) {
            return response()->json([
                'status' => 'error',
                'message' => 'Astrologer profile not found',
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'astrologer_id' => $astrologer->id,
            'user_id' => $astrologer->user_id,
            'online' => (bool) $astrologer->online,
            'is_busy' => (bool) $astrologer->user?->is_busy,
        ]);
    }

    public function chats($id = null)
    {
        $user = Auth::user();

        $chats = $user->chats()
            ->where(function ($query) {
                $query->whereHas('messages')
                    ->orWhereHas('sessions', fn ($sessions) => $sessions->whereNull('ended_at'));
            })
            ->with([
                'participants.user',
                'messages' => function ($q) {
                    $q->latest()->limit(1);
                }
            ])
            ->withMax('messages', 'created_at')
            ->orderByDesc('messages_max_created_at')
            ->get();

        $chat = null;
        $messages = [];

        if ($id) {
            $chat = Chat::with(['participants.user', 'messages.user'])->findOrFail($id);
            abort_unless($chat->participants->contains('user_id', $user->id), 403);
            $messages = $chat->messages;
        }

        $sessionReference = null;
        if ($chat) {
            $userId = $chat->participants
                ->firstWhere('user_id', '!=', $user->id)
                ?->user_id;

            if ($userId) {
                $sessionReference = ChatSession::startFor($chat, $userId, $user->id)->session_reference;
            }
        }

        return Inertia::render('Dashboard/Astrologer/Chats', [
            'user'  => $user->load('astrologer'),
            'chats' => $chats,
            'chat'     => $chat,
            'messages' => $messages,
            'sessionReference' => $sessionReference,
        ]);
    }

    public function storeMessage(Request $request, $id)
    {
        $request->validate([
            'message' => 'required|string|max:1000',
        ]);

        $chat = Chat::findOrFail($id);

        // Create the new message
        $message = ChatMessage::create([
            'chat_id'   => $chat->id,
            'user_id' => Auth::id(),
            'message'   => $request->message,
        ]);

        broadcast(new MessageSent($message))->toOthers();

        // If this is the astrologer's first message in the chat, mark the live
        // request as responded so the admin portal reflects pickup in real time.
        $astrologerMessageCount = ChatMessage::where('chat_id', $chat->id)
            ->where('user_id', Auth::id())
            ->count();
        if ($astrologerMessageCount === 1) {
            $liveRequest = AdminLiveRequest::where('chat_id', $chat->id)
                ->where('type', AdminLiveRequest::TYPE_CHAT)
                ->where('status', AdminLiveRequest::STATUS_PENDING)
                ->latest('started_at')
                ->first();
            if ($liveRequest) {
                app(AdminLiveRequestService::class)->markResponded($liveRequest->id);
            }
        }

        return response()->json([
            'success' => true,
            'message' => $message,
        ]);
    }

    public function edit(Request $request): Response
    {
        return Inertia::render('Dashboard/Astrologer/Profile', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => session('status'),
            'user' => Auth::user()?->load('astrologer'),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name'  => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users')->ignore($request->user()->id)],
            'phone' => ['required', 'numeric', 'digits:10', Rule::unique('users')->ignore($request->user()->id)],
        ]);

        $request->user()->fill($validated);

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return Redirect::route('astrologer.profile.edit');
    }

    public function updateAstrologer(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'bio'             => ['required', 'string'],
            'expertise'       => ['required', 'array'],
            'experience_years' => ['required', 'numeric'],
            'profile_image' => ['required'],
            'documents'        => ['nullable', 'array'],
            'documents.*.name' => ['required_with:documents', 'string'],
            'documents.*.file'          => ['nullable', 'file', 'mimes:pdf,jpg,png', 'max:2048'],
            'documents.*.document_path' => ['nullable', 'string'],
        ]);

        if ($request->hasFile('profile_image')) {
            $file = $request->profile_image;
            $ext = $file->getClientOriginalExtension();
            $filename = '_' . $request->user()->phone . '_.' . $ext;
            $file->move(public_path('uploads/astrologer_profile/'), $filename);
            $validated['profile_image'] = 'uploads/astrologer_profile/' . $filename;
        }

        $docs = [];
        if ($request->has('documents')) {
            foreach ($request->documents as $doc) {
                $path = $doc['document_path'] ?? null;

                if (!empty($doc['file'])) {
                    $ext      = $doc['file']->getClientOriginalExtension();
                    $slugName = Str::slug($doc['name']);
                    $filename = '_' . $request->user()->phone . '_' . $slugName . '_.' . $ext;
                    $doc['file']->move(public_path('uploads/documents/'), $filename);
                    $path = 'uploads/documents/' . $filename;
                }

                $docs[] = [
                    'name'          => $doc['name'],
                    'document_path' => $path,
                ];
            }
        }

        $validated['documents'] = $docs;

        $astrologer = $request->user()->astrologer;
        $oldDocs = $astrologer->documents ?? [];
        $normalizedOldDocs = collect($oldDocs)
            ->map(fn ($doc) => [
                'name' => data_get($doc, 'name'),
                'document_path' => data_get($doc, 'document_path'),
            ])
            ->values()
            ->all();
        $documentsChanged = $docs !== $normalizedOldDocs;
        $oldImage = $astrologer->profile_image;
        $astrologer->fill($validated);

        if ($documentsChanged) {
            $astrologer->status = 'pending_verification';
            $astrologer->verified_by = null;
            $astrologer->verified_at = null;
            $astrologer->online = false;
        }

        $astrologer->save();

        if ($request->hasFile('profile_image') && $oldImage && file_exists(public_path($oldImage))) {
            @unlink(public_path($oldImage));
        }

        $oldPaths = collect($oldDocs)->pluck('document_path')->filter();
        $newPaths = collect($docs)->pluck('document_path')->filter();
        $removedPaths = $oldPaths->diff($newPaths);

        // Unlink removed files
        foreach ($removedPaths as $removed) {
            if ($removed && file_exists(public_path($removed))) {
                @unlink(public_path($removed));
            }
        }

        return Redirect::route('astrologer.profile.edit');
    }
    
    public function rejectChat(Request $request, $chatId)
    {
        $userId = Auth::id();
        $chat = Chat::whereHas('participants', function ($q) use ($userId) {
            $q->where('user_id', $userId);
        })->findOrFail($chatId);

        ChatSession::where('chat_id', $chatId)
            ->whereNull('ended_at')
            ->update([
                'ended_by' => 'astrologer',
                'ended_at' => now(),
            ]);

        // Mark the live request as rejected for the admin portal.
        $liveRequest = AdminLiveRequest::where('chat_id', $chatId)
            ->whereIn('status', [AdminLiveRequest::STATUS_PENDING, AdminLiveRequest::STATUS_RESPONDED])
            ->latest('started_at')
            ->first();
        if ($liveRequest) {
            app(AdminLiveRequestService::class)->markRejected($liveRequest->id);
        }

        $astrologerName = Auth::user()->name;

        broadcast(new \App\Events\ChatRequestRejected($chatId, $astrologerName));

        return response()->json([
            'status' => 'success',
            'message' => 'Chat request rejected successfully.',
        ]);
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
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

    public function showCall($id = null)
    {
        $user = User::findOrFail($id);
        $astrologer = auth()->user()->load('astrologer');

        $chat = Chat::whereHas('participants', function ($q) use ($user) {
            $q->where('user_id', $user->id);
        })
            ->whereHas('participants', function ($q) use ($astrologer) {
                $q->where('user_id', $astrologer->id);
            })
            ->first();

        $history = CallHistory::where('user_id', $user->id)->where('astrologer_id', $astrologer->id)->get();
        return Inertia::render('Dashboard/Astrologer/CallWindow', [
            'user' => $user,
            'chat' => $chat,
            'history'     => $history,
            'astrologer' => $astrologer,
        ]);
    }

    /**
     * Show all call sessions for the astrologer, and optionally a selected call.
     */
    public function calls($id = null)
    {
        $user = Auth::user();
        $astrologer = $user->astrologer;
        // Get latest call per user for this astrologer
        $calls = CallHistory::where('astrologer_id', $user->id)
            ->with('user')
            ->orderByDesc('created_at')
            ->get()
            ->unique('user_id')
            ->values();

        $selectedUser = null;
        $chat = null;
        $history = [];
        if ($id) {
            $selectedUser = User::findOrFail($id);
            // Find the chat between astrologer and user (if any)
            $chat = Chat::whereHas('participants', function ($q) use ($selectedUser) {
                    $q->where('user_id', $selectedUser->id);
                })
                ->whereHas('participants', function ($q) use ($astrologer) {
                    $q->where('user_id', $astrologer->user_id);
                })
                ->first();
            // All call history between this astrologer and the selected user
            $history = CallHistory::where('astrologer_id', $astrologer->user_id)
                ->where('user_id', $selectedUser->id)
                ->get();
        }
        
        return Inertia::render('Dashboard/Astrologer/Calls', [
            'user' => $selectedUser,
            'chat' => $chat,
            'calls' => $calls,
            'history' => $history,
            'astrologer' => $user->load('astrologer'),
        ]);
    }
}
