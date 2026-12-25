<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * locale: the app's language (en or fr), remembered from the Accept-Language
 * header the app sends, so push notifications go out in that language rather
 * than always in English.
 *
 * health_data_consent_at: when the user ticked the explicit consent for their
 * weight, meals and workouts (GDPR Art. 9). Null for accounts that have not
 * given it yet; the app asks them on its next launch.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('locale', 5)->nullable()->after('timezone');
            $table->timestamp('health_data_consent_at')->nullable()->after('locale');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['locale', 'health_data_consent_at']);
        });
    }
};
