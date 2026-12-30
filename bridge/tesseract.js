import { copyFile, mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import sharp from 'sharp';
import { createWorker, OEM, PSM } from 'tesseract.js';
import eng from '@tesseract.js-data/eng';
import jpn from '@tesseract.js-data/jpn';
import { readPhotoInput } from './photo-input.js';
import { serialFromText } from './serial-from-text.js';

async function createLocalWorker() {
    // 言語別のnpmパッケージを、Tesseract.jsが参照する単一のディレクトリにまとめる。
    const langPath = await mkdtemp(path.join(tmpdir(), 'inventory-ocr-'));
    try {
        for (const language of [eng, jpn]) {
            const file = language.code + '.traineddata.gz';
            await copyFile(path.join(language.langPath, file), path.join(langPath, file));
        }
        return await createWorker('eng+jpn', OEM.LSTM_ONLY, { langPath, cacheMethod: 'none' });
    } finally {
        await rm(langPath, { recursive: true, force: true });
    }
}

async function recognize(imagePath) {
    const image = await sharp(imagePath)
        .autoOrient()
        .resize(2400, 2400, { fit: 'inside', withoutEnlargement: true })
        .flatten({ background: 'white' })
        .greyscale()
        .normalise()
        .png()
        .toBuffer();

    const worker = await createLocalWorker();
    try {
        let best = { result: { serial: null, status: 'unreadable' }, text: '', confidence: -1 };
        for (const mode of [PSM.SPARSE_TEXT, PSM.AUTO, PSM.SINGLE_BLOCK]) {
            await worker.setParameters({ tessedit_pageseg_mode: mode, user_defined_dpi: '300' });
            const { data } = await worker.recognize(image, { rotateAuto: true });
            const result = serialFromText(data.text, data.confidence);
            if (result.serial !== null) return { result, text: data.text };
            if (data.text.trim() && data.confidence > best.confidence) {
                best = { result, text: data.text, confidence: data.confidence };
            }
        }
        return { result: best.result, text: best.text };
    } finally {
        await worker.terminate();
    }
}

try {
    const start = performance.now();
    const { imagePath } = await readPhotoInput();
    const response = await recognize(imagePath);
    console.log(JSON.stringify({
        ...response,
        model: 'Tesseract.js',
        duration_ms: Math.round(performance.now() - start),
    }));
} catch (error) {
    const code = ['INVALID_IMAGE_PATH', 'INVALID_REQUEST'].includes(error.message) ? error.message : 'TESSERACT_FAILED';
    console.log(JSON.stringify({ error: code }));
}
