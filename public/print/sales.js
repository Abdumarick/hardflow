(() => {
    const byId = id => document.getElementById(id);
    const paper = byId('paper');
    const print = byId('print-action');
    const download = byId('download-action');
    const collection = byId('collection-data');
    const picks = [...document.querySelectorAll('.pick')];
    const all = byId('select-all');
    const selected = () => picks.filter(pick => pick.checked);
    const money = new Intl.NumberFormat('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

    function layout() {
        document.body.dataset.paper = paper.value;
        byId('paper-rule').textContent = paper.value === 'thermal'
            ? '@page { size: auto; margin: 3mm }'
            : '@page { size: A4; margin: 9mm }';
    }

    function updateSelection() {
        if (!all) return;
        const count = selected().length;
        byId('count').textContent = count;
        print.disabled = download.disabled = !count;
        all.checked = count === picks.length;
        all.indeterminate = !!count && !all.checked;
        const subset = document.querySelector('.subset');
        subset.hidden = all.checked && subset.dataset.partial !== '1';
        let net = 0;
        let discount = 0;
        for (const pick of picks) {
            const row = document.querySelector('[data-choice="' + pick.dataset.index + '"]');
            row.hidden = !pick.checked;
            if (!collection && pick.checked) {
                net += Math.round(Number(row.dataset.net) * 100);
                discount += Math.round(Number(row.dataset.discount) * 100);
            }
        }
        if (!collection) {
            const sums = { gross: net + discount, discount, net };
            document.querySelectorAll('.order [data-sum]').forEach(el => {
                el.textContent = money.format(sums[el.dataset.sum] / 100);
            });
        }
    }

    function drawQR(link) {
        const qr = new HardFlowQR(0, 0);
        qr.addData(link.href);
        qr.make();
        const size = qr.getModuleCount();
        const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        const path = document.createElementNS(svg.namespaceURI, 'path');
        svg.setAttribute('viewBox', [-4, -4, size + 8, size + 8].join(' '));
        svg.setAttribute('shape-rendering', 'crispEdges');
        let modules = '';
        for (let y = 0; y < size; y++) {
            for (let x = 0; x < size; x++) {
                if (qr.isDark(y, x)) modules += 'M' + x + ' ' + y + 'h1v1h-1z';
            }
        }
        path.setAttribute('d', modules);
        svg.append(path);
        link.append(svg);
    }

    paper.addEventListener('change', layout);
    all?.addEventListener('change', () => {
        picks.forEach(pick => pick.checked = all.checked);
        updateSelection();
    });
    picks.forEach(pick => pick.addEventListener('change', updateSelection));
    layout();
    updateSelection();

    const confirmReview = byId('review-confirm');
    if (confirmReview && 'BroadcastChannel' in window) {
        // The browser also sends afterprint on cancellation. Confirm before updating the cart.
        let stamps = [];
        window.addEventListener('beforeprint', () => {
            stamps = selected().map(pick => pick.dataset.stamp);
        });
        window.addEventListener('afterprint', () => {
            if (!stamps.length || confirmReview.open) return;
            byId('review-count').textContent = stamps.length;
            confirmReview.showModal();
        });
        byId('review-no').addEventListener('click', () => confirmReview.close());
        byId('review-yes').addEventListener('click', () => {
            const channel = new BroadcastChannel('cart-review-' + confirmReview.dataset.review);
            channel.postMessage(stamps);
            channel.close();
            confirmReview.close();
            if (window.parent === window) window.close();
            else window.parent.postMessage('hardflow:review-complete', location.origin);
        });
    }

    function preview() {
        byId('preview-label').hidden = false;
        byId('reprint').hidden = true;
    }

    if (collection) window.addEventListener('afterprint', preview);
    async function output(pdf) {
        if (!pdf && !collection) return window.print();
        const controls = [print, download, paper, all, ...picks].filter(Boolean);
        controls.forEach(el => el.disabled = true);
        byId('error').hidden = true;
        try {
            const body = {paper: paper.value};
            if (collection) {
                Object.assign(body, {
                    reference: collection.dataset.reference,
                    release: collection.dataset.release || null,
                    completed: collection.dataset.completed === '1',
                    items: selected().map(item => Number(item.value)),
                });
            } else if (all) {
                Object.assign(body, JSON.parse(download.dataset.cart), {
                    selected: selected().map(item => Number(item.dataset.index)),
                });
            }
            if (pdf) body.download = true;
            const response = await fetch(pdf ? download.dataset.url : collection.dataset.url, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                },
                body: JSON.stringify(body),
            });
            if (!response.ok) throw new Error();
            if (pdf) {
                if (!response.headers.get('Content-Type')?.includes('application/pdf')) throw new Error();
                const url = URL.createObjectURL(await response.blob());
                const link = document.createElement('a');
                link.href = url;
                link.download = response.headers.get('Content-Disposition')?.match(/filename="?([\w.-]+\.pdf)/i)?.[1] || 'HardFlow.pdf';
                document.body.append(link);
                link.click();
                link.remove();
                setTimeout(() => URL.revokeObjectURL(url), 60000);
                return;
            }
            const { reprint } = await response.json();
            byId('preview-label').hidden = true;
            byId('reprint').hidden = !reprint;
            window.print();
        } catch {
            if (collection) preview();
            byId('error').textContent = pdf ? download.dataset.error : document.body.dataset.error;
            byId('error').hidden = false;
        } finally {
            controls.forEach(el => el.disabled = false);
        }
    }
    print.addEventListener('click', () => output(false));
    download.addEventListener('click', () => output(true));

    if (byId('qr') && window.HardFlowQR) drawQR(byId('qr'));
    if (byId('stock-qr') && window.HardFlowQR) drawQR(byId('stock-qr'));
})();
