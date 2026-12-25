<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Achievement extends Model
{
    protected $fillable = ['name', 'name_fr', 'description', 'description_fr', 'target', 'type', 'icon'];
    protected $appends = ['display_name', 'display_description'];

    /**
     * The type as the app knows it. Two achievements shared "streak" and two
     * "calories" until each got a counter of its own (AchievementService),
     * but the app picks a label, icon and colour by type and shows a type it
     * doesn't know as a raw code. So the JSON keeps the old type, and the
     * exact one goes out as "kind".
     */
    public const APP_TYPES = [
        'meal_streak'     => 'streak',
        'workout_streak'  => 'streak',
        'daily_calories'  => 'calories',
        'calories_burned' => 'calories',
    ];

    public function toArray()
    {
        $data = parent::toArray();

        if (isset($data['type'])) {
            $data['kind'] = $data['type'];
            $data['type'] = self::APP_TYPES[$data['type']] ?? $data['type'];
        }

        return $data;
    }

    public function getDisplayNameAttribute()
    {
        if (app()->getLocale() === 'fr' && !empty($this->name_fr)) {
            return $this->name_fr;
        }

        return $this->name;
    }

    public function getDisplayDescriptionAttribute()
    {
        if (app()->getLocale() === 'fr' && !empty($this->description_fr)) {
            return $this->description_fr;
        }

        return $this->description;
    }
}
