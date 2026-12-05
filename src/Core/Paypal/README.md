# src/Core

The PayPal mail reader (`PaypalMailParser`): recognises PayPal's mails and reads payment receipts into an order proposal; a payment to a shop another module reads (JLCPCB, eBay …) becomes only «paid», the euro amount for that order's rate (Modeller D-PAYPAL).
Plain PHP 8.2, **no WordPress call**; it implements the modeller's contract `Taxmod\Core\Import\Mail\OrderMailParser`.
Concept: [`docs/pakete/import/module-schnitt.md`](https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/import/module-schnitt.md).
