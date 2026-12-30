import { readFile } from 'node:fs/promises';
import { analyzePhoto, BridgeError } from './codex-app-server-client.js';
import { readPhotoInput } from './photo-input.js';

try {
    const { imagePath, model, timeoutSeconds } = await readPhotoInput();
    if (!Number.isInteger(timeoutSeconds) || timeoutSeconds < 1 || timeoutSeconds > 180
        || (model != null && typeof model !== 'string')) throw new BridgeError('INVALID_REQUEST');

    const prompt = await readFile(new URL('../resources/prompts/serial-number.txt', import.meta.url), 'utf8');
    const result = await analyzePhoto({ imagePath, model, prompt, timeoutMs: timeoutSeconds * 1000 });
    console.log(JSON.stringify(result));
} catch (error) {
    const code = ['INVALID_IMAGE_PATH', 'INVALID_REQUEST'].includes(error.message) ? error.message : 'ANALYSIS_FAILED';
    console.log(JSON.stringify({ error: error instanceof BridgeError ? error.code : code }));
}
