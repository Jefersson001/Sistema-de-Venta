(() => {
    'use strict';
    const dialogFor = key => document.getElementById('report-dialog-' + key);
    for (const button of document.querySelectorAll('[data-report-open]')) {
        button.addEventListener('click', () => {
            const dialog = dialogFor(button.dataset.reportOpen);
            if (!dialog) return;
            dialog.showModal();
            dialog.querySelector('input:not([type="hidden"]), select')?.focus();
        });
    }
    for (const button of document.querySelectorAll('[data-report-close]')) {
        button.addEventListener('click', () => button.closest('dialog')?.close());
    }
    for (const dialog of document.querySelectorAll('dialog.report-dialog')) {
        // Clic fuera del contenido cierra la ventana.
        dialog.addEventListener('click', event => { if (event.target === dialog) dialog.close(); });
        if (dialog.hasAttribute('data-report-reopen')) dialog.showModal();
    }
    for (const form of document.querySelectorAll('[data-report-form]')) {
        form.addEventListener('submit', event => {
            const from = form.elements.from, to = form.elements.to;
            if (from && to && from.value && to.value && from.value > to.value) {
                event.preventDefault();
                to.setCustomValidity('La fecha final debe ser igual o posterior a la inicial.');
                to.reportValidity();
                to.addEventListener('input', () => to.setCustomValidity(''), {once: true});
                return;
            }
            const format = event.submitter?.value;
            // PDF se abre en otra pestaña y Excel se descarga: la ventana se cierra y la página sigue disponible.
            if (format === 'pdf' || format === 'xlsx') setTimeout(() => form.closest('dialog')?.close(), 50);
        });
    }
})();
