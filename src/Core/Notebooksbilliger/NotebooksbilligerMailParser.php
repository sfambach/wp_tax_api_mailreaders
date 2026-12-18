<?php declare(strict_types=1);

namespace TaxApiMailReaders\Core\Notebooksbilliger;

use Taxmod\Core\Import\Mail\LineCollector;
use Taxmod\Core\Import\Mail\MailMessage;
use Taxmod\Core\Import\Mail\ShopMailParser;
use Taxmod\Core\Import\Mail\Text;
use Taxmod\Core\Import\OrderProposal;
use Taxmod\Core\Import\ProposalKind;

/**
 * notebooksbilliger.de: order confirmation (items from the attached PDF), shipping confirmation (DHL tracking number) and
 * delivery mail. All three name the shop's order number «B…»; the first mail («Ihre Bestellung … ist eingegangen») and the
 * invoice name only the web number «NBB-…», so they are left to the confirmation instead of opening a second order.
 *
 * ```mermaid
 * flowchart LR
 *   A["Auftragsbestätigung B… (PDF)"] --> O["ordered + items"]
 *   V["Versandbestätigung B…"] --> S["shipped + tracking"]
 *   Z["Viel Freude … (B…)"] --> D["delivered"]
 *   E["eingegangen / Rechnung / Ankündigung"] --> N["no receipt"]
 * ```
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/import/module-schnitt.md
 */
final class NotebooksbilligerMailParser extends ShopMailParser
{
    private const MERCHANT = 'notebooksbilliger.de AG';
    private const NUMBER = '/\b(B\d{6,10})\b/';

    public function __construct(string $version)
    {
        parent::__construct('notebooksbilliger', 'notebooksbilliger', [ProposalKind::Ordered, ProposalKind::Shipped, ProposalKind::Delivered],
            ['notebooksbilliger.de', 'nbb.com'], $version);
    }

    public function parse(MailMessage $mail): OrderProposal
    {
        $text = implode("\n", $mail->lines());

        if (preg_match(self::NUMBER, $mail->subject, $found) !== 1 && preg_match(self::NUMBER, $text, $found) !== 1) {
            return new OrderProposal($this->shopName(), '', ProposalKind::NoReceipt);
        }

        $number = $found[1];

        if (str_starts_with($mail->subject, 'Auftragsbestätigung')) {
            return $this->confirmation($mail, $number);
        }

        $tracking = preg_match('/(?:Trackingnummer|Sendungsnummer):?\s*(\d{12,22})/u', $text, $code) === 1 ? [$code[1]] : [];

        if (str_starts_with($mail->subject, 'Versandbestätigung')) {
            return new OrderProposal($this->shopName(), $number, ProposalKind::Shipped, counterparty: self::MERCHANT,
                shippedDate: $mail->date?->format('Y-m-d'), trackingNumbers: $tracking, shipper: str_contains($text, 'DHL') ? 'DHL' : null);
        }

        if (str_contains($text, 'erfolgreich') && str_contains($text, 'zugestellt')) {
            return new OrderProposal($this->shopName(), $number, ProposalKind::Delivered, counterparty: self::MERCHANT, trackingNumbers: $tracking);
        }

        // Announcements («kommt bald», «Lieferankündigung») repeat what the shipping mail said.
        return new OrderProposal($this->shopName(), $number, ProposalKind::NoReceipt, counterparty: self::MERCHANT);
    }

    private function confirmation(MailMessage $mail, string $number): OrderProposal
    {
        $pdf = $mail->pdfs()[0] ?? null;
        $sheet = $pdf === null ? null : NotebooksbilligerOrderSheet::read($pdf->content);
        $items = new LineCollector();

        foreach ($sheet->items ?? [] as $item) {
            $items->add($item['title'], $item['quantity'], $item['unitPrice'], $item['article']);
        }

        return new OrderProposal($this->shopName(), $number, ProposalKind::Ordered, $sheet?->date ?? $mail->date?->format('Y-m-d'), 'EUR',
            $items->lines(), Text::decimal($sheet?->shipping), Text::decimal($sheet?->total), self::MERCHANT);
    }
}
