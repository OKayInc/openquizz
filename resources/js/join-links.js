import { qrcodegen } from './vendor/qrcodegen';

const svgNamespace = 'http://www.w3.org/2000/svg';

function localUrl(value) {
    if (!value) return null;
    try {
        const url = new URL(value, window.location.origin);
        return url.origin === window.location.origin && ['https:', 'http:'].includes(url.protocol) ? url.href : null;
    } catch {
        return null;
    }
}

export function createJoinQr(value, title = 'Join this trivia event') {
    const qr = qrcodegen.QrCode.encodeText(value, qrcodegen.QrCode.Ecc.MEDIUM);
    const border = 4;
    const size = qr.size + border * 2;
    const svg = document.createElementNS(svgNamespace, 'svg');
    svg.setAttribute('xmlns', svgNamespace);
    svg.setAttribute('viewBox', `0 0 ${size} ${size}`);
    svg.setAttribute('role', 'img');
    svg.setAttribute('aria-label', title);
    svg.setAttribute('shape-rendering', 'crispEdges');
    const background = document.createElementNS(svgNamespace, 'rect');
    background.setAttribute('width', String(size));
    background.setAttribute('height', String(size));
    background.setAttribute('fill', '#fff');
    svg.append(background);
    const path = document.createElementNS(svgNamespace, 'path');
    const cells = [];
    for (let y = 0; y < qr.size; y += 1) {
        for (let x = 0; x < qr.size; x += 1) {
            if (qr.getModule(x, y)) cells.push(`M${x + border},${y + border}h1v1h-1z`);
        }
    }
    path.setAttribute('d', cells.join(''));
    path.setAttribute('fill', '#000');
    svg.append(path);
    return svg;
}

export function setShareLink(card, value, title) {
    if (!card) return;
    const url = localUrl(value);
    const input = card.querySelector('[data-share-input]');
    const picture = card.querySelector('[data-share-qr]');
    const heading = card.querySelector('[data-share-title]');
    if (title) {
        card.dataset.shareTitle = title;
        if (heading) heading.textContent = title;
    }
    if (input) input.value = url ?? '';
    const printedUrl = card.querySelector('[data-share-print-url]');
    if (printedUrl) printedUrl.textContent = url ?? '';
    if (card.dataset.renderedUrl !== (url ?? '')) {
        card.dataset.shareUrl = url ?? '';
        card.dataset.renderedUrl = url ?? '';
        picture?.replaceChildren();
        if (url && picture) {
            try {
                picture.append(createJoinQr(url, card.dataset.shareTitle));
            } catch {
                card.querySelector('[data-share-feedback]').textContent = 'The link is ready to copy. Its QR code could not be generated.';
            }
        }
    }
    const hasQr = Boolean(picture?.querySelector('svg'));
    card.querySelector('[data-share-tools]').hidden = !url;
    card.querySelector('[data-share-qr-caption]').hidden = !hasQr;
    card.querySelector('[data-share-download]').disabled = !hasQr;
    card.querySelector('[data-share-print]').disabled = !hasQr;
}

export function initializeJoinLinks(root = document) {
    for (const card of root.querySelectorAll('[data-share-url]')) {
        if (card.dataset.shareInitialized === 'true') continue;
        card.dataset.shareInitialized = 'true';
        setShareLink(card, card.dataset.shareUrl, card.dataset.shareTitle);
        const input = card.querySelector('[data-share-input]');
        const feedback = card.querySelector('[data-share-feedback]');
        input?.addEventListener('click', () => input.select());
        card.querySelector('[data-share-copy]').addEventListener('click', async () => {
            const url = localUrl(input.value);
            if (!url) return;
            try {
                await navigator.clipboard.writeText(url);
                feedback.textContent = 'Join link copied.';
            } catch {
                input.focus();
                input.select();
                feedback.textContent = 'The link is selected. Copy it using your keyboard or your phone’s text menu.';
            }
        });
        card.querySelector('[data-share-download]').addEventListener('click', () => {
            const svg = card.querySelector('[data-share-qr] svg');
            if (!svg) return;
            const blob = new Blob([new XMLSerializer().serializeToString(svg)], { type: 'image/svg+xml' });
            const href = URL.createObjectURL(blob);
            const link = document.createElement('a');
            link.href = href;
            link.download = 'trivia-join-qr.svg';
            document.body.append(link);
            link.click();
            link.remove();
            setTimeout(() => URL.revokeObjectURL(href), 1000);
        });
        card.querySelector('[data-share-print]').addEventListener('click', () => {
            if (!card.querySelector('[data-share-qr] svg')) return;
            document.querySelectorAll('.printing-share').forEach((element) => element.classList.remove('printing-share'));
            card.classList.add('printing-share');
            document.body.classList.add('printing-join-link');
            window.print();
        });
    }
}

window.addEventListener('afterprint', () => {
    document.body.classList.remove('printing-join-link');
    document.querySelectorAll('.printing-share').forEach((element) => element.classList.remove('printing-share'));
});

initializeJoinLinks();
