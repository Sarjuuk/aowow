<?php

namespace Aowow;

if (!defined('AOWOW_REVISION'))
    die('illegal access');


/*
 * 3D model below Quick Facts and "View in 3D" for NPC, object and item pages and the character in the profiler, rendered by static/js/modelviewer3d.js.
 * Off unless the config MODELVIEWER_3D is set. Model files come from `php aowow --build=modelviewer`
 * and are served from MODELVIEWER_URL, or from STATIC_URL/modelviewer when that is empty.
 */
class ModelViewer3D
{
    private const string LOCAL_DIR = 'static/modelviewer/models/';

    // creature_template_addon.SheathState
    private const int SHEATH_STATE_MELEE  = 1;
    private const int SHEATH_STATE_RANGED = 2;

    // Type => [model dir, ModelViewer.show() type]
    private const array KINDS = array(
        Type::NPC    => ['npc',    1],
        Type::OBJECT => ['object', 2],
        Type::ITEM   => ['item',   3]
    );

    /**
     * @param int $slot item inventory type; decides between the item's own model and the item worn by a character
     * @return array|false data for BUTTON_VIEW3D; false keeps the button disabled
     */
    public static function button(int $type, int $typeId, int $displayId, int $slot = 0) : array|false
    {
        if (!Cfg::get('MODELVIEWER_3D') || $displayId <= 0)
            return false;

        if (!isset(self::KINDS[$type]))
            return false;

        [$kind, $jsType] = self::KINDS[$type];

        // with local files we know up front whether a model exists for this display
        if (!Cfg::get('MODELVIEWER_URL') && !file_exists(self::LOCAL_DIR.$kind.'/'.$displayId.'.mvz'))
            return false;

        $button = ['type' => $jsType, 'typeId' => $typeId, 'displayId' => $displayId];
        if ($type == Type::ITEM)
            $button['slot'] = $slot;
        else if ($type == Type::NPC && ($equip = self::getNpcWeapons($typeId)))
            $button['equip'] = $equip;

        return $button;
    }

    /**
     * @param array $button result of button()
     * @return array script definitions for TemplateResponse::addScript()
     */
    public static function scripts(array $button) : array
    {
        return self::viewer(['type' => $button['type'], 'displayId' => $button['displayId'], 'slot' => $button['slot'] ?? 0, 'equip' => $button['equip'] ?? []]);
    }

    /** @return array script definitions for TemplateResponse::addScript(); empty if the viewer is disabled */
    public static function profilerScripts() : array
    {
        return Cfg::get('MODELVIEWER_3D') ? self::viewer([]) : [];
    }

    private static function viewer(array $opt) : array
    {
        $opt['url'] = rtrim(Cfg::get('MODELVIEWER_URL'), '/') ?: Cfg::get('STATIC_URL').'/modelviewer';

        return array(
            [SC_JS_STRING, 'var g_modelViewer3d = '.Util::toJSON($opt).';'],
            [SC_JS_FILE,   'js/pako_inflate.min.js'],
            [SC_JS_FILE,   'js/modelviewer3d.js']
        );
    }

    /** @return array [[inventory type, displayId, sheathe type if it is put away], ...] */
    private static function getNpcWeapons(int $npcId) : array
    {
        $slots = DB::World()->selectRow('SELECT `ItemID1`, `ItemID2`, `ItemID3` FROM creature_equip_template WHERE `CreatureID` = %i ORDER BY `ID` ASC LIMIT 1', $npcId);
        if (!$slots || !array_filter($slots))
            return [];

        $items = DB::World()->selectAssoc('SELECT `entry` AS ARRAY_KEY, `displayid`, `InventoryType`, `sheath` FROM item_template WHERE `entry` IN %in', array_filter(array_values($slots)));
        $state = DB::World()->selectCell('SELECT `SheathState` FROM creature_template_addon WHERE `entry` = %i', $npcId) ?? self::SHEATH_STATE_MELEE;

        $result = [];
        foreach ([INVTYPE_WEAPONMAINHAND, INVTYPE_WEAPONOFFHAND] as $i => $hand)
        {
            if (!($item = $items[$slots['ItemID'.($i + 1)]] ?? null))
                continue;

            $weapon = [$item['InventoryType'] == INVTYPE_SHIELD ? INVTYPE_SHIELD : $hand, $item['displayid']];
            if ($state != self::SHEATH_STATE_MELEE)
                $weapon[] = $item['sheath'];

            $result[] = $weapon;
        }

        // a ranged weapon is only visible while in use
        if ($state == self::SHEATH_STATE_RANGED && ($item = $items[$slots['ItemID3']] ?? null))
            $result[] = [$item['InventoryType'], $item['displayid']];

        return $result;
    }
}

?>
