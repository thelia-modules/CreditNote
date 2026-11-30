<?php

declare(strict_types=1);

namespace CreditNote\Exception;

/**
 * The credit notes of an order would refund more of one of its lines than it holds. The
 * quantities carry the decimals and the unit the line was sold with (1.25 kg), for the message
 * to write them as the order did.
 */
final class CreditNoteLineExceedsOrderException extends \RuntimeException
{
    public function __construct(
        public readonly string $orderRef,
        public readonly string $lineTitle,
        public readonly float $held,
        public readonly float $refunded,
        public readonly float $asked,
        public readonly int $quantityDecimals = 0,
        public readonly ?string $unitCode = null,
    ) {
        parent::__construct(\sprintf(
            'Line "%s" of order %s holds %s: %s already refunded, %s asked.',
            $lineTitle,
            $orderRef,
            self::number($held),
            self::number($refunded),
            self::number($asked),
        ));
    }

    private static function number(float $quantity): string
    {
        return rtrim(rtrim(\sprintf('%.6F', $quantity), '0'), '.');
    }
}
