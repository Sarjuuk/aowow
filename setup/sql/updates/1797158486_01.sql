UPDATE `aowow_dbversion` SET
    `sql` = CONCAT(IFNULL(`sql`, ''), ' zones'),
    `build` = CONCAT(IFNULL(`build`, ''), ' globaljs')
;
