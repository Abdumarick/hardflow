const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function control(dataset = {}) {
    return {dataset, checked: true, addEventListener(name, fn) { this[name] = fn; }};
}

async function test(kind) {
    const ids = Object.fromEntries(['print-action', 'download-action', 'paper', 'paper-rule', 'error', 'count']
        .map(id => [id, control()]));
    const download = ids['download-action'];
    download.dataset = {url: '/download', cart: JSON.stringify({branch_id: 5, items: [{qty: 1}, {qty: 2}]})};
    ids.paper.value = 'thermal';
    const picks = kind === 'receipt' ? [] : [0, 1].map(index => ({...control({index}), value: index + 7}));
    if (picks.length) ids['select-all'] = control();
    if (kind === 'collection') ids['collection-data'] = control({reference: 'CHECK-1', completed: '0'});
    const requests = [];
    const files = [];
    let printed = false;
    const context = {
        document: {
            body: {...control(), append() {}},
            getElementById: id => ids[id],
            querySelector: () => control({net: 1, discount: 0}),
            querySelectorAll: selector => selector === '.pick' ? picks : [],
            createElement: () => ({click() { files.push(this.download); }, remove() {}}),
        },
        window: {print() { printed = true; }, addEventListener() {}},
        URL: {createObjectURL: () => 'blob:pdf'}, setTimeout() {},
        async fetch(url, opts) {
            requests.push({url, data: JSON.parse(opts.body)});
            return {ok: true, headers: new Map([['Content-Type', 'application/pdf'],
                ['Content-Disposition', 'attachment; filename="order.pdf"']]), blob: async () => ({})};
        },
    };
    vm.runInNewContext(fs.readFileSync('public/print/sales.js', 'utf8'), context);
    if (picks.length) {
        ids['select-all'].checked = false;
        ids['select-all'].change();
        assert(download.disabled && ids['print-action'].disabled);
        picks[1].checked = true;
        picks[1].change();
        assert(!download.disabled);
    }
    await download.click();
    assert.equal(printed, false);
    assert.deepEqual(files, ['order.pdf']);
    assert.equal(requests[0].url, '/download');
    const {data} = requests[0];
    assert.equal(data.paper, 'thermal');
    assert.equal(data.download, true);
    if (kind === 'cart') {
        assert.deepEqual(data.selected, [1]);
        assert.equal(data.items.length, 2);
    } else if (kind === 'collection') {
        assert.deepEqual(data.items, [8]);
        assert.equal(data.reference, 'CHECK-1');
    } else {
        assert.equal(data.items, undefined);
        await ids['print-action'].click();
        assert(printed);
    }
}

Promise.all(['cart', 'collection', 'receipt'].map(test))
    .then(() => console.log('PDF controls passed for cart, collection and receipt.'))
    .catch(error => { console.error(error); process.exitCode = 1; });
