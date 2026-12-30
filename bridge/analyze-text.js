import { readFile } from 'node:fs/promises';
import { analyzeText, BridgeError } from './codex-app-server-client.js';

try {
    let input = '';
    process.stdin.setEncoding('utf8');
    for await (const chunk of process.stdin) input += chunk;
    const { text, model, timeoutSeconds } = JSON.parse(input);
    if (typeof text !== 'string' || !text.trim()
        || !Number.isInteger(timeoutSeconds) || timeoutSeconds < 1 || timeoutSeconds > 180
        || (model != null && typeof model !== 'string')) throw new BridgeError('INVALID_REQUEST');
    const prompt = await readFile(new URL('../resources/prompts/serial-from-ocr.txt', import.meta.url), 'utf8');
    console.log(JSON.stringify(await analyzeText({ text, prompt, model, timeoutMs: timeoutSeconds * 1000 })));
} catch (error) {
    console.log(JSON.stringify({ error: error instanceof BridgeError ? error.code : 'ANALYSIS_FAILED' }));
}
