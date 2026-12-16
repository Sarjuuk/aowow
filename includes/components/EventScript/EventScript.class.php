<?php

namespace Aowow;

if (!defined('AOWOW_REVISION'))
    die('illegal access');


// TrinityCore - EventScripts / WaypointScripts

// OBJECT_TYPE_GOOBER                   EventScriptType::EVENT      player     > object
// OBJECT_TYPE_CAMERA                   EventScriptType::EVENT      player     > object
// OBJECT_TYPE_MO_TRANSPORT             EventScriptType::EVENT      object     > object
// GAMEOBJECT_TYPE_CHEST                EventScriptType::EVENT      player     > object
// ScriptEvent::CMD_CALLSCRIPT_TO_UNIT  evt.ScriptType              evt.Target > null
// NPC on WaypointPath                  EventScriptType::WAYPOINT   npc        > null
// SPELL_EFFECT_SCRIPT_EVENT            EventScriptType::EVENT      caster     > target
// FlightPath (NOT USED)                EventScriptType::EVENT      player     > player

// hmm, somehow merge with SmartHelper?
trait TrEventHelper
{
    private function resolveGuid(int $type, int $guid) : ?int
    {
        if ($type == Type::NPC && ($_ = DB::Aowow()->selectCell('SELECT `typeId` FROM ::creature_spawns WHERE `guid` = %i', $guid)))
            return $_;
        else if ($type == Type::OBJECT && ($_ = DB::Aowow()->selectCell('SELECT `typeId` FROM ::objects_spawns WHERE `guid` = %i', $guid)))
            return $_;

        Log::info('failed to resolve guid '.$guid.' of type '.$type);
        return null;
    }

    private function numRange(int $min, int $max, bool $isTime) : string
    {
        if ($isTime)
            return Util::createNumRange($min, $max, ' &ndash; ', fn($x) => DateTime::formatTimeElapsedFloat($x));

        return Util::createNumRange($min, $max, ' &ndash; ') ?: 0;
    }

    private function formatTime(int $time, int $_, bool $isMilliSec) : string
    {
        if (!$time)
            return '';

        return DateTime::formatTimeElapsedFloat($time * ($isMilliSec ? 1 : 1000));
    }

    private function castFlags(int $flags) : string
    {
        if ($x = ($flags & ~SmartAI::CAST_FLAG_VALIDATE))
        {
            Log::info('SmartAI::castFlags - unknown SmartCastFlags '.Util::asBin($x).' set on id #'.$this->id);
            $flags &= SmartAI::CAST_FLAG_VALIDATE;
        }

        $cf = [];
        for ($i = 1; $i <= SmartAI::CAST_FLAG_COMBAT_MOVE; $i <<= 1)
            if (($flags & $i) && ($x = Lang::smartAI('castFlags', $i)))
                $cf[]  = $x;

        return Lang::concat($cf);
    }

    private function weatherState(int $x) : string
    {
        return Lang::smartAI('weatherStates', $x) ?? Lang::smartAI('weatherStateUNK', [$x]);
    }

    private function magicSchool(int $x) : string
    {
        return Lang::getMagicSchools($x);
    }


    /********************************/
    /* string conditionals handling */
    /********************************/

    public const string CONDITIONAL_PATTERN = '/\(([^\)]*?)\)(?<!\\\\)\?(.*?)(?<!\\\\):(.*?)(?<!\\\\);/';

    private const array ESC_PAIRS = array(
        '\\' => '',   '?' => '\?',
        ':'  => '\:', ';' => '\;'
    );

    public static function escapeForConditional(string $text)
    {
        return strtr($text, self::ESC_PAIRS);
    }

    public static function unescapeForConditional(string $text)
    {
        // skip the '' => '\\' replacement
        return strtr($text, array_flip(array_filter(self::ESC_PAIRS)));
    }
}

class EventScript
{
    private array $jsGlobals  = [];
    private array $rawData    = [];
    private array $result     = [];
    private array $tabs       = [];
    /** @var array{id: int, delay: int, command: EventScriptCommand} */
    private array $itr        = [];
    private array $quotes     = [];

    public string $css = <<<CSS
        #smartai-generic .grid { clear:left; display: grid; }
        #smartai-generic .tabbed-contents { padding:0px; clear:left; }
        #smartai-generic .grid thead,
        #smartai-generic .grid tbody,
        #smartai-generic .grid tr { display: contents; }
        #sai { display: grid; }
    CSS;

    // misc data
    public readonly ?string $title;                         // title appendix for the [toggle]
    public readonly ?int    $mapId;                         //
    public readonly ?int    $areaId;                        // precalculated areaId so we don't have to look it up right now
    public readonly  int    $floor;                         //

    public function __construct(private EventScriptType $type, private array $eventIds, array $miscData = [])
    {
        $this->title  = $miscData['title']  ?? null;
        $this->mapId  = $miscData['mapId']  ?? null;
        $this->areaId = $miscData['areaId'] ?? null;
        $this->floor  = $miscData['floor']  ?? -1;

        $raw = DB::World()->selectAssoc(
           'SELECT `id`, `delay`, `command`, `datalong`, `datalong2`, `dataint`, `x`, `y`, `z`, `o` FROM %n WHERE `id` IN %in',
            $type->storage(), $eventIds
        );

        foreach ($raw as $r)
        {
            $this->rawData[] = array(
                'id'      => $r['id'],
                'delay'   => $r['delay'],
                'command' => new EventScriptCommand($r['command'], [$r['datalong'], $r['datalong2'], $r['dataint']], [$r['x'], $r['y'], $r['z'], $r['o']], $this),
            );
        }

        usort($this->rawData, fn($a, $b) => $a['delay'] <=> $b['delay']);
    }


    /*********************/
    /* Lookups by action */
    /*********************/

    public static function getOwnerOfNPCSummon(int $npcId) : array
    {
        if ($npcId <= 0)
            return [];

        $lookup = array(
            EventScriptCommand::TEMP_SUMMON_CREATURE => ['datalong' => $npcId]
        );

        return self::getActionOwner($lookup);
    }

    public static function getOwnerOfObjectSummon(int $objectId) : array
    {
        if (!($guids = DB::Aowow()->selectCol('SELECT `guid` from ::gameobject_spawns WERE `typeId` = %i', $objectId)))
            return [];

        $lookup = array(
            EventScriptCommand::RESPAWN_GAMEOBJECT => ['datalong' => $guids]
        );

        return self::getActionOwner($lookup);
    }

    public static function getOwnerOfSpellCast(int $spellId) : array
    {
        if ($spellId <= 0)
            return [];

        $lookup = array(
            EventScriptCommand::CAST_SPELL => ['datalong' => $spellId]
        );

        return self::getActionOwner($lookup);
    }

    public static function getOwnerOfSoundPlayed(int $soundId) : array
    {
        if ($soundId <= 0)
            return [];

        $lookup = array(
            EventScriptCommand::PLAY_SOUND => ['datalong' => $soundId]
        );

        return self::getActionOwner($lookup);
    }

    // lookup: SmartActionId => [[paramIdx => value], ...]
    private static function getActionOwner(array $lookup) : array
    {
        $qParts = [];
        $result = [];

        $where = $qParts = [];
        foreach ($lookup as $cmd => $params)
        {
            $pq = [];
            $aq = [DB::AND, [['`command` = %i', $cmd], [DB::OR, &$pq]]];
            foreach ($params as $field => $p)
                $pq[] = [is_array($p) ? '%n IN %in' : '%n = %i', $field, $p];

            $qParts[] = $aq;
            unset($pq);
        }

        if ($qParts)
            $where[] = [DB::OR, $qParts];

        $eScripts = DB::World()->selectCol(
           'SELECT `id` FROM `event_scripts`    WHERE %and UNION
            SELECT `id` FROM `waypoint_scripts` WHERE %and',
            $where ?: [0], $where ?: [0]
        );


        /* todo
            traverse this list of potential users and pick result
                OBJECT_TYPE_GOOBER                   EventScriptType::EVENT      object
                OBJECT_TYPE_CAMERA                   EventScriptType::EVENT      object
                OBJECT_TYPE_MO_TRANSPORT             EventScriptType::EVENT      object
                GAMEOBJECT_TYPE_CHEST                EventScriptType::EVENT      object
                    $result[Type::NPC][] = $objectId
                ScriptEvent::CMD_CALLSCRIPT_TO_UNIT  evt.ScriptType              creature
                NPC on WaypointPath                  EventScriptType::WAYPOINT   creature
                    $result[Type::NPC][] = $creatureId
                SPELL_EFFECT_SCRIPT_EVENT            EventScriptType::EVENT      caster(any?)
                FlightPath (NOT USED)                EventScriptType::EVENT      player     > player
        */

        return $result;
    }


    /********************/
    /* Lookups by owner */
    /********************/

    public static function getNPCSummonsForOwner(array $eventIds) : array
    {
        // action => paramIdx with npcIds
        $lookup = array(
            EventScriptCommand::TEMP_SUMMON_CREATURE => ['datalong']
        );

        return self::getOwnerAction($eventIds, $lookup);
    }

    public static function getObjectSummonsForOwner(array $eventIds) : array
    {
        // action => paramIdx with objectIds
        $lookup = array(
            EventScriptCommand::RESPAWN_GAMEOBJECT => ['datalong']
        );

        return self::getOwnerAction($eventIds, $lookup);
    }

    public static function getSpellCastsForOwner(array $eventIds) : array
    {
        // action => paramIdx with spellIds
        $lookup = array(
            EventScriptCommand::CAST_SPELL => ['datalong']
        );

        return self::getOwnerAction($eventIds, $lookup);
    }

    public static function getSoundsPlayedForOwner(array $eventIds) : array
    {
        // action => paramIdx with soundIds
        $lookup = array(
            EventScriptCommand::PLAY_SOUND => ['datalong']
        );

        return self::getOwnerAction($eventIds, $lookup);
    }

    // lookup: [SmartActionId => [paramIdx, ...], ...]
    private static function getOwnerAction(array $eventIds, array $lookup) : array
    {
        // for now only datalong is checked
        $eventScripts = DB::World()->selectAssoc(
           'SELECT `command`, `datalong` FROM event_scripts    WHERE `id` IN %in UNION
            SELECT `command`, `datalong` FROM waypoint_scripts WHERE `id` IN %in',
            $eventIds, $eventIds
        );

        $results = [];
        foreach ($eventScripts as $s)
            if (in_array($s['command'], array_keys($lookup)))
                foreach ($lookup[$s['command']] as $p)
                    $results[] = $s[$p];

        return $results;
    }


    /******************************/
    /* Structured Lisview Display */
    /******************************/

    private function &iterate() : \Generator
    {
        reset($this->rawData);

        foreach ($this->rawData as $k => $__)
        {
            $this->itr = &$this->rawData[$k];

            yield $this->itr;
        }
    }

    public function prepare() : bool
    {
        if (!$this->rawData)
            return false;

        if ($this->result)
            return true;

        $bcts = [];
        foreach (array_filter($this->rawData, fn($x) => $x['command']->cmd == EventScriptCommand::TALK) as ['command' => $command])
            $bcts[] = $command->param[0];

        $this->initQuotes($bcts);

        foreach ($this->iterate() as $__)
        {
            $rowIdx = Util::createHash(8);

            [$cmdBody, $cmdFooter] = $this->itr['command']->process();

            $cmdBody = str_replace('#rowIdx#', $rowIdx, $cmdBody);

            $this->result[$this->itr['id']][] = array(
                DateTime::formatTimeElapsed($this->itr['delay'] * 1000, 5),
                $cmdBody.($cmdFooter ? '[div float=right margin=0px clear=both width=100% align=right][i][small class=q0]'.$cmdFooter.'[/small][/i][/div]' : ''),
            );
        }

        $th = array(
            ['Delay' ,  '120px'],
            ['Command', 'auto']
        );

        $tblId = Util::createHash(12);

        $this->css .= "\n#tbl-".$tblId." { grid-template-columns: ".implode(' ', array_column($th, 1))."; }";

        $tbl  = '[table id=tbl-'.$tblId.' class=grid]';
        $tbl .= '[tr]' . array_reduce(array_column($th, 0), fn($out, $n) => $out .= '[td header]'.$n.'[/td]', '') . '[/tr]';
        $tbl .= '%s[/table]';

        foreach ($this->result as $eId => $rows)
            $this->tabs[$eId] = sprintf($tbl, array_reduce($rows, fn($c, $x) => $c .= '[tr][td]'.implode('[/td][td]', $x).'[/td][/tr]', ''));

        return true;
    }

    public function getMarkup() : ?Markup
    {
        if (!$this->rawData)
            return null;

        $wrapper = '%s';
        $return  = '[style]'.strtr($this->css, "\n", ' ').'[/style][pad][h3][toggler id=evt]EventScript'.($this->title ?? ' [small class="q0"]EventId: '.key($this->tabs).'[/small]').'[/toggler][/h3][div id=evt clear=left]%s[/div]';
        $tabs    = '';
        if (count($this->tabs) > 1)
        {
            $wrapper = '[tabs name=evt]%s[/tabs]';
            foreach ($this->tabs as $guid => $data)
                $tabs .= '[tab name="EventId #'.$guid.'"]'.$data.'[/tab]';
        }

        return new Markup(sprintf($return, sprintf($wrapper, $tabs ?: current($this->tabs))), ['allow' => Markup::CLASS_ADMIN], 'smartai-generic');
    }

    public function addJsGlobals(array $jsg) : void
    {
        Util::mergeJsGlobals($this->jsGlobals, $jsg);
    }

    public function getJSGlobals() : array
    {
        return $this->jsGlobals;
    }

    public function getTabs() : array
    {
        return $this->tabs;
    }

    public function addTab(int $guid, string $tt) : void
    {
        $this->tabs[$guid] = $tt;
    }

    public function getCommand(int $id = -1) : ?EventScriptCommand
    {
        if ($id < 0)
            return $this->itr['command'];

        return $this->rawData[$id]['command'] ?? null;
    }

    // public function getEntry() : int
    // {
    //     return $this->baseEntry ?: $this->entry;
    // }

    private function initQuotes(array $broadcastTextIds) : void
    {
        if ($this->quotes)
            return;

        $quotes = DB::World()->selectAssoc(
           'SELECT    bct.`ID` AS ARRAY_KEY, 2 AS "talkType", bct.`LanguageID` AS "lang",
                      %if', Lang::getLocale()->value,
                     'IFNULL(NULLIF(bctl.`Text`, ""), IFNULL(bctl.`Text1`, "")) AS text_loc%i,', Lang::getLocale()->value,
                     '%end
                      IFNULL(NULLIF(bct.`Text`, ""),  IFNULL(bct.`Text1`, ""))  AS "text_loc0"
            FROM      broadcast_text bct
            %if', Lang::getLocale()->value,
           'LEFT JOIN broadcast_text_locale bctl ON bct.`ID` = bctl.`ID` AND bctl.`locale` = %s', Lang::getLocale()->json(),
           '%end
            WHERE     bct.`ID` IN %in',
            $broadcastTextIds
        ) ?: [];

        foreach ($quotes as $id => $q)
            $this->quotes[$id] = Game::formatCreatureQuote($q, Lang::FMT_MARKUP);
    }

    public function getQuote(int $bctId, ?string &$npcSrc) : array
    {
        if (isset($this->quotes[$bctId]))
        {
            $npcSrc = $this->quotes[$bctId]['src'];
            return $this->quotes[$bctId];
        }

        return [];
    }
}

?>
