import { realpath, stat } from 'node:fs/promises';
import path from 'node:path';

export async function readPhotoInput() {
    let input = '';
    process.stdin.setEncoding('utf8');
    for await (const chunk of process.stdin) {
        input += chunk;
        if (Buffer.byteLength(input) > 8192) throw new Error('INVALID_REQUEST');
    }

    const request = JSON.parse(input);
    if (typeof request.imagePath !== 'string' || !path.isAbsolute(request.imagePath)) {
        throw new Error('INVALID_REQUEST');
    }
    const root = await realpath(new URL('../storage/app/private/inventory/', import.meta.url));
    const image = await realpath(request.imagePath);
    if (!/^\d+[/\\][a-f0-9-]{36}\.(jpg|jpeg|png|webp)$/.test(path.relative(root, image))) {
        throw new Error('INVALID_IMAGE_PATH');
    }
    const photo = await stat(image);
    if (!photo.isFile() || photo.size < 1 || photo.size > 10 * 1024 * 1024) {
        throw new Error('INVALID_IMAGE_PATH');
    }
    return { ...request, imagePath: image };
}
