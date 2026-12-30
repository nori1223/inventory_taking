<?php

namespace Tests\Feature;

use App\Jobs\RecognizeInventoryPhoto;
use App\Models\Company;
use App\Models\InventoryBatch;
use App\Models\User;
use App\Services\SerialRecognition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use RuntimeException;
use Tests\TestCase;

class InventoryTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create(['code' => 'test', 'name' => 'テスト会社']);
        $user = User::factory()->for($this->company)->create();
        $this->actingAs($user);
    }

    public function test_results_and_capture_have_separate_pages_for_the_same_batch(): void
    {
        $batch = $this->company->inventoryBatches()->create(['name' => '動作確認']);
        $results = route('inventory.show', $batch);
        $capture = route('inventory.capture', $batch);

        $this->get($results)->assertOk()
            ->assertSee('href="'.$capture.'"', false)
            ->assertSee('シリアル番号を撮影')
            ->assertSee('id="results"', false)
            ->assertDontSee('id="camera"', false);

        $this->get($capture)->assertOk()
            ->assertSee('href="'.$results.'"', false)
            ->assertSee('認識結果に戻る')
            ->assertSee('id="camera"', false)
            ->assertSee('data-upload="'.route('inventory.upload', $batch).'"', false)
            ->assertDontSee('id="results"', false);
    }

    public function test_deleting_an_inventory_batch_removes_its_photos_and_serials(): void
    {
        $disk = Storage::fake('local');
        $batch = $this->company->inventoryBatches()->create(['name' => '削除対象の入荷']);
        $otherBatch = $this->company->inventoryBatches()->create(['name' => '別の入荷']);
        $registered = $batch->photos()->create([
            'capture_id' => (string) Str::uuid(),
            'path' => "inventory/{$batch->id}/registered.png",
        ]);
        $registered->register('SN-001');
        $registered->save();
        $pending = $batch->photos()->create([
            'capture_id' => (string) Str::uuid(),
            'path' => "inventory/{$batch->id}/pending.png",
        ]);
        $otherPhoto = $otherBatch->photos()->create([
            'capture_id' => (string) Str::uuid(),
            'path' => "inventory/{$otherBatch->id}/other.png",
        ]);
        foreach ([$registered, $pending, $otherPhoto] as $photo) {
            $disk->put($photo->path, 'photo');
        }

        $this->get(route('inventory.show', $batch))->assertOk()
            ->assertSee('入荷を削除')
            ->assertSee('action="'.route('inventory.destroy', $batch).'"', false)
            ->assertSee('name="_method" value="DELETE"', false);
        $this->post(route('inventory.destroy', $batch), ['_method' => 'DELETE'])
            ->assertRedirect(route('inventory.index'));
        $this->getJson(route('inventory.state', $batch))->assertNotFound();
        $this->get(route('inventory.index'))->assertOk()
            ->assertSee('入荷情報を削除しました。')
            ->assertSee($otherBatch->name)->assertDontSee($batch->name);
        $this->get(route('inventory.index'))->assertOk()->assertDontSee('入荷情報を削除しました。');
        $this->get(route('inventory.show', $batch))->assertNotFound();
        $this->assertModelMissing($batch);
        $this->assertModelMissing($registered);
        $this->assertModelMissing($pending);
        $disk->assertMissing([$registered->path, $pending->path]);
        $this->assertModelExists($otherPhoto);
        $disk->assertExists($otherPhoto->path);

        $recognition = $this->mock(SerialRecognition::class);
        $recognition->shouldNotReceive('analyze');
        (new RecognizeInventoryPhoto($batch->id, $pending->id))->handle($recognition);
    }

    public function test_recognition_can_finish_when_its_photo_is_deleted_during_processing(): void
    {
        $disk = Storage::fake('local');
        $batch = $this->company->inventoryBatches()->create(['name' => '認識中の入荷']);
        $photo = $batch->photos()->create([
            'capture_id' => (string) Str::uuid(),
            'path' => "inventory/{$batch->id}/pending.png",
        ]);
        $disk->put($photo->path, 'photo');

        $recognition = $this->mock(SerialRecognition::class);
        $recognition->shouldReceive('analyze')->once()->andReturnUsing(function () use ($batch) {
            $this->delete(route('inventory.destroy', $batch));

            throw new RuntimeException('写真ファイルが見つかりません。');
        });

        (new RecognizeInventoryPhoto($batch->id, $photo->id))->handle($recognition);
        $this->assertModelMissing($photo);
        $disk->assertMissing($photo->path);
    }

    public function test_new_inventory_timestamps_are_saved_in_japan_time(): void
    {
        $this->travelTo(Carbon::parse('2026-12-02 00:10:00', 'UTC'), function (): void {
            $batch = $this->company->inventoryBatches()->create(['name' => '新しい入荷']);
            $photo = $batch->photos()->create(['capture_id' => (string) Str::uuid(), 'path' => 'label.png']);

            foreach ([$batch, $photo] as $record) {
                $record->refresh();
                $this->assertSame('2026-12-02 09:10:00', $record->getRawOriginal('created_at'));
                $this->assertSame('2026-12-02 09:10:00', $record->getRawOriginal('updated_at'));
            }
        });

        $this->get(route('inventory.index'))->assertOk()->assertSee('2026/12/02 09:10');
    }

    public function test_capture_shows_batch_counts_and_can_refresh_them_after_recognition(): void
    {
        $batch = $this->company->inventoryBatches()->create(['name' => '動作確認']);
        $otherBatch = $this->company->inventoryBatches()->create(['name' => '別の入荷']);
        $otherBatch->photos()->create(['capture_id' => (string) Str::uuid(), 'path' => 'other.png']);
        $pending = $batch->photos()->create(['capture_id' => (string) Str::uuid(), 'path' => 'pending.png']);
        $batch->photos()->create(['capture_id' => (string) Str::uuid(), 'path' => 'review.png', 'status' => 'review']);
        $registered = $batch->photos()->create(['capture_id' => (string) Str::uuid(), 'path' => 'registered.png']);
        $registered->register('SN-001');
        $registered->save();

        $url = route('inventory.summary', $batch);
        $this->get(route('inventory.capture', $batch))->assertOk()
            ->assertSee('data-summary="'.$url.'"', false)
            ->assertSee('data-count="saved">3<', false)
            ->assertSee('data-count="pending">1<', false)
            ->assertSee('data-count="review">1<', false)
            ->assertSee('data-count="registered">1<', false);

        $pending->update(['status' => 'review']);
        $this->getJson($url)->assertOk()
            ->assertExactJson(['saved' => 3, 'pending' => 0, 'review' => 2, 'registered' => 1]);
    }

    public function test_review_message_is_hidden_for_existing_and_new_clear_results(): void
    {
        config(['inventory.auto_register' => false]);
        $batch = $this->company->inventoryBatches()->create(['name' => '動作確認']);
        $existing = $batch->photos()->create([
            'capture_id' => (string) Str::uuid(),
            'path' => 'old.png',
            'status' => 'review',
            'reason' => '試験運用中です。写真と認識候補を照合してください。',
        ]);
        $photo = $batch->photos()->create(['capture_id' => (string) Str::uuid(), 'path' => 'new.png']);
        $this->mock(SerialRecognition::class)->shouldReceive('analyze')->once()->andReturn([
            'result' => ['serial' => 'SN-123', 'status' => 'clear'],
            'model' => 'test-model',
            'duration_ms' => 100,
        ]);
        (new RecognizeInventoryPhoto($batch->id, $photo->id))->handle(app(SerialRecognition::class));

        $this->assertNull($photo->refresh()->reason);
        $this->get(route('inventory.show', $batch))->assertOk()
            ->assertSee('写真とシリアル番号を確認して登録してください。')
            ->assertDontSee('精度確認モードです。');
        $this->getJson(route('inventory.state', $batch))->assertOk()
            ->assertJsonMissing(['reason' => $existing->reason]);
        $this->getJson(route('inventory.state', ['batch' => $batch, 'ai_details' => '1']))->assertOk()
            ->assertJsonStructure(['photos' => [['recognition_cost_jpy'], ['recognition_cost_jpy']]])
            ->assertJsonPath('photos.1.recognition_cost_jpy', null);
    }

    public function test_new_batches_default_to_tesseract_and_validate_the_selected_method(): void
    {
        $this->get(route('inventory.index'))->assertOk()
            ->assertSee('value="tesseract" selected', false)
            ->assertSee('value="llm"', false);
        $this->postJson(route('inventory.create'), ['name' => '不正な方式', 'recognition_method' => 'other'])
            ->assertUnprocessable()->assertJsonValidationErrors('recognition_method');
        $this->post(route('inventory.create'), ['name' => '標準の入荷'])->assertRedirect();
        $this->assertSame('tesseract', InventoryBatch::sole()->recognition_method);
        $this->post(route('inventory.create'), ['name' => 'LLMの入荷', 'recognition_method' => 'llm'])->assertRedirect();
        $this->assertDatabaseHas('inventory_batches', ['name' => 'LLMの入荷', 'recognition_method' => 'llm']);
    }

    public function test_tesseract_upload_and_retry_use_only_the_local_bridge(): void
    {
        Storage::fake('local');
        Http::preventStrayRequests()->fake();
        config(['inventory.provider' => 'openai_api', 'inventory.auto_register' => false]);
        $response = [
            'result' => ['serial' => '000137-A7', 'status' => 'clear'],
            'model' => 'Tesseract.js',
            'duration_ms' => 800,
        ];
        Process::fake(['*' => Process::result(output: json_encode($response))]);
        $batch = $this->company->inventoryBatches()->create(['name' => '動作確認']);
        $this->post(route('inventory.upload', $batch), [
            'capture_id' => (string) Str::uuid(),
            'image' => UploadedFile::fake()->image('label.png'),
        ])->assertCreated();

        $photo = $batch->photos()->sole();
        $this->assertSame('review', $photo->status);
        $this->assertSame('000137-A7', $photo->candidate);
        $this->assertSame('Tesseract.js', $photo->model);
        $this->post(route('inventory.retry', [$batch, $photo]))->assertNoContent();
        $this->assertSame('000137-A7', $photo->fresh()->candidate);
        Process::assertRanTimes(fn ($process) => $process->command === [config('inventory.node'), base_path('bridge/tesseract.js')]
            && json_decode($process->input, true)['imagePath'] === Storage::disk('local')->path($photo->path), 2);
        Http::assertNothingSent();
    }

    public function test_unresolved_ocr_sends_only_text_to_openai_and_preserves_cost(): void
    {
        config(['inventory.provider' => 'openai_api', 'inventory.openai_api_key' => 'test-key']);
        $text = "TYPE: VC-120\nseria NO.: 734829105672 |\nLOT: 261109";
        Process::fake(['*' => Process::result(output: json_encode([
            'result' => ['serial' => null, 'status' => 'unreadable'],
            'text' => $text, 'model' => 'Tesseract.js', 'duration_ms' => 800,
        ]))]);
        Http::preventStrayRequests()->fake(['https://api.openai.com/v1/responses' => Http::response([
            'status' => 'completed', 'model' => 'gpt-6.1-terra',
            'usage' => ['input_tokens' => 200, 'output_tokens' => 20],
            'output' => [['type' => 'message', 'role' => 'assistant', 'content' => [
                ['type' => 'output_text', 'text' => '{"serial":"734829105672","status":"clear"}'],
            ]]],
        ])]);

        $response = app(SerialRecognition::class)->analyze('label.png', 'tesseract');
        $this->assertSame('734829105672', $response['result']['serial']);
        $this->assertSame('Tesseract.js + gpt-6.1-terra', $response['model']);
        $this->assertGreaterThan(0, $response['cost_jpy']);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['input'] === [
            ['role' => 'user', 'content' => [['type' => 'input_text', 'text' => $text]]],
        ] && $request['instructions'] === file_get_contents(resource_path('prompts/serial-from-ocr.txt')));
    }

    public function test_ocr_without_text_does_not_call_llm(): void
    {
        Http::preventStrayRequests()->fake();
        $response = [
            'result' => ['serial' => null, 'status' => 'unreadable'],
            'text' => " \n", 'model' => 'Tesseract.js', 'duration_ms' => 800,
        ];
        Process::fake(['*' => Process::result(output: json_encode($response))]);
        $this->assertSame($response, app(SerialRecognition::class)->analyze('label.png', 'tesseract'));
        Process::assertRanTimes(fn () => true, 1);
        Http::assertNothingSent();
    }

    public function test_codex_fallback_receives_only_ocr_text_and_rejects_invented_serials(): void
    {
        config(['inventory.provider' => 'codex_app_server']);
        Http::preventStrayRequests()->fake();
        $text = "seria NO.: 000248-B9 |";
        Process::fake([
            '*' => Process::sequence()
                ->push(Process::result(output: json_encode([
                    'result' => ['serial' => null, 'status' => 'uncertain'],
                    'text' => $text, 'model' => 'Tesseract.js', 'duration_ms' => 10,
                ])))
                ->push(Process::result(output: json_encode([
                    'result' => ['serial' => '000248-89', 'status' => 'clear'],
                    'model' => 'test-model', 'duration_ms' => 10,
                ]))),
        ]);
        $response = app(SerialRecognition::class)->analyze('private-photo.png', 'tesseract');
        $this->assertNull($response['result']['serial']);
        $this->assertSame('uncertain', $response['result']['status']);
        Process::assertRan(fn ($process) => $process->command === [config('inventory.node'), base_path('bridge/analyze-text.js')]
            && json_decode($process->input, true)['text'] === $text
            && ! array_key_exists('imagePath', json_decode($process->input, true)));
        Process::assertRanTimes(fn () => true, 2);
        Http::assertNothingSent();
    }

    public function test_upload_retry_preserves_one_photo_and_one_job(): void
    {
        Bus::fake();
        Storage::fake('local');
        $response = $this->post('/batches', ['name' => '動作確認']);
        $batch = InventoryBatch::sole();
        $response->assertRedirect(route('inventory.show', $batch));
        $path = "/batches/{$batch->id}/photos";
        $captureId = (string) Str::uuid();

        $upload = fn (string $id) => $this->post($path, [
            'capture_id' => $id,
            'image' => UploadedFile::fake()->image('label.png'),
        ], ['Accept' => 'application/json']);

        $first = $upload($captureId)->assertCreated()->assertJsonPath('saved', 1)->json();
        $upload($captureId)->assertCreated()->assertExactJson($first);
        Bus::assertDispatchedTimes(RecognizeInventoryPhoto::class, 1);
        $upload((string) Str::uuid())->assertCreated()->assertJsonPath('saved', 2);

        Bus::assertDispatchedTimes(RecognizeInventoryPhoto::class, 2);
        $this->assertSame(2, $batch->photos()->count());
        Storage::disk('local')->assertExists($batch->photos()->firstOrFail()->path);
    }

    public function test_photo_upload_can_use_openai_api_to_register_a_serial(): void
    {
        config([
            'inventory.provider' => 'openai_api',
            'inventory.openai_api_key' => 'test-key',
            'inventory.openai_model' => 'gpt-6.1-terra',
            'inventory.auto_register' => true,
        ]);
        Storage::fake('local');
        Process::fake();
        Http::preventStrayRequests()->fake([
            'https://api.openai.com/v1/responses' => Http::response([
                'status' => 'completed',
                'model' => 'gpt-6.1-terra',
                'service_tier' => 'default',
                'usage' => [
                    'input_tokens' => 3301,
                    'input_tokens_details' => [
                        'cached_tokens' => 0,
                        'cache_write_tokens' => 0,
                        'cache_write_tokens_details' => ['ttl_30m_tokens' => 0, 'ttl_12h_tokens' => 0],
                    ],
                    'output_tokens' => 23,
                ],
                'output' => [
                    ['type' => 'reasoning'],
                    ['type' => 'message', 'role' => 'assistant', 'content' => [
                        ['type' => 'output_text', 'text' => '{"serial":"000137","status":"clear"}'],
                    ]],
                ],
            ]),
        ]);

        $batch = $this->company->inventoryBatches()->create(['name' => '動作確認', 'recognition_method' => 'llm']);
        $image = UploadedFile::fake()->image('label.png');
        $this->post(route('inventory.upload', $batch), [
            'capture_id' => (string) Str::uuid(),
            'image' => $image,
        ], ['Accept' => 'application/json'])->assertCreated();

        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer test-key')
            && $request['model'] === 'gpt-6.1-terra'
            && $request['store'] === false
            && $request['prompt_cache_options'] === ['mode' => 'explicit']
            && $request['instructions'] === file_get_contents(resource_path('prompts/serial-number.txt'))
            && $request['input'][0]['content'][0]['image_url'] === 'data:image/png;base64,'.base64_encode($image->getContent())
            && $request['text']['format']['strict'] === true
            && $request['text']['format']['schema'] === json_decode(file_get_contents(base_path('bridge/output-schema.json')), true));
        Process::assertNothingRan();

        $photo = $batch->photos()->sole();
        $this->assertSame('registered', $photo->status);
        $this->assertSame('000137', $photo->serial);
        $this->assertSame('gpt-6.1-terra', $photo->model);
        $this->assertGreaterThanOrEqual(0, $photo->recognition_ms);
        $this->assertSame('0.54656000', $photo->recognition_cost_jpy);

        $this->get(route('inventory.show', $batch))->assertOk()->assertDontSee('recognition-cost');
        $this->getJson(route('inventory.state', $batch))->assertOk()->assertJsonMissingPath('photos.0.recognition_cost_jpy');
        $details = ['batch' => $batch, 'ai_details' => '1'];
        $this->get(route('inventory.show', $details))->assertOk()
            ->assertSee('data-state="'.route('inventory.state', $details).'"', false)
            ->assertSee('class="recognition-cost"', false);
        $this->getJson(route('inventory.state', $details))->assertOk()
            ->assertJsonPath('photos.0.recognition_cost_jpy', '0.54656000');
    }

    public function test_codex_app_server_still_uses_the_existing_bridge(): void
    {
        config(['inventory.provider' => 'codex_app_server', 'inventory.model' => 'test-codex-model']);
        Http::preventStrayRequests()->fake();
        $bridge = [config('inventory.node'), base_path('bridge/analyze.js')];
        $response = ['result' => ['serial' => null, 'status' => 'unreadable'], 'model' => 'test-codex-model', 'duration_ms' => 10];
        Process::fake(['*' => Process::result(output: json_encode($response))]);

        $imagePath = storage_path('app/private/inventory/1/label.png');
        $this->assertSame($response, app(SerialRecognition::class)->analyze($imagePath));
        Process::assertRan(fn ($process) => $process->command === $bridge
            && json_decode($process->input, true)['imagePath'] === $imagePath);
        Http::assertNothingSent();
    }

    public function test_review_registration_can_be_retried_without_overwriting_a_registered_number(): void
    {
        $batch = $this->company->inventoryBatches()->create(['name' => '動作確認']);
        $photo = $batch->photos()->create([
            'capture_id' => (string) Str::uuid(),
            'path' => 'label.png',
            'status' => 'review',
        ]);
        $url = route('inventory.register', [$batch, $photo]);
        $input = ['serial' => 'SN-001', 'review_only' => '1'];

        $this->patchJson($url, $input)->assertNoContent();
        $this->patchJson($url, $input)->assertNoContent();
        $this->patchJson($url, ['serial' => 'SN-002', 'review_only' => '1'])->assertConflict();
        $this->assertSame('SN-001', $photo->refresh()->serial);
        $this->patchJson($url, ['serial' => 'SN-002'])->assertNoContent();
        $this->assertSame('SN-002', $photo->refresh()->serial);
    }

    public function test_duplicate_auto_recognition_requires_correction_before_export(): void
    {
        config(['inventory.auto_register' => true]);
        $this->mock(SerialRecognition::class)->shouldReceive('analyze')->twice()->andReturn([
            'result' => ['serial' => '000137', 'status' => 'clear'],
            'model' => 'test-model',
            'duration_ms' => 250,
        ]);

        $batch = $this->company->inventoryBatches()->create(['name' => '動作確認']);
        $path = "/batches/{$batch->id}";
        $this->getJson($path.'/state')->assertJsonPath('can_export', false);
        $this->get($path.'/csv')->assertConflict();
        $this->get($path.'/excel')->assertConflict();

        $photos = [];
        foreach (['label-a.png', 'label-b.png'] as $filename) {
            $photo = $batch->photos()->create(['capture_id' => (string) Str::uuid(), 'path' => $filename]);
            (new RecognizeInventoryPhoto($batch->id, $photo->id))->handle(app(SerialRecognition::class));
            $photos[] = $photo->refresh();
        }

        [$first, $duplicate] = $photos;
        $this->assertSame('000137', $first->serial);
        $this->assertSame('review', $duplicate->status);
        $this->assertSame('000137', $duplicate->candidate);
        $this->getJson($path.'/state')->assertJsonPath('can_export', false);
        $this->get($path.'/csv')->assertConflict();
        $this->get($path.'/excel')->assertConflict();
        $this->patchJson($path.'/photos/'.$duplicate->id, ['serial' => '000137'])->assertUnprocessable();
        $longSerial = '12345678901234567890';
        $this->patchJson($path.'/photos/'.$duplicate->id, ['serial' => $longSerial])->assertNoContent();
        $this->getJson($path.'/state')->assertJsonPath('can_export', true);

        $response = $this->get($path.'/csv')->assertOk();
        $this->assertSame("\xEF\xBB\xBF連番,シリアル番号\r\n1,000137\r\n2,$longSerial\r\n", $response->streamedContent());

        $response = $this->get($path.'/excel')->assertOk()
            ->assertDownload('inventory-'.$batch->id.'.xlsx');
        $file = tmpfile();
        fwrite($file, $response->streamedContent());
        try {
            $workbook = (new Xlsx)->load(stream_get_meta_data($file)['uri']);
            $sheet = $workbook->getActiveSheet();
            $this->assertSame([['連番', 'シリアル番号'], [1, '000137'], [2, $longSerial]], $sheet->toArray(formatData: false));
            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('B2')->getDataType());
            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('B3')->getDataType());
            $workbook->disconnectWorksheets();
        } finally {
            fclose($file);
        }
    }
}
