<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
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
        $this->assertSame('argon2id', Hash::info($user->password)['algoName']);
        $batch = $company->inventoryBatches()->create(['product_id' => $company->products()->create(['name' => '製品A'])->id]);
        $target = route('inventory.show', $batch);

        $this->get($target)->assertRedirect(route('login'));
        $this->getJson(route('inventory.state', $batch))->assertUnauthorized();
        $this->postJson(route('inventory.create'), [])->assertUnauthorized();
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

    public function test_all_inventory_routes_are_scoped_to_the_company(): void
    {
        Bus::fake();
        Storage::fake('local');
        $company = Company::create(['code' => 'first', 'name' => '自社']);
        $otherCompany = Company::create(['code' => 'second', 'name' => '別会社']);
        $batch = $company->inventoryBatches()->create(['product_id' => $company->products()->create(['name' => '製品A'])->id]);
        $otherBatch = $otherCompany->inventoryBatches()->create(['product_id' => $otherCompany->products()->create(['name' => '製品A'])->id]);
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
            ->assertSee(route('inventory.show', $batch))->assertDontSee(route('inventory.show', $otherBatch));
        $this->get(route('inventory.image', [$batch, $ownPhoto]))->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
        $newProduct = $company->products()->create(['name' => '製品B']);
        $this->post(route('inventory.create'), [
            'product_id' => $newProduct->id,
            'company_id' => $otherCompany->id,
        ])->assertRedirect();
        $this->assertDatabaseHas('inventory_batches', ['product_id' => $newProduct->id, 'company_id' => $company->id]);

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
