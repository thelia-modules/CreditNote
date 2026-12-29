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
     * @return iterable<string, array{bool, list<array{price: string, taxes: array<string, string>, quantity: float, decimals?: int}>, string, string}>
     */
    public static function roundedOrders(): iterable
    {
        // Read before the kernel boots: the models of the core cannot be loaded here.
        $threeAt832 = [['price' => '8.320000', 'taxes' => ['20' => '1.664000'], 'quantity' => 3.0]];
        $twoAt999 = [['price' => '8.325000', 'taxes' => ['20' => '1.665000'], 'quantity' => 2.0]];
        $twoWeighed = array_fill(0, 2, ['price' => '14.820000', 'taxes' => [], 'quantity' => 1.25, 'decimals' => 2]);

        yield 'units rounded, the lines cost less than unrounded' => [true, $threeAt832, '24.960000', '29.940000'];
        yield 'units rounded, the lines cost more than unrounded' => [true, $twoAt999, '16.660000', '20.000000'];
        yield 'units rounded, the lines are added before the cent' => [true, $twoWeighed, '37.050000', '37.050000'];
        yield 'lines rounded, three units' => [false, $threeAt832, '24.960000', '29.950000'];
        yield 'lines rounded, two units' => [false, $twoAt999, '16.650000', '19.980000'];
    }

    /**
     * @param list<array{price: string, taxes: array<string, string>, quantity: float, decimals?: int}> $lines
     */
    #[Test]
    #[DataProvider('roundedOrders')]
    public function aFullRefundGivesBackTheTotalOfTheOrderWhateverItsRounding(bool $unitsRounded, array $lines, string $withoutTax, string $withTax): void
    {
        ConfigQuery::write('order_rounding_mode', (string) ($unitsRounded ? ConfigQuery::ROUNDING_MODE_SUM_OF_ROUNDINGS : ConfigQuery::ROUNDING_MODE_ROUNDING_OF_SUMS));
        $order = $this->fixture->paidOrderWithLines($this->fixture->customer(), $lines);

        $creditNote = $this->fullRefundOf($order);

        self::assertSame($withTax, $creditNote->getTotalPriceWithTax());
        self::assertSame($withoutTax, $creditNote->getTotalPrice());
        $this->assertGivesBackTheOrder($order, $creditNote);
    }

    #[Test]
    public function aFullRefundOfWeighedLinesGivesBackWhatTheOrderStates(): void
    {
        ConfigQuery::write('order_rounding_mode', (string) ConfigQuery::ROUNDING_MODE_SUM_OF_ROUNDINGS);
        $order = $this->fixture->paidOrderWithLines($this->fixture->customer(), [
            ['price' => '23.767000', 'taxes' => [], 'quantity' => 0.03, 'decimals' => 2],
            ['price' => '18.526000', 'taxes' => ['5.5' => '1.018930'], 'quantity' => 0.73, 'decimals' => 2],
        ]);

        $this->assertGivesBackTheOrder($order, $this->fullRefundOf($order));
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
    public function aPartialRefundOfADiscountedOrderGivesBackThePricePaid(): void
    {
        $order = $this->fixture->paidOrderWithLines($this->fixture->customer(), [
            ['price' => '100.000000', 'taxes' => ['20' => '20.000000']],
            ['price' => '100.000000', 'taxes' => ['20' => '20.000000']],
        ]);
        $order->setDiscount('48.000000')->save();

        foreach ($order->getOrderProducts() as $line) {
            $creditNote = $this->refundOf($order, [$line->getId() => 1.0]);

            self::assertSame('24.000000', $creditNote->getDiscountWithTax(), 'half of the goods, half of the discount');
            self::assertSame('20.000000', $creditNote->getDiscountWithoutTax());
            self::assertSame('96.000000', $creditNote->getTotalPriceWithTax());
            self::assertSame('80.000000', $creditNote->getTotalPrice());
        }
    }

    #[Test]
    public function theRefundsOfADiscountedOrderNeverAddUpToMoreThanItCost(): void
    {
        $order = $this->fixture->paidOrderWithLines($this->fixture->customer(), [['price' => '10.000000', 'taxes' => [], 'quantity' => 3.0]]);
        $order->setDiscount('10.000000')->save();
        $line = $order->getOrderProducts()->getFirst()->getId();

        $refunds = array_map(fn (): string => $this->refundOf($order, [$line => 1.0])->getTotalPriceWithTax(), range(1, 3));

        self::assertSame(['6.670000', '6.670000', '6.660000'], $refunds);
    }

    #[Test]
    public function whatIsLeftIsGivenBackAfterARefundWrittenWithoutTheDiscount(): void
    {
        $customer = $this->fixture->customer();
        $order = $this->fixture->paidOrder($customer);
        $order->setDiscount('47.040000')->save();
        $this->fixture->creditNote($customer, $order, 'accepted')->save();
        $this->fixture->creditNote($customer, $order, 'refused')->save();

        $creditNote = $this->refundOf($order, [$order->getOrderProducts()->getFirst()->getId() => 1.0]);

        self::assertSame('70.560000', $creditNote->getTotalPriceWithTax(), '188.16 paid, 117.60 already given back');
    }

    /**
     * @return iterable<string, array{string, array<string, string>, string, list<string>, list<string>}>
     */
    public static function measuredHalves(): iterable
    {
        yield 'without tax' => ['14.820000', [], '0', ['18.530000', '18.520000'], ['18.530000', '18.520000']];
        yield 'with tax' => ['12.350000', ['20' => '2.470000'], '0', ['18.530000', '18.520000'], ['15.440000', '15.440000']];
        yield 'discounted' => ['14.820000', [], '1.000000', ['18.030000', '18.020000'], ['18.030000', '18.020000']];
    }

    /**
     * Half of 37.05 is 18.525: the two halves cannot both round up.
     *
     * @param array<string, string> $taxes
     * @param list<string>          $withTax
     * @param list<string>          $withoutTax
     */
    #[Test]
    #[DataProvider('measuredHalves')]
    public function twoHalvesOfAMeasuredLineGiveBackWhatWasPaidAndNoMore(string $price, array $taxes, string $discount, array $withTax, array $withoutTax): void
    {
        ConfigQuery::write('order_rounding_mode', (string) ConfigQuery::ROUNDING_MODE_SUM_OF_ROUNDINGS);
        $order = $this->fixture->paidOrderWithLines($this->fixture->customer(), [['price' => $price, 'taxes' => $taxes, 'quantity' => 2.5, 'decimals' => 2]]);
        $order->setDiscount($discount)->save();
        $line = $order->getOrderProducts()->getFirst()->getId();

        $first = $this->refundOf($order, [$line => 1.25]);
        $second = $this->refundOf($order, [$line => 1.25]);

        self::assertSame($withTax, [$first->getTotalPriceWithTax(), $second->getTotalPriceWithTax()]);
        self::assertSame($withoutTax, [$first->getTotalPrice(), $second->getTotalPrice()]);

        // Written again, the first one keeps its amount: the cent stays on the second.
        (new CreditNoteOrderRules())->setTotals($first);
        self::assertSame($withTax[0], $first->getTotalPriceWithTax());
        (new CreditNoteOrderRules())->setTotals($second);
        self::assertSame($withTax[1], $second->getTotalPriceWithTax());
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

    /**
     * @param array<int, float> $quantities by order product id
     */
    private function refundOf(Order $order, array $quantities): CreditNoteModel
    {
        return $this->getService(CreditNoteCreator::class)->fromOrder($order->getId(), 'back_product', $quantities);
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
