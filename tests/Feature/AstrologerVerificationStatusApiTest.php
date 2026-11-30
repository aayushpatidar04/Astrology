<?php

use App\Models\Astrologer;
use App\Models\User;

test('verification status endpoint returns the signed-in astrologer status', function () {
    $user = User::factory()->create();
    $astrologer = Astrologer::create([
        'user_id' => $user->id,
        'expertise' => ['Vedic'],
        'experience_years' => 2,
        'profile_image' => 'astrologer.jpg',
        'status' => 'pending',
    ]);

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/astrologer-verification-status')
        ->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('user.id', $user->id)
        ->assertJsonPath('user.astrologer.id', $astrologer->id)
        ->assertJsonPath('user.astrologer.status', 'pending')
        ->assertJsonMissingPath('user.astrologer.documents');
});

test('verification status endpoint returns a null astrologer for a non-astrologer account', function () {
    $user = User::factory()->create();

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/astrologer-verification-status')
        ->assertOk()
        ->assertJsonPath('user.id', $user->id)
        ->assertJsonPath('user.astrologer', null);
});

test('verification status endpoint requires authentication', function () {
    $this->getJson('/api/astrologer-verification-status')
        ->assertUnauthorized();
});
