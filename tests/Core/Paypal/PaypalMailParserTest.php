<?php declare(strict_types=1);

namespace TaxApiMailReaders\Tests\Core\Paypal;

use PHPUnit\Framework\TestCase;
use TaxApiMailReaders\Core\Paypal\PaypalMailParser;
use Taxmod\Core\Import\Mail\MimeParser;

/**
 * The sample mails are synthetic, laid out like four real PayPal mails of October 2026 (receipt, authorisation, eBay
 * authorisation); refund and notice mails have no real sample yet.
 */
final class PaypalMailParserTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function read(string $fixture): array
    {
        $parser = new PaypalMailParser('0.0.1', static fn (): array => ['eBay', 'AliExpress', 'JLCPCB']);
        $mail = (new MimeParser())->parse(1, (string) file_get_contents(__DIR__ . '/fixtures/' . $fixture . '.eml'));
        self::assertTrue($parser->recognises($mail), 'not recognised: ' . $fixture);

        return $parser->parse($mail)->toArray();
    }

    public function testAReceiptBecomesAnOrderNumberedByItsTransactionCode(): void
    {
        $order = self::read('p1');

        self::assertSame(['PayPal', '4AB00000CD0000001', 'ordered', '2026-10-18'], [$order['platform'], $order['order_number'], $order['kind'], $order['order_date']]);
        self::assertSame(['Bastelladen GmbH', '30.44', '3.99', 'EUR'], [$order['counterparty'], $order['total'], $order['shipping_cost'], $order['currency']]);
        self::assertSame(['Lötzinn 0,5 mm 100 g'], array_column($order['lines'], 'title'));
        self::assertSame([5.0], array_column($order['lines'], 'quantity'));
        self::assertSame(['5.29'], array_column($order['lines'], 'unit_price'));
        self::assertSame('mail', $order['source']);
    }

    public function testTheReceiptWithItsItemsInATableBecomesAnOrder(): void
    {
        // Laid out like the real receipt of 2026-12-18 (template RT000403), which started no order: no items, no total.
        $order = self::read('p8');

        self::assertSame(['PayPal', '8PP000000C0000008', 'ordered', '2026-12-19'], [$order['platform'], $order['order_number'], $order['kind'], $order['order_date']]);
        self::assertSame(['Akku Lieferkette Co., Ltd', '34.38', '4.9', 'EUR'], [$order['counterparty'], $order['total'], $order['shipping_cost'], $order['currency']]);
        self::assertSame(['2 Stück 606090 3,7 V 5500 mAh Lithium-Polymer-Akku mit Lademodul', 'USB-C Ladekabel 1 m'], array_column($order['lines'], 'title'));
        self::assertSame([2.0, 1.0], array_column($order['lines'], 'quantity'));
        self::assertSame(['13.99', '1.5'], array_column($order['lines'], 'unit_price'));
    }

    public function testAPaymentToAShopWithItsOwnModuleOnlySaysWhatWasPaid(): void
    {
        $ali = self::read('p2');
        $ebay = self::read('p4');

        self::assertSame(['AliExpress', '2026102000000000000000000000001', 'paid', '49.22', 'EUR', false, []], [$ali['platform'], $ali['order_number'], $ali['kind'], $ali['total'], $ali['currency'], $ali['number_missing'], $ali['lines']]);
        self::assertSame(['eBay', 'G00-0000000000000000004', 'paid', '29.84'], [$ebay['platform'], $ebay['order_number'], $ebay['kind'], $ebay['total']]);
    }

    public function testAPaymentWithoutOrderNumberIsFoundByShopDayAndAmount(): void
    {
        $jlc = self::read('p7');

        self::assertSame(['JLCPCB', '7JL000000C0000007', 'paid', '2026-12-05', '300.95', 'EUR', true], [$jlc['platform'], $jlc['order_number'], $jlc['kind'], $jlc['order_date'], $jlc['total'], $jlc['currency'], $jlc['number_missing']]);
        self::assertSame('7JL000000C0000007', $jlc['external_id']);
    }

    public function testTheSameReceiptIsAnOrderWhenNoModuleReadsTheShop(): void
    {
        $parser = new PaypalMailParser('0.0.1', static fn (): array => []);
        $mail = (new MimeParser())->parse(1, (string) file_get_contents(__DIR__ . '/fixtures/p2.eml'));
        $order = $parser->parse($mail)->toArray();

        self::assertSame(['ordered', 'AliExpress', '49.22'], [$order['kind'], $order['counterparty'], $order['total']]);
        self::assertSame(['3000000000000001', '3000000000000002'], array_column($order['lines'], 'article_number'));
        self::assertSame(['40.36', '8.86'], array_column($order['lines'], 'unit_price'));
    }

    public function testAnAuthorisationReadsItsLongForm(): void
    {
        $order = self::read('p3');

        self::assertSame(['3P000000RW0000003', 'ordered', '2026-10-19', 'Retro Teile Versand'], [$order['order_number'], $order['kind'], $order['order_date'], $order['counterparty']]);
        self::assertSame(['29.84', '5'], [$order['total'], $order['shipping_cost']]);
        self::assertSame(['NE555 Timer DIP-8'], array_column($order['lines'], 'title'));
        self::assertSame(['24.84'], array_column($order['lines'], 'unit_price'));
    }

    public function testAMailWithoutPaymentIsNoReceipt(): void
    {
        self::assertSame('no_receipt', self::read('p5')['kind']);
    }

    public function testARefundIsRefundedWithoutItems(): void
    {
        $order = self::read('p6');

        self::assertSame(['refunded', '9ZZ00000YY0000006', []], [$order['kind'], $order['order_number'], $order['lines']]);
    }

    public function testItNamesWhatItReads(): void
    {
        $parser = new PaypalMailParser('1.2.3', static fn (): array => []);

        self::assertNotSame([], $parser->kinds());
        self::assertSame(['paypal', 'PayPal', '1.2.3'], [$parser->key(), $parser->shopName(), $parser->version()]);
    }
}
