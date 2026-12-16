<?php

namespace Aowow;

if (!defined('AOWOW_REVISION'))
    die('illegal access');


// TrinityCore - EventScripts / WaypointScripts

enum EventScriptType : int
{
    case EVENT    = 1;
    case WAYPOINT = 2;
 // case SPELL    = 3;                                      // DEPRECATED system

    public function storage() : string
    {
        return match ($this)
        {
            self::EVENT    => 'event_scripts',
            self::WAYPOINT => 'waypoint_scripts',
         // self::SPELL    => 'spell_scripts'
        };
    }
}

?>
