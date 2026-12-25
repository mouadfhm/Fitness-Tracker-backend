<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;

class NotificationLog extends Model
{
    use Prunable;

    /**
     * Rows older than this are deleted by `model:prune` (routes/console.php).
     * The longest look-back that reads this table is the reminder backoff's
     * seven-day gap, so half a year keeps every decision intact while the
     * table stops growing forever.
     */
    public const KEEP_DAYS = 180;
    // Types. Anything sent has to name itself as one of these so open rates can
    // be compared per kind of notification rather than in aggregate.
    public const TYPE_MEAL_REMINDER    = 'meal_reminder';
    public const TYPE_WORKOUT_REMINDER = 'workout_reminder';
    public const TYPE_ACHIEVEMENT      = 'achievement';
    public const TYPE_WINBACK          = 'winback';

    // Separate from TYPE_WORKOUT_REMINDER, which is the unconditional 18:30
    // nag. This one names a session the user themselves put in the calendar,
    // and the whole reason for splitting the type is that their open rates
    // should differ enormously. If they turn out not to, the premise of the
    // feature is wrong and this table is where that becomes visible.
    public const TYPE_SESSION_REMINDER = 'session_reminder';

    // The one notification in the app that is not asking for a behaviour but
    // defending one the user already has. Its own type because its open rate is
    // the measurement the whole streak feature stands on: if loss aversion works
    // it should beat every other type here, and if it does not, the mechanic is
    // not earning the notification and this table is where that shows.
    public const TYPE_STREAK_AT_RISK = 'streak_at_risk';

    // Outcomes. `skipped` means we never attempted a send (no registered
    // device); `failed` means FCM rejected it.
    public const STATUS_SENT    = 'sent';
    public const STATUS_FAILED  = 'failed';
    public const STATUS_SKIPPED = 'skipped';

    protected $fillable = [
        'user_id',
        'type',
        'title',
        'body',
        'status',
        'error',
        'sent_at',
        'opened_at',
    ];

    protected $casts = [
        'sent_at'   => 'datetime',
        'opened_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function prunable()
    {
        return static::where('sent_at', '<', now()->subDays(self::KEEP_DAYS));
    }
}
