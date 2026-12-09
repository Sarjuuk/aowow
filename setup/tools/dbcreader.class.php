<?php

namespace Aowow;

/*
    DBCReader::read - PHP function for loading DBC file into array
    This file is a part of AoWoW project.
    Copyright (C) 2009-2010  Mix <ru-mangos.ru>

    This program is free software: you can redistribute it and/or modify
    it under the terms of the GNU Affero General Public License as published by
    the Free Software Foundation, either version 3 of the License, or
    (at your option) any later version.

    This program is distributed in the hope that it will be useful,
    but WITHOUT ANY WARRANTY; without even the implied warranty of
    MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
    GNU Affero General Public License for more details.

    You should have received a copy of the GNU Affero General Public License
    along with this program.  If not, see <http://www.gnu.org/licenses/>.
*/

if (!defined('AOWOW_REVISION'))
    die('illegal access');

if (!CLI)
    die('not in cli mode');


class DBCReader
{
    private const string INI_FILE_PATH   = 'setup/tools/dbc/%s.ini';
    private const int    MAX_INSERT_ROWS = 500;

    private const int COL_FLAG_NONE        = 0x00;
    private const int COL_FLAG_LOCALIZED   = 0x01;
    private const int COL_FLAG_EXCLUDED    = 0x02;
    private const int COL_FLAG_PRIMARY_KEY = 0x04;
    private const int COL_FLAG_INDEX       = 0x08;

    public const int ERR_NONE     = 0;
    public const int ERR_WARNING  = 1;
    public const int ERR_CRITICAL = 2;

    public const string DEFAULT_WOW_BUILD = '12340';

    private bool   $isGameTable = false;
    private bool   $isLocalized = false;
    private bool   $isTempTable = true;
    private string $tableName   = '';
    private array  $dataBuffer  = [];
    /** @var DBCFile[] */
    private array  $fileRefs    = [];
    /** @var array<string, array{string, Primitive, ?int, int}> packFmt => [coldDef, dataType, repeats, flags] */
    private array  $format      = [];
    private string $recordFmt   = '';
    private array  $locMacros   = array(
        'LOC'   => 'sxsssxsxsxxxxxxxx',                     // pre 4.x locale block (in use)
        'X_LOC' => 'xxxxxxxxxxxxxxxxx'                      // pre 4.x locale block (unused)
    );

    /** @var array<string, array{Primitive, ?int, int}> coldDef => [dataType, repeats, flags] */
    private array  $unpackFmt   = array(                    // Supported format characters:
        'x' => [Primitive::class,    4, self::COL_FLAG_EXCLUDED],                              // x - not used/unknown, 4 bytes
        'X' => [Primitive::class, null, self::COL_FLAG_EXCLUDED],                              // X - not used/unknown, 1 byte
        's' => [UInt32::class,    null, self::COL_FLAG_NONE],                                  // s - string block index, 4 bytes
        'S' => [UInt32::class,    null, self::COL_FLAG_LOCALIZED],                             // S - string block index, 4 bytes - localized; autofill
        'f' => [Double::class,    null, self::COL_FLAG_NONE],                                  // f - float, 4 bytes (rounded to 4 digits after comma)
        'i' => [Int32::class,     null, self::COL_FLAG_NONE],                                  // i - signed int, 4 bytes
        'I' => [Int32::class,     null, self::COL_FLAG_INDEX],                                 // I - signed int, 4 bytes, sql index
        'u' => [UInt32::class,    null, self::COL_FLAG_NONE],                                  // u - unsigned int, 4 bytes
        'U' => [UInt32::class,    null, self::COL_FLAG_INDEX],                                 // U - unsigned int, 4 bytes, sql index
        'b' => [UInt8::class,     null, self::COL_FLAG_NONE],                                  // b - unsigned char, 1 byte
        'd' => [UInt32::class,    null, self::COL_FLAG_PRIMARY_KEY | self::COL_FLAG_EXCLUDED], // d - record id, used to match records between locales, not included in array
        'n' => [UInt32::class,    null, self::COL_FLAG_PRIMARY_KEY],                           // n - unsigned int, 4 bytes, sql primary key
    );

    private static array $structs = [];

    public private(set) int $error = self::ERR_CRITICAL;

    public function __construct(public string $file, array $opts = [], string $wowBuild = self::DEFAULT_WOW_BUILD)
    {
        self::loadStructs($wowBuild);

        $this->file = strtolower($this->file);
        if (empty(self::$structs[$this->file]))
        {
            CLI::write(__METHOD__.' - no structure known for '.$this->file.'.dbc, build '.$wowBuild, Log::LEVEL_ERROR);
            return;
        }

        foreach (self::$structs[$this->file] as $name => $colDef)
        {
            // resolove locale macro
            if (isset($this->locMacros[$colDef]))
            {
                for ($i = 0; $i < strlen($this->locMacros[$colDef]); $i++)
                {
                    $cDef = $this->locMacros[$colDef][$i];
                    [$type, $repeats, $flags] = $this->unpackFmt[$cDef];

                    $this->format[$name.'_loc'.$i] = [$cDef, $type, $repeats, $flags | self::COL_FLAG_LOCALIZED];
                    $this->recordFmt .= '/'.$type::PACK_FMT.($repeats ?? '');
                    if (($flags & self::COL_FLAG_PRIMARY_KEY) || !($flags & self::COL_FLAG_EXCLUDED))
                        $this->recordFmt .= $name.'_loc'.$i;
                }
            }
            else if (!isset($this->unpackFmt[$colDef]))
            {
                CLI::write(__METHOD__.' - unknown format parameter '.CLI::bold($colDef).' at for field '.CLI::bold($name).' in format string', Log::LEVEL_ERROR);
                return;
            }
            else
            {
                [$type, $repeats, $flags] = $this->unpackFmt[$colDef];

                $this->format[$name] = [$colDef, $type, $repeats, $flags];
                $this->recordFmt .= '/'.$type::PACK_FMT.($repeats ?? '');
                if (($flags & self::COL_FLAG_PRIMARY_KEY) || !($flags & self::COL_FLAG_EXCLUDED))
                    $this->recordFmt .= $name;
            }
        }

        if (!array_filter($this->format, fn($x) => !($x[3] & self::COL_FLAG_EXCLUDED)))
        {
            CLI::write(__METHOD__.' - DBC structure for '.$this->file.'.dbc, build '.$wowBuild.' has no readable columns set.', Log::LEVEL_ERROR);
            return;
        }

        if (!is_null(array_find($this->format, fn($x) => $x[3] & self::COL_FLAG_LOCALIZED)))
            $this->isLocalized = true;

        // Optimizing unpack string: 'x4/x/x' => 'x6'
        $this->recordFmt = preg_replace_callback('/x\d*(?:\/x\d*)+/i', function ($m) {
            preg_match_all('/x(\d*)/i', $m[0], $repeats);
            return 'x'.array_sum(array_map(fn($x) => $x ?: 1, $repeats[1]));
        }, substr($this->recordFmt, 1));

        if (is_bool($opts['temporary']))
            $this->isTempTable = $opts['temporary'];

        if (!empty($opts['tableName']))
            $this->tableName = $opts['tableName'];
        else
            $this->tableName = 'dbc_'.$this->file;

        // gameTable-DBCs don't have an index and are accessed through value order
        // allas, you cannot do this with mysql, so we add a 'virtual' index
        $this->isGameTable = array_values(array_column($this->format, 0)) == ['f'] && substr($this->file, 0, 2) == 'gt';

        $foundMask = 0x0;
        foreach (CLISetup::$locales as $loc)
        {
            if ($foundMask & (1 << $loc->value))
                continue;

            foreach ($loc->gameDirs() as $dir)
            {
                $fullPath = CLI::nicePath($this->file.'.dbc', CLISetup::$srcDir, $dir, 'DBFilesClient');
                if (!CLISetup::fileExists($fullPath))
                    continue;

                $dbcFile = new DBCFile($fullPath);
                if ($dbcFile->error)
                {
                    CLI::write(__METHOD__.' - '.$dbcFile->error, Log::LEVEL_ERROR);
                    unset($dbcFile);
                    continue;
                }

                if ($dbcFile->nCols != count($this->format))
                {
                    CLI::write(__METHOD__.' - incorrect format specified for file '.$this->file.' - expected fields: '.count($this->format).' read fields: '.$dbcFile->nCols, Log::LEVEL_ERROR);
                    unset($dbcFile);
                    continue;
                }

                $recSize = 0;
                foreach ($this->format as [, $type, $repeats, ])
                    $recSize += ($type::SIZE * ($repeats ?? 1));

                if ($recSize != $dbcFile->recordSize)
                {
                    CLI::write(__METHOD__.' - format string size ('.$recSize.') for file '.$this->file.' does not match actual size ('.$dbcFile->recordSize.')', Log::LEVEL_ERROR);
                    unset($dbcFile);
                    continue;
                }

                $this->fileRefs[$loc->value] = $dbcFile;
                $foundMask |= (1 << $loc->value);

                if (!$this->isLocalized)                    // one match is enough
                    break 2;
            }
        }

        if (!$this->fileRefs)
        {
            CLI::write(__METHOD__.' - no suitable files found for '.$this->file.'.dbc, aborting.', Log::LEVEL_ERROR);
            return;
        }

        // check DBC structural identity
        if (count($this->fileRefs) > 1)
        {
            $hasId = array_find($this->format, fn($x) => $x[3] & self::COL_FLAG_PRIMARY_KEY) !== null;
            $tests = ['nRows' => null, 'nCols' => null, 'recordSize' => null];
            foreach ($this->fileRefs as $fileRef)
            {
                foreach ($tests as $field => $val)
                {
                    if ($val === null)
                        $tests[$field] = $fileRef->{$field};
                    else if ($val != $fileRef->{$field})
                    {
                        // mapRows() rejects these and lists the missing ids
                        if ($field == 'nRows' && $hasId)
                            continue;

                        CLI::write(__METHOD__.' - some DBCs have different '.$field.': '.CLI::bold($val).' <> '.CLI::bold($fileRef->{$field}).' respectively. cannot merge!', Log::LEVEL_ERROR);
                        return;
                    }
                }
            }

            if ($hasId)
            {
                $this->error = $this->mapRows();
                return;
            }
        }

        $this->error = self::ERR_NONE;
    }

    public function readFile() : bool
    {
        if (!$this->file || $this->error >= self::ERR_CRITICAL)
            return false;

        $this->createTable();

        if ($this->isLocalized)
            CLI::write(' - DBCReader: reading and merging '.$this->file.'.dbc for locales '.Lang::concat(array_keys($this->fileRefs), callback: fn($x) => CLI::bold(Locale::from($x)->name)));
        else
            CLI::write(' - DBCReader: reading '.$this->file.'.dbc');

        $this->read();

        return true;
    }

    public function getTableName() : string
    {
        return $this->tableName;
    }

    public static function getDefinitions() : array
    {
        if (empty(self::$structs))
            self::loadStructs();

        return array_keys(self::$structs);
    }

    private static function loadStructs(string $wowBuild = self::DEFAULT_WOW_BUILD) : void
    {
        $structFile = sprintf(self::INI_FILE_PATH, $wowBuild);

        if (!file_exists($structFile))
        {
            CLI::write(__METHOD__.' - no structure file found for wow build '.$wowBuild, Log::LEVEL_ERROR);
            return;
        }

        self::$structs = parse_ini_file($structFile, true);
    }

    private function endClean() : void
    {
        unset($this->fileRefs, $this->dataBuffer);
    }

    private function mapRows() : int
    {
        $offset = 0;
        $name   = '';

        foreach ($this->format as $name => [, $type, $repeats, $flags])
        {
            if ($flags & self::COL_FLAG_PRIMARY_KEY)
                break;

            $offset += ($type::SIZE * ($repeats ?? 1));
        }

        $idFmt   = ($offset ? Primitive::PACK_FMT.$offset.'/' : '').UInt32::PACK_FMT.'id';
        $fileIds = [];
        foreach ($this->fileRefs as $locId => $dbcFile)
        {
            $dbcFile->seekFirstRecord();
            $fileIds[$locId] = [];
            for ($i = 0; $i < $dbcFile->nRows; $i++)
                $fileIds[$locId][] = $dbcFile->readRecord($idFmt)['id'];
        }

        // same records in the same order - merge by position
        $base = reset($fileIds);
        if (!array_filter($fileIds, fn($x) => $x !== $base))
            return self::ERR_NONE;

        $allIds = $rowIdx = [];
        foreach ($fileIds as $locId => $ids)
        {
            $rowIdx[$locId] = array_flip($ids);
            $allIds += $rowIdx[$locId];
        }

        // no duplicate ids and no rows beyond the shared ones
        foreach ($rowIdx as $locId => $rows)
            if ($missing = array_keys(array_diff_key($allIds, $rows)))
                CLI::write(__METHOD__.' - '.$this->file.'.dbc: '.CLI::bold(Locale::from($locId)->name).' is missing '.count($missing).' of '.count($allIds).' records: '.implode(', ', array_slice($missing, 0, 10)).(count($missing) > 10 ? ', ...' : ''), Log::LEVEL_WARN);

        if (array_filter($fileIds, fn($x) => count($x) != count($allIds)))
            CLI::write(__METHOD__.' - '.$this->file.'.dbc has different or duplicate records across locales!', Log::LEVEL_WARN);

        CLI::write(__METHOD__.' - some DBCs have differently ordered records. merging '.$this->file.'.dbc by '.CLI::bold($name).'.', Log::LEVEL_WARN);

        return self::ERR_WARNING;
    }

    private function createTable() : void
    {
        if ($this->error >= self::ERR_CRITICAL)
            return;

        $pKey    = '';
        $query   = 'CREATE '.($this->isTempTable ? 'TEMPORARY' : '').' TABLE `'.$this->tableName.'` (';
        $indizes = [];

        if ($this->isGameTable)
        {
            $query .= '`idx` INT SIGNED NOT NULL, ';
            $pKey   = 'idx';
        }

        foreach ($this->format as $name => [$colDef, , , $flags])
        {
            $query .= match($colDef)
            {
                'f'           => '`'.$name.'` FLOAT NOT NULL, ',
                's'           => '`'.$name.'` TEXT NULL, ',
                'b'           => '`'.$name.'` TINYINT UNSIGNED NOT NULL, ',
                'i', 'I', 'n' => '`'.$name.'` INT SIGNED NOT NULL, ',
                'u', 'U'      => '`'.$name.'` INT UNSIGNED NOT NULL, ',
                'S'           => array_reduce(array_keys(array_filter(str_split($this->locMacros['LOC']), fn($x) => $x == 's')), fn($c, $x) => $c.'`'.$name.'_loc'.$x.'` TEXT NULL, ', ''),
                default       => ''                         // 'x', 'X', 'd'
            };

            if ($this->isGameTable || $flags & self::COL_FLAG_EXCLUDED)
                continue;

            if ($flags & self::COL_FLAG_INDEX)
                $indizes[] = $name;
            else if ($flags & self::COL_FLAG_PRIMARY_KEY)
                $pKey = $name;
        }

        foreach ($indizes as $i)
            $query .= 'KEY `idx_'.$i.'` (`'.$i.'`), ';

        if ($pKey)
            $query .= 'PRIMARY KEY (`'.$pKey.'`) ';
        else
            $query = substr($query, 0, -2);

        $query .=  ') COLLATE=\'utf8mb4_unicode_ci\' ENGINE=InnoDB';

        DB::Aowow()->qry('DROP TABLE IF EXISTS %n', $this->tableName);
        DB::Aowow()->qry($query);
    }

    private function writeToDB() : void
    {
        if (!$this->dataBuffer || $this->error >= self::ERR_CRITICAL)
            return;

        $i = 0;
        $j = ceil(count($this->dataBuffer) / self::MAX_INSERT_ROWS);
        do
        {
            $insert = [];
            foreach (array_keys(current($this->dataBuffer)) as $n)
                $insert[$n] = array_slice(array_column($this->dataBuffer, $n), $i * self::MAX_INSERT_ROWS, self::MAX_INSERT_ROWS);

            CLI::write('   * inserting batch '.($i + 1).' / '.$j, tmpRow: true);
            DB::Aowow()->qry('INSERT INTO %n %m', $this->tableName, $insert);
        }
        while (count($this->dataBuffer) > ++$i * self::MAX_INSERT_ROWS);

        $this->dataBuffer = [];
    }

    private function read() : void
    {
        foreach ($this->fileRefs as $locId => $dbcFile)
        {
            $dbcFile->seekFirstRecord();

            for ($i = 0; $i < $dbcFile->nRows; $i++)
            {
                // add 'virtual' enumerator for gt*-dbcs
                if ($this->isGameTable)
                    $this->dataBuffer[$i]['idx'] = $i;

                $row = $dbcFile->readRecord($this->recordFmt);
                if (($_ = array_find_key($this->format, fn($x) => $x[3] & self::COL_FLAG_PRIMARY_KEY)) !== null)
                    $rowKey = $row[$_];
                else
                    $rowKey = $i;

                foreach ($row as $name => $value)
                {
                    [$colDef, , , $flags] = $this->format[$name];

                    if ($flags & self::COL_FLAG_EXCLUDED)
                        continue;

                    // handle locale fields for post 3.3.5a DBCs
                    if ($colDef === 'S')
                    {
                        for ($k = 0; $k < strlen($this->locMacros['LOC']); $k++)
                            if ($this->locMacros['LOC'][$k] === 's')
                                $this->dataBuffer[$rowKey][$name.'_loc'.$k] ??= null;

                        $this->dataBuffer[$rowKey][$name.'_loc'.$locId] ??= $dbcFile->getStringFromBlock($value);
                    }

                    if ($colDef === 's')
                        $value = $dbcFile->getStringFromBlock($value);

                    $this->dataBuffer[$rowKey][$name] ??= $value;

                    if (!($flags & self::COL_FLAG_LOCALIZED) && $this->dataBuffer[$rowKey][$name] != $value)
                    {
                        CLI::write(__METHOD__.' - localized DBC has conflicting values for idx '.CLI::bold($rowKey).' / field '.CLI::bold($name).' between current locale '.CLI::bold(Locale::tryFrom($locId)->json()).' ['.$value.'] and previous locales ['.$this->dataBuffer[$rowKey][$name].']', Log::LEVEL_WARN);
                        $this->error = max($this->error, self::ERR_WARNING);
                    }
                }
            }
        }

        $this->writeToDB();

        $this->endClean();
    }
}

?>
