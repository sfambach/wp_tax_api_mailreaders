<?php declare(strict_types=1);

namespace TaxApiMailReaders\Core\Paypal;

use Closure;
use Taxmod\Core\Import\Mail\LineCollector;
use Taxmod\Core\Import\Mail\MailMessage;
use Taxmod\Core\Import\Mail\ShopMailParser;
use Taxmod\Core\Import\Mail\Text;
use Taxmod\Core\Import\OrderProposal;
use Taxmod\Core\Import\ProposalKind;
use Taxmod\Core\Renderer\DecimalText;

/**
 * PayPal: the buyer's receipts — «Beleg für Ihre Zahlung an …», «Sie haben eine Zahlung autorisiert», «<merchant>:
 * <amount> € EUR» — become an order of the platform «PayPal», numbered by the transaction code, with the merchant,
 * items, shipping and total; a refund becomes «refunded». A payment to a shop that has a module of its own (eBay,
 * AliExpress, JLCPCB …) is that module's order: it becomes only «paid», the amount really taken, for that order. Mails
 * without a payment of his are discarded.
 *
 * ```mermaid
 * flowchart LR
 *   M["PayPal mail"] --> C{"transaction code?"}
 *   C -->|no| D["no receipt → discarded"]
 *   C -->|yes| S{"merchant has its own module?"}
 *   S -->|yes| P["paid → rate of that shop's order"]
 *   S -->|no| O["order «PayPal» · refunded"]
 * ```
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/import/module-schnitt.md
 */
final class PaypalMailParser extends ShopMailParser
{
    public const PLATFORM = 'PayPal';

    private const CODE = '/Transaktionscode:?\s+([A-Z0-9]{17})\b/u';
    private const MONTHS = ['januar' => 1, 'februar' => 2, 'märz' => 3, 'april' => 4, 'mai' => 5, 'juni' => 6, 'juli' => 7,
        'august' => 8, 'september' => 9, 'oktober' => 10, 'november' => 11, 'dezember' => 12];

    /**
     * @param Closure(): list<string> $otherShops names of the shops other modules read — asked at parse time, because
     *        modules register in any order
     */
    public function __construct(string $version, private readonly Closure $otherShops)
    {
        parent::__construct('paypal', self::PLATFORM, [ProposalKind::Ordered, ProposalKind::Refunded, ProposalKind::Paid], [], $version);
    }

    public function recognises(MailMessage $mail): bool
    {
        return str_contains($mail->senderDomain(), 'paypal');
    }

    public function parse(MailMessage $mail): OrderProposal
    {
        $lines = $mail->lines();
        $text = $mail->subject . "\n" . implode("\n", $lines);
        $kind = self::kind($text);

        if ($kind === null || preg_match(self::CODE, $text, $code) !== 1) {
            return new OrderProposal(self::PLATFORM, '', ProposalKind::NoReceipt);
        }

        $merchant = self::merchant($lines, $mail->subject);

        [$total, $currency] = Text::money(Text::after($lines, 'Gesamtbetrag') ?? Text::after($lines, 'Gesamtbetrag des Einkaufs')
            ?? Text::after($lines, 'Gesamtbetrag dieser Transaktion:')) + [null, null];

        if ($total === null) {
            [$total, $currency] = self::paidSum($text);
        }

        $shop = $merchant === null ? null : $this->ownShop($merchant);

        if ($shop !== null) {
            return $kind === ProposalKind::Ordered && $total !== null
                ? $this->payment($shop, $merchant, $code[1], $lines, $mail, $total, $currency)
                : new OrderProposal(self::PLATFORM, $code[1], ProposalKind::NoReceipt, counterparty: $merchant);
        }

        [$shipping] = Text::money(Text::after($lines, 'Versand') ?? Text::after($lines, 'Versand und Verpackung'));

        return new OrderProposal(
            self::PLATFORM,
            $code[1],
            $kind,
            self::paidOn($lines) ?? $mail->date?->format('Y-m-d'),
            $currency ?? 'EUR',
            $kind === ProposalKind::Ordered ? self::items($lines)->lines() : [],
            $shipping === null || $shipping == 0.0 ? null : Text::decimal($shipping),
            Text::decimal($total),
            $merchant,
            source: 'mail',
            externalId: $mail->messageId !== '' ? $mail->messageId : null,
        );
    }

    /** Null: not a payment of his — money he received, security notices, advertising. */
    private static function kind(string $text): ?ProposalKind
    {
        $lower = mb_strtolower($text);

        return match (true) {
            str_contains($lower, 'rückzahlung') || str_contains($lower, 'erstattung') => ProposalKind::Refunded,
            str_contains($lower, 'zahlung erhalten') || str_contains($lower, 'geld erhalten') => null,
            str_contains($lower, 'zahlung an') || str_contains($lower, 'zahlung gesendet') || str_contains($lower, 'autorisiert')
                || preg_match('/sie haben .{1,40} an .+ gezahlt/u', $lower) === 1 => ProposalKind::Ordered,
            default => null,
        };
    }

    /** @param list<string> $lines */
    private static function merchant(array $lines, string $subject): ?string
    {
        $name = Text::after($lines, 'Händler') ?? Text::after($lines, 'Zahlung an');

        if ($name === null && preg_match('/^Beleg für Ihre Zahlung an (.+)$/u', $subject, $match) === 1) {
            $name = $match[1];
        }

        return $name === null || trim($name) === '' ? null : trim($name);
    }

    /** The name of the shop another module reads, when the merchant is that shop. */
    private function ownShop(string $merchant): ?string
    {
        $squeezed = self::squeeze($merchant);

        foreach (($this->otherShops)() as $shop) {
            $key = self::squeeze($shop);

            if ($key !== '' && $key !== self::squeeze(self::PLATFORM) && str_contains($squeezed, $key)) {
                return $shop;
            }
        }

        return null;
    }

    /**
     * ⚠️ *A payment to a shop another module reads never becomes an order of its own: it tells the inbox what was really paid,
     * so the order that module brings gets the rate of that payment (JLC names dollars, PayPal the euro taken). Stefan,
     * 2026-12-05: «soll ja nicht die bestellung damit anlegen aber vielleicht aktualisieren». The order number, where the
     * receipt names one, finds the order; without one the inbox looks by shop, day and amount (Modeller D-1717).*
     *
     * @param list<string> $lines
     */
    private function payment(string $shop, string $merchant, string $code, array $lines, MailMessage $mail, float $total, ?string $currency): OrderProposal
    {
        $number = trim((string) Text::after($lines, 'Bestellnummer'));

        return new OrderProposal(
            $shop,
            $number !== '' ? $number : $code,
            ProposalKind::Paid,
            self::paidOn($lines) ?? $mail->date?->format('Y-m-d'),
            $currency ?? 'EUR',
            total: Text::decimal($total),
            counterparty: $merchant,
            source: 'mail',
            externalId: $code,
            numberMissing: $number === '',
        );
    }

    /** @return array{0: ?string, 1: ?string} «Sie haben 300,95 € EUR an JLCPCB gezahlt» — a receipt without «Gesamtbetrag» */
    private static function paidSum(string $text): array
    {
        if (preg_match('/Sie haben ([\d.,]+\s*€?\s*[A-Z]{3}) an .+ gezahlt/u', $text, $match) !== 1) {
            return [null, null];
        }

        return Text::money($match[1]) + [null, null];
    }

    private static function squeeze(string $name): string
    {
        return preg_replace('/[^a-z0-9]/', '', mb_strtolower($name)) ?? '';
    }

    /**
     * The day of the payment: «Transaktionsdatum» or, in the receipt since 2026-12 (template RT000403), «Date» — the mail's
     * own date is PayPal's Pacific time and can be the day before.
     *
     * @param list<string> $lines
     */
    private static function paidOn(array $lines): ?string
    {
        return self::date(Text::after($lines, 'Transaktionsdatum') ?? Text::after($lines, 'Date') ?? Text::after($lines, 'Datum'));
    }

    /** «20.10.2026» (receipt) or «19. Oktober 2026» (authorisation). */
    private static function date(?string $text): ?string
    {
        $text = trim((string) $text);

        if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $text, $m) === 1) {
            return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        }

        if (preg_match('/^(\d{1,2})\.\s*(\p{L}+)\s+(\d{4})$/u', $text, $m) === 1 && isset(self::MONTHS[mb_strtolower($m[2])])) {
            return sprintf('%04d-%02d-%02d', $m[3], self::MONTHS[mb_strtolower($m[2])], $m[1]);
        }

        return null;
    }

    /**
     * Items stand before «Zwischensumme»: title, «Menge: n», maybe «Produkt-ID: …», unit price (receipt); or title,
     * «Artikelnummer: … | price» (authorisation); or, in the receipt since 2026-12, a table under «Beschreibung Einzelpreis
     * Menge Betrag» with four lines per item: title, unit price, quantity, amount. Without its items the receipt started
     * no order and waited in the inbox (2026-12-21).
     *
     * @param list<string> $lines
     */
    private static function items(array $lines): LineCollector
    {
        $items = new LineCollector();
        $table = array_search('Beschreibung Einzelpreis Menge Betrag', $lines, true);

        if ($table !== false) {
            for ($k = $table + 1; isset($lines[$k + 3]); $k += 4) {
                [$price] = Text::money($lines[$k + 1]) + [null];
                $count = DecimalText::typed($lines[$k + 2]);

                if ($price === null || $count === null || Text::money($lines[$k + 3])[0] === null) {
                    break;
                }

                $items->add($lines[$k], (float) $count, $price, null);
            }

            return $items;
        }

        $end = array_search('Zwischensumme', $lines, true);
        $end = $end === false ? count($lines) : $end;

        for ($k = 1; $k < $end; $k++) {
            if (preg_match('/^Menge:\s*(\d+)$/u', $lines[$k], $quantity) === 1) {
                $article = null;
                $price = null;

                for ($j = $k + 1; $j < $end && $j <= $k + 2; $j++) {
                    if (preg_match('/^Produkt-ID:\s*(\S+)$/u', $lines[$j], $id) === 1) {
                        $article = $id[1];
                    } elseif ($price === null) {
                        [$price] = Text::money($lines[$j]);
                    }
                }

                $items->add($lines[$k - 1], (float) $quantity[1], $price, $article);
            } elseif (preg_match('/^Artikelnummer:\s*(.*?)\s*\|\s*(.+)$/u', $lines[$k], $row) === 1) {
                [$price] = Text::money($row[2]);
                $title = $k - 1;

                // The long form repeats the price beneath the title.
                while ($title > 0 && preg_match('/^[\d.,]+\s*(€|EUR)(\s+[A-Z]{3})?$/u', $lines[$title]) === 1) {
                    $title--;
                }

                $items->add($lines[$title], null, $price, $row[1] !== '' ? $row[1] : null);
            }
        }

        return $items;
    }
}
