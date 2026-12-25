<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\WorkoutLog;
use App\Services\AchievementService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Throwable;

class WorkoutLogController extends Controller
{
// POST /api/workout-logs - log a workout
public function store(Request $request)
{
    try{
    $data = $request->validate([
        'workout_date' => 'required|date',
        'duration' => 'nullable|integer|min:1|max:1440',
        'calories_burned' => 'nullable|integer|min:0|max:10000',
        'details' => 'nullable|array|max:100',
    ]);
    $log = WorkoutLog::create(array_merge($data, ['user_id' => Auth::id()]));
    }catch(\Illuminate\Validation\ValidationException $e){
        return response()->json(['error' => $e->getMessage()], 400);
    }catch(\Exception $e){
        return $this->serverError($e, 'error', 400);
    }
    // Counts for the workout achievements the same as a v1 workout. The log
    // is saved by now, so a failure here is only reported.
    try {
        app(AchievementService::class)->afterWorkoutLogged(
            Auth::user(),
            Carbon::parse($data['workout_date'])->toDateString(),
        );
    } catch (Throwable $e) {
        report($e);
    }
    return response()->json($log, 201);
}

// GET /api/workout-logs - get user's workout history
public function index()
{
    $logs = WorkoutLog::where('user_id', Auth::id())->get();
    return response()->json($logs);
}}
