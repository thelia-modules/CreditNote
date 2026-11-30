# The quantity of a credit note line becomes a DOUBLE, as `order_product.quantity` is since
# Thelia 3.4: a line of goods sold by weight refunds 1.25 kg, not 1. A whole number keeps its
# value.
#
# The step is skipped when the column is already a DOUBLE, so the script can be played again
# or on a shop installed at this version.

SET @credit_note_step = (
    SELECT IF(COUNT(*) = 1, 'ALTER TABLE `credit_note_detail` MODIFY `quantity` DOUBLE DEFAULT 0 NOT NULL', 'SELECT 1')
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'credit_note_detail' AND COLUMN_NAME = 'quantity' AND DATA_TYPE = 'int'
);
PREPARE credit_note_statement FROM @credit_note_step;
EXECUTE credit_note_statement;
DEALLOCATE PREPARE credit_note_statement;
