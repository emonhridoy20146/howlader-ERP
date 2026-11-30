<?php

return [
    // Yearly Collection Sheet: widest year range (12 month columns per year) the sheet will render.
    'yearly_collection_max_years' => 3,

    // Representative-wise sales: also count active installment invoices (status 'active'), the same set the
    // dashboard and sales reports count as sales (SalesInvoice::countedAsPostedSale). Off = posted invoices only,
    // as before. See docs/hr/payment-attribution.md.
    'representative_sales_include_active_installments' => (bool) env('REPORTS_REP_SALES_INCLUDE_INSTALLMENTS', false),
];
