<?php

declare(strict_types=1);

namespace CreditNote\Service;

use CreditNote\Exception\CreditNoteCreationException;
use CreditNote\Model\CreditNote;
use CreditNote\Model\CreditNoteDetail;
use Thelia\Domain\Pricing\MoneyRounding;
use Thelia\Model\Order;

/**
 * What a credit note takes from its order, whoever writes it: the back-office form and the API
 * apply the same rules. The order must be invoiced; a full refund gives the postage back on a
 * line of its own and takes the discount of the order; the totals are the lines, rounded as the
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
     * The postage line of a full refund: added, brought back to the postage of the order when
     * the credit note already has one, removed when the order has no postage.
     */
    public function putShippingLine(CreditNote $creditNote, Order $order): void
    {
        $postage = (float) $order->getPostage();
        $shippingLine = null;

        foreach ($creditNote->getCreditNoteDetails() as $creditNoteDetail) {
            if (self::SHIPPING !== $creditNoteDetail->getType()) {
                continue;
            }

            if ($postage <= 0) {
                $creditNote->removeCreditNoteDetail($creditNoteDetail);

                continue;
            }

            $shippingLine = $creditNoteDetail;
        }

        if ($postage <= 0) {
            return;
        }

        if (null === $shippingLine) {
            $shippingLine = (new CreditNoteDetail())->setQuantity(1)->setTitle(self::SHIPPING_TITLE)->setType(self::SHIPPING);
            $creditNote->addCreditNoteDetail($shippingLine);
        }

        $shippingLine
            ->setPrice(\sprintf('%.6F', $postage - (float) $order->getPostageTax()))
            ->setPriceWithTax(\sprintf('%.6F', $postage));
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
     * discount: added up then rounded to the cent, as Order::getTotalAmount() does.
     *
     * @return array{float, float}
     */
    private function orderLinesTotals(CreditNote $creditNote): array
    {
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
