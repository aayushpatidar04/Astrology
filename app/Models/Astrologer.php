<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;

class Astrologer extends Model
{
    use SoftDeletes;

    protected $table = "astrologers";

    protected $fillable = [
        'user_id',
        'bio',
        'expertise',
        'experience_years',
        'documents',
        'profile_image',
        'asked_call_price',
        'charged_call_price',
        'asked_text_price',
        'charged_text_price',
        'online',
        'status',
        'verified_by',
        'verified_at',
    ];

    protected $casts = [
        'expertise' => 'array',
        'documents' => 'array',
        'online' => 'boolean',
    ];

    protected $appends = [
        'average_rating',
        'reviews_count',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function scopeVerified($query)
    {
        return $query->whereIn('status', ['active']);
    }

    public function scopeHuman($query)
    {
        return $query->whereHas('user', function($q) {
            $q->whereNotIn('email', ['acharya.ai@astrology.com', 'acharya.ai@myastrosathi.com']);
        })->verified();
    }

    public function verifier()
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function wallet(): HasOneThrough
    {
        return $this->hasOneThrough(
            UserWallet::class,
            User::class,
            'id',
            'user_id',
            'user_id',
            'id'
        );
    }

    public function reviews()
    {
        return $this->hasMany(AstrologerReview::class, 'astrologer_id');
    }

    public function getAverageRatingAttribute(): float
    {
        return round($this->reviews()->avg('rating') ?? 0.0, 1);
    }

    public function getReviewsCountAttribute(): int
    {
        return $this->reviews()->count();
    }

    public function hasRated(?int $userId = null): bool
    {
        $uid = $userId ?? auth()->id();
        if (!$uid) {
            return false;
        }
        return $this->reviews()->where('user_id', $uid)->exists();
    }
}
