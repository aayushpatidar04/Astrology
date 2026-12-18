<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdminLiveRequest extends Model
{
    protected $table = 'admin_live_requests';

    protected $fillable = [
        'type',
        'user_id',
        'astrologer_id',
        'chat_id',
        'room_id',
        'status',
        'started_at',
        'responded_at',
        'ended_at',
        'duration_seconds',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'responded_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public const STATUS_PENDING = 'pending';
    public const STATUS_RESPONDED = 'responded';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_ENDED = 'ended';

    public const TYPE_CHAT = 'chat';
    public const TYPE_CALL = 'call';

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function astrologer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'astrologer_id');
    }

    public function chat()
    {
        return $this->belongsTo(Chat::class);
    }

    public function scopePending($query)
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    public function scopeResponded($query)
    {
        return $query->where('status', self::STATUS_RESPONDED);
    }

    public function scopeRejected($query)
    {
        return $query->where('status', self::STATUS_REJECTED);
    }

    public function scopeEnded($query)
    {
        return $query->where('status', self::STATUS_ENDED);
    }

    public function getUserNameAttribute(): string
    {
        return $this->user->name ?? '';
    }

    public function getUserPhoneAttribute(): ?string
    {
        return $this->user->phone;
    }

    public function getAstrologerNameAttribute(): string
    {
        return $this->astrologer->name ?? '';
    }

    public function getAstrologerPhoneAttribute(): ?string
    {
        return $this->astrologer->phone;
    }

    public function getRoomAttribute(): string
    {
        return $this->room_id ?? $this->chat_id ?? '-';
    }
}
