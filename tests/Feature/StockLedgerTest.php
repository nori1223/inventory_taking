<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\InventoryBatch;
use App\Models\InventoryPhoto;
use App\Models\User;
use App\Jobs\RecognizeInventoryPhoto;
use App\Services\SerialRecognition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class StockLedgerTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['name' => '自社', 'code' => 'own']);
        $this->productId = $this->company->products()->create(['name' => '製品A'])->id;
        $this->actingAs(User::factory()->for($this->company)->create());
    }

    private function start(string $type, ?int $productId = null): InventoryBatch
    {
        $input = ['type' => $type, 'product_id' => $productId ?? $this->productId];
        if ($type === 'stocktake') {
            $input['stocktake_name'] = '作業stocktake';
        } elseif ($type === 'outbound') {
            $input['destination'] = '作業outbound';
        }
        $this->post(route('inventory.create'), $input)->assertRedirect();
        return $this->company->inventoryBatches()->latest('id')->firstOrFail();
    }

    private function scan(InventoryBatch $batch, string $serial): InventoryPhoto
    {
        $photo = $batch->photos()->create(['capture_id' => Str::uuid(), 'path' => 'label.png', 'status' => 'review']);
        $this->patchJson(route('inventory.register', [$batch, $photo]), ['serial' => $serial])->assertNoContent();
        return $photo->refresh();
    }

    private function finish(InventoryBatch $batch): void
    {
        $state = $this->getJson(route('inventory.state', $batch))->assertJsonPath('can_complete', true);
        $this->post(route('inventory.complete', $batch), ['revision' => $state->json('revision')])
            ->assertRedirect(route('inventory.show', $batch));
    }

    public function test_single_receipt_is_immediate_and_bulk_receipt_only_adds_remaining_units(): void
    {
        $batch = $this->start('inbound');
        $first = $this->scan($batch, 'A-1');
        $second = $batch->photos()->create(['capture_id' => Str::uuid(), 'path' => 'label.png']);
        $url = route('inventory.receive', [$batch, $first]);
        $this->postJson($url, ['serial' => 'OLD'])->assertConflict();
        $this->postJson($url, ['serial' => 'A-1'])->assertNoContent();
        $this->postJson($url, ['serial' => 'A-1'])->assertNoContent();
        $this->assertSame(['A-1'], $this->company->units()->pluck('serial')->all());
        $this->getJson(route('inventory.state', $batch))->assertJson([
            'received' => 1, 'pending' => 1, 'completed' => false, 'can_complete' => false,
            'photos' => [['received' => true, 'receive' => null]],
        ]);
        $this->get(route('inventory.inbound'))->assertSee('入荷済み 1 / 2台');
        $this->patchJson(route('inventory.register', [$batch, $first]), ['serial' => 'A-3'])->assertConflict();
        $this->deleteJson(route('inventory.remove', [$batch, $first]))->assertConflict();
        $this->deleteJson(route('inventory.destroy', $batch))->assertConflict();

        $second->update(['status' => 'review', 'candidate' => 'A-2']);
        $this->finish($batch);
        $this->assertSame(['A-1', 'A-2'], $this->company->units()->orderBy('id')->pluck('serial')->all());
        $this->assertNotNull($batch->refresh()->completed_at);
    }

    public function test_receiving_the_last_candidate_completes_the_batch_and_rejects_duplicate_stock(): void
    {
        $batch = $this->start('inbound');
        $first = $this->scan($batch, 'A-1');
        $last = $batch->photos()->create([
            'capture_id' => Str::uuid(), 'path' => 'label.png', 'status' => 'review', 'candidate' => 'A-2',
        ]);
        $this->postJson(route('inventory.receive', [$batch, $first]), ['serial' => 'A-1'])->assertNoContent();
        $this->postJson(route('inventory.receive', [$batch, $last]), ['serial' => 'A-2'])->assertNoContent();
        $this->getJson(route('inventory.state', $batch))->assertJson(['completed' => true, 'received' => 2]);
        $this->assertSame('A-2', $last->refresh()->serial);

        $other = $this->start('inbound');
        $duplicate = $other->photos()->create([
            'capture_id' => Str::uuid(), 'path' => 'label.png', 'status' => 'review', 'candidate' => 'A-1',
        ]);
        $this->postJson(route('inventory.receive', [$other, $duplicate]), ['serial' => 'A-1'])->assertUnprocessable();
        $this->assertSame('review', $duplicate->refresh()->status);
        $this->assertSame(2, $this->company->units()->count());
    }

    public function test_product_master_is_company_scoped_and_required_for_new_work(): void
    {
        $other = Company::create(['name' => '他社', 'code' => 'other'])->products()->create(['name' => '他社製品']);
        $this->post(route('inventory.products.store'), ['name' => '製品A', 'model_number' => 'AX-1'])->assertRedirect();
        $product = $this->company->products()->where('model_number', 'AX-1')->sole();
        $this->postJson(route('inventory.products.store'), ['name' => '製品A', 'model_number' => 'AX-1'])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->patch(route('inventory.products.update', $product), ['name' => '製品B', 'model_number' => 'BX-1'])->assertRedirect();
        $this->patch(route('inventory.products.update', $other), ['name' => '他社の変更'])->assertNotFound();
        $this->get(route('inventory.products'))->assertOk()->assertSee('製品B（BX-1）')->assertDontSee('他社製品');
        foreach (['inbound', 'stocktake', 'outbound'] as $type) {
            $this->postJson(route('inventory.create'), ['type' => $type])
                ->assertUnprocessable()->assertJsonValidationErrors('product_id');
            $this->postJson(route('inventory.create'), ['type' => $type, 'product_id' => $other->id])
                ->assertUnprocessable()->assertJsonValidationErrors('product_id');
        }
    }

    public function test_product_deletion_is_company_scoped_and_works_without_records(): void
    {
        $other = Company::create(['name' => '他社', 'code' => 'other'])->products()->create(['name' => '他社製品']);
        $this->delete(route('inventory.products.destroy', $other))->assertNotFound();
        $this->assertDatabaseHas('products', ['id' => $other->id]);

        $url = route('inventory.products.destroy', $this->productId);
        $this->get(route('inventory.products'))->assertSee('削除する')->assertSee('「製品A」を削除しますか？');
        $this->delete($url)->assertRedirect()->assertSessionHas('success');
        $this->assertDatabaseMissing('products', ['id' => $this->productId]);
    }

    public function test_product_deletion_removes_all_related_records_and_photos_only_for_that_product(): void
    {
        $disk = Storage::fake('local');
        $inbound = $this->start('inbound');
        $this->scan($inbound, 'A-1');
        $this->scan($inbound, 'A-2');
        $this->finish($inbound);
        $outbound = $this->start('outbound');
        $this->scan($outbound, 'A-1');
        $this->finish($outbound);
        $stocktake = $this->start('stocktake');
        $this->scan($stocktake, 'A-2');
        $this->assertDatabaseHas('stocktake_targets', ['inventory_batch_id' => $stocktake->id]);

        $other = $this->company->products()->create(['name' => '製品B']);
        $otherBatch = $this->start('inbound', $other->id);
        $otherPhoto = $this->scan($otherBatch, 'A-2');
        $this->finish($otherBatch);
        foreach (InventoryPhoto::all() as $photo) {
            $path = "inventory/{$photo->inventory_batch_id}/{$photo->id}.png";
            $photo->update(['path' => $path]);
            $disk->put($path, 'photo');
        }
        $paths = $disk->allFiles('inventory');
        $otherPath = $otherPhoto->refresh()->path;

        $this->get(route('inventory.products'))->assertSee('「製品A」を削除しますか？')
            ->assertSee('作業中を含む')->assertSee('在庫台帳、写真')->assertSee('削除後は元に戻せません。');
        $this->delete(route('inventory.products.destroy', $this->productId))->assertRedirect()->assertSessionHas('success');

        $this->assertDatabaseMissing('products', ['id' => $this->productId]);
        $this->assertDatabaseMissing('inventory_batches', ['product_id' => $this->productId]);
        $this->assertDatabaseMissing('inventory_units', ['product_id' => $this->productId]);
        $this->assertDatabaseCount('stocktake_targets', 0);
        $this->assertDatabaseCount('inventory_photos', 1);
        $this->assertDatabaseHas('inventory_units', ['product_id' => $other->id]);
        $disk->assertExists($otherPath);
        $disk->assertMissing(array_diff($paths, [$otherPath]));
        foreach (['products', 'index', 'inbound', 'outbound', 'ledger'] as $page) {
            $this->get(route('inventory.'.$page))->assertOk()->assertDontSee('製品A');
        }
    }

    public function test_identical_serials_are_isolated_by_product_across_all_operations(): void
    {
        $other = $this->company->products()->create(['name' => '製品B']);
        $first = $this->start('inbound');
        $this->scan($first, 'SAME-1');
        $this->scan($first, 'ONLY-A');
        $this->finish($first);
        $second = $this->start('inbound', $other->id);
        $this->scan($second, 'SAME-1');
        $this->finish($second);
        $this->get(route('inventory.products'))->assertSee('在庫 2台')->assertSee('在庫 1台');
        $this->get(route('inventory.ledger', ['product_id' => $other->id]))->assertOk()
            ->assertSee('1件')->assertSee('SAME-1')->assertDontSee('ONLY-A');
        $countA = $this->start('stocktake');
        $this->get(route('inventory.outbound'))->assertOk()
            ->assertSee('製品A（棚卸し中）')->assertSee('出庫を開始');
        $this->get(route('inventory.ledger'))->assertOk()
            ->assertSee('class="button" href="'.route('inventory.outbound').'"', false);
        $stocktake = $this->start('stocktake', $other->id);
        $this->get(route('inventory.index'))->assertOk()
            ->assertSee(route('inventory.show', $countA))->assertSee(route('inventory.show', $stocktake));
        $this->scan($stocktake, 'SAME-1');
        $this->getJson(route('inventory.state', $stocktake))->assertJson(['targets' => 1, 'matched' => 1]);
        $this->finish($stocktake);
        $out = $this->start('outbound', $other->id);
        $photo = $this->scan($out, 'SAME-1');
        $this->patchJson(route('inventory.register', [$out, $photo]), ['serial' => 'ONLY-A'])->assertUnprocessable();
        $this->finish($out);
        $this->getJson(route('inventory.state', $countA))->assertJson(['targets' => 2, 'completed' => false]);
        $this->assertSame(2, $this->company->units()->whereNull('shipped_at')->count());
        $this->assertSame(0, $other->units()->whereNull('shipped_at')->count());
        $unit = $this->company->units()->where('product_id', $this->productId)->where('serial', 'SAME-1')->sole();
        $this->get(route('inventory.unit', $unit))->assertOk()
            ->assertSee(route('inventory.show', $countA))
            ->assertDontSee(route('inventory.show', $stocktake))
            ->assertDontSee(route('inventory.show', $out));
        $this->get(route('inventory.inbound', ['product_id' => $other->id]))->assertOk()
            ->assertSee(route('inventory.show', $second))->assertDontSee(route('inventory.show', $first));
    }

    public function test_snapshot_and_manual_adjustments_preserve_the_stocktake_result(): void
    {
        $inbound = $this->start('inbound');
        $this->scan($inbound, '0001');
        $this->scan($inbound, '0002');
        $this->finish($inbound);
        $outbound = $this->start('outbound');
        $this->scan($outbound, '0001');

        $stocktake = $this->start('stocktake');
        $this->postJson(route('inventory.create'), ['stocktake_name' => '重複', 'type' => 'stocktake', 'product_id' => $this->productId])->assertUnprocessable();
        $this->postJson(route('inventory.create'), ['destination' => '出庫先', 'type' => 'outbound', 'product_id' => $this->productId])->assertUnprocessable();
        $this->postJson(route('inventory.complete', $outbound))->assertUnprocessable();
        $this->getJson(route('inventory.state', $outbound))->assertJson(['blocked' => true, 'can_complete' => false]);

        $new = $this->start('inbound');
        $this->scan($new, '0003');
        $this->finish($new);
        $this->scan($stocktake, '0001');
        $extra = $this->scan($stocktake, '0004');
        $this->get(route('inventory.index'))->assertOk()->assertSee('作業を再開')->assertSee('1 / 2台');
        $this->getJson(route('inventory.state', $stocktake))->assertJson([
            'targets' => 2, 'matched' => 1, 'missing' => 1, 'extra' => 1,
        ]);
        $this->get(route('inventory.differences', $stocktake))->assertOk()->assertSee('0002')->assertDontSee('0003');
        $this->get(route('inventory.differences', ['batch' => $stocktake, 'view' => 'extra']))->assertOk()->assertSee('0004');
        $this->finish($stocktake);
        $this->assertSame(3, $this->company->units()->count());
        $this->get(route('inventory.show', $stocktake))->assertOk()->assertDontSee('棚卸しを削除');
        $this->deleteJson(route('inventory.destroy', $stocktake))->assertConflict();
        $this->deleteJson(route('inventory.remove', [$stocktake, $extra]))->assertConflict();

        $missing = $this->company->units()->where('serial', '0002')->sole();
        $other = $this->company->products()->create(['name' => '製品B']);
        $this->start('stocktake', $other->id);
        $next = $this->start('stocktake');
        $this->get(route('inventory.differences', $stocktake))->assertOk()->assertDontSee('在庫から除外</button>', false);
        $this->postJson(route('inventory.adjust', $stocktake), ['difference' => 'missing', 'id' => $missing->id])
            ->assertUnprocessable()->assertJsonValidationErrors('adjust');
        $this->finish($next);
        $this->get(route('inventory.differences', $stocktake))->assertOk()->assertSee('在庫から除外</button>', false);
        $this->post(route('inventory.adjust', $stocktake), ['difference' => 'missing', 'id' => $missing->id])->assertRedirect();
        $this->post(route('inventory.adjust', $stocktake), ['difference' => 'extra', 'id' => $extra->id])->assertRedirect();
        $this->postJson(route('inventory.adjust', $stocktake), ['difference' => 'extra', 'id' => $extra->id])->assertUnprocessable();
        $this->getJson(route('inventory.state', $stocktake))->assertJson(['missing' => 1, 'extra' => 1]);
        $this->get(route('inventory.ledger'))->assertOk()->assertSee('0004')->assertDontSee('0002');
        $this->finish($outbound);
        $this->get(route('inventory.ledger', ['status' => 'shipped']))->assertOk()->assertSee('0001')->assertSee('0002');
        $this->get(route('inventory.unit', $missing))->assertOk()->assertSee('棚卸しで在庫から除外');
    }

    public function test_stocktake_matches_readings_and_rechecks_duplicates_after_correction_and_deletion(): void
    {
        $inbound = $this->start('inbound');
        $this->scan($inbound, 'A-1');
        $this->finish($inbound);
        $batch = $this->start('stocktake');
        $this->mock(SerialRecognition::class)->shouldReceive('analyze')->twice()->andReturn([
            'result' => ['serial' => 'A-1', 'status' => 'uncertain'],
            'model' => 'test-model',
            'duration_ms' => 100,
        ]);
        foreach (['one.png', 'two.png'] as $filename) {
            $photo = $batch->photos()->create(['capture_id' => Str::uuid(), 'path' => $filename]);
            (new RecognizeInventoryPhoto($batch->id, $photo->id))->handle(app(SerialRecognition::class));
        }
        $this->get(route('inventory.show', $batch))->assertSee('棚卸し結果')->assertDontSee('撮影した現物')->assertDontSee('照合する');
        $state = route('inventory.state', $batch);
        $this->getJson($state)->assertJson(['matched' => 1, 'review' => 1, 'can_complete' => false]);
        $first = $batch->photos()->where('status', 'registered')->sole();
        $this->patchJson(route('inventory.register', [$batch, $first]), ['serial' => 'B-1'])->assertNoContent();
        $this->getJson($state)->assertJson(['matched' => 1, 'extra' => 1, 'review' => 0, 'can_complete' => true]);
        $this->deleteJson(route('inventory.remove', [$batch, $photo]))->assertNoContent();
        $this->getJson($state)->assertJson(['matched' => 0, 'missing' => 1, 'extra' => 1]);
    }

    public function test_stocktake_applies_only_selected_differences_and_rejects_stale_confirmation(): void
    {
        $inbound = $this->start('inbound');
        $this->scan($inbound, 'A-1');
        $this->scan($inbound, 'A-2');
        $this->finish($inbound);
        $batch = $this->start('stocktake');
        $extra = $this->scan($batch, 'B-1');
        $state = $this->getJson(route('inventory.state', $batch))->json();
        $this->assertSame(['A-1', 'A-2'], array_column($state['missing_items'], 'serial'));
        $url = route('inventory.decision', $batch);
        $this->patchJson($url, ['difference' => 'missing', 'id' => $state['missing_items'][0]['id'], 'serial' => 'A-1', 'apply' => true])->assertNoContent();
        $this->patchJson($url, ['difference' => 'extra', 'id' => $extra->id, 'serial' => 'B-1', 'apply' => true])->assertNoContent();
        $this->postJson(route('inventory.complete', $batch), ['revision' => $state['revision']])->assertUnprocessable();
        $this->assertSame(['A-1', 'A-2'], $this->company->units()->whereNull('shipped_at')->orderBy('serial')->pluck('serial')->all());
        $this->finish($batch);
        $this->assertSame(['A-2', 'B-1'], $this->company->units()->whereNull('shipped_at')->orderBy('serial')->pluck('serial')->all());
        $this->getJson(route('inventory.state', $batch))->assertJsonPath('missing_items.0.adjusted', true)
            ->assertJsonPath('missing_items.1.adjusted', false)->assertJsonPath('photos.0.adjusted', true);
    }

    public function test_correcting_a_number_clears_both_decisions_even_if_the_difference_returns(): void
    {
        $inbound = $this->start('inbound');
        $this->scan($inbound, 'A-1');
        $this->finish($inbound);
        $batch = $this->start('stocktake');
        $photo = $this->scan($batch, 'B-1');
        $unit = $this->company->units()->sole();
        $url = route('inventory.decision', $batch);
        $this->patchJson($url, ['difference' => 'missing', 'id' => $unit->id, 'serial' => 'A-1', 'apply' => true])->assertNoContent();
        $this->patchJson($url, ['difference' => 'extra', 'id' => $photo->id, 'serial' => 'B-1', 'apply' => true])->assertNoContent();
        $register = route('inventory.register', [$batch, $photo]);
        $this->patchJson($register, ['serial' => 'A-1'])->assertNoContent();
        $this->patchJson($register, ['serial' => 'B-1'])->assertNoContent();
        $this->getJson(route('inventory.state', $batch))->assertJsonPath('missing_items.0.apply', false)
            ->assertJsonPath('photos.0.apply', false);
    }

    public function test_confirmation_is_atomic_and_repeated_receipts_keep_the_history(): void
    {
        $first = $this->start('inbound');
        $this->scan($first, 'SN-1');
        $this->scan($first, 'SN-2');
        $this->finish($first);
        $this->post(route('inventory.complete', $first))->assertRedirect();
        $this->assertSame(2, $this->company->units()->count());

        $out = $this->start('outbound');
        $this->scan($out, 'SN-1');
        $this->scan($out, 'SN-2');
        $other = $this->start('outbound');
        $this->scan($other, 'SN-2');
        $this->finish($other);
        $this->postJson(route('inventory.complete', $out))->assertUnprocessable();
        $this->assertNull($this->company->units()->where('serial', 'SN-1')->sole()->shipped_at);

        $next = $this->start('inbound');
        $this->scan($next, 'SN-2');
        $this->postJson(route('inventory.complete', $next), ['revision' => str_repeat('0', 64)])->assertUnprocessable();
        $this->finish($next);
        $this->get(route('inventory.ledger', ['serial' => 'SN-2', 'status' => 'all']))->assertOk()->assertSee('2件');
        $this->get(route('inventory.unit', $this->company->units()->latest('id')->first()))->assertOk()->assertSee('作業outbound');
        $this->actingAs(User::factory()->for(Company::create(['name' => '他社', 'code' => 'other']))->create());
        $this->get(route('inventory.unit', $this->company->units()->first()))->assertNotFound();
        $this->get(route('inventory.ledger'))->assertOk()->assertDontSee('SN-1');
    }

    public function test_outbound_matches_readings_without_manual_registration_and_only_ships_on_completion(): void
    {
        $inbound = $this->start('inbound');
        $this->scan($inbound, 'A-1');
        $this->finish($inbound);
        $batch = $this->start('outbound');
        $this->mock(SerialRecognition::class)->shouldReceive('analyze')->times(3)->andReturn(
            ['result' => ['serial' => 'A-1', 'status' => 'uncertain'], 'model' => 'test', 'duration_ms' => 100],
            ['result' => ['serial' => 'A-1', 'status' => 'clear'], 'model' => 'test', 'duration_ms' => 100],
            ['result' => ['serial' => 'B-1', 'status' => 'clear'], 'model' => 'test', 'duration_ms' => 100],
        );
        $photos = [];
        foreach (['first', 'duplicate', 'unknown'] as $name) {
            $photo = $batch->photos()->create(['capture_id' => Str::uuid(), 'path' => $name.'.png']);
            (new RecognizeInventoryPhoto($batch->id, $photo->id))->handle(app(SerialRecognition::class));
            $photos[] = $photo->refresh();
        }
        $this->assertSame('A-1', $photos[0]->serial);
        $this->assertSame('review', $photos[1]->status);
        $this->assertSame('この番号は台帳にありません。', $photos[2]->reason);
        $this->getJson(route('inventory.state', $batch))->assertJson(['registered' => 1, 'review' => 2, 'can_complete' => false]);
        $this->get(route('inventory.show', $batch))->assertSee('出庫候補')->assertDontSee('まとめて登録');
        $this->deleteJson(route('inventory.remove', [$batch, $photos[0]]))->assertNoContent();
        $this->deleteJson(route('inventory.remove', [$batch, $photos[2]]))->assertNoContent();
        $this->assertSame('A-1', $photos[1]->refresh()->serial);
        $this->assertNull($this->company->units()->sole()->shipped_at);
        $this->finish($batch);
        $this->assertNotNull($this->company->units()->sole()->shipped_at);
    }

    public function test_outbound_can_be_completed_with_a_blank_destination(): void
    {
        $inbound = $this->start('inbound');
        $this->scan($inbound, 'A-1');
        $this->finish($inbound);

        $this->post(route('inventory.create'), [
            'type' => 'outbound', 'product_id' => $this->productId, 'destination' => '',
        ])->assertRedirect();
        $outbound = $this->company->inventoryBatches()->where('type', 'outbound')->sole();
        $this->assertNull($outbound->destination);
        $this->get(route('inventory.show', $outbound))->assertOk()->assertSee('出庫先未入力');
        $this->scan($outbound, 'A-1');
        $this->finish($outbound);
        $this->get(route('inventory.outbound'))->assertOk()->assertSee('出庫先未入力');
        $this->get(route('inventory.unit', $this->company->units()->sole()))
            ->assertOk()->assertSee('出庫済み')->assertSee('出庫先未入力');
    }

    public function test_outbound_rejects_unknown_and_shipped_serials_and_inbound_rejects_active_serials(): void
    {
        $in = $this->start('inbound');
        $this->scan($in, 'SN-A');
        $this->scan($in, 'SN-B');
        $this->finish($in);
        $out = $this->start('outbound');
        $this->scan($out, 'SN-A');
        $this->finish($out);

        $next = $this->start('outbound');
        $photo = $next->photos()->create(['capture_id' => Str::uuid(), 'path' => 'label.png', 'status' => 'review']);
        $url = route('inventory.register', [$next, $photo]);
        $this->patchJson($url, ['serial' => 'SN-C'])->assertUnprocessable()->assertJsonFragment(['この番号は台帳にありません。']);
        $this->patchJson($url, ['serial' => 'SN-A'])->assertUnprocessable()->assertJsonFragment(['この番号は出庫済みです。']);
        $this->patchJson($url, ['serial' => 'SN-B'])->assertNoContent();
        $this->patchJson($url, ['serial' => 'SN-C'])->assertUnprocessable();
        $this->assertSame('SN-B', $photo->refresh()->serial);

        $new = $this->start('inbound');
        $duplicate = $new->photos()->create(['capture_id' => Str::uuid(), 'path' => 'label.png', 'status' => 'review']);
        $this->patchJson(route('inventory.register', [$new, $duplicate]), ['serial' => 'SN-B'])
            ->assertUnprocessable()->assertJsonFragment(['この番号はすでに在庫中です。']);
    }
}
