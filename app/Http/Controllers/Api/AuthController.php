<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Astrologer;
use App\Models\User;
use App\Models\UserDetail;
use App\Services\AstrologerUploadService;
use App\Services\WhatsAppOtpService;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class AuthController extends Controller
{

    public function sendOtp(Request $request, WhatsAppOtpService $otpService)
    {
        try {
            $validated = $request->validate([
                'phone' => [
                    'required',
                    'digits:10',
                ],
            ]);

            // Block admin users from logging in via API OTP flow; they must use the web login.
            $existingUser = User::where('phone', $validated['phone'])->first();
            if ($existingUser && $existingUser->hasRole('Admin')) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Administration need to login through WEB',
                ], 403);
            }

            $otpService->send($validated['phone']);

            return response()->json([
                'status' => 'success',
                'message' => 'OTP sent successfully',
            ]);

        } catch (ValidationException $e) {

            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $e->errors(),
            ], 422);

        } catch (RuntimeException $exception) {

            report($exception);

            return response()->json([
                'status' => 'error',
                'message' => 'Unable to send an OTP right now.',
            ], 503);
        }
    }

    public function verifyOtp(Request $request, WhatsAppOtpService $otpService)
    {
        $validated = $request->validate([
            'phone' => ['required', 'digits:10'],
            'otp' => ['required', 'digits:6'],
        ]);

        if (! $otpService->consume($validated['phone'], $validated['otp'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'The OTP is invalid or has expired.',
            ], 422);
        }

        $user = User::with(['astrologer', 'details'])->where('phone', $validated['phone'])->first();

        if ($user) {
            // Existing user → login and return user + token
            $token = $user->createToken('myastrosathi')->plainTextToken;
            $user->web_token = $token;
            $user->save();
            return response()->json([
                'status' => 'success',
                'message' => 'Phone verified successfully. Logged in.',
                'user' => $user,
                'token' => $token,
            ], 200);
        } else {
            // New user → just return verified status so frontend can redirect to registration
            return response()->json([
                'status' => 'success',
                'message' => 'Phone verified successfully. Please proceed to registration.',
            ], 200);
        }
    }

    // -------------------------------------------------------------Astrologers APIs-------------------------------------------------------------
    /**
     * Register a new astrologer
     *
     * This endpoint creates a user with the role "Astrologer", saves their profile details,
     * uploads a profile image, and returns an authentication token.
     *
     * @group Astrologer
     *
     * @bodyParam name string required The astrologer's full name.
     * @bodyParam email string required The astrologer's email address. Must be unique.
     * @bodyParam phone string required The astrologer's phone number (10 digits). Must be unique.
     * @bodyParam password string required The password. Must be confirmed with password_confirmation.
     * @bodyParam password_confirmation string required The password confirmation.
     * @bodyParam bio string optional A short astrologer biography.
     * @bodyParam expertise array required List of expertise areas. Example: ["Vedic","Tarot"]
     * @bodyParam experience_years integer required Years of experience. Example: 5
     * @bodyParam profile_image file required The astrologer's profile image (jpeg, png, jpg, webp).
     * @bodyParam documents array optional Supporting documents, up to 10 entries.
     * @bodyParam documents.*.name string required_with:documents The document label.
     * @bodyParam documents.*.file file required_with:documents PDF, JPG, JPEG, or PNG, maximum 2 MB.
     *
     * @response 200 {
     *   "status": "success",
     *   "user": {
     *     "id": 1,
     *     "name": "Aayush",
     *     "email": "aayush@example.com",
     *     "phone": "9876543210"
     *   },
     *   "astrologer": {
     *     "id": 1,
     *     "user_id": 1,
     *     "expertise": ["Vedic"],
     *     "experience_years": 5,
     *     "profile_image": "uploads/astrologer_profile/uuid.jpg",
     *     "documents": [{"name": "Certificate", "document_path": "uploads/documents/uuid.pdf"}],
     *     "status": "pending_verification"
     *   },
     *   "token": "1|abcdef123456..."
     * }
     */
    public function registerAstrologer(Request $request, AstrologerUploadService $uploadService)
    {
        try {
            $data = $request->validate([
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'email', 'unique:users,email'],
                'phone' => ['required', 'digits:10', 'unique:users,phone'],
                'password' => ['required', 'confirmed'],
                'bio' => ['nullable', 'string', 'max:5000'],
                'expertise' => ['required', 'array', 'min:1'],
                'expertise.*' => ['required', 'string', 'max:255'],
                'experience_years' => ['required', 'integer', 'min:0', 'max:80'],
                'profile_image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
                'documents' => ['nullable', 'array', 'max:10'],
                'documents.*.name' => ['required_with:documents', 'string', 'max:255'],
                'documents.*.file' => ['required_with:documents', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:2048'],
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $e->errors(),
            ], 422);
        }

        $uploadedPaths = [];
        DB::beginTransaction();

        try {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'phone' => $data['phone'],
                'password' => Hash::make($data['password']),
            ]);

            $user->assignRole('Astrologer');
            $user->ensureWallet();

            $profileImageFile = $request->file('profile_image');
            if (! $profileImageFile instanceof UploadedFile) {
                throw ValidationException::withMessages([
                    'profile_image' => 'The profile image upload is required.',
                ]);
            }

            $profileImage = $uploadService->store($profileImageFile, 'uploads/astrologer_profile');
            $uploadedPaths[] = $profileImage;

            $documents = [];
            foreach ($data['documents'] ?? [] as $index => $document) {
                $documentFile = $request->file("documents.{$index}.file");
                if (! $documentFile instanceof UploadedFile) {
                    throw ValidationException::withMessages([
                        "documents.{$index}.file" => 'The document upload is required.',
                    ]);
                }

                $documentPath = $uploadService->store(
                    $documentFile,
                    'uploads/documents'
                );
                $uploadedPaths[] = $documentPath;
                $documents[] = [
                    'name' => $document['name'],
                    'document_path' => $documentPath,
                ];
            }

            $astrologer = Astrologer::create([
                'user_id' => $user->id,
                'bio' => $data['bio'] ?? null,
                'expertise' => $data['expertise'],
                'experience_years' => $data['experience_years'],
                'documents' => $documents ?: null,
                'profile_image' => $profileImage,
                'status' => 'pending_verification',
            ]);

            $token = $user->createToken('myastrosathi')->plainTextToken;

            DB::commit();

            return response()->json([
                'status' => 'success',
                'user' => $user,
                'astrologer' => $astrologer,
                'token' => $token,
            ], 200);
        } catch (\Throwable $e) {
            DB::rollBack();
            $uploadService->delete($uploadedPaths);
            report($e);

            return response()->json([
                'status' => 'error',
                'message' => 'Registration failed. Please try again.',
            ], 500);
        }
    }

    public function loginAstrologer(Request $request)
    {
    }

    public function logout(Request $request)
    {
        $user = $request->user();

        DB::transaction(function () use ($user) {
            $user->device_token = null;
            $user->save();
            $user->currentAccessToken()->delete();
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Logged out successfully',
        ], 200);
    }

    // -------------------------------------------------------------Astrologers APIs-------------------------------------------------------------
    public function registerUser(Request $request)
    {
        try {
            $data = $request->validate([
                'name' => 'required',
                'email' => 'required|unique:users,email',
                'phone' => 'required|unique:users|numeric|digits:10',
                'password' => 'required|confirmed',
                'dob' => 'nullable|date',
                'birth_time' => 'nullable',
                'gender' => 'nullable|in:male,female,other',
                'location' => 'nullable',
                'preferred_language' => 'nullable',
                'profile_image' => 'nullable|image',
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $e->errors(),
            ], 422);
        }

        DB::beginTransaction();

        try {

            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'phone' => $data['phone'],
                'password' => Hash::make($data['password'])
            ]);

            $user->assignRole('User');
            $user->ensureWallet();

            $image = null;
            if ($request->hasFile('profile_image')) {
                $file = $request->profile_image;
                $ext = $file->getClientOriginalExtension();
                $image = '_' . $data['phone'] . '_.' . $ext;
                $file->move(public_path('uploads/user_profile/'), $image);
            }

            $details = UserDetail::create([
                'user_id' => $user->id,
                'profile_image' => $image ? 'uploads/user_profile/' . $image : null,
                'dob' => $data['dob'],
                'birth_time' => $data['birth_time'],
                'gender' => $data['gender'],
                'location' => $data['location'],
                'preferred_language' => $data['preferred_language'],
            ]);

            $token = $user->createToken('myastrosathi')->plainTextToken;

            DB::commit();

            return response()->json([
                'status' => 'success',
                'user' => $user,
                'details' => $details,
                'token' => $token,
            ], 200);
        } catch (\Exception $e) {
            DB::rollBack();
            report($e);

            return response()->json([
                'status' => 'error',
                'message' => 'Registration failed. Please try again.',
            ], 500);
        }
    }

    public function storeDeviceToken(Request $request)
    {
        try {
            $request->validate([
                'device_token' => 'required|string',
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $e->errors(),
            ], 422);
        }

        $user = Auth::user();
        $user->device_token = $request->device_token;
        $user->save();

        return response()->json([
            'status' => true,
            'message' => 'Device token stored successfully'
        ]);
    }
}
