<?php

declare(strict_types=1);

namespace CreditNote\Service;

use CreditNote\Exception\CreditNoteCreationException;
use CreditNote\Model\CreditNote;
use CreditNote\Model\CreditNoteDetail;
use CreditNote\Model\CreditNoteQuery;
use Propel\Runtime\ActiveQuery\Criteria;
use Thelia\Domain\Catalog\Quantity\QuantityScale;
use Thelia\Domain\Pricing\MoneyRounding;
use Thelia\Model\Order;

/**
 * What a credit note takes from its order, whoever writes it: the back-office form and the API
 * apply the same rules. The order must be invoiced; a full refund gives the postage back on
 * lines of its own and takes the discount of the order; the totals are the lines, rounded as the
 * order rounded them, minus the discount.
 */
final readonly class CreditNoteOrderRules
{
    public const SHIPPING = 'shipping';

    /** Stored on the line and printed as it is on the document. */
    private const SHIPPING_TITLE = 'Frais de port';

    /**
     * @throws CreditNoteCreationException when the order was never invoiced: not paid, or cancelled
     */
    public function assertInvoiced(Order $order): void
    {
        if ($order->isNotPaid() || $order->isCancelled()) {
            throw new CreditNoteCreationException(\sprintf('Order %s is not invoiced.', $order->getRef()));
        }
    }

    /**
     * The postage of a full refund, on one line for each rate it was taxed at: the lines the
     * credit note already has are brought back to the postage of the order, the missing ones
     * added, the others removed.
     */
    public function putShippingLine(CreditNote $creditNote, Order $order): void
    {
        $shippingLines = [];

        foreach ($creditNote->getCreditNoteDetails() as $creditNoteDetail) {
            if (self::SHIPPING === $creditNoteDetail->getType()) {
                $shippingLines[] = $creditNoteDetail;
            }
        }

        foreach ($this->postageShares($order) as [$withoutTax, $withTax]) {
            $shippingLine = array_shift($shippingLines);

            if (null === $shippingLine) {
                $shippingLine = (new CreditNoteDetail())->setQuantity(1)->setTitle(self::SHIPPING_TITLE)->setType(self::SHIPPING);
                $creditNote->addCreditNoteDetail($shippingLine);
            }

            $shippingLine
                ->setPrice(\sprintf('%.6F', $withoutTax))
                ->setPriceWithTax(\sprintf('%.6F', $withTax));
        }

        foreach ($shippingLines as $shippingLine) {
            $creditNote->removeCreditNoteDetail($shippingLine);
        }
    }

    /**
     * The postage as the order froze it, share by share. The shares that no longer make the
     * postage of the order (it was changed since) are left aside for its total.
     *
     * @return list<array{float, float}> without and with tax
     */
    private function postageShares(Order $order): array
    {
        $postage = (float) $order->getPostage();
        $postageTax = (float) $order->getPostageTax();

        if ($postage <= 0) {
            return [];
        }

        $shares = [];

        foreach ($order->getOrderPostageTaxes() as $share) {
            $withoutTax = (float) $share->getUntaxedAmount();
            $withTax = $withoutTax + (float) $share->getAmount();

            if ($withTax > 0) {
                $shares[] = [$withoutTax, $withTax];
            }
        }

        $sharesTheOrder = Cents::of(array_sum(array_column($shares, 0))) === Cents::of($postage - $postageTax)
            && Cents::of(array_sum(array_column($shares, 1))) === Cents::of($postage);

        return $sharesTheOrder ? $shares : [[$postage - $postageTax, $postage]];
    }

    /**
     * The discount with tax a full refund takes back: the one of the order, never more than its
     * goods, since the total of an order does not go below its postage.
     */
    public function fullRefundDiscount(Order $order): string
    {
        $goodsTax = 0;

        return \sprintf('%.6F', min((float) $order->getDiscount(), $order->getTotalAmount($goodsTax, false, false)));
    }

    /**
     * Sets it on the credit note, with and without tax: without tax, what the invoice took off
     * the untaxed total of the order.
     */
    public function setFullRefundDiscount(CreditNote $creditNote, Order $order): void
    {
        $goodsTax = 0;
        $goods = $order->getTotalAmount($goodsTax, false, false);
        $withoutTax = (float) $order->getDiscount() < $goods ? $order->getUntaxedDiscount() : $goods - $goodsTax;

        $creditNote
            ->setDiscountWithoutTax(\sprintf('%.6F', $withoutTax))
            ->setDiscountWithTax($this->fullRefundDiscount($order));
    }

    /**
     * The discount of a credit note on some lines of the order: their share of the one of the
     * order, so that a line is given back at the price it was paid. The rounding of the shares,
     * or a credit note written without its share, is made up here: the lines never give back
     * more than what the customer paid for the goods.
     */
    public function setPartialRefundDiscount(CreditNote $creditNote, Order $order): void
    {
        $goodsTax = 0;
        $goods = $order->getTotalAmount($goodsTax, false, false);
        $orderDiscount = (float) $this->fullRefundDiscount($order);
        [$withoutTax, $withTax] = $this->orderLinesTotals($creditNote);
        $discount = 0.0;

        if ($orderDiscount > 0 && $withTax > 0) {
            $discount = MoneyRounding::toTheCent($orderDiscount * $withTax / $goods);
            $left = $goods - $orderDiscount - $this->linesGivenBackByOthers($creditNote, $order);

            // Nothing left: the ceiling of the order says so, better than a credit note worth nothing.
            if ($left > 0) {
                $discount = max($discount, MoneyRounding::toTheCent($withTax - $left));
            }
        }

        $creditNote
            ->setDiscountWithoutTax(\sprintf('%.6F', $discount > 0 ? $discount * $withoutTax / $withTax : 0.0))
            ->setDiscountWithTax(\sprintf('%.6F', $discount));
    }

    /** With tax, discounts taken off; a refused credit note gives nothing back. */
    private function linesGivenBackByOthers(CreditNote $creditNote, Order $order): float
    {
        $others = CreditNoteQuery::create()
            ->filterByOrderId($order->getId())
            ->useCreditNoteStatusQuery()
                ->filterByCode('refused', Criteria::NOT_EQUAL)
            ->endUse();

        if (null !== $creditNote->getId()) {
            $others->filterById($creditNote->getId(), Criteria::NOT_EQUAL);
        }

        $givenBack = 0.0;

        foreach ($others->find() as $other) {
            $givenBack += max(0.0, $this->orderLinesTotals($other)[1] - (float) $other->getDiscountWithTax());
        }

        return $givenBack;
    }

    /**
     * The lines of the order are totalled by the rounding rule of the order, so that giving
     * back all of them gives back its total; a free amount is rounded to the cent.
     */
    public function setTotals(CreditNote $creditNote): void
    {
        [$totalPrice, $totalPriceWithTax] = $this->orderLinesTotals($creditNote);

        foreach ($creditNote->getCreditNoteDetails() as $creditNoteDetail) {
            if (!$this->refundsAnOrderLine($creditNote, $creditNoteDetail)) {
                $totalPrice += Cents::of((float) $creditNoteDetail->getPrice() * (float) $creditNoteDetail->getQuantity()) / 100;
                $totalPriceWithTax += Cents::of((float) $creditNoteDetail->getPriceWithTax() * (float) $creditNoteDetail->getQuantity()) / 100;
            }
        }

        $creditNote->setTotalPrice(self::decimal($totalPrice - (float) $creditNote->getDiscountWithoutTax()));
        $creditNote->setTotalPriceWithTax(self::decimal($totalPriceWithTax - (float) $creditNote->getDiscountWithTax()));
    }

    /**
     * The lines of the order the credit note gives back, without and with tax, before any
     * discount: added up then rounded to the cent, as Order::getTotalAmount() does. All of them
     * give back the total the order states, whatever cent the same sum would come to here.
     *
     * @return array{float, float}
     */
    private function orderLinesTotals(CreditNote $creditNote): array
    {
        if ($this->givesBackEveryLine($creditNote)) {
            $tax = 0;
            $goods = $creditNote->getOrder()->getTotalAmount($tax, false, false);

            return [MoneyRounding::toTheCent($goods - $tax), MoneyRounding::toTheCent($goods)];
        }

        $withoutTax = 0.0;
        $withTax = 0.0;

        foreach ($creditNote->getCreditNoteDetails() as $creditNoteDetail) {
            if ($this->refundsAnOrderLine($creditNote, $creditNoteDetail)) {
                [$unitPrice, $unitTaxes] = CreditNoteOrderLine::unitAmounts($creditNoteDetail->getOrderProduct());
                [$amount, $tax] = $creditNote->getOrder()->getLineAmounts((float) $creditNoteDetail->getQuantity(), $unitPrice, $unitTaxes);
                $withoutTax += $amount;
                $withTax += $amount + $tax;
            }
        }

        return [MoneyRounding::toTheCent($withoutTax), MoneyRounding::toTheCent($withTax)];
    }

    private function givesBackEveryLine(CreditNote $creditNote): bool
    {
        if (null === $creditNote->getOrder()) {
            return false;
        }

        $left = [];

        foreach ($creditNote->getOrder()->getOrderProducts() as $orderProduct) {
            $left[(int) $orderProduct->getId()] = QuantityScale::micro((float) $orderProduct->getQuantity());
        }

        foreach ($creditNote->getCreditNoteDetails() as $creditNoteDetail) {
            if ($this->refundsAnOrderLine($creditNote, $creditNoteDetail)) {
                $orderProductId = (int) $creditNoteDetail->getOrderProduct()->getId();
                $left[$orderProductId] = ($left[$orderProductId] ?? 0) - QuantityScale::micro((float) $creditNoteDetail->getQuantity());
            }
        }

        return [] === array_filter($left);
    }

    private function refundsAnOrderLine(CreditNote $creditNote, CreditNoteDetail $creditNoteDetail): bool
    {
        return null !== $creditNote->getOrder() && null !== $creditNoteDetail->getOrderProduct();
    }

    /** The cent, as the decimal columns hold it. */
    private static function decimal(float $amount): string
    {
        return \sprintf('%.6F', MoneyRounding::toTheCent($amount));
    }
}
