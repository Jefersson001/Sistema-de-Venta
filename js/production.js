(() => {
    const form = document.querySelector('[data-production-form]');
    if (!form) return;
    const body = form.querySelector('[data-production-lines]');
    const template = form.querySelector('[data-production-template]');
    const add = form.querySelector('[data-production-add]');
    const product = form.querySelector('[data-production-product]');
    const bom = form.querySelector('[data-production-bom]');
    const quantity = form.querySelector('input[name="quantity"]');
    let next = body ? body.querySelectorAll('[data-production-line]').length : 0;

    function bindLine(row) {
        const select = row.querySelector('[data-production-component]');
        const unit = row.querySelector('[data-production-uom]');
        select?.addEventListener('change', () => { if (unit) unit.textContent = select.selectedOptions[0]?.dataset.uom || ''; });
        row.querySelector('[data-production-remove]')?.addEventListener('click', () => {
            row.remove();
            if (!body.querySelector('[data-production-line]')) addLine();
            form.dispatchEvent(new Event('input', { bubbles: true }));
        });
    }

    function addLine() {
        if (!template || !body) return;
        body.querySelector('[data-production-empty]')?.remove();
        const html = template.innerHTML.replaceAll('__INDEX__', String(next++));
        const holder = document.createElement('tbody'); holder.innerHTML = html.trim();
        const row = holder.firstElementChild; body.append(row); bindLine(row);
        return row;
    }

    function refreshProduct() {
        if (!product) return;
        const option = product.selectedOptions[0];
        const unit = form.querySelector('[data-production-product-uom]');
        if (unit) unit.textContent = option?.dataset.uom || '';
        const tracked = !!product.value && (option?.dataset.trackingMode || 'none') !== 'none';
        for (const field of form.querySelectorAll('[data-production-lot-field]')) {
            field.hidden = !tracked;
            const input = field.querySelector('input');
            if (input && !form.querySelector('fieldset')?.disabled) input.disabled = !tracked;
        }
    }

    body?.querySelectorAll('[data-production-line]').forEach(bindLine);
    if (add && template) { add.hidden = false; add.addEventListener('click', () => addLine()?.querySelector('select')?.focus()); }
    product?.addEventListener('change', () => {
        // A list belongs to one product: choosing another product clears it.
        if (bom?.value && bom.selectedOptions[0]?.dataset.product !== product.value) bom.value = '';
        refreshProduct();
    });
    bom?.addEventListener('change', () => {
        const option = bom.selectedOptions[0];
        if (bom.value && product) { product.value = option.dataset.product; refreshProduct(); }
        if (bom.value && quantity && option.dataset.quantity && !form.dataset.quantityEdited) quantity.value = option.dataset.quantity;
    });
    quantity?.addEventListener('input', () => { form.dataset.quantityEdited = '1'; });
    refreshProduct();

    // Actions outside the form must not run over unsaved changes.
    const dirty = document.querySelector('[data-production-dirty]');
    if (dirty) {
        const actions = document.querySelectorAll('[data-production-action] button');
        form.addEventListener('input', () => { dirty.hidden = false; actions.forEach(button => { button.disabled = true; }); });
        form.addEventListener('change', () => { dirty.hidden = false; actions.forEach(button => { button.disabled = true; }); });
    }
})();
