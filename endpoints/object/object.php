<?php

namespace Aowow;

if (!defined('AOWOW_REVISION'))
    die('illegal access');


class ObjectBaseResponse extends TemplateResponse implements ICache
{
    use TrDetailPage, TrCache;

    protected  int    $cacheType  = CACHE_TYPE_DETAIL_PAGE;

    protected  string $template   = 'object';
    protected  string $pageName   = 'object';
    protected ?int    $activeTab  = parent::TAB_DATABASE;
    protected  array  $breadcrumb = [0, 5];

    public  int   $type    = Type::OBJECT;
    public  int   $typeId  = 0;
    public ?Book  $book    = null;
    public ?array $relBoss = null;

    private array $difficulties = [];
    private int   $mapType      = 0;

    private  GameObjectList $subject;
    private ?string         $metaReqSkill = null;

    public function __construct(string $id)
    {
        parent::__construct($id);

        $this->typeId     = intVal($id);
        $this->contribute = Type::getClassAttrib($this->type, 'contribute') ?? CONTRIBUTE_NONE;
    }

    protected function generate() : void
    {
        $this->subject = new GameObjectList(array(['id', $this->typeId]));
        if ($this->subject->error)
            $this->generateNotFound(Lang::game('object'), Lang::gameobject('notFound'));

        $this->h1 = UIText::unescapeUISequences($this->subject->getField('name', true), Lang::FMT_HTML);

        $this->gPageInfo += array(
            'type'   => $this->type,
            'typeId' => $this->typeId,
            'name'   => UIText::unescapeUISequences($this->subject->getField('name', true), Lang::FMT_RAW)
        );

        $_typeCat = $this->subject->getField('typeCat');


        /*************/
        /* Menu Path */
        /*************/

        $this->breadcrumb[] = $_typeCat;


        /**************/
        /* Page Title */
        /**************/

        array_unshift($this->title, UIText::unescapeUISequences($this->subject->getField('name', true), Lang::FMT_RAW), Util::ucFirst(Lang::game('object')));


        /**********************/
        /* Determine Map Type */
        /**********************/

        $spawnData = DB::Aowow()->selectAssoc('SELECT `guid` AS "0", `ScriptName` AS "1", `StringId` AS "2", `areaId` AS "3" FROM ::objects_spawns WHERE `typeId` = %i ORDER BY `guid` ASC', $this->typeId);

        if ($objectdifficulty = DB::Aowow()->selectAssoc(        // has difficulty versions of itself
           'SELECT `normal10` AS "0", `normal25` AS "1",
                   `heroic10` AS "2", `heroic25` AS "3",
                   `mapType`  AS ARRAY_KEY
            FROM   ::objectdifficulty
            WHERE  `normal10` = %i OR `normal25` = %i OR
                   `heroic10` = %i OR `heroic25` = %i',
            $this->typeId, $this->typeId, $this->typeId, $this->typeId
        ))
        {
            $this->mapType      = key($objectdifficulty);
            $this->difficulties = array_pop($objectdifficulty);
        }
        else if (count($areaId = array_unique(array_column($spawnData, 3))) == 1)
        {
            $this->mapType = match ((int)DB::Aowow()->selectCell('SELECT `type` FROM ::zones WHERE `id` = %i', ...$areaId))
            {
                // MAP_TYPE_DUNGEON,
                MAP_TYPE_DUNGEON_HC    => 1,
                // MAP_TYPE_RAID,
                MAP_TYPE_MMODE_RAID,
                MAP_TYPE_MMODE_RAID_HC => 2,
                default                => 0
            };
        }


        /***********/
        /* Infobox */
        /***********/

        $infobox = Lang::getInfoBoxForFlags($this->subject->getField('cuFlags'));

        // Event (ignore events, where the object only gets removed)
        if ($_ = DB::World()->selectCol('SELECT DISTINCT ge.`eventEntry` FROM game_event ge, game_event_gameobject geg, gameobject g WHERE ge.`eventEntry` = geg.`eventEntry` AND g.`guid` = geg.`guid` AND g.`id` = %i', $this->typeId))
        {
            $this->extendGlobalIds(Type::WORLDEVENT, ...$_);
            $ev = [];
            foreach ($_ as $i => $e)
                $ev[] = ($i % 2 ? '[br]' : ' ') . '[event='.$e.']';

            $infobox[] = Lang::game('eventShort', [implode(',', $ev)]);
        }

        // Faction
        if ($_ = DB::Aowow()->selectCell('SELECT `factionId` FROM ::factiontemplate WHERE `id` = %i', $this->subject->getField('faction')))
        {
            $this->extendGlobalIds(Type::FACTION, $_);
            $infobox[] = Util::ucFirst(Lang::game('faction')).Lang::main('colon').'[faction='.$_.']';
        }

        // Reaction
        $color = fn (int $r) : string => match($r)
        {
             1      => 'q2',                                // q2  green
            -1      => 'q10',                               // q10 red
            default => 'q'                                  // q   yellow
        };
        $infobox[] = Lang::npc('react', ['[color='.$color($this->subject->getField('A')).']A[/color] [color='.$color($this->subject->getField('H')).']H[/color]']);

        // reqSkill +  difficulty
        switch ($_typeCat)
        {
            case -3:                                        // Herbalism
                $this->metaReqSkill =
                $infobox[] = Lang::game('requires', [Lang::main('parensFmt', [Lang::spell('lockType', 2), $this->subject->getField('reqSkill')])]);
                $infobox[] = Lang::formatSkillBreakpoints(Game::getBreakpointsForSkill(SKILL_HERBALISM, $this->subject->getField('reqSkill')));
                break;
            case -4:                                        // Mining
                $this->metaReqSkill =
                $infobox[] = Lang::game('requires', [Lang::main('parensFmt', [Lang::spell('lockType', 3), $this->subject->getField('reqSkill')])]);
                $infobox[] = Lang::formatSkillBreakpoints(Game::getBreakpointsForSkill(SKILL_MINING, $this->subject->getField('reqSkill')));
                break;
            case -5:                                        // Lockpicking
                $this->metaReqSkill =
                $infobox[] = Lang::game('requires', [Lang::main('parensFmt', [Lang::spell('lockType', 1), $this->subject->getField('reqSkill')])]);
                $infobox[] = Lang::formatSkillBreakpoints(Game::getBreakpointsForSkill(SKILL_LOCKPICKING, $this->subject->getField('reqSkill')));
                break;
        }

        // requires key .. maybe
        $ids = [];
        if (($lockId = $this->subject->getField('lockId')) && ($locks = Lang::getLocks($lockId, $ids, $_, true, Lang::FMT_MARKUP)))
        {
            foreach ($ids as $type => $typeIds)
                $this->extendGlobalIds($type, ...$typeIds);

            $l = [];
            foreach ($locks as [$type, $property, $str, $reqSkill])
            {
                switch($type)
                {
                    case LOCK_TYPE_ITEM:
                        $l[] = Lang::gameobject('key').Lang::main('colon').$str;
                        break;
                    case LOCK_TYPE_SKILL:                   // don't display lockpicking twice
                        if ($_typeCat != -5 || $property != 1)
                            $l[] = Lang::item($reqSkill ? 'reqSkillValue' : 'reqSkill', [$str, $reqSkill]);
                        break;
                    default:
                        $l[] = Lang::item('reqSkill', [$str]);
                }
            }

            if ($l)
                $infobox[] = implode('[br]', $l);
        }

        // linked trap
        if ($_ = $this->subject->getField('linkedTrap'))
        {
            $this->extendGlobalIds(Type::OBJECT, $_);
            $infobox[] = Lang::gameobject('trap').Lang::main('colon').'[object='.$_.']';
        }

        // trap for X (note: moved to lv-tabs)

        // SpellFocus
        if ($_ = $this->subject->getField('spellFocusId'))
        {
            if ($sfo = DB::Aowow()->selectRow('SELECT * FROM ::spellfocusobject WHERE `id` = %i', $_))
            {
                $n = Util::localizedString($sfo, 'name');
                if (!is_null(GameObjectListFilter::getCriteriaIndex(50, $_)))
                    $n = '[url=?objects&filter=cr=50;crs='.$_.';crv=0]'.$n.'[/url]';

                $infobox[] = '[tooltip name=focus]'.Lang::gameobject('focusDesc').'[/tooltip][span class=tip tooltip=focus]'.Lang::gameobject('focus').Lang::main('colon').$n.'[/span]';
            }
        }

        // lootinfo: [min, max, restock]
        if (([$min, $max, $restock] = $this->subject->getField('lootStack')) && $min)
        {
            $buff = Lang::spell('spellModOp', SPELLMOD_CHARGES).Lang::main('colon').Util::createNumRange($min, $max);

            // ore veins don't have charges in 335a, but the functionality is still there
            $infobox[] = $restock > 1 ? '[tooltip name=restock]'.Lang::gameobject('restock', [DateTime::formatTimeElapsed($restock * 1000)]).'[/tooltip][span class=tip tooltip=restock]'.$buff.'[/span]' : $buff;
        }

        // meeting stone (only on type: OBJECT_MEETINGSTONE)
        if ([$minLevel, $maxLevel, $zone] = $this->subject->getField('mStone'))
        {
            $this->extendGlobalIds(Type::ZONE, $zone);
            $m = Lang::game('meetingStone').'[zone='.$zone.']';
            $l = Util::createNumRange($minLevel, min($maxLevel, MAX_LEVEL));

            $infobox[] = $l ? '[tooltip name=meetingstone]'.Lang::game('reqLevel', [$l]).'[/tooltip][span class=tip tooltip=meetingstone]'.$m.'[/span]' : $m;
        }

        // capture area (only on type: OBJECT_CAPTURE_POINT)
        if ([$minPlayer, $maxPlayer, $minTime, $maxTime, $radius] = $this->subject->getField('capture'))
        {
            $buff = Lang::gameobject('capturePoint');

            if ($minTime > 1 || $minPlayer || $radius)
                $buff .= Lang::main('colon').'[ul]';

            if ($minTime > 1)                               // sign shenannigans reverse the display order
                $buff .= '[li]'.Lang::game('duration').Lang::main('colon').Util::createNumRange(-$maxTime, -$minTime, callback: fn($x) => DateTime::formatTimeElapsed(-$x * 1000)).'[/li]';

            if ($minPlayer)
                $buff .= '[li]'.Lang::main('players').Lang::main('colon').Util::createNumRange($minPlayer, $maxPlayer).'[/li]';

            if ($radius)
                $buff .= '[li]'.Lang::spell('range', [$radius]).'[/li]';

            if ($minTime > 1 || $minPlayer || $radius)
                $buff .= '[/ul]';

            $infobox[] = $buff;
        }

        // id
        $infobox[] = Lang::gameobject('id') . $this->typeId;

        // original name
        if (Lang::getLocale() != Locale::EN)
            $infobox[] = Util::ucFirst(Lang::lang(Locale::EN->value) . Lang::main('colon')) . '[copy button=false]'.$this->subject->getField('name_loc0').'[/copy][/li]';

        // used in mode
        foreach ($this->difficulties as $n => $id)
            if ($id == $this->typeId)
                $infobox[] = Lang::game('mode').Lang::game('modes', $this->mapType, $n);

        if (User::isInGroup(U_GROUP_EMPLOYEE))
        {
            // AI
            $scripts = null;
            if ($_ = $this->subject->getField('ScriptOrAI'))
                $scripts = ($_ == 'SmartGameObjectAI' ? 'AI' :  'Script').Lang::main('colon').$_;

            if ($moreAI = array_filter(array_column($spawnData, 1, 0)))
            {
                $scripts ??= 'Script'.Lang::main('colon').'…';
                $scripts   = '[toggler=hidden id=scriptName]'.$scripts.'[/toggler][div=hidden id=scriptName][ul]';
                foreach ($moreAI as $guid => $script)
                    $scripts .= sprintf('[li]GUID: %d - %s[/li]', $guid, $script);

                $scripts .= '[/ul][/div]';
            }

            if ($scripts)
                $infobox[] = $scripts;

            // StringId
            $stringIDs = null;
            if ($_ = $this->subject->getField('StringId'))
                $stringIDs = 'StringID'.Lang::main('colon').$_;

            if ($moreStrings = array_filter(array_column($spawnData, 2, 0)))
            {
                $stringIDs ??= 'StringID'.Lang::main('colon').'…';
                $stringIDs   = '[toggler=hidden id=stringId]'.$stringIDs.'[/toggler][div=hidden id=stringId][ul]';
                foreach ($moreStrings as $guid => $stringId)
                    $stringIDs .= sprintf('[li]GUID: %d - %s[/li]', $guid, $stringId);

                $stringIDs .= '[/ul][/div]';
            }

            if ($stringIDs)
                $infobox[] = $stringIDs;
        }

        if ($infobox)
            $this->infobox = new InfoboxMarkup($infobox, ['allow' => Markup::CLASS_STAFF, 'dbpage' => true], 'infobox-contents0');


        /****************/
        /* Main Content */
        /****************/

        // pageText / book
        if ($this->book = Game::getBook($this->subject->getField('pageTextId')))
            $this->addScript(
                [SC_JS_FILE,  'js/Book.js'],
                [SC_CSS_FILE, 'css/Book.css']
            );

        // get spawns and path
        if ($spawns = $this->subject->getSpawns(SPAWNINFO_FULL, false, false, true, false))
        {
            $this->addDataLoader('zones');
            $this->map = array(
                ['parent' => 'mapper-generic'],             // Mapper
                $spawns,                                    // mapperData
                null,                                       // ShowOnMap
                [Lang::gameobject('foundIn')]               // foundIn
            );
            foreach ($spawns as $areaId => $_)
                $this->map[3][$areaId] = ZoneList::getName($areaId);
        }


        // todo (low): consider pooled spawns


        if ($ll = DB::Aowow()->selectRow('SELECT * FROM ::loot_link WHERE `objectId` = %i ORDER BY `priority` DESC LIMIT 1', $this->typeId))
        {
            // group encounter
            if ($ll['encounterId'])
                $this->relBoss = [$ll['npcId'], Lang::profiler('encounterNames', $ll['encounterId'])];
            // difficulty dummy
            else if ($c = DB::Aowow()->selectRow('SELECT `id`, `name_loc0`, `name_loc2`, `name_loc3`, `name_loc4`, `name_loc6`, `name_loc8` FROM ::creature WHERE `difficultyEntry1` = %i OR `difficultyEntry2` = %i OR `difficultyEntry3` = %i', $ll['npcId'], $ll['npcId'], $ll['npcId']))
                $this->relBoss = [$c['id'], Util::localizedString($c, 'name')];
            // base creature
            else if ($c = DB::Aowow()->selectRow('SELECT `id`, `name_loc0`, `name_loc2`, `name_loc3`, `name_loc4`, `name_loc6`, `name_loc8` FROM ::creature WHERE `id` = %i', $ll['npcId']))
                $this->relBoss = [$c['id'], Util::localizedString($c, 'name')];
        }

        // Smart AI
        $sai = null;
        if ($this->subject->getField('ScriptOrAI') == 'SmartGameObjectAI')
        {
            $sai = new SmartAI(SmartAI::SRC_TYPE_OBJECT, $this->typeId);
            if (!$sai->prepare())                           // no smartAI found .. check per guid
            {
                // at least one of many
                $guids = DB::World()->selectCol('SELECT `guid` FROM gameobject WHERE `id` = %i', $this->typeId);
                while ($_ = array_pop($guids))
                {
                    $sai = new SmartAI(SmartAI::SRC_TYPE_OBJECT, -$_, ['title' => ' [small class="q0"](for GUID: '.$_.')[/small]']);
                    if ($sai->prepare())
                        break;
                }
            }

            if ($sai->prepare())
            {
                $this->extendGlobalData($sai->getJSGlobals());
                $this->smartAI = $sai->getMarkup();
            }
            else
                Log::info('Gameobject has `AIName`: SmartGameObjectAI set in template but no SmartAI defined.');
        }

        // Event Scripts (MO Transports also use the event_scripts table)
        $evtIds = $this->subject->waypointEvents;
        if ($_ = $this->subject->getField('events'))
            array_push($evtIds, ...$_);

        if ($evtIds)
        {
            // so, there is a very good chance a spell that triggers an event is tied to a spell focus. use that to determine map/area
            $miscData = [];
            // if ($this->sfObjectId && ($sfoSpawns = DB::Aowow()->selectAssoc('SELECT `areaId`, `floor`, `mapId` FROM ::objects_spawns WHERE `typeId` = %i GROUP BY `areaId`, `floor`', $this->sfObjectId)))
            //     if (count($sfoSpawns) == 1)                 // only if the zone was unique
            //         $miscData = current($sfoSpawns);

            $evt = new EventScript(EventScriptType::EVENT, $evtIds, $miscData);
            if ($evt->prepare())
            {
                $this->extendGlobalData($evt->getJSGlobals());
                $this->eventScript = $evt->getMarkup();
            }
        }

        $this->redButtons  = array(
            BUTTON_WOWHEAD => true,
            BUTTON_LINKS   => ['type' => $this->type, 'typeId' => $this->typeId],
            BUTTON_VIEW3D  => /* ['displayId' => $this->subject->getField('displayId'), 'type' => Type::OBJECT, 'typeId' => $this->typeId] */ false // disabled due to missing models+textures
        );


        /**************/
        /* Extra Tabs */
        /**************/

        $this->lvTabs = new Tabs(['parent' => "\$\$WH.ge('tabs-generic')"], 'tabsRelated', true);

        // tab: summoned by
        $conditions = array(
            DB::OR,
            [DB::AND, ['effect1Id', SpellList::EFFECTS_MODEL_OBJECT], ['effect1MiscValue', $this->typeId]],
            [DB::AND, ['effect2Id', SpellList::EFFECTS_MODEL_OBJECT], ['effect2MiscValue', $this->typeId]],
            [DB::AND, ['effect3Id', SpellList::EFFECTS_MODEL_OBJECT], ['effect3MiscValue', $this->typeId]]
        );

        $summons = new SpellList($conditions);
        if (!$summons->error)
        {
            $this->extendGlobalData($summons->getJSGlobals(GLOBALINFO_SELF | GLOBALINFO_RELATED));

            $this->lvTabs->addListviewTab(new Listview(array(
                'data' => $summons->getListviewData(),
                'id'   => 'summoned-by',
                'name' => '$LANG.tab_summonedby'
            ), SpellList::$brickFile));
        }

        // tab: related spells
        if ($_ = $this->subject->getField('spells'))
        {
            $relSpells = new SpellList(array(['id', $_]));
            if (!$relSpells->error)
            {
                $this->extendGlobalData($relSpells->getJSGlobals(GLOBALINFO_SELF | GLOBALINFO_RELATED));
                $data = $relSpells->getListviewData();

                foreach ($data as $relId => $d)
                    $data[$relId]['trigger'] = array_search($relId, $_);

                $this->lvTabs->addListviewTab(new Listview(array(
                    'data'       => $data,
                    'id'         => 'spells',
                    'name'       => '$LANG.tab_spells',
                    'hiddenCols' => ['skill'],
                    'extraCols'  => ["\$Listview.funcBox.createSimpleCol('trigger', 'Condition', '10%', 'trigger')"]
                ), SpellList::$brickFile));
            }
        }

        // tab: criteria of
        $acvs = new AchievementList(array(['ac.type', [ACHIEVEMENT_CRITERIA_TYPE_USE_GAMEOBJECT, ACHIEVEMENT_CRITERIA_TYPE_FISH_IN_GAMEOBJECT]], ['ac.value1', $this->typeId]));
        if (!$acvs->error)
        {
            $this->extendGlobalData($acvs->getJSGlobals(GLOBALINFO_SELF | GLOBALINFO_RELATED));

            $this->lvTabs->addListviewTab(new Listview(array(
                'data' => $acvs->getListviewData(),
                'id'   => 'criteria-of',
                'name' => '$LANG.tab_criteriaof'
            ), AchievementList::$brickFile));
        }

        // tab: starts quest
        // tab: ends quest
        $startEnd = new QuestList(array(['qse.type', Type::OBJECT], ['qse.typeId', $this->typeId]));
        if (!$startEnd->error)
        {
            $this->extendGlobalData($startEnd->getJSGlobals());
            $lvData = $startEnd->getListviewData();
            $start  = $end = [];

            foreach ($startEnd->iterate() as $id => $__)
            {
                if ($startEnd->getField('method') & 0x1)
                    $start[] = $lvData[$id];
                if ($startEnd->getField('method') & 0x2)
                    $end[]   = $lvData[$id];
            }

            if ($start)
                $this->lvTabs->addListviewTab(new Listview(array(
                    'data' => $start,
                    'name' => '$LANG.tab_starts',
                    'id'   => 'starts'
                ), QuestList::$brickFile));

            if ($end)
                $this->lvTabs->addListviewTab(new Listview(array(
                    'data' => $end,
                    'name' => '$LANG.tab_ends',
                    'id'   => 'ends'
                ), QuestList::$brickFile));
        }

        // tab: objective of quest (a gameobject objective is stored negated)
        $objectiveOf = new QuestList(array(
            DB::OR,
            [DB::AND, ['reqNpcOrGo1', -$this->typeId], ['reqNpcOrGoCount1', 0, '>']],
            [DB::AND, ['reqNpcOrGo2', -$this->typeId], ['reqNpcOrGoCount2', 0, '>']],
            [DB::AND, ['reqNpcOrGo3', -$this->typeId], ['reqNpcOrGoCount3', 0, '>']],
            [DB::AND, ['reqNpcOrGo4', -$this->typeId], ['reqNpcOrGoCount4', 0, '>']]
        ));
        if (!$objectiveOf->error)
        {
            $this->extendGlobalData($objectiveOf->getJSGlobals());

            $this->lvTabs->addListviewTab(new Listview(array(
                'data' => $objectiveOf->getListviewData(),
                'name' => '$LANG.tab_objectiveof',
                'id'   => 'objective-of'
            ), QuestList::$brickFile));
        }

        // tab: related quests
        if ($_ = $this->subject->getField('reqQuest'))
        {
            $relQuest = new QuestList(array(['id', $_]));
            if (!$relQuest->error)
            {
                $this->extendGlobalData($relQuest->getJSGlobals());

                $this->lvTabs->addListviewTab(new Listview(array(
                    'data' => $relQuest->getListviewData(),
                    'name' => '$LANG.tab_quests',
                    'id'   => 'quests'
                ), QuestList::$brickFile));
            }
        }

        // tab: contains
        if ($_ = $this->subject->getField('lootId'))
        {
            // check if loot_link entry exists (only difficulty: 1)
            if ($npcId = DB::Aowow()->selectCell('SELECT `npcId` FROM ::loot_link WHERE `objectId` = %i AND `difficulty` = 1', $this->typeId))
            {
                // get id set of npc
                $lootEntries = DB::Aowow()->selectCol(
                   'SELECT    ll.`difficulty` AS ARRAY_KEY, o.`lootId`
                    FROM      ::creature c
                    LEFT JOIN ::loot_link ll ON ll.`npcId` IN (c.`id`, c.`difficultyEntry1`, c.`difficultyEntry2`, c.`difficultyEntry3`)
                    LEFT JOIN ::objects o    ON o.`id` = ll.`objectId`
                    WHERE     c.`id` = %i
                    ORDER BY  ll.`difficulty` ASC',
                    $npcId
                );

                if ($this->mapType == 2 || count($lootEntries) > 2) // always raid
                    $lootEntries = array_combine(array_map(fn($x) => 1 << (2 + $x), array_keys($lootEntries)), array_values($lootEntries));
                else if ($this->mapType == 1 || count($lootEntries) == 2) // dungeon or raid, assume dungeon
                    $lootEntries = array_combine(array_map(fn($x) => 1 << (2 - $x), array_keys($lootEntries)), array_values($lootEntries));
            }
            else
                $lootEntries = [4 => $_];

            $goLoot = new LootByContainer(Loot::GAMEOBJECT, ...$lootEntries);
            if ($goLoot->formatListview($lootEntries))
            {
                $extraCols  = $goLoot->extraCols;
                array_push($extraCols, '$Listview.extraCols.count', '$Listview.extraCols.percent');
                if (count($lootEntries) > 1)
                    $extraCols[] = '$Listview.extraCols.mode';

                $hiddenCols = ['source', 'side', 'slot', 'reqlevel', 'count'];

                $this->extendGlobalData($goLoot->jsGlobals);
                $lootResult = $goLoot->getResult();

                foreach ($hiddenCols as $k => $str)
                {
                    if ($k == 1 && array_filter(array_column($lootResult, $str), fn ($x) => $x != SIDE_BOTH))
                        unset($hiddenCols[$k]);
                    else if ($k != 1 && !array_filter(array_column($lootResult, $str)))
                        unset($hiddenCols[$k]);
                }

                $this->lvTabs->addListviewTab(new Listview(array(
                    'data'            => $lootResult,
                    'id'              => 'contains',
                    'name'            => '$LANG.tab_contains',
                    'sort'            => ['-percent', 'name'],
                    'extraCols'       => array_unique($extraCols),
                    'hiddenCols'      => $hiddenCols ?: null,
                    '_totalCount'     => 10000,
                    'computeDataFunc' => '$Listview.funcBox.initLootTable',
                    'onAfterCreate'   => '$Listview.funcBox.addModeIndicator',
                ), ItemList::$brickFile));
            }
        }

        // tab: Spell Focus for
        if ($sfId = $this->subject->getField('spellFocusId'))
        {
            $focusSpells = new SpellList(array(Listview::DEFAULT_SIZE, ['spellFocusObject', $sfId]), ['calcTotal' => true]);
            if (!$focusSpells->error)
            {
                $tabData = array(
                    'data' => $focusSpells->getListviewData(),
                    'name' => Lang::gameobject('focus'),
                    'id'   => 'focus-for'
                );

                $this->extendGlobalData($focusSpells->getJSGlobals(GLOBALINFO_SELF | GLOBALINFO_RELATED));

                // create note if search limit was exceeded
                if ($focusSpells->getMatches() > Listview::DEFAULT_SIZE)
                {
                    $tabData['note'] = sprintf(Util::$tryNarrowingString, 'LANG.lvnote_spellsfound', $focusSpells->getMatches(), Listview::DEFAULT_SIZE);
                    $tabData['_truncated'] = 1;
                }

                $this->lvTabs->addListviewTab(new Listview($tabData, SpellList::$brickFile));
            }
        }

        // tab: trap for X
        $trigger = new GameObjectList(array(['linkedTrap', $this->typeId]));
        if (!$trigger->error)
        {
            $this->extendGlobalData($trigger->getJSGlobals());

            $this->addDataLoader('zones');
            $this->lvTabs->addListviewTab(new Listview(array(
                'data' => $trigger->getListviewData(),
                'name' => Lang::gameobject('triggeredBy'),
                'id'   => 'triggerd-by',
                'note' => sprintf(Util::$filterResultString, '?objects=6')
            ), GameObjectList::$brickFile));
        }

        // tab: see also
        if ($this->difficulties)
        {
            $conditions = array(
                DB::AND,
                ['id', $this->difficulties],
                ['id', $this->typeId, '!']
            );

            $saObjects = new GameObjectList($conditions);
            if (!$saObjects->error)
            {
                $data = $saObjects->getListviewData();
                if ($this->difficulties)
                {
                    $saE = ['$Listview.extraCols.mode'];

                    foreach ($data as $id => &$d)
                    {
                        if (($modeBit = array_search($id, $this->difficulties)) !== false)
                        {
                            if ($this->mapType)
                                $d['modes'] = ['mode' => 1 << ($modeBit + 3)];
                            else
                                $d['modes'] = ['mode' => 2 - $modeBit];
                        }
                        else
                            $d['modes'] = ['mode' => 0];
                    }
                }

                $tabData = array(
                    'data'        => $data,
                    'id'          => 'see-also',
                    'name'        => '$LANG.tab_seealso',
                    'visibleCols' => ['level'],
                );

                if (isset($saE))
                    $tabData['extraCols'] = $saE;

                $this->lvTabs->addListviewTab(new Listview($tabData, GameObjectList::$brickFile));
            }
        }

        // tab: Same model as
        $sameModel = new GameObjectList(array(['displayId', $this->subject->getField('displayId')], ['id', $this->typeId, '!']));
        if (!$sameModel->error)
        {
            $this->extendGlobalData($sameModel->getJSGlobals());

            $this->addDataLoader('zones');
            $this->lvTabs->addListviewTab(new Listview(array(
                'data' => $sameModel->getListviewData(),
                'name' => '$LANG.tab_samemodelas',
                'id'   => 'same-model-as'
            ), GameObjectList::$brickFile));
        }

        // tab: npc-passengers
        [$tMap, , , , ] = $this->subject->getField('transport');
        if ($_typeCat == OBJECT_MO_TRANSPORT && $tMap && $_ = DB::Aowow()->selectCol('SELECT DISTINCT `typeId` FROM ::creature_spawns WHERE `mapId` = %i', $tMap))
        {
            if (!($passengers = new CreatureList(array(['id', $_])))->error)
            {
                $this->extendGlobalData($passengers->getJSGlobals());

                $this->addDataLoader('zones');
                $this->lvTabs->addListviewTab(new Listview(array(
                    'data' => $passengers->getListviewData(),
                    'name' => Lang::gameobject('passengers'),
                    'id'   => 'npc-passengers'
                ), CreatureList::$brickFile));
            }
        }

        // tab: object-passengers
        if ($_typeCat == OBJECT_MO_TRANSPORT && $tMap && $_ = DB::Aowow()->selectCol('SELECT DISTINCT `typeId` FROM ::objects_spawns WHERE `mapId` = %i', $tMap))
        {
            if (!($passengers = new GameObjectList(array(['id', $_])))->error)
            {
                $this->extendGlobalData($passengers->getJSGlobals());

                $this->addDataLoader('zones');
                $this->lvTabs->addListviewTab(new Listview(array(
                    'data' => $passengers->getListviewData(),
                    'name' => Lang::gameobject('passengers'),
                    'id'   => 'object-passengers'
                ), GameObjectList::$brickFile));
            }
        }

        // tab: condition-for
        $cnd = new Conditions();
        $cnd->getByCondition(Type::OBJECT, $this->typeId)->prepare();
        if ($tab = $cnd->toListviewTab('condition-for', '$LANG.tab_condition_for'))
        {
            $this->extendGlobalData($cnd->getJSGlobals());
            $this->lvTabs->addDataTab(...$tab);
        }

        parent::generate();
    }

    protected function generateMetadata(bool $useArticle = true) : void
    {
        $title = UIText::unescapeUISequences($this->subject->getField('name', true), Lang::FMT_RAW);

        $this->metaTags[] = ['property' => 'og:title', 'content' => $title];
        $this->metaTags[] = ['property' => 'og:type',  'content' => 'article'];

        $keywords = [$title, Util::ucFirst(Lang::game('object'))];

        $desc = '';
        if ($zSpawns = $this->subject->getSpawns(SPAWNINFO_ZONES))
        {
            if ($names = DB::Aowow()->selectAssoc('SELECT `id` AS ARRAY_KEY, `name_loc0`, `name_loc2`, `name_loc3`, `name_loc4`, `name_loc6`, `name_loc8` FROM ::zones WHERE `id` IN %in', ($main = array_splice($zSpawns, 0, 3))))
            {
                $zones = [];
                foreach ($main as $m)                       // keep sort from zSpawns
                    if (isset($names[$m]))
                        $zones[] = Util::localizedString($names[$m], 'name', true);

                if ($zSpawns)
                    $zones[] = Lang::meta('foundInExt', [count($zSpawns)]);

                $desc = Lang::meta('objFoundIn', [$title, Lang::concat($zones)]);
            }
        }

        if (!$desc)
        {
            $desc  = Lang::meta('description', 'genPage', $keywords);
            $desc .= ' '.Lang::gameobject('unkPosition');
        }

        if ($this->metaReqSkill)
            $desc .= ' '.$this->metaReqSkill.'.';

        if ($_ = $this->subject->getField('typeCat'))
        {
            if ($_ = Lang::gameobject('cat', $_))
            {
                $keywords[] = $_;
                $desc .= ' '.Lang::meta('inCategory', [$_]);
            }
        }

        array_unshift($this->metaTags, ['name' => 'keywords', 'content' => [...$keywords, ...Lang::meta('tags', 'generic')]]);

        $this->buildBasicMetadata($desc);

        $this->buildLdJson();
    }
}

?>
