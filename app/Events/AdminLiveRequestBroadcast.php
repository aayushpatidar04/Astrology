<?php

namespace App\Events;

use App\Models\AdminLiveRequest;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Broadcast live chat/call request state changes to the admin portal.
 *
 * Published on the `admin-live-requests` channel (private — only Admins subscribe).
 */
class AdminLiveRequestBroadcast implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param array{id:int, type:string, user_id:int, astrologer_id:int, chat_id:int|null, room_id:string|null, status:string, started_at:string|null, responded_at:string|null, ended_at:string|null, user_name:string|null, astrologer_name:string|null} $request
     */
    public function __construct(public string $action, public array $request)
    {
    }

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('admin-live-requests');
    }

    public function broadcastWith(): array
    {
        return [
            'action' => $this->action,
            'request' => $this->request,
            'broadcast_at' => now()->toDateTimeString(),
        ];
    }
}
