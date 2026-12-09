(() => {
    // «Registrar producción»: empty fields use the planned quantity scaled to what is produced.
    const finish = document.querySelector('[data-production-finish]');
    if (finish) {
        const produced = finish.querySelector('[data-production-produced]');
        const backorder = finish.querySelector('[data-production-backorder]');
        const planned = Number(finish.dataset.planned) || 0;
        const scale = () => {
            const value = produced.value.trim() === '' ? planned : Number(produced.value.replace(',', '.'));
            const ratio = planned > 0 && Number.isFinite(value) && value > 0 ? value / planned : 1;
            for (const input of finish.querySelectorAll('[data-production-scaled]')) input.placeholder = (Number(input.dataset.productionScaled) * ratio).toFixed(2);
            if (backorder) backorder.hidden = !(Number.isFinite(value) && value > 0 && value < planned);
        };
        produced?.addEventListener('input', scale); scale();
    }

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

    // Byproducts of a list: same add/remove rows, an empty list is allowed.
    const byproducts = form.querySelector('[data-production-byproduct-lines]');
    const byproductTemplate = form.querySelector('[data-production-byproduct-template]');
    const byproductAdd = form.querySelector('[data-production-byproduct-add]');
    let nextByproduct = byproducts ? byproducts.querySelectorAll('[data-production-byproduct]').length : 0;
    const bindByproduct = row => {
        const select = row.querySelector('[data-production-component]');
        const unit = row.querySelector('[data-production-uom]');
        select?.addEventListener('change', () => { if (unit) unit.textContent = select.selectedOptions[0]?.dataset.uom || ''; });
        row.querySelector('[data-production-remove]')?.addEventListener('click', () => { row.remove(); form.dispatchEvent(new Event('input', { bubbles: true })); });
    };
    byproducts?.querySelectorAll('[data-production-byproduct]').forEach(bindByproduct);
    if (byproductAdd && byproductTemplate) {
        byproductAdd.hidden = false;
        byproductAdd.addEventListener('click', () => {
            byproducts.querySelector('[data-production-empty]')?.remove();
            const holder = document.createElement('tbody');
            holder.innerHTML = byproductTemplate.innerHTML.replaceAll('__INDEX__', String(nextByproduct++)).trim();
            const row = holder.firstElementChild; byproducts.append(row); bindByproduct(row); row.querySelector('select')?.focus();
        });
    }

    // A kit is a consumable product sold as is; «Fabricar» needs a storable one.
    const type = form.querySelector('[data-production-type]');
    const refreshType = () => {
        if (!type) return;
        const kit = type.value === 'kit';
        for (const help of form.querySelectorAll('[data-production-type-help]')) help.hidden = help.dataset.productionTypeHelp !== type.value;
        const section = form.querySelector('[data-production-byproducts-section]');
        if (section) { section.hidden = kit; section.querySelectorAll('input,select').forEach(field => { field.disabled = kit || !!form.querySelector('fieldset')?.disabled; }); }
        for (const option of product?.options || []) {
            if (!option.value) continue;
            const fits = (option.dataset.consumable === '1') === kit;
            option.hidden = !fits; option.disabled = !fits;
        }
        if (product?.value && product.selectedOptions[0]?.disabled) { product.value = ''; refreshProduct(); }
    };
    type?.addEventListener('change', refreshType);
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
    refreshType();

    // Actions outside the form must not run over unsaved changes.
    const dirty = document.querySelector('[data-production-dirty]');
    if (dirty) {
        const actions = document.querySelectorAll('[data-production-action] button');
        form.addEventListener('input', () => { dirty.hidden = false; actions.forEach(button => { button.disabled = true; }); });
        form.addEventListener('change', () => { dirty.hidden = false; actions.forEach(button => { button.disabled = true; }); });
    }
})();
