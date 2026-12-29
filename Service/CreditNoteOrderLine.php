<?php

declare(strict_types=1);

namespace CreditNote\Service;

use CreditNote\Model\CreditNoteDetail;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderProductTax;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\TaxRuleQuery;

/**
 * A line of a credit note that refunds a line of an order: its title, its unit prices as the
 * order was invoiced (the promotional ones when the product was sold in promotion) and the tax
 * rule of the product. The quantity is the caller's. Shared by the back-office form and the API.
 */
final readonly class CreditNoteOrderLine
{
    public function fill(CreditNoteDetail $creditNoteDetail, OrderProduct $orderProduct): void
    {
        [$priceWithoutTax, $taxes] = self::unitAmounts($orderProduct);
        $priceWithTax = $priceWithoutTax + array_sum($taxes);

        $creditNoteDetail
            ->setOrderProduct($orderProduct)
            ->setTitle($orderProduct->getTitle())
            ->setPrice(\sprintf('%.6F', $priceWithoutTax))
            ->setType('product')
            ->setPriceWithTax(\sprintf('%.6F', $priceWithTax));

        if (null !== $pse = ProductSaleElementsQuery::create()->findOneById($orderProduct->getProductSaleElementsId())) {
            $creditNoteDetail->setTaxRuleId(
                null === $pse->getProduct()
                    ? TaxRuleQuery::create()->findOneByIsDefault(true)?->getId()
                    : $pse->getProduct()->getTaxRuleId()
            );
        }
    }

    /**
     * What one unit of the line was invoiced, as the order froze it: its price without tax and
     * each of its taxes, the promotional ones when it was sold in promotion.
     *
     * @return array{float, list<float>}
     */
    public static function unitAmounts(OrderProduct $orderProduct): array
    {
        $inPromo = (bool) (int) $orderProduct->getWasInPromo();
        $taxes = [];

        /** @var OrderProductTax $orderProductTax */
        foreach ($orderProduct->getOrderProductTaxes() as $orderProductTax) {
            $taxes[] = (float) ($inPromo ? $orderProductTax->getPromoAmount() : $orderProductTax->getAmount());
        }

        return [(float) ($inPromo ? $orderProduct->getPromoPrice() : $orderProduct->getPrice()), $taxes];
    }
}
