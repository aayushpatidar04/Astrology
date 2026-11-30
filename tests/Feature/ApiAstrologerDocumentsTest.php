<?php

use App\Models\Astrologer;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Spatie\Permission\Models\Role;

test('astrologer API registration stores supporting documents and starts pending verification', function () {
    $response = $this->post('/api/register-astrologer', [
        'name' => 'API Astrologer',
        'email' => 'api-astrologer@example.com',
        'phone' => '9876543210',
        'password' => 'password',
        'password_confirmation' => 'password',
        'bio' => 'Experienced Vedic astrologer.',
        'expertise' => ['Vedic'],
        'experience_years' => 5,
        'profile_image' => UploadedFile::fake()->image('profile.png'),
        'documents' => [
            [
                'name' => 'Certificate',
                'file' => UploadedFile::fake()->create('certificate.pdf', 100, 'application/pdf'),
            ],
        ],
    ])->assertOk()
        ->assertJsonPath('astrologer.status', 'pending_verification')
        ->assertJsonPath('astrologer.bio', 'Experienced Vedic astrologer.')
        ->assertJsonPath('astrologer.documents.0.name', 'Certificate');

    $astrologer = Astrologer::findOrFail($response->json('astrologer.id'));
    expect($astrologer->documents[0]['document_path'])->toStartWith('uploads/documents/');
    expect(File::exists(public_path($astrologer->documents[0]['document_path'])))->toBeTrue();

    File::delete([
        public_path($astrologer->profile_image),
        public_path($astrologer->documents[0]['document_path']),
    ]);
});

test('uploading new astrologer documents resets verification and takes the profile offline', function () {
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

    $response = $this->actingAs($user, 'sanctum')
        ->post('/api/astrologer/astrologer', [
            'bio' => $astrologer->bio,
            'expertise' => ['Vedic'],
            'experience_years' => 5,
            'documents' => [
                [
                    'name' => 'Updated Certificate',
                    'file' => UploadedFile::fake()->create('updated-certificate.pdf', 100, 'application/pdf'),
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('astrologer.status', 'pending_verification')
        ->assertJsonPath('astrologer.online', false)
        ->assertJsonPath('astrologer.verified_by', null)
        ->assertJsonPath('astrologer.verified_at', null)
        ->assertJsonPath('astrologer.documents.0.name', 'Updated Certificate');

    $documentPath = $response->json('astrologer.documents.0.document_path');
    expect(File::exists(public_path($documentPath)))->toBeTrue();
    File::delete(public_path($documentPath));
});

test('astrologer API document updates reject documents not owned by the profile', function () {
    $user = User::factory()->create();
    $user->assignRole(Role::findOrCreate('Astrologer', 'web'));

    Astrologer::create([
        'user_id' => $user->id,
        'bio' => 'Experienced astrologer.',
        'expertise' => ['Vedic'],
        'experience_years' => 5,
        'profile_image' => 'uploads/astrologer_profile/current.png',
        'status' => 'pending_verification',
    ]);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/astrologer/astrologer', [
            'bio' => 'Experienced astrologer.',
            'expertise' => ['Vedic'],
            'experience_years' => 5,
            'documents' => [
                ['name' => 'Other file', 'document_path' => 'uploads/documents/another-user.pdf'],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('documents.0.document_path');
});
