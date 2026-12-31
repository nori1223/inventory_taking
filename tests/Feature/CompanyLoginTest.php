<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CompanyLoginTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('passwords')]
    public function test_company_user_can_log_in_and_log_out(string $password): void
    {
        $this->artisan('inventory:company-add', ['code' => 'TEST', 'name' => 'テスト会社'])->assertSuccessful();
        $this->artisan('inventory:user-add', ['company' => 'test', 'login_id' => 'Test-User', 'name' => '担当者'])
            ->expectsQuestion('パスワード', $password)
            ->expectsQuestion('パスワード（確認）', $password)
            ->assertSuccessful();

        $company = Company::where('code', 'test')->sole();
        $user = $company->users()->sole();
        $this->assertSame('test-user', $user->login_id);
        $this->assertNull($user->email);
        $this->assertSame('argon2id', Hash::info($user->password)['algoName']);
        $batch = $company->inventoryBatches()->create(['name' => '最初の入荷']);
        $target = route('inventory.show', $batch);

        $this->get($target)->assertRedirect(route('login'));
        $this->getJson(route('inventory.state', $batch))->assertUnauthorized();
        $this->postJson(route('inventory.create'), ['name' => '未認証の入荷'])->assertUnauthorized();
        $this->deleteJson(route('inventory.destroy', $batch))->assertUnauthorized();
        $this->get(route('login'))->assertOk()->assertSee('ログインID')->assertDontSee('メールアドレス');

        $this->from(route('login'))->post(route('login'), [
            'login_id' => $user->login_id,
            'password' => 'incorrect',
        ])->assertRedirect(route('login'))->assertSessionHasErrors('login_id');
        $this->assertGuest();

        $this->post(route('login'), ['login_id' => strtoupper($user->login_id), 'password' => $password])
            ->assertRedirect($target);
        $this->assertAuthenticatedAs($user);
        $this->get($target)->assertOk()->assertSee('テスト会社')->assertSee('ログアウト');

        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->get($target)->assertRedirect(route('login'));
    }

    public static function passwords(): array
    {
        return [
            'one character' => ['あ'],
            'more than 72 bytes' => [' '.str_repeat('あ', 30).' '],
        ];
    }

    public function test_user_without_a_company_cannot_access_inventory(): void
    {
        $user = User::factory()->create();

        $this->from(route('login'))->post(route('login'), [
            'login_id' => $user->login_id,
            'password' => 'password',
        ])->assertRedirect(route('login'))->assertSessionHasErrors('login_id');
        $this->assertGuest();

        $this->actingAs($user)->get(route('inventory.index'))->assertForbidden();
    }

    public function test_existing_user_can_log_in_after_login_id_migration(): void
    {
        $migration = require database_path('migrations/2026_12_10_000001_add_login_id_to_users.php');
        $migration->down();

        $company = Company::create(['code' => 'legacy', 'name' => '既存の会社']);
        $email = 'existing@example.com';
        $password = str_repeat('a', 72);
        $bcryptHash = Hash::driver('bcrypt')->make($password);
        $userId = DB::table('users')->insertGetId([
            'name' => '既存ユーザー',
            'email' => $email,
            'password' => $bcryptHash,
            'company_id' => $company->id,
        ]);

        $migration->up();

        $user = User::findOrFail($userId);
        $this->assertSame($email, $user->email);
        $this->assertSame('user-'.$userId, $user->login_id);

        $this->from(route('login'))->post(route('login'), ['email' => $email, 'password' => $password])
            ->assertRedirect(route('login'))->assertSessionHasErrors('login_id');
        $this->assertGuest();

        $this->from(route('login'))->post(route('login'), ['login_id' => $user->login_id, 'password' => $password.'x'])
            ->assertRedirect(route('login'))->assertSessionHasErrors('login_id');
        $this->assertGuest();

        $this->post(route('login'), ['login_id' => $user->login_id, 'password' => $password])
            ->assertRedirect(route('inventory.index'));
        $this->assertAuthenticatedAs($user);
        $this->assertSame($bcryptHash, $user->refresh()->password);
    }

    public function test_all_inventory_routes_are_scoped_to_the_company(): void
    {
        Bus::fake();
        Storage::fake('local');
        $company = Company::create(['code' => 'first', 'name' => '自社']);
        $otherCompany = Company::create(['code' => 'second', 'name' => '別会社']);
        $batch = $company->inventoryBatches()->create(['name' => '自社の入荷']);
        $otherBatch = $otherCompany->inventoryBatches()->create(['name' => '別会社の入荷']);
        $ownPhoto = $batch->photos()->create([
            'capture_id' => (string) Str::uuid(),
            'path' => 'own-label.png',
        ]);
        $photo = $otherBatch->photos()->create([
            'capture_id' => (string) Str::uuid(),
            'path' => 'label.png',
            'status' => 'review',
        ]);
        Storage::disk('local')->put($ownPhoto->path, 'own photo');
        Storage::disk('local')->put($photo->path, 'other photo');

        $this->actingAs(User::factory()->for($company)->create());
        $this->get(route('inventory.inbound'))->assertOk()
            ->assertSee('自社の入荷')->assertDontSee('別会社の入荷');
        $this->get(route('inventory.image', [$batch, $ownPhoto]))->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->post(route('inventory.create'), [
            'name' => '新規入荷',
            'product_id' => $company->products()->create(['name' => '製品A'])->id,
            'company_id' => $otherCompany->id,
        ])->assertRedirect();
        $this->assertDatabaseHas('inventory_batches', ['name' => '新規入荷', 'company_id' => $company->id]);

        foreach (['show', 'capture', 'state', 'summary'] as $action) {
            $this->get(route('inventory.'.$action, $otherBatch))->assertNotFound();
        }
        $this->postJson(route('inventory.upload', $otherBatch))->assertNotFound();
        $this->postJson(route('inventory.complete', $otherBatch))->assertNotFound();
        $this->deleteJson(route('inventory.destroy', $otherBatch))->assertNotFound();
        $this->assertModelExists($otherBatch);
        Storage::disk('local')->assertExists($photo->path);

        foreach ([$otherBatch, $batch] as $requestedBatch) {
            $params = [$requestedBatch, $photo];
            $this->get(route('inventory.image', $params))->assertNotFound();
            $this->patchJson(route('inventory.register', $params), ['serial' => 'SN-001'])->assertNotFound();
            $this->postJson(route('inventory.retry', $params))->assertNotFound();
            $this->deleteJson(route('inventory.remove', $params))->assertNotFound();
        }

        $this->assertSame('review', $photo->refresh()->status);
        Bus::assertNothingDispatched();
    }
}
