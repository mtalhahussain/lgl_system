export function init(config) {
    const status = config.querySelector('[data-attendance-status]');
    let pending = false;
    let stopped = false;

    async function refresh() {
        if (document.hidden || pending || stopped) return;
        pending = true;
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 15000);
        try {
            const response = await fetch(config.dataset.refreshUrl, {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { Accept: 'text/html' },
                signal: controller.signal,
            });
            if (response.redirected || [401, 403, 419].includes(response.status)) {
                stopped = true;
                throw new Error('session');
            }
            if (!response.ok) throw new Error('request');
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const selectors = ['[data-attendance-kpis]', '[data-attendance-table]'];
            if (!selectors.every(selector => page.querySelector(selector))) throw new Error('page');
            for (const selector of selectors) {
                const target = document.querySelector(selector);
                const source = page.querySelector(selector);
                const expanded = new Set([...target.querySelectorAll('.collapse.show')].map(node => node.id));
                for (const node of source.querySelectorAll('.collapse')) {
                    if (expanded.has(node.id)) {
                        node.classList.add('show');
                        source.querySelector(`[aria-controls="${node.id}"]`)?.setAttribute('aria-expanded', 'true');
                    }
                }
                // Leave unchanged markup in place to preserve keyboard focus and open details.
                if (target.innerHTML !== source.innerHTML) target.replaceChildren(...source.childNodes);
            }
            status.textContent = `Updated ${new Date().toLocaleTimeString([], { hour12: true })} · Updates every 10 seconds.`;
        } catch {
            status.textContent = stopped
                ? 'Session or access changed. Reload to continue.'
                : 'Updates interrupted. Retrying automatically; displayed data may be out of date.';
        } finally {
            clearTimeout(timeout);
            pending = false;
        }
    }

    setInterval(refresh, 10000);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) refresh();
    });
}
