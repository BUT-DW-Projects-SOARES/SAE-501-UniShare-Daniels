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
    window.addEventListener('scroll', update, { passive: true, signal });
    window.addEventListener('resize', update, { signal });
    signal.addEventListener(
        'abort',
        () => {
            resize.disconnect();
            page.classList.remove('has-page-scrollbar');
        },
        { once: true },
    );
}
