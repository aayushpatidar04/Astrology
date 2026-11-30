<?php

use App\Models\User;

test('API logout clears the device token and revokes the current access token', function () {
    $user = User::factory()->create([
        'device_token' => 'device-token-value',
    ]);
    $token = $user->createToken('test-token');

    $this->withToken($token->plainTextToken)
        ->postJson('/api/logout')
        ->assertOk()
        ->assertJsonPath('status', 'success');

    expect($user->fresh()->device_token)->toBeNull();
    $this->assertDatabaseMissing('personal_access_tokens', [
        'id' => $token->accessToken->id,
    ]);
});

test('API logout requires authentication', function () {
    $this->postJson('/api/logout')
        ->assertUnauthorized();
});
