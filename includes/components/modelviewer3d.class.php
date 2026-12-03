<?php

namespace Aowow;

if (!defined('AOWOW_REVISION'))
    die('illegal access');


/*
 * 3D model below Quick Facts and "View in 3D" for NPC, object and item pages, rendered by static/js/modelviewer3d.js.
 * Off unless the config MODELVIEWER_3D is set. Model files come from `php aowow --build=modelviewer`
 * and are served from MODELVIEWER_URL, or from STATIC_URL/modelviewer when that is empty.
 */
class ModelViewer3D
{
    private const string LOCAL_DIR = 'static/modelviewer/models/';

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
        if (!Cfg::get('MODELVIEWER_URL') && !file_exists(self::LOCAL_DIR.$kind.'/'.$displayId.'.json'))
            return false;

        $button = ['type' => $jsType, 'typeId' => $typeId, 'displayId' => $displayId];
        if ($type == Type::ITEM)
            $button['slot'] = $slot;

        return $button;
    }

    /**
     * @param array $button result of button()
     * @return array script definitions for TemplateResponse::addScript()
     */
    public static function scripts(array $button) : array
    {
        $url = rtrim(Cfg::get('MODELVIEWER_URL'), '/') ?: Cfg::get('STATIC_URL').'/modelviewer';

        return array(
            [SC_JS_STRING, 'var g_modelViewer3d = '.Util::toJSON(['url' => $url, 'type' => $button['type'], 'displayId' => $button['displayId'], 'slot' => $button['slot'] ?? 0]).';'],
            [SC_JS_FILE,   'js/modelviewer3d.js']
        );
    }
}

?>
