DROP TABLE IF EXISTS `dbc_characterfacialhairstyles`;
DROP TABLE IF EXISTS `dbc_creaturedisplayinfo`;
DROP TABLE IF EXISTS `dbc_creaturedisplayinfoextra`;
DROP TABLE IF EXISTS `dbc_creaturemodeldata`;
DROP TABLE IF EXISTS `dbc_itemdisplayinfo`;

DELETE FROM `aowow_config` WHERE `key` IN ('modelviewer_3d', 'modelviewer_url');
INSERT INTO `aowow_config` (`key`, `value`, `default`, `cat`, `flags`, `comment`) VALUES
    ('modelviewer_3d',  '0', '0',  1, 132, 'show the 3D model on NPC, object, item and profiler pages - model files are built with: php aowow --build=modelviewer'),
    ('modelviewer_url', '',  NULL, 1, 136, 'base URL of the 3D model files; leave empty to serve them from STATIC_URL/modelviewer');
