UPDATE `aowow_config` SET `key` = 'log_level', `comment` = 'error_reporting density - 0:None, 1:Error, 2:Warning, 3:Info' WHERE `key` = 'debug';

INSERT INTO `aowow_config` (`key`, `value`, `default`, `cat`, `flags`, `comment`) VALUES ('debug', 0, 0, 1, 132, 'pretty prints json output, skips wait times, etc.');
