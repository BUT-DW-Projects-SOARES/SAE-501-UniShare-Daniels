export function initPageScrollbar(signal) {
    const page = document.documentElement;
    // Turbo remplace le corps de page avec la couleur choisie.
    page.style.setProperty('--viewport-accent', document.body.style.getPropertyValue('--app-accent'));

    const scrollbar = document.getElementById('page-scrollbar');
    if (!scrollbar || typeof ResizeObserver !== 'function') return;

    const root = document.scrollingElement;
    function update() {
        const height = root.clientHeight;
        const maximum = Math.max(0, root.scrollHeight - height);
        scrollbar.hidden = maximum === 0;
        scrollbar.max = String(maximum);
        scrollbar.value = String(root.scrollTop);
        scrollbar.style.setProperty(
            '--scrollbar-thumb-height',
            `${Math.min(height, Math.max(32, (height * height) / (root.scrollHeight || 1)))}px`,
        );
    }

    const resize = new ResizeObserver(update);
    resize.observe(document.body);
    page.classList.add('has-page-scrollbar');
    update();
    scrollbar.addEventListener('input', () => window.scrollTo({ top: scrollbar.valueAsNumber, behavior: 'instant' }), {
        signal,
    });
    const touch = window.matchMedia?.('(pointer: coarse)');
    let fadeTimer;
    window.addEventListener(
        'scroll',
        () => {
            update();
            if (!touch?.matches) return;

            scrollbar.setAttribute('data-scrolling', '');
            window.clearTimeout(fadeTimer);
            fadeTimer = window.setTimeout(() => scrollbar.removeAttribute('data-scrolling'), 900);
        },
        { passive: true, signal },
    );
    window.addEventListener('resize', update, { signal });
    signal.addEventListener(
        'abort',
        () => {
            window.clearTimeout(fadeTimer);
            resize.disconnect();
            page.classList.remove('has-page-scrollbar');
        },
        { once: true },
    );
}

export function preservePageScroll(navigator) {
    document.addEventListener('turbo:before-render', ({ detail }) => {
        const visit = navigator.currentVisit;
        if (
            !visit ||
            visit.action === 'restore' ||
            visit.location.hash ||
            visit.location.pathname !== visit.referrer?.pathname
        )
            return;

        const top = window.scrollY;
        const { render } = detail;
        // Indique à Turbo que le rendu prend déjà en charge le défilement.
        visit.scrolled = true;
        detail.render = async (currentBody, newBody) => {
            await render(currentBody, newBody);
            if (window.scrollY !== top) window.scrollTo({ top, behavior: 'instant' });
        };
    });
}
