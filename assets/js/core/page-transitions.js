export function configurePageTransitions() {
    let renderedPath = window.location.pathname;

    document.addEventListener('turbo:visit', ({ detail }) => {
        const transition = document.querySelector('meta[name="view-transition"]');
        if (!transition) return;

        const targetPath = new URL(detail.url, window.location.href).pathname;
        transition.content = targetPath === renderedPath ? 'none' : 'same-origin';
    });

    document.addEventListener('turbo:render', () => {
        renderedPath = window.location.pathname;
    });
}
