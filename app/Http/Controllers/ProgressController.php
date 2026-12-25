<?php

namespace App\Http\Controllers;

use App\Models\Progress;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Services\AchievementService;
use Throwable;

class ProgressController extends Controller
{
    // List all progress entries for the authenticated user
    public function index()
    {
        $progress = Progress::where('user_id', Auth::id())
            ->orderBy('date', 'desc')
            ->paginate(30);

        return response()->json($progress);
    }

    // Log a new progress entry (e.g., daily weight)
    public function store(Request $request)
    {
        $validatedData = $request->validate([
            'date'   => 'required|date',
            // In kg. A typo such as 750 for 75.0, or a negative number, would
            // otherwise be stored and also feed the "kg lost" achievements.
            'weight' => 'required|numeric|between:20,400',
        ]);

        $progress = Progress::create([
            'user_id' => Auth::id(),
            'date'    => $validatedData['date'],
            'weight'  => $validatedData['weight'],
        ]);
        // The weight is saved by now, so a failure in the achievement checks
        // is reported and the app still hears it was logged.
        try {
            $this->checkAchievements();
        } catch (Throwable $e) {
            report($e);
        }

        return response()->json([
            'message'  => 'Progress logged successfully.',
            'progress' => $progress,
        ], 201);
    }

    private function checkAchievements(): void
    {
        // Container-resolved so its NotificationService dependency is supplied.
        $achievementService = app(AchievementService::class);
        $achievementService->checkAndUnlock(Auth::user(), 'progress', 1);
        //count how many kg the user lost in total if the user objective is to lose weight
        $objective = Auth::user()->fitness_goal;
        if ($objective == 'weight_loss') {
            $weights = Progress::where('user_id', Auth::id())
                ->orderBy('date', 'asc')
                ->pluck('weight');
            if ($weights->count() >= 2) {
                $firstWeight = $weights->first();
                $lastWeight = $weights->last();
                $totalWeightLost = $firstWeight - $lastWeight;
                $achievementService->checkAndUnlock(Auth::user(), 'weight', $totalWeightLost);
            }
        } elseif ($objective == 'muscle_gain') {
            $weights = Progress::where('user_id', Auth::id())
                ->orderBy('date', 'asc')
                ->pluck('weight');
            if ($weights->count() >= 2) {
                $firstWeight = $weights->first();
                $lastWeight = $weights->last();
                $totalMuscleGained = $lastWeight - $firstWeight;
                $achievementService->checkAndUnlock(Auth::user(), 'muscle', $totalMuscleGained);
            }
        }
    }
}
