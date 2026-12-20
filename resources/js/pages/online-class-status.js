export function init() {
    const message = document.querySelector('[data-online-refresh-message]');
    let busy = false;
    let stopped = false;
    async function refresh() {
        if (busy || stopped || document.hidden) return;
        busy = true;
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 8000);
        try {
            const response = await fetch(location.href, { credentials: 'same-origin', cache: 'no-store', signal: controller.signal });
            if (response.redirected || response.status === 401 || response.status === 403) {
                stopped = true;
                if (message) message.textContent = 'Session or access changed. Reload this page.';
                return;
            }
            if (!response.ok) throw new Error('Refresh failed');
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            for (const region of document.querySelectorAll('[data-online-refresh]')) {
                const replacement = page.getElementById(region.id);
                if (replacement && region.innerHTML !== replacement.innerHTML) region.innerHTML = replacement.innerHTML;
            }
            if (message) message.textContent = 'Class status updates every 10 seconds.';
        } catch {
            if (message) message.textContent = 'Status update unavailable. Retrying; reload for the latest class status.';
        } finally {
            clearTimeout(timeout);
            busy = false;
        }
    }
    let timer = setInterval(refresh, 10000);
    document.addEventListener('visibilitychange', refresh);
    window.addEventListener('pageshow', event => {
        if (event.persisted && stopped) {
            stopped = false;
            timer = setInterval(refresh, 10000);
            refresh();
        }
    });
    window.addEventListener('pagehide', () => { stopped = true; clearInterval(timer); }, {});
}
