<?php

namespace App\Services;

use App\Models\Achievement;
use App\Models\Exercise;
use App\Models\NotificationLog;
use App\Models\User;
use App\Models\UserAchievement;
use App\Models\Workout;
use App\Models\WorkoutLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Each achievement type is fed by exactly one counter:
 *
 *   meals           meals logged (First bite)
 *   meal_streak     days in a row with a meal (Dietitian)
 *   daily_calories  calories eaten on one day (Bulk Monster)
 *   workouts        workouts logged (First Step)
 *   workout_streak  days in a row with a workout (Consistency King)
 *   cardio          a running workout logged (Never Forget Cardio)
 *   calories_burned calories burned in total (Fat Burner)
 *   progress, weight, muscle: fed by ProgressController
 *
 * Two achievements used to share "streak" and two "calories", so a meal
 * streak unlocked the workout one and calories burned unlocked the one for
 * calories eaten. Workouts logged from a custom workout (workout_logs) count
 * the same as v1 workouts.
 */
class AchievementService
{
    /** How far either side of a logged day a streak is looked for. */
    private const STREAK_WINDOW_DAYS = 60;

    private const RUNNING_CATEGORY = 'Running and athletics';

    public function __construct(private NotificationService $notificationService) {}

    public function checkAndUnlock($user, $type, $progress)
    {
        $achievements = Achievement::where('type', $type)->get();

        foreach ($achievements as $achievement) {
            if ($progress >= $achievement->target) {
                $this->unlock($user, $achievement);
            }
        }
    }

    /**
     * After a meal is saved for $date (Y-m-d, the meal's own date, which may
     * be in the past).
     */
    public function afterMealLogged(User $user, string $date): void
    {
        $this->checkAndUnlock($user, 'meals', 1);

        $dates = $user->meals()
            ->whereBetween('date', $this->window($date))
            ->pluck('date');
        $this->checkAndUnlock($user, 'meal_streak', self::runLength($dates, $date));

        $calories = (float) DB::table('meals')
            ->join('food_meal', 'food_meal.meal_id', '=', 'meals.id')
            ->join('foods', 'foods.id', '=', 'food_meal.food_id')
            ->where('meals.user_id', $user->id)
            ->whereDate('meals.date', $date)
            ->sum(DB::raw('foods.calories * food_meal.quantity / 100'));
        $this->checkAndUnlock($user, 'daily_calories', $calories);
    }

    /**
     * After a workout is saved for $date, from either the v1 workouts table
     * ($activityType set) or a custom workout log.
     */
    public function afterWorkoutLogged(User $user, string $date, ?string $activityType = null): void
    {
        $this->checkAndUnlock($user, 'workouts', 1);

        $window = $this->window($date);
        $dates = Workout::where('user_id', $user->id)->whereBetween('workout_date', $window)->pluck('workout_date')
            ->merge(WorkoutLog::where('user_id', $user->id)->whereBetween('workout_date', $window)->pluck('workout_date'));
        $this->checkAndUnlock($user, 'workout_streak', self::runLength($dates, $date));

        if ($activityType !== null && self::isRunning($activityType)) {
            $this->checkAndUnlock($user, 'cardio', 1);
        }

        $burned = (float) Workout::where('user_id', $user->id)->sum('calories_burned')
            + (float) WorkoutLog::where('user_id', $user->id)->sum('calories_burned');
        $this->checkAndUnlock($user, 'calories_burned', $burned);
    }

    /**
     * The number of consecutive days in $dates that include $date, looking
     * both back and forward from it, so logging Monday after Tuesday still
     * makes a two-day run.
     *
     * @param iterable<mixed> $dates dates or date-times in any Carbon-readable form
     */
    public static function runLength(iterable $dates, string $date): int
    {
        $days = [];
        foreach ($dates as $value) {
            $days[Carbon::parse($value)->toDateString()] = true;
        }

        $day = Carbon::parse($date)->startOfDay();
        if (!isset($days[$day->toDateString()])) {
            return 0;
        }

        $run = 1;
        for ($back = $day->copy()->subDay(); isset($days[$back->toDateString()]); $back->subDay()) {
            $run++;
        }
        for ($forward = $day->copy()->addDay(); isset($days[$forward->toDateString()]); $forward->addDay()) {
            $run++;
        }

        return $run;
    }

    /**
     * Running is anything in the "Running and athletics" category, or named
     * as running or jogging. Activity names read like
     * "Running, 6 mph (10 min mile)", so comparing with "Running" never
     * matched.
     */
    public static function isRunning(string $activityType): bool
    {
        $name = strtolower(trim($activityType));
        if (str_starts_with($name, 'running') || str_starts_with($name, 'jogging')) {
            return true;
        }

        return Exercise::where('description', $activityType)->value('category') === self::RUNNING_CATEGORY;
    }

    /** @return array{0:string,1:string} */
    private function window(string $date): array
    {
        $day = Carbon::parse($date);

        return [
            $day->copy()->subDays(self::STREAK_WINDOW_DAYS)->toDateString(),
            $day->copy()->addDays(self::STREAK_WINDOW_DAYS)->endOfDay()->toDateTimeString(),
        ];
    }

    private function unlock($user, $achievement)
    {
        $userAchievement = UserAchievement::firstOrCreate(
            ['user_id' => $user->id, 'achievement_id' => $achievement->id],
            ['unlocked_at' => now()],
        );

        if ($userAchievement->wasRecentlyCreated) {
            // In the user's own language, which the request's locale may not
            // be (a reminder run has none).
            $locale = $user instanceof User ? $user->notificationLocale() : 'en';
            $name = $locale === 'fr' && !empty($achievement->name_fr) ? $achievement->name_fr : $achievement->name;

            $this->notificationService->sendNotification(
                $user->id,
                NotificationCopy::get('achievement.title', $locale),
                NotificationCopy::get('achievement.body', $locale, ['name' => $name]),
                NotificationLog::TYPE_ACHIEVEMENT
            );
        }
    }
}
