<?php

declare(strict_types=1);

namespace CreditNote\Tests\Integration;

use CreditNote\CreditNote;
use CreditNote\Model\CreditNoteType;
use CreditNote\Model\CreditNoteTypeQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Thelia\Model\ModuleQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * The English title of the "back_product" type, on a new shop and on one that is updated.
 */
final class ReturnedProductTitleTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (!ModuleQuery::create()->findOneByCode(CreditNote::getModuleCode())?->getActivate()) {
            self::markTestSkipped('The CreditNote module is not active in the test database.');
        }
    }

    #[Test]
    public function aNewShopHasTheTitle(): void
    {
        self::assertSame('Returned product', $this->title('en_US'));
        self::assertSame('Retour produit', $this->title('fr_FR'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function titlesBeforeTheUpdate(): iterable
    {
        yield 'the title of the module' => ['Back Product', 'Returned product'];
        yield 'a title the merchant chose' => ['Goods sent back', 'Goods sent back'];
        yield 'a title the merchant only recased' => ['Back product', 'Back product'];
    }

    #[Test]
    #[DataProvider('titlesBeforeTheUpdate')]
    public function theUpdateRenamesTheTitleOfTheModuleOnly(string $before, string $after): void
    {
        $this->type()->setLocale('en_US')->setTitle($before)->save($this->getPropelConnection());

        // Played twice: an update interrupted halfway is launched again.
        (new CreditNote())->update('5.1.2', '5.1.3', $this->getPropelConnection());
        (new CreditNote())->update('5.1.2', '5.1.3', $this->getPropelConnection());

        self::assertSame($after, $this->title('en_US'));
        self::assertSame('Retour produit', $this->title('fr_FR'));
    }

    private function title(string $locale): string
    {
        $type = $this->type();
        $type->reload(true, $this->getPropelConnection());

        return (string) $type->setLocale($locale)->getTitle();
    }

    private function type(): CreditNoteType
    {
        $type = CreditNoteTypeQuery::create()->findOneByCode('back_product');
        self::assertInstanceOf(CreditNoteType::class, $type);

        return $type;
    }
}
