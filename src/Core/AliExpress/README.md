# src/Core

The AliExpress mail reader (`AliExpressMailParser`): recognises AliExpress's mails and reads order confirmations, shipping and delivery mails into an order proposal. Shipping and delivery mails bring status and tracking only: their item list is the parcel's, which can hold several orders of one checkout.
Plain PHP 8.2, **no WordPress call**; it implements the modeller's contract `Taxmod\Core\Import\Mail\OrderMailParser`.
Concept: [`docs/pakete/import/module-schnitt.md`](https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/import/module-schnitt.md).
