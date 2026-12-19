<?php

namespace Aowow;

if (!defined('AOWOW_REVISION'))
    die('illegal access');

if (!CLI)
    die('not in cli mode');


/*
 * Converts creature, gameobject, item and character models from the extracted client data into the files
 * static/js/modelviewer3d.js renders when the config MODELVIEWER_3D is enabled.
 *
 * Input (MPQ extract in setup/mpqdata/ or --datasrc, original folder names, model folders in <locale>/ or next to it):
 *   the DBCs in $dbcSourceFiles
 *   Creature/, Character/, Item/ObjectComponents/, Item/TextureComponents/, Spells/ (*.m2, *00.skin, *.blp),
 *   Particles/, Interface/Buttons/, Interface/Glues/Models/ and Textures/BakedNpcTextures/ (*.blp)
 *   World/ (only *.m2, *.skin, *.blp, not Maps/ or the .wmo files)
 *
 * Output:
 *   static/modelviewer/models/npc/<CreatureDisplayInfo.ID>.mvz
 *   static/modelviewer/models/object/<GameObjectDisplayInfo.ID>.mvz
 *   static/modelviewer/models/item/<ItemDisplayInfo.ID>.mvz      own model (weapons, helmets, ...) and/or what it looks like worn (body textures, geosets, cape)
 *   static/modelviewer/models/character/<race>-<gender>.mvz      playable characters with all their skins, faces, hair styles and facial features; the JS composites worn items onto their skin
 *   static/modelviewer/models/visuals.mvz                 effect models of item visuals and the visuals of enchantments
 *   static/modelviewer/models/mesh/<model path>.mvz       geometry of the highest LOD (.skin 00), bones with one idle animation, attachment points, particles, ribbons
 *   static/modelviewer/models/build.json                  progress, see openBuild()
 *   static/modelviewer/textures2/<texture path>.png
 *
 * .mvz: little-endian header (magic "AOMV", uint32 format version = FORMAT, uint32 offset of the data = 12), then the JSON
 * compressed as a zlib stream (gzcompress), which the browser inflates with pako
 *
 * WMO gameobjects (large buildings, ships) are not converted. Helmets on their own use the human male model.
 */

CLISetup::registerSetup("build", new class extends SetupScript
{
    protected array $info = array(
        'modelviewer'      => [[   ], CLISetup::ARGV_PARAM,    'Convert creature, gameobject and item models from the client data for the 3D viewer (config: MODELVIEWER_3D). Runs only when named explicitly.'],
        'npc-models'       => [['1'], CLISetup::ARGV_OPTIONAL, '...creature displays'],
        'object-models'    => [['2'], CLISetup::ARGV_OPTIONAL, '...gameobject displays'],
        'character-models' => [['3'], CLISetup::ARGV_OPTIONAL, '...playable races and genders'],
        'item-models'      => [['4'], CLISetup::ARGV_OPTIONAL, '...item displays and the visuals of enchantments']
    );

    protected array $dbcSourceFiles = ['creaturedisplayinfo', 'creaturedisplayinfoextra', 'creaturemodeldata', 'gameobjectdisplayinfo', 'itemdisplayinfo', 'charsections', 'charhairgeosets', 'characterfacialhairstyles', 'helmetgeosetvisdata', 'itemvisuals', 'itemvisualeffects', 'spellitemenchantment'];

    public bool $isOptional = true;

    protected array $requiredDirs = array(
        'static/modelviewer/models/npc/',
        'static/modelviewer/models/object/',
        'static/modelviewer/models/item/',
        'static/modelviewer/models/character/',
        'static/modelviewer/models/mesh/',
        'static/modelviewer/textures2/'
    );

    private const string DEST  = 'static/modelviewer/';
    private const string STATE = self::DEST.'models/build.json';

    // increase when the content of the mesh files changes, so they are all converted again;
    // static/js/modelviewer3d.js refuses files newer than its MVZ_FORMAT, so raise that one with it
    private const int FORMAT = 3;

    // model files, see the header of this file
    private const string EXT   = '.mvz';
    private const string MAGIC = 'AOMV';

    // M2 texture types
    private const int TEX_HARDCODED = 0;
    private const int TEX_BODY      = 1;
    private const int TEX_ITEM      = 2;
    private const int TEX_HAIR      = 6;
    private const int TEX_FUR       = 8;
    private const int TEX_MONSTER_1 = 11;

    // ItemDisplayInfo texture1 to texture8, in this order, map to these Item/TextureComponents/ folders
    private const array BODY_REGIONS = ['ArmUpperTexture', 'ArmLowerTexture', 'HandTexture', 'TorsoUpperTexture', 'TorsoLowerTexture', 'LegUpperTexture', 'LegLowerTexture', 'FootTexture'];

    // ChrRaces.ID => model folder, for the playable races items are shown on
    private const array CHAR_RACES = [1 => 'Human', 2 => 'Orc', 3 => 'Dwarf', 4 => 'NightElf', 5 => 'Scourge', 6 => 'Tauren', 7 => 'Gnome', 8 => 'Troll', 10 => 'BloodElf', 11 => 'Draenei'];

    // CharSections.BaseSection
    private const int CHARSECTION_SKIN      = 0;
    private const int CHARSECTION_FACE      = 1;
    private const int CHARSECTION_FACIAL    = 2;
    private const int CHARSECTION_HAIR      = 3;
    private const int CHARSECTION_UNDERWEAR = 4;

    // Item/ObjectComponents/<dir>/: [dir, model file suffix]; helmets exist per race and gender
    private const array ITEM_MODEL_DIRS = [['Weapon', ''], ['Shield', ''], ['Head', '_HuM'], ['Shoulder', ''], ['Quiver', ''], ['Ammo', ''], ['Pouch', '']];

    // file name suffix of helmets per ChrRaces.ID; every race and gender has its own model
    private const array HELMET_RACES = [1 => 'Hu', 2 => 'Or', 3 => 'Dw', 4 => 'Ni', 5 => 'Sc', 6 => 'Ta', 7 => 'Gn', 8 => 'Tr', 9 => 'Go', 10 => 'Be', 11 => 'Dr'];

    // CreatureDisplayInfoExtra.npcItemDisplay1 to 11 => inventory type
    private const array NPC_ITEM_SLOTS = [INVTYPE_HEAD, INVTYPE_SHOULDERS, INVTYPE_BODY, INVTYPE_CHEST, INVTYPE_WAIST, INVTYPE_LEGS, INVTYPE_FEET, INVTYPE_WRISTS, INVTYPE_HANDS, INVTYPE_TABARD, INVTYPE_CLOAK];

    // AnimationData.ID
    private const int ANIM_STAND        = 0;
    private const int ANIM_HANDS_CLOSED = 15;
    private const int ANIM_CLOSED       = 147;              // doors and chests

    private const int SEQ_EMBEDDED = 0x20;                  // keys are in the .m2, else in a separate .anim file
    private const int SEQ_ALIAS    = 0x40;

    // attachment points something can be put on: shield, hands, shoulders, head, sheaths on back and hips. On weapons 0 to 4 are for item visuals
    private const array ATTACHMENTS = [0, 1, 2, 3, 4, 5, 6, 11, 26, 27, 28, 30, 31, 32, 33];

    // key bone IDs of the fingers: [right hand, left hand]
    private const array FINGER_BONES = [[8, 9, 10, 11, 12], [13, 14, 15, 16, 17]];

    private const array QUAT_NEUTRAL = [0x7FFF, 0x7FFF, 0x7FFF, 0xFFFF];        // no rotation, as packed in the .m2
    private const int   OPAQUE       = 0x7FFF;                                  // fixed point 1.0

    // emitter types; the third one, along a spline, is not used by item visuals and rare elsewhere
    private const array EMITTERS      = [1, 2];             // rectangle, sphere
    private const int   PARTICLE_HEAD = 0x20000;            // flag: drawn as a picture, else only as a streak

    // bone flags: follows the camera
    private const int BONE_BILLBOARD = 0x48;

    private array $meshDone  = [];                          // meshKey => bool
    private array $texDone   = [];                          // texKey => bool
    private array $build     = [];                          // see openBuild()
    private int   $nWriteErr = 0;                           // output files that could not be written

    private array $itemDisplays = [];                       // ItemDisplayInfo.ID => row
    private array $hairGeo      = [];                       // race => gender => hair style => geoset
    private array $facialGeo    = [];                       // race => gender => facial hair style => geosets

    // the conversion reads gigabytes of client data, so a plain --build does not pull it in (nor its DBCs)
    private static function isRequested() : bool
    {
        return in_array('modelviewer', (array)CLISetup::getOpt('build'));
    }

    public function getRequiredDBCs() : array
    {
        return self::isRequested() ? $this->dbcSourceFiles : [];
    }

    public function generate() : bool
    {
        if (!self::isRequested())
        {
            CLI::write('[modelviewer] skipped, run it with --build=modelviewer', Log::LEVEL_INFO);
            return true;
        }

        $steps = array_slice(array_keys($this->info), 1);
        $todo  = array_keys(array_filter(CLISetup::getOpt(...$steps))) ?: $steps;

        if (!$this->openBuild($todo))
        {
            CLI::write('[modelviewer] could not write to '.self::DEST, Log::LEVEL_ERROR);
            return false;
        }

        $this->removeJsonModels();

        foreach (DB::Aowow()->selectAssoc('SELECT `raceId`, `sexId`, `variationId`, `geosetId` FROM dbc_charhairgeosets ORDER BY `id`') ?: [] as $chg)
            $this->hairGeo[$chg['raceId']][$chg['sexId']][$chg['variationId']] = $chg['geosetId'] ?: 1;

        // geoset5 is the eye glow of night elves, blood elves and undead
        foreach (DB::Aowow()->selectAssoc('SELECT `raceId`, `sexId`, `variationId`, `geoset1`, `geoset2`, `geoset3`, `geoset5` FROM dbc_characterfacialhairstyles') ?: [] as $cfhs)
            $this->facialGeo[$cfhs['raceId']][$cfhs['sexId']][$cfhs['variationId']] = [100 + $cfhs['geoset1'], 300 + $cfhs['geoset2'], 200 + $cfhs['geoset3'], 1700 + max(0, $cfhs['geoset5'])];

        $this->itemDisplays = DB::Aowow()->selectAssoc(
           'SELECT `id` AS ARRAY_KEY, `leftModelName`, `rightModelName`, `leftModelTexture`, `rightModelTexture`, `geosetGroup1`, `geosetGroup2`, `geosetGroup3`, `helmetGeosetVisId1`, `helmetGeosetVisId2`,
                   `texture1`, `texture2`, `texture3`, `texture4`, `texture5`, `texture6`, `texture7`, `texture8`, `itemVisualId`
            FROM   dbc_itemdisplayinfo
            ORDER BY `id`'
        ) ?: [];

        foreach ($todo as $step)
        {
            match ($step)
            {
                'npc-models'       => $this->creatures(),
                'object-models'    => $this->objects(),
                'character-models' => $this->characters(),
                'item-models'      => $this->items()
            };

            if ($this->nWriteErr)
            {
                CLI::write('[modelviewer] '.$this->nWriteErr.' files could not be written to '.self::DEST, Log::LEVEL_ERROR);
                return false;
            }

            $this->build['steps'] = array_values(array_unique(array_merge($this->build['steps'], [$step])));
            if (!$this->writeJson(self::STATE, $this->build))
                return false;
        }

        if (!empty($this->build['noTexture']))
            CLI::write('[modelviewer] particle effects were left out, as their texture is missing. Are Spells/, Particles/, Interface/Buttons/ and Interface/Glues/Models/ extracted? Add them and run it with --force once all steps are done.', Log::LEVEL_WARN);

        if ($open = array_diff($steps, $this->build['steps']))
            CLI::write('[modelviewer] the files of other steps are missing or from an earlier build. Still to run: --'.implode(' --', $open), Log::LEVEL_WARN);
        else if ($n = $this->countOutdated())
            CLI::write('[modelviewer] '.$n.' files are from an earlier build, as the client data for them is missing now', Log::LEVEL_WARN);

        return true;
    }

    /**
     * Decides which existing files can stay. Mesh and texture files written since the build started are not converted again,
     * so a build that was interrupted goes on where it stopped, with --force too.
     * A new build starts for --force, unless it continues an unfinished one with --force, and for the meshes when their format changes.
     *
     * build.json: format, models and textures:timestamps since when files are up to date, forced:started with --force, steps:finished ones,
     *             noTexture:particle effects were left out
     */
    private function openBuild(array $todo) : bool
    {
        $old   = file_exists(self::STATE) ? json_decode(file_get_contents(self::STATE), true) : null;
        $same  = ($old['format'] ?? 0) == self::FORMAT;
        $force = CLISetup::getOpt('force') && (!$same || empty($old['forced']) || !array_diff($todo, $old['steps']));

        if ($same && !$force)
        {
            $this->build = $old;
            if (array_diff($todo, $old['steps']))
                CLI::write('[modelviewer] continuing the build from '.date('Y-m-d H:i', $old['models']).', files written since then are kept', Log::LEVEL_INFO);
            return true;
        }

        $this->build = ['format' => 0, 'models' => 0, 'textures' => $old['textures'] ?? 0, 'forced' => $force, 'steps' => []];

        // the start is the time of the file system, as it can differ from the one of this machine
        if (!$this->writeJson(self::STATE, $this->build))
            return false;

        clearstatcache();
        $this->build['format'] = self::FORMAT;
        $this->build['models'] = filemtime(self::STATE);
        if ($force)
            $this->build['textures'] = $this->build['models'];

        return $this->writeJson(self::STATE, $this->build);
    }

    // saved at once, so the warning also comes when the build is interrupted and continued
    private function noteMissingTexture() : void
    {
        if (!empty($this->build['noTexture']))
            return;

        $this->build['noTexture'] = true;
        $this->writeJson(self::STATE, $this->build);
    }

    // model files of format 2 and older were plain .json, nothing reads them now;
    // UNIX_PATHS keeps the path comparable with STATE on Windows, else build.json gets deleted
    private function removeJsonModels() : void
    {
        $n = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::DEST.'models', \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS)) as $file)
            if ($file->isFile() && $file->getExtension() == 'json' && $file->getPathname() != self::STATE && unlink($file->getPathname()))
                $n++;

        if ($n)
            CLI::write('[modelviewer] removed '.$n.' .json model files of an earlier format', Log::LEVEL_INFO);
    }

    // $type: models or textures
    private function isUpToDate(string $file, string $type) : bool
    {
        return file_exists($file) && filemtime($file) >= $this->build[$type];
    }

    private function countOutdated() : int
    {
        $n = 0;
        foreach (['models' => 'models', 'textures2' => 'textures'] as $dir => $type)
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::DEST.$dir, \FilesystemIterator::SKIP_DOTS)) as $file)
                if ($file->isFile() && $file->getMTime() < $this->build[$type])
                    $n++;

        return $n;
    }

    private function creatures() : void
    {
        $hairTex = $furTex = [];
        foreach (DB::Aowow()->selectAssoc('SELECT `raceId`, `sexId`, `variationIndex`, `colorIndex`, `texture1` FROM dbc_charsections WHERE `baseSection` = %i AND `texture1` IS NOT NULL ORDER BY `id`', self::CHARSECTION_HAIR) ?: [] as $cs)
            $hairTex[$cs['raceId']][$cs['sexId']][$cs['variationIndex']][$cs['colorIndex']] = $cs['texture1'];

        foreach (DB::Aowow()->selectAssoc('SELECT `raceId`, `sexId`, `colorIndex`, `texture2` FROM dbc_charsections WHERE `baseSection` = %i AND `texture2` IS NOT NULL ORDER BY `id`', self::CHARSECTION_SKIN) ?: [] as $cs)
            $furTex[$cs['raceId']][$cs['sexId']][$cs['colorIndex']] = $cs['texture2'];

        $creatureDisplays = DB::Aowow()->selectAssoc(
           'SELECT    cdi.`id` AS ARRAY_KEY, cmd.`modelName`, cdi.`creatureModelScale`, cdi.`skin1`, cdi.`skin2`, cdi.`skin3`,
                      cdie.`id` AS "extraId", cdie.`displayRaceId`, cdie.`displaySexId`, cdie.`skinId`, cdie.`faceId`, cdie.`hairStyleId`, cdie.`hairColorId`, cdie.`facialHairId`, cdie.`textureString`,
                      cdie.`npcItemDisplay1`, cdie.`npcItemDisplay2`, cdie.`npcItemDisplay3`, cdie.`npcItemDisplay4`, cdie.`npcItemDisplay5`, cdie.`npcItemDisplay6`,
                      cdie.`npcItemDisplay7`, cdie.`npcItemDisplay8`, cdie.`npcItemDisplay9`, cdie.`npcItemDisplay10`, cdie.`npcItemDisplay11`
            FROM      dbc_creaturedisplayinfo cdi
            LEFT JOIN dbc_creaturemodeldata cmd ON cmd.`id` = cdi.`modelId`
            LEFT JOIN dbc_creaturedisplayinfoextra cdie ON cdie.`id` = cdi.`extraInfoId`
            ORDER BY  cdi.`id`'
        ) ?: [];

        $nOk = $nSkip = 0;
        $total = count($creatureDisplays);
        CLI::write('[modelviewer] converting '.$total.' creature displays');
        foreach ($creatureDisplays as $id => $cd)
        {
            if (!$cd['modelName'] || !($mesh = $this->convertMesh($cd['modelName'])))
            {
                $nSkip++;
                continue;
            }

            $dir  = dirname($mesh);
            $tex  = [];
            $geo  = null;
            foreach ([$cd['skin1'], $cd['skin2'], $cd['skin3']] as $i => $skin)
                if ($skin && ($t = $this->convertTexture($dir.'/'.$skin)))
                    $tex[self::TEX_MONSTER_1 + $i] = $t;

            if ($cd['extraId'])
            {
                [$race, $sex, $hairStyle] = [$cd['displayRaceId'], $cd['displaySexId'], $cd['hairStyleId']];

                if ($cd['textureString'] && ($t = $this->convertTexture('Textures/BakedNpcTextures/'.$cd['textureString'])))
                    $tex[self::TEX_BODY] = $t;

                // bald styles have no texture, but beards are drawn with it too. Use the one of another style with the same color then
                $h = $hairTex[$race][$sex][$hairStyle][$cd['hairColorId']] ?? array_find(array_column($hairTex[$race][$sex] ?? [], $cd['hairColorId']), fn($x) => !!$x);
                if ($h && ($t = $this->convertTexture($h)))
                    $tex[self::TEX_HAIR] = $t;

                if (($f = $furTex[$race][$sex][$cd['skinId']] ?? null) && ($t = $this->convertTexture($f)))
                    $tex[self::TEX_FUR] = $t;

                $geo = array_merge([0, $this->hairGeo[$race][$sex][$hairStyle] ?? 1], $this->facialGeo[$race][$sex][$cd['facialHairId']] ?? [101, 301, 201]);
            }

            $out = ['mesh' => $mesh, 'tex' => (object)$tex, 'scale' => round($cd['creatureModelScale'], 3)];
            if ($geo !== null)
            {
                $out['geosets'] = array_values(array_unique($geo));
                $out['race']    = $race;
                $out['sex']     = $sex;

                // the body textures of the items are baked into the NPC's own texture. Without one it is put together like a player character
                if (!isset($tex[self::TEX_BODY]) && isset(self::CHAR_RACES[$race]))
                    $out['look'] = [$cd['skinId'], $cd['faceId'], $hairStyle, $cd['hairColorId'], $cd['facialHairId']];

                foreach (self::NPC_ITEM_SLOTS as $i => $slot)
                {
                    $itemId = $cd['npcItemDisplay'.($i + 1)];
                    $idi    = $this->itemDisplays[$itemId] ?? null;
                    if ($idi && (isset($out['look']) || $slot == INVTYPE_TABARD || $idi['geosetGroup1'] || $idi['geosetGroup2'] || $idi['geosetGroup3'] || $idi['leftModelName'] || $idi['rightModelName'] || $idi['leftModelTexture']))
                        $out['worn'][] = [$slot, $itemId];
                }
            }

            if ($this->writeModel(self::DEST.'models/npc/'.$id.self::EXT, $out))
                $nOk++;

            if (($nOk + $nSkip) % 500 == 0)
                CLI::write(' - '.($nOk + $nSkip).'/'.$total, Log::LEVEL_ALWAYS, true, true);
        }
        CLI::write('[modelviewer] creature displays: '.$nOk.' written, '.$nSkip.' without model data', Log::LEVEL_OK);
    }

    private function objects() : void
    {
        $nOk = $nSkip = 0;
        $objectModels = DB::Aowow()->selectCol('SELECT `id` AS ARRAY_KEY, `modelName` FROM dbc_gameobjectdisplayinfo ORDER BY `id`') ?: [];
        CLI::write('[modelviewer] converting '.count($objectModels).' gameobject displays');
        foreach ($objectModels as $id => $model)
        {
            if (!$model || preg_match('/\.wmo$/i', $model) || !($mesh = $this->convertMesh($model)))
            {
                $nSkip++;
                continue;
            }

            if ($this->writeModel(self::DEST.'models/object/'.$id.self::EXT, ['mesh' => $mesh, 'tex' => new \stdClass(), 'scale' => 1]))
                $nOk++;
        }
        CLI::write('[modelviewer] gameobject displays: '.$nOk.' written, '.$nSkip.' without model data or WMO', Log::LEVEL_OK);
    }

    private function items() : void
    {
        $visuals = $this->convertVisuals();

        $helmetVis = DB::Aowow()->selectAssoc('SELECT `id` AS ARRAY_KEY, `hideGeoset1`, `hideGeoset2`, `hideGeoset3`, `hideGeoset4`, `hideGeoset5` FROM dbc_helmetgeosetvisdata') ?: [];

        $nOk = $nSkip = 0;
        CLI::write('[modelviewer] converting '.count($this->itemDisplays).' item displays');
        foreach ($this->itemDisplays as $id => $idi)
        {
            $out = [];

            // own model: left one (left shoulder, main weapon), else the right one
            [$model, $texture] = $idi['leftModelName'] ? [$idi['leftModelName'], $idi['leftModelTexture']] : [$idi['rightModelName'], $idi['rightModelTexture']];
            if ($model)
            {
                $base = self::modelName($model);
                foreach (self::ITEM_MODEL_DIRS as [$dir, $suffix])
                {
                    if (!($mesh = $this->convertMesh('Item/ObjectComponents/'.$dir.'/'.$base.$suffix)))
                        continue;

                    $tex = [];
                    if ($texture && ($t = $this->convertTexture(dirname($mesh).'/'.$texture)))
                        $tex[self::TEX_ITEM] = $t;

                    $out += ['mesh' => $mesh, 'tex' => (object)$tex, 'scale' => 1];
                    if (isset($visuals[$idi['itemVisualId']]))
                        $out['visual'] = $idi['itemVisualId'];

                    if ($dir == 'Shoulder' && $idi['leftModelName'] && $idi['rightModelName'] && ($right = $this->convertMesh('Item/ObjectComponents/Shoulder/'.self::modelName($idi['rightModelName']))))
                    {
                        $t = $idi['rightModelTexture'] ? $this->convertTexture(dirname($right).'/'.$idi['rightModelTexture']) : null;
                        $out['right'] = ['mesh' => $right, 'tex' => (object)($t ? [self::TEX_ITEM => $t] : [])];
                    }
                    else if ($dir == 'Shoulder' && !$idi['leftModelName'])
                        $out['right'] = true;               // the only model is for the right shoulder

                    if ($dir == 'Head')
                    {
                        foreach (self::HELMET_RACES as $race => $code)
                            foreach (['M', 'F'] as $sex => $g)
                                if ($helmet = $this->convertMesh('Item/ObjectComponents/Head/'.$base.'_'.$code.$g))
                                    $out['head'][$race.'-'.$sex] = $helmet;

                        // per gender: race masks for hair, the three facial hair groups and ears
                        foreach ([$idi['helmetGeosetVisId1'], $idi['helmetGeosetVisId2']] as $sex => $visId)
                            if ($vis = $helmetVis[$visId] ?? null)
                                $out['hide'][$sex] = array_values($vis);

                        if (isset($out['hide']))
                            $out['hide'] = (object)$out['hide'];
                    }

                    break;
                }
            }

            // worn on a character: body texture per region and gender, geoset groups, cape texture
            $regions = [];
            foreach (self::BODY_REGIONS as $i => $regionDir)
            {
                if (!($name = $idi['texture'.($i + 1)]))
                    continue;

                $byGender = [];
                foreach (['M', 'F'] as $g)
                {
                    foreach ([$name.'_'.$g, $name.'_U', $name] as $file)
                        if ($t = $this->convertTexture('Item/TextureComponents/'.$regionDir.'/'.$file))
                            break;

                    $byGender[] = $t;
                }

                if ($byGender[0] || $byGender[1])
                    $regions[$i] = $byGender;
            }

            $cape = (!$model && $idi['leftModelTexture']) ? $this->convertTexture('Item/ObjectComponents/Cape/'.$idi['leftModelTexture']) : null;

            $geosets = [$idi['geosetGroup1'], $idi['geosetGroup2'], $idi['geosetGroup3']];
            if ($regions || $cape || array_filter($geosets))
                $out['wear'] = ['regions' => (object)$regions, 'geosets' => $geosets, 'cape' => $cape];

            if (!$out)
            {
                $nSkip++;
                continue;
            }

            if ($this->writeModel(self::DEST.'models/item/'.$id.self::EXT, $out))
                $nOk++;

            if (($nOk + $nSkip) % 1000 == 0)
                CLI::write(' - '.($nOk + $nSkip).'/'.count($this->itemDisplays), Log::LEVEL_ALWAYS, true, true);
        }
        CLI::write('[modelviewer] item displays: '.$nOk.' written, '.$nSkip.' without model or textures', Log::LEVEL_OK);
    }

    // glows and other effects on weapons
    /** @return array ItemVisuals.ID => mesh key or null per attachment point 0 to 4 */
    private function convertVisuals() : array
    {
        $effects = $visuals = $enchants = $missing = [];
        foreach (DB::Aowow()->selectCol('SELECT `id` AS ARRAY_KEY, `modelName` FROM dbc_itemvisualeffects') ?: [] as $id => $model)
            if ($model && !($effects[$id] = $this->convertMesh($model)))
                $missing[$id] = $model;

        foreach (DB::Aowow()->selectAssoc('SELECT `id` AS ARRAY_KEY, `visualEffectId1`, `visualEffectId2`, `visualEffectId3`, `visualEffectId4`, `visualEffectId5` FROM dbc_itemvisuals') ?: [] as $id => $ids)
        {
            // some rows contain numbers that are no effects
            $models = array_map(fn($x) => $effects[$x] ?? null, array_values($ids));
            if (array_filter($models))
                $visuals[$id] = $models;
        }

        foreach (DB::Aowow()->selectCol('SELECT `id` AS ARRAY_KEY, `itemVisualId` FROM dbc_spellitemenchantment WHERE `itemVisualId` > 0') ?: [] as $id => $visualId)
            if (isset($visuals[$visualId]))
                $enchants[$id] = $visualId;

        if (count($missing) * 2 > count($effects))
            CLI::write('[modelviewer] '.count($missing).' of '.count($effects).' effect models for item visuals are missing. Is Spells/ extracted?', Log::LEVEL_WARN);

        if ($this->writeModel(self::DEST.'models/visuals'.self::EXT, ['visuals' => (object)$visuals, 'enchants' => (object)$enchants]))
            CLI::write('[modelviewer] item visuals: '.count($visuals).' written, used by '.count($enchants).' enchantments', Log::LEVEL_OK);

        return $visuals;
    }

    // playable races and genders with every look a character can have, to put worn items on
    private function characters() : void
    {
        $sections = [];
        foreach (DB::Aowow()->selectAssoc('SELECT `raceId`, `sexId`, `baseSection`, `variationIndex`, `colorIndex`, `texture1`, `texture2`, `texture3` FROM dbc_charsections WHERE `raceId` IN %in ORDER BY `id`', array_keys(self::CHAR_RACES)) ?: [] as $cs)
            $sections[$cs['raceId']][$cs['sexId']][$cs['baseSection']][$cs['variationIndex']][$cs['colorIndex']] ??= [$cs['texture1'], $cs['texture2'], $cs['texture3']];

        $tex = fn(?string $f) : ?string => $f ? $this->convertTexture($f) : null;
        $nOk = 0;
        foreach (self::CHAR_RACES as $race => $folder)
        {
            foreach (['Male', 'Female'] as $sex => $gender)
            {
                if (!($mesh = $this->convertMesh('Character/'.$folder.'/'.$gender.'/'.$folder.$gender)))
                {
                    CLI::write('[modelviewer] no character model for '.$folder.' '.$gender, Log::LEVEL_WARN);
                    continue;
                }

                $s   = $sections[$race][$sex] ?? [];
                $out = ['mesh' => $mesh, 'skins' => [], 'faces' => [], 'facial' => [], 'hair' => []];

                // by color: skin, fur, underwear (pelvis, torso)
                foreach ($s[self::CHARSECTION_SKIN][0] ?? [] as $color => $t)
                {
                    $u = $s[self::CHARSECTION_UNDERWEAR][0][$color] ?? [null, null];
                    $out['skins'][$color] = [$tex($t[0]), $tex($t[1]), $tex($u[0]), $tex($u[1])];
                }

                // by style and skin color: lower and upper half of the face
                foreach ($s[self::CHARSECTION_FACE] ?? [] as $style => $colors)
                    foreach ($colors as $color => $t)
                        $out['faces'][$style][$color] = [$tex($t[0]), $tex($t[1])];

                // by style: geosets and, by hair color, lower and upper half of the face
                foreach ($this->facialGeo[$race][$sex] ?? [] as $style => $geosets)
                {
                    $out['facial'][$style] = ['geosets' => $geosets, 'tex' => []];
                    foreach ($s[self::CHARSECTION_FACIAL][$style] ?? [] as $color => $t)
                        if ($t[0] || $t[1])
                            $out['facial'][$style]['tex'][$color] = [$tex($t[0]), $tex($t[1])];
                }

                // by style: geoset and, by hair color, hair and the scalp on the lower and upper half of the face
                foreach ($this->hairGeo[$race][$sex] ?? [] as $style => $geoset)
                {
                    $out['hair'][$style] = ['geoset' => $geoset, 'tex' => []];
                    foreach ($s[self::CHARSECTION_HAIR][$style] ?? [] as $color => $t)
                        $out['hair'][$style]['tex'][$color] = [$tex($t[0]), $tex($t[1]), $tex($t[2])];
                }

                if ($this->writeModel(self::DEST.'models/character/'.$race.'-'.$sex.self::EXT, $out))
                    $nOk++;
            }
        }
        CLI::write('[modelviewer] characters: '.$nOk.' written', Log::LEVEL_OK);
    }

    // client files may sit in the locale directory (setup/mpqdata/enus/Creature/...) or next to it
    private function findSource(string $file) : ?string
    {
        $dirs = [''];
        foreach (CLISetup::$locales as $loc)
            $dirs = array_merge($dirs, $loc->gameDirs());

        foreach (array_unique($dirs) as $dir)
        {
            $path = CLI::nicePath($file, CLISetup::$srcDir, $dir);
            if (CLISetup::fileExists($path))
                return $path;
        }

        return null;
    }

    private static function normalizePath(string $path) : string
    {
        return strtolower(str_replace('\\', '/', $path));
    }

    private static function modelName(string $file) : string
    {
        return preg_replace('/\.(mdx|mdl|m2)$/i', '', $file);
    }

    /** @return ?string mesh key (lowercase model path without extension) */
    private function convertMesh(string $modelPath) : ?string
    {
        $key = preg_replace('/\.(mdx|mdl|m2)$/', '', self::normalizePath($modelPath));
        if (isset($this->meshDone[$key]))
            return $this->meshDone[$key] ? $key : null;

        $this->meshDone[$key] = false;

        $out = self::DEST.'models/mesh/'.$key.self::EXT;
        if ($this->isUpToDate($out, 'models'))
        {
            $this->meshDone[$key] = true;
            return $key;
        }

        $m2File   = $this->findSource($key.'.m2');
        $skinFile = $this->findSource($key.'00.skin');
        if (!$m2File || !$skinFile)
            return null;

        $m2   = file_get_contents($m2File);
        $skin = file_get_contents($skinFile);
        if (substr($m2, 0, 4) != 'MD20' || substr($skin, 0, 4) != 'SKIN')
            return null;

        try
        {
            $json = $this->parseMesh($m2, $skin, str_starts_with($key, 'world/') ? [self::ANIM_CLOSED, self::ANIM_STAND] : [self::ANIM_STAND]);
        }
        catch (\UnexpectedValueException $e)
        {
            CLI::write('[modelviewer] '.$m2File.': '.$e->getMessage(), Log::LEVEL_WARN);
            return null;
        }

        if (!$json)
            return null;

        if (!$this->writeModel($out, $json))
            return null;

        $this->meshDone[$key] = true;
        return $key;
    }

    /**
     * @param int[] $idleAnims animations to look for, best first
     * @return ?array mesh data for the JSON file, null when the model has neither geometry nor particles
     * @throws \UnexpectedValueException when a count or offset points outside the file
     */
    private function parseMesh(string $m2, string $skin, array $idleAnims) : ?array
    {
        $arr = fn(string $d, int $o) : array => array_values(self::unpackAt('V2', $d, $o, 8));

        // M2 header (WotLK, version 264)
        [$nVerts, $oVerts] = $arr($m2, 0x3C);
        [$nTex,   $oTex]   = $arr($m2, 0x50);
        [$nMat,   $oMat]   = $arr($m2, 0x70);
        [$nTexLU, $oTexLU] = $arr($m2, 0x80);

        $texLookup = $nTexLU ? array_values(self::unpackAt('v'.$nTexLU, $m2, $oTexLU, 2 * $nTexLU)) : [];

        $textures = [];
        for ($i = 0; $i < $nTex; $i++)
        {
            ['type' => $type, 'len' => $len, 'ofs' => $ofs] = self::unpackAt('Vtype/Vflags/Vlen/Vofs', $m2, $oTex + $i * 16, 16);
            $file = null;
            if ($type == self::TEX_HARDCODED && $len > 1)
                $file = $this->convertTexture(rtrim(substr($m2, $ofs, $len), "\0"));

            $textures[] = ['type' => $type, 'file' => $file];
        }

        $materials = [];
        for ($i = 0; $i < $nMat; $i++)
            $materials[] = array_values(self::unpackAt('v2', $m2, $oMat + $i * 4, 4));

        [$nSeq, $oSeq] = $arr($m2, 0x1C);
        $sequences = [];
        for ($i = 0; $i < $nSeq; $i++)
            $sequences[] = self::unpackAt('vid/vvariation/Vlength/x4/Vflags/vfrequency/x10/Vblend/x30/valias', $m2, $oSeq + $i * 64, 64);

        $idle = null;
        foreach ($idleAnims as $animId)
            if (($idle = self::findSequence($sequences, $animId)) !== null)
                break;

        // skin profile
        [$nSV,  $oSV]  = $arr($skin, 0x04);
        [$nIdx, $oIdx] = $arr($skin, 0x0C);
        [$nSub, $oSub] = $arr($skin, 0x1C);
        [$nBat, $oBat] = $arr($skin, 0x24);

        // many effects consist only of particles
        $rig = fn(array $w, array $vb) : array => $this->parseRig($m2, $sequences, $idle, $w, $vb, array_column($textures, 'file'), $materials);
        if (!$nSV || !$nIdx)
        {
            $out = $rig([], []);
            if (empty($out['particles']) && empty($out['ribbons']))
                return null;

            $box = array_map(fn($x) => round($x, 3), array_values(self::unpackAt('g6', $m2, 0xA0, 24)));
            return ['v' => [], 'n' => [], 'uv' => [], 'i' => [], 'b' => [], 'tex' => $textures, 'box' => array_chunk($box, 3)] + $out;
        }

        $pos = $nrm = $uv = $weights = $vBones = [];
        $min = [INF, INF, INF];
        $max = [-INF, -INF, -INF];
        foreach (self::unpackAt('v'.$nSV, $skin, $oSV, 2 * $nSV) as $vIdx)
        {
            if ($vIdx >= $nVerts)
                return null;

            // pos float[3], boneWeights uint8[4], boneIndices uint8[4], normal float[3], texCoords float[2][2]
            $v = array_values(self::unpackAt('g3p/C4w/C4b/g3n/g2t', $m2, $oVerts + $vIdx * 48, 48));
            for ($j = 0; $j < 3; $j++)
            {
                $pos[] = round($v[$j], 4);
                $nrm[] = round($v[11 + $j], 3);
                $min[$j] = min($min[$j], $v[$j]);
                $max[$j] = max($max[$j], $v[$j]);
            }
            $uv[] = round($v[14], 4);
            $uv[] = round($v[15], 4);
            for ($j = 3; $j < 7; $j++)
            {
                $weights[] = $v[$j];
                $vBones[]  = $v[$j] ? $v[$j + 4] : 0;
            }
        }

        $submeshes = [];
        for ($i = 0; $i < $nSub; $i++)
            $submeshes[] = self::unpackAt('vid/vlevel/vvStart/vvCount/viStart/viCount', $skin, $oSub + $i * 48, 48);

        $batches = [];
        for ($i = 0; $i < $nBat; $i++)
        {
            $b = self::unpackAt('Cflags/cprio/vshader/vsub/vgeoIdx/vcolor/vmat/vlayer/vtexCount/vtexCombo/vcoordCombo/vweightCombo/vuvCombo', $skin, $oBat + $i * 24, 24);
            if (!($sm = $submeshes[$b['sub']] ?? null))
                continue;

            [$matFlags, $blend] = $materials[$b['mat']] ?? [0, 0];
            $batch = array(
                's' => $sm['iStart'] + ($sm['level'] << 16),
                'c' => $sm['iCount'],
                'g' => $sm['id'],
                't' => $texLookup[$b['texCombo']] ?? -1,
                'b' => $blend,
                'f' => $matFlags,
                'l' => $b['layer'],
                'p' => $b['prio']
            );

            if ($tracks = $this->parseBatchTracks($m2, $idle, $b['color'], $b['weightCombo'], $b['uvCombo']))
                $batch += $tracks;

            $batches[] = $batch;
        }

        // triangle indices point into the skin's vertex list, not the M2's
        $indices = array_values(self::unpackAt('v'.$nIdx, $skin, $oIdx, 2 * $nIdx));
        if (max($indices) >= $nSV)
            return null;

        return array(
            'v'   => $pos,
            'n'   => $nrm,
            'uv'  => $uv,
            'i'   => $indices,
            'b'   => $batches,
            'tex' => $textures,
            'box' => [array_map(fn($x) => round($x, 3), $min), array_map(fn($x) => round($x, 3), $max)]
        ) + $rig($weights, $vBones);
    }

    /**
     * Bones with the keys of one idle animation. Models that never move get no bones.
     *
     * @param array[] $sequences all animations; $idle: the one to use
     * @param int[] $weights 4 bone weights per vertex
     * @param int[] $vBones  4 bone indices per vertex
     * @return array [w:vertex weights, wb:vertex bones, bones:[[parent, flags, pivot, translation, rotation, scale]], len:ms, blend:ms, gs:[ms], grip:[right, left], att:[attachmentId => [bone, position]], particles: see parseParticles(), ribbons: see parseRibbons()]
     * @throws \UnexpectedValueException when a count or offset points outside the file
     */
    private function parseRig(string $m2, array $sequences, ?int $idle, array $weights, array $vBones, array $textures, array $materials) : array
    {
        $arr = fn(int $o) : array => array_values(self::unpackAt('V2', $m2, $o, 8));

        [$nGlobal, $oGlobal] = $arr(0x14);
        [$nBones,  $oBones]  = $arr(0x2C);
        [$nAtt,    $oAtt]    = $arr(0xF0);

        $closed = self::findSequence($sequences, self::ANIM_HANDS_CLOSED);

        $bones = $keyBones = [];
        for ($i = 0; $i < $nBones; $i++)
        {
            $o = $oBones + $i * 88;
            $b = self::unpackAt('Vkey/Vflags/vparent', $m2, $o, 16);
            $bones[$i] = array(
                $b['parent'] < $i ? $b['parent'] : -1,
                $b['flags'],
                array_map(fn($x) => round($x, 4), array_values(self::unpackAt('g3', $m2, $o + 76, 12))),
                $this->parseTrack($m2, $o + 16, $idle, 'g3', 12, [0, 0, 0]),
                $this->parseTrack($m2, $o + 36, $idle, 'v4', 8, self::QUAT_NEUTRAL),
                $this->parseTrack($m2, $o + 56, $idle, 'g3', 12, [1, 1, 1])
            );
            $keyBones[$i] = $b['key'];
        }

        $attachments = [];
        for ($i = 0; $i < $nAtt; $i++)
        {
            $a = self::unpackAt('Vid/vbone/x2/g3p', $m2, $oAtt + $i * 40, 20);
            if (in_array($a['id'], self::ATTACHMENTS) && isset($bones[$a['bone']]))
                $attachments[$a['id']] ??= [$a['bone'], [round($a['p1'], 4), round($a['p2'], 4), round($a['p3'], 4)]];
        }

        $particles = $this->parseParticles($m2, $idle, $textures);
        $ribbons   = $this->parseRibbons($m2, $idle, $textures, $materials);

        // keep what moves a vertex, an attachment point or an emitter
        $used = [];
        foreach (array_merge(array_keys(array_count_values($vBones)), array_column($attachments, 0), array_column($particles, 'bone'), array_column($ribbons, 'bone')) as $i)
            for (; $i >= 0 && !isset($used[$i]); $i = $bones[$i][0])
            {
                if (!isset($bones[$i]))
                    throw new \UnexpectedValueException('missing bone '.$i);

                $used[$i] = true;
            }

        $timing = array(
            'len' => $idle !== null ? $sequences[$idle]['length'] : 0,
            'gs'  => $nGlobal ? array_values(self::unpackAt('V'.$nGlobal, $m2, $oGlobal, 4 * $nGlobal)) : []
        );

        if (!$attachments && !$particles && !$ribbons && !array_filter(array_keys($used), fn($i) => ($bones[$i][1] & self::BONE_BILLBOARD) || $bones[$i][3] || $bones[$i][4] || $bones[$i][5]))
            return $timing;

        ksort($used);
        $newIdx = array_flip(array_keys($used));

        // finger rotations of a hand that holds something
        $grip = [];
        if ($closed !== null)
        {
            foreach (self::FINGER_BONES as $hand => $fingers)
            {
                $inHand = [];
                foreach ($bones as $i => [$parent, ])
                {
                    if (!in_array($keyBones[$i], $fingers) && !isset($inHand[$parent]))
                        continue;

                    $inHand[$i] = true;
                    if (isset($used[$i]))
                        $grip[$hand][$newIdx[$i]] = array_slice($this->parseTrack($m2, $oBones + $i * 88 + 36, $closed, 'v4', 8, self::QUAT_NEUTRAL)[2] ?? self::QUAT_NEUTRAL, 0, 4);
                }
            }
        }

        $out = $timing + array(
            'w'     => $weights,
            'wb'    => array_map(fn($x) => $newIdx[$x], $vBones),
            'bones' => [],
            'blend' => $idle !== null ? $sequences[$idle]['blend'] : 0
        );

        foreach ($used as $i => $_)
        {
            $bones[$i][0] = $newIdx[$bones[$i][0]] ?? -1;
            $out['bones'][] = $bones[$i];
        }

        if (count($grip) == 2)
            $out['grip'] = [(object)$grip[0], (object)$grip[1]];

        if ($attachments)
            $out['att'] = (object)array_map(fn($a) => [$newIdx[$a[0]], $a[1]], $attachments);

        foreach (['particles' => $particles, 'ribbons' => $ribbons] as $k => $emitters)
            if ($emitters)
                $out[$k] = array_map(fn($e) => ['bone' => $newIdx[$e['bone']]] + $e, $emitters);

        return $out;
    }

    /**
     * What changes the look of a batch over time.
     *
     * @return array [rgb:color, a:[alpha tracks], uv:texture translation], see parseTrack(); each only when it has an effect
     * @throws \UnexpectedValueException when a count or offset points outside the file
     */
    private function parseBatchTracks(string $m2, ?int $idle, int $color, int $weightCombo, int $uvCombo) : array
    {
        $arr    = fn(int $o) : array => array_values(self::unpackAt('V2', $m2, $o, 8));
        $lookup = function (int $o, int $i) use ($m2, $arr) : int
        {
            [$n, $ofs] = $arr($o);
            return $i < $n ? self::unpackAt('v', $m2, $ofs + $i * 2, 2)[1] : 0xFFFF;
        };

        $out = $alpha = [];

        [$n, $o] = $arr(0x48);
        if ($color < $n)
        {
            $out['rgb'] = $this->parseTrack($m2, $o + $color * 40, $idle, 'g3', 12, [1, 1, 1]);
            $alpha[]    = $this->parseTrack($m2, $o + $color * 40 + 20, $idle, 'v', 2, [self::OPAQUE]);
        }

        [$n, $o] = $arr(0x58);
        if (($i = $lookup(0x90, $weightCombo)) < $n)
            $alpha[] = $this->parseTrack($m2, $o + $i * 20, $idle, 'v', 2, [self::OPAQUE]);

        [$n, $o] = $arr(0x60);
        if (($i = $lookup(0x98, $uvCombo)) < $n)
            $out['uv'] = $this->parseTrack($m2, $o + $i * 60, $idle, 'g3', 12, [0, 0, 0]);

        $out['a'] = array_values(array_filter($alpha));

        return array_filter($out);
    }

    /**
     * @param (?string)[] $textures texture key per texture of the model
     * @return array[] emitters with values that differ from 0 (on:1) as tracks, see parseTrack(), and the changes over the life of a particle as [times 0 to 1, values]
     * @throws \UnexpectedValueException when a count or offset points outside the file
     */
    private function parseParticles(string $m2, ?int $idle, array $textures) : array
    {
        [$n, $o] = array_values(self::unpackAt('V2', $m2, 0x128, 8));

        $out = [];
        for ($i = 0; $i < $n; $i++, $o += 476)
        {
            $p = self::unpackAt('Vid/Vflags/g3pos/vbone/vtex/x16/Cblend/Ctype/x6/vrows/vcols', $m2, $o, 0x34);
            if (!in_array($p['type'], self::EMITTERS))
                continue;

            if (!isset($textures[$p['tex']]))
            {
                $this->noteMissingTexture();
                continue;
            }

            $e = array(
                'bone'  => $p['bone'],
                'pos'   => [round($p['pos1'], 4), round($p['pos2'], 4), round($p['pos3'], 4)],
                'flags' => $p['flags'],
                'tex'   => $textures[$p['tex']],
                'blend' => $p['blend'],
                'type'  => $p['type'],
                'grid'  => [max(1, $p['rows']), max(1, $p['cols'])]
            );

            foreach (['speed' => 0x34, 'speedVar' => 0x48, 'vRange' => 0x5C, 'hRange' => 0x70, 'gravity' => 0x84, 'life' => 0x98, 'rate' => 0xB0, 'length' => 0xC8, 'width' => 0xDC, 'zSource' => 0xF0] as $k => $ofs)
                if ($t = $this->parseTrack($m2, $o + $ofs, $idle, 'g', 4, [0]))
                    $e[$k] = $t;

            if ($t = $this->parseTrack($m2, $o + 0x1C8, $idle, 'C', 1, [1]))
                $e['on'] = $t;

            if (empty($e['life']) || empty($e['rate']))
                continue;

            $e['color'] = $this->parseLifeTrack($m2, $o + 0x104, 'g3', 12, 255);
            $e['alpha'] = $this->parseLifeTrack($m2, $o + 0x114, 'v',   2, self::OPAQUE);
            $e['scale'] = $this->parseLifeTrack($m2, $o + 0x124, 'g2',  8, 1);
            $e['cell']  = $this->parseLifeTrack($m2, $o + ($p['flags'] & self::PARTICLE_HEAD ? 0x13C : 0x14C), 'v', 2, 1);

            foreach (['lifeVar' => 0xAC, 'rateVar' => 0xC4, 'scaleVar' => 0x134, 'tail' => 0x15C, 'twinkleSpeed' => 0x160, 'twinkle' => 0x164, 'twinkleMin' => 0x168, 'twinkleMax' => 0x16C, 'drag' => 0x174, 'angle' => 0x178, 'angleVar' => 0x17C, 'spin' => 0x180, 'spinVar' => 0x184] as $k => $ofs)
                $e[$k] = round(self::unpackAt('g', $m2, $o + $ofs, 4)[1], 4);

            // push along a vector for the first seconds
            $wind = array_map(fn($x) => round($x, 4), array_values(self::unpackAt('g4', $m2, $o + 0x1A0, 16)));
            if ($wind[3] && array_filter(array_slice($wind, 0, 3)))
                $e['wind'] = $wind;

            $out[] = array_filter($e, fn($x) => $x !== null && $x !== 0.0);
        }

        return $out;
    }

    /**
     * @param (?string)[] $textures  texture key per texture of the model
     * @param array[]     $materials [flags, blend mode]
     * @return array[] bands drawn behind a moving bone
     * @throws \UnexpectedValueException when a count or offset points outside the file
     */
    private function parseRibbons(string $m2, ?int $idle, array $textures, array $materials) : array
    {
        [$n, $o] = array_values(self::unpackAt('V2', $m2, 0x120, 8));

        $out = [];
        for ($i = 0; $i < $n; $i++, $o += 176)
        {
            $r   = self::unpackAt('Vid/Vbone/g3pos/VnTex/VoTex/VnMat/VoMat', $m2, $o, 0x24);
            $end = self::unpackAt('gperSec/glife/ggravity', $m2, $o + 0x74, 12);
            if (!$r['nTex'] || !$r['nMat'] || $end['perSec'] <= 0 || $end['life'] <= 0)
                continue;

            $tex = $textures[self::unpackAt('v', $m2, $r['oTex'], 2)[1]] ?? null;
            if (!$tex)
            {
                $this->noteMissingTexture();
                continue;
            }

            $out[] = array_filter(array(
                'bone'    => $r['bone'],
                'pos'     => [round($r['pos1'], 4), round($r['pos2'], 4), round($r['pos3'], 4)],
                'tex'     => $tex,
                'blend'   => $materials[self::unpackAt('v', $m2, $r['oMat'], 2)[1]][1] ?? 0,
                'perSec'  => round($end['perSec'], 4),
                'life'    => round($end['life'], 4),
                'gravity' => round($end['gravity'], 4),
                'rgb'     => $this->parseTrack($m2, $o + 0x24, $idle, 'g3', 12, [1, 1, 1]),
                'a'       => $this->parseTrack($m2, $o + 0x38, $idle, 'v', 2, [self::OPAQUE]),
                'above'   => $this->parseTrack($m2, $o + 0x4C, $idle, 'g', 4, [0]),
                'below'   => $this->parseTrack($m2, $o + 0x60, $idle, 'g', 4, [0]),
                'on'      => $this->parseTrack($m2, $o + 0x98, $idle, 'C', 1, [1])
            ), fn($x) => $x !== null);
        }

        return $out;
    }

    /**
     * @return ?array [times 0 to 1, values (flat)], null without keys
     * @throws \UnexpectedValueException when a count or offset points outside the file
     */
    private function parseLifeTrack(string $m2, int $offset, string $format, int $size, int $one) : ?array
    {
        ['nt' => $nt, 'ot' => $ot, 'nv' => $nv, 'ov' => $ov] = self::unpackAt('Vnt/Vot/Vnv/Vov', $m2, $offset, 16);
        if (!$nt || $nt != $nv)
            return null;

        $times  = array_map(fn($x) => round($x / self::OPAQUE, 4), array_values(self::unpackAt('v'.$nt, $m2, $ot, 2 * $nt)));
        $values = [];
        for ($i = 0; $i < $nv; $i++)
            foreach (self::unpackAt($format, $m2, $ov + $i * $size, $size) as $x)
                $values[] = round($x / $one, 4);

        return [$times, $values];
    }

    // Of the variations of an animation the client picks one at random after each pass. Take the one it shows most.
    private static function findSequence(array $sequences, int $animId) : ?int
    {
        $best = null;
        foreach ($sequences as $i => $s)
            if ($s['id'] == $animId && $s['flags'] & (self::SEQ_EMBEDDED | self::SEQ_ALIAS) && ($best === null || $s['frequency'] > $sequences[$best]['frequency']))
                $best = $i;

        for ($n = 0; $best !== null && $sequences[$best]['flags'] & self::SEQ_ALIAS && $n < count($sequences); $n++)
        {
            $next = $sequences[$best]['alias'];
            if ($next == $best || !isset($sequences[$next]))
                break;

            $best = $next;
        }

        return $best;
    }

    /**
     * @return ?array [global sequence or -1, times, values (flat), 1 if not interpolated], null when it has no effect
     * @throws \UnexpectedValueException when a count or offset points outside the file
     */
    private function parseTrack(string $m2, int $offset, ?int $sequence, string $format, int $size, array $neutral) : ?array
    {
        ['type' => $type, 'gs' => $global, 'nt' => $nt, 'ot' => $ot, 'nv' => $nv, 'ov' => $ov] = self::unpackAt('vtype/vgs/Vnt/Vot/Vnv/Vov', $m2, $offset, 20);

        $isGlobal = $global != 0xFFFF;
        $idx      = $isGlobal ? 0 : $sequence;
        if ($idx === null || $idx >= $nt || $idx >= $nv)
            return null;

        [$nTimes,  $oTimes]  = array_values(self::unpackAt('V2', $m2, $ot + $idx * 8, 8));
        [$nValues, $oValues] = array_values(self::unpackAt('V2', $m2, $ov + $idx * 8, 8));
        if (!$nTimes || $nTimes != $nValues)
            return null;

        $stride = $type > 1 ? 3 * $size : $size;            // splines store value, in tangent and out tangent
        $times  = array_values(self::unpackAt('V'.$nTimes, $m2, $oTimes, 4 * $nTimes));
        $values = [];
        for ($i = 0; $i < $nTimes; $i++)
            $values[] = array_map(fn($x) => is_float($x) ? round($x, 4) : $x, array_values(self::unpackAt($format, $m2, $oValues + $i * $stride, $size)));

        if (count(array_unique($values, SORT_REGULAR)) == 1)
            return $values[0] == $neutral ? null : [-1, [0], $values[0]];

        $out = [$isGlobal ? $global : -1, $times, array_merge(...$values)];
        if (!$type)
            $out[] = 1;

        return $out;
    }

    private static function unpackAt(string $format, string $data, int $offset, int $size) : array
    {
        if ($offset < 0 || $offset + $size > strlen($data))
            throw new \UnexpectedValueException('truncated or unsupported file, '.$size.' bytes at offset '.$offset.' exceed its size of '.strlen($data));

        return unpack($format, $data, $offset);
    }

    /** @return ?string texture key (lowercase texture path without extension) */
    private function convertTexture(string $texPath) : ?string
    {
        $key = preg_replace('/\.blp$/', '', self::normalizePath($texPath));
        if (isset($this->texDone[$key]))
            return $this->texDone[$key] ? $key : null;

        $this->texDone[$key] = false;

        $out = self::DEST.'textures2/'.$key.'.png';
        if ($this->isUpToDate($out, 'textures'))
        {
            $this->texDone[$key] = true;
            return $key;
        }

        if (!($src = $this->findSource($key.'.blp')))
            return null;

        $blp = new BLP2File($src);
        if ($blp->error || !($im = $blp->exportGD()))
        {
            CLI::write('[modelviewer] '.$src.': '.($blp->error ?: 'unreadable BLP'), Log::LEVEL_WARN);
            return null;
        }

        imagesavealpha($im, true);
        // imagepng() can return true even when libgd failed to encode, so check the result before installing it
        $tmp = $out.'.'.getmypid().'.tmp';
        if (!Util::writeDir(dirname($out)) || !imagepng($im, $tmp, 6) || (@getimagesize($tmp)[2] ?? 0) !== IMAGETYPE_PNG || !rename($tmp, $out))
        {
            @unlink($tmp);
            $this->nWriteErr++;
            return null;
        }

        $this->texDone[$key] = true;
        return $key;
    }

    // model files for the viewer; build.json stays plain JSON
    private function writeModel(string $file, array $data) : bool
    {
        return $this->writeJson($file, $data, true);
    }

    private function writeJson(string $file, array $data, bool $packed = false) : bool
    {
        if (!Util::writeDir(dirname($file)))
        {
            $this->nWriteErr++;
            return false;
        }

        // json_encode fails on NAN/INF from malformed vertex data; writing its false would leave an empty file that later runs skip
        if (($json = json_encode($data, JSON_UNESCAPED_SLASHES)) === false)
        {
            CLI::write('[modelviewer] '.$file.' not written: '.json_last_error_msg(), Log::LEVEL_WARN);
            return false;
        }

        if ($packed)
        {
            if (($zlib = gzcompress($json, 9)) === false)
            {
                CLI::write('[modelviewer] '.$file.' not written: compression failed', Log::LEVEL_WARN);
                $this->nWriteErr++;
                return false;
            }

            $json = pack('a4VV', self::MAGIC, self::FORMAT, 12).$zlib;
        }

        // written aside and renamed, so an interrupted run can't leave a truncated file that later runs skip;
        // the pid keeps concurrent builds from sharing the temp file
        $tmp = $file.'.'.getmypid().'.tmp';
        if (file_put_contents($tmp, $json) === false || !rename($tmp, $file))
        {
            @unlink($tmp);
            $this->nWriteErr++;
            return false;
        }

        return true;
    }
});

?>
