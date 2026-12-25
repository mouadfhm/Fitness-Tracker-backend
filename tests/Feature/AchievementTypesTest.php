<?php

namespace Tests\Feature;

use App\Models\Achievement;
use App\Models\Exercise;
use App\Models\Food;
use App\Models\Meal;
use App\Models\User;
use App\Models\UserAchievement;
use App\Models\Workout;
use App\Models\WorkoutLog;
use App\Services\AchievementService;
use App\Services\NotificationService;
use Database\Seeders\AchievementSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Mockery;
use Tests\TestCase;

/**
 * Each achievement unlocks on its own counter. Two shared "streak" and two
 * shared "calories", and the cardio one compared the activity with
 * "Running" exactly, so it never unlocked.
 */
class AchievementTypesTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AchievementSeeder::class);
        $this->user = User::create(['name' => 'Me', 'email' => 'me@example.test', 'password' => 'x', 'weight' => 80]);
    }

    /** @return list<string> names, sorted */
    private function unlocked(): array
    {
        return Achievement::whereIn('id', UserAchievement::where('user_id', $this->user->id)->pluck('achievement_id'))
            ->pluck('name')->sort()->values()->all();
    }

    public function test_no_two_achievements_share_a_type(): void
    {
        $shared = Achievement::selectRaw('type, count(*) as n')->groupBy('type')->having('n', '>', 1)->pluck('type');

        $this->assertSame([], $shared->all());
    }

    public function test_a_week_of_meals_unlocks_dietitian_but_not_the_workout_streak(): void
    {
        $food = Food::create(['name' => 'Rice', 'calories' => 130, 'protein' => 2.7, 'carbs' => 28, 'fats' => 0.3]);

        // Logged out of order, the way people catch up on missed days.
        foreach ([3, 0, 1, 2, 6, 5, 4] as $daysAgo) {
            $this->actingAs($this->user)->postJson('/api/meals/add', [
                'date' => now()->subDays($daysAgo)->toDateString(),
                'meal_time' => 'lunch',
                'foods' => [['food_id' => $food->id, 'quantity' => 100]],
            ])->assertCreated();
        }

        $this->assertSame(['Dietitian', 'First bite'], $this->unlocked());
    }

    public function test_eating_3000_kcal_in_a_day_unlocks_bulk_monster_and_not_fat_burner(): void
    {
        $food = Food::create(['name' => 'Butter', 'calories' => 717, 'protein' => 0.9, 'carbs' => 0.1, 'fats' => 81]);

        $this->actingAs($this->user)->postJson('/api/meals/add', [
            'date' => now()->toDateString(),
            'meal_time' => 'dinner',
            'foods' => [['food_id' => $food->id, 'quantity' => 420]],
        ])->assertCreated();

        $this->assertSame(['Bulk Monster', 'First bite'], $this->unlocked());
    }

    public function test_a_running_activity_unlocks_cardio(): void
    {
        Exercise::create(['name' => 'Run', 'description' => 'Running, 6 mph (10 min mile)', 'duration' => '60', 'caloriesPerKg' => 10, 'category' => 'Running and athletics']);

        $this->actingAs($this->user)->postJson('/api/workouts/add', [
            'activity_type' => 'Running, 6 mph (10 min mile)', 'duration' => 30, 'workout_date' => now()->toDateString(),
        ])->assertCreated();

        $this->assertSame(['First Step', 'Never Forget Cardio'], $this->unlocked());
    }

    public function test_burning_5000_kcal_unlocks_fat_burner_and_not_bulk_monster(): void
    {
        Workout::create(['user_id' => $this->user->id, 'activity_type' => 'Old', 'duration' => 600, 'calories_burned' => 4900, 'workout_date' => now()->subDays(30)->toDateString()]);
        Exercise::create(['name' => 'Swim', 'description' => 'Swimming laps, vigorous', 'duration' => '60', 'caloriesPerKg' => 10]);

        $this->actingAs($this->user)->postJson('/api/workouts/add', [
            'activity_type' => 'Swimming laps, vigorous', 'duration' => 60, 'workout_date' => now()->toDateString(),
        ])->assertCreated();

        $this->assertSame(['Fat Burner', 'First Step'], $this->unlocked());
    }

    public function test_five_days_of_training_from_either_kind_of_log_unlock_consistency_king(): void
    {
        foreach ([4, 3, 1] as $daysAgo) {
            Workout::create(['user_id' => $this->user->id, 'activity_type' => 'Walk', 'duration' => 30, 'calories_burned' => 100, 'workout_date' => now()->subDays($daysAgo)->toDateString()]);
        }
        WorkoutLog::create(['user_id' => $this->user->id, 'workout_date' => now()->subDays(2)->toDateString(), 'duration' => 40]);

        $this->actingAs($this->user)->postJson('/api/v2/workouts/workout-logs', [
            'workout_date' => now()->toDateString(), 'duration' => 45, 'calories_burned' => 300,
        ])->assertCreated();

        $this->assertContains('Consistency King', $this->unlocked());
        $this->assertNotContains('Dietitian', $this->unlocked());
    }

    public function test_a_failing_achievement_check_does_not_fail_the_saved_meal(): void
    {
        $food = Food::create(['name' => 'Rice', 'calories' => 130, 'protein' => 2.7, 'carbs' => 28, 'fats' => 0.3]);
        $this->mock(AchievementService::class, fn ($mock) => $mock->shouldReceive('afterMealLogged')->andThrow(new \RuntimeException('boom')));

        $this->actingAs($this->user)->postJson('/api/meals/add', [
            'date' => now()->toDateString(),
            'meal_time' => 'lunch',
            'foods' => [['food_id' => $food->id, 'quantity' => 100]],
        ])->assertCreated();

        $this->assertSame(1, Meal::count());
    }

    public function test_the_unlock_notification_is_in_the_users_language(): void
    {
        $this->user->forceFill(['locale' => 'fr'])->save();
        $notifications = Mockery::mock(NotificationService::class);
        $notifications->shouldReceive('sendNotification')
            ->once()
            ->with($this->user->id, '🎉 Succès débloqué !', 'Vous avez débloqué : Première bouchée', Mockery::any());
        $this->app->instance(NotificationService::class, $notifications);

        app(AchievementService::class)->checkAndUnlock($this->user->fresh(), 'meals', 1);
    }

    /** Installed apps choose a label and icon by type; a new type would show as a code. */
    public function test_the_api_keeps_the_types_the_app_knows(): void
    {
        $response = $this->actingAs($this->user)->getJson('/api/achievements')->assertOk();
        $dietitian = collect($response->json())->firstWhere('name', 'Dietitian');
        $this->assertSame('streak', $dietitian['type']);
        $this->assertSame('meal_streak', $dietitian['kind']);

        app(AchievementService::class)->checkAndUnlock($this->user, 'calories_burned', 5000);
        $unlocked = $this->actingAs($this->user)->getJson('/api/user/achievements')->assertOk()->json('0.achievement');
        $this->assertSame('calories', $unlocked['type']);
        $this->assertSame('calories_burned', $unlocked['kind']);

        $types = collect($response->json())->pluck('type')->unique()->sort()->values()->all();
        $this->assertSame(['calories', 'cardio', 'meals', 'muscle', 'progress', 'streak', 'weight', 'workouts'], $types);
    }

    public function test_the_migration_renames_the_shared_types(): void
    {
        $migration = require database_path('migrations/2026_12_25_120200_give_each_achievement_its_own_type.php');

        $migration->down();
        $this->assertSame(2, Achievement::where('type', 'streak')->count());

        $migration->up();
        $this->assertSame('meal_streak', Achievement::where('name', 'Dietitian')->value('type'));
        $this->assertSame('workout_streak', Achievement::where('name', 'Consistency King')->value('type'));
        $this->assertSame('daily_calories', Achievement::where('name', 'Bulk Monster')->value('type'));
        $this->assertSame('calories_burned', Achievement::where('name', 'Fat Burner')->value('type'));
    }

    public function test_a_run_counts_both_ways_from_the_logged_day(): void
    {
        $dates = ['2027-01-04', '2027-01-05 08:30:00', Carbon::parse('2027-01-06'), '2027-01-08'];

        $this->assertSame(3, AchievementService::runLength($dates, '2027-01-04'));
        $this->assertSame(3, AchievementService::runLength($dates, '2027-01-05'));
        $this->assertSame(1, AchievementService::runLength($dates, '2027-01-08'));
        $this->assertSame(0, AchievementService::runLength($dates, '2027-01-07'));
    }

    public function test_running_is_recognised_by_name_or_category(): void
    {
        Exercise::create(['name' => 'Track', 'description' => 'Track and field (hurdles)', 'duration' => '60', 'caloriesPerKg' => 10, 'category' => 'Running and athletics']);

        $this->assertTrue(AchievementService::isRunning('Running, 5 mph (12 min mile)'));
        $this->assertTrue(AchievementService::isRunning('jogging, general'));
        $this->assertTrue(AchievementService::isRunning('Track and field (hurdles)'));
        $this->assertFalse(AchievementService::isRunning('Cycling, light'));
    }
}
