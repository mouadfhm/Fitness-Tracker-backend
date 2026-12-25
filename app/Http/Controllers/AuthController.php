<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\User;
use App\Models\UserDevice;
use Laravel\Sanctum\PersonalAccessToken;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    // Register a new user and generate an auth token
    public function register(Request $request)
    {
        // App versions before the calorie fix sent "Moderate".
        if (is_string($request->input('activity_level'))) {
            $request->merge(['activity_level' => strtolower($request->input('activity_level'))]);
        }
        try {
            $validatedData = $request->validate([
                'name'          => 'required|string|max:255',
                'email'         => 'required|email|unique:users',
                'password'      => 'required|string|min:8|confirmed',
                'age'           => 'nullable|integer|between:' . User::MINIMUM_AGE . ',120',
                'birth_date'    => 'nullable|date|before_or_equal:' . User::latestAllowedBirthDate() . '|after:1900-01-01',
                'weight'        => 'nullable|numeric|between:20,400',
                'height'        => 'nullable|numeric|between:50,272',
                'gender'        => 'nullable|in:male,female,other',
                'activity_level' => 'nullable|in:' . implode(',', array_keys(User::ACTIVITY_MULTIPLIERS)),
                'fitness_goal'  => 'nullable|in:weight_loss,muscle_gain,maintenance',
                // The explicit consent to process health data (GDPR Art. 9),
                // ticked on the sign-up form. Optional here so app versions
                // without the checkbox can still sign up; the app asks anyone
                // without a consent date before going further.
                'health_data_consent' => 'sometimes|accepted',
            ], [
                'age.between'                => 'You must be at least ' . User::MINIMUM_AGE . ' to use the app.',
                'birth_date.before_or_equal' => 'You must be at least ' . User::MINIMUM_AGE . ' to use the app.',
            ]);
        } catch (ValidationException $e) {
            return response()->json(['errors' => $e->errors()], 422);
        }
        $validatedData = User::syncAgeWithBirthDate($validatedData);
        try {
            $user = User::create([
                'name'          => $validatedData['name'],
                'email'         => $validatedData['email'],
                'password'      => Hash::make($validatedData['password']),
                'age'           => $validatedData['age'] ?? null,
                'birth_date'    => $validatedData['birth_date'] ?? null,
                'weight'        => $validatedData['weight'] ?? null,
                'height'        => $validatedData['height'] ?? null,
                'gender'        => $validatedData['gender'] ?? null,
                'activity_level' => $validatedData['activity_level'] ?? null,
                'fitness_goal'  => $validatedData['fitness_goal'] ?? null,
            ]);
            if (!empty($validatedData['health_data_consent'])) {
                $user->forceFill(['health_data_consent_at' => now()])->save();
            }
            // Optionally assign a default role (e.g., Regular User)
            $user->assignRole('user');

            $token = $user->createToken('auth_token')->plainTextToken;

            return response()->json([
                'access_token' => $token,
                'token_type'   => 'Bearer',
                'user'         => $user,
            ], 201);
        } catch (\Exception $e) {
            return $this->serverError($e, 'message', 500);
        }
    }

    // Login an existing user and generate an auth token
    public function login(Request $request)
    {
        $request->validate([
            'email'    => 'required|email',
            'password' => 'required',
        ]);

        $user = User::where('email', $request->email)->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }
        if (!$user->is_valid) {
            return response()->json(['message' => 'This account has been deactivated. Please contact support.'], 403);
        }

        $user->tokens()->delete();
        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'access_token' => $token,
            'token_type'   => 'Bearer',
            'user'         => $user,
        ]);
    }

    /**
     * Ends this session on the server: the token stops working at once
     * instead of in 30 days, and the phone stops getting this account's
     * notifications, which go to the device row deleted here.
     */
    public function logout(Request $request)
    {
        $user = $request->user();

        $token = $user->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        UserDevice::where('user_id', $user->id)->delete();

        return response()->json(['message' => 'Logged out.']);
    }
}
