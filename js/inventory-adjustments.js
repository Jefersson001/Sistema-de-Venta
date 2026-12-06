(() => {
    const form = document.querySelector('[data-adjustment-form]');
    if (!form) return;
    const catalog = JSON.parse(document.querySelector('[data-adjustment-catalog]')?.textContent || '{}');
    const stock = catalog.stock || [], lots = catalog.lots || [], lotStock = catalog.lotStock || [];
    const body = form.querySelector('[data-adjustment-lines]');
    const template = form.querySelector('[data-adjustment-template]');
    const add = form.querySelector('[data-adjustment-add]');
    const location = form.querySelector('[data-adjustment-location]');
    const apply = document.querySelector('[data-adjustment-apply]');
    if (!body || !template) return;
    let next = body.querySelectorAll('[data-adjustment-line]').length;

    const decimal = value => {
        const text = String(value ?? '').trim().replace(',', '.');
        return /^[0-9]{1,9}(\.[0-9]{1,2})?$/.test(text) ? Math.round(Number(text) * 100) : null;
    };
    const format = cents => (cents < 0 ? '-' : '') + (Math.abs(cents) / 100).toFixed(2);

    function datalistFor(product) {
        const id = 'adjustment-lots-' + product;
        if (!document.getElementById(id)) {
            const list = document.createElement('datalist'); list.id = id;
            for (const lot of lots) if (String(lot.product_id) === product) {
                const option = document.createElement('option'); option.value = lot.name;
                if (lot.expiration_date) option.label = 'Vence ' + lot.expiration_date;
                list.append(option);
            }
            document.body.append(list);
        }
        return id;
    }

    function refresh(row) {
        const select = row.querySelector('[data-adjustment-product]');
        const option = select.selectedOptions[0];
        const tracked = !!select.value && option?.dataset.trackingMode !== 'none';
        const lot = row.querySelector('[data-adjustment-lot]'), expiration = row.querySelector('[data-adjustment-expiration]');
        lot.disabled = !tracked; expiration.disabled = !tracked;
        lot.placeholder = tracked ? (option.dataset.trackingMode === 'serial' ? 'Número de serie' : 'Lote') : 'No aplica';
        if (!tracked) { lot.value = ''; expiration.value = ''; lot.removeAttribute('list'); }
        else lot.setAttribute('list', datalistFor(select.value));
        const known = tracked ? lots.find(item => String(item.product_id) === select.value && item.name === lot.value.trim()) : null;
        if (known) { expiration.value = known.expiration_date || ''; expiration.readOnly = true; } else expiration.readOnly = false;
        let theoretical = null;
        if (select.value && location?.value) {
            if (!tracked) {
                const balance = stock.find(item => String(item.product_id) === select.value && String(item.location_id) === location.value);
                theoretical = decimal(balance?.quantity || '0') ?? 0;
            } else if (lot.value.trim()) {
                const balance = known ? lotStock.find(item => String(item.lot_id) === String(known.id) && String(item.location_id) === location.value) : null;
                theoretical = decimal(balance?.quantity || '0') ?? 0;
            }
        }
        row.querySelector('[data-adjustment-theoretical]').textContent = theoretical === null ? '' : format(theoretical);
        const counted = decimal(row.querySelector('[data-adjustment-counted]').value);
        const cell = row.querySelector('[data-adjustment-difference]');
        const difference = counted === null || theoretical === null ? null : counted - theoretical;
        cell.textContent = difference === null ? '—' : (difference > 0 ? '+' : '') + format(difference);
        cell.classList.toggle('adjustment-loss', difference !== null && difference < 0);
        cell.classList.toggle('adjustment-gain', difference !== null && difference > 0);
    }

    function markDirty() {
        if (!apply) return;
        apply.querySelector('button').disabled = true;
        apply.querySelector('[data-adjustment-dirty]').hidden = false;
    }

    function setup(row) {
        row.querySelector('[data-adjustment-remove]')?.addEventListener('click', () => { row.remove(); markDirty(); });
        row.addEventListener('input', () => refresh(row));
        row.addEventListener('change', () => refresh(row));
        refresh(row);
    }

    for (const row of body.querySelectorAll('[data-adjustment-line]')) setup(row);
    if (add) {
        add.hidden = false;
        add.addEventListener('click', () => {
            if (body.querySelectorAll('[data-adjustment-line]').length >= 500) return;
            body.querySelector('.contact-empty')?.closest('tr')?.remove();
            const fragment = template.content.cloneNode(true);
            for (const input of fragment.querySelectorAll('[name]')) input.name = input.name.replace('__INDEX__', String(next));
            next++;
            const row = fragment.querySelector('[data-adjustment-line]');
            body.append(fragment); setup(row); markDirty();
            row.querySelector('[data-adjustment-product]').focus();
        });
    }
    location?.addEventListener('change', () => { for (const row of body.querySelectorAll('[data-adjustment-line]')) refresh(row); });
    form.addEventListener('input', markDirty);
    form.addEventListener('change', markDirty);
    apply?.addEventListener('submit', event => {
        if (!window.confirm('¿Aplicar el ajuste? Las existencias de la ubicación quedarán con las cantidades contadas.')) { event.preventDefault(); return; }
        apply.querySelector('button').disabled = true;
    });
})();
