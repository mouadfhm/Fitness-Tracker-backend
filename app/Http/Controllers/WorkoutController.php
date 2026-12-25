<?php

namespace App\Http\Controllers;

use App\Models\Exercise;
use App\Models\Workout;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Services\AchievementService;
use Illuminate\Support\Carbon;
use Throwable;

class WorkoutController extends Controller
{
    /** Minutes: more than nothing, at most a day. */
    public const DURATION_RULE = 'numeric|gt:0|max:1440';

    /** kcal for one workout. */
    public const CALORIES_RULE = 'numeric|min:0|max:10000';

    // List all workouts for the authenticated user
    public function index(Request $request)
    {
        $query = Workout::query();
        if ($request->has('activity_type')) {
            $query->where('activity_type', $request->activity_type);
        }
        if ($request->has('workout_date')) {
            $query->where('workout_date', $request->workout_date);
        }
        $workouts = $query->where('user_id', Auth::id())->get();
        return response()->json($workouts);
    }
    public function exercises(Request $request)
    {
        $exercises = Exercise::all();
        return response()->json($exercises);
    }
    // Log a new workout
    public function store(Request $request)
    {
        $validatedData = $request->validate([
            'activity_type'  => 'required|string|max:255',
            'duration'       => 'required|' . self::DURATION_RULE,
            'workout_date'   => 'required|date',
        ]);
        $exercise = Exercise::where('description', $validatedData['activity_type'])->first();
        if (!$exercise) {
            return response()->json(['message' => 'Unknown activity type.'], 422);
        }
        $workout = Workout::create([
            'user_id'       => Auth::id(),
            'activity_type' => $validatedData['activity_type'],
            'duration'      => $validatedData['duration'],
            'calories_burned' => $exercise->caloriesPerKg * Auth::user()->weight * $validatedData['duration'] / 60,
            'workout_date'  => $validatedData['workout_date'],
        ]);
        // The workout is saved by now: a failure in the achievement checks is
        // reported and the app still hears it was logged (it used to get a
        // 500 and log the workout again).
        try {
            app(AchievementService::class)->afterWorkoutLogged(
                Auth::user(),
                Carbon::parse($validatedData['workout_date'])->toDateString(),
                $validatedData['activity_type'],
            );
        } catch (Throwable $e) {
            report($e);
        }
        return response()->json([
            'message' => 'Workout logged successfully.',
            'workout' => $workout,
        ], 201);
    }
    public function caloriesBurned(Request $request)
    {
        $query = Workout::query();
        if ($request->has('workout_date')) {
            $query->where('workout_date', $request->workout_date);
        }
        $workouts = $query->where('user_id', Auth::id())->get();
        $caloriesBurned = $workouts->sum('calories_burned');
        return response()->json($caloriesBurned);
    }
    // Show details for a specific workout
    public function show($id)
    {
        $workout = Workout::where('user_id', Auth::id())->findOrFail($id);
        return response()->json($workout);
    }

    // Update a workout entry
    public function update(Request $request, $id)
    {
        $workout = Workout::where('user_id', Auth::id())->findOrFail($id);
        $validatedData = $request->validate([
            'activity_type'  => 'sometimes|string|max:255',
            'duration'       => 'sometimes|' . self::DURATION_RULE,
            'calories_burned' => 'sometimes|' . self::CALORIES_RULE,
            'workout_date'   => 'sometimes|date',
        ]);
        $workout->update($validatedData);

        return response()->json([
            'message' => 'Workout updated successfully.',
            'workout' => $workout,
        ]);
    }

    // Delete a workout entry
    public function destroy($id)
    {
        $workout = Workout::where('user_id', Auth::id())->findOrFail($id);
        $workout->delete();

        return response()->json([
            'message' => 'Workout deleted successfully.'
        ]);
    }
}
