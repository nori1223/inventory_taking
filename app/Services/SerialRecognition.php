<?php

namespace App\Services;

use App\Models\InventoryPhoto;
use Illuminate\Support\Facades\Process;
use RuntimeException;

class SerialRecognition
{
    public function analyze(string $imagePath, string $method = 'llm'): array
    {
        $response = match ($method) {
            'tesseract' => $this->analyzeWithTesseract($imagePath),
            'llm' => $this->analyzeWithLlm($imagePath),
            default => throw new RuntimeException('INVALID_AI_PROVIDER'),
        };

        return $this->validateResponse($response);
    }

    private function validateResponse(array $response): array
    {
        $result = $response['result'] ?? null;
        if (! is_array($result)
            || ! array_key_exists('serial', $result)
            || ($result['serial'] !== null && ! is_string($result['serial']))
            || ! in_array($result['status'] ?? null, ['clear', 'uncertain', 'unreadable'], true)
            || ! is_string($response['model'] ?? null) || ! is_int($response['duration_ms'] ?? null)) {
            throw new RuntimeException('INVALID_ANALYZER_RESPONSE');
        }

        return $response;
    }

    private function analyzeWithTesseract(string $imagePath): array
    {
        $start = hrtime(true);
        $ocr = $this->validateResponse($this->runBridge('tesseract.js', ['imagePath' => $imagePath]));
        $text = $ocr['text'] ?? '';
        if ($ocr['result']['serial'] !== null || ! is_string($text) || trim($text) === '') {
            return $ocr;
        }

        $timeout = max(1, config('inventory.timeout') - (int) ((hrtime(true) - $start) / 1_000_000_000));
        $response = $this->validateResponse(match (config('inventory.provider')) {
            'openai_api' => (new OpenAiSerialRecognition)->analyzeText($text, $timeout),
            'codex_app_server' => $this->runBridge('analyze-text.js', [
                'text' => $text,
                'model' => config('inventory.model'),
                'timeoutSeconds' => $timeout,
            ], $timeout),
            default => throw new RuntimeException('INVALID_AI_PROVIDER'),
        });

        // OCRに存在する番号だけを候補にし、LLMによる補完や文字の置換を防ぐ。
        $serial = $response['result']['serial'];
        if ($serial !== null && (preg_match(InventoryPhoto::SERIAL_PATTERN, $serial) !== 1
            || ! preg_match('~(?<![A-Za-z0-9._/-])'.preg_quote($serial, '~').'(?![A-Za-z0-9._/-])~u', $text))) {
            $response['result'] = ['serial' => null, 'status' => 'uncertain'];
        }
        $response['model'] = 'Tesseract.js + '.$response['model'];
        $response['duration_ms'] = (int) ((hrtime(true) - $start) / 1_000_000);

        return $response;
    }

    private function analyzeWithLlm(string $imagePath): array
    {
        return match (config('inventory.provider')) {
            'codex_app_server' => $this->runBridge('analyze.js', [
                'imagePath' => $imagePath,
                'model' => config('inventory.model'),
                'timeoutSeconds' => config('inventory.timeout'),
            ]),
            'openai_api' => (new OpenAiSerialRecognition)->analyze($imagePath),
            default => throw new RuntimeException('INVALID_AI_PROVIDER'),
        };
    }

    private function runBridge(string $script, array $input, ?int $timeout = null): array
    {
        $timeout ??= config('inventory.timeout');
        $process = Process::path(base_path())->timeout($timeout + 10)
            ->env([
                'CODEX_EXECUTABLE' => config('inventory.codex_executable') ?: false,
                'OPENAI_API_KEY' => false,
            ])
            ->input(json_encode($input, JSON_THROW_ON_ERROR))
            ->run([config('inventory.node'), base_path('bridge/'.$script)]);

        $response = json_decode($process->output(), true);
        $code = $response['error'] ?? null;
        if (is_string($code) && preg_match('/\A[A-Z_]+\z/', $code)) {
            throw new RuntimeException($code);
        }

        if (! $process->successful() || ! is_array($response)) {
            throw new RuntimeException('INVALID_ANALYZER_RESPONSE');
        }

        return $response;
    }
}
