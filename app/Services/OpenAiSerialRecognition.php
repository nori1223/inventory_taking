<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class OpenAiSerialRecognition
{
    public function analyze(string $imagePath): array
    {
        return $this->request(
            file_get_contents(resource_path('prompts/serial-number.txt')),
            [['type' => 'input_image', 'image_url' => $this->imageDataUrl($imagePath), 'detail' => 'high']],
            config('inventory.timeout'),
        );
    }

    public function analyzeText(string $text, int $timeout): array
    {
        return $this->request(
            file_get_contents(resource_path('prompts/serial-from-ocr.txt')),
            [['type' => 'input_text', 'text' => $text]],
            $timeout,
        );
    }

    private function request(string $prompt, array $content, int $timeout): array
    {
        $key = trim((string) config('inventory.openai_api_key'));
        $model = trim((string) config('inventory.openai_model'));
        if ($key === '' || $model === '') {
            throw new RuntimeException('OPENAI_NOT_CONFIGURED');
        }

        $schema = json_decode(file_get_contents(base_path('bridge/output-schema.json')), true, flags: JSON_THROW_ON_ERROR);
        $start = hrtime(true);

        try {
            $response = Http::withToken($key)->acceptJson()->withoutRedirecting()
                ->connectTimeout(min(10, $timeout))->timeout($timeout)
                ->post('https://api.openai.com/v1/responses', [
                    'model' => $model,
                    'store' => false,
                    ...($model === 'gpt-6.1-terra' ? ['prompt_cache_options' => ['mode' => 'explicit']] : []),
                    'instructions' => $prompt,
                    'input' => [['role' => 'user', 'content' => $content]],
                    'text' => ['format' => [
                        'type' => 'json_schema',
                        'name' => 'inventory_serial_number',
                        'strict' => true,
                        'schema' => $schema,
                    ]],
                ]);
        } catch (ConnectionException $exception) {
            throw new RuntimeException(str_contains($exception->getMessage(), 'cURL error 28')
                ? 'TIMEOUT'
                : 'OPENAI_CONNECTION_FAILED');
        }

        if (! $response->successful()) {
            throw new RuntimeException(match (true) {
                $response->notFound() || $response->json('error.code') === 'model_not_found' => 'OPENAI_MODEL_UNAVAILABLE',
                in_array($response->status(), [401, 403], true) => 'OPENAI_AUTH_FAILED',
                default => 'OPENAI_REQUEST_FAILED',
            });
        }

        $body = $response->json();
        if (($body['status'] ?? null) !== 'completed' || isset($body['error']) || ! is_array($body['output'] ?? null)) {
            throw new RuntimeException('INVALID_ANALYZER_RESPONSE');
        }

        return [
            'result' => $this->readResult($body['output']),
            'model' => $body['model'] ?? null,
            'usage' => $body['usage'] ?? null,
            'cost_jpy' => $this->costInYen($body),
            'duration_ms' => (int) ((hrtime(true) - $start) / 1_000_000),
        ];
    }

    private function costInYen(array $response): ?float
    {
        if (($response['model'] ?? null) !== 'gpt-6.1-terra'
            || ($response['service_tier'] ?? 'default') !== 'default') {
            return null;
        }

        $usage = $response['usage'] ?? [];
        $input = $usage['input_tokens'] ?? null;
        $output = $usage['output_tokens'] ?? null;
        if (! is_int($input) || ! is_int($output) || $input < 0 || $output < 0) {
            return null;
        }

        $details = $usage['input_tokens_details'] ?? [];
        $cached = $details['cached_tokens'] ?? 0;
        $writes = $details['cache_write_tokens'] ?? 0;
        $writeDetails = $details['cache_write_tokens_details'] ?? [];
        $write12Hours = $writeDetails['ttl_12h_tokens'] ?? 0;
        $write30Minutes = $writeDetails['ttl_30m_tokens'] ?? ($writes - $write12Hours);
        $ordinary = $input - $cached - $write30Minutes - $write12Hours;
        if (min($ordinary, $cached, $write30Minutes, $write12Hours) < 0) {
            return null;
        }

        // GPT-6.1 Terra Standard prices in USD per million tokens.
        $inputCost = $ordinary * 1.00 + $cached * 0.05 + $write30Minutes * 1.25 + $write12Hours * 2.50;
        $outputCost = $output * 5.00;
        if ($input > 272_000) {
            $inputCost *= 2;
            $outputCost *= 1.5;
        }

        return ($inputCost + $outputCost) * 160 / 1_000_000;
    }

    private function readResult(array $output): mixed
    {
        $text = '';
        foreach ($output as $item) {
            if (($item['type'] ?? null) !== 'message' || ($item['role'] ?? null) !== 'assistant'
                || ! is_array($item['content'] ?? null)) {
                continue;
            }

            foreach ($item['content'] as $part) {
                if (($part['type'] ?? null) === 'refusal') {
                    throw new RuntimeException('OPENAI_REFUSAL');
                }
                if (($part['type'] ?? null) === 'output_text' && is_string($part['text'] ?? null)) {
                    $text .= $part['text'];
                }
            }
        }

        return json_decode($text, true);
    }

    private function imageDataUrl(string $imagePath): string
    {
        $root = realpath(Storage::disk('local')->path('inventory'));
        $image = realpath($imagePath);
        if ($root === false || $image === false || ! str_starts_with($image, $root.DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('INVALID_IMAGE_PATH');
        }

        $relativePath = str_replace(DIRECTORY_SEPARATOR, '/', substr($image, strlen($root) + 1));
        if (! preg_match('/\A\d+\/[a-f0-9-]{36}\.(jpg|jpeg|png|webp)\z/', $relativePath, $matches) || ! is_file($image)) {
            throw new RuntimeException('INVALID_IMAGE_PATH');
        }

        $mime = $matches[1] === 'jpg' ? 'image/jpeg' : 'image/'.$matches[1];
        $limit = 10 * 1024 * 1024;
        $bytes = @file_get_contents($image, length: $limit + 1);
        if ($bytes === false || strlen($bytes) > $limit || (@getimagesizefromstring($bytes)['mime'] ?? null) !== $mime) {
            throw new RuntimeException('INVALID_IMAGE_PATH');
        }

        return 'data:'.$mime.';base64,'.base64_encode($bytes);
    }
}
