// Public scoreboard live updates.
//
// One loop for every sport. The server still renders PRS, ELR, ALRHA and
// Royal Flush. This script refetches that HTML and swaps the board in
// place, so a TV or a phone does not need a manual reload.
//
// Filters, tabs and row expands are normal links (?division, ?tab, ?expand).
// A click updates the address bar and pulls the new board without a full
// navigation. With JavaScript off, those links still load the page.

const NAV_SELECTOR = 'a[data-sb-nav]';
const ROW_SELECTOR = '[data-sb-href]';

let root = null;
let timer = null;
let inFlight = false;
let queued = false;
let lastServerHtml = '';
let focusHref = null;
let listenersBound = false;

function boot() {
    const next = document.querySelector('[data-scoreboard-live]');
    if (!next) return;
    if (next === root) return;
    root = next;
    lastServerHtml = root.innerHTML;
    if (!listenersBound) {
        listenersBound = true;
        document.addEventListener('click', onClick);
        document.addEventListener('keydown', onKeydown);
        window.addEventListener('popstate', () => {
            focusHref = null;
            refresh();
        });
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible') {
                refresh();
            }
            schedule();
        });
    }
    schedule();
}

function pollMs() {
    const ms = Number(root?.dataset.pollMs);
    return Number.isFinite(ms) && ms >= 1000 ? ms : 5000;
}

function schedule() {
    clearTimeout(timer);
    timer = setTimeout(async () => {
        if (document.visibilityState !== 'hidden') {
            await refresh();
        }
        schedule();
    }, pollMs());
}

function onClick(event) {
    if (!root || event.defaultPrevented || event.button !== 0) return;
    if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;

    const link = event.target.closest(NAV_SELECTOR);
    if (link && root.contains(link) && link.target !== '_blank') {
        event.preventDefault();
        focusHref = link.href;
        go(link.href);
        return;
    }

    if (event.target.closest('a[href], button, input, select, textarea, label, [data-sb-stop]')) {
        return;
    }

    const row = event.target.closest(ROW_SELECTOR);
    if (!row || !root.contains(row) || !row.dataset.sbHref) return;
    event.preventDefault();
    go(row.dataset.sbHref);
}

function onKeydown(event) {
    if (!root || (event.key !== 'Enter' && event.key !== ' ')) return;
    const row = event.target.closest(ROW_SELECTOR);
    if (!row || row !== event.target || !root.contains(row) || !row.dataset.sbHref) return;
    event.preventDefault();
    go(row.dataset.sbHref);
}

function go(href) {
    const url = new URL(href, window.location.origin);
    if (url.origin !== window.location.origin) {
        window.location.href = url.toString();
        return;
    }
    const next = url.pathname + url.search + url.hash;
    const here = window.location.pathname + window.location.search + window.location.hash;
    if (next !== here) {
        history.pushState({}, '', next);
    }
    refresh();
}

function snapshotAlpine(el) {
    if (!window.Alpine) return [];
    return [...el.querySelectorAll('[x-data]')].map((node) => {
        const state = {};
        try {
            const data = window.Alpine.$data(node);
            for (const key of Object.keys(data)) {
                const value = data[key];
                if (value == null || typeof value === 'string' || typeof value === 'number' || typeof value === 'boolean') {
                    state[key] = value;
                }
            }
        } catch {
            // A node can lose its Alpine scope mid-swap. Skip it.
        }
        return state;
    });
}

function restoreAlpine(el, snapshot) {
    if (!window.Alpine || !snapshot.length) return;
    const nodes = [...el.querySelectorAll('[x-data]')];
    nodes.forEach((node, index) => {
        const state = snapshot[index];
        if (!state) return;
        try {
            const data = window.Alpine.$data(node);
            for (const [key, value] of Object.entries(state)) {
                if (key in data) data[key] = value;
            }
        } catch {
            // Same as snapshot: a missing scope should not stop the board.
        }
    });
}

function snapshotScroll(el) {
    return [...el.querySelectorAll('.overflow-x-auto, .overflow-y-auto')].map((node) => ({
        left: node.scrollLeft,
        top: node.scrollTop,
    }));
}

function restoreScroll(el, saved, winX, winY) {
    const nodes = [...el.querySelectorAll('.overflow-x-auto, .overflow-y-auto')];
    nodes.forEach((node, index) => {
        const prev = saved[index];
        if (!prev) return;
        node.scrollLeft = prev.left;
        node.scrollTop = prev.top;
    });
    window.scrollTo(winX, winY);
}

function patchChrome(doc) {
    const nextClock = doc.querySelector('[data-scoreboard-clock]');
    const clock = document.querySelector('[data-scoreboard-clock]');
    if (nextClock && clock) clock.textContent = nextClock.textContent;

    const nextProgress = doc.querySelector('[data-scoreboard-progress]');
    const progress = document.querySelector('[data-scoreboard-progress]');
    if (nextProgress && progress && nextProgress.innerHTML !== progress.innerHTML) {
        progress.innerHTML = nextProgress.innerHTML;
    }

    const nextRoot = doc.querySelector('[data-scoreboard-live]');
    if (nextRoot?.dataset.pollMs && root) {
        root.dataset.pollMs = nextRoot.dataset.pollMs;
    }
}

function restoreFocus() {
    if (!focusHref || !root) return;
    const wanted = focusHref;
    focusHref = null;
    const match = [...root.querySelectorAll(NAV_SELECTOR)].find((link) => link.href === wanted);
    match?.focus({ preventScroll: true });
}

async function refresh() {
    if (!root) return;
    if (inFlight) {
        queued = true;
        return;
    }
    if (typeof navigator !== 'undefined' && navigator.onLine === false) return;

    inFlight = true;
    try {
        const url = new URL(window.location.href);
        url.searchParams.set('fragment', '1');
        const res = await fetch(url.toString(), {
            headers: {
                Accept: 'text/html',
                'X-Requested-With': 'XMLHttpRequest',
            },
            cache: 'no-store',
            credentials: 'same-origin',
        });
        if (res.redirected) {
            window.location.reload();
            return;
        }
        if (!res.ok) return;

        const html = await res.text();
        const doc = new DOMParser().parseFromString(html, 'text/html');
        const next = doc.querySelector('[data-scoreboard-live]');
        if (!next) return;

        patchChrome(doc);

        if (next.innerHTML === lastServerHtml) {
            restoreFocus();
            return;
        }

        const alpine = snapshotAlpine(root);
        const scrolls = snapshotScroll(root);
        const winX = window.scrollX;
        const winY = window.scrollY;

        if (window.Alpine?.destroyTree) {
            try {
                window.Alpine.destroyTree(root);
            } catch {
                // Replacing the HTML drops the old tree either way.
            }
        }

        root.innerHTML = next.innerHTML;
        lastServerHtml = next.innerHTML;

        if (window.Alpine?.initTree) {
            window.Alpine.initTree(root);
            restoreAlpine(root, alpine);
        }

        restoreScroll(root, scrolls, winX, winY);
        restoreFocus();
    } catch {
        // Keep the last good board on screen. The next tick tries again.
    } finally {
        inFlight = false;
        if (queued) {
            queued = false;
            refresh();
        }
    }
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
} else {
    boot();
}
document.addEventListener('livewire:navigated', boot);
