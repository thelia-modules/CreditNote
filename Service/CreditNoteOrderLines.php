<?php

declare(strict_types=1);

namespace CreditNote\Service;

use CreditNote\Exception\CreditNoteLineExceedsOrderException;
use CreditNote\Exception\CreditNoteLineTooPreciseException;
use CreditNote\Model\CreditNote;
use CreditNote\Model\Map\CreditNoteTableMap;
use Propel\Runtime\Propel;
use Thelia\Domain\Catalog\Quantity\QuantityScale;

/**
 * A line of an order is refunded once: the credit notes of the order never give back more
 * of a line than it holds (units, or 1.25 kg of a line sold by measure), whatever the amounts and whether the ceiling of the order is
 * on or off. A refused credit note gives nothing back. A commercial gesture beyond the order
 * is a free amount, not a second refund of the same line.
 */
final readonly class CreditNoteOrderLines
{
    private const REFUSED = 'refused';

    /**
     * @throws CreditNoteLineExceedsOrderException
     * @throws CreditNoteLineTooPreciseException   when a line is refunded with more decimals than it was sold with
     */
    public function assertWithinOrder(CreditNote $creditNote): void
    {
        $order = $creditNote->getOrder();

        if (null === $order || self::REFUSED === $creditNote->getCreditNoteStatus()?->getCode()) {
            return;
        }

        $asked = [];
        $lines = [];

        foreach ($creditNote->getCreditNoteDetails() as $creditNoteDetail) {
            $orderProductId = $creditNoteDetail->getOrderProductId();

            if (null === $orderProductId || null === $creditNoteDetail->getOrderProduct()) {
                continue;
            }

            $line = $creditNoteDetail->getOrderProduct();
            $quantity = (float) $creditNoteDetail->getQuantity();

            // The document prints the decimals of the line: 0.333 kg would read 0.33 kg on a
            // total computed on 0.333.
            if (!QuantityScale::fits($quantity, (int) $line->getQuantityDecimals())) {
                throw new CreditNoteLineTooPreciseException(
                    (string) $order->getRef(),
                    (string) $line->getTitle(),
                    $quantity,
                    (int) $line->getQuantityDecimals(),
                    $line->getUnitCode(),
                );
            }

            $asked[(int) $orderProductId] = ($asked[(int) $orderProductId] ?? 0.0) + $quantity;
            $lines[(int) $orderProductId] = $line;
        }

        if ([] === $asked) {
            return;
        }

        // Two credit notes written at the same time on the order count each other.
        OrderRowLock::take((int) $order->getId());

        $refunded = $this->refundedByOthers($creditNote, array_values(array_keys($asked)));

        foreach ($asked as $orderProductId => $quantity) {
            $line = $lines[$orderProductId];
            $held = (float) $line->getQuantity();
            $already = $refunded[$orderProductId] ?? 0.0;

            // Compared in millionths, what a quantity is stored to: 0.1 + 0.2 is 0.3.
            if (QuantityScale::micro($already) + QuantityScale::micro($quantity) > QuantityScale::micro($held)) {
                throw new CreditNoteLineExceedsOrderException(
                    (string) $order->getRef(),
                    (string) $line->getTitle(),
                    $held,
                    $already,
                    $quantity,
                    (int) $line->getQuantityDecimals(),
                    $line->getUnitCode(),
                );
            }
        }
    }

    /**
     * @param list<int> $orderProductIds
     *
     * @return array<int, float> what the other credit notes refund, by order product id
     */
    private function refundedByOthers(CreditNote $creditNote, array $orderProductIds): array
    {
        // A locking read, for the reason given in CreditNoteOrderCeiling::grantedByOthers().
        $lines = implode(', ', array_map(static fn (int $index): string => ':line'.$index, array_keys($orderProductIds)));
        $sql = 'SELECT d.`order_product_id`, SUM(d.`quantity`)'
            .' FROM `credit_note_detail` d'
            .' INNER JOIN `credit_note` cn ON cn.`id` = d.`credit_note_id`'
            .' INNER JOIN `credit_note_status` s ON s.`id` = cn.`status_id`'
            .' WHERE d.`order_product_id` IN ('.$lines.') AND s.`code` <> :refused'
            .(null === $creditNote->getId() ? '' : ' AND cn.`id` <> :self')
            .' GROUP BY d.`order_product_id` FOR UPDATE';
        $statement = Propel::getWriteConnection(CreditNoteTableMap::DATABASE_NAME)->prepare($sql);
        $statement->bindValue(':refused', self::REFUSED);

        foreach ($orderProductIds as $index => $orderProductId) {
            $statement->bindValue(':line'.$index, $orderProductId, \PDO::PARAM_INT);
        }

        if (null !== $creditNote->getId()) {
            $statement->bindValue(':self', (int) $creditNote->getId(), \PDO::PARAM_INT);
        }

        $statement->execute();

        return array_map('floatval', $statement->fetchAll(\PDO::FETCH_KEY_PAIR));
    }
}
