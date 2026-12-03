<?php

namespace App\Http\Controllers\Api\Auth;


use App\Enums\UserRole;
use Illuminate\Support\Facades\Http;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserVerification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Kreait\Firebase\Auth as FirebaseAuth;
use Kreait\Firebase\Exception\Auth\FailedToVerifyToken;
use Kreait\Firebase\Factory;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AuthController extends Controller
{
    private ?FirebaseAuth $firebaseAuth = null;

    private function getFirebaseAuth(): FirebaseAuth
    {
        if ($this->firebaseAuth === null) {
            $this->firebaseAuth = (new Factory)
                ->withServiceAccount(config('services.firebase.credentials'))
                ->createAuth();
        }
        return $this->firebaseAuth;
    }

    private function decodeIdToken(string $idToken)
    {
        try {
            return $this->getFirebaseAuth()->verifyIdToken($idToken);
        } catch (FailedToVerifyToken $e) {
            throw new HttpException(401, 'Invalid or expired Firebase token.');
        }
    }

    public function verifyGoogleToken(Request $request)
    {
        $request->validate([
            'id_token' => ['required', 'string'],
        ]);

        $claims = $this->decodeIdToken($request->id_token)->claims();

        $googleUid = $claims->get('sub');
        $email = $claims->get('email');
        $name = $claims->get('name');

        /*
        |--------------------------------------------------------------------------
        | 1. Find existing Google user (by google_uid)
        |--------------------------------------------------------------------------
        */

        $user = User::where('google_uid', $googleUid)->first();

        $isNew = false;

        /*
        |--------------------------------------------------------------------------
        | 2. Try to link an existing email account
        |--------------------------------------------------------------------------
        */

        if (! $user && $email) {
            $user = User::where('email', $email)
                ->whereNull('google_uid')
                ->first();

            if ($user) {
                $user->update([
                    'google_uid' => $googleUid,
                    'email_verified_at' => $user->email_verified_at ?? now(),
                ]);
            }
        }

        /*
        |--------------------------------------------------------------------------
        | 3. Create new Laravel user
        |--------------------------------------------------------------------------
        */

        if (! $user) {
            $user = User::create([
                'name' => $name ?? 'New User',
                'email' => $email,
                'google_uid' => $googleUid,
                'email_verified_at' => $email ? now() : null,
            ]);

            $isNew = true;
        }

        /*
        |--------------------------------------------------------------------------
        | 4. Create Laravel Sanctum token
        |--------------------------------------------------------------------------
        */

        $token = $user->createToken('api-token')->plainTextToken;

        return response()->json([
            'user' => $user->fresh(),
            'token' => $token,
            'is_new' => $isNew,
        ]);
    }

    public function register(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required_without:phone', 'nullable', 'email', 'unique:users,email'],
            'phone' => ['required_without:email', 'nullable', 'string', 'max:30', 'unique:users,phone'],
            'password' => ['required', 'string', 'min:8'],
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'phone' => $request->phone,
            'password' => Hash::make($request->password),

        ]);

        // Create a new verification code in the database for this user. Check if we are verifying their email or phone. Generate a random 6-digit code, and set it to expire in 15 minutes.
        $verification = UserVerification::create([
            'user_id' => $user->id,
            'type' => $request->email ? 'email' : 'phone',
            'code' => (string) random_int(100000, 999999),
            'expires_at' => now()->addMinute(15),
        ]);

        if ($verification->type === 'phone') {
            $phoneInput = $request->identifier ?? $request->phone;
            $formattedPhone = preg_replace('/^0/', '885', $phoneInput);

            \Illuminate\Support\Facades\Http::withToken(env('MOCEAN_API_TOKEN'))
                ->asForm()
                ->post('https://rest.moceanapi.com/rest/2/sms', [
                    'mocean-from' => 'MOCEAN',
                    'mocean-to' => $formattedPhone,
                    'mocean-text' => "Your Phum Kasikor verification code is {$verification->code}"
                ]);
        }

        $token = $user->createToken('api-token')->plainTextToken;

        return response()->json([
            'user' => $user,
            'token' => $token,
        ], 201);
    }

    public function verify(Request $request)
    {
        $request->validate([
            'user_id' => ['required', 'exists:users,id'],
            'code' => ['required', 'string'],
        ]);

        //find the most recent verification code for this user that matches the code they typed in, but ONLY if the code is still active and hasn't expired yet.
        $verification = UserVerification::where('user_id', $request->user_id)
            ->where('code', $request->code)
            ->where('expires_at', '>=', now())
            ->latest('id')
            ->first();

        if (!$verification) {
            return response()->json(['message' => 'Invalid or expired code'], 422);
        }

        $user = User::findOrFail($request->user_id);

        if ($verification->type === 'email') {
            $user->email_verified_at = now();
        } else {
            $user->phone_verified_at = now();
        }
        $user->save();

        return response()->json(['message' => 'Verified', 'user' => $user]);
    }

    public function resendOtp(Request $request)
    {
        $request->validate([
            'user_id' => ['required', 'exists:users,id'],
        ]);

        $user = User::findOrFail($request->user_id);

        // Determine verification type based on what's not verified yet
        $type = $user->email_verified_at ? 'phone' : 'email';
        
        // If both are verified, default to phone
        if ($user->phone_verified_at && $user->email_verified_at) {
            $type = 'phone';
        }

        // Generate new verification code
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        // Delete any existing unexpired verification for this user and type
        UserVerification::where('user_id', $user->id)
            ->where('type', $type)
            ->where('expires_at', '>=', now())
            ->delete();

        // Create new verification record
        $verification = UserVerification::create([
            'user_id' => $user->id,
            'type' => $type,
            'code' => $code,
            'expires_at' => now()->addMinutes(10),
        ]);

        // Send OTP via SMS if phone verification
        if ($type === 'phone' && $user->phone) {
            $formattedPhone = $user->phone;
            if (str_starts_with($formattedPhone, '0')) {
                $formattedPhone = '855' . substr($formattedPhone, 1);
            } elseif (!str_starts_with($formattedPhone, '855')) {
                $formattedPhone = '855' . $formattedPhone;
            }

            try {
                \Illuminate\Support\Facades\Http::withToken(env('MOCEAN_API_TOKEN'))
                    ->asForm()
                    ->post('https://rest.moceanapi.com/rest/2/sms', [
                        'mocean-from' => 'MOCEAN',
                        'mocean-to' => $formattedPhone,
                        'mocean-text' => "Your Phum Kasikor verification code is {$verification->code}"
                    ]);
            } catch (\Exception $e) {
                // Log error but don't fail the request
                \Log::error('Failed to send OTP SMS', ['error' => $e->getMessage()]);
            }
        }

        return response()->json(['message' => 'OTP resent successfully']);
    }

    public function login(Request $request)

    /**
     * Authenticate user via email or phone and return a Sanctum access token[cite: 1].
     */
    {
        $request->validate([
            'identifier' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        $user = User::where('email', $request->identifier)
            ->orWhere('phone', $request->identifier)
            ->first();

        if (! $user || !Hash::check($request->password, $user->password)) {
            
            return response()->json(['message' => 'Invalid credentials'], 401);
        }

        $token = $user->createToken('api-token')->plainTextToken;

        return response()->json([
            'user' => $user,
            'token' => $token,
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Logged out']);
    }

    public function changePassword(Request $request)
    {
        $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $user = $request->user();

        if (! Hash::check($request->current_password, $user->password)) {
            return response()->json(['message' => 'Current password is incorrect'], 422);
        }

        $user->password = Hash::make($request->password);
        $user->save();

        return response()->json(['message' => 'Password changed successfully']);
    }

    public function forgotPassword(Request $request)
    {
        $request->validate([
            'email' => ['required_without:phone', 'nullable', 'email'],
            'phone' => ['required_without:email', 'nullable', 'string'],
        ]);

        $user = User::where('email', $request->email)
            ->orWhere('phone', $request->phone)
            ->first();

        if (! $user) {
            return response()->json(['message' => 'User not found'], 404);
        }

        $token = Str::random(60);

        \App\Models\PasswordResetToken::updateOrCreate(
            ['user_id' => $user->id],
            ['token' => Hash::make($token), 'expires_at' => now()->addMinutes(60)]
        );

        return response()->json(['message' => 'Reset token generated', 'token' => $token]);
    }

    public function resetPassword(Request $request)
    {
        $request->validate([
            'token' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $reset = \App\Models\PasswordResetToken::where('expires_at', '>=', now())->get()->first(function ($r) use ($request) {
            return Hash::check($request->token, $r->token);
        });

        if (! $reset) {
            return response()->json(['message' => 'Invalid or expired token'], 422);
        }

        $user = $reset->user;
        $user->password = Hash::make($request->password);
        $user->save();

        $reset->delete();

        return response()->json(['message' => 'Password reset successfully']);
    }
}
