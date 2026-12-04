<?php /** How the analytics figures are calculated (shown on the dashboard and overview). */ ?>
<details class="card app-card mb-4 small definitions"><summary class="card-header">How these figures are calculated</summary><div class="card-body">
    <ul class="mb-0 ps-3">
        <li><b>Date basis:</b> orders by order date, invoices by invoice date, dispatches by dispatch date. All within your analytics scope and filters.</li>
        <li><b>Committed orders:</b> confirmed, on hold, processing, ready for fulfillment, partially fulfilled or fulfilled. Drafts, pending confirmation, cancelled and rejected orders never count in values.</li>
        <li><b>Gross value</b> = item quantity × price as entered, before discounts. <b>Discounts</b> = item discounts + order discounts. <b>Taxable value</b> = gross − discounts (tax-inclusive prices: without the tax). <b>Order value</b> = taxable value + tax + shipping + other charges + round-off, as stored on the orders.</li>
        <li><b>Net invoiced value</b> = Σ grand total of posted invoices (pending, cancelled and reversed invoices excluded). <b>Invoiced quantity</b> = quantity on those invoices.</li>
        <li><b>Average order value</b> = order value ÷ committed orders. <b>Cancellation rate</b> = cancelled + rejected ÷ all orders except drafts. <b>Fulfillment rate</b> = fully dispatched ÷ committed orders. <b>Invoicing rate</b> = committed orders fully covered by posted invoices ÷ committed orders.</li>
        <li><b>Payment figures</b> use the payment status recorded on each order — not bank receipts. "Outstanding invoice value" = posted invoices whose order is not marked paid. Marketplace order value is not a bank receipt.</li>
        <li><b>Average fulfillment time</b> = from order confirmation to the last posted dispatch, for fully dispatched orders. <b>Average delivery time</b> = delivery date − dispatch date for shipments confirmed as delivered.</li>
        <li>Order value is booked sales, not revenue received; tax is not income. Revenue, receivables and profit statements are Phase 12; settlements are Phase 10. Customer returns are recorded in Sales Returns and are not deducted from these sales figures.</li>
    </ul>
</div></details>
