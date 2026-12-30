<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PasswordChangeTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_unauthenticated_user_cannot_change_a_password(): void
    {
        $this->get(route('password.edit'))->assertRedirect(route('login'));
        $this->patchJson(route('password.update'))->assertUnauthorized();
    }

    public function test_password_change_rejects_an_incorrect_current_password_and_invalid_confirmation(): void
    {
        $company = Company::create(['code' => 'test', 'name' => 'テスト会社']);
        $user = User::factory()->for($company)->create();
        $passwordHash = $user->password;
        $valid = ['current_password' => 'password', 'password' => 'new-password', 'password_confirmation' => 'new-password'];

        $this->actingAs($user)->get(route('password.edit'))->assertOk()->assertSee('現在のパスワード');
        $this->from(route('password.edit'))->patch(route('password.update'), [...$valid, 'current_password' => 'wrong-password'])
            ->assertRedirect(route('password.edit'))->assertSessionHasErrors('current_password')
            ->assertSessionMissing('_old_input.current_password')
            ->assertSessionMissing('_old_input.password')
            ->assertSessionMissing('_old_input.password_confirmation');
        $this->patchJson(route('password.update'), [...$valid, 'password_confirmation' => 'other-password'])
            ->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertSame($passwordHash, $user->refresh()->password);
    }

    public function test_password_change_preserves_the_current_login_and_revokes_other_sessions_of_that_user(): void
    {
        config(['session.driver' => 'database']);
        $company = Company::create(['code' => 'test', 'name' => 'テスト会社']);
        $user = User::factory()->for($company)->create();
        DB::table('users')->where('id', $user->id)->update(['password' => Hash::driver('bcrypt')->make('password')]);
        $otherUser = User::factory()->for($company)->create();
        $loginKey = Auth::guard()->getName();
        $newPassword = str_repeat('あ', 30);

        $this->post(route('login'), ['login_id' => $user->login_id, 'password' => 'password'])
            ->assertRedirect(route('inventory.index'));
        $this->get(route('inventory.index'))->assertOk()->assertSee('パスワード変更');
        $originalSession = session()->getId();
        DB::table('sessions')->insert([
            ['id' => 'another-device', 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->timestamp],
            ['id' => 'another-user', 'user_id' => $otherUser->id, 'payload' => '', 'last_activity' => now()->timestamp],
        ]);

        $this->patch(route('password.update'), [
            'current_password' => 'password',
            'password' => $newPassword,
            'password_confirmation' => $newPassword,
            'user_id' => $otherUser->id,
        ])->assertRedirect(route('password.edit'))->assertSessionHas($loginKey, $user->id);
        $this->assertNotSame($originalSession, session()->getId());
        $this->assertDatabaseMissing('sessions', ['id' => $originalSession]);
        $this->assertDatabaseMissing('sessions', ['id' => 'another-device']);
        $this->assertDatabaseHas('sessions', ['id' => 'another-user', 'user_id' => $otherUser->id]);
        $this->assertDatabaseHas('sessions', ['id' => session()->getId(), 'user_id' => $user->id]);
        $this->assertTrue(Hash::check($newPassword, $user->refresh()->password));
        $this->assertSame('argon2id', Hash::info($user->password)['algoName']);
        $this->assertTrue(Hash::check('password', $otherUser->refresh()->password));
        $this->get(route('password.edit'))->assertOk()->assertSee('パスワードを変更しました。');

        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->post(route('login'), ['login_id' => $user->login_id, 'password' => 'password'])->assertSessionHasErrors('login_id');
        $this->assertGuest();
        $this->post(route('login'), ['login_id' => $user->login_id, 'password' => $newPassword.'x'])->assertSessionHasErrors('login_id');
        $this->assertGuest();
        $this->post(route('login'), ['login_id' => $user->login_id, 'password' => $newPassword])->assertRedirect(route('inventory.index'));
        $this->assertAuthenticatedAs($user);

        $this->patch(route('password.update'), [
            'current_password' => $newPassword,
            'password' => 'a',
            'password_confirmation' => 'a',
        ])->assertRedirect(route('password.edit'))->assertSessionHas($loginKey, $user->id);
        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->post(route('login'), ['login_id' => $user->login_id, 'password' => 'a'])->assertRedirect(route('inventory.index'));
        $this->assertAuthenticatedAs($user);
    }
}
