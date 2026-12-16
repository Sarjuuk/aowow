ALTER TABLE `aowow_profiler_sync` ADD COLUMN `lastUpdated` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER `errorCode`;

UPDATE `aowow_profiler_sync` SET `lastUpdated` = FROM_UNIXTIME(`requestTime`);

ALTER TABLE `aowow_profiler_sync` DROP COLUMN `requestTime`;
