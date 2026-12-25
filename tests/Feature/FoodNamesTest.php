<?php

namespace Tests\Feature;

use App\Models\Food;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * foods.name was unique across all users, so the first person to add
 * "Protein shake" stopped everyone else from adding their own.
 */
class FoodNamesTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $email): User
    {
        return User::create(['name' => $email, 'email' => $email, 'password' => 'x']);
    }

    private function add(User $user, string $name)
    {
        return $this->actingAs($user)->postJson('/api/foods/add', [
            'name' => $name, 'calories' => 120, 'protein' => 24, 'carbs' => 3, 'fats' => 1,
        ]);
    }

    public function test_two_people_can_each_add_a_food_with_the_same_name(): void
    {
        $this->add($this->user('a@example.test'), 'Protein shake')->assertCreated();
        $this->add($this->user('b@example.test'), 'Protein shake')->assertCreated();

        $this->assertSame(2, Food::where('name', 'Protein shake')->count());
    }

    public function test_one_person_cannot_add_the_same_name_twice(): void
    {
        $user = $this->user('a@example.test');

        $this->add($user, 'Protein shake')->assertCreated();
        $this->add($user, 'Protein shake')->assertStatus(400)->assertJsonPath('message', 'Food already exists.');
    }

    public function test_a_name_of_a_shared_food_is_taken_in_any_language(): void
    {
        Food::create(['name' => 'BANANAS,RAW', 'name_en' => 'Banana', 'name_fr' => 'Banane', 'calories' => 89, 'protein' => 1.1, 'carbs' => 22.8, 'fats' => 0.3]);
        $user = $this->user('a@example.test');

        $this->add($user, 'Banana')->assertStatus(400);
        $this->add($user, 'Banane')->assertStatus(400);
    }

    public function test_renaming_a_food_to_one_of_my_other_names_is_refused(): void
    {
        $user = $this->user('a@example.test');
        $this->add($user, 'Shake')->assertCreated();
        $bar = $this->add($user, 'Bar')->assertCreated()->json('food.id');

        $this->actingAs($user)->putJson("/api/foods/{$bar}", ['name' => 'Shake'])->assertStatus(400);
        $this->actingAs($user)->putJson("/api/foods/{$bar}", ['name' => 'Bar', 'calories' => 380])->assertOk();
    }

    public function test_the_database_allows_the_same_name_for_different_owners_only(): void
    {
        $a = $this->user('a@example.test');
        $b = $this->user('b@example.test');
        $row = ['name' => 'Shake', 'calories' => 1, 'protein' => 1, 'carbs' => 1, 'fats' => 1];

        Food::create($row + ['added_by' => $a->id]);
        Food::create($row + ['added_by' => $b->id]);

        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        DB::table('foods')->insert($row + ['added_by' => $a->id]);
    }
}
