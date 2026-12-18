<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminLiveRequest;
use App\Models\User;
use App\Services\AdminLiveRequestService;
use Illuminate\Http\Request;

class AdminLiveRequestController extends Controller
{
    protected array $middleware = [
        'auth',
        'role:Admin',
    ];

    /**
     * List live/past chat & call requests for the admin portal.
     */
    public function index(Request $request)
    {
        $query = AdminLiveRequest::with(['user', 'astrologer'])
            ->when($request->filled('status'), fn($q) => $q->where('status', $request->status))
            ->when($request->filled('type'), fn($q) => $q->where('type', $request->type))
            ->latest('started_at');

        $requests = $query->paginate(20)->withQueryString();

        $stats = [
            'pending' => AdminLiveRequest::pending()->count(),
            'responded' => AdminLiveRequest::responded()->count(),
            'rejected' => AdminLiveRequest::rejected()->count(),
            'ended' => AdminLiveRequest::ended()->count(),
            'total' => AdminLiveRequest::count(),
        ];

        return inertia('Dashboard/Admin/LiveRequests/Index', [
            'requests' => $requests,
            'stats' => $stats,
            'filters' => [
                'status' => $request->string('status'),
                'type' => $request->string('type'),
            ],
        ]);
    }

    /**
     * Astrologer picks up / accepts a pending request (status → responded).
     */
    public function respond(Request $request, AdminLiveRequest $liveRequest, AdminLiveRequestService $service)
    {
        $request->validate([
            'chat_id' => ['nullable', 'integer', 'exists:chats,id'],
        ]);

        $updated = $service->markResponded($liveRequest->id);
        if (! $updated) {
            return response()->json([
                'status' => 'error',
                'message' => 'Request not found or already finalized.',
            ], 409);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Request marked as responded.',
            'request' => $updated,
        ]);
    }

    /**
     * Astrologer declines a request (status → rejected).
     */
    public function reject(Request $request, AdminLiveRequest $liveRequest, AdminLiveRequestService $service)
    {
        $updated = $service->markRejected($liveRequest->id);
        if (! $updated) {
            return response()->json([
                'status' => 'error',
                'message' => 'Request not found or already finalized.',
            ], 409);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Request marked as rejected.',
            'request' => $updated,
        ]);
    }

    /**
     * Mark a request as ended (session/call finished).
     */
    public function end(Request $request, AdminLiveRequest $liveRequest, AdminLiveRequestService $service)
    {
        $request->validate([
            'duration_seconds' => ['nullable', 'integer', 'min:0'],
        ]);

        $updated = $service->markEnded($liveRequest->id, $request->integer('duration_seconds'));
        if (! $updated) {
            return response()->json([
                'status' => 'error',
                'message' => 'Request not found or already finalized.',
            ], 409);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Request marked as ended.',
            'request' => $updated,
        ]);
    }

    /**
     * Admin nudges an astrologer to pick up a pending request.
     * Highlights the row on the admin panel in real time.
     */
    public function notify(Request $request, AdminLiveRequest $liveRequest, AdminLiveRequestService $service)
    {
        $updated = $service->notify($liveRequest->id);
        if (! $updated) {
            return response()->json([
                'status' => 'error',
                'message' => 'Pending request not found.',
            ], 409);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Astrologer notified.',
            'request' => $updated,
        ]);
    }
}
