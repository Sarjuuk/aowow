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
 *   Creature/, Character/, World/, Item/ObjectComponents/, Item/TextureComponents/ (*.m2, *00.skin, *.blp) and Textures/BakedNpcTextures/ (*.blp)
 *
 * Output:
 *   static/modelviewer/models/npc/<CreatureDisplayInfo.ID>.json
 *   static/modelviewer/models/object/<GameObjectDisplayInfo.ID>.json
 *   static/modelviewer/models/item/<ItemDisplayInfo.ID>.json     own model (weapons, helmets, ...) and/or what it looks like worn (body textures, geosets, cape)
 *   static/modelviewer/models/character/<race>-<gender>.json     naked playable characters; the JS composites worn items onto their skin
 *   static/modelviewer/models/mesh/<model path>.json      geometry of the highest LOD (.skin 00), bind pose
 *   static/modelviewer/textures2/<texture path>.png
 *
 * WMO gameobjects (large buildings, ships) are not converted. Helmets use the human male model.
 */

CLISetup::registerSetup("build", new class extends SetupScript
{
    protected array $info = array(
        'modelviewer' => [[], CLISetup::ARGV_PARAM, 'Convert creature, gameobject and item models from the client data for the 3D viewer (config: MODELVIEWER_3D). Runs only when named explicitly.']
    );

    protected array $dbcSourceFiles = ['creaturedisplayinfo', 'creaturedisplayinfoextra', 'creaturemodeldata', 'gameobjectdisplayinfo', 'itemdisplayinfo', 'charsections', 'charhairgeosets', 'characterfacialhairstyles'];

    public bool $isOptional = true;

    protected array $requiredDirs = array(
        'static/modelviewer/models/npc/',
        'static/modelviewer/models/object/',
        'static/modelviewer/models/item/',
        'static/modelviewer/models/character/',
        'static/modelviewer/models/mesh/',
        'static/modelviewer/textures2/'
    );

    private const string DEST = 'static/modelviewer/';

    // M2 texture types
    private const int TEX_HARDCODED = 0;
    private const int TEX_BODY      = 1;
    private const int TEX_ITEM      = 2;
    private const int TEX_HAIR      = 6;
    private const int TEX_MONSTER_1 = 11;

    private const int CHARSECTION_HAIR = 3;

    // ItemDisplayInfo texture1 to texture8, in this order, map to these Item/TextureComponents/ folders
    private const array BODY_REGIONS = ['ArmUpperTexture', 'ArmLowerTexture', 'HandTexture', 'TorsoUpperTexture', 'TorsoLowerTexture', 'LegUpperTexture', 'LegLowerTexture', 'FootTexture'];

    // ChrRaces.ID => model folder, for the playable races items are shown on
    private const array CHAR_RACES = [1 => 'Human', 2 => 'Orc', 3 => 'Dwarf', 4 => 'NightElf', 5 => 'Scourge', 6 => 'Tauren', 7 => 'Gnome', 8 => 'Troll', 10 => 'BloodElf', 11 => 'Draenei'];

    // CharSections.BaseSection
    private const int CHARSECTION_SKIN      = 0;
    private const int CHARSECTION_FACE      = 1;
    private const int CHARSECTION_UNDERWEAR = 4;

    // Item/ObjectComponents/<dir>/: [dir, model file suffix]; helmets exist per race and gender
    private const array ITEM_MODEL_DIRS = [['Weapon', ''], ['Shield', ''], ['Head', '_HuM'], ['Shoulder', ''], ['Quiver', ''], ['Ammo', ''], ['Pouch', '']];

    private array $meshDone  = [];                          // meshKey => bool
    private array $texDone   = [];                          // texKey => bool
    private bool  $force     = false;
    private int   $nWriteErr = 0;                           // output files that could not be written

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

        $this->force = (bool)CLISetup::getOpt('force');

        $hairTex = $hairGeo = $facialGeo = [];
        foreach (DB::Aowow()->selectAssoc('SELECT `raceId`, `sexId`, `variationIndex`, `colorIndex`, `texture1` FROM dbc_charsections WHERE `baseSection` = %i AND `texture1` IS NOT NULL ORDER BY `id`', self::CHARSECTION_HAIR) ?: [] as $cs)
            $hairTex[$cs['raceId']][$cs['sexId']][$cs['variationIndex']][$cs['colorIndex']] = $cs['texture1'];

        foreach (DB::Aowow()->selectAssoc('SELECT `raceId`, `sexId`, `variationId`, `geosetId` FROM dbc_charhairgeosets ORDER BY `id`') ?: [] as $chg)
            $hairGeo[$chg['raceId']][$chg['sexId']][$chg['variationId']] = $chg['geosetId'];

        foreach (DB::Aowow()->selectAssoc('SELECT `raceId`, `sexId`, `variationId`, `geoset1`, `geoset2`, `geoset3` FROM dbc_characterfacialhairstyles') ?: [] as $cfhs)
            $facialGeo[$cfhs['raceId']][$cfhs['sexId']][$cfhs['variationId']] = [100 + $cfhs['geoset1'], 300 + $cfhs['geoset2'], 200 + $cfhs['geoset3']];

        $creatureDisplays = DB::Aowow()->selectAssoc(
           'SELECT    cdi.`id` AS ARRAY_KEY, cmd.`modelName`, cdi.`creatureModelScale`, cdi.`skin1`, cdi.`skin2`, cdi.`skin3`,
                      cdie.`id` AS "extraId", cdie.`displayRaceId`, cdie.`displaySexId`, cdie.`hairStyleId`, cdie.`hairColorId`, cdie.`facialHairId`, cdie.`textureString`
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

                if (($h = $hairTex[$race][$sex][$hairStyle][$cd['hairColorId']] ?? null) && ($t = $this->convertTexture($h)))
                    $tex[self::TEX_HAIR] = $t;

                $geo = array_merge([0, $hairGeo[$race][$sex][$hairStyle] ?? 1], $facialGeo[$race][$sex][$cd['facialHairId']] ?? [101, 301, 201]);
            }

            $out = ['mesh' => $mesh, 'tex' => (object)$tex, 'scale' => round($cd['creatureModelScale'], 3)];
            if ($geo !== null)
                $out['geosets'] = array_values(array_unique($geo));

            if ($this->writeJson(self::DEST.'models/npc/'.$id.'.json', $out))
                $nOk++;

            if (($nOk + $nSkip) % 500 == 0)
                CLI::write(' - '.($nOk + $nSkip).'/'.$total, Log::LEVEL_ALWAYS, true, true);
        }
        CLI::write('[modelviewer] creature displays: '.$nOk.' written, '.$nSkip.' without model data', Log::LEVEL_OK);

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

            if ($this->writeJson(self::DEST.'models/object/'.$id.'.json', ['mesh' => $mesh, 'tex' => new \stdClass(), 'scale' => 1]))
                $nOk++;
        }
        CLI::write('[modelviewer] gameobject displays: '.$nOk.' written, '.$nSkip.' without model data or WMO', Log::LEVEL_OK);

        $this->convertCharacters($hairGeo);

        $nOk = $nSkip = 0;
        $itemDisplays = DB::Aowow()->selectAssoc(
           'SELECT `id` AS ARRAY_KEY, `leftModelName`, `rightModelName`, `leftModelTexture`, `rightModelTexture`, `geosetGroup1`, `geosetGroup2`, `geosetGroup3`,
                   `texture1`, `texture2`, `texture3`, `texture4`, `texture5`, `texture6`, `texture7`, `texture8`
            FROM   dbc_itemdisplayinfo
            ORDER BY `id`'
        ) ?: [];

        CLI::write('[modelviewer] converting '.count($itemDisplays).' item displays');
        foreach ($itemDisplays as $id => $idi)
        {
            $out = [];

            // own model: left one (left shoulder, main weapon), else the right one
            [$model, $texture] = $idi['leftModelName'] ? [$idi['leftModelName'], $idi['leftModelTexture']] : [$idi['rightModelName'], $idi['rightModelTexture']];
            if ($model)
            {
                $base = preg_replace('/\.(mdx|mdl|m2)$/i', '', $model);
                foreach (self::ITEM_MODEL_DIRS as [$dir, $suffix])
                {
                    if (!($mesh = $this->convertMesh('Item/ObjectComponents/'.$dir.'/'.$base.$suffix)))
                        continue;

                    $tex = [];
                    if ($texture && ($t = $this->convertTexture(dirname($mesh).'/'.$texture)))
                        $tex[self::TEX_ITEM] = $t;

                    $out += ['mesh' => $mesh, 'tex' => (object)$tex, 'scale' => 1];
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

            if ($regions || $cape)
                $out['wear'] = ['regions' => (object)$regions, 'geosets' => [$idi['geosetGroup1'], $idi['geosetGroup2'], $idi['geosetGroup3']], 'cape' => $cape];

            if (!$out)
            {
                $nSkip++;
                continue;
            }

            if ($this->writeJson(self::DEST.'models/item/'.$id.'.json', $out))
                $nOk++;

            if (($nOk + $nSkip) % 1000 == 0)
                CLI::write(' - '.($nOk + $nSkip).'/'.count($itemDisplays), Log::LEVEL_ALWAYS, true, true);
        }
        CLI::write('[modelviewer] item displays: '.$nOk.' written, '.$nSkip.' without model or textures', Log::LEVEL_OK);

        if ($this->nWriteErr)
        {
            CLI::write('[modelviewer] '.$this->nWriteErr.' files could not be written to '.self::DEST, Log::LEVEL_ERROR);
            return false;
        }

        return true;
    }

    // naked character per playable race and gender with default skin, face, underwear and hair, to put worn items on
    private function convertCharacters(array $hairGeo) : void
    {
        $sections = [];
        foreach (DB::Aowow()->selectAssoc('SELECT `raceId`, `sexId`, `baseSection`, `texture1`, `texture2`, `texture3` FROM dbc_charsections WHERE `variationIndex` = 0 AND `colorIndex` = 0 ORDER BY `id`') ?: [] as $cs)
            $sections[$cs['raceId']][$cs['sexId']][$cs['baseSection']] ??= [$cs['texture1'], $cs['texture2'], $cs['texture3']];

        // hair: first style that has a texture and a visible geoset
        $hair = [];
        foreach (DB::Aowow()->selectAssoc('SELECT `raceId`, `sexId`, `variationIndex`, `texture1` FROM dbc_charsections WHERE `baseSection` = %i AND `colorIndex` = 0 AND `texture1` IS NOT NULL ORDER BY `variationIndex`', self::CHARSECTION_HAIR) ?: [] as $cs)
            if ($geoset = $hairGeo[$cs['raceId']][$cs['sexId']][$cs['variationIndex']] ?? 0)
                $hair[$cs['raceId']][$cs['sexId']] ??= [$cs['texture1'], $geoset];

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

                $tex = fn(?string $f) : ?string => $f ? $this->convertTexture($f) : null;
                $s   = $sections[$race][$sex] ?? [];

                $out = array(
                    'mesh'      => $mesh,
                    'skin'      => $tex($s[self::CHARSECTION_SKIN][0] ?? null),
                    'fur'       => $tex($s[self::CHARSECTION_SKIN][1] ?? null),
                    'faceLower' => $tex($s[self::CHARSECTION_FACE][0] ?? null),
                    'faceUpper' => $tex($s[self::CHARSECTION_FACE][1] ?? null),
                    'pelvis'    => $tex($s[self::CHARSECTION_UNDERWEAR][0] ?? null),
                    'torso'     => $tex($s[self::CHARSECTION_UNDERWEAR][1] ?? null),
                    'hair'      => $tex($hair[$race][$sex][0] ?? null),
                    'geosets'   => [0, $hair[$race][$sex][1] ?? 1, 101, 201, 301]
                );

                if ($this->writeJson(self::DEST.'models/character/'.$race.'-'.$sex.'.json', $out))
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

    /** @return ?string mesh key (lowercase model path without extension) */
    private function convertMesh(string $modelPath) : ?string
    {
        $key = preg_replace('/\.(mdx|mdl|m2)$/', '', self::normalizePath($modelPath));
        if (isset($this->meshDone[$key]))
            return $this->meshDone[$key] ? $key : null;

        $this->meshDone[$key] = false;

        $out = self::DEST.'models/mesh/'.$key.'.json';
        if (!$this->force && file_exists($out))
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
            $json = $this->parseMesh($m2, $skin);
        }
        catch (\UnexpectedValueException $e)
        {
            CLI::write('[modelviewer] '.$m2File.': '.$e->getMessage(), Log::LEVEL_WARN);
            return null;
        }

        if (!$json)
            return null;

        if (!$this->writeJson($out, $json))
            return null;

        $this->meshDone[$key] = true;
        return $key;
    }

    /**
     * @return ?array mesh data for the JSON file, null when the model has no usable geometry
     * @throws \UnexpectedValueException when a count or offset points outside the file
     */
    private function parseMesh(string $m2, string $skin) : ?array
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

        // skin profile
        [$nSV,  $oSV]  = $arr($skin, 0x04);
        [$nIdx, $oIdx] = $arr($skin, 0x0C);
        [$nSub, $oSub] = $arr($skin, 0x1C);
        [$nBat, $oBat] = $arr($skin, 0x24);

        if (!$nSV || !$nIdx)
            return null;

        $pos = $nrm = $uv = [];
        $min = [INF, INF, INF];
        $max = [-INF, -INF, -INF];
        foreach (self::unpackAt('v'.$nSV, $skin, $oSV, 2 * $nSV) as $vIdx)
        {
            if ($vIdx >= $nVerts)
                return null;

            // pos float[3], boneWeights uint8[4], boneIndices uint8[4], normal float[3], texCoords float[2][2]
            $v = array_values(self::unpackAt('g3p/x8/g3n/g2t', $m2, $oVerts + $vIdx * 48, 48));
            for ($j = 0; $j < 3; $j++)
            {
                $pos[] = round($v[$j], 4);
                $nrm[] = round($v[3 + $j], 3);
                $min[$j] = min($min[$j], $v[$j]);
                $max[$j] = max($max[$j], $v[$j]);
            }
            $uv[] = round($v[6], 4);
            $uv[] = round($v[7], 4);
        }

        $submeshes = [];
        for ($i = 0; $i < $nSub; $i++)
            $submeshes[] = self::unpackAt('vid/vlevel/vvStart/vvCount/viStart/viCount', $skin, $oSub + $i * 48, 48);

        $batches = [];
        for ($i = 0; $i < $nBat; $i++)
        {
            $b = self::unpackAt('Cflags/cprio/vshader/vsub/vgeoIdx/vcolor/vmat/vlayer/vtexCount/vtexCombo', $skin, $oBat + $i * 24, 24);
            if (!($sm = $submeshes[$b['sub']] ?? null))
                continue;

            [$matFlags, $blend] = $materials[$b['mat']] ?? [0, 0];
            $batches[] = array(
                's' => $sm['iStart'] + ($sm['level'] << 16),
                'c' => $sm['iCount'],
                'g' => $sm['id'],
                't' => $texLookup[$b['texCombo']] ?? -1,
                'b' => $blend,
                'f' => $matFlags,
                'l' => $b['layer'],
                'p' => $b['prio']
            );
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
        );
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
        if (!$this->force && file_exists($out))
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

    private function writeJson(string $file, array $data) : bool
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
