<?php

namespace Tests\Feature;

use App\Models\Food;
use App\Models\Meal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Changing the grams of a logged food, and editing a whole meal, which used
 * to ignore the date and merge a food that was in the meal twice.
 */
class MealEditTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Food $rice;
    private Food $chicken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::create(['name' => 'Me', 'email' => 'me@example.test', 'password' => 'x']);
        $this->rice = Food::create(['name' => 'Rice', 'calories' => 130, 'protein' => 2.7, 'carbs' => 28, 'fats' => 0.3]);
        $this->chicken = Food::create(['name' => 'Chicken', 'calories' => 165, 'protein' => 31, 'carbs' => 0, 'fats' => 3.6]);
    }

    private function meal(User $owner): Meal
    {
        $meal = Meal::create(['user_id' => $owner->id, 'date' => now()->toDateString(), 'meal_time' => 'lunch']);
        $meal->foods()->attach($this->rice->id, ['quantity' => 150]);
        $meal->foods()->attach($this->chicken->id, ['quantity' => 120]);

        return $meal;
    }

    private function entryId(Meal $meal, Food $food): int
    {
        return $meal->foods()->where('foods.id', $food->id)->first()->pivot->id;
    }

    public function test_the_grams_of_one_food_change_and_the_others_stay(): void
    {
        $meal = $this->meal($this->user);

        $this->actingAs($this->user)
            ->putJson("/api/meals/{$meal->id}/food-entries/{$this->entryId($meal, $this->rice)}", ['quantity' => 200])
            ->assertOk()
            ->assertJsonPath('meal.id', $meal->id);

        $quantities = $meal->fresh()->foods->mapWithKeys(fn ($food) => [$food->name => $food->pivot->quantity])->all();
        $this->assertEquals(['Rice' => 200, 'Chicken' => 120], $quantities);
    }

    public function test_the_grams_must_be_possible(): void
    {
        $meal = $this->meal($this->user);
        $url = "/api/meals/{$meal->id}/food-entries/{$this->entryId($meal, $this->rice)}";

        $this->actingAs($this->user)->putJson($url, ['quantity' => 0])->assertStatus(400);
        $this->actingAs($this->user)->putJson($url, ['quantity' => 9000])->assertStatus(400);
    }

    public function test_another_users_meal_or_an_entry_of_another_meal_is_not_touched(): void
    {
        $other = User::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => 'x']);
        $theirs = $this->meal($other);
        $mine = $this->meal($this->user);

        $this->actingAs($this->user)
            ->putJson("/api/meals/{$theirs->id}/food-entries/{$this->entryId($theirs, $this->rice)}", ['quantity' => 1])
            ->assertNotFound();
        $this->actingAs($this->user)
            ->putJson("/api/meals/{$mine->id}/food-entries/{$this->entryId($theirs, $this->rice)}", ['quantity' => 1])
            ->assertNotFound();

        $this->assertEquals(150, $theirs->fresh()->foods->firstWhere('name', 'Rice')->pivot->quantity);
    }

    public function test_editing_a_meal_keeps_a_food_that_is_in_it_twice_and_moves_the_date(): void
    {
        $meal = $this->meal($this->user);

        $this->actingAs($this->user)->putJson("/api/meals/{$meal->id}", [
            'date' => '2026-12-20',
            'foods' => [
                ['food_id' => $this->rice->id, 'quantity' => 100],
                ['food_id' => $this->rice->id, 'quantity' => 50],
            ],
        ])->assertOk();

        $meal = $meal->fresh();
        $this->assertSame('2026-12-20', substr((string) $meal->date, 0, 10));
        $this->assertEquals([100, 50], $meal->foods->pluck('pivot.quantity')->sort()->reverse()->values()->all());
    }

    public function test_editing_another_users_meal_is_not_found(): void
    {
        $other = User::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => 'x']);
        $theirs = $this->meal($other);

        $this->actingAs($this->user)->putJson("/api/meals/{$theirs->id}", ['meal_time' => 'dinner'])->assertNotFound();

        $this->assertSame('lunch', $theirs->fresh()->meal_time);
    }
}
