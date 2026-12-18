# src/Core/Notebooksbilliger

The notebooksbilliger.de mail reader (`NotebooksbilligerMailParser`): reads the order confirmation (items from the attached
PDF, read by `NotebooksbilligerOrderSheet`), the shipping confirmation (DHL tracking number) and the delivery mail into an
order proposal, all keyed by the shop's order number «B…». The first mail («… ist eingegangen und wird geprüft») and the
invoice name only the web number «NBB-…» and are left to the confirmation.
Plain PHP 8.2, **no WordPress call**; it implements the modeller's contract `Taxmod\Core\Import\Mail\OrderMailParser`.
