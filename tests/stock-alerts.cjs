// From the project root: node tests/stock-alerts.cjs
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const script = fs.readFileSync('public/stock.js', 'utf8');

function setup(storage, speech = true) {
    const element = (dataset = {}) => ({
        dataset, hidden: true, addEventListener(event, callback) { this[event] = callback; },
    });
    const labels = { user: '7', lang: 'sw-TZ', enabled: 'Imeanza', voice: 'Oda mpya' };
    const sound = element(labels);
    const incoming = element();
    const number = element();
    incoming.querySelector = () => number;
    const alerts = element();
    const link = element();
    const button = element();
    alerts.querySelector = selector => selector === 'a' ? link : button;
    const feed = element();
    feed.innerHTML = '{"latest":"1","branch":"5","open":"1"}';
    feed.querySelector = () => element(JSON.parse(feed.innerHTML));
    const ids = {'stock-feed':feed, 'order-alerts':alerts, incoming, 'stock-sound':sound, 'live-status':element()};
    const spoken = [];
    let chimes = 0;
    let refresh;
    let next = feed.innerHTML;
    const ctx = {
        localStorage: {getItem: key => storage.get(key), setItem: (key,value) => storage.set(key,value)},
        document: {
            getElementById: key => ids[key], querySelectorAll: () => [], querySelector: () => element(),
            addEventListener() {},
        },
        location: { href: '/stock' },
        DOMParser: class { parseFromString(body) { return {querySelector: () => element(JSON.parse(body))}; } },
        AudioContext: class {
            state = 'running';
            createOscillator() { return {connect: n => n, start: () => chimes++, stop() {}}; }
            createGain() { return {gain:{}, connect() {}}; }
        },
        setInterval(cb) { if (cb.name === 'refresh') refresh = cb; },
        fetch: async () => ({ ok:true, text: async () => next, json:async () => [] }),
    };
    if (speech) {
        ctx.SpeechSynthesisUtterance = class { constructor(text) { this.text = text; } };
        ctx.speechSynthesis = { speak: utterance => spoken.push(utterance) };
    }
    ctx.window = ctx;
    vm.runInNewContext(script, ctx);
    return {spoken, sound, incoming, number, chimes: () => chimes,
        async update(latest, open = latest, branch = '5') {
            next = JSON.stringify({latest, open, branch, number:'SAL-'+open, url:'/orders/'+open});
            await refresh();
        },
    };
}

async function test() {
    const storage = new Map();
    const dashboard = setup(storage);
    dashboard.sound.checked = true;
    dashboard.sound.change();
    await dashboard.update('2');
    assert.equal(dashboard.incoming.hidden, false);
    assert.equal(dashboard.incoming.href, '/orders/2');
    assert.equal(dashboard.number.textContent, 'SAL-2');
    await dashboard.update('2');
    await dashboard.update('3', '2'); // A cancelled order must not trigger speech.
    await dashboard.update('4', '4', '8'); // Another branch.
    assert.deepEqual(dashboard.spoken.map(s => s.text), ['Imeanza','Oda mpya']);
    assert.equal(dashboard.spoken[1].lang, 'sw-TZ');
    const fallback = setup(storage, false);
    assert.equal(fallback.sound.checked, true);
    fallback.sound.change();
    await fallback.update('2');
    assert.equal(fallback.chimes(), 2);
    dashboard.sound.checked = false;
    dashboard.sound.change();
    await dashboard.update('5');
    assert.equal(dashboard.spoken.length, 2);
    assert.equal(dashboard.incoming.href, '/orders/5');
    console.log('Stock alerts passed: voice, new order link, no repeat, cancellation, branch isolation, saved preference, chime and mute.');
}
test().catch(error => { console.error(error); process.exitCode = 1; });
