<?php declare(strict_types=1);

namespace TaxApiMailReaders\Core\Reichelt;

use Taxmod\Core\Import\Mail\MailMessage;
use Taxmod\Core\Import\Mail\LineCollector;
use Taxmod\Core\Import\Mail\ParserException;
use Taxmod\Core\Import\Mail\ShopMailParser;
use Taxmod\Core\Import\Mail\Text;
use Taxmod\Core\Import\OrderProposal;
use Taxmod\Core\Import\ProposalKind;

/**
 * reichelt: order confirmation (two layouts), shipping info (tracking number), customer service about an order.
 * Moved here from Taxmod Mail (D-1006). Port of legacy/kaeufe-import/kaeufe_import/shops/reichelt.py.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/import/module-schnitt.md
 */
final class ReicheltMailParser extends ShopMailParser
{

    private const NUMBER = '/Bearbeitungsnummer I-(\d{6})|Bestellung I-(\d{6})|I-Net-Nummer (\d{6})|I-Net Nummer[^\n]*\n[^\n]*\n(\d{6})/';
    private const MERCHANT = 'reichelt elektronik';

    public function __construct(string $version)
    {
        parent::__construct('reichelt', 'Reichelt', [ProposalKind::Ordered, ProposalKind::Shipped], [], $version);
    }

    public function recognises(MailMessage $mail): bool
    {
        return str_contains($mail->senderDomain(), 'reichelt');
    }

    public function parse(MailMessage $mail): OrderProposal
    {
        $lines = $mail->lines();
        $text = implode("\n", $lines);

        $number = self::orderNumber($mail->subject, $text);

        if ($number === null) {
            if (preg_match('/Auftrag:?\s*(\d{7})/', $mail->subject, $order) === 1) {
                return new OrderProposal($this->shopName(), 'Auftrag ' . $order[1], ProposalKind::Other, counterparty: self::MERCHANT);
            }

            return new OrderProposal($this->shopName(), '', ProposalKind::NoReceipt);
        }

        if (str_contains($mail->fromAddress, 'versandinfo')) {
            $tracking = preg_match('/Sendungsnummer lautet (\w+)/', $text, $found) === 1 ? [$found[1]] : [];

            return new OrderProposal($this->shopName(), $number, ProposalKind::Shipped, counterparty: self::MERCHANT,
                shippedDate: $mail->date?->format('Y-m-d'), trackingNumbers: $tracking);
        }

        $items = new LineCollector();
        $shipping = null;
        $total = null;
        $overview = array_search('Bestellübersicht', $lines, true);
        $older = array_search('Ihre bestellten Artikel:', $lines, true);

        if ($overview !== false) {
            // article number / text / quantity / unit price
            $k = $overview + 1;

            while ($k + 3 < count($lines) && $lines[$k] !== 'Zwischensumme') {
                if (preg_match('/^\d+$/', $lines[$k + 2]) === 1 && Text::money($lines[$k + 3])[0] !== null) {
                    $items->add($lines[$k + 1], (float) $lines[$k + 2], Text::money($lines[$k + 3])[0], $lines[$k]);
                    $k += 4;
                } else {
                    $k++;
                }
            }

            $shipping = Text::money(Text::after($lines, 'Versandkosten*'))[0];
            $total = Text::money(Text::after($lines, 'Gesamtpreis'))[0];
        } elseif ($older !== false) {
            // older layout: article number / text / quantity / line total (net below)
            $k = $older + 5;

            while ($k + 3 < count($lines)) {
                if (preg_match('/^\d+$/', $lines[$k + 2]) === 1 && Text::money($lines[$k + 3])[0] !== null) {
                    $quantity = (int) $lines[$k + 2];
                    $lineTotal = (float) Text::money($lines[$k + 3])[0];
                    $items->add($lines[$k + 1], (float) $quantity, $quantity > 0 ? round($lineTotal / $quantity, 4) : null, $lines[$k]);
                    $k += 4;

                    if ($k < count($lines) && str_contains($lines[$k], 'netto')) {
                        $k++;
                    }
                } else {
                    $k++;

                    if (preg_match('/^(Versand|Gesamt|Summe|Zwischensumme)/', $lines[$k - 1]) === 1) {
                        break;
                    }
                }
            }

            foreach ($lines as $index => $line) {
                $next = isset($lines[$index + 1]) ? Text::money($lines[$index + 1])[0] : null;

                if (str_starts_with($line, 'Versand') && $shipping === null && $next !== null) {
                    $shipping = $next;
                }

                if (preg_match('/^(Gesamtbetrag|Gesamtpreis|Gesamtsumme|Summe)/', $line) === 1 && $next !== null) {
                    $total = $next;
                }
            }
        }

        $ordered = preg_match('/Bestellung vom (\d{1,2})\.(\d{1,2})\.(\d{4})/', $mail->subject, $date) === 1
            ? sprintf('%04d-%02d-%02d', $date[3], $date[2], $date[1])
            : $mail->date?->format('Y-m-d');

        return new OrderProposal($this->shopName(), $number, ProposalKind::Ordered, $ordered, 'EUR', $items->lines(),
            Text::decimal($shipping), Text::decimal($total), self::MERCHANT);
    }

    /**
     * ⚠️ *The order is found again by its number alone (D-953), so one order must get the same number from every mail. The
     * number in the subject wins; without one, the text must name exactly one — before, the first one in the text won, and a
     * mail that also named another order's number filed this order a second time (Reichelt I-912693 beside I-915448,
     * Stefan 2026-12-22). A mail that names several lands with the unreadable mails instead of a guessed order.*
     *
     * @return string|null «I-123456», null when the mail names none
     */
    private static function orderNumber(string $subject, string $text): ?string
    {
        $subjectNumbers = self::numbers($subject);

        if ($subjectNumbers !== []) {
            return 'I-' . $subjectNumbers[0];
        }

        $textNumbers = self::numbers($text);

        if (count($textNumbers) > 1) {
            throw new ParserException(sprintf(
                'Reichelt: the mail names several order numbers (%s) and none in the subject; which one is the order cannot be told, so none is filed.',
                implode(', ', array_map(static fn (string $number): string => 'I-' . $number, $textNumbers))
            ));
        }

        return $textNumbers === [] ? null : 'I-' . $textNumbers[0];
    }

    /** @return list<string> the distinct I-numbers (digits only) a text names, in order of appearance */
    private static function numbers(string $text): array
    {
        if (preg_match_all(self::NUMBER, $text, $matches, PREG_SET_ORDER) === 0) {
            return [];
        }

        $numbers = [];

        foreach ($matches as $match) {
            $numbers[] = (string) current(array_filter(array_slice($match, 1), static fn (string $group): bool => $group !== ''));
        }

        return array_values(array_unique($numbers));
    }

}
