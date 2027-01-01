const byId = id => document.getElementById(id);
const token = document.querySelector('meta[name="csrf-token"]').content;

function message(element, text) {
    element.textContent = text;
    element.hidden = !text;
}

function renderCounts(section, counts) {
    for (const counter of section.querySelectorAll('[data-count]')) {
        counter.textContent = counts[counter.dataset.count];
    }
}

async function request(url, method = 'GET', body = undefined) {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 30000);
    try {
        const response = await fetch(url, {
            method,
            body,
            signal: controller.signal,
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': token },
        });
        if (response.ok) return response.status === 204 ? null : await response.json();
        const detail = await response.json().catch(() => ({}));
        if (response.status === 401 || response.status === 419) {
            throw new Error('画面の有効期限が切れました。ページを再読み込みしてください。');
        }
        if (response.status === 413) throw new Error('写真のサイズが大きすぎます。');
        if (response.status === 422 || response.status === 409) {
            throw new Error(Object.values(detail.errors ?? {}).flat()[0] ?? detail.message ?? '操作を完了できませんでした。');
        }
        throw new Error('処理を完了できませんでした。もう一度お試しください。');
    } finally {
        clearTimeout(timer);
    }
}

function setupCapture(capture) {
    const video = byId('camera');
    const start = byId('camera-start');
    const native = byId('native-control');
    const shutter = byId('shutter');
    const stop = byId('camera-stop');
    const files = byId('select-files');
    const captureFeedback = byId('capture-feedback');
    const canStream = Boolean(navigator.mediaDevices?.getUserMedia);
    const savedCounter = capture.querySelector('[data-count="saved"]');
    const uploads = new Map();
    let stream;
    let opening = false;
    let encoding = false;
    let uploading = false;
    let uploadRevision = 0;
    let refreshingSummary = false;
    let captureFeedbackTimer;

    function captureControls() {
        start.disabled = opening;
        shutter.disabled = encoding || !video.videoWidth;
        message(byId('capture-status'), uploads.size ? `未保存 ${uploads.size} 件` : '');
    }

    async function refreshSummary() {
        if (refreshingSummary) return;
        refreshingSummary = true;
        const revision = uploadRevision;
        try {
            const counts = await request(capture.dataset.summary);
            if (revision === uploadRevision) {
                renderCounts(capture, counts);
                const latest = counts.latest;
                if (latest) {
                    const status = latest.received ? '入荷済み'
                        : capture.dataset.type === 'stocktake' ? ({ matched: '確認済み', extra: '台帳にない現物' }[latest.match] ?? '要対応')
                        : capture.dataset.type === 'inbound' || latest.status !== 'registered' ? '要確認' : '登録済み';
                    byId('latest-result').textContent = ['直近の読取結果', latest.serial, status, latest.reason].filter(Boolean).join(' · ');
                }
            }
        } catch {
            // Keep the latest counts until the next refresh.
        } finally {
            refreshingSummary = false;
        }
    }

    function useCameraButtons(continuous) {
        start.hidden = !continuous || !!stream;
        native.hidden = continuous;
        shutter.hidden = stop.hidden = byId('viewfinder').hidden = !stream;
        captureControls();
    }

    function closeCamera() {
        clearTimeout(captureFeedbackTimer);
        captureFeedback.textContent = '';
        stream?.getTracks().forEach(track => track.stop());
        stream = undefined;
        video.srcObject = null;
        useCameraButtons(canStream);
    }

    start.addEventListener('click', async () => {
        opening = true;
        captureControls();
        message(byId('capture-error'), '');
        try {
            stream = await navigator.mediaDevices.getUserMedia({
                audio: false,
                video: { facingMode: { ideal: 'environment' }, width: { ideal: 1920 }, height: { ideal: 1440 } },
            });
            video.srcObject = stream;
            useCameraButtons(true);
            await video.play();
        } catch {
            closeCamera();
            useCameraButtons(false);
            message(byId('capture-error'), '連続撮影を開始できませんでした。「写真を撮る」か「画像を選ぶ」をお試しください。');
        } finally {
            opening = false;
            captureControls();
        }
    });
    stop.addEventListener('click', closeCamera);
    video.addEventListener('loadedmetadata', captureControls);
    window.addEventListener('pagehide', closeCamera);
    window.addEventListener('beforeunload', event => {
        if (uploads.size || encoding) event.preventDefault();
    });
    byId('back-to-results').addEventListener('click', event => {
        if (uploads.size || encoding) {
            event.preventDefault();
            window.alert('未保存の写真があります。保存が完了してから戻ってください。');
        }
    });

    function captureId() {
        const bytes = crypto.getRandomValues(new Uint8Array(16));
        bytes[6] = (bytes[6] & 15) | 64;
        bytes[8] = (bytes[8] & 63) | 128;
        const hex = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
        return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
    }

    function enqueue(file, name) {
        uploads.set(captureId(), { file, name, status: 'waiting' });
        captureControls();
        void sendUploads();
    }

    shutter.addEventListener('click', () => {
        if (!video.videoWidth || encoding) return;
        const activeStream = stream;
        encoding = true;
        captureControls();
        message(byId('capture-error'), '');
        const canvas = document.createElement('canvas');
        const ratio = Math.min(1, 2000 / Math.max(video.videoWidth, video.videoHeight));
        canvas.width = Math.round(video.videoWidth * ratio);
        canvas.height = Math.round(video.videoHeight * ratio);
        canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
        canvas.toBlob(photo => {
            encoding = false;
            if (photo) {
                if (stream && stream === activeStream) {
                    clearTimeout(captureFeedbackTimer);
                    captureFeedback.textContent = '✓ 撮影しました';
                    captureFeedbackTimer = setTimeout(() => { captureFeedback.textContent = ''; }, 1000);
                }
                enqueue(photo, '撮影写真');
            } else {
                message(byId('capture-error'), '写真を撮影できませんでした。撮り直してください。');
            }
            captureControls();
        }, 'image/jpeg', 0.92);
    });

    for (const [button, input] of [[native, byId('native-camera')], [files, byId('files')]]) {
        button.addEventListener('click', () => input.click());
        input.addEventListener('change', () => {
            message(byId('capture-error'), '');
            for (const file of input.files) {
                enqueue(file, file.name);
            }
            input.value = '';
        });
        button.disabled = false;
    }

    function renderUploadErrors() {
        const list = byId('uploads');
        list.replaceChildren();
        for (const [id, item] of uploads) {
            if (item.status !== 'failed') continue;
            const row = document.createElement('li');
            const text = document.createElement('span');
            text.className = 'error';
            text.textContent = `${item.name} — ${item.error}`;
            const retry = document.createElement('button');
            retry.textContent = '再送';
            retry.addEventListener('click', () => {
                item.status = 'waiting';
                renderUploadErrors();
                void sendUploads();
            });
            const remove = document.createElement('button');
            remove.textContent = '取り消す';
            remove.addEventListener('click', () => {
                uploads.delete(id);
                renderUploadErrors();
                captureControls();
            });
            row.append(text, retry, remove);
            list.append(row);
        }
        list.hidden = !list.childElementCount;
    }

    async function sendUploads() {
        if (uploading) return;
        uploading = true;
        for (const [id, item] of uploads) {
            if (item.status !== 'waiting') continue;
            item.status = 'sending';
            const body = new FormData();
            body.append('capture_id', id);
            body.append('image', item.file, item.file instanceof File ? item.file.name : 'capture.jpg');
            try {
                const receipt = await request(capture.dataset.upload, 'POST', body);
                uploads.delete(id);
                uploadRevision++;
                savedCounter.textContent = receipt.saved;
            } catch (error) {
                item.status = 'failed';
                item.error = error.name === 'AbortError' ? '送信が時間切れになりました。' : error.message;
            }
            renderUploadErrors();
            captureControls();
        }
        uploading = false;
        void refreshSummary();
    }

    byId('camera-note').hidden = canStream;
    useCameraButtons(canStream);
    window.addEventListener('pageshow', event => { if (event.persisted) void refreshSummary(); });
    setInterval(() => { if (!document.hidden) void refreshSummary(); }, 2500);
}

function setupResults(batch) {
    const complete = byId('complete');
    const dialog = byId('complete-dialog');
    const type = batch.dataset.type;
    const completed = batch.dataset.completed === '1';
    const inbound = type === 'inbound';
    const stocktake = type === 'stocktake';
    const extraList = byId('extra-items');
    const matchedList = byId('matched-items');
    const missingList = byId('missing-items');
    let missingKey;
    if (stocktake && complete) byId('differences').after(byId('finish-actions'));
    const readyLabel = type === 'outbound' ? '出庫候補' : '登録済み';
    const list = byId('results');
    const preview = byId('photo-preview');
    const toolbar = byId('results-toolbar');
    const filter = byId('result-filter');
    const bulkButton = byId('bulk-register');
    const bulkStatus = byId('bulk-status');
    const empty = byId('empty');
    const more = byId('more');
    const rows = new Map();
    const yen = new Intl.NumberFormat('ja-JP', { minimumFractionDigits: 2, maximumFractionDigits: 6 });
    const pageSize = 25;
    let visibleCount = pageSize;
    let displayedRows = [];
    let state;
    let stateRequest;
    let bulkRunning = false;
    let pendingChanges = 0;
    let submitting = false;

    function updateBulkControls() {
        const count = displayedRows.length;
        if (inbound) {
            for (const entry of displayedRows) {
                const receive = entry.form.querySelector('[data-action="receive"]');
                receive.disabled = entry.saving || submitting || !entry.photo.receive
                    || entry.serial.value !== entry.serial.defaultValue;
            }
        }
        if (bulkButton) {
            bulkButton.hidden = filter.value !== 'review' || !count;
            bulkButton.disabled = !count || bulkRunning || pendingChanges > 0;
            bulkButton.textContent = `表示中の${count}件をまとめて登録`;
        }
        if (filter) filter.disabled = bulkRunning;
        if (more) more.disabled = bulkRunning;
        if (complete) {
            complete.disabled = submitting || !state?.can_complete || bulkRunning || pendingChanges > 0
                || Array.from(rows.values()).some(hasUnfinishedEdit);
        }
    }

    function lockRow(entry, locked) {
        entry.serial.readOnly = locked || completed || Boolean(entry.photo?.received);
        for (const button of entry.form.querySelectorAll('button')) button.disabled = locked;
    }

    async function mutate(entry, url, method, body) {
        entry.serial.removeAttribute('aria-invalid');
        message(entry.error, '');
        try {
            await request(url, method, body);
            return true;
        } catch (failure) {
            if (method === 'PATCH') entry.serial.setAttribute('aria-invalid', 'true');
            message(entry.error, failure.name === 'AbortError' ? '処理が時間切れになりました。' : failure.message);
            return false;
        }
    }

    function register(entry, value = entry.serial.value, reviewOnly = entry.photo.status === 'review') {
        const serial = value.trim();
        if (!serial) {
            entry.serial.setAttribute('aria-invalid', 'true');
            message(entry.error, 'シリアル番号を入力してください。');
            return false;
        }
        const body = new URLSearchParams({ serial });
        if (reviewOnly) body.set('review_only', '1');
        return mutate(entry, entry.photo.register, 'PATCH', body);
    }

    async function refreshAfterChange() {
        if (stateRequest) await stateRequest;
        await refresh();
    }

    async function changeRow(entry, change) {
        if (bulkRunning || entry.saving) return;
        entry.saving = true;
        pendingChanges++;
        lockRow(entry, true);
        updateBulkControls();
        try {
            if (await change()) {
                if (inbound) state.can_complete = false;
                await refreshAfterChange();
            }
        } finally {
            entry.saving = false;
            pendingChanges--;
            lockRow(entry, false);
            updateBulkControls();
        }
    }

    function createRow(photo) {
        const row = byId('result-template').content.firstElementChild.cloneNode(true);
        const form = row.querySelector('form');
        const error = row.querySelector('.row-error');
        const serial = form.elements.serial;
        const entry = { row, form, serial, error, saving: false };
        serial.addEventListener('input', () => {
            if (inbound || stocktake) {
                message(error, '');
                serial.removeAttribute('aria-invalid');
            }
            if (stocktake && entry.photo.status === 'registered') {
                form.querySelector('[type="submit"]').hidden = serial.value === serial.defaultValue;
            }
            updateBulkControls();
        });
        error.id = `photo-error-${photo.id}`;
        serial.setAttribute('aria-describedby', error.id);
        const photoLink = row.querySelector('.photo-link');
        photoLink.href = photo.image;
        row.querySelector('img').src = photo.image;
        photoLink.addEventListener('click', event => {
            if (!preview.showModal || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            preview.querySelector('img').src = photoLink.href;
            preview.querySelector('a').href = photoLink.href;
            preview.showModal();
        });

        if (inbound && !completed) {
            serial.addEventListener('blur', () => {
                if (!entry.photo.received && (serial.value !== serial.defaultValue || serial.hasAttribute('aria-invalid'))) {
                    void changeRow(entry, () => register(entry));
                }
            });
        }
        row.querySelector('[data-action="receive"]')?.addEventListener('click', () => {
            const body = new URLSearchParams({ serial: serial.value });
            void changeRow(entry, () => mutate(entry, entry.photo.receive, 'POST', body));
        });
        form.addEventListener('submit', event => {
            event.preventDefault();
            if (inbound) {
                serial.blur();
                return;
            }
            void changeRow(entry, () => register(entry));
        });
        row.querySelector('[data-action="retry"]').addEventListener('click', () => {
            void changeRow(entry, () => mutate(entry, entry.photo.retry, 'POST'));
        });
        row.querySelector('[data-action="remove"]').addEventListener('click', () => {
            if (window.confirm('この写真を削除しますか？')) {
                void changeRow(entry, () => mutate(entry, entry.photo.remove, 'DELETE'));
            }
        });

        lockRow(entry, bulkRunning);
        return entry;
    }

    function displayStatus(photo) {
        if (inbound) return photo.received ? 'received' : 'review';
        return photo.status;
    }

    function updateRow(entry, photo) {
        const { row, serial } = entry;
        const statusChanged = entry.photo?.status !== photo.status;
        const registered = photo.status === 'registered';
        const nextSerial = photo.serial ?? photo.candidate ?? '';
        if (photo.received || statusChanged || serial.value === serial.defaultValue) serial.value = nextSerial;
        serial.defaultValue = nextSerial;
        entry.photo = photo;

        const tag = row.querySelector('.tag');
        const status = displayStatus(photo);
        tag.textContent = status === 'received' ? '入荷済み' : status === 'review' ? (stocktake ? (photo.candidate ? '重複' : '読取失敗') : '要確認') : photo.match === 'matched' ? '確認済み'
            : photo.match === 'extra' ? '台帳にない現物' : readyLabel;
        if (completed || photo.received) {
            serial.readOnly = true;
            message(entry.error, '');
            serial.removeAttribute('aria-invalid');
            for (const button of entry.form.querySelectorAll('button')) button.hidden = true;
        }
        tag.classList.toggle('registered', status !== 'review' && photo.match !== 'extra');
        if (stocktake) {
            const decision = row.querySelector('.decision');
            decision.hidden = photo.match !== 'extra';
            if (!decision.hidden) renderDecision(decision, photo, 'extra');
        }
        row.querySelector('small').textContent = photo.recognition_ms === null ? '' : `${(photo.recognition_ms / 1000).toFixed(1)} 秒`;
        const cost = row.querySelector('.recognition-cost');
        if (cost) {
            cost.textContent = photo.recognition_cost_jpy == null
                ? '認識料金 未計測'
                : `認識料金 ${yen.format(photo.recognition_cost_jpy)} 円`;
        }
        row.querySelector('.reason').textContent = photo.reason ?? '';
        const submit = row.querySelector('[type="submit"]');
        if (submit) {
            submit.textContent = stocktake ? '保存' : registered ? '変更を保存' : '登録';
            if (stocktake) submit.hidden = completed || (registered && serial.value === serial.defaultValue);
            submit.classList.toggle('primary', !registered);
        }
        row.querySelector('[data-action="retry"]').hidden = completed || registered;
        const receive = row.querySelector('[data-action="receive"]');
        if (receive) receive.hidden = completed || photo.received;
    }

    function hasUnfinishedEdit(entry) {
        return entry && (entry.saving || !entry.error.hidden || entry.serial.value !== entry.serial.defaultValue);
    }

    function renderDecision(container, item, difference) {
        const missing = difference === 'missing';
        const action = missing ? '在庫から除外' : '台帳に追加';
        container.replaceChildren();
        if (item.adjusted || state.adjust_blocked) {
            container.textContent = item.adjusted ? action + '済み' : '次の棚卸し完了後に台帳を修正できます。';
            return;
        }
        if (missing && !completed && !item.apply) {
            const link = document.createElement('a');
            link.href = batch.dataset.capture;
            link.className = 'button';
            link.textContent = '撮影する';
            container.append(link);
        }
        const button = document.createElement('button');
        button.type = 'button';
        button.textContent = item.apply ? '保留に戻す' : missing && !completed ? '見つからない' : action;
        if (!completed) {
            const label = document.createElement('span');
            label.textContent = item.apply ? '完了時に' + action : '保留';
            container.append(label);
        }
        button.addEventListener('click', async () => {
            if (pendingChanges || bulkRunning || submitting) return;
            if (!missing && hasUnfinishedEdit(rows.get(item.id))) {
                message(byId('decision-error'), '先に修正した番号を保存してください。');
                return;
            }
            const body = new URLSearchParams({ difference, id: item.id, serial: item.serial, apply: item.apply ? '0' : '1' });
            if (completed) {
                if (!window.confirm(item.serial + ' を' + action + 'しますか？')) return;
                body.set('_token', token);
                const form = document.createElement('form');
                form.method = 'post';
                form.action = batch.dataset.adjust;
                for (const [name, value] of body) {
                    const input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = name;
                    input.value = value;
                    form.append(input);
                }
                document.body.append(form);
                form.submit();
                return;
            }
            pendingChanges++;
            button.disabled = true;
            updateBulkControls();
            message(byId('decision-error'), '');
            try {
                await request(batch.dataset.decision, 'PATCH', body);
                await refreshAfterChange();
            } catch (error) {
                message(byId('decision-error'), error.message || '対応を保存できませんでした。');
            } finally {
                button.disabled = false;
                pendingChanges--;
                updateBulkControls();
            }
        });
        container.append(button);
    }

    function renderMissing() {
        const key = JSON.stringify([state.missing_items, state.adjust_blocked]);
        if (key === missingKey) return;
        missingKey = key;
        missingList.replaceChildren(...state.missing_items.map(item => {
            const row = document.createElement('li');
            const serial = document.createElement('a');
            serial.href = item.history;
            serial.textContent = item.serial;
            const controls = document.createElement('div');
            controls.className = 'actions';
            renderDecision(controls, item, 'missing');
            row.append(serial, controls);
            return row;
        }));
    }

    function renderState() {
        if (submitting) return;
        renderCounts(batch, state);
        if (state.completed !== completed) {
            window.location.reload();
            return;
        }
        let photos;
        if (stocktake) {
            renderMissing();
            byId('review-items').hidden = !state.review;
            photos = state.photos;
        } else {
            const matching = state.photos.filter(photo => filter.value === 'all' || displayStatus(photo) === filter.value);
            photos = matching.filter((photo, index) => index < visibleCount || hasUnfinishedEdit(rows.get(photo.id)));
            empty.hidden = photos.length > 0;
            empty.textContent = {
                all: '認識が終わった写真がここに表示されます。',
                review: '要確認の結果はありません。',
                registered: readyLabel + 'の結果はありません。',
                received: '入荷済みの製品はありません。',
            }[filter.value];
            more.hidden = photos.length >= matching.length;
            toolbar.hidden = false;
        }
        const visible = new Set(photos.map(photo => photo.id));
        const available = new Set(state.photos.map(photo => photo.id));
        const focused = batch.contains(document.activeElement) ? document.activeElement : null;
        for (const [id, entry] of rows) {
            if (!visible.has(id)) {
                entry.row.remove();
                if (!available.has(id) || !hasUnfinishedEdit(entry)) rows.delete(id);
            }
        }
        function renderRow(target, photo, index) {
            const key = JSON.stringify([photo, state.adjust_blocked]);
            let entry = rows.get(photo.id);
            if (!entry) {
                entry = createRow(photo);
                rows.set(photo.id, entry);
            }
            if (entry.key !== key) {
                updateRow(entry, photo);
                entry.key = key;
            }
            const current = target.children[index];
            if (current !== entry.row) target.insertBefore(entry.row, current ?? null);
            return entry;
        }
        if (stocktake) {
            const groups = { matched: matchedList, extra: extraList, review: list };
            const positions = { matched: 0, extra: 0, review: 0 };
            for (const photo of photos) {
                const group = photo.match ?? 'review';
                renderRow(groups[group], photo, positions[group]++);
            }
        } else {
            displayedRows = photos.map((photo, index) => renderRow(list, photo, index));
        }
        if (focused?.isConnected && document.activeElement !== focused) focused.focus({ preventScroll: true });
        if (byId('progress')) byId('progress').value = state.matched;
        if (complete && inbound) {
            complete.form.hidden = filter.value === 'received';
            byId('delete-batch').hidden = state.received > 0;
            if (state.received) byId('delete-batch-dialog').close();
            complete.form.elements.revision.value = state.revision;
            const remaining = state.saved - state.received;
            complete.textContent = state.received ? '残りをまとめて入荷' : '入荷する';
            byId('complete-note').textContent = state.can_complete
                ? `写真と番号を確認し、${remaining}台を在庫台帳に追加します。`
                : state.pending ? '認識が終わるまでお待ちください。'
                : state.saved ? '空欄や重複している番号を修正してください。' : '製品を撮影してください。';
        } else if (complete) {
            if (!stocktake) byId('review-results').hidden = !state.review;
            if (dialog.open && dialog.querySelector('[name="revision"]').value !== state.revision) {
                dialog.close();
                message(byId('result-error'), '作業内容が変わりました。内容を再確認してください。');
            }
            byId('complete-note').textContent = stocktake
                ? (state.pending ? '読取中です。' : state.review ? '読取失敗・重複の写真は番号を修正するか削除してください。' : '')
                : state.blocked ? '棚卸しの完了後に出庫できます。'
                : state.pending || state.review ? '認識待ち・要確認の写真をすべて処理してください。'
                : !state.can_complete ? '製品を撮影してください。' : '';
            byId('confirm-complete').disabled = !state.can_complete;
        }
        updateBulkControls();
    }

    if (inbound) complete?.form.addEventListener('submit', event => {
        if (complete.disabled) {
            event.preventDefault();
            return;
        }
        submitting = true;
        complete.disabled = true;
    });

    if (dialog) complete.addEventListener('click', () => {
        dialog.querySelector('[name="revision"]').value = state.revision;
        if (stocktake) {
            const remove = state.missing_items.filter(item => item.apply).length;
            const add = state.photos.filter(photo => photo.apply).length;
            const held = state.missing + state.extra - remove - add;
            byId('decision-summary').textContent = `台帳に追加 ${add}台 ・ 在庫から除外 ${remove}台 ・ 保留 ${held}台`;
        } else {
            const serials = state.photos.map(photo => {
                const item = document.createElement('li');
                item.textContent = photo.serial;
                return item;
            });
            byId('confirm-serials').replaceChildren(...serials);
        }
        byId('confirm-complete').textContent = stocktake ? '棚卸しを完了'
            : 'この' + state.registered + '台を出庫する';
        dialog.showModal();
    });

    dialog?.querySelector('form').addEventListener('submit', event => {
        if (event.submitter !== byId('confirm-complete')) return;
        submitting = true;
        event.submitter.disabled = true;
    });

    function refresh() {
        if (submitting) return;
        if (stateRequest) return stateRequest;
        stateRequest = request(batch.dataset.state)
            .then(data => { state = data; renderState(); message(byId('result-error'), ''); })
            .catch(() => message(byId('result-error'), '結果を更新できませんでした。接続を確認してください。'))
            .finally(() => { stateRequest = undefined; });
        return stateRequest;
    }

    bulkButton?.addEventListener('click', async () => {
        if (filter.value !== 'review' || bulkRunning || pendingChanges || !displayedRows.length) return;
        const targets = displayedRows.map(entry => ({ entry, serial: entry.serial.value }));

        bulkRunning = true;
        const action = '登録';
        bulkStatus.textContent = action + '中です。';
        for (const entry of rows.values()) lockRow(entry, true);
        updateBulkControls();

        let registered = 0;
        try {
            // Submit in display order so duplicate numbers get a consistent result.
            for (const { entry, serial } of targets) {
                if (await register(entry, serial, true)) registered++;
            }
            const failed = targets.length - registered;
            bulkStatus.textContent = failed
                ? `${registered}件${action}しました。${failed}件は各行のメッセージを確認してください。`
                : `${registered}件${action}しました。`;
            await refreshAfterChange();
        } finally {
            bulkRunning = false;
            for (const entry of rows.values()) lockRow(entry, false);
            updateBulkControls();
        }
    });
    filter?.addEventListener('change', () => {
        visibleCount = pageSize;
        if (bulkStatus) bulkStatus.textContent = '';
        renderState();
    });
    for (const button of batch.querySelectorAll('[data-filter]')) {
        button.addEventListener('click', () => {
            if (!state || bulkRunning) return;
            filter.value = button.dataset.filter;
            filter.dispatchEvent(new Event('change'));
            filter.focus();
        });
    }
    more?.addEventListener('click', () => {
        visibleCount += pageSize;
        renderState();
    });
    window.addEventListener('pageshow', event => {
        if (!event.persisted) return;
        submitting = false;
        if (!bulkRunning && !pendingChanges) void refresh();
    });
    void refresh();
    if (!completed) setInterval(() => { if (!document.hidden && !bulkRunning && !pendingChanges) void refresh(); }, 2500);
}

const capture = byId('capture');
const batch = byId('batch');
const deleteBatch = byId('delete-batch');
const deleteBatchDialog = byId('delete-batch-dialog');
if (deleteBatch && typeof deleteBatchDialog?.showModal === 'function') {
    deleteBatch.addEventListener('click', () => deleteBatchDialog.showModal());
    deleteBatch.hidden = false;
}
if (capture) setupCapture(capture);
if (batch) setupResults(batch);
