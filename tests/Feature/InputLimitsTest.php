<?php

namespace Tests\Feature;

use App\Models\CustomWorkout;
use App\Models\Exercise;
use App\Models\Food;
use App\Models\Meal;
use App\Models\Progress;
use App\Models\ScheduledWorkout;
use App\Models\User;
use App\Models\Workout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Numbers that cannot be right are refused instead of saved: negative grams
 * and weights were stored, and a 300-week plan wrote 2,100 sessions.
 */
class InputLimitsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::create(['name' => 'Me', 'email' => 'me@example.test', 'password' => 'x', 'weight' => 70]);
    }

    public function test_meal_grams_must_be_above_zero_and_at_most_five_kilos(): void
    {
        $food = Food::create(['name' => 'Rice', 'calories' => 130, 'protein' => 2.7, 'carbs' => 28, 'fats' => 0.3]);
        $add = fn ($quantity) => $this->actingAs($this->user)->postJson('/api/meals/add', [
            'date' => now()->toDateString(),
            'meal_time' => 'lunch',
            'foods' => [['food_id' => $food->id, 'quantity' => $quantity]],
        ]);

        $add(-50)->assertStatus(400);
        $add(0)->assertStatus(400);
        $add(5001)->assertStatus(400);
        $this->assertSame(0, Meal::count());

        $add(150)->assertCreated();
    }

    public function test_a_meal_holds_at_most_a_hundred_foods(): void
    {
        $food = Food::create(['name' => 'Rice', 'calories' => 130, 'protein' => 2.7, 'carbs' => 28, 'fats' => 0.3]);

        $this->actingAs($this->user)->postJson('/api/meals/add', [
            'date' => now()->toDateString(),
            'meal_time' => 'lunch',
            'foods' => array_fill(0, 101, ['food_id' => $food->id, 'quantity' => 10]),
        ])->assertStatus(400);
    }

    public function test_a_weight_must_be_humanly_possible(): void
    {
        foreach ([-70, 0, 750] as $weight) {
            $this->actingAs($this->user)->postJson('/api/progress/add', ['date' => now()->toDateString(), 'weight' => $weight])
                ->assertStatus(422);
        }
        $this->assertSame(0, Progress::count());

        $this->actingAs($this->user)->postJson('/api/progress/add', ['date' => now()->toDateString(), 'weight' => 71.5])
            ->assertCreated();
    }

    public function test_a_workout_lasts_more_than_nothing_and_at_most_a_day(): void
    {
        Exercise::create(['name' => 'Cycling', 'description' => 'Cycling, light', 'duration' => '60', 'caloriesPerKg' => 4]);
        $add = fn ($minutes) => $this->actingAs($this->user)->postJson('/api/workouts/add', [
            'activity_type' => 'Cycling, light', 'duration' => $minutes, 'workout_date' => now()->toDateString(),
        ]);

        $add(-30)->assertStatus(422);
        $add(0)->assertStatus(422);
        $add(1441)->assertStatus(422);
        $this->assertSame(0, Workout::count());

        $add(45)->assertCreated();
    }

    public function test_food_values_per_100_grams_must_be_possible(): void
    {
        $add = fn (array $values) => $this->actingAs($this->user)->postJson('/api/foods/add', array_merge([
            'name' => 'My bar', 'calories' => 400, 'protein' => 20, 'carbs' => 40, 'fats' => 15,
        ], $values));

        $add(['calories' => -1])->assertStatus(422);
        $add(['calories' => 1001])->assertStatus(422);
        $add(['protein' => 101])->assertStatus(422);
        $add(['fats' => -5])->assertStatus(422);

        $add([])->assertCreated();
    }

    public function test_a_cycle_plan_runs_a_year_at_most_on_real_days(): void
    {
        $workout = CustomWorkout::create(['user_id' => $this->user->id, 'name' => 'Push']);
        $store = fn (array $fields) => $this->actingAs($this->user)->postJson('/api/v2/workouts/weekly-cycle-plans', array_merge([
            'name' => 'Plan', 'start_date' => '2027-01-04', 'weeks' => 4, 'days_pattern' => ['mon' => $workout->id, 'tue' => null],
        ], $fields));

        $store(['weeks' => 300])->assertStatus(422);
        $store(['weeks' => 0])->assertStatus(422);
        $store(['days_pattern' => ['someday' => $workout->id]])->assertStatus(422);
        $this->assertSame(0, ScheduledWorkout::count());

        $store([])->assertCreated();
        $this->assertSame(4, ScheduledWorkout::count());
    }
}
