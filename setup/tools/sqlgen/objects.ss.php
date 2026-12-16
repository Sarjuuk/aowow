<?php

namespace Aowow;

if (!defined('AOWOW_REVISION'))
    die('illegal access');

if (!CLI)
    die('not in cli mode');


CLISetup::registerSetup("sql", new class extends SetupScript
{
    protected array $info = array(
        'objects' => [[], CLISetup::ARGV_PARAM, 'Compiles data for type: Gameobject from dbc and world db.']
    );

    protected array $dbcSourceFiles  = ['lock', 'taxipathnode'];
    protected array $worldDependency = ['gameobject_template', 'gameobject_template_addon', 'gameobject_template_locale', 'gameobject_questitem'];

    public function generate() : bool
    {
        $baseQuery =
           'SELECT    go.entry,
                      `type`,
                      IF(`type` = 2,                                       -2,     -- cat: questgiver > quests
                          IF(`type` = 3 AND IFNULL(gqi.`ItemId`, 0) <> 0,  -2,     -- cat: contains any questitem > quests
                          IF(`type` = 8 AND `data0` IN (1, 2, 3, 4, 1552), -6,     -- cat: spellfocus subgroup > tools
                          IF(`type` IN (3, 6, 9, 15, 19, 25),              `type`, -- cat: is of type "regular chest, trap, book, transport, mailbox, fish swarm" > keep type as cat
                                                                           0       -- cat: default - none
                      )))),
                      0 AS "event",                                                -- linked worldevent
                      `displayId`,
                      go.`name`,
                      IFNULL(gtl2.`name`, "") AS "name_loc2",
                      IFNULL(gtl3.`name`, "") AS "name_loc3",
                      IFNULL(gtl4.`name`, "") AS "name_loc4",
                      IFNULL(gtl6.`name`, "") AS "name_loc6",
                      IFNULL(gtl8.`name`, "") AS "name_loc8",
                      IFNULL(goa.`faction`, 0),
                      IFNULL(goa.`flags`, 0),
                      0                                                                                                                    AS "cuFlags",
                      IF(`type` IN (3, 25), `data1`, 0)                                                                                    AS "lootId",
                      IF(`type` IN (2, 3, 6, 10, 13, 24, 26), `data0`, IF(`type` IN (0, 1), `data1`, 0))                                   AS "lockId",
                      0                                                                                                                    AS "reqSkill",
                      IF(`type` = 9, `data0`, IF(`type` = 10, `data7`, 0))                                                                 AS "pageTextId",
                      IF(`type` = 1, `data3`, IF(`type` =  3, `data7`, IF(`type` = 10, `data12`, IF(`type` = 8, `data2`, 0))))             AS "linkedTrapId",
                      GREATEST(IF(`type` = 5, `data5`, IF(`type` =  3, `data8`, IF(`type` = 10, `data1`, IF(`type` = 8, `data4`, 0)))), 0) AS "reqQuest",
                      IF(`type` = 8, `data0`, 0)                                                                                           AS "spellFocusId",
                      IF(`type` = 10, `data10`, IF(`type` IN (18, 24), `data1`, IF(`type` = 26, `data2`, IF(`type` = 22, `data0`, 0))))    AS "onUseSpellId",
                      IF(`type` = 18, `data4`, 0)                                                                                          AS "onSuccessSpell",
                      IF(`type` = 18, `data2`, IF(`type` = 24, `data3`, 0))                                                                AS "auraSpellId",
                      IF(`type` = 30, `data2`, IF(`type` = 24, `data4`, IF(`type` = 6, `data3`, 0)))                                       AS "triggeredSpellId",
                      CASE `type`                                                                                                          -- miscInfo:
                          WHEN  3 THEN CONCAT_WS(" ", `data3`, `data4`, `data5`, `data2`)                                                  --   loot (lootEvent, min, max, restock)
                          WHEN  7 THEN `data3`                                                                                             --   chair (useEvent)
                          WHEN 10 THEN `data2`                                                                                             --   goober (useEvent)
                          WHEN 11 THEN CONCAT_WS(" ", `data3`, `data4`)                                                                    --   transport (pauseEvent1 pauseEvent2)
                          WHEN 13 THEN `data2`                                                                                             --   camera (useEvent)
                          WHEN 15 THEN CONCAT_WS(" ", `data3`, `data4`, `data6`, `data0`)                                                  --   mo transport (startEvent, stopEvent, transMapId, pathId)
                          WHEN 23 THEN CONCAT_WS(" ", `data0`, `data1`, `data2`)                                                           --   meetingStone (minLevel, maxLevel, zone)
                          WHEN 25 THEN CONCAT_WS(" ", `data2`, `data3`, 0)                                                                 --   loot (min, max, restock)
                          WHEN 26 THEN `data1`                                                                                             --   flagdrop (pickupOrCreate event)
                          WHEN 29 THEN CONCAT_WS(" ", `data4`, `data5`, `data6`, `data7`, `data8`, `data9`, `data10`, `data11`,            --   capturePoint - events (winA/H, contestedA/H, progressA/H, neutralA/H)
                                                      `data14`, `data15`, `data16`, `data17`, `data0`)                                     --   capturePoint - data (minPlayer, maxPlayer, minTime, maxTime, radius)
                          WHEN 33 THEN CONCAT_WS(" ", `data3`, `data9`, `data14`, `data19`, `data22`)                                      --   building (intactEvent, damagedEvent, destroyedEvent, rebuildingEvent, damageEvent)
                          ELSE ""                                                                                                          --   <none>
                      END                                                                                                                   AS "miscInfo",
                      NULLIF(IF(`ScriptName` <> "", `ScriptName`, `AIName`), ""),
                      `StringId`
            FROM      gameobject_template go
            LEFT JOIN gameobject_template_addon  goa  ON go.`entry` =  goa.`entry`
            LEFT JOIN gameobject_template_locale gtl2 ON go.`entry` = gtl2.`entry` AND gtl2.`locale` = "frFR"
            LEFT JOIN gameobject_template_locale gtl3 ON go.`entry` = gtl3.`entry` AND gtl3.`locale` = "deDE"
            LEFT JOIN gameobject_template_locale gtl4 ON go.`entry` = gtl4.`entry` AND gtl4.`locale` = "zhCN"
            LEFT JOIN gameobject_template_locale gtl6 ON go.`entry` = gtl6.`entry` AND gtl6.`locale` = "esES"
            LEFT JOIN gameobject_template_locale gtl8 ON go.`entry` = gtl8.`entry` AND gtl8.`locale` = "ruRU"
            LEFT JOIN gameobject_questitem gqi        ON go.`entry` =  gqi.`GameObjectEntry`
            GROUP BY  go.`entry`
            LIMIT     %i, %i';

        DB::Aowow()->qry('TRUNCATE ::objects');

        $i = 0;
        while ($objects = DB::World()->selectAssoc($baseQuery, CLISetup::SQL_BATCH * $i, CLISetup::SQL_BATCH))
        {
            CLI::write(' * batch #' . ++$i . ' (' . count($objects) . ')', Log::LEVEL_ALWAYS, true, true);

            foreach ($objects as $object)
                DB::Aowow()->qry('INSERT INTO ::objects VALUES %l', $object);
        }

        CLI::write('[objects] - updating categories..');

        // update mo transport miscinfo
        DB::Aowow()->qry(
           'UPDATE ::objects o
            JOIN   (SELECT n.`mapId`, n.`posX`, n.`posY`, n.`pathId` FROM dbc_taxipathnode n JOIN dbc_taxipathnode x ON x.`pathId` = n.`pathId` AND x.`nodeIdx` = n.`nodeIdx` + 1 AND x.`flags` & 2 GROUP BY n.`pathId` ORDER BY n.nodeIdx ASC) tpn
                ON tpn.`pathId` = SUBSTRING_INDEX(o.`miscInfo`, " ", -1)
            SET    o.`miscInfo` = CONCAT_WS(" ", o.`miscInfo`, `mapId`, `posX`, `posY`)
            WHERE  o.`type` =  %i',
            OBJECT_MO_TRANSPORT
        );

        // update chests typeCat and reqSkill depending on locks
        DB::Aowow()->qry(
           'UPDATE ::objects o
            JOIN   dbc_lock l ON l.`id` = o.`lockId`
            SET    `typeCat`  = IF(`type` = 3 AND (l.`properties1` = 1 OR l.`properties2` = 1), -5,  -- footlocker
                                IF(`type` = 3 AND (l.`properties1` = 2), -3,                         -- herb
                                IF(`type` = 3 AND (l.`properties1` = 3), -4, o.`typeCat`))),         -- ore
                   `reqSkill` = IF(`type` = 3 AND  l.`properties1` IN (1, 2, 3), IF(l.`reqSkill1` > 1, l.`reqSkill1`, 1),
                                IF(`type` = 3 AND  l.`properties2` = 1, IF(l.`reqSkill2` > 1, l.`reqSkill2`, 1), 0))
            WHERE  o.`type` = 3'
        );

        // update uncategorized objects as interactive if they are locked
        DB::Aowow()->qry('UPDATE ::objects SET `typeCat` = -9 WHERE `typeCat` = 0 AND `lockId` > 0');

        $this->reapplyCCFlags('objects', Type::OBJECT);

        return true;
    }
});

?>
