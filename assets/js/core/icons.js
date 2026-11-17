export function normalizeIcons(root) {
    if (!root.isConnected) return;
    const context = document.createElement('canvas').getContext('2d');
    if (!context) return;
    root.querySelectorAll('.interface-icon .us:not(.normalized-symbol)').forEach((icon) => {
        const style = getComputedStyle(icon, '::before');
        const glyph = style.content.replace(/^["']|["']$/g, '');
        if (!glyph || glyph === 'none') return;
        context.font = `20px ${style.fontFamily}`;
        const metrics = context.measureText(glyph);
        const width = metrics.actualBoundingBoxLeft + metrics.actualBoundingBoxRight;
        const height = metrics.actualBoundingBoxAscent + metrics.actualBoundingBoxDescent;
        if (!(width > 0 && height > 0)) return;
        const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        svg.setAttribute(
            'viewBox',
            `${-metrics.actualBoundingBoxLeft} ${-metrics.actualBoundingBoxAscent} ${width} ${height}`,
        );
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('focusable', 'false');
        const text = document.createElementNS(svg.namespaceURI, 'text');
        text.style.fontFamily = style.fontFamily;
        text.style.fontSize = '20px';
        text.setAttribute('fill', 'currentColor');
        text.textContent = glyph;
        svg.append(text);
        icon.replaceChildren(svg);
        icon.classList.add('normalized-symbol');
    });
}
