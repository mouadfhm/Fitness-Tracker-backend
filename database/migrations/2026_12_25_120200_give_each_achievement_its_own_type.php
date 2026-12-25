<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Two achievements shared the type "streak" and two shared "calories", so a
 * five-day meal streak unlocked Consistency King (a workout streak) and
 * burning 3,000 kcal unlocked Bulk Monster (calories eaten in a day). Each now
 * has its own type, matching AchievementSeeder; rows are found by their
 * English name, which is unique.
 */
return new class extends Migration
{
    private const TYPES = [
        'Dietitian'         => ['streak', 'meal_streak'],
        'Consistency King'  => ['streak', 'workout_streak'],
        'Bulk Monster'      => ['calories', 'daily_calories'],
        'Fat Burner'        => ['calories', 'calories_burned'],
    ];

    public function up(): void
    {
        foreach (self::TYPES as $name => [, $new]) {
            DB::table('achievements')->where('name', $name)->update(['type' => $new]);
        }
    }

    public function down(): void
    {
        foreach (self::TYPES as $name => [$old]) {
            DB::table('achievements')->where('name', $name)->update(['type' => $old]);
        }
    }
};
