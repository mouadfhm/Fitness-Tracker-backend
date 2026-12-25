<?php

namespace Tests\Feature;

use App\Models\CustomWorkout;
use App\Models\Food;
use App\Models\Meal;
use App\Models\ScheduledWorkout;
use App\Models\User;
use App\Models\WeeklyCyclePlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * One user must not read or use another user's custom foods or workouts by
 * guessing their ids. Each of these was possible before the 2026-12 audit.
 */
class OwnershipTest extends TestCase
{
    use RefreshDatabase;

    private User $me;
    private User $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->me = User::create(['name' => 'Me', 'email' => 'me@example.test', 'password' => 'x']);
        $this->other = User::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => 'x']);
    }

    private function food(?User $owner, string $name): Food
    {
        return Food::create([
            'name' => $name, 'calories' => 100, 'protein' => 1, 'carbs' => 1, 'fats' => 1,
            'added_by' => $owner?->id,
        ]);
    }

    private function workout(User $owner, string $name = 'Leg day'): CustomWorkout
    {
        return CustomWorkout::create(['user_id' => $owner->id, 'name' => $name]);
    }

    public function test_a_food_is_shown_only_if_shared_or_mine(): void
    {
        $shared = $this->food(null, 'Rice');
        $mine = $this->food($this->me, 'My shake');
        $theirs = $this->food($this->other, 'Their secret recipe');

        $this->actingAs($this->me)->getJson("/api/foods/{$shared->id}")->assertOk();
        $this->actingAs($this->me)->getJson("/api/foods/{$mine->id}")->assertOk();
        $this->actingAs($this->me)->getJson("/api/foods/{$theirs->id}")->assertNotFound();
    }

    public function test_another_users_food_cannot_be_made_a_favorite(): void
    {
        $theirs = $this->food($this->other, 'Their secret recipe');

        $this->actingAs($this->me)->postJson("/api/foods/favorite/{$theirs->id}")->assertNotFound();
    }

    public function test_another_users_food_cannot_be_logged_by_id_or_name(): void
    {
        $theirs = $this->food($this->other, 'Their secret recipe');
        $meal = fn (array $food) => $this->actingAs($this->me)->postJson('/api/meals/add', [
            'date' => now()->toDateString(),
            'meal_time' => 'lunch',
            'foods' => [array_merge(['quantity' => 100], $food)],
        ]);

        $meal(['food_id' => $theirs->id])->assertStatus(400);
        $meal(['name' => 'Their secret recipe'])->assertStatus(422);

        $this->assertSame(0, Meal::count());
    }

    public function test_only_my_own_workout_can_be_scheduled(): void
    {
        $mine = $this->workout($this->me);
        $theirs = $this->workout($this->other, 'Their plan');
        $schedule = fn (int $id) => $this->actingAs($this->me)->postJson('/api/v2/workouts/scheduled-workouts', [
            'scheduled_at' => '2027-01-04 18:00:00',
            'workout_id' => $id,
        ]);

        $schedule($theirs->id)->assertStatus(422);
        $schedule($mine->id)->assertCreated();

        $this->assertSame([$mine->id], ScheduledWorkout::pluck('workout_id')->all());
    }

    public function test_a_cycle_plan_cannot_name_another_users_workout(): void
    {
        $mine = $this->workout($this->me);
        $theirs = $this->workout($this->other, 'Their plan');

        $this->actingAs($this->me)->postJson('/api/v2/workouts/weekly-cycle-plans', [
            'name' => 'Plan',
            'start_date' => '2027-01-04',
            'weeks' => 1,
            'days_pattern' => ['mon' => $mine->id, 'wed' => $theirs->id],
        ])->assertStatus(422)->assertJsonValidationErrors('days_pattern.wed');

        $this->assertSame(0, WeeklyCyclePlan::count());
        $this->assertSame(0, ScheduledWorkout::count());
    }

    /** Rows saved before the checks existed must not show the other workout. */
    public function test_the_calendar_hides_another_users_workout_on_an_old_session(): void
    {
        $theirs = $this->workout($this->other, 'Their plan');
        ScheduledWorkout::create(['user_id' => $this->me->id, 'workout_id' => $theirs->id, 'scheduled_at' => '2027-01-04 00:00:00']);

        $response = $this->actingAs($this->me)->getJson('/api/v2/workouts/weekly-cycle-plans')->assertOk();

        $this->assertNull($response->json('weeks.0.days.mon.workouts.0.workout'));
        $this->assertStringNotContainsString('Their plan', $response->getContent());
    }

    /** reuse() replays a saved pattern, which may predate the checks. */
    public function test_reusing_an_old_plan_skips_another_users_workout(): void
    {
        $mine = $this->workout($this->me);
        $theirs = $this->workout($this->other, 'Their plan');
        $plan = WeeklyCyclePlan::create([
            'user_id' => $this->me->id, 'name' => 'Old', 'start_date' => '2027-01-04', 'weeks' => 1,
            'days_pattern' => ['mon' => $mine->id, 'wed' => $theirs->id],
        ]);

        $this->actingAs($this->me)->postJson("/api/v2/workouts/weekly-cycle-plans/{$plan->id}/reuse", [
            'start_date' => '2027-02-01',
        ])->assertCreated();

        $this->assertSame([$mine->id], ScheduledWorkout::pluck('workout_id')->all());
    }

    public function test_a_session_reminder_never_names_another_users_workout(): void
    {
        $theirs = $this->workout($this->other, 'Their plan');
        $session = ScheduledWorkout::create(['user_id' => $this->me->id, 'workout_id' => $theirs->id, 'scheduled_at' => '2027-01-04 18:00:00']);

        $this->assertSame(ScheduledWorkout::UNNAMED, $session->displayName());
    }
}
