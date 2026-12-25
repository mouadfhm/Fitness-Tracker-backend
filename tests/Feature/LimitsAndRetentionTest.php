<?php

namespace Tests\Feature;

use App\Models\NotificationLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * The per-email limits that hold when the attempts come from many IP
 * addresses, and how long the reminder history is kept.
 */
class LimitsAndRetentionTest extends TestCase
{
    use RefreshDatabase;

    public function test_one_account_cannot_be_guessed_at_from_many_addresses(): void
    {
        User::create(['name' => 'Target', 'email' => 'target@example.test', 'password' => Hash::make('right-password')]);

        for ($i = 1; $i <= 10; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.$i"])
                ->postJson('/api/login', ['email' => 'target@example.test', 'password' => "guess-$i"])
                ->assertStatus(422);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
            ->postJson('/api/login', ['email' => 'Target@example.test', 'password' => 'guess-99'])
            ->assertStatus(429);
    }

    public function test_at_most_five_reset_codes_a_day_for_one_email(): void
    {
        Notification::fake();
        User::create(['name' => 'Target', 'email' => 'target@example.test', 'password' => 'x']);

        for ($i = 1; $i <= 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.$i"])
                ->postJson('/api/forgot-password', ['email' => 'target@example.test'])
                ->assertOk();
            $this->travel(2)->minutes();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
            ->postJson('/api/forgot-password', ['email' => 'target@example.test'])
            ->assertStatus(429);

        $this->travel(1)->days();
        $this->postJson('/api/forgot-password', ['email' => 'target@example.test'])->assertOk();
    }

    public function test_reminder_history_older_than_180_days_is_pruned(): void
    {
        $user = User::create(['name' => 'Me', 'email' => 'me@example.test', 'password' => 'x']);
        $log = fn (int $daysAgo) => NotificationLog::create([
            'user_id' => $user->id, 'type' => NotificationLog::TYPE_MEAL_REMINDER, 'title' => 't', 'body' => 'b',
            'status' => 'sent', 'sent_at' => now()->subDays($daysAgo),
        ]);
        $old = $log(NotificationLog::KEEP_DAYS + 1);
        $recent = $log(10);

        $this->artisan('model:prune', ['--model' => NotificationLog::class])->assertSuccessful();

        $this->assertNull(NotificationLog::find($old->id));
        $this->assertNotNull(NotificationLog::find($recent->id));
    }
}
