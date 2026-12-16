UPDATE `aowow_config` SET `value` = IF(`value` <> '1500M', `value`, '2G'), `default` = '2G' WHERE `key` = 'memory_limit';
