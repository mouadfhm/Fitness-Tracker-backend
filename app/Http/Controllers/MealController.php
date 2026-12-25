<?php

namespace App\Http\Controllers;

use App\Models\Food;
use App\Models\Meal;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Services\AchievementService;
use Throwable;

class MealController extends Controller
{
    /** Grams in one entry: more than nothing, at most 5 kg. */
    private const QUANTITY_RULE = 'numeric|gt:0|max:5000';

    private const MAX_FOODS = 100;

    // List all meals for the authenticated user
    public function index(Request $request)
    {
        $query = Meal::query();
        if ($request->has('date')) {
            $query->whereDate('date', $request->date);
        } else {
            $query->whereDate('date', '>=', now()->subDays(30));
        }
        if ($request->has('meal_time')) {
            $query->where('meal_time', $request->meal_time);
        }
        $meals = $query->with('foods')
            ->where('user_id', Auth::id())
            ->orderBy('date', 'desc')
            ->get();
        return response()->json($meals);
    }
    // meals total macros
    public function totalMacros()
    {
        $meals = Auth::user()->meals()->with('foods')->whereDate('date', now()->toDateString())->get();
        $totalCalories = 0;
        $totalProtein = 0;
        $totalFat = 0;
        $totalCarbs = 0;
        foreach ($meals as $meal) {
            foreach ($meal->foods as $food) {
                $quantity = $food->pivot->quantity / 100; // Get the quantity for this food in the meal
                $totalCalories += $food->calories * $quantity;
                $totalProtein += $food->protein * $quantity;
                $totalFat += $food->fats * $quantity;
                $totalCarbs += $food->carbs * $quantity;
            }
        }
        return response()->json([
            'totalCalories' => $totalCalories,
            'totalProtein' => $totalProtein,
            'totalFat' => $totalFat,
            'totalCarbs' => $totalCarbs,
        ]);
    }
    // Log a new meal with foods and their quantities
    public function store(Request $request)
    {
        $userId = Auth::id();
        try {
            $validatedData = $request->validate([
                'meal_time' => 'required|string|max:255',
                'date'      => 'required|date',
                'foods'     => 'required|array|max:' . self::MAX_FOODS,
                'foods.*.name' => 'string|max:255',
                'foods.*.food_id'   => [$this->visibleFood($userId)],
                'foods.*.quantity'  => 'required|' . self::QUANTITY_RULE,
            ]);
        } catch (ValidationException $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }
        // Resolve every food before writing anything. A name that matched no
        // row used to attach nothing, so the app was told the meal was logged
        // while Today stayed empty. Names shown in the app are name_en/name_fr,
        // not the stored USDA-style name, so all three are tried.
        $foods = [];
        foreach ($validatedData['foods'] as $index => $foodItem) {
            $foodId = $foodItem['food_id'] ?? null;
            if (!$foodId && !empty($foodItem['name'])) {
                $name = $foodItem['name'];
                $foodId = Food::visibleTo($userId)->where('name', $name)->value('id')
                    ?? Food::visibleTo($userId)->where('name_en', $name)->value('id')
                    ?? Food::visibleTo($userId)->where('name_fr', $name)->value('id');
            }
            if (!$foodId) {
                return response()->json([
                    'message' => "Food not found: " . ($foodItem['name'] ?? "item $index"),
                ], 422);
            }
            $foods[] = ['id' => $foodId, 'quantity' => $foodItem['quantity']];
        }
        try {
            $meal = DB::transaction(function () use ($validatedData, $foods) {
                $meal = Meal::create([
                    'user_id'   => Auth::id(),
                    'date'      => $validatedData['date'],
                    'meal_time' => $validatedData['meal_time'],
                ]);
                foreach ($foods as $food) {
                    $meal->foods()->attach($food['id'], ['quantity' => $food['quantity']]);
                }
                return $meal;
            });
        } catch (Exception $e) {
            return $this->serverError($e, 'message', 400);
        }
        $this->checkAchievements(Carbon::parse($validatedData['date'])->toDateString());
        return response()->json([
            'message' => 'Meal logged successfully.',
            'meal'    => $meal->load('foods'),
        ], 201);
    }

    // Display a specific meal for the authenticated user
    public function show($id)
    {
        $meal = Meal::with('foods')
            ->where('user_id', Auth::id())
            ->findOrFail($id);

        return response()->json($meal);
    }

    // Update meal details and food items. The foods sent replace the meal's
    // entries one for one: the same food can be in a meal twice, which the
    // old sync() by food id merged into one entry. The date was ignored.
    public function update(Request $request, $id)
    {
        $userId = Auth::id();
        $meal = Meal::where('user_id', $userId)->findOrFail($id);

        try {
            $validated = $request->validate([
                'meal_time' => 'sometimes|string|max:255',
                'date'      => 'sometimes|date',
                'foods'     => 'sometimes|array|min:1|max:' . self::MAX_FOODS,
                'foods.*.food_id'   => ['required_with:foods', $this->visibleFood($userId)],
                'foods.*.quantity'  => 'required_with:foods|' . self::QUANTITY_RULE,
            ]);
        } catch (ValidationException $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }

        try {
            DB::transaction(function () use ($meal, $validated) {
                $meal->update(array_intersect_key($validated, array_flip(['meal_time', 'date'])));

                if (!empty($validated['foods'])) {
                    $meal->foods()->detach();
                    foreach ($validated['foods'] as $item) {
                        $meal->foods()->attach($item['food_id'], ['quantity' => $item['quantity']]);
                    }
                }
            });
        } catch (Exception $e) {
            return $this->serverError($e, 'message', 400);
        }

        $this->checkAchievements(Carbon::parse($meal->date)->toDateString());

        return response()->json([
            'message' => 'Meal updated successfully.',
            'meal'    => $meal->load('foods'),
        ]);
    }

    // Change the grams of one food entry (a food_meal row), for a meal that
    // holds several foods.
    public function updateFoodEntry(Request $request, $id, $entryId)
    {
        $meal = Meal::where('user_id', Auth::id())->findOrFail($id);

        try {
            $validated = $request->validate(['quantity' => 'required|' . self::QUANTITY_RULE]);
        } catch (ValidationException $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }

        $entry = fn () => DB::table('food_meal')->where('meal_id', $meal->id)->where('id', $entryId);
        if (!$entry()->exists()) {
            return response()->json(['message' => 'Food not found in this meal.'], 404);
        }
        $entry()->update(['quantity' => $validated['quantity'], 'updated_at' => now()]);

        $this->checkAchievements(Carbon::parse($meal->date)->toDateString());

        return response()->json([
            'message' => 'Food updated.',
            'meal'    => $meal->load('foods'),
        ]);
    }

    // Remove one food entry (a food_meal row) from a meal. A meal logged in
    // one go, such as a repeated meal, holds several foods, and deleting the
    // whole meal would take the others with it. A meal left empty is deleted.
    public function destroyFood($id, $entryId)
    {
        $meal = Meal::where('user_id', Auth::id())->findOrFail($id);
        $removed = DB::table('food_meal')
            ->where('meal_id', $meal->id)
            ->where('id', $entryId)
            ->delete();
        if (!$removed) {
            return response()->json(['message' => 'Food not found in this meal.'], 404);
        }
        if (!$meal->foods()->exists()) {
            $meal->delete();
        }

        return response()->json([
            'message' => 'Food removed from meal.'
        ]);
    }

    // Delete a meal
    public function destroy($id)
    {
        $meal = Meal::where('user_id', Auth::id())->findOrFail($id);
        $meal->delete();

        return response()->json([
            'message' => 'Meal deleted successfully.'
        ]);
    }

    /**
     * A food the user may log: a shared one or one they added. Someone
     * else's custom food fails like an unknown id.
     */
    private function visibleFood(int $userId)
    {
        return Rule::exists('foods', 'id')->where(function ($query) use ($userId) {
            $query->whereNull('added_by')->orWhere('added_by', $userId);
        });
    }

    /**
     * Runs after the meal is saved, so a failure here must not fail the
     * request: it used to answer 400 for a meal that was in fact logged, and
     * the user logged it again.
     */
    private function checkAchievements(string $date): void
    {
        try {
            // Resolved through the container: AchievementService takes a
            // NotificationService.
            app(AchievementService::class)->afterMealLogged(Auth::user(), $date);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
