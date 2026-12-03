<?php

declare(strict_types=1);

namespace CreditNote\Tests\Integration;

use CreditNote\Exception\CreditNoteCreationException;
use CreditNote\Exception\CreditNoteLineExceedsOrderException;
use CreditNote\CreditNote;
use CreditNote\Model\CreditNoteQuery;
use CreditNote\Model\CreditNoteTypeQuery;
use CreditNote\Service\CreditNoteCreator;
use CreditNote\Tests\Support\BackOfficeRouteTestCase;
use PHPUnit\Framework\Attributes\Test;
use Thelia\Api\Service\DataAccess\LoopDataAccessService;
use Thelia\Model\LangQuery;
use Thelia\Model\ModuleConfigQuery;
use Thelia\Model\Order;

/**
 * A credit note refunds a line sold by measure as the order sold it: 1.25 kg, not 1. The
 * quantity is kept with its decimals from the back-office and from the API, the ceiling of a
 * line counts in its unit, and the document reads the decimals and the unit of the line.
 */
final class CreditNoteQuantitySoldByMeasureTest extends BackOfficeRouteTestCase
{
    #[Test]
    public function theDetailLoopHandsTheDocumentTheDecimalsAndTheUnitOfTheLine(): void
    {
        $customer = $this->fixture->customer();
        $creditNote = $this->fixture->creditNote($customer, $this->fixture->paidOrderSoldByMeasure($customer), 'accepted', 1.25);
        $creditNote->save();
        $gesture = $this->fixture->creditNote($customer, null, 'proposed', 1, 'rebate');
        $gesture->save();

        $line = $this->loop('credit-note-detail', ['credit_note_id' => $creditNote->getId()]);
        $free = $this->loop('credit-note-detail', ['credit_note_id' => $gesture->getId()]);

        self::assertSame([1.25, 2, 'kg'], [$line[0]['QUANTITY'], $line[0]['QUANTITY_DECIMALS'], $line[0]['UNIT_CODE']]);
        self::assertSame([1.0, 0, ''], [$free[0]['QUANTITY'], $free[0]['QUANTITY_DECIMALS'], $free[0]['UNIT_CODE']], 'a free amount has no order line');
    }

    #[Test]
    public function theBackOfficeKeepsTheDecimalsOfTheQuantityRefunded(): void
    {
        $order = $this->fixture->paidOrderSoldByMeasure($this->fixture->customer());
        $this->loginSuperAdmin();

        // Half a kilogram used to be read as 0 and the line dropped from the credit note.
        $this->client->request('POST', '/admin/credit-note/create', $this->creationOf($order, [
            'order_product_quantity' => [$order->getOrderProducts()->getFirst()->getId() => '0.5'],
        ]));

        self::assertTrue($this->client->getResponse()->isRedirection(), (string) $this->client->getResponse()->getContent());
        $creditNote = CreditNoteQuery::create()->filterByOrderId($order->getId())->findOne();
        self::assertNotNull($creditNote);
        self::assertSame(0.5, $creditNote->getCreditNoteDetails()->getFirst()->getQuantity());
        self::assertSame('58.800000', \sprintf('%.6F', (float) $creditNote->getTotalPriceWithTax()), '117.60 per kilogram, for half a kilogram');
    }

    #[Test]
    public function theModalOffersTheQuantityByTheStepOfTheLine(): void
    {
        $order = $this->fixture->paidOrderSoldByMeasure($this->fixture->customer());
        $this->loginSuperAdmin();

        $this->client->request('POST', '/admin/credit-note/ajax/modal/create', ['credit_note_create' => [
            'action' => 'view',
            'order_id' => $order->getId(),
            'type_id' => CreditNoteTypeQuery::create()->findOneByCode('back_product')->getId(),
        ]]);
        $modal = (string) $this->client->getResponse()->getContent();

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertMatchesRegularExpression('/<input type="number"[^>]*min="0" max="1\.25" step="0\.01"/', $modal);
        self::assertStringContainsString('/ 1.25 kg', $modal);
    }

    #[Test]
    public function theApiRefundsTheQuantityAskedWithItsDecimals(): void
    {
        $creator = $this->getService(CreditNoteCreator::class);
        $partial = $this->fixture->paidOrderSoldByMeasure($this->fixture->customer());
        $whole = $this->fixture->paidOrderSoldByMeasure($this->fixture->customer());

        $creator->fromOrder($partial->getId(), 'back_product', [$this->lineOf($partial) => 0.75]);
        $creator->fromOrder($whole->getId(), 'order_full_refund', []);

        self::assertSame(0.75, $this->refundedOn($partial));
        self::assertSame(1.25, $this->refundedOn($whole));
    }

    #[Test]
    public function theApiRefusesAQuantityTheLineWasNotSoldWith(): void
    {
        $creator = $this->getService(CreditNoteCreator::class);
        $order = $this->fixture->paidOrderSoldByMeasure($this->fixture->customer());

        foreach ([[0.333, 'is sold with 2 decimal(s), 0.333 asked'], [1.5, 'holds 1.25, 1.5 asked']] as [$quantity, $message]) {
            try {
                $creator->fromOrder($order->getId(), 'back_product', [$this->lineOf($order) => $quantity]);
                self::fail(\sprintf('%s kg of a line of 1.25 kg sold with two decimals was refunded', $quantity));
            } catch (CreditNoteCreationException $refusal) {
                self::assertStringContainsString($message, $refusal->getMessage());
            }
        }

        self::assertSame(0, CreditNoteQuery::create()->filterByOrderId($order->getId())->count());
    }

    #[Test]
    public function theCeilingOfALineCountsInItsUnit(): void
    {
        $this->withoutTheCeilingOfOrders();
        $customer = $this->fixture->customer();
        $order = $this->fixture->paidOrderSoldByMeasure($customer);
        $this->fixture->creditNote($customer, $order, 'accepted', 1.0)->save();
        $this->fixture->creditNote($customer, $order, 'proposed', 0.25)->save();

        try {
            $this->fixture->creditNote($customer, $order, 'proposed', 0.01)->save();
            self::fail('more than the 1.25 kg of the line was refunded');
        } catch (CreditNoteLineExceedsOrderException $exception) {
            self::assertSame([1.25, 1.25, 0.01, 2, 'kg'], [$exception->held, $exception->refunded, $exception->asked, $exception->quantityDecimals, $exception->unitCode]);
        }
    }

    #[Test]
    public function theBackOfficeWritesTheQuantitiesOfTheRefusalAsTheOrderSoldThem(): void
    {
        $lang = LangQuery::create()->findOneByLocale('fr_FR');

        if (null === $lang || !$lang->getActive()) {
            self::markTestSkipped('French is not active in the test database.');
        }

        $this->withoutTheCeilingOfOrders();
        $customer = $this->fixture->customer();
        $order = $this->fixture->paidOrderSoldByMeasure($customer);
        $this->fixture->creditNote($customer, $order, 'accepted', 1.0)->save();
        $this->loginSuperAdmin($lang);

        $errors = $this->requestAndReadErrors('POST', '/admin/credit-note/create', $this->creationOf($order, [
            'order_product_quantity' => [$this->lineOf($order) => '0.5'],
        ]));

        self::assertSame(['La ligne « Violet » de la commande '.$order->getRef().' compte 1,25 kg : 1,00 kg déjà remboursé par ses avoirs, 0,50 kg demandé.'], $errors);
    }

    #[Test]
    public function theBackOfficeRefusesAQuantityMorePreciseThanTheLine(): void
    {
        $lang = LangQuery::create()->findOneByLocale('fr_FR');

        if (null === $lang || !$lang->getActive()) {
            self::markTestSkipped('French is not active in the test database.');
        }

        $order = $this->fixture->paidOrderSoldByMeasure($this->fixture->customer());
        $this->loginSuperAdmin($lang);

        // The document prints the two decimals of the line: 0.33 kg for a total on 0.333 kg.
        $errors = $this->requestAndReadErrors('POST', '/admin/credit-note/create', $this->creationOf($order, [
            'order_product_quantity' => [$this->lineOf($order) => '0.333'],
        ]));

        self::assertTrue($this->client->getResponse()->isRedirection(), (string) $this->client->getResponse()->getContent());
        self::assertSame(['La ligne « Violet » de la commande '.$order->getRef().' se rembourse par pas de 0,01 kg : 0,333 kg demandé.'], $errors);
        self::assertSame(0, CreditNoteQuery::create()->filterByOrderId($order->getId())->count());
    }

    #[Test]
    public function theBackOfficeKeepsTheQuantityOfACreditNoteChangedToAMorePreciseOne(): void
    {
        $customer = $this->fixture->customer();
        $order = $this->fixture->paidOrderSoldByMeasure($customer);
        $creditNote = $this->fixture->creditNote($customer, $order, 'proposed', 0.5);
        $creditNote->save();
        $this->loginSuperAdmin();

        $errors = $this->requestAndReadErrors('POST', \sprintf('/admin/credit-note/%d/_update', $creditNote->getId()), $this->creationOf($order, [
            'action' => 'update',
            'order_product_quantity' => [$this->lineOf($order) => '0.505'],
        ]));

        self::assertCount(1, $errors);
        self::assertStringContainsString('is refunded by steps of 0.01 kg: 0.505 kg asked', $errors[0]);
        // Read from the table: the pooled detail holds what the refused form put in it.
        $stored = $this->getPropelConnection()->prepare('SELECT `quantity` FROM `credit_note_detail` WHERE `credit_note_id` = :id');
        $stored->execute([':id' => $creditNote->getId()]);
        self::assertSame([0.5], array_map('floatval', $stored->fetchAll(\PDO::FETCH_COLUMN)));
    }

    #[Test]
    public function theBackOfficeRefusesAFractionOfALineSoldByThePiece(): void
    {
        $order = $this->fixture->paidOrder($this->fixture->customer());
        $this->loginSuperAdmin();

        $errors = $this->requestAndReadErrors('POST', '/admin/credit-note/create', $this->creationOf($order, [
            'order_product_quantity' => [$this->lineOf($order) => '0.5'],
        ]));

        self::assertCount(1, $errors);
        self::assertStringContainsString('is refunded by steps of 1: 0.5 asked', $errors[0]);
        self::assertSame(0, CreditNoteQuery::create()->filterByOrderId($order->getId())->count());
    }

    protected function tearDown(): void
    {
        CreditNote::setConfigValue(CreditNote::CONFIG_KEY_ORDER_CEILING, 1);
        parent::tearDown();
        ModuleConfigQuery::resetConfigCache();
    }

    /**
     * The ceiling of a line holds even with the ceiling of orders off: turned off here so that
     * the amount of the order, reached first, does not answer in its place.
     */
    private function withoutTheCeilingOfOrders(): void
    {
        CreditNote::setConfigValue(CreditNote::CONFIG_KEY_ORDER_CEILING, 0);
        ModuleConfigQuery::resetConfigCache();
    }

    private function lineOf(Order $order): int
    {
        return (int) $order->getOrderProducts()->getFirst()->getId();
    }

    private function refundedOn(Order $order): float
    {
        $creditNote = CreditNoteQuery::create()->filterByOrderId($order->getId())->findOne();
        self::assertNotNull($creditNote);

        foreach ($creditNote->getCreditNoteDetails() as $detail) {
            if ('product' === $detail->getType()) {
                return (float) $detail->getQuantity();
            }
        }

        self::fail('the credit note refunds no line of the order');
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return list<array<string, mixed>>
     */
    private function loop(string $type, array $arguments): array
    {
        /** @var LoopDataAccessService $loops */
        $loops = $this->getService(LoopDataAccessService::class);

        return $loops->theliaLoop('test.'.$type, $type, $arguments);
    }
}
