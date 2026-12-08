const searchInput = document.querySelector('[data-module-search]');
function initializeReportGroups(root) {
for (const toggle of root.querySelectorAll('[data-report-group-toggle]')) {
    for (const row of root.querySelectorAll('[data-report-group]')) {
        if (row.dataset.reportGroup === toggle.dataset.reportGroupToggle) row.hidden = true;
    }
    toggle.setAttribute('aria-expanded', 'false');
    toggle.addEventListener('click', () => {
        const expanded = toggle.getAttribute('aria-expanded') === 'true';
        for (const row of root.querySelectorAll('[data-report-group]')) {
            if (row.dataset.reportGroup === toggle.dataset.reportGroupToggle) row.hidden = expanded;
        }
        toggle.setAttribute('aria-expanded', String(!expanded));
    });
}
}
initializeReportGroups(document);
document.addEventListener('live-filters:updated', event => initializeReportGroups(event.target));
for (const warehouse of document.querySelectorAll('[data-location-warehouse]')) {
    const parent = warehouse.closest('form').querySelector('[data-location-parent]');
    const type = warehouse.closest('form').querySelector('[data-location-type]');
    const options = [...parent.options].map(option => option.cloneNode(true));
    function updateLocationParents() {
        const selected = parent.value;
        const internal = !type || type.value === 'internal';
        warehouse.disabled = !internal;
        warehouse.required = internal;
        const matching = options.filter(option => !option.value || (type ? option.dataset.locationType === type.value && (!internal || option.dataset.warehouse === warehouse.value) : option.dataset.warehouse === warehouse.value));
        parent.replaceChildren(...matching.map(option => option.cloneNode(true)));
        parent.value = matching.some(option => option.value === selected) ? selected : '';
        parent.disabled = internal && !warehouse.value;
    }
    warehouse.addEventListener('change', updateLocationParents);
    type?.addEventListener('change', updateLocationParents);
    updateLocationParents();
}
for (const filter of document.querySelectorAll('[data-auto-submit]')) {
    filter.addEventListener('change', () => { const form=filter.closest('form');if(!form?.hasAttribute('data-live-filters'))form?.requestSubmit(); });
}
document.addEventListener('keydown', (event) => {
    if (searchInput && (event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
        event.preventDefault();
        const header=searchInput.closest('[data-module-header]');
        if(header)header.open=true;
        searchInput.focus();
        searchInput.select();
        return;
    }
    if (event.key === '/' && !['INPUT', 'TEXTAREA'].includes(document.activeElement?.tagName)) {
        event.preventDefault();
        const header=searchInput?.closest('[data-module-header]');
        if(header)header.open=true;
        searchInput?.focus();
    }
});

const initializedContactLocations=new WeakSet();
function initializeContactLocations(root){
    for(const locationFields of root.querySelectorAll('[data-contact-location]')){
        if(locationFields.closest?.('form')?.dataset?.permissionReadonly==='true')continue;
        if(initializedContactLocations.has(locationFields))continue;initializedContactLocations.add(locationFields);
        const country=locationFields.querySelector('[data-country]'),state=locationFields.querySelector('[data-state]'),city=locationFields.querySelector('[data-city]'),municipality=locationFields.querySelector('[data-municipality]');
        const states=[...state.options].map(o=>o.cloneNode(true)),cities=[...city.options].map(o=>o.cloneNode(true)),municipalities=municipality?[...municipality.options].map(o=>o.cloneNode(true)):[];
        function filter(select,options,parent,extra=()=>true){const old=select.value,matching=options.filter(o=>!o.value||(parent&&o.dataset.parent===parent&&extra(o)));select.replaceChildren(...matching.map(o=>o.cloneNode(true)));select.value=matching.some(o=>o.value===old)?old:'';select.disabled=!parent;}
        function updateCities(){filter(city,cities,state.value,o=>!municipality||!o.dataset.municipality||o.dataset.municipality==='0'||o.dataset.municipality===municipality.value);}
        function updateMunicipalities(){
            if(municipality){
                filter(municipality,municipalities,state.value);
                const selectedCity=city.selectedOptions?.[0],cityMunicipality=selectedCity?.dataset.municipality;
                if(!municipality.value&&cityMunicipality&&selectedCity.dataset.parent===state.value&&[...municipality.options].some(o=>o.value===cityMunicipality))municipality.value=cityMunicipality;
            }
            updateCities();
        }
        function updateStates(){filter(state,states,country.value);updateMunicipalities();}
        country.addEventListener('change',updateStates);state.addEventListener('change',updateMunicipalities);municipality?.addEventListener('change',updateCities);updateStates();
    }
}
initializeContactLocations(document);
document.addEventListener('contact-addresses:added',event=>initializeContactLocations(event.detail));

for (const source of document.querySelectorAll('[data-partner-phone-source]')) {
    const phone = source.closest('form')?.querySelector('[data-partner-phone]');
    if (!phone) continue;
    const update = () => { phone.value = source.selectedOptions[0]?.dataset.phone || ''; };
    source.addEventListener('change', update);
    update();
}

for (const notebook of document.querySelectorAll('[data-notebook]')) {
    const tabList = [...notebook.querySelectorAll('[data-notebook-tabs]')]
        .find(list => list.closest('[data-notebook]') === notebook);
    if (!tabList) continue;
    const tabs = [...tabList.querySelectorAll('a')];
    const pages = [...notebook.querySelectorAll('[data-notebook-page]')]
        .filter(page => page.closest('[data-notebook]') === notebook);
    tabList.setAttribute('role', 'tablist');

    function activateTab(index, focus = false) {
        tabs.forEach((tab, position) => {
            tab.setAttribute('aria-selected', String(position === index));
            tab.tabIndex = position === index ? 0 : -1;
            pages[position].hidden = position !== index;
        });
        const strip=tabList.getBoundingClientRect(),selected=tabs[index].getBoundingClientRect();
        if(strip.width>0){
            if(selected.left<strip.left)tabList.scrollLeft+=selected.left-strip.left-4;
            else if(selected.right>strip.right)tabList.scrollLeft+=selected.right-strip.right+4;
        }
        if (focus) tabs[index].focus();
    }

    tabs.forEach((tab, index) => {
        tab.setAttribute('role', 'tab');
        tab.setAttribute('aria-controls', pages[index].id);
        pages[index].setAttribute('role', 'tabpanel');
        pages[index].tabIndex = 0;
        tab.addEventListener('click', event => {
            event.preventDefault();
            activateTab(index);
        });
        tab.addEventListener('keydown', event => {
            let next;
            if (event.key === 'ArrowRight') next = (index + 1) % tabs.length;
            if (event.key === 'ArrowLeft') next = (index - 1 + tabs.length) % tabs.length;
            if (event.key === 'Home') next = 0;
            if (event.key === 'End') next = tabs.length - 1;
            if (next !== undefined) {
                event.preventDefault();
                activateTab(next, true);
            }
        });
    });
    activateTab(0);
}

for (const contactType of document.querySelectorAll('[data-contact-type]')) {
    const form = contactType.closest('form');
    if(form.dataset?.permissionReadonly==='true')continue;
    const field = form.querySelector('[data-salesperson-field]');
    const help = form.querySelector('[data-salesperson-help]');
    const salesperson = field.querySelector('select');
    const sellerStorage = form.querySelector('[data-storage-seller-field]');
    const warehouse = sellerStorage?.querySelector('[data-related-warehouse]');
    const sellerLocation = sellerStorage?.querySelector('[data-related-location]');
    const sellerLocationOptions = sellerLocation ? [...sellerLocation.options].map(option => option.cloneNode(true)) : [];
    function updateSellerLocations() {
        if (!sellerLocation) return;
        const selected = sellerLocation.value;
        const options = sellerLocationOptions.filter(option => !option.value || option.dataset.warehouseId === warehouse?.value);
        sellerLocation.replaceChildren(...options.map(option => option.cloneNode(true)));
        sellerLocation.value = options.some(option => option.value === selected) ? selected : '';
        sellerLocation.disabled = contactType.selectedOptions[0]?.dataset.contactKind !== 'salesperson';
        sellerLocation.dispatchEvent(new Event('change'));
    }
    warehouse?.addEventListener('change', updateSellerLocations);
    const partnerField = form.querySelector('[data-partner-location-field]');
    const partnerSelect = partnerField?.querySelector('select');
    const partnerOptions = partnerSelect ? [...partnerSelect.options].map(option => option.cloneNode(true)) : [];
    function updateSalespersonVisibility() {
        const kind = contactType.selectedOptions[0]?.dataset.contactKind;
        const administratorHelp=form.querySelector('[data-contact-administrator-help]');
        if(administratorHelp)administratorHelp.hidden=contactType.selectedOptions[0]?.textContent.trim().toLocaleLowerCase('es')!=='administrador';
        const isClient = kind === 'client';
        field.hidden = !isClient;
        salesperson.disabled = !isClient;
        help.hidden = isClient || kind === 'waiter';
        const waiterHelp = form.querySelector('[data-waiter-help]');
        if (waiterHelp) waiterHelp.hidden = kind !== 'waiter';
        const noSalespersonHelp = form.querySelector('[data-no-salesperson-help]');
        if (noSalespersonHelp) noSalespersonHelp.hidden = kind === 'waiter';
        if (partnerField) {
            const applicable = kind === 'client' || kind === 'supplier';
            partnerField.hidden = !applicable;
            const selected = partnerSelect.value;
            const options = partnerOptions.filter(option => !option.value || option.dataset.partnerKind === kind);
            partnerSelect.replaceChildren(...options.map(option => option.cloneNode(true)));
            partnerSelect.value = options.some(option => option.value === selected) ? selected : '';
            partnerSelect.disabled = !applicable;
        }
        if (sellerStorage) {
            sellerStorage.hidden = kind !== 'salesperson';
            if (warehouse) warehouse.disabled = kind !== 'salesperson';
            updateSellerLocations();
        }
    }
    contactType.addEventListener('change', updateSalespersonVisibility);
    updateSalespersonVisibility();
}
