// Run with node tests/stock-checklist.cjs. No browser or npm dependency required.
const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');

function control(dataset = {}) {
    return {
        dataset, classList: {toggle() {}}, validity: { valid: true },
        checked: false, disabled: false, value: '0', addEventListener(type, fn) { this[type] = fn; },
    };
}
const ids = Object.fromEntries('progress remaining retry reload review-release save-status changed'.split(' ').map(name => [name, control()]));
ids.picking = control({revision: '2', save: '/check', saved: 'Saved', saving: 'Saving', failed: 'Failed'});
const help = ids['release-help'] = control({empty: 'Select items', wait: 'Saving', invalid: ':product max :max', retry: 'Retry', stale: 'Reload'});
const articles = [1, 2].map(id => {
    const fields = Object.fromEntries(['qty','later','short','tick','report','report-action','reported','stock-summary','in-stock'].map(key => ['[data-' + key + ']', control()]));
    fields.h3 = {textContent: 'Cement'};
    return {...control({item: String(id), left: '4', unit: 'bags'}), fields, querySelector: key => fields[key]};
});
let requests = [];
let refresh;
const ctx = {
    document: {
        getElementById: key => ids[key],
        querySelectorAll: key => key === '#picking [data-item]' ? articles : [],
        querySelector: () => ({content: 'test'}),
        addEventListener() {},
    },
    window: {addEventListener() {}}, setInterval(fn) { refresh = fn; }, setTimeout, clearTimeout,
    location: {href: '/order'},
    DOMParser: class {
        parseFromString() {
            return {getElementById: () => ({
                dataset: {revision: '4'},
                querySelector: () => ({innerHTML: '6 bags', childNodes: ['6 bags']}),
            })};
        }
    },
    fetch: (url, opts) => url === '/order' ? {ok: true, text: () => 'order'}
        : new Promise(resolve => requests.push({body: JSON.parse(opts.body), resolve})),
};
vm.runInNewContext(fs.readFileSync('public/stock.js', 'utf8'), ctx);
const tick = articles[0].fields['[data-tick]'];
const short = articles[1].fields['[data-short]'];
const next = () => new Promise(resolve => setImmediate(resolve));
async function test() {
    assert.equal(ids['review-release'].disabled, true);
    assert.equal(help.textContent, 'Select items');
    const qty = articles[0].fields['[data-qty]'];
    qty.validity.valid = false;
    qty.value = '5';
    qty.input();
    assert.equal(help.textContent, 'Cement max 4 bags');
    qty.validity.valid = true;
    assert.equal(articles[0].fields['[data-report]'].hidden, false);
    assert.equal(articles[0].fields['[data-reported]'].hidden, true);
    tick.checked = true;
    tick.change();
    assert.equal(help.textContent, 'Saving');
    assert.equal(articles[0].fields['[data-report]'].hidden, true);
    short.checked = true;
    short.change();
    assert.equal(articles[1].fields['[data-reported]'].hidden, false);
    assert.equal(articles[1].fields['[data-in-stock]'].hidden, true);
    assert.equal(requests.length, 1);
    assert.equal(requests[0].body.revision, 2);
    assert.deepEqual(requests[0].body.lines, [{id:1,qty:4,short:false}]);
    assert.equal(ids['review-release'].disabled, true);
    requests[0].resolve({ok:true,json:async()=>({revision:3})});
    await next();
    assert.equal(requests[1].body.revision, 3);
    assert.equal(requests[1].body.lines[1].short, true);
    requests[1].resolve({ok:true,json:async()=>({revision:4})});
    await next();
    assert.equal(ids['review-release'].disabled, false);
    assert(help.hidden);
    for (const article of articles) {
        article.fields['[data-stock-summary]'].replaceChildren = function (text) { this.innerHTML = text; };
    }
    await refresh();
    assert.equal(articles[0].fields['[data-stock-summary]'].innerHTML, '6 bags');
    assert(tick.checked && short.checked);
    ids.remaining.checked = true;
    ids.remaining.change();
    assert(articles[0].hidden && !articles[1].hidden);
    const secondTick = articles[1].fields['[data-tick]'];
    secondTick.checked = true;
    secondTick.change();
    assert.equal(short.checked, false);
    assert.equal(articles[1].fields['[data-in-stock]'].hidden, false);
    assert.equal(requests[2].body.lines[1].short, false);
    assert.equal(articles[1].fields['[data-report]'].hidden, true);
    requests[2].resolve({ok:false,status:503,json:async()=>({})});
    await next();
    assert.equal(help.textContent, 'Retry');
    ids.retry.click();
    requests[3].resolve({ok:false,status:422,json:async()=>({errors:{order:['Stale']}})});
    await next();
    assert.equal(help.textContent, 'Reload');
    assert(ids['review-release'].disabled && tick.disabled && !ids.reload.hidden);
    console.log('Stock checklist passed: serialized saves, filtering, shortages and stale release protection.');
}
test().catch(error=>{console.error(error);process.exitCode=1;});
