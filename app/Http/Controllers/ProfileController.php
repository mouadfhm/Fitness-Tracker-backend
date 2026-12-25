<?php

namespace App\Http\Controllers;

use App\Models\Progress;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;


class ProfileController extends Controller
{
    // Display the authenticated user's profile
    public function show(Request $request)
    {
        return response()->json($request->user()->load('roles'));
    }

    // Update profile details
    public function update(Request $request)
    {
        $user = $request->user();
        // App versions before the calorie fix sent "Moderate".
        if (is_string($request->input('activity_level'))) {
            $request->merge(['activity_level' => strtolower($request->input('activity_level'))]);
        }
        // The minimum age applies to a birth date or age being changed, not to
        // one already on the account: accounts from before the age gate keep
        // saving their profile, which the app sends whole.
        $birthDateRule = 'sometimes|nullable|date|before:today|after:1900-01-01';
        $sentBirthDate = $request->filled('birth_date') ? strtotime((string) $request->input('birth_date')) : false;
        if ($sentBirthDate !== false && date('Y-m-d', $sentBirthDate) !== $user->birth_date?->toDateString()) {
            $birthDateRule .= '|before_or_equal:' . User::latestAllowedBirthDate();
        }
        $ageRule = 'sometimes|integer|between:5,120';
        if ($request->filled('age') && (int) $request->input('age') !== (int) $user->age) {
            $ageRule = 'sometimes|integer|between:' . User::MINIMUM_AGE . ',120';
        }
        try {
            $validatedData = $request->validate([
                'name'          => 'sometimes|string|max:255',
                'age'           => $ageRule,
                'birth_date'    => $birthDateRule,
                'weight'        => 'sometimes|numeric|between:20,400',
                'height'        => 'sometimes|numeric|between:50,272',
                'gender'        => 'sometimes|in:male,female,other',
                'activity_level' => 'sometimes|in:' . implode(',', array_keys(User::ACTIVITY_MULTIPLIERS)),
                'fitness_goal'  => 'sometimes|in:weight_loss,muscle_gain,maintenance',
            ], [
                'age.between'                => 'You must be at least ' . User::MINIMUM_AGE . ' to use the app.',
                'birth_date.before_or_equal' => 'You must be at least ' . User::MINIMUM_AGE . ' to use the app.',
            ]);
        } catch (ValidationException $e) {
            return response()->json(['errors' => $e->errors()], 422);
        }
        $validatedData = User::syncAgeWithBirthDate($validatedData, $user);
        $progress = null;
        if (isset($validatedData['weight'])) {
            try {
                $progress = Progress::create([
                    'user_id' => $user->id,
                    'date'    => date('Y-m-d'),
                    'weight'  => $validatedData['weight'],
                ]);
            } catch (\Exception $e) {
                return $this->serverError($e, 'error', 500);
            }
        }

        try {
            $user->update($validatedData);
            return response()->json([
                'message'  => 'Profile updated successfully.',
                'user'     => $user,
                'progress' => $progress,
            ]);
        } catch (\Exception $e) {
            return $this->serverError($e, 'error', 500);
        }
    }

    /**
     * Records the explicit consent to process health data (weight, meals,
     * workouts), for accounts that signed up before the sign-up form asked
     * for it. The first date stays: asking again changes nothing.
     */
    public function giveHealthConsent(Request $request)
    {
        $user = $request->user();

        if ($user->health_data_consent_at === null) {
            $user->forceFill(['health_data_consent_at' => now()])->save();
        }

        return response()->json(['health_data_consent_at' => $user->health_data_consent_at]);
    }

    // Delete user profile
    public function delete(Request $request)
    {
        $user = $request->user();
        try {
            // A real delete, not a deactivation: App Store guideline 5.1.1(v)
            // requires the account and its data to go. Meals, progress,
            // workouts, devices, custom foods and the rest cascade from the
            // users row; tokens and roles are polymorphic, so they have no
            // foreign key to cascade from and are removed here.
            DB::transaction(function () use ($user) {
                $user->tokens()->delete();
                $user->roles()->detach();
                $user->permissions()->detach();
                $user->delete();
            });
            return response()->json(['message' => 'Account and data deleted.']);
        } catch (\Exception $e) {
            return $this->serverError($e, 'error', 500);
        }
    }
}
