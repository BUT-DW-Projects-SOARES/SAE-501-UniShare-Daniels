export function initCarousels(signal) {
    measureRideHeader(signal);
    initCalendarCarousel('calendar-rides-list', 'ride-carousel', signal);
    initCalendarCarousel('presence-colleagues-list', 'presence-carousel', signal);
}

function measureRideHeader(signal) {
    const panel = document.querySelector('.ride-panel');
    const header = panel?.querySelector('.ride-header');
    if (!header || typeof ResizeObserver === 'undefined') return;

    const measure = () => panel.style.setProperty('--ride-header-height', header.getBoundingClientRect().height + 'px');
    const observer = new ResizeObserver(measure);
    measure();
    observer.observe(header);
    signal?.addEventListener('abort', () => observer.disconnect(), { once: true });
}

function initCalendarCarousel(listId, controlsId, signal) {
    const list = document.getElementById(listId);
    const previous = document.getElementById(controlsId + '-prev');
    const next = document.getElementById(controlsId + '-next');
    const position = document.getElementById(controlsId + '-position');
    if (!list || !previous || !next) return;

    const cards = [...list.children];

    function updateControls() {
        const maximum = list.scrollWidth - list.clientWidth;
        previous.setAttribute('aria-disabled', String(list.scrollLeft <= 1));
        next.setAttribute('aria-disabled', String(list.scrollLeft >= maximum - 1));
        if (!position) return;

        const percent = maximum > 0 ? (100 * list.scrollLeft) / maximum : 0;
        position.value = String(percent);
        position.setAttribute('aria-valuetext', Math.round(percent) + ' %');
        position.style.setProperty('--carousel-thumb-width', (100 * list.clientWidth) / (list.scrollWidth || 1) + '%');
    }

    position?.addEventListener(
        'input',
        () => {
            const maximum = list.scrollWidth - list.clientWidth;
            list.scrollTo({ left: (position.valueAsNumber * maximum) / 100, behavior: 'instant' });
        },
        { signal },
    );

    const reducedMotion = matchMedia('(prefers-reduced-motion: reduce)');
    function move(button, direction) {
        if (button.getAttribute('aria-disabled') === 'true') return;

        const start = cards[0].offsetLeft;
        const nextColumn = cards.find((card) => card.offsetLeft > start);
        if (!nextColumn) return;
        const distance = nextColumn.offsetLeft - start;
        list.scrollBy({ left: direction * distance, behavior: reducedMotion.matches ? 'instant' : 'smooth' });
    }

    previous.addEventListener('click', () => move(previous, -1), { signal });
    next.addEventListener('click', () => move(next, 1), { signal });
    list.addEventListener('scroll', updateControls, { passive: true, signal });
    window.addEventListener('resize', updateControls, { signal });
    updateControls();
}
