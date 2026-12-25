<?php
namespace App\Services;

use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\Notification;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Exception\Messaging\InvalidArgument;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Models\NotificationLog;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Models\UserDevice;
use Throwable;

class NotificationService
{
    /**
     * How many recipients are processed per sendBatch() call. A holdover from
     * the FCM batch endpoint's 500-message limit; it now only bounds how many
     * notification_logs rows are held open at once.
     */
    private const BATCH_SIZE = 500;

    /**
     * Which screen a tapped notification of each type should open.
     *
     * The app has read `data['route']` since spec 03 shipped on the Flutter side
     * — see NavigationService.deepLinkTarget — but nothing here ever wrote it,
     * so every tap fell through to "open wherever you were". The values are the
     * four route keys that map to real screens; anything else the app resolves
     * to home rather than dropping the tap, so a typo here is survivable.
     *
     * A sender may override this per message (see sendPersonalized): copy that
     * names a weigh-in should land on the screen with the weigh-in on it, not on
     * whichever screen its notification type usually points at.
     */
    private const ROUTES = [
        NotificationLog::TYPE_MEAL_REMINDER    => 'foods',
        NotificationLog::TYPE_WORKOUT_REMINDER => 'workouts',
        NotificationLog::TYPE_SESSION_REMINDER => 'workouts',
        NotificationLog::TYPE_ACHIEVEMENT      => 'profile',
        NotificationLog::TYPE_WINBACK          => 'home',

        // Home, because the nudge says "log anything" and home is the nutrition
        // tracker — the shortest path from the notification to the action that
        // saves the streak. Sending it to `foods` would quietly narrow the offer
        // to a meal, when a workout would have done just as well.
        NotificationLog::TYPE_STREAK_AT_RISK   => 'home',
    ];

    private const DEFAULT_ROUTE = 'home';

    /**
     * @param string $type One of the NotificationLog::TYPE_* constants.
     * @param string|null $route Overrides the default screen for this type.
     */
    public function sendNotification($userId, $title, $body, string $type, ?string $route = null): ?NotificationLog
    {
        // Preferences are enforced here rather than in each command, and this is
        // the one place worth defending. Every notification in the app already
        // funnels through this method, so a new sender inherits the user's
        // choices without its author having to know they exist. Put the same
        // check in the callers instead and honouring preferences becomes a
        // convention, which is a thing that holds until the day someone is in a
        // hurry.
        $suppression = $this->suppressionReason($userId, $type);

        if ($suppression !== null) {
            return $this->logSkipped($userId, $title, $body, $type, $suppression);
        }

        // Written before the send because its id has to travel in the payload:
        // that is what the app posts back when the notification is tapped. The
        // status is corrected below if the send does not actually land.
        $log = $this->openLog($userId, $title, $body, $type);

        $device = UserDevice::where('user_id', $userId)->first();
        if (!$device) {
            $this->closeLog($log, NotificationLog::STATUS_SKIPPED, 'No registered device');
            return $log;
        }

        $data = $this->dataBlock($type, $route, $log);

        try {
            app('firebase')->send($this->buildMessage($device->device_token, $title, $body, $data));
        } catch (NotFound | InvalidArgument $e) {
            // The app was uninstalled or the token was rotated. Drop it so we
            // stop paying for a send on every reminder run.
            Log::info('Dropping stale FCM token', ['user_id' => $userId]);
            $device->delete();
            $this->closeLog($log, NotificationLog::STATUS_FAILED, $e->getMessage());
        } catch (Throwable $e) {
            // Never let a failed push break the request that triggered it
            // (unlocking an achievement, logging a meal).
            Log::error('FCM send failed', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
            $this->closeLog($log, NotificationLog::STATUS_FAILED, $e->getMessage());
        }

        return $log;
    }

    /**
     * Send one identical notification to many users in batched FCM calls.
     *
     * The daily commands used to loop over every user and make one HTTP call
     * each, synchronously, inside a cron-triggered process. That is fine at the
     * current size and becomes a timeout at ten times it — the failure arrives
     * as "reminders stopped going out" long before anyone thinks to look at how
     * they are sent.
     *
     * Sent one `send()` call per recipient. This used to go through `sendAll()`,
     * which posts to FCM's batch endpoint; Google has retired that endpoint
     * (`/batch` answers 404), so every bulk send failed. Multicast was never an
     * option: it posts a single *identical* payload to a list of tokens, and ours
     * is not identical — it carries the `log_id` the app posts back when the
     * notification is tapped, so multicast would silently switch off open-rate
     * tracking. Each message keeps its own data.
     *
     * Kept as the front door for broadcast copy, but it is now a special case of
     * sendPersonalized() below — the same text for everybody — rather than a
     * separate path. One implementation means the preference, quiet-hours and
     * stale-token handling below cannot come to differ between the two.
     *
     * @param  int[] $userIds
     * @param  string $type One of the NotificationLog::TYPE_* constants.
     * @return array{sent:int,failed:int,skipped:int}
     */
    public function sendBulk(array $userIds, string $title, string $body, string $type): array
    {
        $copy = [];

        foreach (array_unique(array_map('intval', $userIds)) as $userId) {
            $copy[$userId] = ['title' => $title, 'body' => $body];
        }

        return $this->sendPersonalized($copy, $type);
    }

    /**
     * Send many users a notification each, with its own copy, in batched calls.
     *
     * Spec 06 says personalized copy "cannot use sendMulticast" and must fall
     * back to sending one at a time. The first half is true and the second no
     * longer follows, because sendBulk() never used multicast in the first place
     * — see the note above. `sendAll()` takes an array of complete, independent
     * messages, so copy that names the person costs exactly what broadcast copy
     * costs: one HTTP call per 500 users. Dropping to per-user sends here would
     * have given up spec 04's batching on the app's two highest-volume
     * notifications in exchange for nothing.
     *
     * @param array<int,array{title:string,body:string,route?:string}> $copyByUserId
     * @param string $type One of the NotificationLog::TYPE_* constants.
     * @return array{sent:int,failed:int,skipped:int}
     */
    public function sendPersonalized(array $copyByUserId, string $type): array
    {
        $result = ['sent' => 0, 'failed' => 0, 'skipped' => 0];

        if ($copyByUserId === []) {
            return $result;
        }

        $userIds = array_map('intval', array_keys($copyByUserId));

        // Two passes. Suppressed users and users with no device are decided and
        // logged first so that the batches which do go out are full ones: a
        // single pass would let 500 candidates become 40 messages and turn the
        // batching back into what it replaced.
        $recipients = [];

        foreach (array_chunk($userIds, self::BATCH_SIZE) as $chunk) {
            $tokens = UserDevice::whereIn('user_id', $chunk)->pluck('device_token', 'user_id');

            // The users and preferences the suppression check needs, fetched
            // once for the chunk. Asked per user this was two SELECTs each —
            // and one of them re-read a row the caller already had loaded.
            $context = $this->suppressionContext($chunk);

            foreach ($chunk as $userId) {
                $title = $copyByUserId[$userId]['title'];
                $body  = $copyByUserId[$userId]['body'];

                $suppression = $this->suppressionReasonFrom($context, (int) $userId, $type);

                if ($suppression !== null) {
                    $this->logSkipped($userId, $title, $body, $type, $suppression);
                    $result['skipped']++;
                    continue;
                }

                $token = $tokens[$userId] ?? null;

                if (!$token) {
                    $this->logSkipped($userId, $title, $body, $type, 'No registered device');
                    $result['skipped']++;
                    continue;
                }

                $recipients[$userId] = $token;
            }
        }

        foreach (array_chunk($recipients, self::BATCH_SIZE, true) as $batch) {
            $this->sendBatch($batch, $copyByUserId, $type, $result);
        }

        return $result;
    }

    /**
     * Send to up to BATCH_SIZE recipients.
     *
     * @param array<int,string> $recipients user id => device token
     * @param array<int,array{title:string,body:string,route?:string}> $copyByUserId
     * @param array{sent:int,failed:int,skipped:int} $result
     */
    private function sendBatch(array $recipients, array $copyByUserId, string $type, array &$result): void
    {
        $messages = [];
        $tokens = [];
        $userIdsByIndex = [];

        // Keyed by token because that is all the report gives back to identify a
        // sub-response by. A list per token rather than a single log: the same
        // physical device can be registered against two users (user_devices is
        // upserted on user_id), and both of those rows deserve their outcome.
        $logsByToken = [];

        foreach ($recipients as $userId => $token) {
            $title = $copyByUserId[$userId]['title'];
            $body  = $copyByUserId[$userId]['body'];

            $log = $this->openLog($userId, $title, $body, $type);

            $data = $this->dataBlock($type, $copyByUserId[$userId]['route'] ?? null, $log);

            try {
                $messages[] = $this->buildMessage($token, $title, $body, $data);
                // Parallel to $messages: who each one is for, so a failed send
                // can be traced back to its token and user.
                $tokens[] = $token;
                $userIdsByIndex[] = $userId;
            } catch (Throwable $e) {
                // A token the SDK will not even accept as a target. Left out of
                // the batch rather than allowed to reject the whole request.
                Log::warning('Skipping unusable FCM token', [
                    'user_id' => $userId,
                    'error' => $e->getMessage(),
                ]);
                $this->closeLog($log, NotificationLog::STATUS_FAILED, $e->getMessage());
                $result['failed']++;
                continue;
            }

            if ($log) {
                $logsByToken[$token][] = $log;
            }
        }

        if ($messages === []) {
            return;
        }

        $attempted = count($messages);

        try {
            $firebase = app('firebase');
        } catch (Throwable $e) {
            // The client could not even be built — missing or unreadable
            // credentials. As everywhere else here, it must not take the
            // caller down with it; the next scheduled run will try again.
            Log::error('FCM bulk send failed', [
                'type' => $type,
                'recipients' => $attempted,
                'error' => $e->getMessage(),
            ]);

            foreach ($logsByToken as $logs) {
                foreach ($logs as $log) {
                    $this->closeLog($log, NotificationLog::STATUS_FAILED, $e->getMessage());
                }
            }

            $result['failed'] += $attempted;
            return;
        }

        $failed = 0;
        $stale = [];

        // One send() per message. Google retired the batch endpoint that
        // sendAll() posts to (`/batch` now answers 404), so every bulk send
        // failed. send() uses the HTTP v1 API, as sendNotification() already
        // does. A failure is recorded per message and never aborts the rest.
        foreach ($messages as $i => $message) {
            $token = $tokens[$i];

            try {
                $firebase->send($message);
            } catch (NotFound | InvalidArgument $e) {
                // The app was uninstalled or the token was rotated; dropped
                // below in a single delete.
                $stale[$token] = true;
                $failed++;
                $this->failLogs($logsByToken[$token] ?? [], $e->getMessage());
            } catch (Throwable $e) {
                Log::error('FCM send failed', [
                    'user_id' => $userIdsByIndex[$i],
                    'error' => $e->getMessage(),
                ]);
                $failed++;
                $this->failLogs($logsByToken[$token] ?? [], $e->getMessage());
            }
        }

        $result['failed'] += $failed;
        $result['sent'] += max(0, $attempted - $failed);

        $stale = array_map('strval', array_keys($stale));

        if ($stale !== []) {
            Log::info('Dropping stale FCM tokens', ['count' => count($stale)]);
            UserDevice::whereIn('device_token', $stale)->delete();
        }
    }

    /**
     * The FCM `data` block: everything the app needs that is not the visible text.
     *
     * `log_id` is what the app posts back on a tap (spec 01) and `route` is the
     * screen that tap should land on (spec 03). Both are strings because FCM's
     * data payload is string-to-string and an int would arrive as one anyway,
     * having been converted somewhere neither end controls.
     */
    private function dataBlock(string $type, ?string $route, ?NotificationLog $log): array
    {
        $data = [
            'type'  => $type,
            'route' => $route ?? self::ROUTES[$type] ?? self::DEFAULT_ROUTE,
        ];

        if ($log) {
            $data['log_id'] = (string) $log->id;
        }

        return $data;
    }

    /**
     * Shared by both send paths so the Android channel id cannot drift between
     * them. It has to match `firebase_service.dart` and the manifest's
     * `default_notification_channel_id`, and a reminder posted to a channel the
     * app never created is a notification nobody sees.
     */
    private function buildMessage(string $token, string $title, string $body, array $data): CloudMessage
    {
        return CloudMessage::new()
            ->withToken($token)
            ->withNotification(Notification::create($title, $body))
            ->withData($data)
            ->withAndroidConfig([
                'priority' => 'high',
                'notification' => [
                    'channel_id' => 'fitness_reminders',
                    'sound' => 'default',
                ],
            ]);
    }

    /**
     * Record a notification we chose not to send.
     *
     * A withheld reminder is a decision, and a decision that leaves no trace is
     * indistinguishable from a bug. The row carries the copy the user would
     * have received, so "why did this person hear nothing for a week?" is
     * answerable from the table alone.
     *
     * Note for anyone querying this: `sent_at` is populated on skipped rows too
     * (the column is NOT NULL) and means "when the decision was made", not that
     * anything was delivered. Filter on status before reading it.
     */
    public function logSkipped($userId, $title, $body, string $type, string $reason): ?NotificationLog
    {
        try {
            return NotificationLog::create([
                'user_id' => $userId,
                'type'    => $type,
                'title'   => $title,
                'body'    => $body,
                'status'  => NotificationLog::STATUS_SKIPPED,
                'error'   => Str::limit($reason, 250),
                'sent_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::error('Could not log skipped notification', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Why this send should not happen, or null to go ahead.
     *
     * Returns a sentence rather than a boolean because it lands in the log row's
     * `error` column, where "Quiet hours 22:00-08:00 (Europe/Paris)" answers the
     * support question on its own and a bare `false` starts an investigation.
     *
     * Fails open. The realistic failure here is the table not existing yet —
     * code deployed a moment before its migration ran — and during that window
     * failing open means behaving exactly as the app did yesterday. Failing
     * closed would instead stop every notification for every user, silently,
     * at the moment nobody is watching for it. A user's opt-out surviving a few
     * minutes longer than it should is the smaller of those two.
     */
    private function suppressionReason($userId, string $type): ?string
    {
        try {
            return $this->suppressionReasonFor(
                User::find($userId),
                NotificationPreference::forUser((int) $userId),
                $type
            );
        } catch (Throwable $e) {
            Log::error('Could not read notification preferences', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * The decision itself, once the two lookups have been done.
     *
     * Split out so the single-send and bulk paths share it rather than each
     * carrying a copy. They are the two halves of the same rule, and a rule
     * about what a user has opted out of is not one to let drift.
     */
    private function suppressionReasonFor(?User $user, NotificationPreference $preferences, string $type): ?string
    {
        if (!$preferences->allowsType($type)) {
            return "Disabled by user preference: {$type}";
        }

        // Quiet hours are the user's hours. Evaluating them against the
        // server's clock would mute a user in Tokyo through their afternoon
        // and leave them audible at 2am, which is precisely backwards.
        $timezone = $user ? $user->timezoneOrDefault() : User::DEFAULT_TIMEZONE;
        $localNow = $user ? $user->localNow() : now()->setTimezone($timezone);

        if ($preferences->isQuietAt($localNow)) {
            return sprintf(
                'Quiet hours %s-%s (%s)',
                QuietHours::format($preferences->quiet_from),
                QuietHours::format($preferences->quiet_to),
                $timezone
            );
        }

        return null;
    }

    /**
     * Everything suppressionReasonFor needs for a whole chunk, in two queries.
     *
     * Returns null if either lookup failed, which the caller reads as "send to
     * everyone in this chunk". That is the same fail-open the per-user path
     * above has always had, widened to the chunk — see suppressionReason's note
     * on why the realistic failure here is a missing table and why failing
     * closed would be the worse of the two.
     *
     * @param  int[] $userIds
     * @return array{users: array<int,User>, preferences: array<int,NotificationPreference>}|null
     */
    private function suppressionContext(array $userIds): ?array
    {
        try {
            return [
                'users' => User::whereIn('id', $userIds)->get()->keyBy('id')->all(),
                'preferences' => NotificationPreference::forUsers($userIds),
            ];
        } catch (Throwable $e) {
            Log::error('Could not read notification preferences', [
                'user_ids' => count($userIds),
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * suppressionReason for a user whose chunk has already been loaded.
     *
     * The missing-row case and the failed-lookup case are deliberately not the
     * same thing here, because they look alike and mean opposite things. A user
     * with no preferences row gets DEFAULTS, so their quiet hours still apply;
     * a chunk whose lookup threw gets nothing suppressed at all. Reading the
     * second as the first would start muting every user overnight during a
     * deploy that landed a moment before its migration, silently.
     *
     * @param array{users: array<int,User>, preferences: array<int,NotificationPreference>}|null $context
     */
    private function suppressionReasonFrom(?array $context, int $userId, string $type): ?string
    {
        if ($context === null) {
            return null;
        }

        try {
            return $this->suppressionReasonFor(
                $context['users'][$userId] ?? null,
                $context['preferences'][$userId] ?? NotificationPreference::defaultFor($userId),
                $type
            );
        } catch (Throwable $e) {
            Log::error('Could not read notification preferences', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Logging is bookkeeping, not the point of the call. If the table is
     * missing or the write fails, the notification still goes out.
     */
    private function openLog($userId, $title, $body, string $type): ?NotificationLog
    {
        try {
            return NotificationLog::create([
                'user_id' => $userId,
                'type'    => $type,
                'title'   => $title,
                'body'    => $body,
                'status'  => NotificationLog::STATUS_SENT,
                'sent_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::error('Could not open notification log', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * @param NotificationLog[] $logs
     */
    private function failLogs(array $logs, string $error): void
    {
        foreach ($logs as $log) {
            $this->closeLog($log, NotificationLog::STATUS_FAILED, $error);
        }
    }

    private function closeLog(?NotificationLog $log, string $status, ?string $error = null): void
    {
        if (!$log) return;

        try {
            $log->update([
                'status' => $status,
                // `error` is a varchar; an unbounded exception message would
                // fail the write and take the caller down with it.
                'error'  => $error === null ? null : Str::limit($error, 250),
            ]);
        } catch (Throwable $e) {
            Log::error('Could not close notification log', [
                'log_id' => $log->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
