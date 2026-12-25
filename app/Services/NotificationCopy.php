<?php

namespace App\Services;

/**
 * Every push notification's wording, in English and French.
 *
 * Plain PHP rather than Laravel's lang files so that
 * NotificationContentService::compose() stays a pure function its unit tests
 * can run without the framework. The language is the user's
 * (User::notificationLocale()), not the request's: reminders are sent from
 * scheduled runs that have no request.
 */
final class NotificationCopy
{
    private const TEXT = [
        'en' => [
            'achievement.title' => '🎉 Achievement Unlocked!',
            'achievement.body'  => "You've unlocked: :name",

            'meal_reminder.title' => '🍽 Time for Your First Meal of The Day!',
            'meal_reminder.body'  => "Don't forget to follow your diet!",

            'workout_reminder.title' => '🏋️ Time for Your Workout!',
            'workout_reminder.body'  => "Don't forget to exercise today and stay fit!",

            'neutral.title' => 'Fitness Tracker',
            'neutral.body'  => 'Open the app to keep your log up to date.',

            'calorie_gap.title' => '🍽 Still room on today’s goal',
            'calorie_gap.body'  => "You're :kcal kcal under your goal — still time to log dinner.",

            'weigh_in.title_down' => '⚖️ Down :amount kg :span',
            'weigh_in.title_up'   => '⚖️ Up :amount kg :span',
            'weigh_in.this_month' => 'this month',
            'weigh_in.in_days'    => 'in :days days',
            'weigh_in.body'       => "Log today's weigh-in to keep the trend honest.",

            'record.match_title' => '🏋️ One workout from your record',
            'record.match_body'  => "You've trained :recent days this week. One more today matches your record of :record.",
            'record.new_title'   => '🏋️ A new record is one workout away',
            'record.new_body'    => "You've trained :recent days this week — already your best. Train today and it's a new record.",

            'streak.title' => '🔥 :days-day streak',
            'streak.body'  => "Don't break it — log anything today.",

            'session.title_in_an_hour' => '🏋️ :name in an hour',
            'session.title_today'      => '🏋️ :name today',
            'session.body_exercises'   => 'Your plan says :exercises.',
            'session.body_in_an_hour'  => 'You put this one in your calendar. Time to get moving.',
            'session.body_today'       => "It's on today's schedule. Don't let it slide.",
            'session.unnamed'          => 'Your workout',
        ],

        'fr' => [
            'achievement.title' => '🎉 Succès débloqué !',
            'achievement.body'  => 'Vous avez débloqué : :name',

            'meal_reminder.title' => "🍽 C'est l'heure de votre premier repas !",
            'meal_reminder.body'  => "N'oubliez pas de suivre votre programme !",

            'workout_reminder.title' => "🏋️ C'est l'heure de votre séance !",
            'workout_reminder.body'  => "N'oubliez pas de bouger aujourd'hui pour rester en forme !",

            'neutral.title' => 'Fitness Tracker',
            'neutral.body'  => "Ouvrez l'app pour garder votre suivi à jour.",

            'calorie_gap.title' => '🍽 Encore de la marge sur votre objectif',
            'calorie_gap.body'  => 'Il vous reste :kcal kcal avant votre objectif, encore le temps de noter le dîner.',

            'weigh_in.title_down' => '⚖️ :amount kg de moins :span',
            'weigh_in.title_up'   => '⚖️ :amount kg de plus :span',
            'weigh_in.this_month' => 'ce mois-ci',
            'weigh_in.in_days'    => 'en :days jours',
            'weigh_in.body'       => 'Notez votre pesée du jour pour suivre la tendance.',

            'record.match_title' => '🏋️ À une séance de votre record',
            'record.match_body'  => "Vous avez fait :recent jours d'entraînement cette semaine. Une séance de plus aujourd'hui égale votre record de :record.",
            'record.new_title'   => '🏋️ Un nouveau record à une séance',
            'record.new_body'    => "Vous avez fait :recent jours d'entraînement cette semaine, déjà votre record. Entraînez-vous aujourd'hui pour en établir un nouveau.",

            'streak.title' => '🔥 Série de :days jours',
            'streak.body'  => "Ne la cassez pas : notez quelque chose aujourd'hui.",

            'session.title_in_an_hour' => '🏋️ :name dans une heure',
            'session.title_today'      => "🏋️ :name aujourd'hui",
            'session.body_exercises'   => 'Au programme : :exercises.',
            'session.body_in_an_hour'  => "Vous l'avez prévue dans votre agenda. C'est le moment de bouger.",
            'session.body_today'       => "Elle est prévue aujourd'hui. Ne la laissez pas filer.",
            'session.unnamed'          => 'Votre séance',
        ],
    ];

    /**
     * @param array<string,string|int|float> $replace values for :placeholders
     */
    public static function get(string $key, string $locale = 'en', array $replace = []): string
    {
        $text = self::TEXT[$locale][$key] ?? self::TEXT['en'][$key] ?? $key;

        $pairs = [];
        foreach ($replace as $name => $value) {
            $pairs[':' . $name] = (string) $value;
        }

        // strtr tries the longest placeholder first, so :record is never cut short.
        return strtr($text, $pairs);
    }

    /**
     * One decimal and no trailing zero, with the decimal mark of the language:
     * "1.5" in English, "1,5" in French.
     */
    public static function kg(float $kg, string $locale = 'en'): string
    {
        $text = rtrim(rtrim(number_format(round($kg, 1), 1, '.', ''), '0'), '.');

        return $locale === 'fr' ? str_replace('.', ',', $text) : $text;
    }
}
