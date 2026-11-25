export function initShell(signal) {
    const find = (id) => document.getElementById(id);

    // Turbo remplace le corps de page avec la couleur choisie.
    document.documentElement.style.setProperty(
        '--viewport-accent',
        document.body.style.getPropertyValue('--app-accent'),
    );

    const menu = find('menu-toggle');
    const close = find('close-menu');
    const shell = find('app-shell');
    const nav = find('main-nav');
    const sidebar = nav.closest('.sidebar');
    function setMenu(open) {
        shell.classList.toggle('sidebar-collapsed', !open);
        sidebar.inert = !open;
        sidebar.setAttribute('aria-hidden', String(!open));
        menu.setAttribute('aria-expanded', String(open));
        close.inert = !open;
    }
    function closeMenu() {
        setMenu(false);
        menu.focus({ preventScroll: true });
    }
    menu.addEventListener(
        'click',
        () => {
            setMenu(true);
            close.focus({ preventScroll: true });
        },
        { signal },
    );
    close.addEventListener('click', closeMenu, { signal });
    find('menu-backdrop').addEventListener('click', closeMenu, { signal });
    sidebar.addEventListener(
        'click',
        (event) => {
            if (event.target.closest('a')?.href === location.href) closeMenu();
        },
        { signal },
    );
    shell.addEventListener(
        'keydown',
        (event) => {
            if (event.key === 'Escape' && !sidebar.inert) closeMenu();
            if (event.key === 'Tab' && !sidebar.inert) {
                const last = [...nav.querySelectorAll('a[href], button:not([disabled])')].at(-1);
                if (event.shiftKey && document.activeElement === close) {
                    event.preventDefault();
                    last.focus();
                } else if (!event.shiftKey && document.activeElement === last) {
                    event.preventDefault();
                    close.focus();
                }
            }
        },
        { signal },
    );
    const desktop = matchMedia('(min-width: 900px)');
    desktop.addEventListener('change', () => setMenu(false), { signal });
    setMenu(false);

    const accountToggle = find('mobile-account-toggle');
    const accountDialog = find('mobile-account-dialog');
    if (accountToggle && accountDialog) {
        accountToggle.addEventListener('click', () => accountDialog.showModal(), { signal });
        accountDialog.addEventListener(
            'click',
            (event) => {
                if (event.target === accountDialog) accountDialog.close();
            },
            { signal },
        );
        // Close the mobile dialog before caching the page or switching to desktop.
        document.addEventListener('turbo:before-cache', () => accountDialog.close(), { signal });
        desktop.addEventListener(
            'change',
            () => {
                if (desktop.matches) accountDialog.close();
            },
            { signal },
        );
    }

    shell.querySelectorAll('.site-search').forEach((search) => {
        function focusSearch() {
            if (search.open) search.querySelector('input').focus({ preventScroll: true });
        }
        search.addEventListener('toggle', focusSearch, { signal });
        focusSearch();
        search.addEventListener(
            'keydown',
            (event) => {
                if (event.key === 'Escape' && search.open) {
                    search.open = false;
                    search.querySelector('summary').focus();
                }
            },
            { signal },
        );
    });

    document.addEventListener(
        'click',
        (event) => {
            shell.querySelectorAll('.site-search[open]').forEach((search) => {
                if (!search.contains(event.target)) search.open = false;
            });
        },
        { signal },
    );

    const share = find('share-page');
    if (share) {
        const shareUrl = find('share-url');
        const shareStatus = find('share-status');
        share.addEventListener(
            'toggle',
            () => {
                if (share.open) shareUrl.value = location.href;
                shareStatus.textContent = '';
            },
            { signal },
        );
        find('copy-share-url').addEventListener(
            'click',
            async () => {
                shareUrl.value = location.href;
                try {
                    await navigator.clipboard.writeText(shareUrl.value);
                    shareStatus.textContent = 'Lien copié.';
                } catch {
                    shareUrl.select();
                    shareStatus.textContent = 'Lien sélectionné. Vous pouvez le copier.';
                }
            },
            { signal },
        );
    }
    const backToTop = find('back-to-top');
    const topbar = shell.querySelector('.topbar');
    function updateBackToTop() {
        const visible = topbar.getBoundingClientRect().bottom <= 0;
        shell.classList.toggle('header-scrolled', visible);
        backToTop.inert = !visible;
        backToTop.setAttribute('aria-hidden', String(!visible));
    }
    window.addEventListener('scroll', updateBackToTop, { passive: true, signal });
    window.addEventListener('resize', updateBackToTop, { signal });
    updateBackToTop();
    backToTop.addEventListener(
        'click',
        () => {
            const focusTarget = menu.offsetWidth ? menu : topbar;
            focusTarget.focus({ preventScroll: true });
            window.scrollTo({ top: 0, behavior: 'instant' });
        },
        { signal },
    );
}
