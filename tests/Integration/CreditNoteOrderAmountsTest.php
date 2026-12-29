<?php

declare(strict_types=1);

namespace CreditNote\Tests\Integration;

use CreditNote\CreditNote;
use CreditNote\Model\CreditNote as CreditNoteModel;
use CreditNote\Service\CreditNoteCreator;
use CreditNote\Service\CreditNoteOrderRules;
use CreditNote\Tests\Support\CreditNoteFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Thelia\Model\ConfigQuery;
use Thelia\Model\ModuleQuery;
use Thelia\Model\Order;
use Thelia\Test\IntegrationTestCase;

/**
 * A credit note gives back what the order charged, to the cent and tax by tax: the rounding
 * rule of the order, its discount and the rates of its postage.
 */
final class CreditNoteOrderAmountsTest extends IntegrationTestCase
{
    private CreditNoteFixture $fixture;

    protected function setUp(): void
    {
        parent::setUp();

        if (!ModuleQuery::create()->findOneByCode(CreditNote::getModuleCode())?->getActivate()) {
            self::markTestSkipped('The CreditNote module is not active in the test database.');
        }

        $this->fixture = new CreditNoteFixture($this->getPropelConnection());
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        ConfigQuery::resetCache();
    }

    /**
     * @return iterable<string, array{int, list<array{price: string, taxes: array<string, string>, quantity: float, decimals?: int}>, string, string}>
     */
    public static function roundedOrders(): iterable
    {
        $threeAt832 = [['price' => '8.320000', 'taxes' => ['20' => '1.664000'], 'quantity' => 3.0]];
        $twoAt999 = [['price' => '8.325000', 'taxes' => ['20' => '1.665000'], 'quantity' => 2.0]];
        $twoWeighed = array_fill(0, 2, ['price' => '14.820000', 'taxes' => [], 'quantity' => 1.25, 'decimals' => 2]);

        yield 'units rounded, the lines cost less than unrounded' => [ConfigQuery::ROUNDING_MODE_SUM_OF_ROUNDINGS, $threeAt832, '24.960000', '29.940000'];
        yield 'units rounded, the lines cost more than unrounded' => [ConfigQuery::ROUNDING_MODE_SUM_OF_ROUNDINGS, $twoAt999, '16.660000', '20.000000'];
        yield 'units rounded, the lines are added before the cent' => [ConfigQuery::ROUNDING_MODE_SUM_OF_ROUNDINGS, $twoWeighed, '37.050000', '37.050000'];
        yield 'lines rounded, three units' => [ConfigQuery::ROUNDING_MODE_ROUNDING_OF_SUMS, $threeAt832, '24.960000', '29.950000'];
        yield 'lines rounded, two units' => [ConfigQuery::ROUNDING_MODE_ROUNDING_OF_SUMS, $twoAt999, '16.650000', '19.980000'];
    }

    /**
     * @param list<array{price: string, taxes: array<string, string>, quantity: float, decimals?: int}> $lines
     */
    #[Test]
    #[DataProvider('roundedOrders')]
    public function aFullRefundGivesBackTheTotalOfTheOrderWhateverItsRounding(int $roundingMode, array $lines, string $withoutTax, string $withTax): void
    {
        ConfigQuery::write('order_rounding_mode', (string) $roundingMode);
        $order = $this->fixture->paidOrderWithLines($this->fixture->customer(), $lines);

        $creditNote = $this->fullRefundOf($order);

        self::assertSame($withTax, $creditNote->getTotalPriceWithTax());
        self::assertSame($withoutTax, $creditNote->getTotalPrice());
        $this->assertGivesBackTheOrder($order, $creditNote);
    }

    #[Test]
    public function aFullRefundOfADiscountedOrderGivesBackTheTaxOfItsInvoice(): void
    {
        $order = $this->fixture->paidOrderWithLines($this->fixture->customer(), [['price' => '100.000000', 'taxes' => ['20' => '20.000000']]]);
        $order->setDiscount('12.000000')->save();

        $creditNote = $this->fullRefundOf($order);

        self::assertSame('10.000000', $creditNote->getDiscountWithoutTax());
        self::assertSame('12.000000', $creditNote->getDiscountWithTax());
        self::assertSame('90.000000', $creditNote->getTotalPrice());
        self::assertSame('108.000000', $creditNote->getTotalPriceWithTax());
        $this->assertGivesBackTheOrder($order, $creditNote);
    }

    #[Test]
    public function aFullRefundNeverTakesMoreDiscountThanTheGoodsOfTheOrder(): void
    {
        $order = $this->fixture->paidOrderWithLines($this->fixture->customer(), [['price' => '100.000000', 'taxes' => ['20' => '20.000000']]]);
        $order->setPostage('6.000000')->setPostageTax('1.000000')->setDiscount('130.000000')->save();

        $creditNote = $this->fullRefundOf($order);

        self::assertSame('5.000000', $creditNote->getTotalPrice());
        self::assertSame('6.000000', $creditNote->getTotalPriceWithTax(), 'the postage the customer paid');
        self::assertEqualsWithDelta($order->getTotalAmount(), (float) $creditNote->getTotalPriceWithTax(), 0.0001);
    }

    #[Test]
    public function aFullRefundGivesThePostageBackAtEachOfTheRatesItWasTaxedAt(): void
    {
        $order = $this->fixture->paidOrderWithLines($this->fixture->customer(), [
            ['price' => '50.000000', 'taxes' => ['20' => '10.000000']],
            ['price' => '50.000000', 'taxes' => ['5.5' => '2.750000']],
        ]);
        $this->fixture->sharePostage($order, ['20' => ['5.000000', '1.000000'], '5.5' => ['5.000000', '0.280000']]);

        $creditNote = $this->fullRefundOf($order);

        self::assertSame([['5.000000', '6.000000'], ['5.000000', '5.280000']], $this->postageOf($creditNote));
        $this->assertGivesBackTheOrder($order, $creditNote);

        (new CreditNoteOrderRules())->putShippingLine($creditNote, $order);
        self::assertCount(2, $this->postageOf($creditNote), 'put twice, given back once');
    }

    #[Test]
    public function thePostageOfAnOrderEditedSinceIsGivenBackWholeAndOnce(): void
    {
        $order = $this->fixture->paidOrderWithLines($this->fixture->customer(), [['price' => '50.000000', 'taxes' => ['20' => '10.000000']]]);
        $this->fixture->sharePostage($order, ['20' => ['5.000000', '1.000000'], '5.5' => ['5.000000', '0.280000']]);
        $order->setPostage('6.000000')->setPostageTax('1.000000')->save();

        self::assertSame([['5.000000', '6.000000']], $this->postageOf($this->fullRefundOf($order)));
    }

    /**
     * @return list<array{string, string}> without and with tax
     */
    private function postageOf(CreditNoteModel $creditNote): array
    {
        $lines = [];

        foreach ($creditNote->getCreditNoteDetails() as $line) {
            if (CreditNoteOrderRules::SHIPPING === $line->getType()) {
                $lines[] = [$line->getPrice(), $line->getPriceWithTax()];
            }
        }

        return $lines;
    }

    private function fullRefundOf(Order $order): CreditNoteModel
    {
        return $this->getService(CreditNoteCreator::class)->fromOrder($order->getId(), 'order_full_refund', []);
    }

    private function assertGivesBackTheOrder(Order $order, CreditNoteModel $creditNote): void
    {
        $tax = 0;
        $total = $order->getTotalAmount($tax);

        self::assertEqualsWithDelta($total, (float) $creditNote->getTotalPriceWithTax(), 0.0001, 'the total of the order');
        self::assertEqualsWithDelta($tax, (float) $creditNote->getTotalPriceWithTax() - (float) $creditNote->getTotalPrice(), 0.0051, 'the tax of the invoice');
    }
}
