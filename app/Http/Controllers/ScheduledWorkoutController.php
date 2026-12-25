<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\ScheduledWorkout;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class ScheduledWorkoutController extends Controller
{
    // POST /api/scheduled-workouts - schedule a workout
    public function store(Request $request)
    {
        $data = $request->validate([
            'scheduled_at' => 'required|date',
            // One of the user's own custom workouts. Any id used to be
            // accepted, and the weekly calendar then showed that workout,
            // whoever it belonged to.
            'workout_id' => ['nullable', 'integer', self::ownWorkout(Auth::id())],
        ]);
        $schedule = ScheduledWorkout::create(array_merge($data, ['user_id' => Auth::id()]));
        return response()->json($schedule, 201);
    }

    // GET /api/scheduled-workouts - list scheduled workouts
    public function index()
    {
        $schedules = ScheduledWorkout::where('user_id', Auth::id())->get();
        return response()->json($schedules);
    }

    public function delete($id)
    {
        $schedule = ScheduledWorkout::where('id', $id)
            ->where('user_id', Auth::id())
            ->firstOrFail();

        $schedule->delete();

        return response()->json(['message' => 'Scheduled workout deleted successfully.'], 200);
    }

    /**
     * A custom workout that belongs to $userId.
     */
    public static function ownWorkout(int $userId)
    {
        return Rule::exists('custom_workouts', 'id')->where('user_id', $userId);
    }
}
