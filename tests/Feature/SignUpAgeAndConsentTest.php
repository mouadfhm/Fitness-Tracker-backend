<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The minimum age (User::MINIMUM_AGE) and the explicit consent to process
 * health data. Before, anyone aged 5 and up could sign up, and consent was
 * only implied by entering data.
 */
class SignUpAgeAndConsentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::findOrCreate('user', 'web');
    }

    private function register(array $fields)
    {
        return $this->postJson('/api/register', array_merge([
            'name' => 'New',
            'email' => 'new@example.test',
            'password' => 'long-enough-1',
            'password_confirmation' => 'long-enough-1',
        ], $fields));
    }

    public function test_someone_younger_than_the_minimum_cannot_sign_up(): void
    {
        $tooYoung = now()->subYears(User::MINIMUM_AGE)->addDay()->toDateString();

        $this->register(['birth_date' => $tooYoung])
            ->assertStatus(422)
            ->assertJsonPath('errors.birth_date.0', 'You must be at least ' . User::MINIMUM_AGE . ' to use the app.');

        $this->register(['age' => User::MINIMUM_AGE - 1])->assertStatus(422)->assertJsonValidationErrors('age');

        $this->assertSame(0, User::count());
    }

    public function test_someone_exactly_the_minimum_age_can_sign_up(): void
    {
        $this->register(['birth_date' => User::latestAllowedBirthDate()])->assertCreated();
    }

    public function test_the_consent_box_is_recorded_with_its_date(): void
    {
        $this->register(['health_data_consent' => true])->assertCreated();

        $this->assertNotNull(User::first()->health_data_consent_at);
    }

    public function test_an_older_app_without_the_box_still_signs_up_without_consent(): void
    {
        $this->register([])->assertCreated()->assertJsonPath('user.health_data_consent_at', null);
    }

    public function test_an_unticked_box_is_refused(): void
    {
        $this->register(['health_data_consent' => false])->assertStatus(422)->assertJsonValidationErrors('health_data_consent');
    }

    /** Accounts from before the age gate keep saving their profile. */
    public function test_an_existing_young_account_can_still_save_its_profile(): void
    {
        $birthDate = now()->subYears(14)->toDateString();
        $user = User::create(['name' => 'Young', 'email' => 'young@example.test', 'password' => 'x', 'birth_date' => $birthDate]);

        $this->actingAs($user)->putJson('/api/profile', ['birth_date' => $birthDate, 'weight' => 55])->assertOk();
        $this->actingAs($user)->putJson('/api/profile', ['birth_date' => $birthDate . 'T00:00:00.000', 'weight' => 56])->assertOk();

        $this->assertEquals(56, $user->fresh()->weight);
    }

    public function test_a_new_birth_date_must_meet_the_minimum(): void
    {
        $user = User::create(['name' => 'Adult', 'email' => 'adult@example.test', 'password' => 'x', 'birth_date' => '1990-05-01']);

        $this->actingAs($user)->putJson('/api/profile', ['birth_date' => now()->subYears(12)->toDateString()])
            ->assertStatus(422)
            ->assertJsonValidationErrors('birth_date');

        $this->assertSame('1990-05-01', $user->fresh()->birth_date->toDateString());
    }

    public function test_an_existing_account_can_give_consent_once(): void
    {
        $user = User::create(['name' => 'Old', 'email' => 'old@example.test', 'password' => 'x']);

        $first = $this->actingAs($user)->postJson('/api/profile/health-consent')->assertOk()->json('health_data_consent_at');
        $this->travel(2)->days();
        $second = $this->actingAs($user)->postJson('/api/profile/health-consent')->assertOk()->json('health_data_consent_at');

        $this->assertNotNull($first);
        $this->assertSame($first, $second);
        $this->assertNotNull($this->actingAs($user)->getJson('/api/profile')->json('health_data_consent_at'));
    }
}
