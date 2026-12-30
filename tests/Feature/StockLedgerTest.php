<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\InventoryBatch;
use App\Models\InventoryPhoto;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class StockLedgerTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['name' => '自社', 'code' => 'own']);
        $this->actingAs(User::factory()->for($this->company)->create());
    }

    private function start(string $type): InventoryBatch
    {
        $this->post(route('inventory.create'), ['type' => $type, 'name' => '作業'.$type])->assertRedirect();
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

    public function test_snapshot_and_manual_adjustments_preserve_the_stocktake_result(): void
    {
        $inbound = $this->start('inbound');
        $this->scan($inbound, '0001');
        $this->scan($inbound, '0002');
        $this->finish($inbound);
        $outbound = $this->start('outbound');
        $this->scan($outbound, '0001');

        $stocktake = $this->start('stocktake');
        $this->postJson(route('inventory.create'), ['name' => '重複', 'type' => 'stocktake'])->assertUnprocessable();
        $this->postJson(route('inventory.create'), ['name' => '出庫先', 'type' => 'outbound'])->assertUnprocessable();
        $this->postJson(route('inventory.complete', $outbound))->assertUnprocessable();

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
        $this->post(route('inventory.adjust', $stocktake), ['difference' => 'missing', 'id' => $missing->id])->assertRedirect();
        $this->post(route('inventory.adjust', $stocktake), ['difference' => 'extra', 'id' => $extra->id])->assertRedirect();
        $this->postJson(route('inventory.adjust', $stocktake), ['difference' => 'extra', 'id' => $extra->id])->assertUnprocessable();
        $this->getJson(route('inventory.state', $stocktake))->assertJson(['missing' => 1, 'extra' => 1]);
        $this->get(route('inventory.ledger'))->assertOk()->assertSee('0004')->assertDontSee('0002');
        $this->finish($outbound);
        $this->get(route('inventory.ledger', ['status' => 'shipped']))->assertOk()->assertSee('0001')->assertSee('0002');
        $this->get(route('inventory.unit', $missing))->assertOk()->assertSee('棚卸しで在庫から除外');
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
