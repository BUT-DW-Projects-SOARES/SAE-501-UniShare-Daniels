const inlineSummary = 'details:not(#date-options, .calendar-period, .site-search, .footer-share) > summary';

export function initDisclosures(signal) {
    const running = new Map();
    const reducedMotion = matchMedia('(prefers-reduced-motion: reduce)');

    for (const summary of document.querySelectorAll(`${inlineSummary}:not(.outline)`)) {
        if (summary.querySelector('.disclosure-marker')) continue;
        const marker = document.createElement('span');
        const icon = document.createElement('span');
        marker.className = 'interface-icon disclosure-marker';
        marker.setAttribute('aria-hidden', 'true');
        icon.className = 'us us-angle-right';
        marker.append(icon);
        summary.prepend(marker);
        summary.classList.add('has-disclosure-marker');
    }

    function settle(details, transition) {
        if (running.get(details) !== transition) return;
        running.delete(details);
        details.open = transition.open;
        details.classList.remove('is-disclosure-animating', 'is-disclosure-closing');
        transition.animation.cancel();
    }

    function settleAll() {
        for (const [details, transition] of running) settle(details, transition);
    }

    document.addEventListener(
        'click',
        (event) => {
            const summary = event.target.closest?.(inlineSummary);
            const details = summary?.parentElement;
            if (!details?.animate || event.defaultPrevented || reducedMotion.matches) return;
            if (event.target.closest('a, button, input, select, textarea, label')) return;
            event.preventDefault();

            const previous = running.get(details);
            const open = !(previous?.open ?? details.open);
            const start = details.getBoundingClientRect().height;
            previous?.animation.cancel();
            running.delete(details);
            details.classList.remove('is-disclosure-animating', 'is-disclosure-closing');
            details.open = open;
            const end = details.getBoundingClientRect().height;
            if (start === end) return;

            // Le contenu reste ouvert pendant la fermeture pour accompagner le déplacement de la page.
            details.open = true;
            details.classList.add('is-disclosure-animating');
            details.classList.toggle('is-disclosure-closing', !open);
            const animation = details.animate(
                { height: [`${start}px`, `${end}px`] },
                { duration: 220, easing: 'ease-in-out', fill: 'forwards' },
            );
            const transition = { open, animation };
            running.set(details, transition);
            animation.addEventListener('finish', () => settle(details, transition), { once: true });
        },
        { signal },
    );
    const contacts = document.querySelectorAll('.trip-card-contact');
    for (const contact of contacts) {
        contact.addEventListener(
            'toggle',
            () => {
                if (!contact.open) contact.querySelector('form').reset();
            },
            { signal },
        );
    }
    document.addEventListener(
        'turbo:before-cache',
        () => {
            settleAll();
            for (const contact of contacts) {
                contact.open = false;
                contact.querySelector('form').reset();
            }
        },
        { signal },
    );
    reducedMotion.addEventListener('change', settleAll, { signal });
    signal.addEventListener('abort', settleAll, { once: true });
}
