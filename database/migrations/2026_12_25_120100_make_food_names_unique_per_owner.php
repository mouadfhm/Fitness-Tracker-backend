<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * foods.name was unique across every user, so once one person added a custom
 * "Protein shake" nobody else could, and they could not see the first one
 * either. Names are now unique per owner: (name, added_by). Global foods have
 * a null added_by, which a unique index does not compare, so FoodSeeder keeps
 * checking for an existing global name itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('foods', function (Blueprint $table) {
            $table->unique(['name', 'added_by'], 'foods_name_owner_unique');
            $table->dropUnique('foods_name_unique');
        });
    }

    public function down(): void
    {
        Schema::table('foods', function (Blueprint $table) {
            $table->unique('name', 'foods_name_unique');
            $table->dropUnique('foods_name_owner_unique');
        });
    }
};
