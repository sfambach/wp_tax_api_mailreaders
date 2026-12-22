<?php declare(strict_types=1);

namespace TaxApiMailReaders\Tests\Core\AliExpress;

use PHPUnit\Framework\TestCase;
use TaxApiMailReaders\Core\AliExpress\AliExpressMailParser;
use Taxmod\Core\Import\Mail\MimeParser;

/**
 * Each expectation is what the Python importer (legacy/ in Taxmod Mail) read from the same synthetic mail.
 */
final class AliExpressMailParserTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function read(string $fixture): array
    {
        $parser = new AliExpressMailParser('0.0.1');
        $mail = (new MimeParser())->parse(1, (string) file_get_contents(__DIR__ . '/fixtures/' . $fixture . '.eml'));
        self::assertTrue($parser->recognises($mail), 'not recognised: ' . $fixture);

        return $parser->parse($mail)->toArray();
    }

    public function testAliExpressAwaitingConfirmation(): void
    {
        $order = self::read('a1');

        self::assertSame(['8123456789012345678', '12.34'], [$order['order_number'], $order['total']]);
        self::assertSame(['ESP32 DevKit', 'USB-C Kabel'], array_column($order['lines'], 'title'));
        self::assertSame([3.0, 2.0], array_column($order['lines'], 'quantity'));
    }

    public function testAliExpressShippedCarriesNoOrderDate(): void
    {
        $order = self::read('a2');

        self::assertSame(['8123456789012345678', 'shipped', null, '2024-10-21'], [$order['order_number'], $order['kind'], $order['order_date'], $order['shipped_date']]);
        self::assertSame(['LP00123456789012'], $order['tracking']);
    }

    public function testItNamesWhatItReads(): void
    {
        self::assertNotSame([], (new AliExpressMailParser('1.2.3'))->kinds());
        self::assertSame('1.2.3', (new AliExpressMailParser('1.2.3'))->version());
    }

    public function testParcelMailNamesOnlyItsTrackingNumber(): void
    {
        $order = self::read('a3');

        self::assertSame(['shipped', true, ['00340400000000000001']], [$order['kind'], $order['number_missing'], $order['tracking']]);
        self::assertSame([], $order['lines'], 'a parcel lists its items, not one order\'s');
    }

    public function testATitleCutShortKeepsItsPlaceBeforeTheVariant(): void
    {
        $order = self::read('a4');

        self::assertSame(['3000000000000001', 'shipped', '50.57'], [$order['order_number'], $order['kind'], $order['total']]);
        self::assertSame([], $order['lines'], 'a shipping mail lists the parcel, not the order');
    }

    public function testAReviewRequestIsNoOrderMail(): void
    {
        self::assertSame(['no_receipt', ''], [self::read('a5')['kind'], self::read('a5')['order_number']]);
    }

    public function testAnEnglishParcelMailIsReadLikeAGermanOne(): void
    {
        $parcel = self::read('a6');

        self::assertSame(['shipped', true, ['00340400000000000002'], '2026-10-25'], [$parcel['kind'], $parcel['number_missing'], $parcel['tracking'], $parcel['shipped_date']]);
        self::assertSame([], $parcel['lines']);
    }

    public function testAnOrderOfOneItemPricesItThroughTheOrderSum(): void
    {
        $order = self::read('a7');

        self::assertSame(['ordered', '4.4'], [$order['kind'], $order['total']]);
        self::assertSame(['100Pcs JST XH2.54 2/3/4/5 Pin...'], array_column($order['lines'], 'title'));
        self::assertSame(['2.2'], array_column($order['lines'], 'unit_price'));
        self::assertSame(['https://ae-pic-a1.aliexpress-media.com/kf/S1.jpg'], array_column($order['lines'], 'image_url'), 'D-1079');
    }

    public function testAEuroPriceBeforeTheQuantityIsTheUnitPrice(): void
    {
        $order = self::read('a8');

        self::assertSame(['ESP32 DevKit', 'USB-C Kabel'], array_column($order['lines'], 'title'));
        self::assertSame(['3.15', null], array_column($order['lines'], 'unit_price'));
        self::assertSame([], array_column($order['lines'], 'image_url'), 'one picture for two items goes to neither');
    }

    public function testADollarPriceIsNoUnitPriceOfAEuroOrder(): void
    {
        self::assertSame([null, null], array_column(self::read('a1')['lines'], 'unit_price'));
    }

    public function testAnEnglishOrderStatusNamesItsOrder(): void
    {
        $order = self::read('a9');

        self::assertSame(['8123456789012345678', 'shipped'], [$order['order_number'], $order['kind']]);
    }

    /** 2026-12-22 (D-1813): one parcel of a checkout of four orders gave one order the other orders' items and one variant less. */
    public function testAParcelOfSeveralOrdersGivesNoneOfThemItsItems(): void
    {
        $order = self::read('a11');

        self::assertSame(['8123456789012387970', 'shipped', '2026-12-13'], [$order['order_number'], $order['kind'], $order['shipped_date']]);
        self::assertSame([], $order['lines']);
    }

    public function testTheShippersOwnParcelNumberCounts(): void
    {
        self::assertSame(['AP00100000000001'], self::read('a10')['tracking']);
    }
}
