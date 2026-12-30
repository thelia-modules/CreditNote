# The English title of the credit note type for a returned product was "Back Product", which does
# not say what it is for. It becomes "Returned product", only where the title is still the one the
# module wrote: a merchant may have changed it.
#
# The step is skipped on a shop where the module was never activated: the tables do not exist yet.

SET @credit_note_step = (
    SELECT IF(COUNT(*) = 2, 'UPDATE `credit_note_type_i18n` JOIN `credit_note_type` ON `credit_note_type`.`id` = `credit_note_type_i18n`.`id` SET `credit_note_type_i18n`.`title` = ''Returned product'' WHERE `credit_note_type`.`code` = ''back_product'' AND `credit_note_type_i18n`.`locale` = ''en_US'' AND BINARY `credit_note_type_i18n`.`title` = ''Back Product''', 'DO 0')
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('credit_note_type', 'credit_note_type_i18n')
);
PREPARE credit_note_statement FROM @credit_note_step;
EXECUTE credit_note_statement;
DEALLOCATE PREPARE credit_note_statement;
