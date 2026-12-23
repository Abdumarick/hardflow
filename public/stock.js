(() => {
    const id = key => document.getElementById(key);
    const feed = id('stock-feed');
    const progress = id('keeper-progress');
    const picker = id('picking');
    const live = id('live-status');
    const liveText = live?.textContent;
    const alerts = id('order-alerts');
    const incoming = id('incoming');
    if (alerts) {
        const link = alerts.querySelector('a');
        const button = alerts.querySelector('button');
        let loading = false;
        async function updateAlerts(dismiss = false) {
            if (document.hidden || loading) return;
            loading = true;
            try {
                const response = await fetch(alerts.dataset.url, {
                    method: dismiss ? 'POST' : 'GET',
                    cache: 'no-store',
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'application/json', 'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    },
                    body: dismiss ? JSON.stringify({id: button.value}) : undefined,
                });
                if (!response.ok) return;
                const alert = await response.json();
                alerts.hidden = !alert.id;
                if (alert.id) {
                    button.value = alert.id;
                    link.textContent = alert.message;
                    link.href = alert.url;
                    if (incoming && incoming.href === link.href) incoming.hidden = true;
                }
            } catch {
                // Keep the last notification visible until the next successful refresh.
            } finally {
                loading = false;
            }
        }
        button.addEventListener('click', () => updateAlerts(true));
        updateAlerts();
        setInterval(updateAlerts, 15000);
        document.addEventListener('visibilitychange', () => updateAlerts());
    }
    const sound = id('stock-sound');
    let audio;
    function enableAudio() {
        const Context = window.AudioContext || window.webkitAudioContext;
        if (!sound?.checked || !Context) return;
        try {
            audio ??= new Context();
            if (audio.state === 'suspended') audio.resume().catch(() => {});
        } catch { /* Spoken and visual alerts can still work without Web Audio. */ }
    }
    function chime() {
        if (!sound?.checked || !audio || audio.state !== 'running') return;
        const tone = audio.createOscillator();
        const volume = audio.createGain();
        volume.gain.value = 0.08;
        tone.connect(volume).connect(audio.destination);
        tone.start();
        tone.stop(audio.currentTime + 0.2);
    }
    function announce(text) {
        if (!sound?.checked) return;
        if (!window.speechSynthesis || !window.SpeechSynthesisUtterance) return chime();
        try {
            const voice = new SpeechSynthesisUtterance(text);
            voice.lang = sound.dataset.lang;
            voice.onerror = chime;
            speechSynthesis.speak(voice);
        } catch { chime(); }
    }
    if (sound) {
        const key = 'hardflow.stock.voice.' + sound.dataset.user;
        try { sound.checked = localStorage.getItem(key) === 'on'; } catch { /* Session only. */ }
        sound.addEventListener('change', () => {
            try { localStorage.setItem(key, sound.checked ? 'on' : 'off'); } catch { /* Session only. */ }
            enableAudio();
            announce(sound.dataset.enabled);
        });
        // Some mobile browsers require a fresh interaction after navigation.
        document.addEventListener('click', enableAudio, {once:true});
        document.addEventListener('keydown', enableAudio, {once:true});
    }

    function incomingOrder(next, old) {
        if (incoming.dataset.order !== next.dataset.open) incoming.hidden = true;
        if (Number(next.dataset.open) > Number(old.dataset.latest)) {
            incoming.dataset.order = next.dataset.open;
            incoming.href = next.dataset.url;
            incoming.querySelector('span').textContent = next.dataset.number;
            incoming.hidden = !alerts.hidden && alerts.querySelector('a').href === incoming.href;
            announce(sound.dataset.voice);
        }
    }

    let busy = false;
    let dirty = false;
    let failed = false;
    let stale = false;
    let rendering = false;
    let version = Number(picker?.dataset.revision);
    const rows = [...document.querySelectorAll('#picking [data-item]')].map(el => ({
        el, id: Number(el.dataset.item), left: Number(el.dataset.left),
        qty: el.querySelector('[data-qty]'), short: el.querySelector('[data-short]'), tick: el.querySelector('[data-tick]'),
    }));
    const review = id('review-release');
    const help = id('release-help');
    const message = id('save-status');

    function explainRelease(any, invalid) {
        if (stale) return help.dataset.stale;
        if (invalid) {
            return help.dataset.invalid.replace(':max', () => invalid.left + ' ' + invalid.el.dataset.unit)
                .replace(':product', () => invalid.el.querySelector('h3').textContent);
        }
        if (failed) return help.dataset.retry;
        if (busy || dirty) return help.dataset.wait;
        return any ? '' : help.dataset.empty;
    }

    function showRecordedStatus(row) {
        const inStock = row.el.querySelector('[data-in-stock]');
        if (inStock) inStock.hidden = row.short.checked;
    }

    function render() {
        let full = 0;
        let any = false;
        for (const row of rows) {
            const qty = Number(row.qty.value);
            const complete = qty === row.left;
            row.tick.checked = complete;
            row.tick.indeterminate = qty > 0 && !complete;
            if (complete) row.short.checked = false;
            row.el.querySelector('[data-report]').hidden = complete || (row.short.disabled && !row.short.checked);
            row.el.querySelector('[data-report-action]').hidden = row.short.checked;
            row.el.querySelector('[data-reported]').hidden = !row.short.checked;
            showRecordedStatus(row);
            row.el.hidden = complete && !!id('remaining')?.checked && row.qty !== document.activeElement;
            row.el.classList.toggle('border-emerald-400', complete);
            row.el.querySelector('[data-later]').textContent = Number((row.left - qty).toFixed(4));
            if (complete) full++;
            if (qty > 0) any = true;
        }
        id('progress').textContent = full;
        const locked = busy || dirty || failed || stale;
        if (review) {
            const invalid = rows.find(row => !row.qty.validity.valid);
            review.disabled = !any || locked || !!invalid;
            if (help) {
                const reason = explainRelease(any, invalid);
                if (help.textContent !== reason) help.textContent = reason;
                help.hidden = !reason;
            }
        }
        if (stale) {
            for (const row of rows) row.tick.disabled = row.qty.disabled = row.short.disabled = true;
            id('release-review')?.close();
        }
        document.querySelectorAll('[data-mutate]').forEach(btn => btn.disabled = locked);
        id('retry').hidden = !failed || stale;
        id('reload').hidden = !stale && !failed;
    }

    // Serialize edits. Every write must match the server revision last seen by this device.
    async function save() {
        if (busy || stale) return;
        const invalid = rows.find(row => !row.qty.validity.valid);
        if (invalid) {
            invalid.qty.reportValidity();
            message.textContent = invalid.qty.validationMessage;
            render();
            return;
        }
        busy = true;
        dirty = failed = false;
        message.textContent = picker.dataset.saving;
        render();
        const lines = rows.filter(row => Number(row.qty.value) > 0 || row.short.checked)
            .map(row => ({ id: row.id, qty: row.qty.value, short: row.short.checked }));
        try {
            const response = await fetch(picker.dataset.save, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json', 'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                },
                body: JSON.stringify({revision: version, lines}),
            });
            const data = await response.json();
            if (!response.ok || !Number.isInteger(data.revision)) {
                if (data.errors?.order || response.status === 403) stale = true;
                throw new Error(data.message);
            }
            version = data.revision;
            document.querySelectorAll('input[name="revision"]').forEach(el => el.value = version);
            message.textContent = picker.dataset.saved;
        } catch (e) {
            failed = true;
            message.textContent = stale ? id('changed').textContent : picker.dataset.failed;
        } finally {
            busy = false;
            render();
            if (dirty && !failed) save();
        }
    }

    if (picker) {
        render();
        id('remaining')?.addEventListener('change',render);
        if (picker.dataset.save) {
            let timer;
            for (const row of rows) {
                row.tick.addEventListener('change', () => {
                    row.qty.value = row.tick.checked ? row.left : 0;
                    dirty = true;
                    render();
                    save();
                });
                row.qty.addEventListener('input', () => {
                    dirty = true;
                    render();
                    clearTimeout(timer);
                    timer = setTimeout(() => { if (dirty) save(); }, 450);
                });
                row.qty.addEventListener('blur', render);
                row.short.addEventListener('change', () => {
                    dirty = true;
                    render();
                    save();
                });
            }
            id('retry').addEventListener('click',save);
            window.addEventListener('beforeunload', e => {
                if (busy || dirty || failed) {
                    e.preventDefault();
                    e.returnValue = true;
                }
            });
            review?.addEventListener('click', () => {
                const list = id('quantities');
                list.replaceChildren();
                for (const row of rows.filter(row => Number(row.qty.value)>0)) {
                    const li = document.createElement('li');
                    li.className = 'py-2 font-semibold';
                    li.textContent = row.el.querySelector('h3').textContent + ' · ' + row.qty.value + ' ' + row.el.dataset.unit;
                    list.append(li);
                }
                id('release-review').showModal();
            });
        }
    }

    async function refresh() {
        if (document.hidden || rendering || busy || dirty || failed || stale) return;
        rendering = true;
        const requested = version;
        try {
            const response = await fetch(progress?.dataset.url || location.href, {
                headers: {'X-Stock-Refresh':'1', 'X-Requested-With':'XMLHttpRequest'}, cache:'no-store'
            });
            if (!response.ok || response.redirected) throw new Error();
            const html = await response.text();
            const doc = new DOMParser().parseFromString(html, 'text/html');
            if (feed) {
                const next = doc.querySelector('[data-latest]');
                const old = feed.querySelector('[data-latest]');
                if (!next || next.dataset.branch !== old.dataset.branch) throw new Error();
                incomingOrder(next, old);
                if (feed.innerHTML.trim() !== html.trim()) feed.innerHTML = html;
                live.textContent = liveText;
            } else if (progress) {
                if (!doc.querySelector('[data-revision]')) throw new Error();
                if (!progress.querySelector('input:checked') && progress.innerHTML.trim() !== html.trim()) progress.innerHTML = html;
            } else if (picker && !busy && !dirty && requested === version) {
                const fresh = doc.getElementById('picking');
                if (!fresh) throw new Error();
                if (Number(fresh.dataset.revision) !== version || fresh.dataset.state !== picker.dataset.state || fresh.dataset.draft !== picker.dataset.draft) {
                    stale = true;
                    message.textContent = id('changed').textContent;
                    render();
                } else {
                    // Other orders can change availability without changing our checklist.
                    for (const row of rows) {
                        const current = row.el.querySelector('[data-stock-summary]');
                        const next = fresh.querySelector('[data-item="' + row.id + '"] [data-stock-summary]');
                        if (next && current.innerHTML !== next.innerHTML) {
                            current.replaceChildren(...next.childNodes);
                            showRecordedStatus(row);
                        }
                    }
                    if (message.textContent === picker.dataset.offline) message.textContent = '';
                }
            }
        } catch {
            if (live) live.textContent = live.dataset.failed;
            if (picker && !busy && !dirty && !failed) message.textContent = picker.dataset.offline;
        } finally {
            rendering = false;
        }
    }

    if (feed || picker || progress) {
        setInterval(refresh,15000);
        document.addEventListener('visibilitychange',refresh);
    }
})();
