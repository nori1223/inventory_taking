const filters = document.querySelector('#ledger-filters');
const serial = filters.elements.serial;
let timer;
let pending;

async function refreshResults() {
    const url = new URL(filters.action);
    url.search = new URLSearchParams(new FormData(filters));
    pending = new AbortController();
    const { signal } = pending;

    try {
        const response = await fetch(url, {
            headers: { 'X-Ledger-Results': '1' },
            signal,
        });
        if (!response.ok || response.redirected) {
            window.location.assign(url);
            return;
        }

        const fragment = document.createElement('template');
        fragment.innerHTML = await response.text();
        if (signal.aborted) return;
        document.querySelector('#ledger-results').replaceWith(fragment.content.firstElementChild);
        history.replaceState(history.state, '', url);
    } catch (error) {
        if (!signal.aborted) window.location.assign(url);
    }
}

function scheduleRefresh(delay) {
    clearTimeout(timer);
    pending?.abort();
    timer = setTimeout(refreshResults, delay);
}

filters.addEventListener('change', event => {
    if (event.target !== serial) scheduleRefresh(0);
});
serial.addEventListener('input', event => {
    if (!event.isComposing) scheduleRefresh(300);
});
serial.addEventListener('compositionstart', () => {
    clearTimeout(timer);
    pending?.abort();
});
serial.addEventListener('compositionend', () => scheduleRefresh(300));
filters.addEventListener('submit', event => {
    event.preventDefault();
    scheduleRefresh(0);
});
