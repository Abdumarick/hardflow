(() => {
    const dialog = document.getElementById('document-preview');
    if (!dialog?.showModal) return;
    const menu = dialog.querySelector('.preview-menu');
    const body = dialog.querySelector('.preview-body');
    const loading = dialog.querySelector('[role=status]');
    const title = dialog.querySelector('strong');
    const fallback = title.textContent;
    let frame;

    function openDocument(url) {
        frame?.remove();
        loading.hidden = false;
        title.textContent = fallback;
        frame = document.createElement('iframe');
        frame.name = 'hardflow-sales-preview';
        frame.title = fallback;
        frame.addEventListener('load', event => {
            if (event.target !== frame) return;
            const page = frame.contentDocument;
            if (page?.URL === 'about:blank') return;
            loading.hidden = true;
            title.textContent = page?.title || fallback;
            frame.title = title.textContent;
            page?.addEventListener('keydown', e => {
                if (e.key === 'Escape' && !page.querySelector('dialog[open]')) {
                    e.preventDefault();
                    dialog.close();
                }
            });
        });
        if (url) frame.src = url;
        body.append(frame);
        if (!dialog.open) dialog.showModal();
        for (const link of menu.querySelectorAll('a')) {
            if (link.href === url) link.setAttribute('aria-current', 'page');
            else link.removeAttribute('aria-current');
        }
    }

    document.addEventListener('click', event => {
        const link = event.target.closest('a[data-sales-document], a[data-print-options]');
        if (!link || event.defaultPrevented || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        if (link.hasAttribute('data-print-options')) {
            menu.replaceChildren(link.nextElementSibling.content.cloneNode(true));
            openDocument(menu.querySelector('a').href);
        } else {
            openDocument(link.href);
        }
    });

    // Submit the existing cart form directly into the frame, keeping all Alpine state on the till.
    document.getElementById('cart-review')?.addEventListener('submit', event => {
        if (event.defaultPrevented) return;
        openDocument();
        event.currentTarget.target = frame.name;
    });
    dialog.querySelector('button').addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', () => {
        frame?.remove();
        frame = null;
        menu.replaceChildren();
    });
    window.addEventListener('message', event => {
        if (frame && event.origin === location.origin && event.source === frame.contentWindow
            && event.data === 'hardflow:review-complete') dialog.close();
    });
})();
