<?php

namespace Aowow;

if (!defined('AOWOW_REVISION'))
    die('illegal access');


class GameobjectEntry extends DBTypeEntry implements ISource, ITooltip
{
    public readonly  int       $cuFlags;
    public readonly  LocString $name;
    public readonly  int       $type;
    public readonly  int       $typeCat;
    public readonly  int       $event;
    public readonly  int       $displayId;
    /** @var int $faction - factiontemplate.dbc/id */
    public readonly  int       $faction;
    public readonly  int       $flags;
    public readonly  int       $lootId;
    public readonly  int       $lockId;
    public readonly  int       $reqSkill;
    public readonly  int       $pageTextId;
    public readonly  int       $linkedTrap;
    public readonly  int       $reqQuest;
    public readonly  int       $spellFocusId;
 // public readonly  int       $onUseSpell;
 // public readonly  int       $onSuccessSpell;
 // public readonly  int       $auraSpell;
 // public readonly  int       $triggeredSpell;
    public readonly ?string    $ScriptOrAI;
    public readonly ?string    $StringId;
    /** @var null|int[] $spells length: 4 - [onUse, onSuccess, aura, triggered] */
    public readonly ?array     $spells;
    /** @var null|int[] $meetingStone length: 3 - [minLevel, maxLevel, zoneId] */
    public readonly ?array     $meetingStone;
    /** @var null|int[] $capturePoint length: 3 - [minQty, maxQty, restockMinutes] */
    public readonly ?array     $capturePoint;
    /** @var null|int[] $lootStack length: 5 - [minPlayer, maxPlayer, minTime, maxTime, radius] */
    public readonly ?array     $lootStack;
    /** @var null|int[] $transport length: 5 - [moMapId, pathId, pathNodeMap, pathNodeX, pathNodeY] */
    public readonly ?array     $transport;
    // ::faction
    /** @var int $factionId - faction.dbc/id */
    public readonly ?int       $factionId;
    public readonly ?int       $A;                          // react to alliance: -1: hostile, 0: neutral, 1: friendly
    public readonly ?int       $H;                          // react to horde: -1: hostile, 0: neutral, 1: friendly
    // quest startend
    public readonly  bool      $startsQuests;
 // public readonly  bool      $endsQuests;                 // only defined for filtering

    public static int    $dbType    = Type::OBJECT;
    public static string $brickFile = 'object';
    public static string $dataTable = '::objects';

    public const string QUERY_BASE = 'SELECT o.*, o.`id` AS ARRAY_KEY FROM ::objects o';
    public const array  QUERY_OPTS = array(
        'o'   => [['ft', 'qse']],
        'nml' => ['j' => ['::objects_search nml ON nml.`id` = o.`id` AND nml.`locale` = DB_LOC_I']],
        'ft'  => ['j' => ['::factiontemplate ft ON ft.`id` = o.`faction`', true], 's' => ', ft.`factionId`, IFNULL(ft.`A`, 0) AS "A", IFNULL(ft.`H`, 0) AS "H"'],
        'qse' => ['j' => ['::quests_startend qse ON qse.`type` = 2 AND qse.`typeId` = o.id', true], 's' => ', IF(MIN(qse.`method`) = 1 OR MAX(qse.`method`) = 3, 1, 0) AS "startsQuests", IF(MIN(qse.`method`) = 2 OR MAX(qse.`method`) = 3, 1, 0) AS "endsQuests"', 'g' => 'o.`id`'],
        'qt'  => ['j' => '::quests qt ON qse.`questId` = qt.`id`'],
        's'   => ['j' => '::objects_spawns s ON s.`typeId` = o.`id`']
    );

    public function applyInitData(array $initData, array $opts) : bool
    {
        parent::applyInitData($initData, $opts);

        $this->cuFlags      = $initData['cuFlags'];
        $this->type         = $initData['type'];
        $this->typeCat      = $initData['typeCat'];
        $this->event        = $initData['event'];
        $this->displayId    = $initData['displayId'];
        $this->faction      = $initData['faction'];
        $this->flags        = $initData['flags'];
        $this->lootId       = $initData['lootId'];
        $this->lockId       = $initData['lockId'];
        $this->reqSkill     = $initData['reqSkill'];
        $this->pageTextId   = $initData['pageTextId'];
        $this->linkedTrap   = $initData['linkedTrap'];
        $this->reqQuest     = $initData['reqQuest'];
        $this->spellFocusId = $initData['spellFocusId'];
        $this->ScriptOrAI   = $initData['ScriptOrAI'];
        $this->StringId     = $initData['StringId'];

        $this->factionId = $initData['factionId'];
        $this->A         = $initData['A'];
        $this->H         = $initData['H'];

        $this->startsQuests = $initData['startsQuests'];

        $nameBak = ['name_loc'.Lang::getLocale()->value => Lang::gameobject('unnamed', [$initData['id']])];
        $n = new LocString($initData, 'name');
        $this->name = !$n->isEmpty() ? $n : new LocString($nameBak);

        if (!in_array($initData['type'], [OBJECT_GOOBER, OBJECT_RITUAL, OBJECT_SPELLCASTER, OBJECT_FLAGSTAND, OBJECT_FLAGDROP, OBJECT_AURA_GENERATOR, OBJECT_TRAP]))
            $this->spells = null;
        else
            $this->spells = array(
                'onUse'     => $initData['onUseSpell'],
                'onSuccess' => $initData['onSuccessSpell'],
                'aura'      => $initData['auraSpell'],
                'triggered' => $initData['triggeredSpell']
            );

        // unpack miscInfo
        $meetStone =
        $capture   =
        $lootStack =
        $transport = null;

        if ($data = $initData['miscInfo'] ? explode(' ', $initData['miscInfo']) : null)
            match ($initData['type'])
            {
                OBJECT_CHEST,
                OBJECT_FISHINGHOLE   => $lootStack = array_pad($data, 5, 0),
                OBJECT_CAPTURE_POINT => $capture   = array_pad($data, 3, 0),
                OBJECT_MEETINGSTONE  => $meetStone = array_pad($data, 3, 0),
                OBJECT_MO_TRANSPORT  => $transport = array_pad($data, 5, 0),
                default              => null
            };

        $this->meetingStone = $meetStone;
        $this->capturePoint = $capture;
        $this->lootStack    = $lootStack;
        $this->transport    = $transport;

        return true;
    }

    public function getListviewRow(int $addInfoMask = 0x0, ?array $location = null) : array
    {
        if ($location && count($location) > 3)
            array_splice($location, 3, replacement: -1);

        $data = array(
            'id'       => $this->id,
            'name'     => UIText::unescapeUISequences($this->name, Lang::FMT_RAW),
            'type'     => $this->typeCat,
            'location' => $location
        );

        if (!empty($this->reqSkill))
            $data['skill'] = $this->reqSkill;

        if ($this->startsQuests)
            $data['hasQuests'] = 1;

        return $data;
    }

    public function getJSGlobal(int $addMask = GLOBALINFO_SELF) : array
    {
        return [self::$dbType => [$this->id => array(
            'name' => UIText::unescapeUISequences($this->name, Lang::FMT_RAW)
        )]];
    }

    public function getSourceData() : array
    {
        return array(
            'n'  => $this->name,
            't'  => Type::OBJECT,
            'ti' => $this->id
        );
    }

    public function renderTooltip() : ?string
    {
        $x  = '<table>';

        # Name #

        $x .= '<tr><td><b class="q">'.UIText::unescapeUISequences($this->name, Lang::FMT_HTML).'</b></td></tr>';

        // WH - non-standard
        if ($this->typeCat)
            if ($_ = Lang::gameobject('type', $this->typeCat))
                $x .= '<tr><td>'.$_.'</td></tr>';

        # Locked #

        if ($this->flags & GO_FLAG_LOCKED)
            $x .= '<tr><td>'.Lang::item('locked').'</td></tr>';

        foreach (Lang::getLocks($this->lockId ?? 0) as [$type, , $str, $miscInfo])
        {
            $x .= '<tr><td>'.match($type)
            {
                LOCK_TYPE_ITEM  => Lang::item('lockedByItem',  [$str]),
                LOCK_TYPE_SPELL => Lang::item('lockedBySpell', [$str]),
                LOCK_TYPE_SKILL => Lang::item($miscInfo ? 'reqSkillValue' : 'reqSkill', [$str, $miscInfo])
            }.'</td></tr>';

            if ($type == LOCK_TYPE_SPELL && $miscInfo && !($reagents = new ItemContainer(array(['id', array_keys($miscInfo)])))->error)
            {
                $reqReag = [];
                foreach ($miscInfo as [$itemId, $qty])
                {
                    if ($reagent = $reagents->getEntry($itemId))
                        $_ = '<a href="?item='.$itemId.'">'.$reagent->name.'</a>';
                    else
                        $_ = 'Item #'.$itemId;

                    $reqReag[] = ($qty > 1) ? Lang::main('parensFmt', [$_, $qty]) : $_;
                }

                $x .= '<tr class="q1 whtt-reagents"><td><br />'.Lang::item('reqSkill', [Lang::concat($reqReag, Lang::CONCAT_NONE)]).'</td></tr>';
            }
        }

        # Quest Tracking Info #

        // unsure, if should be displayed
        // QUEST_TOOLTIP_REQUIREMENTS
        // QuestTitle cssClass: 'q'
        // " - ItemName" from gameobject_questitem
        // QUEST_OBJECTS_FOUND_NOPROGRESS
        // QUEST_MONSTERS_KILLED_NOPROGRESS
        // QUEST_ITEMS_NEEDED_NOPROGRESS

        $x .= '</table>';

        # Health Bar #

        // should not display (also the tooltip BG is rendered behind the progress bar, which it shouldn't)
        // if ($this->type == OBJECT_DESTRUCTIBLE_BUILDING)
        //     $x .= '<div><a href="javascript:;" class="progressbar" style="width:auto;"><div class="progressbar-text"></div><div class="progressbar-green" style="width:100%;"> </div></a></div>';

        return $x;
    }

    public static function getSourceMore(int ...$ids) : array
    {
        $data = DB::Aowow()->selectAssoc('SELECT `id` AS ARRAY_KEY, `name_loc0`, `name_loc2`, `name_loc3`, `name_loc4`, `name_loc6`, `name_loc8` FROM %n WHERE `id` IN %in', static::$dataTable, $ids) ?: [];

        foreach ($data as $i => $d)
            $sm[$i] = array(
                'n'  => new LocString($d),
                't'  => Type::OBJECT,
                'ti' => $i
            );

        return $sm ?? [];
    }
}

?>
