<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserDevice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * Signing out used to happen only on the phone: the token kept working for
 * 30 days and the device kept getting the account's notifications, also
 * after someone else signed in on it.
 */
class LogoutAndDevicesTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $email): User
    {
        return User::create(['name' => $email, 'email' => $email, 'password' => 'x']);
    }

    public function test_logout_ends_the_session_and_forgets_the_device(): void
    {
        $user = $this->user('me@example.test');
        $token = $user->createToken('phone')->plainTextToken;
        $otherSession = $user->createToken('tablet')->plainTextToken;
        UserDevice::create(['user_id' => $user->id, 'device_token' => 'fcm-phone']);

        $this->withToken($token)->postJson('/api/logout')->assertOk();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/profile')->assertUnauthorized();
        $this->assertSame(0, UserDevice::where('user_id', $user->id)->count());

        // Only this session ends; another device stays signed in.
        $this->app['auth']->forgetGuards();
        $this->withToken($otherSession)->getJson('/api/profile')->assertOk();
        $this->assertSame(1, PersonalAccessToken::count());
    }

    public function test_logout_needs_a_signed_in_user(): void
    {
        $this->postJson('/api/logout')->assertUnauthorized();
    }

    public function test_a_phone_token_belongs_to_whoever_signed_in_last(): void
    {
        $first = $this->user('first@example.test');
        $second = $this->user('second@example.test');
        UserDevice::create(['user_id' => $first->id, 'device_token' => 'shared-phone']);

        $this->actingAs($second)->postJson('/api/save-device-token', ['device_token' => 'shared-phone'])->assertOk();

        $this->assertSame([$second->id], UserDevice::where('device_token', 'shared-phone')->pluck('user_id')->all());
    }

    public function test_a_device_token_must_be_a_string_of_sane_length(): void
    {
        $user = $this->user('me@example.test');

        $this->actingAs($user)->postJson('/api/save-device-token', ['device_token' => ['not', 'a', 'string']])->assertStatus(422);
        $this->actingAs($user)->postJson('/api/save-device-token', ['device_token' => str_repeat('a', 5000)])->assertStatus(422);
    }
}
