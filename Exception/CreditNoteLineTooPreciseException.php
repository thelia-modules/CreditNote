<?php

declare(strict_types=1);

namespace CreditNote\Exception;

/**
 * A credit note would refund a line with more decimals than the line was sold with: 0.333 kg
 * of a line sold to the hundredth. The document prints the quantity with the decimals of the
 * line, so it would print 0.33 kg for a total computed on 0.333.
 */
final class CreditNoteLineTooPreciseException extends \RuntimeException
{
    public function __construct(
        public readonly string $orderRef,
        public readonly string $lineTitle,
        public readonly float $asked,
        public readonly int $quantityDecimals,
        public readonly ?string $unitCode = null,
    ) {
        parent::__construct(\sprintf(
            'Line "%s" of order %s is sold with %d decimal(s), %s asked.',
            $lineTitle,
            $orderRef,
            $quantityDecimals,
            rtrim(rtrim(\sprintf('%.6F', $asked), '0'), '.'),
        ));
    }
}
