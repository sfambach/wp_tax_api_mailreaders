<?php declare(strict_types=1);

namespace TaxApiMailReaders\Tests\Core\Notebooksbilliger;

use PHPUnit\Framework\TestCase;
use TaxApiMailReaders\Core\Notebooksbilliger\NotebooksbilligerMailParser;
use TaxApiMailReaders\Core\Notebooksbilliger\NotebooksbilligerOrderSheet;
use Taxmod\Core\Import\Mail\MimeParser;

/** Synthetic mails shaped like notebooksbilliger.de's of December 2026 (numbers, names and prices made up). */
final class NotebooksbilligerMailParserTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function read(string $fixture): array
    {
        $parser = new NotebooksbilligerMailParser('0.0.1');
        $mail = (new MimeParser())->parse(1, (string) file_get_contents(__DIR__ . '/fixtures/' . $fixture . '.eml'));
        self::assertTrue($parser->recognises($mail), 'not recognised: ' . $fixture);

        return $parser->parse($mail)->toArray();
    }

    public function testConfirmationTakesTheItemsFromThePdf(): void
    {
        $order = self::read('n1');

        self::assertSame(['notebooksbilliger', 'B1234567', 'ordered', '2026-02-01', '4.99', '314.99'],
            [$order['platform'], $order['order_number'], $order['kind'], $order['order_date'], $order['shipping_cost'], $order['total']]);
        self::assertSame([
            ['title' => 'TAB Beispiel Tablet 11 WiFi Sil 8+256', 'quantity' => 1.0, 'unit_price' => '299', 'article_number' => '1234567'],
            ['title' => 'USB-C Kabel 1 m', 'quantity' => 2.0, 'unit_price' => '5.5', 'article_number' => '7654321'],
        ], $order['lines']);
    }

    public function testShippingConfirmationNamesTheTrackingNumber(): void
    {
        $order = self::read('n2');

        self::assertSame(['shipped', 'B1234567', ['00340434000000000001']], [$order['kind'], $order['order_number'], $order['tracking']]);
    }

    public function testDeliveryMail(): void
    {
        $order = self::read('n3');

        self::assertSame(['delivered', 'B1234567'], [$order['kind'], $order['order_number']]);
    }

    public function testTheFirstMailAndAnnouncementsOpenNoOrder(): void
    {
        self::assertSame('no_receipt', self::read('n4')['kind']);
        self::assertSame('no_receipt', self::read('n5')['kind']);
    }

    /** The real sheet's text as the PDF library returns it: words split by tabs, the title over two lines. */
    public function testSheetTextWithTabs(): void
    {
        $sheet = NotebooksbilligerOrderSheet::fromText("A-Nummer\tB1234567\nDatum\t13.12.2026\nLieferung 1 von 1\n1113328\tTAB Samsung Galaxy A11+ WiFi Sil\n8+256\n1\t19%\t309,00\t309,00\nSumme Positionen:\t309,00\nBerechnungsgrundlage für Mehrwertsteuer 19%\t259,66\nEndsumme:\t309,00");

        self::assertSame('2026-12-13', $sheet->date);
        self::assertSame(309.0, $sheet->total);
        self::assertSame([['article' => '1113328', 'title' => 'TAB Samsung Galaxy A11+ WiFi Sil 8+256', 'quantity' => 1.0, 'unitPrice' => 309.0]], $sheet->items);
    }

    public function testItNamesWhatItReads(): void
    {
        self::assertSame('1.2.3', (new NotebooksbilligerMailParser('1.2.3'))->version());
        self::assertCount(3, (new NotebooksbilligerMailParser('1.2.3'))->kinds());
    }
}
