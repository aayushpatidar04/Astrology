<?php

namespace App\Services;

use App\Events\AdminLiveRequestBroadcast;
use App\Models\AdminLiveRequest;
use App\Models\User;
use Illuminate\Support\Carbon;

class AdminLiveRequestService
{
    /**
     * Record a newly started chat or call request (status: pending).
     *
     * @return AdminLiveRequest
     */
    public function recordStart(string $type, User $user, User $astrologerUser, ?int $chatId, ?string $roomId): AdminLiveRequest
    {
        $request = AdminLiveRequest::create([
            'type' => $type,
            'user_id' => $user->id,
            'astrologer_id' => $astrologerUser->id,
            'chat_id' => $chatId,
            'room_id' => $roomId,
            'status' => AdminLiveRequest::STATUS_PENDING,
            'started_at' => now(),
        ]);

        broadcast(new AdminLiveRequestBroadcast('created', $this->payload($request, $user, $astrologerUser)));

        return $request;
    }

    /**
     * Mark a request as responded (astrologer picked up / accepted).
     */
    public function markResponded(int $requestId): ?AdminLiveRequest
    {
        $request = AdminLiveRequest::whereKey($requestId)
            ->where('status', AdminLiveRequest::STATUS_PENDING)
            ->first();

        if (! $request) {
            return null;
        }

        $request->update([
            'status' => AdminLiveRequest::STATUS_RESPONDED,
            'responded_at' => now(),
        ]);

        broadcast(new AdminLiveRequestBroadcast('responded', $this->payload($request, $request->user, $request->astrologer)));

        return $request->fresh();
    }

    /**
     * Mark a request as rejected (astrologer declined).
     */
    public function markRejected(int $requestId): ?AdminLiveRequest
    {
        $request = AdminLiveRequest::whereKey($requestId)
            ->whereIn('status', [AdminLiveRequest::STATUS_PENDING, AdminLiveRequest::STATUS_RESPONDED])
            ->first();

        if (! $request) {
            return null;
        }

        $request->update([
            'status' => AdminLiveRequest::STATUS_REJECTED,
            'ended_at' => now(),
        ]);

        broadcast(new AdminLiveRequestBroadcast('rejected', $this->payload($request, $request->user, $request->astrologer)));

        return $request->fresh();
    }

    /**
     * Mark a request as ended (session/call finished).
     */
    public function markEnded(int $requestId, ?int $durationSeconds = null): ?AdminLiveRequest
    {
        $request = AdminLiveRequest::whereKey($requestId)
            ->whereIn('status', [AdminLiveRequest::STATUS_PENDING, AdminLiveRequest::STATUS_RESPONDED])
            ->first();

        if (! $request) {
            return null;
        }

        $request->update([
            'status' => AdminLiveRequest::STATUS_ENDED,
            'ended_at' => now(),
            'duration_seconds' => $durationSeconds,
        ]);

        broadcast(new AdminLiveRequestBroadcast('ended', $this->payload($request, $request->user, $request->astrologer)));

        return $request->fresh();
    }

    /**
     * Admin notifies an astrologer to pick up a pending request.
     * Broadcasts a notify action so the admin UI can highlight the row.
     */
    public function notify(int $requestId): ?AdminLiveRequest
    {
        $request = AdminLiveRequest::whereKey($requestId)
            ->where('status', AdminLiveRequest::STATUS_PENDING)
            ->first();

        if (! $request) {
            return null;
        }

        broadcast(new AdminLiveRequestBroadcast('notify', $this->payload($request, $request->user, $request->astrologer)));

        return $request;
    }

    /**
     * Build a serializable payload including related names.
     *
     * @return array
     */
    protected function payload(AdminLiveRequest $request, User $user, User $astrologerUser): array
    {
        return [
            'id' => $request->id,
            'type' => $request->type,
            'user_id' => $request->user_id,
            'astrologer_id' => $request->astrologer_id,
            'chat_id' => $request->chat_id,
            'room_id' => $request->room_id,
            'status' => $request->status,
            'started_at' => $request->started_at?->toDateTimeString(),
            'responded_at' => $request->responded_at?->toDateTimeString(),
            'ended_at' => $request->ended_at?->toDateTimeString(),
            'duration_seconds' => $request->duration_seconds,
            'created_at' => $request->created_at?->toDateTimeString(),
            'user_name' => $user->name,
            'user_phone' => $user->phone,
            'astrologer_name' => $astrologerUser->name,
            'astrologer_phone' => $astrologerUser->phone,
        ];
    }
}
