<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\CustomWorkout;
use App\Models\WeeklyCyclePlan;
use App\Models\ScheduledWorkout;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;


class WeeklyCyclePlanController extends Controller
{
    /** A year of sessions at most: 52 weeks is 364 rows. */
    private const WEEKS_RULE = 'integer|min:1|max:52';

    private const DAY_KEYS = 'mon,tue,wed,thu,fri,sat,sun';

public function index()
{
    $user = Auth::user();
    $weeks = [];

    // Only the user's own workout is shown. Sessions made before workout ids
    // were checked can point at someone else's; those show no workout.
    $workouts = ScheduledWorkout::with(['workout' => fn ($query) => $query->where('user_id', $user->id)])
        ->where('user_id', $user->id)
        ->orderBy('scheduled_at')
        ->get();

    foreach ($workouts as $scheduledWorkout) {
        $date = Carbon::parse($scheduledWorkout->scheduled_at);

        // Start of the week (Monday)
        $weekStart = $date->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
        $weekEnd = $date->copy()->endOfWeek(Carbon::SUNDAY)->toDateString();

        if (!isset($weeks[$weekStart])) {
            $weeks[$weekStart] = [
                'week_start' => $weekStart,
                'week_end' => $weekEnd,
                'days' => []
            ];

            // Initialize all days of the week
            for ($i = 0; $i < 7; $i++) {
                $day = Carbon::parse($weekStart)->addDays($i);
                $key = strtolower($day->format('D'));

                $weeks[$weekStart]['days'][$key] = [
                    'date' => $day->toDateString(),
                    'workouts' => []
                ];
            }
        }

        $dayKey = strtolower($date->format('D'));

        $weeks[$weekStart]['days'][$dayKey]['workouts'][] = $scheduledWorkout;
    }

    return response()->json([
        'weeks' => array_values($weeks)
    ]);
}

    /**
     * List the authenticated user's saved cycle plans (as reusable templates),
     * without regenerating or touching scheduled workouts.
     */
    public function savedPlans()
    {
        $plans = WeeklyCyclePlan::where('user_id', Auth::id())
            ->orderByDesc('created_at')
            ->get();

        return response()->json(['cycle_plans' => $plans]);
    }

    public function show($id)
    {
        $cyclePlan = WeeklyCyclePlan::where('id', $id)->where('user_id', Auth::id())->firstOrFail();

        return response()->json(['cycle_plan' => $cyclePlan]);
    }

    public function destroy($id)
    {
        $cyclePlan = WeeklyCyclePlan::where('id', $id)->where('user_id', Auth::id())->firstOrFail();
        $cyclePlan->delete();

        return response()->json(['message' => 'Cycle plan deleted']);
    }

    /**
     * Re-apply a previously saved cycle plan starting on a new date,
     * without requiring the user to rebuild the day-by-day pattern.
     */
    public function reuse(Request $request, $id)
    {
        $data = $request->validate([
            'start_date' => 'required|date',
            'weeks'      => 'sometimes|' . self::WEEKS_RULE,
        ]);

        $source = WeeklyCyclePlan::where('id', $id)->where('user_id', Auth::id())->firstOrFail();

        // Build an in-memory (unsaved) plan to drive schedule generation — reusing
        // a plan should only create ScheduledWorkout rows, not a duplicate saved
        // cycle plan, otherwise the source plan gets cloned into the saved list
        // every time it's reused.
        $cyclePlan = new WeeklyCyclePlan([
            'user_id'      => Auth::id(),
            'name'         => $source->name,
            'description'  => $source->description,
            'start_date'   => $data['start_date'],
            'weeks'        => $data['weeks'] ?? $source->weeks,
            'days_pattern' => $source->days_pattern,
        ]);

        $scheduledDates = $this->generateSchedule($cyclePlan);

        return response()->json([
            'cycle_plan'      => $source,
            'scheduled_dates' => $scheduledDates,
        ], 201);
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->planRules('required'));

        $data['user_id'] = Auth::id();
        [$cyclePlan, $scheduledDates] = DB::transaction(function () use ($data) {
            $cyclePlan = WeeklyCyclePlan::create($data);

            return [$cyclePlan, $this->generateSchedule($cyclePlan)];
        });

        return response()->json([
            'cycle_plan'      => $cyclePlan,
            'scheduled_dates' => $scheduledDates,
        ], 201);
    }
    public function update(Request $request, $id)
    {
        $data = $request->validate($this->planRules('sometimes'));

        $cyclePlan = WeeklyCyclePlan::where('id', $id)->where('user_id', Auth::id())->firstOrFail();
        unset($data['user_id']);

        // The plan's sessions are replaced, not added to: every edit used to
        // create the whole schedule again next to the old one. A new name or
        // description leaves the sessions as they are.
        $reschedule = array_intersect_key($data, array_flip(['start_date', 'weeks', 'days_pattern'])) !== [];
        $scheduledDates = DB::transaction(function () use ($cyclePlan, $data, $reschedule) {
            $cyclePlan->update($data);

            if (!$reschedule) {
                return ScheduledWorkout::where('weekly_cycle_plan_id', $cyclePlan->id)->orderBy('scheduled_at')->get()->all();
            }

            ScheduledWorkout::where('weekly_cycle_plan_id', $cyclePlan->id)->delete();

            return $this->generateSchedule($cyclePlan);
        });

        return response()->json([
            'cycle_plan'      => $cyclePlan,
            'scheduled_dates' => $scheduledDates,
        ], 200);
    }

    /**
     * Generate scheduled workout dates for the given cycle plan.
     *
     * @param WeeklyCyclePlan $cyclePlan
     * @return array
     */
    private function generateSchedule(WeeklyCyclePlan $cyclePlan)
    {
        $dates = [];
        $startDate = Carbon::parse($cyclePlan->start_date);
        $daysPattern = $cyclePlan->days_pattern; // associative array e.g., ['mon' => true, 'tue' => true, ...]
        $cycleWeeks = $cyclePlan->weeks;

        // Map weekday numbers (0 for Sunday, 1 for Monday, ...) to keys in daysPattern
        $weekdayMap = [
            0 => 'sun',
            1 => 'mon',
            2 => 'tue',
            3 => 'wed',
            4 => 'thu',
            5 => 'fri',
            6 => 'sat',
        ];


        // Only the user's own workouts. Validation checks new patterns; a plan
        // saved before that, which reuse() can replay, may name others.
        $ownWorkoutIds = CustomWorkout::where('user_id', $cyclePlan->user_id)
            ->whereIn('id', array_filter(array_values((array) $daysPattern), 'is_numeric'))
            ->pluck('id')
            ->all();

        $scheduled = [];
        for ($week = 0; $week < $cycleWeeks; $week++) {
            for ($day = 0; $day < 7; $day++) {
                $currentDate = $startDate->copy()->addWeeks($week)->addDays($day);
                $dayKey = $weekdayMap[$currentDate->dayOfWeek];
                if (isset($daysPattern[$dayKey]) && !empty($daysPattern[$dayKey])) {
                    $workoutId = $daysPattern[$dayKey]; // e.g., the workout plan ID
                    if (!in_array((int) $workoutId, $ownWorkoutIds, true)) {
                        continue;
                    }
                    // Create a scheduled workout record. A saved plan is
                    // remembered on it so an edit can replace its sessions;
                    // reuse() passes an unsaved plan, whose sessions stand alone.
                    $scheduledWorkout = ScheduledWorkout::create([
                        'user_id'    => $cyclePlan->user_id,
                        'workout_id' => $workoutId,
                        'weekly_cycle_plan_id' => $cyclePlan->exists ? $cyclePlan->id : null,
                        'scheduled_at' => $currentDate->toDateTimeString(),
                    ]);
                    $scheduled[] = $scheduledWorkout;
                }
            }
        }

        return $scheduled;
    }

    /**
     * @param string $presence 'required' to create, 'sometimes' to edit
     */
    private function planRules(string $presence): array
    {
        return [
            'name'         => $presence . '|string|max:255',
            'description'  => 'sometimes|nullable|string|max:2000',
            'start_date'   => $presence . '|date',
            'weeks'        => $presence . '|' . self::WEEKS_RULE,
            // e.g. {"mon": 1, "tue": 2, "wed": null, "thu": 1, "fri": 2, "sat": null, "sun": null}:
            // a day of the week to one of the user's own custom workouts, or
            // null for a rest day.
            'days_pattern'   => $presence . '|array:' . self::DAY_KEYS,
            'days_pattern.*' => ['nullable', 'integer', ScheduledWorkoutController::ownWorkout(Auth::id())],
        ];
    }
}
