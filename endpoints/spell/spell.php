<?php

namespace Aowow;

if (!defined('AOWOW_REVISION'))
    die('illegal access');


class SpellBaseResponse extends TemplateResponse implements ICache
{
    use TrDetailPage, TrCache;

    protected  int    $cacheType   = CACHE_TYPE_DETAIL_PAGE;

    protected  string $template    = 'spell';
    protected  string $pageName    = 'spell';
    protected ?int    $activeTab   = parent::TAB_DATABASE;
    protected  array  $breadcrumb  = [0, 1];

    public  int    $type       = Type::SPELL;
    public  int    $typeId     = 0;
    public  array  $reagents   = [false, null];
    public  string $items      = '';
    public  array  $tools      = [];
    public  array  $effects    = [];
    public  array  $attributes = [];
    public  string $powerCost  = '';
    public  string $castTime   = '';
    public  string $level      = '';
    public  string $rangeName  = '';
    public  string $range      = '';
    public  string $gcd        = '';
    public  string $gcdCat     = '';
    public  string $school     = '';
    public ?string $dispel     = null;
    public ?string $mechanic   = null;
    public ?int    $auraProc   = null;
    public ?int    $maxTargets = null;
    public  string $stances    = '';
    public  string $cooldown   = '';
    public  string $duration   = '';
    public ?array  $casterAura = null;
    public ?array  $targetAura = null;
    public  array  $tooltip    = [];

    private SpellList $subject;
    private ?int      $sfObjectId   = null;
    private  int      $firstRank    = 0;
    private  array    $modelInfo    = [];
    private  array    $difficulties = [];
    private  int      $mapType      = 0;

    public function __construct(string $id)
    {
        parent::__construct($id);

        $this->typeId     = intVal($id);
        $this->contribute = Type::getClassAttrib($this->type, 'contribute') ?? CONTRIBUTE_NONE;
    }

    protected function generate() : void
    {
        $this->subject = new SpellList(array(['id', $this->typeId]));
        if ($this->subject->error)
            $this->generateNotFound(Lang::game('spell'), Lang::spell('notFound'));

        if ($jsg = $this->subject->getJSGlobals(GLOBALINFO_ANY, $extra))
            $this->extendGlobalData($jsg, $extra);

        $this->modelInfo     = $this->subject->getModelInfo($this->typeId);
        if ($spelldifficulty = DB::Aowow()->selectAssoc(         // has difficulty versions of itself
            'SELECT `normal10` AS "0", `normal25` AS "1",
                    `heroic10` AS "2", `heroic25` AS "3",
                    `mapType`  AS ARRAY_KEY
             FROM   ::spelldifficulty
             WHERE  `normal10` = %i OR `normal25` = %i OR
                    `heroic10` = %i OR `heroic25` = %i',
            $this->typeId, $this->typeId, $this->typeId, $this->typeId
        ))
        {
            $this->mapType      = key($spelldifficulty);
            $this->difficulties = array_pop($spelldifficulty);
        }

        // returns self or firstRank
        $this->firstRank = self::getSpellRanks([$this->typeId])[$this->typeId][0] ?? $this->typeId;

        $this->h1 = Util::htmlEscape($this->subject->getField('name', true));

        $this->gPageInfo += array(
            'type'   => $this->type,
            'typeId' => $this->typeId,
            'name'   => $this->subject->getField('name', true)
        );


        /*************/
        /* Menu Path */
        /*************/

        if ($path = $this->followBreadcrumbPath())
            array_push($this->breadcrumb, ...$path);


        /**************/
        /* Page Title */
        /**************/

        array_unshift($this->title, $this->subject->getField('name', true), Util::ucFirst(Lang::game('spell')));


        /***********/
        /* Infobox */
        /***********/

        $hasCompletion = in_array($this->subject->getField('typeCat'), [-5, -6]) && !($this->subject->getField('cuFlags') & CUSTOM_EXCLUDE_FOR_LISTVIEW);
        if ($infobox = $this->createInfobox($hasCompletion))
        {
            $this->infobox = new InfoboxMarkup($infobox, ['allow' => Markup::CLASS_STAFF, 'dbpage' => true], 'infobox-contents0', $hasCompletion);

            // append glyph symbol if available
            $glyphId = 0;
            for ($i = 1; $i < 4; $i++)
                if ($this->subject->getField('effect'.$i.'Id') == SPELL_EFFECT_APPLY_GLYPH)
                    $glyphId = $this->subject->getField('effect'.$i.'MiscValue');

            if ($_ = DB::Aowow()->selectCell('SELECT ic.`name` FROM ::glyphproperties gp JOIN ::icons ic ON gp.`iconId` = ic.`id` WHERE %if', $glyphId, 'gp.`id` = %i OR', $glyphId, '%end gp.`spellId` = %i', $this->typeId))
                if (file_exists('static/images/wow/Interface/Spellbook/'.$_.'.png'))
                    $this->infobox->append('[img src='.Cfg::get('STATIC_URL').'/images/wow/Interface/Spellbook/'.$_.'.png border=0 float=center margin=15]');
        }


        /***************/
        /* Red Buttons */
        /***************/

        $this->redButtons = array(
            BUTTON_VIEW3D  => false,
            BUTTON_WOWHEAD => true,
            BUTTON_LINKS   => array(
                'linkColor' => 'ff71d5ff',
                'linkId'    => Type::getFileString(Type::SPELL).':'.$this->typeId,
                'linkName'  => $this->subject->getField('name', true),
                'type'      => $this->type,
                'typeId'    => $this->typeId
            )
        );

        // could have multiple models set, one per effect
     /* disabled due to missing models+textures
      * foreach ($this->modelInfo as $mI)
      * {
      *     $this->redButtons[BUTTON_VIEW3D] = ['type' => $mI['type'], 'displayId' => $mI['displayId']];
      *
      *     if (isset($mI['humanoid']))
      *     {
      *         $this->redButtons[BUTTON_VIEW3D]['typeId']   = $mI['typeId'];
      *         $this->redButtons[BUTTON_VIEW3D]['humanoid'] = 1;
      *     }
      *
      *     break;
      * }
     */


        /*************************/
        /* Required Tools/Totems */
        /*************************/

        // prepare Tools
        foreach ($this->subject->getToolsForCurrent() as $tool)
            $this->tools[] = new IconElement(
                Type::ITEM,
                $tool['itemId'] ?? 0,
                $tool['name'],
                quality: $tool['quality'] ?? ITEM_QUALITY_NORMAL,
                size: IconElement::SIZE_SMALL,
                url: !isset($tool['itemId']) ? '?items&filter=cr=91;crs='.$tool['id'].';crv=0' : '',
                element: 'iconlist-icon'
            );


        /*************************/
        /* Factionchange pendant */
        /*************************/

        if ($pendant = DB::World()->selectCell('SELECT IF(`horde_id` = %i, `alliance_id`, -`horde_id`) FROM player_factionchange_spells WHERE `alliance_id` = %i OR `horde_id` = %i', $this->typeId, $this->typeId, $this->typeId))
        {
            $altSpell = new SpellList(array(['id', abs($pendant)]));
            if (!$altSpell->error)
            {
                $this->transfer = Lang::spell('_transfer', array(
                    $altSpell->id,
                    ITEM_QUALITY_NORMAL,
                    $altSpell->getField('iconString'),
                    $altSpell->getField('name', true),
                    $pendant > 0 ? 'alliance' : 'horde',
                    $pendant > 0 ? Lang::game('si', SIDE_ALLIANCE) : Lang::game('si', SIDE_HORDE)
                ));
            }
        }


        /****************/
        /* Main Content */
        /****************/

        $this->createReagentList();         // Reagent Listing
        $this->createRequiredItems();       // Required Items
        $this->createEffects();             // Spell Effect Block
        $this->createAttributesList();      // Spell Attributes listing and SpellFilter links
        $this->createSpellSchool();         // Schools cell and filter link

        if ($_ = $this->subject->getField('dispelType'))
            $this->dispel = Lang::game('dt', $_);
        if ($_ = $this->subject->getField('mechanic'))
            $this->mechanic = Lang::game('me', $_);
        if (($_ = $this->subject->getField('maxAffectedTargets')) > 1)
            $this->maxTargets = $_;
        if (($_ = $this->subject->getField('procChance')) > 0 && $this->subject->canProc())
            $this->auraProc = min(100, $_);

        $this->powerCost = $this->subject->createPowerCostForCurrent();
        $this->castTime  = $this->subject->createCastTimeForCurrent(false);
        $this->level     = $this->subject->getField('spellLevel');
        $this->rangeName = $this->subject->getField('rangeText', true);
        $this->gcd       = DateTime::formatTimeElapsedFloat($this->subject->getField('startRecoveryTime'));
        $this->tooltip   = array(
            $this->subject->getField('iconString'),
            $this->getIconNo(),
            $this->subject->getField('buff', true, true) ? 1 : 0
        );
        $this->gcdCat    = match((int)$this->subject->getField('startRecoveryCategory'))
        {
            133     => Lang::spell('normal'),
            330,                                            // Mounts
            1156,                                           // Heart of the Phoenix
            1159,                                           // Ignis Grab and Slag Pot
            1164,                                           // Kessel Run Elek
            1173,                                           // Birmingham Test Spells
            1178,                                           // Stealth (Druid Cat, Rogue, Hunter Cat Pets) + Charge (Warrior)
            1244    => Lang::spell('special'),              // Argent Tournament Vehcile Jousting Abilities
            default => ''                                   // n/a
        };

        // Event Scripts
        $evtIds = [];
        for ($i = 1; $i < 4; $i++)
            if ($this->subject->getField('effect'.$i.'Id') == SPELL_EFFECT_SEND_EVENT)
                if ($_ = $this->subject->getField('effect'.$i.'MiscValue'))
                    $evtIds[] = $_;

        if ($evtIds)
        {
            // so, there is a very good chance a spell that triggers an event is tied to a spell focus. use that to determine map/area
            $miscData = [];
            if ($this->sfObjectId && ($sfoSpawns = DB::Aowow()->selectAssoc('SELECT `areaId`, `floor`, `mapId` FROM ::objects_spawns WHERE `typeId` = %i GROUP BY `areaId`, `floor`', $this->sfObjectId)))
                if (count($sfoSpawns) == 1)                 // only if the zone was unique
                    $miscData = current($sfoSpawns);

            $evt = new EventScript(EventScriptType::EVENT, $evtIds, $miscData);
            if ($evt->prepare())
            {
                $this->extendGlobalData($evt->getJSGlobals());
                $this->eventScript = $evt->getMarkup();
            }
        }

        // serverside spells may have a rangeId of 0
        $min = $this->subject->getField('rangeMinHostile') ?: 0;
        $max = $this->subject->getField('rangeMaxHostile') ?: 0;
        $this->range = '<a href="?spells&filter=cr=117:118;crs=3:3;crv='.$max.':'.$min.'">'.(Util::createNumRange($min ?: $max, $max) ?: 0).Lang::spell('_distUnit').'</a>';

        if (!($this->subject->getField('attributes2') & SPELL_ATTR2_NOT_NEED_SHAPESHIFT))
            $this->stances = Lang::getStances($this->subject->getField('stanceMask'));

        if (($_ = $this->subject->getField('recoveryTime')) && $_ > 0)
            $this->cooldown = '<a href="?spells&filter=cr=200;crs=3;crv='.($_ / 1000).'">'.DateTime::formatTimeElapsedFloat($_).'</a>';
        else if (($_ = $this->subject->getField('recoveryCategory')) && $_ > 0)
            $this->cooldown = DateTime::formatTimeElapsedFloat($_);

        if (($_ = $this->subject->getField('duration')) && $_ > 0)
            $this->duration = '<a href="?spells&filter=cr=201;crs=3;crv='.($_ / 1000).'">'.DateTime::formatTimeElapsedFloat($_).'</a>';

        $auraSpell = array(
           1 => $this->subject->getField('casterAuraSpell'),
          -1 => $this->subject->getField('casterAuraSpellNot'),
           2 => $this->subject->getField('targetAuraSpell'),
          -2 => $this->subject->getField('targetAuraSpellNot')
        );
        if ($_ = array_filter($auraSpell))
        {
            $stateData = DB::Aowow()->selectAssoc('SELECT s.id AS ARRAY_KEY, IFNULL(i.`name`, %s) AS "icon", s.name_loc0, s.name_loc2, s.name_loc3, s.name_loc4, s.name_loc6, s.name_loc8 FROM ::spell s LEFT JOIN ::icons i ON s.iconId = i.id WHERE s.id IN %in', DEFAULT_ICON, $_);

            foreach ($_ as $idx => $spellId)
            {
                if (empty($stateData[$spellId]))
                    Log::info('Spell #'.$this->typeId.' has nonexistent spell #'.$spellId.' as aura spell'.($idx < 0 ? ' not' : ''));
                else if ($idx % 2)
                    $this->casterAura[$idx] = [$spellId, $stateData[$spellId]['icon'], Util::localizedString($stateData[$spellId], 'name')];
                else
                    $this->targetAura[$idx] = [$spellId, $stateData[$spellId]['icon'], Util::localizedString($stateData[$spellId], 'name')];
            }
        }

        if ($_ = $this->subject->getField('casterAuraState'))
            $this->casterAura[3]  = [null, null, $this->fmtStaffTip(Lang::spell('auraStates', $_), 'Req. State:' . $_)];
        if ($_ = $this->subject->getField('casterAuraStateNot'))
            $this->casterAura[-3] = [null, null, $this->fmtStaffTip(Lang::spell('auraStates', $_), 'Not State:' . $_)];
        if ($_ = $this->subject->getField('targetAuraState'))
            $this->targetAura[4]  = [null, null, $this->fmtStaffTip(Lang::spell('auraStates', $_), 'Req. State:' . $_)];
        if ($_ = $this->subject->getField('targetAuraStateNot'))
            $this->targetAura[-4] = [null, null, $this->fmtStaffTip(Lang::spell('auraStates', $_), 'Not State:' . $_)];

        /**************/
        /* Extra Tabs */
        /**************/

        $this->lvTabs = new Tabs(['parent' => "\$\$WH.ge('tabs-generic')"], 'tabsRelated', true);

        $ubSAI = SmartAI::getOwnerOfSpellCast($this->typeId);
        $ubEvt = EventScript::getOwnerOfSpellCast($this->typeId);

        // unlocks
        [$tabUnlocksObject, $tabUnlocksItem] = $this->tabUnlocks();

        $tabItemGathering = match($this->subject->getField('effect1Id'))
        {
            SPELL_EFFECT_DISENCHANT  => $this->tabDisenchantedFrom(),
            SPELL_EFFECT_PROSPECTING => $this->tabProspectedFrom(),
            SPELL_EFFECT_MILLING     => $this->tabMilledFrom(),
            default                  => null
        };

        if ($tab = $this->tabGatheredFromObject())          // items created via: herbalism, mining
            $this->lvTabs->addListviewTab($tab);

        if ($tab = $this->tabGatheredFromNpc())             // items created via: herbalism, mining, dismantling, skinning
            $this->lvTabs->addListviewTab($tab);

        if ($tabItemGathering)                              // items created via: prospecting, milling, disenchanting
            $this->lvTabs->addListviewTab($tabItemGathering);

        if ($tab = $this->tabControlledAbilities())         // ... of shapeshift form
            $this->lvTabs->addListviewTab($tab);

        if ($tab = $this->tabModifies())                    // also updates $this->effects[effIdx][modifies]
            $this->lvTabs->addListviewTab($tab);

        if ($tab = $this->tabModifiedBy())                  //
            $this->lvTabs->addListviewTab($tab);

        if ($tab = $this->tabSharedCooldown())              //
            $this->lvTabs->addListviewTab($tab);

        if ($tab = $this->tabContains())                    // custom: spell_loot_template
            $this->lvTabs->addListviewTab($tab);

        if ($tab = $this->tabBonusLoot())                   // custom?
            $this->lvTabs->addListviewTab($tab);

        if ($tab = $this->tabGlyphs())                      //
            $this->lvTabs->addListviewTab($tab);

        if ($tab = $this->tabUsedBySpell())                 //
            $this->lvTabs->addListviewTab($tab);

        if ($tab = $this->tabUsedByItemset())               //
            $this->lvTabs->addListviewTab($tab);

        if ($tab = $this->tabUsedByItem())                  //
            $this->lvTabs->addListviewTab($tab);

        if ($tab = $this->tabUsedByNpc($ubSAI))             //
            $this->lvTabs->addListviewTab($tab);

        if ($tab = $this->tabUsedByObject($ubSAI))          //
            $this->lvTabs->addListviewTab($tab);

        if ($tab = $this->tabUsedByAreatrigger($ubSAI))     //
            $this->lvTabs->addListviewTab($tab);

        if ($tab = $this->tabZone())                        // custom: implicit used-by-zone
            $this->lvTabs->addListviewTab($tab);

        if ($tab = $this->tabEnchantments())                // custom: implicit used-by-enchantment
            $this->lvTabs->addListviewTab($tab);

        if ($tab = $this->tabCriteriaOf())                  //
            $this->lvTabs->addListviewTab($tab);

        foreach ($this->tabExclusiveWith() as $tab)         // custom
            $this->lvTabs->addListviewTab($tab);

        if ($tab = $this->tabLinkedWith())                  // custom
            $this->lvTabs->addListviewTab($tab);

        if ($tab = $this->tabTriggeredBy())                 //
            $this->lvTabs->addListviewTab($tab);

        if ($tab = $this->tabTeachesSpell())                //
            $this->lvTabs->addListviewTab($tab);

        if ($tab = $this->tabTaughtByNpc())                 // is taught-by-trainers?
            $this->lvTabs->addListviewTab($tab);

        if ($tab = $this->tabTaughtBySpell())               //
            $this->lvTabs->addListviewTab($tab);

        if ($tab = $this->tabTaughtByItem())                //
            $this->lvTabs->addListviewTab($tab);

        if ($tab = $this->tabRewardFromQuest())             // depends on: tabTaughtBySpell(); is taught-by-quest?
            $this->lvTabs->addListviewTab($tab);

     // if ($tab = $this->tabTaughtByPet())                 // obsolete with WotLK .. you used to tame beasts to learn their spells
     //     $this->lvTabs->addListviewTab($tab);

        if ($tabUnlocksObject)
            $this->lvTabs->addListviewTab($tabUnlocksObject);

        if ($tabUnlocksItem)
            $this->lvTabs->addListviewTab($tabUnlocksItem);

        if ($tab = $this->tabSeeAlso())                     // taught-by-npc < see-also > sounds
            $this->lvTabs->addListviewTab($tab);

        if ($tab = $this->tabSounds())                      // see-also < sounds > <end>
            $this->lvTabs->addListviewTab($tab);

        if ($tab = $this->tabConditionFor())
            $this->lvTabs->addDataTab(...$tab);


        parent::generate();
    }


    /***********************/
    /* Related Tab Builder */
    /***********************/

    private function tabControlledAbilities() : ?Listview
    {
        $formSpells = [];
        for ($i = 1; $i < 4; $i++)
            if ($this->subject->getField('effect'.$i.'AuraId') == SPELL_AURA_MOD_SHAPESHIFT)
                if ($_ = DB::Aowow()->selectRow('SELECT `spellId1`, `spellId2`, `spellId3`, `spellId4`, `spellId5`, `spellId6`, `spellId7`, `spellId8` FROM ::shapeshiftforms WHERE `id` = %i', $this->subject->getField('effect'.$i.'MiscValue')))
                    $formSpells = array_merge($formSpells, $_);

        if (!$formSpells)
            return null;

        if (($abilities = new SpellList(array(['id', $formSpells])))->error)
            return null;

        $this->extendGlobalData($abilities->getJSGlobals(GLOBALINFO_SELF));

        return new Listview(array(
            'data'        => $abilities->getListviewData(),
            'id'          => 'controlledabilities',
            'name'        => '$LANG.tab_controlledabilities',
            'visibleCols' => ['level'],
            'hiddenCols'  => $abilities->hasSetFields('skillLines') ? null : ['skill']
        ), SpellList::$brickFile);
    }

    private function tabModifies() : ?Listview
    {
        $sub = [];
        $conditions = [
            ['s.typeCat', [-9], '!'],                       // GM (-9); also include uncategorized (0), NPC-Spell (-8)?; NPC includes totems, lightwell and others :/
            ['s.spellFamilyId', $this->subject->getField('spellFamilyId')],
            &$sub
        ];
        $modifiesData = [];
        $hideSkillCol = true;

        for ($i = 1; $i < 4; $i++)
        {
            if (!in_array($this->subject->getField('effect'.$i.'AuraId'), SpellList::MOD_AURAS))
                continue;

            $m1 = $this->subject->getField('effect'.$i.'SpellClassMaskA');
            $m2 = $this->subject->getField('effect'.$i.'SpellClassMaskB');
            $m3 = $this->subject->getField('effect'.$i.'SpellClassMaskC');

            if (!$m1 && !$m2 && !$m3)
                continue;

            $classSpells = $miscSpells = [];
            $this->effects[$i]['modifies'] = [&$classSpells, &$miscSpells];

            $sub = [DB::OR, ['s.spellFamilyFlags1', $m1, '&'], ['s.spellFamilyFlags2', $m2, '&'], ['s.spellFamilyFlags3', $m3, '&']];

            $modSpells = new SpellList($conditions);
            if (!$modSpells->error)
            {
                foreach ($modSpells->iterate() as $id => $__)
                {
                    if (in_array($modSpells->getField('typeCat'), [-2, 7]))
                        $classSpells[$id] = [new IconElement(Type::SPELL, $id, $modSpells->getField('name', true), size: IconElement::SIZE_SMALL), []];
                    else
                        $miscSpells[$id]  = [new IconElement(Type::SPELL, $id, $modSpells->getField('name', true), size: IconElement::SIZE_SMALL), []];
                }

                if ($classSpells)
                {
                    foreach (self::getSpellRanks(array_keys($classSpells)) as $spellId => [$firstSpellId, $rank])
                    {
                        // e.g. 'Pain and Suffering' Talent: only rank 2 has a (wrong) SpellFamilyMask set.
                        if (!isset($classSpells[$firstSpellId]))
                            continue;

                        $classSpells[$firstSpellId][1][0] = min($classSpells[$firstSpellId][1][0] ?? $rank, $rank);
                        $classSpells[$firstSpellId][1][1] = max($classSpells[$firstSpellId][1][1] ?? $rank, $rank);

                        if ($spellId != $firstSpellId)
                            unset($classSpells[$spellId]);
                    }

                    array_walk($classSpells, function(&$x) {
                        if ($x[1] && $x[1][0] == $x[1][1])  // only one rank => unset
                            $x[1] = null;
                    });
                }

                $modifiesData += $modSpells->getListviewData();
                if ($modSpells->hasSetFields('skillLines'))
                    $hideSkillCol = false;

                $this->extendGlobalData($modSpells->getJSGlobals(GLOBALINFO_SELF | GLOBALINFO_RELATED));
            }

            $classSpells = array_values($classSpells);
            $miscSpells  = array_values($miscSpells);

            unset($classSpells, $miscSpells);
        }

        if (!$modifiesData)
            return null;

        return new Listview(array(
            'data'        => $modifiesData,
            'id'          => 'modifies',
            'name'        => '$LANG.tab_modifies',
            'visibleCols' => ['level'],
            'hiddenCols'  => $hideSkillCol ? ['skill'] : null
        ), SpellList::$brickFile);
    }

    private function tabModifiedBy() :?Listview
    {
        $sub = [DB::OR];
        $conditions = [
            ['s.typeCat', [-9], '!'],                       // GM (-9); also include uncategorized (0), NPC-Spell (-8)?; NPC includes totems, lightwell and others :/
            ['s.spellFamilyId', $this->subject->getField('spellFamilyId')],
            &$sub
        ];

        for ($i = 1; $i < 4; $i++)
        {
            $m1 = $this->subject->getField('spellFamilyFlags1');
            $m2 = $this->subject->getField('spellFamilyFlags2');
            $m3 = $this->subject->getField('spellFamilyFlags3');

            if (!$m1 && !$m2 && !$m3)
                continue;

            $sub[] = array(
                DB::AND,
                ['s.effect'.$i.'AuraId', SpellList::MOD_AURAS],
                [
                    DB::OR,
                    ['s.effect'.$i.'SpellClassMaskA', $m1, '&'],
                    ['s.effect'.$i.'SpellClassMaskB', $m2, '&'],
                    ['s.effect'.$i.'SpellClassMaskC', $m3, '&']
                ]
            );
        }

        if ($sub == [DB::OR])
            return null;

        if (($modsSpell = new SpellList($conditions))->error)
            return null;

        $this->extendGlobalData($modsSpell->getJSGlobals(GLOBALINFO_SELF | GLOBALINFO_RELATED));

        return new Listview(array(
            'data'        => $modsSpell->getListviewData(),
            'id'          => 'modified-by',
            'name'        => '$LANG.tab_modifiedby',
            'visibleCols' => ['level'],
            'hiddenCols'  => $modsSpell->hasSetFields('skillLines') ? null : ['skill']
        ), SpellList::$brickFile);
    }

    private function tabSharedCooldown() : ?Listview
    {
        if (!$this->subject->getField('recoveryCategory'))
            return null;

        $conditions = array(
            ['id', $this->typeId, '!'],
            ['category', $this->subject->getField('category')],
            ['recoveryCategory', 0, '>'],
        );

        // limit shared cooldowns to same player class for regulat users
        if (!User::isInGroup(U_GROUP_STAFF) && $this->subject->getField('spellFamilyId'))
            $conditions[] = ['spellFamilyId', $this->subject->getField('spellFamilyId')];

        if (($cdSpells = new SpellList($conditions))->error)
            return null;

        $this->extendGlobalData($cdSpells->getJSGlobals(GLOBALINFO_SELF | GLOBALINFO_RELATED));

        return new Listview(array(
            'data' => $cdSpells->getListviewData(),
            'name' => '$LANG.tab_sharedcooldown',
            'id'   => 'shared-cooldown'
        ), SpellList::$brickFile);
    }

    private function tabContains() : ?Listview
    {
        $spellLoot = new LootByContainer(Loot::SPELL, $this->typeId);
        if (!$spellLoot->formatListview())
            return null;

        $this->extendGlobalData($spellLoot->jsGlobals);

        return new Listview(array(
            'data'            => $spellLoot->getResult(),
            'name'            => '$LANG.tab_contains',
            'id'              => 'contains',
            'hiddenCols'      => ['side', 'slot', 'source', 'reqlevel'],
            'extraCols'       => array_unique([...$spellLoot->extraCols, '$Listview.extraCols.percent']),
            'computeDataFunc' => '$Listview.funcBox.initLootTable'
        ), ItemList::$brickFile);
    }

    private function tabBonusLoot() : ?Listview
    {
        if (!($extraItemData = DB::World()->selectAssoc('SELECT `spellId` AS ARRAY_KEY, `additionalCreateChance` AS "0", `additionalMaxNum` AS "1" FROM skill_extra_item_template WHERE `requiredSpecialization` = %i', $this->typeId)))
            return null;

        if (($extraSpells = new SpellList(array(['id', array_keys($extraItemData)])))->error)
            return null;

        function buildPctStack(float $baseChance, int $maxStack, int $baseCount = 1) : string
        {
            // note: pctStack does not contain absolute values but chances relative to the overall drop chance
            // e.g.: dropChance is 17% then [1 => 50, 2 => 25, 3 => 25] displays > Stack of 1: 8%; Stack of 2: 4%; Stack of 3: 4%
            $maxStack = $maxStack ?: 1;
            $pctStack = [];
            for ($i = 1; $i <= $maxStack; $i++)
            {
                $pctStack[$i] = (($baseChance ** $i) * 100) / $baseChance;

                // remove chance from previous stacks
                if ($i > 1)
                    $pctStack[$i-1] -= $pctStack[$i];
            }

            // cleanup rounding errors
            $pctStack = array_map(fn($x) => round($x, 3), $pctStack);

            // cleanup tiny fractions
            $pctStack = array_filter($pctStack, fn($x) => ($x * $baseChance) >= 0.01);

            if ($baseCount > 1)
                $pctStack = array_combine(array_map(fn($x) => $x * $baseCount, array_keys($pctStack)), $pctStack);

            return json_encode($pctStack, JSON_NUMERIC_CHECK);  // do not replace with Util::toJSON !
        }

        $this->extendGlobalData($extraSpells->getJSGlobals(GLOBALINFO_RELATED));
        $lvItems = $extraSpells->getListviewData();

        foreach ($lvItems as $iId => $data)
        {
            [$chance, $maxItr] = $extraItemData[$iId];

            $lvItems[$iId]['count']       = 1;              // expected by js or the pct-col becomes unsortable
            $lvItems[$iId]['percent']     = $chance;
            $lvItems[$iId]['pctstack']    = buildPctStack($chance / 100, $maxItr, $data['creates'][1]);
            $lvItems[$iId]['creates'][2] *= $maxItr;
        }

        return new Listview(array(
            'data'       => $lvItems,
            'name'       => '$LANG.tab_bonusloot',
            'id'         => 'bonusloot',
            'hiddenCols' => ['side', 'reqlevel'],
            'extraCols'  => ['$Listview.extraCols.percent']
        ), SpellList::$brickFile);
    }

    private function tabGlyphs() : ?Listview
    {
        if (!($gpIds = DB::Aowow()->selectCol('SELECT `id` FROM ::glyphproperties WHERE `spellId` = %i', $this->typeId)))
            return null;

        $conditions = array(
            DB::OR,
            [DB::AND, ['effect1Id', SPELL_EFFECT_APPLY_GLYPH], ['effect1MiscValue', $gpIds]],
            [DB::AND, ['effect2Id', SPELL_EFFECT_APPLY_GLYPH], ['effect2MiscValue', $gpIds]],
            [DB::AND, ['effect3Id', SPELL_EFFECT_APPLY_GLYPH], ['effect3MiscValue', $gpIds]]
        );

        if (($glyphSpells = new SpellList($conditions))->error)
            return null;

        $this->extendGlobalData($glyphSpells->getJSGlobals(GLOBALINFO_SELF));

        return new Listview(array(
            'data'        => $glyphSpells->getListviewData(),
            'visibleCols' => ['singleclass', 'glyphtype'],
            'id'          => 'glyphs',
            'name'        => '$LANG.tab_glyphs'
        ), SpellList::$brickFile);
    }

    private function tabUsedBySpell() : ?Listview
    {
        if (!($so = DB::Aowow()->selectCell('SELECT `id` FROM ::spelloverride WHERE `spellId1` = %i OR `spellId2` = %i OR `spellId3` = %i OR `spellId4` = %i OR `spellId5` = %i', $this->typeId, $this->typeId, $this->typeId, $this->typeId, $this->typeId)))
            return null;

        $conditions = array(
            DB::OR,
            [DB::AND, ['effect1AuraId', SPELL_AURA_OVERRIDE_SPELLS], ['effect1MiscValue', $so]],
            [DB::AND, ['effect2AuraId', SPELL_AURA_OVERRIDE_SPELLS], ['effect2MiscValue', $so]],
            [DB::AND, ['effect3AuraId', SPELL_AURA_OVERRIDE_SPELLS], ['effect3MiscValue', $so]]
        );

        if (($ubSpells = new SpellList($conditions))->error)
            return null;

        $this->extendGlobalData($ubSpells->getJSGlobals(GLOBALINFO_SELF));

        return new Listview(array(
            'data' => $ubSpells->getListviewData(),
            'id'   => 'used-by-spell',
            'name' => '$LANG.tab_usedby'
        ), SpellList::$brickFile);
    }

    private function tabUsedByItemset() : ?Listview
    {
        $conditions = array(
            DB::OR,
            ['spell1', $this->typeId], ['spell2', $this->typeId], ['spell3', $this->typeId], ['spell4', $this->typeId],
            ['spell5', $this->typeId], ['spell6', $this->typeId], ['spell7', $this->typeId], ['spell8', $this->typeId]
        );

        if (($ubSets = new ItemsetList($conditions))->error)
            return null;

        $this->extendGlobalData($ubSets->getJSGlobals(GLOBALINFO_SELF | GLOBALINFO_RELATED));

        return new Listview(array(
            'data' => $ubSets->getListviewData(),
            'id'   => 'used-by-itemset',
            'name' => '$LANG.tab_usedby'
        ), ItemsetList::$brickFile);
    }

    private function tabUsedByItem() : ?Listview
    {
        $conditions = array(
            DB::OR,
            [DB::AND, ['spellTrigger1', SPELL_TRIGGER_LEARN, '!'], ['spellId1', $this->typeId]],
            [DB::AND, ['spellTrigger2', SPELL_TRIGGER_LEARN, '!'], ['spellId2', $this->typeId]],
            [DB::AND, ['spellTrigger3', SPELL_TRIGGER_LEARN, '!'], ['spellId3', $this->typeId]],
            [DB::AND, ['spellTrigger4', SPELL_TRIGGER_LEARN, '!'], ['spellId4', $this->typeId]],
            [DB::AND, ['spellTrigger5', SPELL_TRIGGER_LEARN, '!'], ['spellId5', $this->typeId]]
        );

        if (($ubItems = new ItemList($conditions))->error)
            return null;

        $this->extendGlobalData($ubItems->getJSGlobals(GLOBALINFO_SELF));

        return new Listview(array(
            'data' => $ubItems->getListviewData(),
            'id'   => 'used-by-item',
            'name' => '$LANG.tab_usedby'
        ), ItemList::$brickFile);
    }

    private function tabUsedByNpc(array $ubSAI) : ?Listview
    {
        $conditions = array(
            DB::OR,
            ['spell1', $this->typeId], ['spell2', $this->typeId], ['spell3', $this->typeId], ['spell4', $this->typeId],
            ['spell5', $this->typeId], ['spell6', $this->typeId], ['spell7', $this->typeId], ['spell8', $this->typeId]
        );
        if (!empty($ubSAI[Type::NPC]))
            $conditions[] = ['id', $ubSAI[Type::NPC]];

        if ($auras = DB::World()->selectCol('SELECT `entry` FROM creature_template_addon WHERE `auras` REGEXP %s', '\\b'.$this->typeId.'\\b'))
            $conditions[] = ['id', $auras];

        if ($spellClick = DB::World()->selectCol('SELECT `npc_entry` FROM npc_spellclick_spells WHERE `spell_id` = %i', $this->typeId))
            $conditions[] = ['id', $spellClick];

        if (($ubCreature = new CreatureList($conditions))->error)
            return null;

        $this->addDataLoader('zones');
        $this->extendGlobalData($ubCreature->getJSGlobals(GLOBALINFO_SELF));

        return new Listview(array(
            'data' => $ubCreature->getListviewData(),
            'id'   => 'used-by-npc',
            'name' => '$LANG.tab_usedby'
        ), CreatureList::$brickFile);
    }

    private function tabUsedByObject(array $ubSAI) : ?Listview
    {
        $conditions = array(
            DB::OR,
            ['onUseSpell', $this->typeId], ['onSuccessSpell', $this->typeId],
            ['auraSpell',  $this->typeId], ['triggeredSpell', $this->typeId]
        );
        if (!empty($ubSAI[Type::OBJECT]))
            $conditions[] = ['id', $ubSAI[Type::OBJECT]];

        if (($ubObjects = new GameObjectList($conditions))->error)
            return null;

        $this->addDataLoader('zones');
        $this->extendGlobalData($ubObjects->getJSGlobals());

        return new Listview(array(
            'data' => $ubObjects->getListviewData(),
            'id'   => 'used-by-object',
            'name' => '$LANG.tab_usedby'
        ), GameObjectList::$brickFile);
    }

    private function tabUsedByAreatrigger(array $ubSAI) : ?Listview
    {
        if (!User::isInGroup(U_GROUP_EMPLOYEE))
            return null;

        if (empty($ubSAI[Type::AREATRIGGER]))
            return null;

        if (($ubTriggers = new AreaTriggerList(array(['id', $ubSAI[Type::AREATRIGGER]])))->error)
            return null;

        return new Listview(array(
            'data' => $ubTriggers->getListviewData(),
            'id'   => 'used-by-areatrigger',
            'name' => '$LANG.tab_usedby'
        ), AreaTriggerList::$brickFile, 'areatrigger');
    }

    private function tabZone() : ?Listview
    {
        if (!($areaSpells = DB::World()->selectAssoc('SELECT `area` AS ARRAY_KEY, `aura_spell` AS "0", `quest_start` AS "1", `quest_end` AS "2", `quest_start_status` AS "3", `quest_end_status` AS "4", `racemask` AS "5", `gender` AS "6" FROM spell_area WHERE `spell` = %i', $this->typeId)))
            return null;

        if (($zones = new ZoneList(array(['id', array_keys($areaSpells)])))->error)
            return null;

        $this->extendGlobalData($zones->getJSGlobals());

        $lvZones   = $zones->getListviewData();
        $resultLv  = [];
        $parents   = [];
        $extraCols = [];

        foreach ($areaSpells as $areaId => $condition)
        {
            if (empty($lvZones[$areaId]))
                continue;

            $row = $lvZones[$areaId];

            // attach to lv row and evaluate after merging
            $row['__condition'] = $condition;

            // merge subzones, into one row, if: spell_area data is identical && parentZone is shared
            if ($p = $zones->getEntry($areaId)['parentArea'])
            {
                $parents[] = $p;
                $row['__parent'] = $p;
                $row['subzones'] = [$areaId];
            }
            else
                $row['__parent'] = 0;

            $set = false;
            foreach ($resultLv as &$v)
            {
                if ($v['__parent'] != $row['__parent'] && $v['id'] != $row['__parent'])
                    continue;

                if ($v['__condition'] != $row['__condition'])
                    continue;

                if (!$row['__parent'] && $v['id'] != $row['__parent'])
                    continue;

                $set = true;
                $v['subzones'][] = $row['id'];
                break;
            }

            // add self as potential subzone; IF we are a parentZone without added children, we get filtered in JScript
            if (!$set)
            {
                $row['subzones'] = [$row['id']];
                $resultLv[] = $row;
            }
        }

        // overwrite lvData with parent-lvData (condition and subzones are kept)
        if ($parents)
        {
            $parents = (new ZoneList(array(['id', $parents])))->getListviewData();
            foreach ($resultLv as &$_)
                if (isset($parents[$_['__parent']]))
                    $_ = array_merge($_, $parents[$_['__parent']]);
        }

        $cnd = new Conditions();
        foreach ($resultLv as $idx => $lv)
        {
            [$auraSpell, $questStart, $questEnd, $questStartState, $questEndState, $raceMask, $gender] = $lv['__condition'];

            if ($auraSpell)
                $cnd->addExternalCondition(Conditions::SRC_NONE, $lv['id'], [$auraSpell > 0 ? Conditions::AURA : -Conditions::AURA, abs($auraSpell)]);

            if ($questStart)
                $cnd->addExternalCondition(Conditions::SRC_NONE, $lv['id'], [Conditions::QUESTSTATE, $questStart, $questStartState]);

            if ($questEnd && $questEnd != $questStart)
                $cnd->addExternalCondition(Conditions::SRC_NONE, $lv['id'], [Conditions::QUESTSTATE, $questEnd, $questEndState]);

            if ($raceMask)
                $cnd->addExternalCondition(Conditions::SRC_NONE, $lv['id'], [Conditions::CHR_RACE, $raceMask]);

            if ($gender != 2)                       // 2: both
                $cnd->addExternalCondition(Conditions::SRC_NONE, $lv['id'], [Conditions::GENDER, $gender]);

            // remove temp storage from result
            unset($resultLv[$idx]['__condition']);
            unset($resultLv[$idx]['__parent']);
        }

        if ($cnd->toListviewColumn($resultLv, $extraCols))
            $this->extendGlobalData($cnd->getJSGlobals());

        $tabData = ['data' => $resultLv];

        if ($extraCols)
        {
            $tabData['extraCols']  = $extraCols;
            $tabData['hiddenCols'] = ['instancetype'];
        }

        return new Listview($tabData, ZoneList::$brickFile);
    }

    private function tabEnchantments() : ?Listview
    {
        $conditions = array(
            DB::OR,
            [DB::AND, ['type1', [ENCHANTMENT_TYPE_COMBAT_SPELL, ENCHANTMENT_TYPE_EQUIP_SPELL, ENCHANTMENT_TYPE_USE_SPELL]], ['object1', $this->typeId]],
            [DB::AND, ['type2', [ENCHANTMENT_TYPE_COMBAT_SPELL, ENCHANTMENT_TYPE_EQUIP_SPELL, ENCHANTMENT_TYPE_USE_SPELL]], ['object2', $this->typeId]],
            [DB::AND, ['type3', [ENCHANTMENT_TYPE_COMBAT_SPELL, ENCHANTMENT_TYPE_EQUIP_SPELL, ENCHANTMENT_TYPE_USE_SPELL]], ['object3', $this->typeId]]
        );

        if (($enchList = new EnchantmentList($conditions))->error)
            return null;

        $this->extendGlobalData($enchList->getJSGlobals());

        return new Listview(array(
            'data' => $enchList->getListviewData(),
            'name' => Util::ucFirst(Lang::game('enchantments'))
        ), EnchantmentList::$brickFile, 'enchantment');
    }

    private function tabCriteriaOf() : ?Listview
    {
        $conditions = array(
            DB::AND,
            ['ac.type', [ACHIEVEMENT_CRITERIA_TYPE_BE_SPELL_TARGET, ACHIEVEMENT_CRITERIA_TYPE_BE_SPELL_TARGET2, ACHIEVEMENT_CRITERIA_TYPE_CAST_SPELL,
                         ACHIEVEMENT_CRITERIA_TYPE_CAST_SPELL2,     ACHIEVEMENT_CRITERIA_TYPE_LEARN_SPELL]
            ],
            ['ac.value1', $this->typeId]
        );

        if ($extraCrt = DB::World()->selectCol('SELECT `criteria_id` FROM achievement_criteria_data WHERE `type` IN %in AND `value1` = %i', [ACHIEVEMENT_CRITERIA_DATA_TYPE_S_AURA, ACHIEVEMENT_CRITERIA_DATA_TYPE_T_AURA], $this->typeId))
            $conditions = [DB::OR, $conditions, ['ac.id', $extraCrt]];

        if (($coAchievemnts = new AchievementList($conditions))->error)
            return null;

        $this->extendGlobalData($coAchievemnts->getJSGlobals(GLOBALINFO_SELF | GLOBALINFO_RELATED));

        return new Listview(array(
            'data' => $coAchievemnts->getListviewData(),
            'id'   => 'criteria-of',
            'name' => '$LANG.tab_criteriaof'
        ), AchievementList::$brickFile);
    }

    private function tabExclusiveWith() : array
    {
        if (!DB::World()->selectCell('SELECT 1 FROM spell_group WHERE `spell_id` = %i', $this->firstRank))
            return [];

        // unpack recursion (circular references are the responsibility of the server core *waves hand*)
        $groups = DB::World()->selectCol('SELECT `id` AS ARRAY_KEY, `spell_id` AS ARRAY_KEY2, `spell_id` FROM spell_group');
        $refs   = [];
        while ($i = array_find_key($groups, function($grp) use (&$refs) { return $refs = array_filter($grp, fn($x) => $x < 0); }))
        {
            foreach ($refs as $j => $ref)
            {
                unset($groups[$i][$j]);
                $groups[$i] = array_replace($groups[$i], $groups[-$ref] ?? []);
            }
        }

        // find ourselves
        if (!($filtered = array_filter($groups, fn($x) => in_array($this->firstRank, $x))))
            return [];

        // get rule set
        $rules = DB::World()->selectCol('SELECT `group_id` AS ARRAY_KEY, `stack_rule` FROM spell_group_stack_rules WHERE `group_id` IN %in', array_keys($filtered));

        // only use groups that have rules set
        if (!($filtered = array_intersect_key($filtered, $rules)))
            return [];

        if (($stacks = new SpellList(array(['id', array_merge(...$filtered)])))->error)
            return [];

        $listviews = [];
        $lvData    = $stacks->getListviewData();

        $this->extendGlobalData($stacks->getJSGlobals(GLOBALINFO_SELF | GLOBALINFO_RELATED));
        if (!$stacks->hasSetFields('skillLines'))
            $hCols = ['skill'];

        foreach ($filtered as $gId => $spellIds)
        {
            $data = [];
            foreach ($spellIds as $id)
                if (isset($lvData[$id]) && $id != $this->firstRank)
                    $data[] = $lvData[$id] + ['stackRule' => $rules[$gId]];

            if (!$data)
                continue;

            $listviews[] = new Listview(array(
                'data'        => $data,
                'id'          => 'spell-group-stack-'.$gId,
                'name'        => Lang::spell('stackGroup'),
                'visibleCols' => ['stackRules'],
                'hiddenCols'  => $hCols ?? null
            ), SpellList::$brickFile);
        }

        return $listviews;
    }

    private function tabLinkedWith() : ?Listview
    {
        $rows = DB::World()->selectAssoc(
           'SELECT  `spell_trigger` AS "trigger", `spell_effect` AS "effect", `type`, IF(ABS(`spell_effect`) = %i, ABS(`spell_trigger`), ABS(`spell_effect`)) AS "related"
            FROM    spell_linked_spell
            WHERE   ABS(`spell_effect`) = %i OR ABS(`spell_trigger`) = %i',
            $this->typeId, $this->typeId, $this->typeId
        );

        $related = [];
        foreach ($rows as $row)
            $related[] = $row['related'];

        if (!$related || ($linked = new SpellList(array(['id', $related])))->error)
            return null;

        $lv   = $linked->getListviewData();
        $data = [];

        $this->extendGlobalData($linked->getJSGlobals(GLOBALINFO_SELF | GLOBALINFO_RELATED));

        foreach ($rows as $r)
        {
            foreach ($lv as $k => $d)
            {
                if ($r['related'] != $k)
                    continue;

                $data[] = $lv[$k] + ['linked' => [$r['trigger'], $r['effect'], $r['type']]];
                break;
            }
        }

        return new Listview(array(
            'data'        => $data,
            'id'          => 'spell-link',
            'name'        => Lang::spell('linkedWith'),
            'hiddenCols'  => ['skill', 'name'],
            'visibleCols' => ['linkedTrigger', 'linkedEffect']
        ), SpellList::$brickFile);
    }

    private function tabTriggeredBy() : ?Listview
    {
        // note: this includes SPELL_EFFECT_REMOVE_AURA, which is functionally the opposite, but still links to a spell
        $conditions = array(
            DB::OR,
            [DB::AND, [DB::OR, ['effect1Id', SpellList::EFFECTS_TRIGGER], ['effect1AuraId', SpellList::AURAS_TRIGGER]], ['effect1TriggerSpell', $this->typeId]],
            [DB::AND, [DB::OR, ['effect2Id', SpellList::EFFECTS_TRIGGER], ['effect2AuraId', SpellList::AURAS_TRIGGER]], ['effect2TriggerSpell', $this->typeId]],
            [DB::AND, [DB::OR, ['effect3Id', SpellList::EFFECTS_TRIGGER], ['effect3AuraId', SpellList::AURAS_TRIGGER]], ['effect3TriggerSpell', $this->typeId]],
        );

        if (($trigger = new SpellList($conditions))->error)
            return null;

        $this->extendGlobalData($trigger->getJSGlobals(GLOBALINFO_SELF | GLOBALINFO_RELATED));

        return new Listview(array(
            'data' => $trigger->getListviewData(),
            'id'   => 'triggered-by',
            'name' => '$LANG.tab_triggeredby'
        ), SpellList::$brickFile);
    }

    private function tabTeachesSpell() : ?Listview
    {
        if (!($ids = Game::getTaughtSpells($this->subject)))
            return null;

        if (($teaches = new SpellList(array(['id', $ids])))->error)
            return null;

        $this->extendGlobalData($teaches->getJSGlobals(GLOBALINFO_SELF | GLOBALINFO_RELATED));

        $vis = ['level', 'schools'];
        foreach ($teaches->iterate() as $__)
        {
            if (!$teaches->canCreateItem())
                continue;

            $vis[] = 'reagents';
            break;
        }

        return new Listview(array(
            'data'        => $teaches->getListviewData(),
            'id'          => 'teaches-spell',
            'name'        => '$LANG.tab_teaches',
            'visibleCols' => $vis,
            'hiddenCols'  => $teaches->hasSetFields('skillLines') ? null : ['skill']
        ), SpellList::$brickFile);
    }

    private function tabTaughtByNpc() : ?Listview
    {
        if (!$this->subject->getRawSource(SRC_TRAINER))
            return null;

        if (!($trainers = DB::World()->selectAssoc(
           'SELECT  cdt.`CreatureId` AS ARRAY_KEY, ts.`ReqSkillLine` AS "reqSkillId", ts.`ReqSkillRank` AS "reqSkillValue", ts.`ReqLevel` AS "reqLevel", ts.`ReqAbility1` AS "reqSpellId1", ts.`reqAbility2` AS "reqSpellId2"
            FROM    creature_default_trainer cdt
            JOIN    trainer_spell ts ON ts.`TrainerId` = cdt.`TrainerId`
            WHERE   ts.`SpellId` = %i',
            $this->typeId
        )))
            return null;

        if (($tbTrainer = new CreatureList(array(['ct.id', array_keys($trainers)], ['s.guid', null, '!'], ['ct.npcflag', NPC_FLAG_TRAINER, '&'])))->error)
            return null;

        $this->extendGlobalData($tbTrainer->getJSGlobals());

        $cnd   = new Conditions();
        $skill = $this->subject->getField('skillLines');

        foreach ($trainers as $tId => $train)
        {
            if ($_ = $train['reqLevel'])
                $cnd->addExternalCondition(Conditions::SRC_NONE, $tId, [Conditions::LEVEL, $_, Conditions::OP_GT_E]);

            if ($_ = $train['reqSkillId'])
                if (count($skill) == 1 && $_ != $skill[0])
                    $cnd->addExternalCondition(Conditions::SRC_NONE, $tId, [Conditions::SKILL, $_, $train['reqSkillValue']]);

            for ($i = 1; $i < 3; $i++)
                if ($_ = $train['reqSpellId'.$i])
                    $cnd->addExternalCondition(Conditions::SRC_NONE, $tId, [Conditions::SPELL, $_]);
        }

        $this->addDataLoader('zones');

        $lvData    = $tbTrainer->getListviewData();
        $extraCols = [];

        if ($cnd->toListviewColumn($lvData, $extraCols))
            $this->extendGlobalData($cnd->getJSGlobals());

        return new Listview(array(
            'data'      => $lvData,
            'id'        => 'taught-by-npc',
            'name'      => '$LANG.tab_taughtby',
            'extraCols' => $extraCols ?: null
        ), CreatureList::$brickFile);
    }

    private function tabTaughtBySpell() : ?Listview
    {
        $conditions = array(
            DB::OR,
            [DB::AND, ['effect1Id', SpellList::EFFECTS_TEACH], ['effect1TriggerSpell', $this->typeId]],
            [DB::AND, ['effect2Id', SpellList::EFFECTS_TEACH], ['effect2TriggerSpell', $this->typeId]],
            [DB::AND, ['effect3Id', SpellList::EFFECTS_TEACH], ['effect3TriggerSpell', $this->typeId]],
        );

        if (($tbSpell = new SpellList($conditions))->error)
            return null;

        $this->extendGlobalData($tbSpell->getJSGlobals(GLOBALINFO_SELF));

        return new Listview(array(
            'data' => $tbSpell->getListviewData(),
            'id'   => 'taught-by-spell',
            'name' => '$LANG.tab_taughtby'
        ), SpellList::$brickFile);
    }

    private function tabTaughtByItem() : ?Listview
    {
        // i'd like to precheck $this->subject->sources, but there is no source:item only complicated crap like "drop" and "vendor"
        $conditions = array(
            DB::OR,
            [DB::AND, ['spellTrigger1', SPELL_TRIGGER_LEARN], ['spellId1', $this->typeId]],
            [DB::AND, ['spellTrigger2', SPELL_TRIGGER_LEARN], ['spellId2', $this->typeId]],
            [DB::AND, ['spellTrigger3', SPELL_TRIGGER_LEARN], ['spellId3', $this->typeId]],
            [DB::AND, ['spellTrigger4', SPELL_TRIGGER_LEARN], ['spellId4', $this->typeId]],
            [DB::AND, ['spellTrigger5', SPELL_TRIGGER_LEARN], ['spellId5', $this->typeId]],
        );

        if (($tbItem = new ItemList($conditions))->error)
            return null;

        $this->extendGlobalData($tbItem->getJSGlobals(GLOBALINFO_SELF));

        return new Listview(array(
            'data' => $tbItem->getListviewData(),
            'id'   => 'taught-by-item',
            'name' => '$LANG.tab_taughtby'
        ), ItemList::$brickFile);
    }

    private function tabRewardFromQuest() : ?Listview
    {
        $conditions = array(
            DB::OR,
            ['sourceSpellId',   $this->typeId],
            ['rewardSpell',     $this->typeId],
            ['rewardSpellCast', $this->typeId]
        );

        if (($tab = $this->lvTabs->find(id: 'taught-by-spell')) instanceof Listview)
        {
            $tbsIds = [];
            foreach ($tab->iterate() as $row)
                $tbsIds[] = $row['id'];

            array_push($conditions, ['rewardSpell', $tbsIds], ['rewardSpellCast', $tbsIds]);
        }

        if (($tbQuest = new QuestList($conditions))->error)
            return null;

        $this->extendGlobalData($tbQuest->getJSGlobals());

        return new Listview(array(
            'data' => $tbQuest->getListviewData(),
            'id'   => 'reward-from-quest',
            'name' => '$LANG.tab_rewardfrom'
        ), QuestList::$brickFile);
    }

    private function tabSounds() : ?Listview
    {
        $data     = [];
        $seSounds = [];
        for ($i = 1; $i < 4; $i++)                          // sounds from screen effect
            if ($this->subject->getField('effect'.$i.'AuraId') == SPELL_AURA_SCREEN_EFFECT)
               $seSounds = DB::Aowow()->selectRow('SELECT `ambienceDay`, `ambienceNight`, `musicDay`, `musicNight` FROM ::screeneffect_sounds WHERE `id` = %i', $this->subject->getField('effect'.$i.'MiscValue'));

        $activitySounds = DB::Aowow()->selectRow('SELECT * FROM ::spell_sounds WHERE `id` = %i', $this->subject->getField('spellVisualId'));
        array_shift($activitySounds);                       // remove id-column
        if (!($soundIDs = $activitySounds + $seSounds))
            return null;

        if (($sounds = new SoundList(array(['id', $soundIDs])))->error)
            return null;

        $this->extendGlobalData($sounds->getJSGlobals(GLOBALINFO_SELF));

        $data = $sounds->getListviewData();
        foreach ($activitySounds as $activity => $id)
            if (isset($data[$id]))
                $data[$id]['activity'] = $activity;         // no index, js wants a string :(

        return new Listview(array(
            'data'        => $data,
            'visibleCols' => $activitySounds ? ['activity'] : null
        ), SoundList::$brickFile);
    }

    private function tabUnlocks() : array
    {
        $listviews = [null, null];
        $lockIds   = DB::Aowow()->selectCol(
           'SELECT `id` FROM ::lock WHERE            (`type1` = %i AND `properties1` = %i) OR
            (`type2` = %i AND `properties2` = %i) OR (`type3` = %i AND `properties3` = %i) OR
            (`type4` = %i AND `properties4` = %i) OR (`type5` = %i AND `properties5` = %i)',
            LOCK_TYPE_SPELL, $this->typeId, LOCK_TYPE_SPELL, $this->typeId,
            LOCK_TYPE_SPELL, $this->typeId, LOCK_TYPE_SPELL, $this->typeId,
            LOCK_TYPE_SPELL, $this->typeId
        );

        // we know this spell effect is only in use on index 1
        if ($this->subject->getField('effect1Id') == SPELL_EFFECT_OPEN_LOCK && ($lockId = $this->subject->getField('effect1MiscValue')))
            $lockIds = array_unique(array_merge($lockIds, DB::Aowow()->selectCol(
               'SELECT `id` FROM ::lock WHERE            (`type1` = %i AND `properties1` = %i) OR
                (`type2` = %i AND `properties2` = %i) OR (`type3` = %i AND `properties3` = %i) OR
                (`type4` = %i AND `properties4` = %i) OR (`type5` = %i AND `properties5` = %i)',
                LOCK_TYPE_SKILL, $lockId, LOCK_TYPE_SKILL, $lockId,
                LOCK_TYPE_SKILL, $lockId, LOCK_TYPE_SKILL, $lockId,
                LOCK_TYPE_SKILL, $lockId
            )));

        if (!$lockIds)
            return [null, null];

        // objects
        if (!($lockedObj = new GameObjectList(array(['lockId', $lockIds])))->error)
        {
            $this->addDataLoader('zones');

            $listviews[0] = new Listview(array(
                'data'        => $lockedObj->getListviewData(),
                'name'        => '$LANG.tab_unlocks',
                'id'          => 'unlocks-object',
                'visibleCols' => $lockedObj->hasSetFields('reqSkill') ? ['skill'] : null
            ), GameObjectList::$brickFile);
        }

        if (!($lockedItm = new ItemList(array(['lockId', $lockIds])))->error)
        {
            $this->extendGlobalData($lockedItm->getJSGlobals(GLOBALINFO_SELF));

            $this->lvTabs->addListviewTab(new Listview(array(
                'data' => $lockedItm->getListviewData(),
                'name' => '$LANG.tab_unlocks',
                'id'   => 'unlocks-item'
            ), ItemList::$brickFile));
        }

        return $listviews;
    }

    private function tabSeeAlso() : ?Listview
    {
        $conditions = array(
            ['s.schoolMask', $this->subject->getField('schoolMask')],
            ['s.effect1Id', $this->subject->getField('effect1Id')],
            ['s.effect2Id', $this->subject->getField('effect2Id')],
            ['s.effect3Id', $this->subject->getField('effect3Id')],
            ['s.id', $this->typeId, '!'],
            ['s.name_loc'.Lang::getLocale()->value, $this->subject->getField('name', true)]
        );

        if ($this->difficulties)
            $conditions = [DB::OR, [DB::AND, ...$conditions], [DB::AND, ['s.id', $this->difficulties], ['s.id', $this->typeId, '!']]];

        if (($saSpells = new SpellList($conditions))->error)
            return null;

        $this->extendGlobalData($saSpells->getJSGlobals(GLOBALINFO_SELF | GLOBALINFO_RELATED));

        $data = $saSpells->getListviewData();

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

        return new Listview(array(
            'data'        => $data,
            'id'          => 'see-also',
            'name'        => '$LANG.tab_seealso',
            'visibleCols' => ['level'],
            'hiddenCols'  => $saSpells->hasSetFields('skillLines') ? null : ['skill'],
            'extraCols'   => $saE ?? null
        ), SpellList::$brickFile);
    }

    private function tabConditionFor() : ?array
    {
        $cnd = new Conditions();
        $cnd->getBySource([Conditions::SRC_SPELL_IMPLICIT_TARGET, Conditions::SRC_SPELL, Conditions::SRC_SPELL_CLICK_EVENT, Conditions::SRC_VEHICLE_SPELL, Conditions::SRC_SPELL_PROC], entry: $this->typeId)
            ->getByCondition(Type::SPELL, $this->typeId)
            ->prepare();

        if (!($tab = $cnd->toListviewTab()))
            return null;

        $this->extendGlobalData($cnd->getJSGlobals());
        return $tab;
    }

    // hmmm .. largely redundant with tabUnlocks()
    private function tabGatheredFromObject() : ?Listview
    {
        if ($this->subject->getField('effect1Id') != SPELL_EFFECT_OPEN_LOCK)
            return null;

        if (!([$goCatg, $lvId, $lvName] = match($this->subject->getField('effect1MiscValue'))
        {
            LOCK_PROPERTY_HERBALISM => [-3, 'gathered-from-object', '$LANG.tab_gatheredfrom'],
            LOCK_PROPERTY_MINING    => [-4, 'mined-from-object',    '$LANG.tab_minedfrom'],
            default                 => null
        }))
            return null;

        if (($lootObjects = new GameobjectList(array(['typeCat', $goCatg], ['lootId', 0, '<>'])))->error)
            return null;

        $lvData  = [];
        $lootIds = [];
        foreach ($lootObjects->iterate() as $_)
            $lootIds[] = $lootObjects->getField('lootId');

        $loot = new LootByContainer(Loot::GAMEOBJECT, ...$lootIds);
        foreach ($lootObjects->getListviewData() as $id => $lvRow)
        {
            $lootObjects->getEntry($id);

            foreach ($loot->getRaw($lootObjects->getField('lootId')) as $lootRow)
            {
                if (!$lootRow['content'])
                    continue;

                $this->extendGlobalIds(Type::ITEM, $lootRow['content']);

                // WH did not group this but TDB has multiples of each gatherable object that clutter the listview
                if (($k = array_find_key($lvData, fn($x) => $x['count'] == $lootRow['count'] && $x['yield'] == $lootRow['content'] && strstr($x['name'], $lvRow['name']))) !== null)
                {
                    unset($lvData[$k]['id']);
                    if ($lvData[$k]['name'][0] != '<')
                        $lvData[$k]['name'] = '<' . $lvData[$k]['name'] . '>';

                    continue;
                }

                $lvData[] = $lvRow + array(
                    'count'    => $lootRow['count'],
                    'yield'    => $lootRow['content'],
                    'reqskill' => $lvRow['skill'] ?? 1
                );
            }
        }

        $this->addDataLoader('zones');

        return new Listview(array(
            'data'            => $lvData,
            'id'              => $lvId,
            'name'            => $lvName,
            'hiddenCols'      => ['type', 'location'],
            'extraCols'       => ['$Listview.extraCols.yield', '$Listview.extraCols.reqskill', '$Listview.extraCols.percent'],
            'sort'            => ['reqskill', '-percent', 'name'],
            '_totalCount'     => 10000,
            'computeDataFunc' => '$Listview.funcBox.initLootTable',
            'getItemLink'     => "\$function(object) { return object.id ? '?object=' + object.id : '?objects=".$goCatg."&filter=na=' + object.name.slice(1, -1) }"
        ), GameobjectList::$brickFile);
    }

    private function tabGatheredFromNpc() : ?Listview
    {
        // manually add tabs from triggered spells that are hard to access to common spells
        if ($this->subject->getField('effect1Id') == SPELL_EFFECT_OPEN_LOCK)
        {
            if (!([$typeFlags, $lvId, $lvName] = match($this->subject->getField('effect1MiscValue'))
            {
                LOCK_PROPERTY_HERBALISM => [NPC_TYPEFLAG_SKIN_WITH_HERBALISM, 'gathered-from-npc', '$LANG.tab_gatheredfromnpc'],
                LOCK_PROPERTY_MINING    => [NPC_TYPEFLAG_SKIN_WITH_MINING,    'mined-from-npc',    '$LANG.tab_minedfromnpc'   ],
                // there is no engineering equivalent :(
                default                 => null
            }))
                return null;
        }
        else if ($this->subject->getField('effect1Id') == SPELL_EFFECT_SKINNING)
        {
            if (!([$typeFlags, $lvId, $lvName] = match($this->subject->getField('effect1MiscValue'))
            {
                1       => [ NPC_TYPEFLAG_SKIN_WITH_HERBALISM,   'gathered-from-npc', '$LANG.tab_gatheredfromnpc'],
                2       => [ NPC_TYPEFLAG_SKIN_WITH_MINING,      'mined-from-npc',    '$LANG.tab_minedfromnpc'   ],
                3       => [ NPC_TYPEFLAG_SKIN_WITH_ENGINEERING, 'salvaged-from',     '$LANG.tab_salvagedfrom'   ],
                default => null
            }))
                return $this->tabSkinnedFrom();             // special handling since skinning is entirely grouped and the rest is not
        }
        else
            return null;

        $lvData  = [];
        $lootIds = DB::Aowow()->selectCol('SELECT `id` AS ARRAY_KEY, `skinLootId` FROM ::creature WHERE  `skinLootId` <> 0 AND (`cuFlags` & %i) = 0 AND `typeFlags` & %i',
            NPC_CU_DIFFICULTY_DUMMY,                        // we assume that the skinning loot does not diff between difficulty modes
            $typeFlags
        );

        if (!$lootIds || ($creatures = new CreatureList(array(['id', array_keys($lootIds)])))->error)
            return null;

        $loot  = new LootByContainer(Loot::SKINNING, ...$lootIds);

        if (($items = new ItemList(array(['id', $loot->getItems()])))->error)
            return null;

        // DND filler trash
        if ($jsg = array_filter($items->getJSGlobals()[Type::ITEM], fn($x) => $x['quality'] > ITEM_QUALITY_POOR))
            $this->extendGlobalData([Type::ITEM => $jsg]);

        foreach ($creatures->getListviewData() as $lvRow)
        {
            $creatures->getEntry($lvRow['id']);

            foreach ($loot->getRaw($creatures->getField('skinLootId')) as $lootRow)
            {
                if (!$lootRow['content'])
                    continue;

                // implausible, but what do you know...
                if (!$items->getEntry($lootRow['content']))
                    continue;

                // skip filler trash
                if ($items->getField('quality') == ITEM_QUALITY_POOR)
                    continue;

                $lvData[] = $lvRow + array(
                    'count'    => $lootRow['count'],
                    'yield'    => $lootRow['content'],
                    'reqskill' => Game::skinningSkillForCreatureLevel($lvRow['minlevel'])
                );
            }
        }

        $this->addDataLoader('zones');

        return new Listview(array(
            'data'            => $lvData,
            'id'              => $lvId,
            'name'            => $lvName,
            'hiddenCols'      => ['type', 'react'],
            'extraCols'       => ['$Listview.extraCols.yield', '$Listview.extraCols.reqskill', '$Listview.extraCols.percent'],
            'sort'            => ['reqskill', '-percent', 'name'],
            '_totalCount'     => 10000,
            'computeDataFunc' => '$Listview.funcBox.initLootTable',
        ), CreatureList::$brickFile, 'getNpcListUrl');
    }

    private function tabSkinnedFrom() : ?Listview
    {
        $lvData    = [];
        $creatures = DB::Aowow()->selectAssoc(              // using CreatureList creates too much overhead as we do not need location info
           'SELECT `id`, `skinLootId`, `type`, `minLevel`, `maxLevel`
            FROM   ::creature
            WHERE  `skinLootId` <> 0 AND (`cuFlags` & %i) = 0 AND `type` <> %i AND (`typeFlags` & %i) = 0',
            NPC_CU_DIFFICULTY_DUMMY,                        // we assume that the skinning loot does not diff between difficulty modes
            NPC_TYPE_GAS_CLOUD,                             // gas clouds would be picked up by regular skinning (no relevant typeFlags set)
            NPC_TYPEFLAG_SPECIALLOOT
        );

        if (!$creatures)
            return null;

        $loot = new LootByContainer(Loot::SKINNING, ...array_column($creatures, 'skinLootId'));

        if (($items = new ItemList(array(['id', $loot->getItems()])))->error)
            return null;

        // DND filler trash
        if ($jsg = array_filter($items->getJSGlobals()[Type::ITEM], fn($x) => $x['quality'] > ITEM_QUALITY_POOR))
            $this->extendGlobalData([Type::ITEM => $jsg]);

        foreach ($creatures as $npc)
        {
            foreach ($loot->getRaw($npc['skinLootId']) as $lootRow)
            {
                if (!$lootRow['content'])
                    continue;

                // implausible, but what do you know...
                if (!$items->getEntry($lootRow['content']))
                    continue;

                // skip filler trash
                if ($items->getField('quality') == ITEM_QUALITY_POOR)
                    continue;

                $k = $npc['type'].'-'.$lootRow['content'];
                $lvData[$k] ??= array(
                    'type'     => $npc['type'],
                    'name'     => '<' . Lang::npc('cat', $npc['type']) . '>', // plural forms of Lang::game('ct')
                    'minlevel' => $npc['minLevel'],
                    'maxlevel' => $npc['maxLevel'],
                    'count'    => $lootRow['count'],
                    'yield'    => $lootRow['content'],
                    'reqskill' => 0
                );

                $lvData[$k]['minlevel'] = min($lvData[$k]['minlevel'], $npc['minLevel']);
                $lvData[$k]['maxlevel'] = max($lvData[$k]['maxlevel'], $npc['maxLevel']);
                $lvData[$k]['reqskill'] = Game::skinningSkillForCreatureLevel($lvData[$k]['minlevel']);
                $lvData[$k]['count']    = max($lvData[$k]['count'], $lootRow['count']);
            }
        }

        return new Listview(array(
            'data'            => $lvData,
            'id'              => 'skinned-from',
            'name'            => '$LANG.tab_skinnedfrom',
            'hiddenCols'      => ['type', 'react', 'location'],
            'extraCols'       => ['$Listview.extraCols.yield', '$Listview.extraCols.reqskill', '$Listview.extraCols.percent'],
            'sort'            => ['reqskill', '-percent', 'name'],
            '_totalCount'     => 10000,
            'computeDataFunc' => '$Listview.funcBox.initLootTable',
            'getItemLink'     => '$$WH.PageSpell.getNpcListUrl.bind(null, \'cr=10;crs=1;crv=0\')' // WH.Page.Spell.getNpcListUrl.bind(null, '10;1;0')
        ), CreatureList::$brickFile, 'getNpcListUrl');
    }

    private function tabDisenchantedFrom() : ?Listview
    {
        $lvBase   = ['getItemLink' => "\$function(item) { return '?items&filter=minle=' + item.minlevel + ';maxle=' + item.maxlevel + ';qu=' + item.quality + ';cr=163;crs=' + item.yield + ';crv=0' }"];
        $lootKey  = 'disenchantId';
        $skillKey = 'requiredDisenchantSkill';
        $lootIds  = DB::Aowow()->selectCol(
            'SELECT   `id` AS ARRAY_KEY, `disenchantId` FROM ::items WHERE `disenchantId` <> 0 AND `requiredDisenchantSkill` > 0 AND `class` IN %in AND `quality` IN %in AND (`cuFlags` & %i) = 0 AND `itemLevel` > 1',
            [ITEM_CLASS_ARMOR, ITEM_CLASS_WEAPON],
            [ITEM_QUALITY_UNCOMMON, ITEM_QUALITY_RARE, ITEM_QUALITY_EPIC],
            CUSTOM_EXCLUDE_FOR_LISTVIEW
        );
        $srcItemIds = array_keys($lootIds);

        $mergeFN = function(array &$lvData, int $reqSkill, int $quality, int $count, int $yield, int $minLevel, int $maxLevel) : bool
        {
            if (($k = array_find_key($lvData, fn($x) => $x['yield'] == $yield && $x['count'] == $count && $x['quality'] == $quality && $x['reqskill'] == $reqSkill)) === null)
                return false;

            $lvData[$k]['minlevel'] = min($lvData[$k]['minlevel'], $minLevel);
            $lvData[$k]['maxlevel'] = max($lvData[$k]['maxlevel'], $maxLevel);

            $lvData[$k]['name'] = (7 - $quality) . '<' . Lang::item('quality', $quality) . ' ' . Lang::game('items') . '>';
            unset($lvData[$k]['id']);

            return true;
        };

        return $this->gathererProfessionTabBuilder('disenchanted-from', '$LANG.tab_disenchantedfrom', Loot::DISENCHANT, $lvBase, $lootKey, $skillKey, $mergeFN, $lootIds, $srcItemIds);
    }

    private function tabMilledFrom() : ?Listview
    {
        $lvBase   = ['getItemLink' => "\$function(item) { return item.id ? '?item=' + item.id : '?items&filter=minle=' + item.minlevel + ';maxle=' + item.maxlevel + ';qu=' + item.quality + ';cr=159;crs=1;crv=0' }"];
        $lootKey  = 'id';
        $skillKey = 'requiredSkillRank';
        $lootIds  = DB::World()->selectCol('SELECT DISTINCT `entry` FROM %n', Loot::MILLING);
        $mergeFN  = function(array &$lvData, int $reqSkill, int $quality, int $count, int $yield, int $minLevel, int $maxLevel) : bool
        {
            if (($k = array_find_key($lvData, fn($x) => $x['yield'] == $yield && $x['count'] == $count && $x['quality'] == $quality && $x['reqskill'] == $reqSkill)) === null)
                return false;

            $lvData[$k]['minlevel'] = min($lvData[$k]['minlevel'], $minLevel);
            $lvData[$k]['maxlevel'] = max($lvData[$k]['maxlevel'], $maxLevel);

            $lvData[$k]['name'] = (7 - $quality) . '<' . Lang::item('quality', $quality) . ' ' . Lang::game('items') . '>';
            unset($lvData[$k]['id']);

            return true;
        };

        return $this->gathererProfessionTabBuilder('milled-from', '$LANG.tab_milledfrom', Loot::MILLING, $lvBase, $lootKey, $skillKey, $mergeFN, $lootIds);
    }

    private function tabProspectedFrom() : ?Listview
    {
        $lootKey  = 'id';
        $skillKey = 'requiredSkillRank';
        $lootIds  = DB::World()->selectCol('SELECT DISTINCT `entry` FROM %n', Loot::PROSPECTING);
        $mergeFN  = function(array &$lvData, int $reqSkill, int $quality, int $count, int $yield, int $minLevel, int $maxLevel) : bool
        {
            // there shouldn't be anything to merge
            if (array_find_key($lvData, fn($x) => $x['yield'] == $yield && $x['count'] == $count && $x['quality'] == $quality && $x['reqskill'] == $reqSkill) === null)
                return false;

            return true;
        };

        return $this->gathererProfessionTabBuilder('prospected-from', '$LANG.tab_prospectedfrom', Loot::PROSPECTING, [], $lootKey, $skillKey, $mergeFN, $lootIds);
    }

    private function gathererProfessionTabBuilder(string $lvId, string $lvName, string $lootTbl, array $lvBase, string $lootKey, string $skillKey, callable $mergeFN, array $lootIds, array $srcItemIds = []) : ?Listview
    {
        $srcItems = DB::Aowow()->selectAssoc(
            'SELECT IF(COUNT(`id`) > 1, NULL, `id`) AS "id", `quality`, MIN(`itemLevel`) AS "minlevel", MAX(`itemLevel`) AS "maxlevel", %n AS "lootId", %n AS "reqskill", `name_loc0`, `name_loc2`, `name_loc3`, `name_loc4`, `name_loc6`, `name_loc8` FROM ::items WHERE `id` IN %in GROUP BY %n',
            $lootKey, $skillKey, $srcItemIds ?: $lootIds,
            ['lootId', 'quality', 'reqskill']
        );

        $lvData = [];
        $loot   = new LootByContainer($lootTbl, ...$lootIds);

        foreach ($srcItems as $item)
        {
            foreach ($loot->getRaw($item['lootId']) as $lootRow)
            {
                if (!$lootRow['content'])
                    continue;

                if ($mergeFN($lvData, max(1, $item['reqskill']), $item['quality'], $lootRow['count'], $lootRow['content'], $item['minlevel'], $item['maxlevel']))
                    continue;

                $this->extendGlobalIds(Type::ITEM, $lootRow['content']);

                $lvRow = array(
                    'minlevel' => $item['minlevel'],
                    'maxlevel' => $item['maxlevel'],
                    'quality'  => $item['quality'],
                    'count'    => $lootRow['count'],
                    'yield'    => $lootRow['content'],
                    'reqskill' => max(1, $item['reqskill'])
                );

                if ($item['id'])
                {
                    $lvRow['id']   = $item['id'];
                    $lvRow['name'] = (7 - $item['quality']) . UIText::unescapeUISequences(Util::localizedString($item, 'name'), Lang::FMT_RAW);
                }
                else
                    $lvRow['name'] = (7 - $item['quality']) . '<' . Lang::item('quality', $item['quality']) . ' ' . Lang::game('items') . '>';

                $lvData[] = $lvRow;
            }
        }

        if (!$lvData)
            return null;

        $this->extendGlobalIds(Type::ITEM, ...array_column($lvData, 'id'));

        return new Listview($lvBase + array(
            'data'            => $lvData,
            'id'              => $lvId,
            'name'            => $lvName,
            'hiddenCols'      => ['side', 'slot', 'source', 'type', 'reqlevel'],
            'extraCols'       => ['$Listview.extraCols.yield', '$Listview.extraCols.reqskill', '$Listview.extraCols.percent'],
            'sort'            => ['reqskill', 'level', '-percent', 'name'],
            '_totalCount'     => 10000,
            'computeDataFunc' => '$Listview.funcBox.initLootTable',
        ), ItemList::$brickFile);
    }


    /**********************************/
    /* recursive reagent list builder */
    /**********************************/

    private function appendReagentItem(array &$reagentResult, int $itemId, int $qty, int $mult, int $level, string $path, array $alreadyUsed, int $fromSpell = 0) : bool
    {
        if (in_array($itemId, $alreadyUsed))
            return false;

        $item = DB::Aowow()->selectRow(
           'SELECT    `name_loc0`, `name_loc2`, `name_loc3`, `name_loc4`, `name_loc6`, `name_loc8`, i.`id`, ic.`name` AS `iconString`, `quality`, `spellId1`, `spellCharges1`
            FROM      ::items i
            LEFT JOIN ::icons ic ON ic.`id` = i.`iconId`
            WHERE     i.`id` = %i',
            $itemId
        );

        if (!$item)
            return false;

        $this->extendGlobalIds(Type::ITEM, $item['id']);

        // the spell calling this is also on the item and triggering it destroys the item
        // so effectively we need one more. (see elemental particles and enchantment essences)
        if ($fromSpell && $fromSpell == $item['spellId1'] && $item['spellCharges1'] == -1)
            $qty++;

        $level++;

        $data = array(
            'path'    => $path.'.'.Type::ITEM.'-'.$item['id'],
            'level'   => $level,
            'final'   => false,
            'typeStr' => Type::getFileString(Type::ITEM),
            'icon'    => new IconElement(Type::ITEM, $item['id'], Util::localizedString($item, 'name'), $qty * $mult, '', $item['quality'], IconElement::SIZE_SMALL, align: 'right', element: 'iconlist-icon')
        );

        $idx = count($reagentResult);
        $reagentResult[] = $data;
        $alreadyUsed[]   = $item['id'];

        if (!$this->appendReagentSpell($reagentResult, $item['id'], $qty * $mult, $data['level'], $data['path'], $alreadyUsed))
            $reagentResult[$idx]['final'] = true;

        return true;
    }

    private function appendReagentSpell(array &$reagentResult, int $itemId, int $qty, int $level, string $path, array $alreadyUsed) : bool
    {
        $level++;
        // assume that tradeSpells only use the first index to create items, so this runs somewhat efficiently >.<
        $spells = DB::Aowow()->selectAssoc(
           'SELECT `reagent1`,      `reagent2`,      `reagent3`,      `reagent4`,      `reagent5`,      `reagent6`,      `reagent7`,      `reagent8`,
                   `reagentCount1`, `reagentCount2`, `reagentCount3`, `reagentCount4`, `reagentCount5`, `reagentCount6`, `reagentCount7`, `reagentCount8`,
                   `name_loc0`,     `name_loc2`,     `name_loc3`,     `name_loc4`,     `name_loc6`,     `name_loc8`,
                   `iconIdBak`,
                   s.`id` AS ARRAY_KEY, ic.`name` AS `iconString`
            FROM   ::spell s
            JOIN   ::icons ic ON s.`iconId` = ic.`id`
            WHERE  (s.`cuFlags` & %i) = 0 AND
                   (`effect1CreateItemId` = %i AND `effect1Id` = %i)',// OR
                // (`effect2CreateItemId` = %i AND `effect2Id` = %i) OR
                // (`effect3CreateItemId` = %i AND `effect3Id` = %i)',
            CUSTOM_UNAVAILABLE, $itemId, SPELL_EFFECT_CREATE_ITEM //, $itemId, SPELL_EFFECT_CREATE_ITEM, $itemId, SPELL_EFFECT_CREATE_ITEM
        );

        if (!$spells)
            return false;

        $didAppendSomething = false;
        foreach ($spells as $sId => $row)
        {
            if (in_array(-$sId, $alreadyUsed))
                continue;

            $this->extendGlobalIds(Type::SPELL, $sId);

            $data = array(
                'path'    => $path.'.'.Type::SPELL.'-'.$sId,
                'level'   => $level,
                'final'   => false,
                'typeStr' => Type::getFileString(Type::SPELL),
                'icon'    => new IconElement(Type::SPELL, $sId, Util::localizedString($row, 'name'), $qty, size: IconElement::SIZE_SMALL, align: 'right', element: 'iconlist-icon')
            );

            $reagentResult[] = $data;
            $_aU   = $alreadyUsed;
            $_aU[] = -$sId;

            $hasUnusedReagents = false;
            for ($i = 1; $i < 9; $i++)
            {
                if ($row['reagent'.$i] <= 0 || $row['reagentCount'.$i] <= 0)
                    continue;

                if ($this->appendReagentItem($reagentResult, $row['reagent'.$i], $row['reagentCount'.$i], $qty, $data['level'], $data['path'], $_aU, $sId))
                {
                    $hasUnusedReagents  = true;
                    $didAppendSomething = true;
                }
            }

            if (!$hasUnusedReagents)                        // no reagents were added, remove spell from result set
                array_pop($reagentResult);
        }

        return $didAppendSomething;
    }

    private function createReagentList() : void
    {
        $reagentResult = [];
        $enhanced      = false;
        $reagents      = $this->subject->getReagentsForCurrent();

        if (!$reagents)
            return;

        foreach ($reagents as [$iId, $num])
        {
            $relItem = $this->subject->relItems->getEntry($iId);

            $data = array(
                'path'    => Type::ITEM.'-'.$iId,           // id of the html-element
                'level'   => 0,                             // depths in array, used for indentation
                'final'   => false,
                'typeStr' => Type::getFileString(Type::ITEM),
                'icon'    => new IconElement(
                    Type::ITEM,
                    is_null($relItem) ? 0 : $iId,
                    is_null($relItem) ? 'Item #'.$iId : $this->subject->relItems->getField('name', true),
                    $num,
                    quality: $relItem['quality'] ?? 'q',
                    size: IconElement::SIZE_SMALL,
                    link: !is_null($relItem),
                    align: 'right',
                    element: 'iconlist-icon'
                )
            );

            $idx = count($reagentResult);
            $reagentResult[] = $data;

            // start with self and current original item in usedEntries (spell < 0; item > 0)
            if ($this->appendReagentSpell($reagentResult, $iId, $reagents[$iId][1], 0, $data['path'], [-$this->typeId, $iId]))
                $enhanced = true;
            else
                $reagentResult[$idx]['final'] = true;
        }

        // increment all indizes (by prepending null and removing it again)
        array_unshift($reagentResult, null);
        unset($reagentResult[0]);

        $this->reagents = [$enhanced, $reagentResult];
    }

    private function calculateEffectScaling() : array       // calculation mostly like seen in TC
    {
        if ($this->subject->getField('attributes3') & SPELL_ATTR3_NO_DONE_BONUS)
            return [0, 0, 0, 0];

        if (!$this->subject->isScalableDamagingSpell() && !$this->subject->isScalableHealingSpell())
            return [0, 0, 0, 0];

        $scaling = [0, 0, 0, 0];
        $pMask   = $this->subject->periodicEffectsMask();
        $allDoTs = true;

        for ($i = 1; $i < 4; $i++)
        {
            if (!$this->subject->getField('effect'.$i.'Id'))
                continue;

            if ($pMask & 1 << ($i - 1))
            {
                $scaling[1] = $this->subject->getField('effect'.$i.'BonusMultiplier');
                continue;
            }
            else if ($this->subject->getField('damageClass') == SPELL_DAMAGE_CLASS_MAGIC)
                $scaling[0] = $this->subject->getField('effect'.$i.'BonusMultiplier');

            $allDoTs = false;
        }

        if ($s = DB::World()->selectRow('SELECT `direct_bonus` AS "0", `dot_bonus` AS "1", `ap_bonus` AS "2", `ap_dot_bonus` AS "3" FROM spell_bonus_data WHERE `entry` = %i', $this->firstRank))
            $scaling = $s;

        if (!in_array($this->subject->getField('typeCat'), [-2, -3, -7, 7]) || $this->subject->getField('damageClass') == SPELL_DAMAGE_CLASS_NONE)
            return array_map(fn($x) => $x < 0 ? 0 : $x, $scaling);

        foreach ($scaling as $k => $v)
        {
            // recalculate if spell_bonus_data says so
            if ($v != -1)
                continue;

            // no known calculation for physical abilities
            if (in_array($k, [2, 3]))                       // [direct AP, DoT AP]
                continue;

            // dont use spellPower to scale physical Abilities
            if ($this->subject->getField('schoolMask') == (1 << SPELL_SCHOOL_NORMAL) && in_array($k, [0, 1]))
                continue;

            $isDOT = false;
            if (in_array($k, [1, 3]))                       // [DoT SP, DoT AP]
            {
                if ($pMask)
                    $isDOT = true;
                else
                    continue;
            }
            else if ($allDoTs)                              // if all used effects are periodic, dont calculate direct component
                continue;

            // damage over time spells bonus calculation
            $dotFactor = 1.0;
            if ($isDOT)
            {
                $dotDuration = $this->subject->getField('duration');
                // 200% limit
                if ($dotDuration > 0)
                {
                    if ($dotDuration > 30000)
                        $dotDuration = 30000;
                    if (!$this->subject->isChanneledSpell())
                        $dotFactor = $dotDuration / 15000;
                }
            }

            // distribute damage over multiple effects, reduce by AoE
            $castingTime = $this->subject->getCastingTimeForBonus($isDOT);

            // 50% for damage and healing spells for leech spells from damage bonus and 0% from healing
            for ($j = 1; $j < 4; ++$j)
            {
                if ($this->subject->getField('effectId'.$j) == SPELL_EFFECT_HEALTH_LEECH || $this->subject->getField('effect'.$j.'AuraId') == SPELL_AURA_PERIODIC_LEECH)
                {
                    $castingTime /= 2;
                    break;
                }
            }

            if ($this->subject->isScalableHealingSpell())
                $castingTime *= 1.88;

            // SPELL_SCHOOL_MASK_NORMAL
            if ($this->subject->getField('schoolMask') != (1 << SPELL_SCHOOL_NORMAL))
                $scaling[$k] = ($castingTime / 3500.0) * $dotFactor;
            else
                $scaling[$k] = 0;                           // would be 1 ($dotFactor), but we dont want it to be displayed
        }

        return array_map(fn($x) => $x < 0 ? 0 : $x, $scaling);
    }

    private function createRequiredItems() : void
    {
        // parse itemClass & itemSubClassMask
        $class    = $this->subject->getField('equippedItemClass');
        $subClass = $this->subject->getField('equippedItemSubClassMask');
        $invType  = $this->subject->getField('equippedItemInventoryTypeMask');

        if ($class <= 0)
            return;

        $tip  = 'Class: '.$class.'<br />SubClass: '.Util::asHex($subClass);
        $text = Lang::getRequiredItems($class, $subClass, false);

        if ($invType)
        {
            // remap some duplicated strings            'Off Hand' and 'Shield' are never used simultaneously
            if ($invType & (1 << INVTYPE_ROBE))         // Robe => Chest
            {
                $invType &= ~(1 << INVTYPE_ROBE);
                $invType |=  (1 << INVTYPE_CHEST);
            }

            if ($invType & (1 << INVTYPE_RANGEDRIGHT))  // Ranged2 => Ranged
            {
                $invType &= ~(1 << INVTYPE_RANGEDRIGHT);
                $invType |=  (1 << INVTYPE_RANGED);
            }

            $tip .= '<br />'.Lang::item('slot').Util::asHex($invType);
            if ($_ = array_filter(array_intersect_key(Lang::item('inventoryType'), Util::mask2bits($invType))))
                $text .= ' '.Lang::spell('_inSlot').Lang::concat($_, Lang::CONCAT_NONE);
        }

        $this->items = $this->fmtStaffTip($text, $tip);
    }

    private function createEffects() : void
    {
        // proc data .. maybe use more information..?
        if (!($procData = DB::World()->selectRow('SELECT IF(`ProcsPerMinute` > 0, -`ProcsPerMinute`, `Chance`) AS "chance", `Cooldown` AS "cooldown" FROM `spell_proc` WHERE ABS(`SpellId`) = %i', $this->firstRank)))
            $procData['chance'] = $procData['cooldown'] = 0;

        $effects  = [];
        $spellIdx = array_unique(array_merge($this->subject->canTriggerSpell(), $this->subject->canTeachSpell()));
        $itemIdx  = $this->subject->canCreateItem();
        $perfItem = DB::World()->selectRow('SELECT `perfectItemType` AS "itemId", `requiredSpecialization` AS "reqSpellId", `perfectCreateChance` AS "chance" FROM skill_perfect_item_template WHERE `spellId` = %i', $this->typeId);
        $scaling  = $this->calculateEffectScaling();

        // Iterate through all effects:
        for ($i = 1; $i < 4; $i++)
        {
            if ($this->subject->getField('effect'.$i.'Id') <= 0)
                continue;

            $effId   = $this->subject->getField('effect'.$i.'Id');
            $effMV   = $this->subject->getField('effect'.$i.'MiscValue');
            $effMVB  = $this->subject->getField('effect'.$i.'MiscValueB');
            $effRPPL = $this->subject->getField('effect'.$i.'RealPointsPerLevel');
            $effPPCP = $this->subject->getField('effect'.$i.'PointsPerComboPoint');
            $effAura = $this->subject->getField('effect'.$i.'AuraId');

            [$effMin, $effMax] = $this->subject->getEffectAmount($i);

            /* Effect Format
             *
             * EffectName<: AuraName>< (effMV)>< [effMVB]>
             * Value: A<, plus y per level>
             * Radius: Byd
             * Interval: Cms
             * Mechanic: D
             * Proc Chance: E% || (E procs per minute)
             * Cooldown: Fs
             * < formated markup >
             * < iconlist >
             * < icon >
             */

            $_nameEffect = $_nameAura = $_nameMV = $_nameMVB = $_markup = '';
            $_icon = $_perfItem = $_footer = [];

            // Icons:
            // .. from item
            if (in_array($i, $itemIdx))
            {
                if ($itemId = $this->subject->getField('effect'.$i.'CreateItemId'))
                {
                    $itemEntry = $this->subject->relItems->getEntry($itemId);

                    $_icon = new IconElement(
                        Type::ITEM,
                        $itemId,
                        $itemEntry ? $this->subject->relItems->getField('name', true) : Util::ucFirst(Lang::game('item')).' #'.$itemId,
                        Util::createNumRange($effMin, $effMax, '-'),
                        quality: $itemEntry ? $this->subject->relItems->getField('quality') : '',
                        link: !empty($itemEntry)
                    );
                }

                // perfect Items
                if ($perfItem && $this->subject->relItems->getEntry($perfItem['itemId']))
                {
                    $cndSpell = new SpellList(array(['id', $perfItem['reqSpellId']]));
                    if (!$cndSpell->error)
                    {
                        $_perfItem = array(
                            'spellId'   => $cndSpell->id,
                            'spellName' => $cndSpell->getField('name', true),
                            'icon'      => $cndSpell->getField('iconString'),
                            'chance'    => $perfItem['chance'],
                            'item'      => new IconElement(
                                Type::ITEM,
                                $perfItem['itemId'],
                                $this->subject->relItems->getField('name', true),
                                quality: $this->subject->relItems->getField('quality')
                            )
                        );
                    }
                }
                else if ($extraItem = DB::World()->selectRow('SELECT * FROM skill_extra_item_template WHERE `spellid` = %i', $this->typeId))
                {
                    $cndSpell = new SpellList(array(['id', $extraItem['requiredSpecialization']]));
                    if (!$cndSpell->error)
                    {
                        $_perfItem = array(
                            'spellId'   => $cndSpell->id,
                            'spellName' => $cndSpell->getField('name', true),
                            'icon'      => $cndSpell->getField('iconString'),
                            'chance'    => $extraItem['additionalCreateChance'],
                            'item'      => new IconElement(
                                Type::ITEM,
                                $this->subject->relItems->id,
                                $this->subject->relItems->getField('name', true),
                                num: '+'.Util::createNumRange($effMin, $effMax * $extraItem['additionalMaxNum'], '-'),
                                quality: $this->subject->relItems->getField('quality')
                            )
                        );
                    }
                }
            }
            // .. from spell
            else if (in_array($i, $spellIdx) || $effId == SPELL_EFFECT_UNLEARN_SPECIALIZATION)
            {
                if ($effId == SPELL_EFFECT_TITAN_GRIP)
                {
                    $triggeredSpell = $effMV;
                    $effMV = 0;                             // prevent default display
                }
                else
                    $triggeredSpell = $this->subject->getField('effect'.$i.'TriggerSpell');

                if ($triggeredSpell > 0)                    // Dummy Auras are probably scripted
                {
                    $trig = new SpellList(array(['s.id', (int)$triggeredSpell]));

                    $_icon = new IconElement(
                        Type::SPELL,
                        $triggeredSpell,
                        $trig->error ? Util::ucFirst(Lang::game('spell')).' #'.$triggeredSpell : $trig->getField('name', true),
                        link: !$trig->error
                    );

                    $this->extendGlobalData($trig->getJSGlobals(GLOBALINFO_SELF | GLOBALINFO_RELATED));
                }
            }

            // Effect Name
            if ($_ = Lang::spell('effects', $effId))
                $_nameEffect = '<a href="?spells&filter=cr=109;crs='.$effId.';crv=0">'.$this->fmtStaffTip($_, 'EffectId: '.$effId).'</a>';
            else
                $_nameEffect = Lang::spell('unkEffect', [$effId]);

            // Effect Aura Name
            if ($effAura > 0 && in_array($effId, SpellList::EFFECTS_APPLY_AURA))
            {
                if ($effAura > 0 && ($_ = Lang::spell('auras', $effAura)))
                    $_nameAura = '<a href="?spells&filter=cr=29;crs='.$effAura.';crv=0">'.$this->fmtStaffTip($_, 'AuraId: '.$effAura).'</a>';
                else if ($effAura > 0)
                    $_nameAura = Lang::spell('unkAura', [$effAura]);
            }

            if ($_nameAura)
            {
                [$_nameMV, $_nameMVB, $_markup, $_footer['value']] = (match($effAura)
                {
                    SPELL_AURA_MOD_SHAPESHIFT
                        => $this->effectMVStance(...),
                    SPELL_AURA_EFFECT_IMMUNITY
                        => $this->effectMVEffect(...),
                    SPELL_AURA_STATE_IMMUNITY
                        => $this->effectMVAura(...),
                    SPELL_AURA_FORCE_REACTION,                              SPELL_AURA_MOD_FACTION_REPUTATION_GAIN,                 SPELL_AURA_MOD_FACTION
                        => $this->effectMVFaction(...),
                    SPELL_AURA_TRACK_CREATURES
                        => $this->effectMVCreatureType(...),
                    SPELL_AURA_MECHANIC_IMMUNITY_MASK
                        => $this->effectMVSpellMechanicMask(...),
                    SPELL_AURA_IGNORE_COMBAT_RESULT,                        SPELL_AURA_MOD_COMBAT_RESULT_CHANCE
                        => $this->effectMVCombatResult(...),
                    SPELL_AURA_SCREEN_EFFECT
                        => $this->effectMvScreenEffect(...),
                    SPELL_AURA_OVERRIDE_SPELLS
                        => $this->effectMvOverrideSpells(...),
                    SPELL_AURA_MOD_DAMAGE_DONE_VERSUS,                      SPELL_AURA_MOD_DAMAGE_DONE_CREATURE,                    SPELL_AURA_MOD_MELEE_ATTACK_POWER_VERSUS,               SPELL_AURA_MOD_RANGED_ATTACK_POWER_VERSUS,
                    SPELL_AURA_MOD_FLAT_SPELL_DAMAGE_VERSUS
                        => $this->effectMVCreatureTypeMask(...),
                    SPELL_AURA_MOD_RATING_FROM_STAT,                        SPELL_AURA_MOD_RATING
                        => $this->effectMVCombatRating(...),
                    SPELL_AURA_ADD_FLAT_MODIFIER,                           SPELL_AURA_ADD_PCT_MODIFIER
                        => $this->effectMVSpellMod(...),
                    SPELL_AURA_CONVERT_RUNE
                        => $this->effectConvertRune(...),
                    SPELL_AURA_MOD_MECHANIC_DAMAGE_TAKEN_PERCENT,           SPELL_AURA_MOD_MECHANIC_RESISTANCE,                     SPELL_AURA_MECHANIC_DURATION_MOD,                       SPELL_AURA_MECHANIC_DURATION_MOD_NOT_STACK,
                    SPELL_AURA_MOD_DAMAGE_DONE_FOR_MECHANIC,                SPELL_AURA_MECHANIC_IMMUNITY
                        => $this->effectMVSpellMechanic(...),
                    SPELL_AURA_MOD_LANGUAGE,                                SPELL_AURA_COMPREHEND_LANGUAGE
                        => $this->effectMVLanguage(...),
                    SPELL_AURA_MOD_INVISIBILITY,                            SPELL_AURA_MOD_INVISIBILITY_DETECT
                        => $this->effectMVInvisType(...),
                    SPELL_AURA_MOD_STEALTH_DETECT
                        => $this->effectMVStealthType(...),
                    SPELL_AURA_MOD_DEBUFF_RESISTANCE,                       SPELL_AURA_MOD_AURA_DURATION_BY_DISPEL,                 SPELL_AURA_MOD_AURA_DURATION_BY_DISPEL_NOT_STACK,       SPELL_AURA_DISPEL_IMMUNITY
                        => $this->effectMVDispelType(...),
                    SPELL_AURA_MOD_SKILL,                                   SPELL_AURA_MOD_SKILL_TALENT
                        => $this->effectMVSkill(...),
                    SPELL_AURA_MOD_SPELL_DAMAGE_OF_STAT_PERCENT,            SPELL_AURA_MOD_RESISTANCE_OF_STAT_PERCENT,              SPELL_AURA_SPLIT_DAMAGE_PCT,                            SPELL_AURA_MOD_RESISTANCE_PCT,
                    SPELL_AURA_MOD_HEALING_PCT,                             SPELL_AURA_MOD_BASE_RESISTANCE_PCT,                     SPELL_AURA_MOD_INCREASES_SPELL_PCT_TO_HIT,              SPELL_AURA_MOD_HOT_PCT,
                    SPELL_AURA_SHARE_DAMAGE_PCT,                            SPELL_AURA_MOD_THREAT,                                  SPELL_AURA_MOD_DAMAGE_PERCENT_DONE,                     SPELL_AURA_MOD_DAMAGE_PERCENT_TAKEN,
                    SPELL_AURA_MOD_HEALING_DONE_PERCENT,                    SPELL_AURA_MOD_WEAPON_CRIT_PERCENT,                     SPELL_AURA_MOD_CRITICAL_HEALING_AMOUNT,                 SPELL_AURA_MOD_SPELL_CRIT_CHANCE_SCHOOL,
                    SPELL_AURA_REFLECT_SPELLS_SCHOOL,                       SPELL_AURA_REDUCE_PUSHBACK,                             SPELL_AURA_MOD_CRIT_DAMAGE_BONUS,                       SPELL_AURA_MOD_ATTACKER_SPELL_HIT_CHANCE,
                    SPELL_AURA_MOD_TARGET_ABSORB_SCHOOL,                    SPELL_AURA_MOD_TARGET_ABILITY_ABSORB_SCHOOL,            SPELL_AURA_MOD_AOE_DAMAGE_AVOIDANCE,                    SPELL_AURA_MOD_DAMAGE_FROM_CASTER,
                    SPELL_AURA_MOD_CREATURE_AOE_DAMAGE_AVOIDANCE,           SPELL_AURA_MOD_SPELL_DAMAGE_OF_ATTACK_POWER,            SPELL_AURA_MOD_SPELL_HEALING_OF_ATTACK_POWER,           SPELL_AURA_MOD_SPELL_DAMAGE_FROM_HEALING,
                    SPELL_AURA_MOD_ATTACKER_SPELL_CRIT_CHANCE,              SPELL_AURA_MOD_CRITICAL_THREAT,                         SPELL_AURA_MOD_SCHOOL_CRIT_DMG_TAKEN,                   SPELL_AURA_SCHOOL_ABSORB,
                    SPELL_AURA_MOD_DAMAGE_DONE,                             SPELL_AURA_MOD_DAMAGE_TAKEN,                            SPELL_AURA_MOD_RESISTANCE,                              SPELL_AURA_SCHOOL_IMMUNITY,
                    SPELL_AURA_DAMAGE_IMMUNITY,                             SPELL_AURA_MOD_BASE_RESISTANCE,                         SPELL_AURA_MANA_SHIELD,                                 SPELL_AURA_MOD_HEALING,
                    SPELL_AURA_MOD_TARGET_RESISTANCE,                       SPELL_AURA_MOD_HEALING_DONE,                            SPELL_AURA_MOD_RESISTANCE_EXCLUSIVE,                    SPELL_AURA_MOD_IMMUNE_AURA_APPLY_SCHOOL,
                    SPELL_AURA_MOD_IGNORE_TARGET_RESIST,                    SPELL_AURA_MOD_ATTACK_POWER_OF_ARMOR,                   SPELL_AURA_SCHOOL_HEAL_ABSORB,                          SPELL_AURA_SPLIT_DAMAGE_FLAT
                        => $this->effectMVSpellSchool(...),
                    SPELL_AURA_MOD_POWER_COST_SCHOOL_PCT,                   SPELL_AURA_MOD_POWER_COST_SCHOOL
                        => $this->effectMVSpellSchoolMVBPowerType(...),
                    SPELL_AURA_PREVENT_REGENERATE_POWER
                        => $this->effectPreventPowerRegen(...),
                    SPELL_AURA_CONTROL_VEHICLE
                        => $this->effectVehicleSeat(...),
                    SPELL_AURA_MOD_PERCENT_STAT,                            SPELL_AURA_MOD_TOTAL_STAT_PERCENTAGE,                   SPELL_AURA_MOD_SPELL_HEALING_OF_STAT_PERCENT,           SPELL_AURA_MOD_RANGED_ATTACK_POWER_OF_STAT_PERCENT,
                    SPELL_AURA_MOD_ATTACK_POWER_OF_STAT_PERCENT,            SPELL_AURA_MOD_MANA_REGEN_FROM_STAT,                    SPELL_AURA_MOD_STAT
                        => $this->effectMVStatistic(...),
                    SPELL_AURA_MOD_DAMAGE_DONE_VERSUS_AURASTATE
                        => $this->effectMVAurastate(...),
                    SPELL_AURA_TRACK_RESOURCES
                        => $this->effectMVLockType(...),
                    SPELL_AURA_MOD_POWER_REGEN_PERCENT,                     SPELL_AURA_MOD_INCREASE_ENERGY_PERCENT,                 SPELL_AURA_OBS_MOD_POWER,                               SPELL_AURA_PERIODIC_ENERGIZE,
                    SPELL_AURA_MOD_INCREASE_ENERGY,                         SPELL_AURA_MOD_POWER_REGEN,                             SPELL_AURA_POWER_BURN
                        => $this->effectMVPowerType(...),
                    SPELL_AURA_MOUNTED,                                     SPELL_AURA_TRANSFORM,                                   SPELL_AURA_CHANGE_MODEL_FOR_ALL_HUMANOIDS,              SPELL_AURA_X_RAY,
                    SPELL_AURA_MOD_FAKE_INEBRIATE
                        => $this->effectMVCreature(...),
                    SPELL_AURA_PHASE
                        => fn() => [$this->fmtStaffTip(Util::asHex($effMV), 'MiscValue: '.$effMV), null, null, null],
                 // value is the speed cap in yards per second (7 = base run speed)
                    SPELL_AURA_USE_NORMAL_MOVEMENT_SPEED
                        => fn() => [null, null, null, [$effMin, $effMax, null, round(100 * $effMax / 7, 1).'%']],
                 // flat seconds on the caster's own spells' cooldowns
                    SPELL_AURA_MOD_COOLDOWN
                        => fn() => [null, null, null, [$effMin, $effMax, fn($x) => round($x, 3).' '.Lang::timeUnits('ab', 6), null]],
                 // yards of fall height ignored (Player::HandleFall)       yards, added to the aggro radius
                    SPELL_AURA_SAFE_FALL,                                   SPELL_AURA_MOD_DETECT_RANGE,                            SPELL_AURA_MOD_DETECTED_RANGE
                        => fn() => [null, null, null, [$effMin, $effMax, '%s'.Lang::spell('_distUnit'), null]],
                    SPELL_AURA_MOD_REGEN
                        => fn() => [null, null, null, [$effMin, $effMax, Lang::spell('_regenPer5Sec', POWER_HEALTH), null]],
                 // the value caps the target level (Spell::CheckCast)
                    SPELL_AURA_MOD_POSSESS,                                 SPELL_AURA_MOD_CHARM,                                   SPELL_AURA_AOE_CHARM
                        => fn() => [null, null, null, [$effMin, $effMax, null, Lang::spell('_maxTargetLevel')]],
                    SPELL_AURA_MOD_HEALTH_REGEN_PERCENT,                    SPELL_AURA_OBS_MOD_HEALTH,                              SPELL_AURA_MOD_INCREASE_HEALTH_PERCENT,                 SPELL_AURA_MOD_ARMOR_PENETRATION_PCT,
                    SPELL_AURA_MOD_SCALE,                                   SPELL_AURA_MOD_SCALE_2,                                 SPELL_AURA_MOD_SPEED_ALWAYS,                            SPELL_AURA_MOD_SPEED_SLOW_ALL,
                    SPELL_AURA_MOD_SPEED_NOT_STACK,                         SPELL_AURA_MOD_INCREASE_SPEED,                          SPELL_AURA_MOD_INCREASE_MOUNTED_SPEED,                  SPELL_AURA_MOD_MOUNTED_SPEED_ALWAYS,
                    SPELL_AURA_MOD_MOUNTED_SPEED_NOT_STACK,                 SPELL_AURA_MOD_INCREASE_VEHICLE_FLIGHT_SPEED,           SPELL_AURA_MOD_INCREASE_MOUNTED_FLIGHT_SPEED,           SPELL_AURA_MOD_INCREASE_FLIGHT_SPEED,
                    SPELL_AURA_MOD_MOUNTED_FLIGHT_SPEED_ALWAYS,             SPELL_AURA_MOD_VEHICLE_SPEED_ALWAYS,                    SPELL_AURA_MOD_FLIGHT_SPEED_NOT_STACK,                  SPELL_AURA_MOD_DECREASE_SPEED,
                    SPELL_AURA_MOD_INCREASE_SWIM_SPEED,                     SPELL_AURA_MOD_PARRY_PERCENT,                           SPELL_AURA_MOD_DODGE_PERCENT,                           SPELL_AURA_MOD_BLOCK_PERCENT,
                    SPELL_AURA_MOD_BLOCK_CRIT_CHANCE,                       SPELL_AURA_MOD_HIT_CHANCE,                              SPELL_AURA_MOD_CRIT_PCT,                                SPELL_AURA_MOD_SPELL_HIT_CHANCE,
                    SPELL_AURA_MOD_SPELL_CRIT_CHANCE,                       SPELL_AURA_MOD_MELEE_RANGED_HASTE,                      SPELL_AURA_MOD_CASTING_SPEED_NOT_STACK,                 SPELL_AURA_MOD_REGEN_DURING_COMBAT,
                    SPELL_AURA_MOD_MANA_REGEN_INTERRUPT,                    SPELL_AURA_MOD_MELEE_HASTE,                             SPELL_AURA_MOD_RANGED_HASTE,                            SPELL_AURA_MOD_RANGED_AMMO_HASTE,
                    SPELL_AURA_HASTE_SPELLS,                                SPELL_AURA_HASTE_RANGED,                                SPELL_AURA_MOD_ATTACK_POWER_PCT,                        SPELL_AURA_MOD_RANGED_ATTACK_POWER_PCT,
                    SPELL_AURA_MOD_WATER_BREATHING,                         SPELL_AURA_MOD_SHIELD_BLOCKVALUE_PCT,                   SPELL_AURA_PERIODIC_DAMAGE_PERCENT,                     SPELL_AURA_MOD_RANGED_DAMAGE_TAKEN_PCT,
                    SPELL_AURA_MOD_MELEE_DAMAGE_TAKEN_PCT,                  SPELL_AURA_MOD_OFFHAND_DAMAGE_PCT,                      SPELL_AURA_MOD_CRIT_PERCENT_VERSUS,                     SPELL_AURA_MOD_BASE_HEALTH_PCT,
                    SPELL_AURA_MOD_XP_PCT,                                  SPELL_AURA_MOD_XP_QUEST_PCT,                            SPELL_AURA_MOD_HONOR_GAIN_PCT,                          SPELL_AURA_MOD_ATTACKSPEED,
                    SPELL_AURA_MELEE_SLOW,                                  SPELL_AURA_REFLECT_SPELLS,                              SPELL_AURA_ADD_CASTER_HIT_TRIGGER,                      SPELL_AURA_DEFLECT_SPELLS,
                    SPELL_AURA_MOD_REPUTATION_GAIN,                         SPELL_AURA_MOD_ATTACKER_MELEE_HIT_CHANCE,               SPELL_AURA_MOD_ATTACKER_RANGED_HIT_CHANCE,              SPELL_AURA_MOD_ATTACKER_MELEE_CRIT_CHANCE,
                    SPELL_AURA_MOD_ATTACKER_RANGED_CRIT_CHANCE,             SPELL_AURA_MOD_ATTACKER_SPELL_AND_WEAPON_CRIT_CHANCE,   SPELL_AURA_MOD_ATTACKER_MELEE_CRIT_DAMAGE,              SPELL_AURA_MOD_ATTACKER_RANGED_CRIT_DAMAGE,
                    SPELL_AURA_MOD_RAGE_FROM_DAMAGE_DEALT,                  SPELL_AURA_MOD_DISPEL_RESIST,                           SPELL_AURA_MOD_ENEMY_DODGE,                             SPELL_AURA_MOD_HEALING_RECEIVED,
                    SPELL_AURA_MOD_MINIMUM_SPEED,                           SPELL_AURA_PET_DAMAGE_MULTI
                        => fn() => [null, null, null, [$effMin, $effMax, '%s%%', null]],
                    default
                        => fn() => null
                })(-$effAura, $effMin, $effMax, $effMV, $effMVB);
            }
            else
            {
                [$_nameMV, $_nameMVB, $_markup, $_footer['value']] = (match($effId)
                {
                    SPELL_EFFECT_SELF_RESURRECT,                            SPELL_EFFECT_RESURRECT_NEW,                             SPELL_EFFECT_RESURRECT
                        => $this->effectResurrect(...),
                    SPELL_EFFECT_ADD_HONOR
                        => $this->effectAddHonorPoints(...),
                    SPELL_EFFECT_CAST_BUTTON
                        => $this->effectTotemSlots(...),
                    SPELL_EFFECT_JUMP,                                      SPELL_EFFECT_JUMP_DEST
                        => $this->effectJumpHeight(...),
                    SPELL_EFFECT_KNOCK_BACK,                                SPELL_EFFECT_KNOCK_BACK_DEST,                           SPELL_EFFECT_LEAP_BACK,                                 SPELL_EFFECT_PULL_TOWARDS,
                    SPELL_EFFECT_PULL_TOWARDS_DEST
                        => $this->effectJumpDist(...),
                    SPELL_EFFECT_SEND_TAXI
                        => $this->effectMVTaxiPath(...),
                    SPELL_EFFECT_DISCOVER_TAXI
                        => $this->effectMVTaxiNode(...),
                    SPELL_EFFECT_DURABILITY_DAMAGE_PCT,                     SPELL_EFFECT_DURABILITY_DAMAGE
                        => $this->effectMVDurabilityDamage(...),
                    SPELL_EFFECT_GAMEOBJECT_SET_DESTRUCTION_STATE
                        => $this->effectMVDestructibleState(...),
                    SPELL_EFFECT_SKINNING
                        => $this->effectMVSkinning(...),
                    SPELL_EFFECT_DISPEL_MECHANIC
                        => $this->effectMVSpellMechanic(...),
                    SPELL_EFFECT_PLAY_SOUND,                                SPELL_EFFECT_PLAY_MUSIC
                        => $this->effectMVSound(...),
                    SPELL_EFFECT_APPLY_GLYPH
                        => $this->effectMVGlyphProperties(...),
                    SPELL_EFFECT_REPUTATION
                        => $this->effectMVFaction(...),
                    SPELL_EFFECT_SKILL_STEP,                                SPELL_EFFECT_SKILL
                        => $this->effectMVSkill(...),
                    SPELL_EFFECT_ENERGIZE_PCT,                              SPELL_EFFECT_POWER_DRAIN,                               SPELL_EFFECT_ENERGIZE,                                  SPELL_EFFECT_POWER_BURN
                        => $this->effectMVPowerType(...),
                    SPELL_EFFECT_BIND
                        => $this->effectMVZone(...),
                    SPELL_EFFECT_QUEST_COMPLETE,                            SPELL_EFFECT_CLEAR_QUEST,                               SPELL_EFFECT_QUEST_FAIL,                                SPELL_EFFECT_QUEST_START
                        => $this->effectMVQuest(...),
                    SPELL_EFFECT_SUMMON_PET,                                SPELL_EFFECT_SUMMON,                                    SPELL_EFFECT_SUMMON_DEMON,                              SPELL_EFFECT_KILL_CREDIT,
                    SPELL_EFFECT_KILL_CREDIT2,                              SPELL_EFFECT_CREATE_TAMED_PET
                        => $this->effectMVCreature(...),
                    SPELL_EFFECT_ENCHANT_ITEM,                              SPELL_EFFECT_ENCHANT_ITEM_TEMPORARY,                    SPELL_EFFECT_ENCHANT_HELD_ITEM,                         SPELL_EFFECT_ENCHANT_ITEM_PRISMATIC
                        => $this->effectMVEnchantment(...),
                    SPELL_EFFECT_TRANS_DOOR,                                SPELL_EFFECT_SUMMON_OBJECT_WILD,                        SPELL_EFFECT_SUMMON_OBJECT_SLOT1,                       SPELL_EFFECT_SUMMON_OBJECT_SLOT2,
                    SPELL_EFFECT_SUMMON_OBJECT_SLOT3,                       SPELL_EFFECT_SUMMON_OBJECT_SLOT4,                       SPELL_EFFECT_DUEL
                        => $this->effectMVGameobject(...),
                        SPELL_EFFECT_OPEN_LOCK
                        => $this->effectMVLockType(...),
                    SPELL_EFFECT_DISPEL,                                    SPELL_EFFECT_STEAL_BENEFICIAL_BUFF
                        => $this->effectMVDispelType(...),
                    SPELL_EFFECT_LANGUAGE
                        => $this->effectMVLanguage(...),
                    SPELL_EFFECT_ACTIVATE_OBJECT
                        => $this->effectMVObjectAction(...),
                    SPELL_EFFECT_ACTIVATE_RUNE
                        => $this->effectMVRunes(...),
                 // (MoveDistract(damage * IN_MILLISECONDS))
                    SPELL_EFFECT_DISTRACT
                        => fn() => [null, null, null, [$effMin, $effMax, fn($x) => round($x, 3).' '.Lang::timeUnits('ab', 6), null]],
                    SPELL_EFFECT_SPIRIT_HEAL,                               SPELL_EFFECT_WEAPON_PERCENT_DAMAGE,                     SPELL_EFFECT_MODIFY_THREAT_PERCENT,                     SPELL_EFFECT_REDIRECT_THREAT,
                    SPELL_EFFECT_HEAL_PCT,                                  SPELL_EFFECT_RESURRECT_PET
                        => fn() => [null, null, null, [$effMin, $effMax, '%s%%', null]],
                    default
                        => fn() => null
                })($effId, $effMin, $effMax, $effMV, $effMVB);
            }

            // small text under effect name and resolved links .. order of adding to _footer determines order of output.
            // keys are just for editing on a per-effect basis

            // cases where we dont want 'Value' to be displayed [min, max, valFmtOrFmtFn, suffix]
            if (!in_array($i, $itemIdx) && ($effMin || $effMax))
                $_footer['value'] ??= [$effMin, $effMax, null, null];

            if ($this->subject->getField('effect'.$i.'RadiusMax') > 0)
                $_footer['radius'] ??= Lang::spell('_radius').$this->subject->getField('effect'.$i.'RadiusMax').' '.Lang::spell('_distUnit');

            if ($this->subject->getField('effect'.$i.'Periode') > 0)
                $_footer['interval'] ??= Lang::spell('_interval').DateTime::formatTimeElapsedFloat($this->subject->getField('effect'.$i.'Periode'));

            if ($_ = $this->subject->getField('effect'.$i.'Mechanic'))
                $_footer['mechanic'] ??= Lang::game('mechanic').Lang::main('colon').Lang::game('me', $_);

            if (in_array($i, $this->subject->canTriggerSpell()) && $procData['chance'] && $procData['chance'] < 100)
            {
                $_footer['proc'] ??= $procData['chance'] < 0 ? Lang::spell('ppm', [-$procData['chance']]) : Lang::spell('procChance', [$procData['chance']]);
                if ($procData['cooldown'])
                    $_footer['procCD'] ??= Lang::game('cooldown', [DateTime::formatTimeElapsed($procData['cooldown'])]);
            }

            if (!empty($_footer['value'][1]))
            {
                [$min, $max, $valFmt, $suffix] = $_footer['value'];

                if (!is_callable($valFmt))
                    $valFmt = fn($v) => sprintf($valFmt ?: '%s', $v);

                $buffer = Lang::spell('_value').Lang::main('colon');
                if ($min && $max && $min != $max)
                    $buffer .= Lang::spell('pointsSpread', [$valFmt($min), $valFmt($max)]);
                else
                    $buffer .= $valFmt($min ?: $max);

                if ($effRPPL != 0)
                    $buffer .= Lang::spell('costPerLevel', [$valFmt($effRPPL)]);
                if ($effPPCP != 0)
                    $buffer .= Lang::spell('pointsPerCP', [$valFmt($effPPCP)]);
                if ($suffix)
                    $buffer .= Lang::main('parensFmt', ['', $suffix]);

                if (in_array($effId, SpellList::EFFECTS_SCALING_DAMAGE) || in_array($effId, SpellList::EFFECTS_SCALING_HEAL))
                {
                    if ($scaling[2])
                        $buffer .= Lang::spell('apMod', [$scaling[2]]);
                    if ($scaling[0])
                        $buffer .= Lang::spell('spMod', [$scaling[0]]);
                }
                if (in_array($effAura, SpellList::AURAS_SCALING_DAMAGE) || in_array($effAura, SpellList::AURAS_SCALING_HEAL))
                {
                    if ($scaling[3])
                        $buffer .= Lang::spell('apMod', [$scaling[3]]);
                    if ($scaling[1])
                        $buffer .= Lang::spell('spMod', [$scaling[1]]);
                }

                $_footer['value'] = $buffer;
            }
            else
                unset($_footer['value']);

            $_header = $_nameEffect;

            if ($_nameAura)
                $_header .= Lang::main('colon').$_nameAura;

            if ($_nameMV || $effMV)
                $_header = Lang::main('parensFmt', [$_header, $_nameMV ?: $effMV]);

            if ($_nameMVB || $effMVB)
                $_header .=  ' ['.($_nameMVB ?: $effMVB).']';

            $effects[$i] = array(
                'icon'        => $_icon,
                'perfectItem' => $_perfItem,
                'name'        => $_header,
                'footer'      => $_footer,
                'markup'      => $_markup,
                'modifies'    => []                         // may be set later
            );
        }

        $this->effects = $effects;
    }

    private function createAttributesList() : void
    {
        $list = [];
        for ($i = 0; $i < 8; $i++)
        {
            $attributes = $this->subject->getField('attributes'.$i);
            for ($j = 1; $j <= (1 << 31); $j <<= 1)
            {
                if (!($attributes & $j))
                    continue;

                $listItem = Lang::spell('attributes'.$i, $j);
                if (!$listItem && User::isInGroup(U_GROUP_STAFF))
                    $listItem = '<span class="q0">Unknown SpellAttribute'.$i.': '.Util::asHex($j).'</span>';
                else if (!$listItem)
                    continue;

                if ($crId = (SpellListFilter::$attributesFilter[$i][$j] ?? 0))
                    $listItem = sprintf('<a href="?spells&filter=cr=%2$d;crs=%3$d;crv=0">%1$s</a>', $listItem, abs($crId), $crId > 0 ? 1 : 2);

                $list[] = $this->fmtStaffTip($listItem, 'Attributes'.$i.': '.Util::asHex($j));
            }
        }

        if ($customAttr = DB::World()->selectCell('SELECT `attributes` FROM spell_custom_attr WHERE `entry` = %i', $this->typeId))
        {
            if ($list)
                $list[] = null;                             // add <hr> between lists

            for ($j = 1; $j <= (1 << 31); $j <<= 1)
            {
                if (!($customAttr & $j))
                    continue;

                $listItem = Lang::spell('attributesCu', $j);
                if (!$listItem && User::isInGroup(U_GROUP_STAFF))
                    $listItem = '<span class="q0">Unknown CustomAttribute: '.Util::asHex($j).'</span>';
                else if (!$listItem)
                    continue;

                $list[] = $this->fmtStaffTip($listItem, 'AttributesCu: '.Util::asHex($j));
            }
        }

        $this->attributes = $list;
    }

    private function createSpellSchool() : void
    {
        $schools = $this->subject->getField('schoolMask');
        if (!($text = Lang::getMagicSchools($schools)))
            return;

        $sc = implode(':', Util::mask2bits($schools));

        $this->school = $this->fmtStaffTip('<a href="?spells&filter=sc='.$sc.'">'.$text.'</a>', Util::asHex($schools));
    }

    private function getIconNo() : int
    {
        $stack = $this->subject->getField('stackAmount');
        $proc  = $this->subject->getField('procCharges');
        if ($proc < 2)
            $proc = 0;

        for ($i = 1; $i <= 3; $i++)
        {
            if (!in_array($this->subject->getField('effect'.$i.'Id'), SpellList::EFFECTS_APPLY_AURA))
                continue;

            // todo - test if aura can actually proc
            if (!$this->subject->getField('effect'.$i.'AuraId'))
                continue;

            return $stack ?: $proc;
        }

        return 0;
    }

    private function followBreadcrumbPath()
    {
        $cat = $this->subject->getField('typeCat');
        $cf  = $this->subject->getField('cuFlags');
        $sl  = $this->subject->getField('skillLines');

        $path = [$cat];

        // reconstruct path
        switch ($cat)
        {
            case  -2:
            case   7:
            case -13:
                if ($cl = $this->subject->getField('reqClassMask'))
                    $path[] = ChrClass::fromMask($cl)[0];
                else if ($sf = $this->subject->getField('spellFamilyId'))
                    foreach (ChrClass::cases() as $cl)
                        if ($cl->spellFamily() == $sf)
                        {
                            $path[] = $cl->value;
                            break;
                        }

                if ($cat == -13)
                    $path[] = ($cf & (SPELL_CU_GLYPH_MAJOR | SPELL_CU_GLYPH_MINOR)) >> 6;
                else if ($sl)
                    $path[] = $sl[0];

                break;
            case   9:
            case  -3:
            case  11:
                if ($sl)
                    $path[] = $sl[0];

                if ($cat == 11)
                    if ($_ = $this->subject->getField('reqSpellId'))
                        $path[] = $_;

                break;
            case -11:
                foreach (SpellList::$skillLines as $line => $skills)
                    if (in_array($sl[0] ?? [], $skills))
                        $path[] = $line;
                break;
            case  -7:                                       // only spells unique in skillLineAbility will always point to the right skillLine :/
                if ($cf & SPELL_CU_PET_TALENT_TYPE0)
                    $path[] = 410;                          // Ferocity
                else if ($cf & SPELL_CU_PET_TALENT_TYPE1)
                    $path[] = 409;                          // Tenacity
                else if ($cf & SPELL_CU_PET_TALENT_TYPE2)
                    $path[] = 411;                          // Cunning
                break;
            case -5:
                if ($this->subject->getField('effect2AuraId') == SPELL_AURA_MOD_INCREASE_MOUNTED_FLIGHT_SPEED ||
                    $this->subject->getField('effect3AuraId') == SPELL_AURA_MOD_INCREASE_MOUNTED_FLIGHT_SPEED)
                    $path[] = 2;                            // flying (also contains SPELL_AURA_MOD_INCREASE_MOUNTED_SPEED, so checked first)
                else if ($this->subject->getField('effect2AuraId') == SPELL_AURA_MOD_INCREASE_MOUNTED_SPEED ||
                         $this->subject->getField('effect3AuraId') == SPELL_AURA_MOD_INCREASE_MOUNTED_SPEED)
                    $path[] = 1;                            // ground
                else
                    $path[] = 3;                            // misc
        }

        return $path;
    }

    private function createInfobox(bool $hasCompletion) : array
    {
        $infobox = Lang::getInfoBoxForFlags($this->subject->getField('cuFlags'));
        $typeCat = $this->subject->getField('typeCat');

        // level
        if (!in_array($typeCat, [-5, -6]))                  // not mount or vanity pet
        {
            if ($_ = $this->subject->getField('talentLevel'))
                $infobox[] = (in_array($typeCat, [-2, 7, -13]) ? Lang::game('reqLevel', [$_]) : Lang::game('level').Lang::main('colon').$_);
            else if ($_ = $this->subject->getField('spellLevel'))
                $infobox[] = (in_array($typeCat, [-2, 7, -13]) ? Lang::game('reqLevel', [$_]) : Lang::game('level').Lang::main('colon').$_);
        }

        // races
        $jsg = [];
        if ($_ = Lang::getRaceString($this->subject->getField('reqRaceMask'), $jsg, Lang::FMT_MARKUP))
        {
            $this->extendGlobalIds(Type::CHR_RACE, ...$jsg);
            $t = count($jsg) == 1 ? Lang::game('race') : Lang::game('races');
            $infobox[] = Util::ucFirst($t).Lang::main('colon').$_;
        }

        // classes
        $jsg = [];
        if ($_ = Lang::getClassString($this->subject->getField('reqClassMask'), $jsg, Lang::FMT_MARKUP))
        {
            $this->extendGlobalIds(Type::CHR_CLASS, ...$jsg);
            $t = count($jsg) == 1 ? Lang::game('class') : Lang::game('classes');
            $infobox[] = Util::ucFirst($t).Lang::main('colon').$_;
        }

        // spell focus
        if ($_ = $this->subject->getField('spellFocusObject'))
        {
            if ($sfo = DB::Aowow()->selectRow('SELECT * FROM ::spellfocusobject WHERE `id` = %i', $_))
            {
                $n = Util::localizedString($sfo, 'name');
                if (!is_null(GameObjectListFilter::getCriteriaIndex(50, $_)))
                    $n = '[url=?objects&filter=cr=50;crs='.$_.';crv=0]'.$n.'[/url]';
                else if ($this->sfObjectId = DB::Aowow()->selectCell('SELECT `id` FROM ::objects WHERE `spellFocusId` = %i', $_))
                    $n = '[url=?object='.$this->sfObjectId.']'.$n.'[/url]';

                $infobox[] =  Lang::game('requires2').' '.$n;
            }
        }

        // primary & secondary trades
        if (in_array($typeCat, [9, 11]))
        {
            // skill
            if ($_ = $this->subject->getField('skillLines'))
            {
                $this->extendGlobalIds(Type::SKILL, $_[0]);

                $bar = Lang::game('requires', ['&nbsp;[skill='.$_[0].']']);
                if ($_ = $this->subject->getField('learnedAt'))
                    $bar = Lang::main('parensFmt', [$bar, $_]);

                $infobox[] = $bar;
            }

            // specialization
            if ($_ = $this->subject->getField('reqSpellId'))
            {
                $this->extendGlobalIds(Type::SPELL, $_);
                $infobox[] = Lang::game('requires2').' [spell='.$_.']';
            }

            // difficulty
            if ($_ = $this->subject->getColorsForCurrent())
                $infobox[] = Lang::formatSkillBreakpoints($_);
        }

        // accquisition..   10: starter spell; 7: discovery
        if ($this->subject->getRawSource(SRC_STARTER))
            $infobox[] = Lang::spell('starter');
        else if ($this->subject->getRawSource(SRC_DISCOVERY))
            $infobox[] = Lang::spell('discovered');

        // training cost
        if ($cost = $this->subject->getField('trainingCost'))
            $infobox[] = Lang::spell('trainingCost').'[money='.$cost.']';

        // id
        $infobox[] = Lang::spell('id') . $this->typeId;

        // icon
        if ($_ = $this->subject->getField('iconId'))
        {
            $infobox[] = Util::ucFirst(Lang::game('icon')).Lang::main('colon').'[icondb='.$_.' name=true]';
            $this->extendGlobalIds(Type::ICON, $_);
        }

        // profiler related (note that this is part of the cache. I don't think this is important enough to calc for every view)
        if (Cfg::get('PROFILER_ENABLE') && $hasCompletion)
        {
            $x = DB::Aowow()->selectCell('SELECT COUNT(1) FROM ::profiler_completion_spells WHERE `spellId` = %i', $this->typeId);
            $y = DB::Aowow()->selectCell('SELECT COUNT(1) FROM ::profiler_profiles WHERE `custom` = 0 AND `stub` = 0');
            $infobox[] = Lang::profiler('attainedBy', [round(($x ?: 0) * 100 / ($y ?: 1))]);

            // completion row added by InfoboxMarkup
        }

        // original name
        if (Lang::getLocale() != Locale::EN)
            $infobox[] = Util::ucFirst(Lang::lang(Locale::EN->value) . Lang::main('colon')) . '[copy button=false]'.$this->subject->getField('name_loc0').'[/copy][/li]';

        // used in mode
        foreach ($this->difficulties as $n => $id)
            if ($id == $this->typeId)
                $infobox[] = Lang::game('mode').Lang::game('modes', $this->mapType, $n);

        // Creature Type from Aura: Shapeshift
        foreach ($this->modelInfo as $mI)
        {
            if (!isset($mI['creatureType']))
                continue;

            if ($mI['creatureType'] > 0)
                $infobox[] = Lang::game('type').Lang::game('ct', $mI['creatureType']);

            break;
        }

        // spell script
        if (User::isInGroup(U_GROUP_STAFF))
            if ($_ = DB::World()->selectCell('SELECT `ScriptName` FROM spell_script_names WHERE ABS(`spell_id`) = %i', $this->firstRank))
                $infobox[] = 'Script'.Lang::main('colon').$_;

        return $infobox;
    }

    // spellId => [firstRank, rank]; talents are not in spell_ranks, the TC chains them from
    // Talent.dbc first (SpellMgr::LoadSpellTalentRanks) and lets spell_ranks override that
    private static function getSpellRanks(array $spellIds) : array
    {
        $ranks = DB::World()->selectAssoc('SELECT `spell_id` AS ARRAY_KEY, `first_spell_id` AS "0", `rank` AS "1" FROM spell_ranks WHERE `spell_id` IN %in', $spellIds) ?: [];

        if (!($missing = array_diff($spellIds, array_keys($ranks))))
            return $ranks;

        $talents = DB::Aowow()->selectAssoc(
           'SELECT rnk.`spell` AS ARRAY_KEY, r1.`spell` AS "0", rnk.`rank` AS "1"
            FROM   ::talents rnk
            JOIN   ::talents t  ON rnk.`id` = t.`id`
            JOIN   ::talents r1 ON  r1.`id` = t.`id` AND r1.`rank` = 1
            WHERE  t.`spell` IN %in',
            $missing
        ) ?: [];

        return $ranks + $talents;
    }


    /***************************************/
    /* Effects Table Spell Data Formatters */
    /***************************************/

    private function effectMVDestructibleState(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        if ($_ = Lang::spell('destructibleState', $effMV))
            $nameMV = $this->fmtStaffTip($_, 'MiscValue: '.$effMV);

        return [$nameMV ?? null, null, null, null];
    }

    private function effectMVStance(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        if ($_ = Lang::game('st', $effMV))
            $nameMV = $this->fmtStaffTip($_, 'MiscValue: '.$effMV);

        return [$nameMV ?? null, null, null, null];
    }

    private function effectMVEffect(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        if ($_ = Lang::spell('effects', $effMV))
            $nameMV = $this->fmtStaffTip($_, 'MiscValue: '.$effMV);

        return [$nameMV ?? null, null, null, null];
    }

    private function effectMVAura(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        if ($_ = Lang::spell('auras', $effMV))
            $nameMV = $this->fmtStaffTip($_, 'MiscValue: '.$effMV);

        return [$nameMV ?? null, null, null, null];
    }

    private function effectMVRunes(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        if ($_ = Lang::spell('powerRunes', $effMV))
            $nameMV = $this->fmtStaffTip($_, 'MiscValue: '.$effMV);

        return [$nameMV ?? null, null, null, null];
    }

    private function effectMVStealthType(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        if ($_ = Lang::spell('stealthType', $effMV))
            $nameMV = $this->fmtStaffTip($_, 'MiscValue: '.$effMV);

        return [$nameMV ?? null, null, null, null];
    }

    private function effectMVInvisType(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        if ($_ = Lang::spell('invisibilityType', $effMV))
            $nameMV = $this->fmtStaffTip($_, 'MiscValue: '.$effMV);

        return [$nameMV ?? null, null, null, null];
    }

    private function effectMVAuraState(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        if ($effMV && ($_ = Lang::spell('auraStates', $effMV)))
            $nameMV = $this->fmtStaffTip($_, 'MiscValue: '.$effMV);

        return [$nameMV ?? null, null, null, [$effMin, $effMax, '%s%%', null]];
    }

    private function effectMVLockType(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        if ($effMV && ($_ = Lang::spell('lockType', $effMV)))
            $nameMV = $this->fmtStaffTip($_, 'MiscValue: '.$effMV);

        return [$nameMV ?? null, null, null, null];
    }

    private function effectMVLanguage(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        if ($effMV && ($_ = Lang::game('languages', $effMV)))
            $nameMV = $this->fmtStaffTip($_, 'MiscValue: '.$effMV);

        return [$nameMV ?? null, null, null, null];
    }

    private function effectMVObjectAction(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        if ($effMV && ($_ = Lang::gameobject('actions', $effMV)))
            $nameMV = $this->fmtStaffTip($_, 'MiscValue: '.$effMV);

        return [$nameMV ?? null, null, null, null];
    }

    private function effectMVQuest(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        if ($_ = QuestList::makeLink($effMV))
            $nameMV = $_;
        else
            $nameMV = Util::ucFirst(Lang::game('quest')).' #'.$effMV;

        return [$nameMV, null, null, null];
    }

    private function effectMVEnchantment(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        if ($_ = EnchantmentList::makeLink($effMV, cssClass: 'q2'))
            $nameMV = $_;
        else
            $nameMV = Util::ucFirst(Lang::game('enchantment')).' #'.$effMV;

        return [$nameMV, null, null, null];
    }

    private function effectMVGameobject(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        if ($_ = GameobjectList::makeLink($effMV))
            $nameMV = $_;
        else
            $nameMV = Util::ucFirst(Lang::game('object')).' #'.$effMV;

        return [$nameMV, null, null, null];
    }

    private function effectMVSkill(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        if ($_ = SkillList::makeLink($effMV))
            $nameMV = $_;
        else
            $nameMV = Util::ucFirst(Lang::game('skill')).' #'.$effMV;

        // the value is the step into SkillTiers.dbc (Spell::EffectLearnSkill), but its always a multiple of 75, soo .. eh.?
        // temp || perm flat amount
        if ($effIdOrAura != -SPELL_AURA_MOD_SKILL && $effIdOrAura != - SPELL_AURA_MOD_SKILL_TALENT)
            if ($tier = Lang::exist('skill', 'tiers', $effMax - 1))
                $max = $this->fmtStaffTip(Lang::main('parensFmt', [$tier, $effMax * 75]), $effMax);

        return [$nameMV, null, null, [null, $max ?? $effMax, null, null]];
    }

    private function effectMVCreatureType(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        if ($_ = Lang::game('ct', $effMV))
            $nameMV = $this->fmtStaffTip($_, 'MiscValue: '.$effMV);

        return [$nameMV ?? null, null, null, null];
    }

    private function effectMVCreatureTypeMask(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        if ($effIdOrAura == -SPELL_AURA_MOD_DAMAGE_DONE_VERSUS)
            $fmt = '%s%%';

        if ($_ = array_intersect_key(Lang::game('ct'), Util::mask2bits($effMV, 1)))
            $nameMV = $this->fmtStaffTip(Lang::concat($_, Lang::CONCAT_NONE), 'MiscValue: '.Util::asHex($effMV));

        return [$nameMV ?? null, null, null, [$effMin, $effMax, $fmt ?? null, null]];
    }

    private function effectMVSpellMechanicMask(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        if ($_ = array_intersect_key(Lang::game('me'), Util::mask2bits($effMV, 1)))
            $nameMV = $this->fmtStaffTip(Lang::concat($_, Lang::CONCAT_NONE), 'MiscValue: '.Util::asHex($effMV));

        return [$nameMV ?? null, null, null, null];
    }

    private function effectMVGlyphProperties(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        if ($_ = DB::Aowow()->selectCell('SELECT `spellId` FROM ::glyphproperties WHERE `id` = %i', $effMV))
        {
            if ($_ = SpellList::makeLink($_))
                $nameMV = $_;
            else
                $nameMV = Util::ucFirst(Lang::game('spell')).' #'.$_;
        }

        return [$nameMV ?? null, null, null, null];
    }

    private function effectMVSound(int $effIdOrAura, int $effMin, int $effMax, int &$effMV, int $effMVB) : array
    {
        if (DB::Aowow()->selectCell('SELECT 1 FROM ::sounds WHERE `id` = %i', $effMV))
        {
            $markup = '[sound='.$effMV.']';
            $effMV  = 0;                                    // prevent default display
        }
        else
            $nameMV = Util::ucFirst(Lang::game('sound')).' #'.$effMV;

        return [$nameMV ?? null, null, $markup ?? null, null];
    }

    private function effectMVOverrideSpells(int $effIdOrAura, int $effMin, int $effMax, int &$effMV, int $effMVB) : array
    {
        if ($so = array_filter(DB::Aowow()->selectRow('SELECT `spellId1`, `spellId2`, `spellId3`, `spellId4`, `spellId5` FROM ::spelloverride WHERE `id` = %i', $effMV) ?? []))
        {
            $this->extendGlobalData([Type::SPELL => $so]);
            $markup = '[div style=padding:5px]'.Lang::concat($so, Lang::CONCAT_NONE, fn($x) => '[spell='.$x.']').'[/div]';
            $effMV  = 0;                                    // prevent default display
        }

        return [null, null, $markup ?? null, null];
    }

    private function effectMVScreenEffect(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        if ($ses = DB::Aowow()->selectRow('SELECT `name`, `ambienceDay` AS "0", IF(`ambienceNight` <> `ambienceDay`, `ambienceNight`, 0) AS "1", `musicDay` AS "2", IF(`musicNight` <> `musicDay`, `musicNight`, 0) AS "3" FROM ::screeneffect_sounds WHERE `id` = %i', $effMV))
        {
            $nameMV = $this->fmtStaffTip($ses['name'], 'MiscValue: '.$effMV);
            if ($_ = array_filter($ses, fn($v, $k) => $k != 'name' && $v, ARRAY_FILTER_USE_BOTH))
                $markup = '[sound='.implode('][sound=', $_).']';
        }

        return [$nameMV ?? null, null, $markup ?? null, null];
    }

    private function effectMVCreature(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        // TC uses hardcoded summon property 67
        if ($effIdOrAura == SPELL_EFFECT_SUMMON || $effIdOrAura == SPELL_EFFECT_SUMMON_PET)
            if (($sp = DB::Aowow()->selectRow('SELECT `control`, `slot` FROM ::summonproperties WHERE `id` = %i', $effIdOrAura == SPELL_EFFECT_SUMMON_PET ? 67 : $effMVB)))
                    $nameMVB = $this->fmtStaffTip(Lang::spell('summonControl', $sp['control']).' &ndash; '.Lang::spell('summonSlot', $sp['slot']) , 'SummonProperty: '.($effIdOrAura == SPELL_EFFECT_SUMMON_PET ? 67 : $effMVB));

        if ($_ = CreatureList::makeLink($effMV))
            $nameMV = $_;
        else
            $nameMV = Util::ucFirst(Lang::game('npc')).' #'.$effMV;

        return [$nameMV, $nameMVB ?? null, null, null];
    }

    private function effectMVZone(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        if ($effMV <= 0)
            $nameMV = $this->fmtStaffTip(Lang::spell('currentArea'), 'MiscValue: '.$effMV);
        else if ($_ = ZoneList::makeLink($effMV))
            $nameMV = $_;
        else
            $nameMV = Util::ucFirst(Lang::game('zone')).' #'.$effMV;

        return [$nameMV, null, null, null];
    }

    private function effectMVFaction(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        $values = [$effMin, $effMax, null, null];

        if ($effIdOrAura == -SPELL_AURA_FORCE_REACTION)
        {
            $values[0] = null;                              // disable range here as the string replacement will fail the comparison at the end
            $values[1] = $this->fmtStaffTip(Lang::game('rep', $effMax), $effMax);
        }

        if ($effIdOrAura == -SPELL_AURA_MOD_FACTION_REPUTATION_GAIN)
            $values[2] = '%s%%';

        // MiscValue is a faction template
        if ($effIdOrAura == -SPELL_AURA_MOD_FACTION)
            $effMV = DB::Aowow()->selectCell('SELECT `factionId` FROM ::factiontemplate WHERE `id` = %i', $effMV) ?: 0;

        // apply custom reward rated (todo: display pct mod for excluded case?)
        if ($effIdOrAura != -SPELL_AURA_MOD_FACTION_REPUTATION_GAIN)
            if ($cuRate = DB::World()->selectCell('SELECT `spell_rate` FROM reputation_reward_rate WHERE `spell_rate` <> 1 AND `faction` = %i', $effMV))
                $values[3] = sprintf(Util::$dfnString, Lang::faction('customRewRate'), sprintf('%+d', ($cuRate - 1) * $effMin));

        if ($_ = FactionList::makeLink($effMV))
            $nameMV = $_;
        else
            $nameMV = Util::ucFirst(Lang::game('faction')).' #'.$effMV;

        return [$nameMV, null, null, $values];
    }

    private function effectPreventPowerRegen(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        // the value is the power type (Unit::HasAuraTypeWithValue)
        $max = $this->fmtStaffTip(Lang::exist('spell', 'powerTypes', $effMax) ?? $effMax, $effMax);

        return [null, null, null, [null, $max, null, null]];
    }

    private function effectVehicleSeat(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        // seat = value - 1 (AuraEffect::HandleAuraControlVehicle)
        // 0: the first free seat (Unit::_EnterVehicle)
        $max = $this->fmtStaffTip(!$effMax ? Lang::main('any') : $effMax - 1, $effMax);

        return [null, null, null, [null, $max, null, Lang::spell('_seat')]];
    }

    private function effectConvertRune(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int &$effMVB) : array
    {
        $from = Lang::exist('spell', 'powerRunes', $effMV)  ?: $effMV;
        $to   = Lang::exist('spell', 'powerRunes', $effMVB) ?: $effMVB;

        $nameMV = $this->fmtStaffTip('<span class="breadcrumb-arrow">'.$from.'</span>', 'MiscValue: '.$effMV).$this->fmtStaffTip($to, 'MiscValueB: '.$effMVB);
        $effMVB = 0;                                        // prevent default display

        return [$nameMV, null, null, null];
    }

    private function effectMVSpellSchoolMVBPowerType(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        if ($effIdOrAura == -SPELL_AURA_MOD_POWER_COST_SCHOOL_PCT)
            $fmt = '%s%%';

        if ($_ = Lang::getMagicSchools($effMV))
            $nameMV = $this->fmtStaffTip($_, 'MiscValue: '.Util::asHex($effMV));

        // (SpellInfo::CalcPowerCost)
        if ($_ = array_intersect_key(Lang::spell('powerTypes'), Util::mask2bits($effMVB)))
            $nameMVB = $this->fmtStaffTip(Lang::concat($_, Lang::CONCAT_NONE), 'MiscValueB: '.Util::asHex($effMVB));

        return [$nameMV ?? null, $nameMVB ?? null, null, [$effMin, $effMax, $fmt ?? null, null]];
    }

    private function effectMVSpellSchool(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        $fmt = match(-$effIdOrAura)
        {
            SPELL_AURA_SPLIT_DAMAGE_PCT,
            SPELL_AURA_MOD_RESISTANCE_PCT,
            SPELL_AURA_MOD_HEALING_PCT,
            SPELL_AURA_MOD_BASE_RESISTANCE_PCT,
            SPELL_AURA_MOD_INCREASES_SPELL_PCT_TO_HIT,
            SPELL_AURA_MOD_HOT_PCT,
            SPELL_AURA_SHARE_DAMAGE_PCT,
            SPELL_AURA_MOD_THREAT,
            SPELL_AURA_MOD_DAMAGE_PERCENT_DONE,
            SPELL_AURA_MOD_DAMAGE_PERCENT_TAKEN,
            SPELL_AURA_MOD_HEALING_DONE_PERCENT,
            SPELL_AURA_MOD_WEAPON_CRIT_PERCENT,
            SPELL_AURA_MOD_CRITICAL_HEALING_AMOUNT,
            SPELL_AURA_MOD_SPELL_CRIT_CHANCE_SCHOOL,
            SPELL_AURA_REFLECT_SPELLS_SCHOOL,
            SPELL_AURA_REDUCE_PUSHBACK,
            SPELL_AURA_MOD_CRIT_DAMAGE_BONUS,
            SPELL_AURA_MOD_ATTACKER_SPELL_HIT_CHANCE,
            SPELL_AURA_MOD_TARGET_ABSORB_SCHOOL,
            SPELL_AURA_MOD_TARGET_ABILITY_ABSORB_SCHOOL,
            SPELL_AURA_MOD_AOE_DAMAGE_AVOIDANCE,
            SPELL_AURA_MOD_DAMAGE_FROM_CASTER,
            SPELL_AURA_MOD_CREATURE_AOE_DAMAGE_AVOIDANCE,
            SPELL_AURA_MOD_SPELL_DAMAGE_OF_ATTACK_POWER,
            SPELL_AURA_MOD_SPELL_HEALING_OF_ATTACK_POWER,
            SPELL_AURA_MOD_SPELL_DAMAGE_FROM_HEALING,
            SPELL_AURA_MOD_ATTACKER_SPELL_CRIT_CHANCE,
            SPELL_AURA_MOD_CRITICAL_THREAT,
            SPELL_AURA_MOD_SCHOOL_CRIT_DMG_TAKEN,
            SPELL_AURA_MOD_SPELL_DAMAGE_OF_STAT_PERCENT,
            SPELL_AURA_MOD_RESISTANCE_OF_STAT_PERCENT
                => '%s%%',
            default
                => '%s'
        };

        if ($_ = Lang::getMagicSchools($effMV))
            $nameMV = $this->fmtStaffTip($_, 'MiscValue: '.Util::asHex($effMV));

        if ($effIdOrAura == -SPELL_AURA_MOD_SPELL_DAMAGE_OF_STAT_PERCENT || $effIdOrAura == -SPELL_AURA_MOD_RESISTANCE_OF_STAT_PERCENT)
            if ($_ = Lang::game('stats', $effMVB))
                $nameMVB = $this->fmtStaffTip($_, 'MiscValueB: '.$effMVB);

        return [$nameMV ?? null, $nameMVB ?? null, null, [$effMin, $effMax, $fmt, null]];
    }

    private function effectMVDispelType(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        $fmt = match(-$effIdOrAura)
        {
            SPELL_AURA_MOD_DEBUFF_RESISTANCE,
            SPELL_AURA_MOD_AURA_DURATION_BY_DISPEL,
            SPELL_AURA_MOD_AURA_DURATION_BY_DISPEL_NOT_STACK
                => '%s%%',
            default
                => '%s'
        };

        if ($effMV && ($_ = Lang::game('dt', $effMV)))
            $nameMV = $this->fmtStaffTip($_, 'MiscValue: '.$effMV);

        return [$nameMV ?? null, null, null, [$effMin, $effMax, $fmt, null]];
    }

    private function effectMVCombatRating(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        if ($effIdOrAura == -SPELL_AURA_MOD_RATING_FROM_STAT)
        {
            $fmt = '%s%%';

            if ($_ = Lang::game('stats', $effMVB))
                $nameMVB = $this->fmtStaffTip($_, 'MiscValueB: '.$effMVB);
        }

        if ($_ = Lang::exist('spell', 'combatRatingMask', $effMV))
            $nameMV = $this->fmtStaffTip($_, 'MiscValue: '.Util::asHex($effMV));
        else if ($_ = array_intersect_key(Lang::spell('combatRating'), Util::mask2bits($effMV)))
            $nameMV = $this->fmtStaffTip(lang::concat($_, Lang::CONCAT_NONE), 'MiscValue: '.Util::asHex($effMV));

        return [$nameMV ?? null, $nameMVB ?? null, null, [$effMin, $effMax, $fmt ?? null, null]];
    }

    private function effectMVSpellMod(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        if ($effIdOrAura == -SPELL_AURA_ADD_PCT_MODIFIER || in_array($effMV, SpellList::SPELLMOD_PCT_POINTS))
            $fmt = '%s%%';
        else if (in_array($effMV, SpellList::SPELLMOD_MSEC))
            $fmt = fn($x) => round($x / 1000, 3).' '.Lang::timeUnits('ab', 6);
        else if (in_array($effMV, SpellList::SPELLMOD_YARDS))
            $fmt = '%s'.Lang::spell('_distUnit');
        else if ($effMV == SPELLMOD_PROC_PER_MINUTE)
            $fmt = '%s'.Lang::spell('_ppmUnit');

        if ($_ = Lang::spell('spellModOp', $effMV))
            $nameMV = $this->fmtStaffTip($_, 'MiscValue: '.$effMV);

        return [$nameMV ?? null, null, null, [$effMin, $effMax, $fmt ?? null, null]];
    }

    private function effectMVPowerType(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        [$div, $fmt] = match($effIdOrAura)
        {
           -SPELL_AURA_MOD_POWER_REGEN_PERCENT,
           -SPELL_AURA_MOD_INCREASE_ENERGY_PERCENT,
           -SPELL_AURA_OBS_MOD_POWER,
            SPELL_EFFECT_ENERGIZE_PCT
                => [false, '%s%%'],
           -SPELL_AURA_MOD_POWER_REGEN
                => [true, Lang::spell('_regenPer5Sec', $effMV)],
            default
                => [true, '%s']
        };

        if ($_ = Lang::spell('powerTypes', $effMV))
            $nameMV = $this->fmtStaffTip($_, 'MiscValue: '.$effMV);

        // rage and runic power are stored x10, a percentage of them is not
        if ($div)
        {
            $effMin /= (SpellList::POWER_DISPLAY_MOD[$effMV] ?? 1);
            $effMax /= (SpellList::POWER_DISPLAY_MOD[$effMV] ?? 1);
        }

        return [$nameMV ?? null, null, null, [$effMin, $effMax, $fmt, null]];
    }

    private function effectMVStatistic(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        $fmt = match(-$effIdOrAura)
        {
            SPELL_AURA_MOD_PERCENT_STAT,
            SPELL_AURA_MOD_TOTAL_STAT_PERCENTAGE,
            SPELL_AURA_MOD_SPELL_HEALING_OF_STAT_PERCENT,
            SPELL_AURA_MOD_RANGED_ATTACK_POWER_OF_STAT_PERCENT,
            SPELL_AURA_MOD_ATTACK_POWER_OF_STAT_PERCENT,
            SPELL_AURA_MOD_MANA_REGEN_FROM_STAT
                => '%s%%',
            default
                => '%s'
        };

        if ($effMV < 0)
            $nameMV = $this->fmtStaffTip(Lang::main('all'), 'MiscValue: '.$effMV);
        else if ($_ = Lang::game('stats', $effMV))
            $nameMV = $this->fmtStaffTip($_, 'MiscValue: '.$effMV);

        return [$nameMV ?? null, null, null, [$effMin, $effMax, $fmt, null]];
    }

    private function effectMVSpellMechanic(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        $fmt = match(-$effIdOrAura)
        {
            SPELL_AURA_MOD_MECHANIC_DAMAGE_TAKEN_PERCENT,
            SPELL_AURA_MOD_MECHANIC_RESISTANCE,
            SPELL_AURA_MECHANIC_DURATION_MOD,
            SPELL_AURA_MECHANIC_DURATION_MOD_NOT_STACK,
            SPELL_AURA_MOD_DAMAGE_DONE_FOR_MECHANIC
                => '%s%%',
            default
                => '%s'
        };

        if ($effMV && ($_ = Lang::game('me', $effMV)))
            $nameMV = $this->fmtStaffTip($_, 'MiscValue: '.$effMV);

        return [$nameMV ?? null, null, null, [$effMin, $effMax, $fmt, null]];
    }

    private function effectMVSkinning(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        $nameMV = match ($effMV)                            // reuse spell catgs
        {
            0       => Lang::spell('cat', 11, 1, SKILL_SKINNING,    0),
            1       => Lang::spell('cat', 11, 1, SKILL_HERBALISM,   0),
            2       => Lang::spell('cat', 11, 1, SKILL_MINING,      0),
            3       => Lang::spell('cat', 11, 1, SKILL_ENGINEERING, 0),
            default => null
        };

        if ($nameMV)
            $nameMV = $this->fmtStaffTip($nameMV, 'MiscValue: '.$effMV);

        return [$nameMV, null, null, null];
    }

    private function effectMVCombatResult(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        if ($effIdOrAura == -SPELL_AURA_MOD_COMBAT_RESULT_CHANCE)
            $fmt = '%s%%';

        $nameMV = match ($effMV)
        {
            2       => Lang::spell('combatRating', 2),      // Dodged
            3       => Lang::spell('combatRating', 4),      // Blocked
            4       => Lang::spell('combatRating', 3),      // Parried
            default => null                                 // Evaded(0) Missed(1) Glanced(5) Crited'ed..ed(6) Crushed(7) Regular(8) (unused?)
        };

        if ($nameMV)
            $nameMV = $this->fmtStaffTip($nameMV, 'MiscValue: '.$effMV);

        return [$nameMV, null, null, [$effMin, $effMax, $fmt ?? null, null]];
    }

    private function effectMVDurabilityDamage(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        $slotMap = array(
            SLOT_HEAD      => [INVTYPE_HEAD,           ''  ], SLOT_NECK     => [INVTYPE_NECK,          ''  ], SLOT_SHOULDERS => [INVTYPE_SHOULDERS, ''  ],
            SLOT_SHIRT     => [INVTYPE_BODY,           ''  ], SLOT_CHEST    => [INVTYPE_CHEST,         ''  ], SLOT_WAIST     => [INVTYPE_WAIST,     ''  ],
            SLOT_LEGS      => [INVTYPE_LEGS,           ''  ], SLOT_FEET     => [INVTYPE_FEET,          ''  ], SLOT_WRISTS    => [INVTYPE_WRISTS,    ''  ],
            SLOT_HANDS     => [INVTYPE_HANDS,          ''  ], SLOT_FINGER1  => [INVTYPE_FINGER,        ' 1'], SLOT_FINGER2   => [INVTYPE_FINGER,    ' 2'],
            SLOT_TRINKET1  => [INVTYPE_TRINKET,        ' 1'], SLOT_TRINKET2 => [INVTYPE_TRINKET,       ' 2'], SLOT_BACK      => [INVTYPE_CLOAK,     ''  ],
            SLOT_MAIN_HAND => [INVTYPE_WEAPONMAINHAND, ''  ], SLOT_OFF_HAND => [INVTYPE_WEAPONOFFHAND, ''  ], SLOT_RANGED    => [INVTYPE_RANGED,    ''  ],
            SLOT_TABARD    => [INVTYPE_TABARD,         ''  ], SLOT_BAG1     => [INVTYPE_BAG,           ' 1'], SLOT_BAG2      => [INVTYPE_BAG,       ' 2'],
            SLOT_BAG3      => [INVTYPE_BAG,            ' 3'], SLOT_BAG4     => [INVTYPE_BAG,           ' 4']
        );

        if ($effIdOrAura == SPELL_EFFECT_DURABILITY_DAMAGE_PCT)
            $fmt = '%s%%';

        if ($effMV < 0)
            $nameMV = $this->fmtStaffTip(Lang::spell('durabilityItems', $effMV < -1 ? -2 : -1), 'MiscValue: '.$effMV);
        else if ([$invType, $slotSuffix] = ($slotMap[$effMV] ?? null))
            $nameMV = $this->fmtStaffTip(Lang::item('inventoryType', $invType).$slotSuffix, 'MiscValue: '.$effMV);

        return [$nameMV ?? null, null, null, [$effMin, $effMax, $fmt ?? null, null]];
    }

    private function effectMVTaxiPath(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        $_ = DB::Aowow()->selectRow(
           'SELECT tn1.`areaId` AS "startAreaId", tn1.`areaX` AS "startPosX", tn1.`areaY` AS "startPosY", tn1.`name_loc0` AS "start_loc0", tn1.name_loc%i AS start_loc%i,
                   tn2.`areaId` AS "endAreaId",   tn2.`areaX` AS "endPosX",   tn2.`areaY` AS "endPosY",   tn2.`name_loc0` AS "end_loc0",   tn2.name_loc%i AS end_loc%i
            FROM   ::taxipath tp
            JOIN   ::taxinodes tn1 ON tp.`startNodeId` = tn1.`id`
            JOIN   ::taxinodes tn2 ON tp.`endNodeId` = tn2.`id`
            WHERE  tp.`id` = %i',
            Lang::getLocale()->value, Lang::getLocale()->value, Lang::getLocale()->value, Lang::getLocale()->value, $effMV
        );
/* {"495":[
    {"coords":[
        [26.9,43.7,{"label":"\u0000$\u003Cbr \/\u003E\u003Cspan class=\"q0\"\u003EWaypoint: 0\u003C\/span\u003E","type":0}],
        [28,42.2,{"label":"\u0000$\u003Cbr \/\u003E\u003Cspan class=\"q0\"\u003EWaypoint: 1\u003Cbr \/\u003EWait: 1 minute\u003Cbr \/\u003Eon departure: emit event #15430\u003C\/span\u003E","type":3,"lines":[[26.9,43.7]]}],
        [28.4,41.3,{"label":"\u0000$\u003Cbr \/\u003E\u003Cspan class=\"q0\"\u003EWaypoint: 2\u003C\/span\u003E","type":0,"lines":[[28,42.2]]}],
        [28.6,40,{"label":"\u0000$\u003Cbr \/\u003E\u003Cspan class=\"q0\"\u003EWaypoint: 3\u003C\/span\u003E","type":0,"lines":[[28.4,41.3]]}],
        [28.3,38.1,{"label":"\u0000$\u003Cbr \/\u003E\u003Cspan class=\"q0\"\u003EWaypoint: 4\u003C\/span\u003E","type":0,"lines":[[28.6,40]]}],
        [27.1,36.7,{"label":"\u0000$\u003Cbr \/\u003E\u003Cspan class=\"q0\"\u003EWaypoint: 5\u003C\/span\u003E","type":0,"lines":[[28.3,38.1]]}],
        [25.3,35.8,{"label":"\u0000$\u003Cbr \/\u003E\u003Cspan class=\"q0\"\u003EWaypoint: 6\u003C\/span\u003E","type":0,"lines":[[27.1,36.7]]}],
        [22.9,35.4,{"label":"\u0000$\u003Cbr \/\u003E\u003Cspan class=\"q0\"\u003EWaypoint: 7\u003C\/span\u003E","type":0,"lines":[[25.3,35.8]]}],
        [20.6,34.3,{"label":"\u0000$\u003Cbr \/\u003E\u003Cspan class=\"q0\"\u003EWaypoint: 8\u003C\/span\u003E","type":0,"lines":[[22.9,35.4]]}],
        [18.2,33.5,{"label":"\u0000$\u003Cbr \/\u003E\u003Cspan class=\"q0\"\u003EWaypoint: 9\u003C\/span\u003E","type":0,"lines":[[20.6,34.3]]}],
        [15.1,34.7,{"label":"\u0000$\u003Cbr \/\u003E\u003Cspan class=\"q0\"\u003EWaypoint: 10\u003C\/span\u003E","type":0,"lines":[[18.2,33.5]]}],
        [13.7,38,{"label":"\u0000$\u003Cbr \/\u003E\u003Cspan class=\"q0\"\u003EWaypoint: 11\u003C\/span\u003E","type":0,"lines":[[15.1,34.7]]}],
        [13.7,44.9,{"label":"\u0000$\u003Cbr \/\u003E\u003Cspan class=\"q0\"\u003EWaypoint: 12\u003C\/span\u003E","type":0,"lines":[[13.7,38]]}],
        [15.3,50.7,{"label":"\u0000$\u003Cbr \/\u003E\u003Cspan class=\"q0\"\u003EWaypoint: 13\u003C\/span\u003E","type":0,"lines":[[13.7,44.9]]}],
        [18.3,55.1,{"label":"\u0000$\u003Cbr \/\u003E\u003Cspan class=\"q0\"\u003EWaypoint: 14\u003C\/span\u003E","type":0,"lines":[[15.3,50.7]]}],
        [21.5,53,{"label":"\u0000$\u003Cbr \/\u003E\u003Cspan class=\"q0\"\u003EWaypoint: 15\u003C\/span\u003E","type":0,"lines":[[18.3,55.1]]}],
        [20.6,46.5,{"label":"\u0000$\u003Cbr \/\u003E\u003Cspan class=\"q0\"\u003EWaypoint: 16\u003C\/span\u003E","type":0,"lines":[[21.5,53]]}],
        [19.8,42.3,{"label":"\u0000$\u003Cbr \/\u003E\u003Cspan class=\"q0\"\u003EWaypoint: 17\u003C\/span\u003E","type":0,"lines":[[20.6,46.5]]}],
        [20.9,37.7,{"label":"\u0000$\u003Cbr \/\u003E\u003Cspan class=\"q0\"\u003EWaypoint: 18\u003C\/span\u003E","type":0,"lines":[[19.8,42.3]]}],
        [23.1,36.9,{"label":"\u0000$\u003Cbr \/\u003E\u003Cspan class=\"q0\"\u003EWaypoint: 19\u003C\/span\u003E","type":0,"lines":[[20.9,37.7]]}],
        [24.7,39.7,{"label":"\u0000$\u003Cbr \/\u003E\u003Cspan class=\"q0\"\u003EWaypoint: 20\u003C\/span\u003E","type":0,"lines":[[23.1,36.9]]}],
        [24.9,43.3,{"label":"\u0000$\u003Cbr \/\u003E\u003Cspan class=\"q0\"\u003EWaypoint: 21\u003C\/span\u003E","type":0,"lines":[[24.7,39.7]]}],
        [26,44.3,{"label":"\u0000$\u003Cbr \/\u003E\u003Cspan class=\"q0\"\u003EWaypoint: 22\u003C\/span\u003E","type":0,"lines":[[24.9,43.3]]}],
        [26.9,43.7,{"label":"\u0000$\u003Cbr \/\u003E\u003Cspan class=\"q0\"\u003EWaypoint: 23\u003C\/span\u003E","type":0,"lines":[[26,44.3]]}],
        [28,42.2,{"label":"\u0000$\u003Cbr \/\u003E\u003Cspan class=\"q0\"\u003EWaypoint: 24\u003Cbr \/\u003EWait: 1 minute\u003Cbr \/\u003Eon arrival: emit event #15431\u003C\/span\u003E","type":3,"lines":[[26.9,43.7]]}],
        [28.4,41.3,{"label":"\u0000$\u003Cbr \/\u003E\u003Cspan class=\"q0\"\u003EWaypoint: 25\u003C\/span\u003E","type":0,"lines":[[28,42.2]]}],
        [26.9,43.7,{"type":4,"tooltip":{"Zeppelin":{"info":["* Transport"]}}}]
    ],"count":1}]};
 */
        // $this->addDataLoader('zones');
        // $this->map = array(
        //     ['parent' => 'mapper-generic'],             // Mapper
        //     $spawns,                                    // mapperData
        //     null,                                       // ShowOnMap
        //     ['Flightpath']                              // foundIn
        // );
        // foreach ($spawns as $areaId => $_)
        //     $this->map[3][$areaId] = ZoneList::getName($areaId);

        if ($_)
        {
            $start = Util::localizedString($_, 'start');
            if ($_['startAreaId'])
                $start = sprintf('<a href="?maps=%d:%03d%03d">%s</a>', $_['startAreaId'], $_['startPosX'] * 10, $_['startPosY'] * 10, $start);

            $end = Util::localizedString($_, 'end');
            if ($_['endAreaId'])
                $end = sprintf('<a href="?maps=%d:%03d%03d">%s</a>', $_['endAreaId'], $_['endPosX'] * 10, $_['endPosY'] * 10, $end);

            $nameMV = $this->fmtStaffTip('<span class="breadcrumb-arrow">'.$start.'</span>'.$end, 'MiscValue: '.$effMV);
        }

        return [$nameMV ?? null, null, null, null];
    }

    private function effectMVTaxiNode(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        if ($_ = DB::Aowow()->selectRow('SELECT `areaId`, `areaX`, `areaY`, `name_loc0`, name_loc%i FROM ::taxinodes WHERE `id` = %i', Lang::getLocale()->value, $effMV))
        {
            $node = Util::localizedString($_, 'name');
            if ($_['areaId'])
                $node = sprintf('<a href="?maps=%d:%03d%03d">%s</a>', $_['areaId'], $_['areaX'] * 10, $_['areaY'] * 10, $node);

            $nameMV = $this->fmtStaffTip($node, 'MiscValue: '.$effMV);
        }

        return [$nameMV ?? null, null, null, null];
    }

    private function effectJumpHeight(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int &$effMVB) : array
    {
        // MiscValue / MiscValueB bound the arc height in yards x10 (Spell::CalculateJumpSpeeds)
        if ($_ = Util::createNumRange($effMV / 10, $effMVB / 10) . Lang::spell('_distUnit') . ' ' . Lang::spell('_arcHeight'))
        {
            $nameMV = $this->fmtStaffTip($_, 'MiscValue: '.$effMV.' / MiscValueB: '.$effMVB);
            $effMVB = 0;                                    // prevent default display
        }

        return [$nameMV ?? null, null, null, null];
    }

    private function effectJumpDist(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        // MiscValue is the horizontal speed x10, the vertical one is calculated (Spell::EffectPullTowards)

        // uses min. dmg .. i think..
        if ($effIdOrAura ==  SPELL_EFFECT_KNOCK_BACK ||
            $effIdOrAura ==  SPELL_EFFECT_KNOCK_BACK_DEST ||
            $effIdOrAura ==  SPELL_EFFECT_LEAP_BACK)
            $values = [null, $effMin / 10, fn($x) => $this->fmtStaffTip($x.Lang::spell('_speedUnit'), $effMin), Lang::spell('_speedZ')];

        if ($effMV)
            $nameMV = $this->fmtStaffTip(Lang::main('parensFmt', [(($effMV ?: 300) / 10).Lang::spell('_speedUnit'), Lang::spell('_speedXY')]), 'MiscValue: '.$effMV);

        return [$nameMV ?? null, null, null, $values ?? null];
    }

    private function effectTotemSlots(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int &$effMVB) : array
    {
        // casts the totems placed on MiscValueB totem bar slots from MiscValue on (action buttons MiscValue + 132 ..)
        $nameMV = $this->fmtStaffTip(Lang::spell('_totemBarSlots').' '.($effMV + 1).' &ndash; '.($effMV + $effMVB), 'MiscValue: '.$effMV.' / MiscValueB: '.$effMVB);
        $effMVB = 0;                                        // prevent default display

        return [$nameMV, null, null, null];
    }

    private function effectAddHonorPoints(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        $values = [$effMin, $effMax, null, null];

        // a tenth from items, up to 50 is a number of kills scaled to the target level (Spell::EffectAddHonor)
        if ($effMax <= 50)                                  // honor per kill @ L80
        {
            $values[2] = Lang::spell('_honorKills');
            $values[3] = Lang::spell('_honorPoints', [$effMin * Game::getHonorPerKill(), MAX_LEVEL]);
        }
        else if (DB::Aowow()->selectCell('SELECT 1 FROM ::items WHERE %i IN (`spellId1`, `spellId2`, `spellId3`, `spellId4`, `spellId5`)', $this->typeId))
        {
            $values[0] /= 10;
            $values[1] /= 10;
        }

        return [null, null, null, $values];
    }

    private function effectResurrect(int $effIdOrAura, int $effMin, int $effMax, int $effMV, int $effMVB) : array
    {
        // negative: flat health, MiscValue flat mana; positive: % of both (Spell::EffectSelfResurrect)
        if ($effMax < 0 || $effIdOrAura == SPELL_EFFECT_RESURRECT_NEW)
        {
            $effMin = abs($effMin);
            $effMax = abs($effMax);

            if ($effMV)
                $nameMV = Lang::spell('powerCost', POWER_MANA, 0, [$effMV]);

            $fmt = Lang::spell('powerCost', POWER_HEALTH, 0);
        }
        else if ($effMax > 0)
            $fmt = sprintf('%d%%%% %s & %s', $effMax, Lang::spell('powerTypes', POWER_HEALTH), Lang::spell('powerTypes', POWER_MANA));

        return [$nameMV ?? null, null, null, [$effMin, $effMax, $fmt ?? null, null]];
    }

    protected function generateMetadata(bool $useArticle = true) : void
    {
        $this->metaTags[] = ['property' => 'og:title', 'content' => $this->subject->getField('name', true)];
        $this->metaTags[] = ['property' => 'og:type',  'content' => 'article'];

        $keywords = [$this->subject->getField('name', true), Util::ucFirst(Lang::game('spell'))];

        $c = array_slice($this->breadcrumb, 2);
        if (isset($c[2]) && $c[0] != -13)
        {
            if (!in_array($c[0], [7, -2]))
                $keywords[] = Lang::spell('cat', $c[0], 1, $c[1], 1, $c[2]);
            else if ($_ = SkillList::getName($c[2]))
                $keywords[] = $_;
        }
        if (isset($c[1]))
        {
            if (!in_array($c[0], [7, -2]))
                $keywords[] = current((array)Lang::spell('cat', $c[0], 1, $c[1]));
            else
                $keywords[] = Lang::game('cl', $c[1]);
        }
        if (isset($c[0]))
            $keywords[] = Lang::spell('cat', $c[0], 0);

        $desc  = $this->subject->parseText('description', MAX_LEVEL, SpellList::INTERACTIVE_NONE)[0];
        $desc .= ($desc ? ' ' : '').Lang::meta('description', 'genPage', [$this->subject->getField('name', true), $keywords[2].' '.$keywords[1]]);

        // parsedDescription. This is a Druid Glyph Item. A spell from World of Warcraft: Mists of Pandaria
        array_unshift($this->metaTags, ['name' => 'keywords', 'content' => [...$keywords, ...Lang::meta('tags', 'generic')]]);

        $this->buildBasicMetadata($desc, $this->subject->getField('iconString'));

        $this->buildLdJson();
    }
}

?>
