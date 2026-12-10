<?php

namespace Aowow;

if (!defined('AOWOW_REVISION'))
    die('illegal access');


class AdminSpawnoverrideResponse extends TextResponse
{
    private const int ERR_NONE          = 0;
    private const int ERR_NO_POINTS     = 1;
    private const int ERR_WORLD_POS     = 2;
    private const int ERR_WRONG_TYPE    = 3;
    private const int ERR_WRITE_DB      = 4;
    private const int ERR_MISCELLANEOUS = 999;

    protected int   $requiredUserGroup = U_GROUP_MODERATOR;

    protected array $expectedGET       = array(
        'type'  => ['filter' => FILTER_VALIDATE_INT],
        'guid'  => ['filter' => FILTER_VALIDATE_INT],
        'area'  => ['filter' => FILTER_VALIDATE_INT],
        'floor' => ['filter' => FILTER_VALIDATE_INT],
        'range' => ['filter' => FILTER_VALIDATE_INT, 'options' => ['min_range' => 1, 'max_range' => 1000]]
    );

    protected function generate() : void
    {
        if (!$this->assertGET('type', 'guid', 'area', 'floor'))
        {
            Log::info('malformed request received');
            $this->result = self::ERR_MISCELLANEOUS;
            return;
        }

        $guid  = $this->_get['guid'];
        $type  = $this->_get['type'];
        $area  = $this->_get['area'];
        $floor = $this->_get['floor'];

        if (!($tbl = WorldPosition::getStorageByType($type)))
        {
            Log::warn("can't move pip of type", Type::getFileString($type));
            $this->result = self::ERR_WRONG_TYPE;
            return;
        }

        if (!($wPos = WorldPosition::getForGUID($type, $guid)))
        {
            $this->result = self::ERR_WORLD_POS;
            return;
        }

        if (!($point = WorldPosition::toZonePos($wPos[$guid]['mapId'], $wPos[$guid]['mapX'], $wPos[$guid]['mapY'], $area, $floor)))
        {
            $this->result = self::ERR_NO_POINTS;
            return;
        }

        if (!($curPos = DB::Aowow()->selectAssoc('SELECT `guid` AS ARRAY_KEY, `areaId`, `areaX`, `areaY`, `floor`, `flags` FROM %n WHERE `guid` = %i', $tbl, $guid)))
        {
            $this->result = self::ERR_MISCELLANEOUS;
            return;
        }

        if (($_ = $curPos[$guid]['flags'] & 0xFFF00) || ($curPos[$guid]['flags'] & SPAWNTYPE_VEHICLE_ACCESSORY))
        {
            Log::warn('tried to move', $_ ? 'transport passenger' : 'vehicle accessory', '(linked to parent spawn point) TYPE #'.$type.'; GUID #'.$guid);
            $this->result = self::ERR_WRONG_TYPE;
            return;
        }

        $overrides = [['type' => $type, 'typeGuid' => $guid, 'areaId' => $area, 'floor' => $floor, 'revision' => AOWOW_REVISION]];
        $newPos    = [$guid => ['areaId' => $point[0]['areaId'], 'areaX' => $point[0]['posX'], 'areaY' => $point[0]['posY'], 'floor' => $point[0]['floor']]];

        // disallowed for MO Transports
        if (($range = $this->_get['range']) && !($curPos[$guid]['flags'] & SPAWNTYPE_MO_TRANSPORT))
        {
            $entityNear = DB::Aowow()->selectAssoc(
               'SELECT s.`guid` AS ARRAY_KEY, s.`mapId`, s.`mapX`, s.`mapY`, s.`areaX`, s.`areaY`, s.`flags`
                FROM   %n AS s
                JOIN   %n AS x ON x.`guid` = %i
                WHERE  s.`guid` <> x.`guid` AND s.`floor` = x.`floor` AND s.`areaId` = x.`areaId` AND s.`typeId` = x.`typeId` AND POW(s.`mapX` - x.`mapX`, 2) + POW(s.`mapY` - x.`mapY`, 2) <= POW(%i, 2)',
                $tbl, $tbl, $guid, $range
            );

            foreach ($entityNear ?? [] as $nGuid => $nWPos)
            {
                // don't move passengers
                if ($nWPos['flags'] & (0xFFF00 | SPAWNTYPE_VEHICLE_ACCESSORY))
                    continue;
                if (!($nAPos = WorldPosition::toZonePos($nWPos['mapId'], $nWPos['mapX'], $nWPos['mapY'], $area, $floor)))
                    continue;

                $overrides[]    = ['type' => $type, 'typeGuid' => $nGuid, 'areaId' => $area, 'floor' => $floor, 'revision' => AOWOW_REVISION];

                $curPos[$nGuid] = ['areaId' => $curPos[$guid]['areaId'], 'areaX' => $nWPos['areaX'],   'areaY' => $nWPos['areaY'],   'floor' => $curPos[$guid]['floor']];
                $newPos[$nGuid] = ['areaId' => $nAPos[0]['areaId'],      'areaX' => $nAPos[0]['posX'], 'areaY' => $nAPos[0]['posY'], 'floor' => $nAPos[0]['floor']];
            }
        }

        DB::Aowow()->begin();
        try
        {
            foreach ($overrides as $o)
                DB::Aowow()->query('REPLACE INTO ::spawns_override %v', $o);

            foreach ($newPos as $idx => $n)
                DB::Aowow()->query('UPDATE %n SET %a WHERE `guid` = %i', $tbl, $n, $idx);
        }
        catch (\Dibi\DriverException $e)
        {
            Log::exception($e);

            DB::Aowow()->rollback();

            $this->result = self::ERR_WRITE_DB;
            return;
        }
        DB::Aowow()->commit();

        // move passengers and waypoints with transport
        if ($type == Type::OBJECT && ($curPos[$guid]['flags'] & SPAWNTYPE_MO_TRANSPORT))
        {
            $mapId  = DB::Aowow()->SelectCell('SELECT SUBSTRING_INDEX(`miscInfo`, " ", 1) FROM ::objects o JOIN ::objects_spawns s ON s.`typeId` = o.`id` WHERE s.`guid` = %i', $guid);
            $spawns = DB::Aowow()->selectAssoc(
               'SELECT `guid`, `mapId`, `mapX`, `mapY`, %i AS "type" FROM ::creature_spawns WHERE (`flags` & %i) = %i UNION
                SELECT `guid`, `mapId`, `mapX`, `mapY`, %i AS "type" FROM ::objects_spawns  WHERE (`flags` & %i) = %i',
                Type::NPC, $mapId << 8, $mapId << 8, Type::OBJECT, $mapId << 8, $mapId << 8
            );
            $this->updatePoints(false, $spawns, $area, $floor);

            if ($wps = DB::Aowow()->selectAssoc('SELECT w.`pathId`, w.`point`, w.`mapId`, w.`mapX`, w.`mapY`, %i AS "type" FROM ::objects_waypoints w JOIN ::objects_spawns o ON o.pathId = w.pathId WHERE o.`guid` = %i', Type::OBJECT, $guid))
                $this->updatePoints(true, $wps, $area, $floor);
        }

        // if creature try for waypoints
        if ($type == Type::NPC)
        {
            if ($wps = DB::Aowow()->selectAssoc('SELECT c.`guid` AS ARRAY_KEY, w.`point` AS ARRAY_KEY2, w.`pathId`, w.`point`, w.`mapId`, w.`mapX`, w.`mapY`, %i AS "type" FROM ::creature_waypoints w JOIN ::creature_spawns c ON c.pathId = w.pathId WHERE c.`guid` IN %in', Type::NPC, array_keys($newPos)))
                foreach($wps as $nodes)
                    $this->updatePoints(true, $nodes, $area, $floor);

            // also move linked vehicle accessories (on the very same position)
            foreach ($curPos as $idx => $cp)
                DB::Aowow()->qry('UPDATE %n SET %a WHERE (`flags` & %i) AND `areaId` = %i AND CAST(`areaX` * 10 AS SIGNED) = %i AND CAST(`areaY` * 10 AS SIGNED) = %i AND `floor` = %i',
                    $tbl, $newPos[$idx], SPAWNTYPE_VEHICLE_ACCESSORY, $cp['areaId'], $cp['areaX'] * 10, $cp['areaY'] * 10, $cp['floor']);
        }

        $this->result = self::ERR_NONE;
    }

    private function updatePoints(bool $isWP, array $points, int $area, int $floor) : void
    {
        foreach ($points as $p)
        {
            if ($point = WorldPosition::toZonePos($p['mapId'], $p['mapX'], $p['mapY'], $area, $floor))
            {
                $new = array(
                    'areaX'  => $point[0]['posX'],
                    'areaY'  => $point[0]['posY'],
                    'areaId' => $point[0]['areaId'],
                    'floor'  => $point[0]['floor']
                );

                if ($isWP)
                    DB::Aowow()->qry('UPDATE %n SET %a WHERE `pathId` = %i AND `point` = %i', $p['type'] == Type::NPC ? '::creature_waypoints' : '::objects_waypoints', $new, $p['pathId'], $p['point']);
                else
                    DB::Aowow()->qry('UPDATE %n SET %a WHERE `guid` = %i', $p['type'] == Type::NPC ? '::creature_spawns' : '::objects_spawns', $new, $p['guid']);
            }
        }
    }
}

?>
