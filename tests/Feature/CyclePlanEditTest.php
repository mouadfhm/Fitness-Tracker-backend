<?php

namespace Tests\Feature;

use App\Models\CustomWorkout;
use App\Models\ScheduledWorkout;
use App\Models\User;
use App\Models\WeeklyCyclePlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Editing a weekly cycle plan made its whole schedule again next to the old
 * one, so every edit doubled the sessions.
 */
class CyclePlanEditTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private CustomWorkout $push;
    private CustomWorkout $pull;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::create(['name' => 'Me', 'email' => 'me@example.test', 'password' => 'x']);
        $this->push = CustomWorkout::create(['user_id' => $this->user->id, 'name' => 'Push']);
        $this->pull = CustomWorkout::create(['user_id' => $this->user->id, 'name' => 'Pull']);
    }

    private function createPlan(): int
    {
        return $this->actingAs($this->user)->postJson('/api/v2/workouts/weekly-cycle-plans', [
            'name' => 'Split',
            'start_date' => '2027-01-04',
            'weeks' => 2,
            'days_pattern' => ['mon' => $this->push->id, 'wed' => $this->pull->id, 'fri' => null],
        ])->assertCreated()->json('cycle_plan.id');
    }

    public function test_an_edit_replaces_the_plans_sessions(): void
    {
        $planId = $this->createPlan();
        $this->assertSame(4, ScheduledWorkout::count());

        $this->actingAs($this->user)->putJson("/api/v2/workouts/weekly-cycle-plans/{$planId}", ['weeks' => 3])
            ->assertOk()
            ->assertJsonCount(6, 'scheduled_dates');
        $this->assertSame(6, ScheduledWorkout::count());

        $this->actingAs($this->user)->putJson("/api/v2/workouts/weekly-cycle-plans/{$planId}", [
            'days_pattern' => ['mon' => $this->pull->id],
        ])->assertOk();
        $this->assertSame([$this->pull->id], ScheduledWorkout::distinct()->pluck('workout_id')->all());
        $this->assertSame(3, ScheduledWorkout::count());
    }

    public function test_a_new_name_leaves_the_sessions_alone(): void
    {
        $planId = $this->createPlan();
        $before = ScheduledWorkout::orderBy('id')->pluck('id')->all();

        $this->actingAs($this->user)->putJson("/api/v2/workouts/weekly-cycle-plans/{$planId}", ['name' => 'Renamed'])
            ->assertOk()
            ->assertJsonCount(4, 'scheduled_dates');

        $this->assertSame($before, ScheduledWorkout::orderBy('id')->pluck('id')->all());
        $this->assertSame('Renamed', WeeklyCyclePlan::find($planId)->name);
    }

    public function test_sessions_from_reusing_a_plan_or_scheduled_by_hand_survive_an_edit(): void
    {
        $planId = $this->createPlan();
        $this->actingAs($this->user)->postJson("/api/v2/workouts/weekly-cycle-plans/{$planId}/reuse", ['start_date' => '2027-03-01'])
            ->assertCreated();
        ScheduledWorkout::create(['user_id' => $this->user->id, 'workout_id' => $this->push->id, 'scheduled_at' => '2027-01-09 10:00:00']);
        $this->assertSame(9, ScheduledWorkout::count());

        $this->actingAs($this->user)->putJson("/api/v2/workouts/weekly-cycle-plans/{$planId}", ['weeks' => 1])->assertOk();

        // 2 from the edited plan, 4 from the reuse, 1 by hand.
        $this->assertSame(7, ScheduledWorkout::count());
    }

    public function test_another_users_plan_cannot_be_edited(): void
    {
        $planId = $this->createPlan();
        $other = User::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => 'x']);

        $this->actingAs($other)->putJson("/api/v2/workouts/weekly-cycle-plans/{$planId}", ['weeks' => 1])->assertNotFound();

        $this->assertSame(4, ScheduledWorkout::count());
    }
}
