/* Sales order form: when the customer changes, load that customer's addresses into the billing / shipping pickers.
   Only labels the user may see are returned by the server (contact data is masked without permission). */
(function () {
    'use strict';
    const customer = document.querySelector('[data-sales-customer]');
    if (!customer) return;
    const pickers = Array.from(document.querySelectorAll('[data-sales-address]'));
    customer.addEventListener('change', () => {
        pickers.forEach((sel) => { while (sel.options.length > 1) sel.remove(1); });
        if (!customer.value) return;
        const url = customer.dataset.addressUrl.replace('__ID__', encodeURIComponent(customer.value));
        fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then((r) => (r.ok ? r.json() : []))
            .then((rows) => {
                rows.forEach((a) => {
                    const sel = pickers.find((p) => p.dataset.salesAddress === a.type);
                    if (!sel) return;
                    const o = document.createElement('option');
                    o.value = String(a.id);
                    o.textContent = a.label;
                    sel.appendChild(o);
                });
            })
            .catch(() => {});
    });
})();

/* Print buttons (picking lists, package labels): [data-print] opens the browser print dialog. */
document.addEventListener('click', (e) => {
    const b = e.target.closest('[data-print]');
    if (b) {
        e.preventDefault();
        window.print();
    }
});
