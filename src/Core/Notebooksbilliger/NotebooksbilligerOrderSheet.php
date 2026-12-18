<?php declare(strict_types=1);

namespace TaxApiMailReaders\Core\Notebooksbilliger;

use Smalot\PdfParser\Parser;
use Taxmod\Core\Import\Mail\Text;

/**
 * The PDF «Auftragsbestätigung» of notebooksbilliger.de: date, items (article number, title over one or more lines, then
 * «quantity VAT% unit price line total»), shipping and final sum. The mail itself names none of these.
 */
final class NotebooksbilligerOrderSheet
{
    /** «1113328 TAB Samsung Galaxy A11+ WiFi Sil» — an article number opens an item. */
    private const ITEM = '/^(\d{5,9})\s+(\S.*)$/u';
    /** «1 19% 309,00 309,00» closes it. */
    private const AMOUNTS = '/^(\d+)\s+\d{1,2}\s?%\s+([\d.]+,\d{2})\s+([\d.]+,\d{2})$/u';

    /** @param list<array{article: string, title: string, quantity: float, unitPrice: ?float}> $items */
    private function __construct(
        public readonly array $items,
        public readonly ?string $date,
        public readonly ?float $shipping,
        public readonly ?float $total,
    ) {
    }

    /** Null when the bytes are no readable PDF. */
    public static function read(string $pdf): ?self
    {
        try {
            $text = (new Parser())->parseContent($pdf)->getText();
        } catch (\Throwable) {
            // An unreadable sheet leaves the order without items; number and date still count.
            return null;
        }

        return self::fromText($text);
    }

    public static function fromText(string $text): self
    {
        $items = [];
        $open = null;
        $date = null;
        $shipping = null;
        $total = null;

        foreach (preg_split('/\R/u', mb_scrub($text, 'UTF-8')) ?: [] as $raw) {
            // The PDF text separates words by tabs or runs of spaces; one space reads the same in both.
            $line = trim((string) preg_replace('/\s+/u', ' ', $raw));

            if ($line === '') {
                continue;
            }

            if ($date === null && preg_match('/^Datum\s+(\d{2})\.(\d{2})\.(\d{4})$/', $line, $day) === 1) {
                $date = sprintf('%s-%s-%s', $day[3], $day[2], $day[1]);
            } elseif (preg_match('/^Endsumme:?\s+([\d.]+,\d{2})$/u', $line, $sum) === 1) {
                $total = Text::number($sum[1]);
            } elseif (preg_match('/^Versandkosten:?\s+([\d.]+,\d{2})$/u', $line, $cost) === 1) {
                $shipping = Text::number($cost[1]);
            } elseif ($open !== null && preg_match(self::AMOUNTS, $line, $amounts) === 1) {
                $items[] = ['article' => $open[0], 'title' => implode(' ', $open[1]), 'quantity' => (float) $amounts[1], 'unitPrice' => Text::number($amounts[2])];
                $open = null;
            } elseif (preg_match(self::ITEM, $line, $item) === 1 && ! str_contains($line, '%')) {
                $open = [$item[1], [$item[2]]];
            } elseif ($open !== null) {
                $open[1][] = $line;
            }
        }

        return new self($items, $date, $shipping, $total);
    }
}
