ALTER TABLE `aowow_spell`
    ADD COLUMN `casterAuraState` tinyint(3) unsigned NOT NULL AFTER `spellFocusObject`,
    ADD COLUMN `targetAuraState` tinyint(3) unsigned NOT NULL AFTER `casterAuraState`,
    ADD COLUMN `casterAuraStateNot` tinyint(3) unsigned NOT NULL AFTER `targetAuraState`,
    ADD COLUMN `targetAuraStateNot` tinyint(3) unsigned NOT NULL AFTER `casterAuraStateNot`
;

DROP TABLE IF EXISTS `dbc_spell`;

UPDATE `aowow_dbversion` SET `sql` = CONCAT(IFNULL(`sql`, ''), ' spell');
