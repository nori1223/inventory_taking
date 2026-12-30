const label = /(?:^|[^a-z0-9])(?:s\s*\/?\s*n(?=\s|[:#：]|$)|serial\b(?:\s*(?:number|no\.?|#))?|シ\s*リ\s*ア\s*ル(?:\s*番\s*号)?)\s*(?:[:#：]\s*)?(.*)$/i;
const serial = /^[A-Za-z0-9][A-Za-z0-9._/-]{0,79}$/;
const otherField = /^(?:model|type|lot|batch|jan|date|part|p\/?n|製品|型番|製造|品番)(?:\b|[:：])/i;

export function serialFromText(text, confidence) {
    const lines = text.split(/\r?\n/).map(line => line.trim()).filter(Boolean);
    let candidate = null;
    for (const [index, line] of lines.entries()) {
        const match = line.match(label);
        if (!match) continue;
        if (candidate !== null) return { serial: null, status: 'uncertain' };
        const value = (match[1] || lines[index + 1] || '').replace(/\s*([._/-])\s*/g, '$1');
        if (!serial.test(value) || (!match[1] && otherField.test(value))) {
            return { serial: null, status: 'uncertain' };
        }
        candidate = value;
    }

    if (candidate !== null) {
        return { serial: candidate, status: confidence >= 90 ? 'clear' : 'uncertain' };
    }

    // 番号だけを撮った場合は候補を提示し、写真での確認を求める。
    if (lines.length === 1 && serial.test(lines[0]) && !otherField.test(lines[0])) {
        return { serial: lines[0], status: 'uncertain' };
    }
    return { serial: null, status: 'unreadable' };
}
