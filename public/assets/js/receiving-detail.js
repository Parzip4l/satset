(() => {
    'use strict';

    const form = document.getElementById('receivingProcessForm');
    if (!form) return;
    const rows = Array.from(form.querySelectorAll('[data-receiving-line]'));
    const search = document.getElementById('receivingSearch');
    const count = document.getElementById('receivingVisibleCount');
    const fill = document.getElementById('fillReceivingOrder');
    const state = document.getElementById('receivingSaveState');
    const format = new Intl.NumberFormat('id-ID');
    let dirty = false;
    let submitting = false;

    function quantity(input) {
        return Math.max(0, Number.parseInt(input.value, 10) || 0);
    }

    function updateTotals() {
        form.querySelector('[data-receiving-total]').textContent = format.format(rows.reduce((total, row) => total + quantity(row.querySelector('[data-received]')), 0));
        form.querySelector('[data-rejected-total]').textContent = format.format(rows.reduce((total, row) => total + quantity(row.querySelector('[data-rejected]')), 0));
    }

    function markDirty() {
        dirty = true;
        state.textContent = 'Perubahan belum disimpan.';
        updateTotals();
    }

    search.addEventListener('input', () => {
        const query = search.value.toLocaleLowerCase('id-ID').trim();
        let visible = 0;
        rows.forEach(row => {
            row.hidden = !row.dataset.search.includes(query);
            if (!row.hidden) visible++;
        });
        count.textContent = `${visible} dari ${rows.length} barang ditampilkan`;
        document.getElementById('receivingNoResults').hidden = visible > 0;
    });
    search.addEventListener('keydown', event => {
        if (event.key === 'Enter') event.preventDefault();
    });

    fill.disabled = rows.length === 0;
    fill.addEventListener('click', () => {
        rows.forEach(row => {
            const rejected = quantity(row.querySelector('[data-rejected]'));
            const saved = Number(row.dataset.savedReceived) || 0;
            const ordered = Number(row.dataset.ordered) || 0;
            row.querySelector('[data-received]').value = Math.max(saved, ordered - rejected, 0);
        });
        markDirty();
        document.getElementById('receivingFillHelp').textContent = 'Jumlah Terima seluruh barang sudah diisi. Periksa barang yang kurang atau ditolak, lalu simpan penerimaan.';
    });

    form.addEventListener('input', event => {
        if (event.target !== search) markDirty();
    });
    form.addEventListener('change', event => {
        if (event.target !== search) markDirty();
    });
    form.addEventListener('submit', () => {
        // One JSON field avoids PHP's input-variable limit on large receipts.
        // All rows remain included, even when the item search hides them.
        const payload = document.getElementById('receivingItemsPayload');
        payload.value = JSON.stringify(Object.fromEntries(rows.map(row => [row.dataset.lineId, {
            qty_received: row.querySelector('[data-received]').value,
            qty_rejected: row.querySelector('[data-rejected]').value,
            notes: row.querySelector('[data-line-notes]').value,
        }])));
        payload.disabled = false;
        rows.forEach(row => row.querySelectorAll('input').forEach(input => { input.disabled = true; }));
        submitting = true;
        document.getElementById('saveReceiving').disabled = true;
        state.textContent = 'Menyimpan penerimaan…';
    });
    window.addEventListener('beforeunload', event => {
        if (dirty && !submitting) {
            event.preventDefault();
            event.returnValue = '';
        }
    });
    window.addEventListener('pageshow', () => {
        submitting = false;
        document.getElementById('receivingItemsPayload').disabled = true;
        rows.forEach(row => row.querySelectorAll('input').forEach(input => { input.disabled = false; }));
        document.getElementById('saveReceiving').disabled = false;
        state.textContent = dirty ? 'Perubahan belum disimpan.' : 'Stok masuk ke Gudang Besar.';
        updateTotals();
    });
    updateTotals();
})();
