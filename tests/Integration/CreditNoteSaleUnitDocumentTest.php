<?php

declare(strict_types=1);

namespace CreditNote\Tests\Integration;

use CreditNote\CreditNote;
use CreditNote\Service\CreditNotePdfRenderer;
use CreditNote\Tests\Support\CreditNoteFixture;
use PHPUnit\Framework\Attributes\Test;
use Thelia\Domain\SaleUnit\Config\SaleUnitConfigScope;
use Thelia\Domain\SaleUnit\Config\SaleUnitConfigService;
use Thelia\Model\ConfigQuery;
use Thelia\Model\ModuleQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * A credit note is issued by the shop that issued the invoice: the sale unit the order was
 * placed on when it has an identity of its own, the national shop otherwise.
 */
final class CreditNoteSaleUnitDocumentTest extends IntegrationTestCase
{
    private CreditNoteFixture $fixture;

    protected function setUp(): void
    {
        parent::setUp();

        if (!ModuleQuery::create()->findOneByCode(CreditNote::getModuleCode())?->getActivate()) {
            self::markTestSkipped('The CreditNote module is not active in the test database.');
        }

        $this->fixture = new CreditNoteFixture($this->getPropelConnection());
        ConfigQuery::write('store_name', 'The national shop');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        ConfigQuery::resetCache();
    }

    #[Test]
    public function theDocumentNamesTheSaleUnitTheOrderWasPlacedOn(): void
    {
        $unit = $this->fixture->factory()->saleUnit();
        $this->getService(SaleUnitConfigService::class)->setStoreValue($unit->getId(), 'store_name', 'The Lyon shop');

        $html = $this->documentOfAnOrderPlacedOn($unit->getId());

        self::assertStringContainsString('The Lyon shop', $html);
        self::assertStringNotContainsString('The national shop', $html);
        self::assertNull(SaleUnitConfigScope::current(), 'the render leaves the scope of the request as it was');

        $national = SaleUnitConfigScope::runFor($unit->getId(), fn (): string => $this->documentOfAnOrderPlacedOn(null));
        self::assertStringContainsString('The national shop', $national, 'a national order, whatever unit the request resolved');
    }

    private function documentOfAnOrderPlacedOn(?int $saleUnitId): string
    {
        $customer = $this->fixture->customer();
        $order = $this->fixture->paidOrder($customer);
        $order->setSaleUnitId($saleUnitId)->save();
        $creditNote = $this->fixture->creditNote($customer, $order, 'accepted');
        $creditNote->save();

        return $this->getService(CreditNotePdfRenderer::class)->renderHtml($creditNote);
    }
}
