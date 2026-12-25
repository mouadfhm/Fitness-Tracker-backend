<?php

namespace Tests\Feature;

use App\Models\CustomWorkout;
use App\Models\GymExercise;
use App\Models\NotificationLog;
use App\Models\ScheduledWorkout;
use App\Models\User;
use App\Services\NotificationContentService;
use App\Services\NotificationCopy;
use App\Services\NotificationFacts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Push notifications were always in English. The server now remembers the
 * app's language and writes them in it.
 */
class NotificationLanguageTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::create(['name' => 'Me', 'email' => 'me@example.test', 'password' => 'x']);
    }

    public function test_the_apps_language_is_remembered_from_its_requests(): void
    {
        $user = $this->user();
        $this->assertSame('en', $user->notificationLocale());

        $this->actingAs($user)->withHeader('Accept-Language', 'fr-FR')->getJson('/api/profile')->assertOk();
        $this->assertSame('fr', $user->fresh()->locale);
        $this->assertSame('fr', $user->fresh()->notificationLocale());

        $this->actingAs($user)->getJson('/api/profile?lang=en')->assertOk();
        $this->assertSame('en', $user->fresh()->locale);
    }

    public function test_an_unsupported_language_changes_nothing(): void
    {
        $user = $this->user();
        $user->forceFill(['locale' => 'fr'])->save();

        $this->actingAs($user)->withHeader('Accept-Language', 'de-DE')->getJson('/api/profile')->assertOk();

        $this->assertSame('fr', $user->fresh()->locale);
    }

    public function test_reminders_are_written_in_french_for_a_french_user(): void
    {
        $copy = NotificationContentService::compose(
            NotificationLog::TYPE_MEAL_REMINDER,
            new NotificationFacts(localHour: 10, locale: 'fr'),
        );

        $this->assertSame(NotificationCopy::get('meal_reminder.title', 'fr'), $copy['title']);
        $this->assertStringContainsString("N'oubliez pas", $copy['body']);
    }

    public function test_a_session_reminder_names_the_workout_and_exercises_in_french(): void
    {
        $this->travelTo(Carbon::parse('2027-01-04 16:30:00', 'UTC'));
        $user = $this->user();
        $user->forceFill(['locale' => 'fr', 'timezone' => 'UTC'])->save();
        $workout = CustomWorkout::create(['user_id' => $user->id, 'name' => 'Jambes']);
        $squat = GymExercise::create([
            'name' => 'Barbell Full Squat (BFS)', 'name_en' => 'Barbell squat', 'name_fr' => 'Squat à la barre',
            'description' => '-', 'type' => 'Strength', 'body_part' => 'Quadriceps', 'equipment' => 'Barbell', 'level' => 'Intermediate',
        ]);
        $workout->gym_exercises()->attach($squat->id, ['sets' => 3, 'reps' => 10]);
        ScheduledWorkout::create(['user_id' => $user->id, 'workout_id' => $workout->id, 'scheduled_at' => '2027-01-04 18:00:00']);

        $this->artisan('send:workout-session-reminder')->assertSuccessful();

        $log = NotificationLog::where('user_id', $user->id)->sole();
        $this->assertSame('🏋️ Jambes dans une heure', $log->title);
        $this->assertSame('Au programme : Squat à la barre.', $log->body);
    }

    public function test_every_english_text_has_a_french_one_with_the_same_placeholders(): void
    {
        $texts = (new \ReflectionClassConstant(NotificationCopy::class, 'TEXT'))->getValue();
        $placeholders = function (string $text): array {
            preg_match_all('/:[a-z_]+/', $text, $matches);
            sort($matches[0]);

            return array_values(array_unique($matches[0]));
        };

        $this->assertSame(array_keys($texts['en']), array_keys($texts['fr']));
        foreach ($texts['en'] as $key => $english) {
            $this->assertSame($placeholders($english), $placeholders($texts['fr'][$key]), $key);
        }
    }

    public function test_kilos_use_a_decimal_comma_in_french(): void
    {
        $this->assertSame('1.5', NotificationCopy::kg(1.5, 'en'));
        $this->assertSame('1,5', NotificationCopy::kg(1.5, 'fr'));
        $this->assertSame('2', NotificationCopy::kg(2.0, 'fr'));
    }
}
