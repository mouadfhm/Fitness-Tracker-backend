<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\FoodController;
use App\Http\Controllers\MealController;
use App\Http\Controllers\MealScanController;
use App\Http\Controllers\GoalController;
use App\Http\Controllers\ProgressController;
use App\Http\Controllers\WorkoutController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AchievementController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\NotificationPreferenceController;
use App\Http\Controllers\RecommendationController;
use App\Http\Controllers\CustomWorkoutController;
use App\Http\Controllers\GymExerciseController;
use App\Http\Controllers\ScheduledWorkoutController;
use App\Http\Controllers\WorkoutLogController;
use App\Http\Controllers\WeeklyCyclePlanController;
use App\Http\Controllers\PasswordResetController;




// Throttled by the limiters in AppServiceProvider; without them anyone could
// try passwords or reset codes endlessly.
Route::post('register', [AuthController::class, 'register'])->middleware('throttle:register');
Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::post('forgot-password', [PasswordResetController::class, 'sendCode'])->middleware('throttle:forgot-password');
Route::post('reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:reset-password');

// Protected routes. remember.locale stores the app's language for push
// notifications, which have no request to take it from.
Route::middleware(['auth:sanctum', 'remember.locale'])->group(function () {
    Route::post('logout', [AuthController::class, 'logout']);

    Route::get('profile', [ProfileController::class, 'show']);
    Route::put('profile', [ProfileController::class, 'update']);
    Route::delete('profile', [ProfileController::class, 'delete']);
    Route::post('profile/health-consent', [ProfileController::class, 'giveHealthConsent']);


    // Food search
    Route::group(['prefix' => 'foods'], function () {
        // The ETag lets the app's saved list come back as a 304.
        Route::get('/search', [FoodController::class, 'index'])->middleware('cache.headers:private;etag');
        Route::post('/add', [FoodController::class, 'store']);
        Route::post('/favorite/{id}', [FoodController::class, 'addFavorite']);
        Route::post('/remove-favorite/{id}', [FoodController::class, 'removeFavorite']);
        Route::get('/{id}', [FoodController::class, 'show']);
        Route::put('/{id}', [FoodController::class, 'update']);
        Route::delete('/{id}', [FoodController::class, 'destroy']);
    });

    // Meal logging & food search
    Route::group(['prefix' => 'meals'], function () {
        Route::get('/macros', [MealController::class, 'totalMacros']);
        Route::get('/search', [MealController::class, 'index']);
        Route::post('/add', [MealController::class, 'store']);
        Route::post('/scan', [MealScanController::class, 'scan'])->middleware('throttle:meal-scan');
        Route::get('/{id}', [MealController::class, 'show']);
        Route::put('/{id}', [MealController::class, 'update']);
        Route::delete('/{id}', [MealController::class, 'destroy']);
        Route::put('/{id}/food-entries/{entryId}', [MealController::class, 'updateFoodEntry']);
        Route::delete('/{id}/food-entries/{entryId}', [MealController::class, 'destroyFood']);
    });

    // Goal & progress tracking
    Route::group(['prefix' => 'goals'], function () {
        Route::put('/', [GoalController::class, 'update']);
        Route::get('/search', [GoalController::class, 'index']);
    });

    // Progress tracking
    Route::group(['prefix' => 'progress'], function () {
        Route::post('/add', [ProgressController::class, 'store']);
        Route::get('/', [ProgressController::class, 'index']);
    });

    // Optional: Workout tracking
    Route::group(['prefix' => 'workouts'], function () {
        Route::get('/search', [WorkoutController::class, 'index']);
        Route::get('/exercises', [WorkoutController::class, 'exercises']);
        Route::post('/calories-burned', [WorkoutController::class, 'caloriesBurned']);
        Route::post('/add', [WorkoutController::class, 'store']);
        Route::get('/{id}', [WorkoutController::class, 'show']);
        Route::put('/{id}', [WorkoutController::class, 'update']);
        Route::delete('/{id}', [WorkoutController::class, 'destroy']);
    });
    // Optional: Workout tracking
    Route::group(['prefix' => 'v2/workouts'], function () {
        //gym exercises
        Route::get('/exercises', [GymExerciseController::class, 'index']);
        Route::get('/exercises/search', [GymExerciseController::class, 'search']);
        // Workouts
        Route::get('/workouts', [WorkoutController::class, 'index']);
        Route::get('/workouts/{id}', [WorkoutController::class, 'show']);

        // Custom workouts
        Route::get('/custom-workouts', [CustomWorkoutController::class, 'index']);
        Route::get('/custom-workouts/{id}', [CustomWorkoutController::class, 'show']);
        Route::post('/custom-workouts', [CustomWorkoutController::class, 'store']);
        Route::put('/custom-workouts/{id}', [CustomWorkoutController::class, 'update']);
        Route::delete('/custom-workouts/{id}', [CustomWorkoutController::class, 'destroy']);

        // Logging workouts
        Route::get('/workout-logs', [WorkoutLogController::class, 'index']);
        Route::post('/workout-logs', [WorkoutLogController::class, 'store']);

        // Scheduling workouts
        Route::get('/scheduled-workouts', [ScheduledWorkoutController::class, 'index']);
        Route::post('/scheduled-workouts', [ScheduledWorkoutController::class, 'store']);
        Route::delete('/scheduled-workouts/{id}', [ScheduledWorkoutController::class, 'delete']);

        // AI-based recommendations
        Route::get('/recommendations', [RecommendationController::class, 'index']);
        // weekly workouts
        Route::get('/weekly-cycle-plans', [WeeklyCyclePlanController::class, 'index']);
        Route::get('/weekly-cycle-plans/saved', [WeeklyCyclePlanController::class, 'savedPlans']);
        Route::post('/weekly-cycle-plans', [WeeklyCyclePlanController::class, 'store']);
        Route::post('/weekly-cycle-plans/{id}/reuse', [WeeklyCyclePlanController::class, 'reuse']);
        Route::put('/weekly-cycle-plans/{id}', [WeeklyCyclePlanController::class, 'update']);
        Route::get('/weekly-cycle-plans/{id}', [WeeklyCyclePlanController::class, 'show']);
        Route::delete('/weekly-cycle-plans/{id}', [WeeklyCyclePlanController::class, 'destroy']);
    });

    Route::get('/user/achievements', [AchievementController::class, 'getUserAchievements']);
    Route::get('/achievements', [AchievementController::class, 'getAchievements']);

    Route::post('/save-device-token', [NotificationController::class, 'saveDeviceToken']);
    Route::post('/notifications/{log}/opened', [NotificationController::class, 'markOpened']);

    Route::get('/notification-preferences', [NotificationPreferenceController::class, 'show']);
    Route::put('/notification-preferences', [NotificationPreferenceController::class, 'update']);

    // Admin routes
    Route::middleware('role:admin')->group(function () {
        Route::get('admin/dashboard', [AdminController::class, 'dashboard']);
    });
});
