<?php

use App\Models\Astrologer;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Spatie\Permission\Models\Role;

test('updating web astrologer documents returns an approved profile to pending verification', function () {
    $user = User::factory()->create();
    $user->assignRole(Role::findOrCreate('Astrologer', 'web'));

    $astrologer = Astrologer::create([
        'user_id' => $user->id,
        'bio' => 'Experienced astrologer.',
        'expertise' => ['Vedic'],
        'experience_years' => 5,
        'profile_image' => 'uploads/astrologer_profile/current.png',
        'status' => 'verified',
        'online' => true,
        'verified_by' => $user->id,
        'verified_at' => now(),
    ]);

    $this->actingAs($user)
        ->post('/astrologer/astrologer', [
            'bio' => $astrologer->bio,
            'expertise' => ['Vedic'],
            'experience_years' => 5,
            'profile_image' => $astrologer->profile_image,
            'documents' => [
                [
                    'name' => 'Updated Certificate',
                    'file' => UploadedFile::fake()->create('updated-certificate.pdf', 100, 'application/pdf'),
                ],
            ],
        ])
        ->assertRedirect(route('astrologer.profile.edit'));

    $astrologer->refresh();
    expect($astrologer->status)->toBe('pending_verification');
    expect($astrologer->online)->toBeFalse();
    expect($astrologer->verified_by)->toBeNull();
    expect($astrologer->verified_at)->toBeNull();
    expect(File::exists(public_path($astrologer->documents[0]['document_path'])))->toBeTrue();

    File::delete(public_path($astrologer->documents[0]['document_path']));
});
