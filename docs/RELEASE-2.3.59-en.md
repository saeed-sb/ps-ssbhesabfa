# ssbhesabfa 2.3.59

Website installment orders use the configured gateway contact for the full receipt and a separate expense for the full gateway fee. Exact verified checkout, deposit and balance-payment identities are matched independently of Vendor Pay. Invoices retain recorded selling prices and include a native payment surcharge once when it is stored separately from product lines.

Manual Gateway Payment has an independent per-gateway selector for base receipt with net fee income or full receipt with fee expense. Both choices use the gateway contact; the default for a new manual configuration is the base/net method. Saved accounting plans retain their original method, destination, amounts and request identities on retries. Payment Methods now has one section per gateway with its name in the header.

The customer amount-payment toggle and independent accounting selector are delivered separately in Payment Hub 2.1.14. The module upgrade performs no accounting replay or financial setting migration. Existing activation cutoffs and gateway configuration remain in place.

Standalone regressions cover both receipt methods, full fee expenses, invoice surcharges, pending receipts on return, edited records, partial retries and duplicate prevention. Additional identity checks were executed against connection-local temporary MySQL data without financial API writes.
