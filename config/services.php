<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'deepl' => [
        'key' => env('DEEPL_API_KEY'),
    ],

    // Live meal scanner: each camera frame goes to this model, which names
    // the foods, where they are and roughly how many grams.
    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'meal_scan_model' => env('MEAL_SCAN_MODEL', 'claude-haiku-5-5'),
        // Off while the app hides the scanner: every call is paid, so the
        // route answers 503 until this is turned on with the feature.
        'meal_scan_enabled' => (bool) env('MEAL_SCAN_ENABLED', false),
    ],

];
