<?php

namespace Aowow;

if (!defined('AOWOW_REVISION'))
    die('illegal access');


class Profiler
{
    /** @var resource $lockFile  */
    private static $lockFile = null;
    public const string PID_FILE     = 'config/pr-queue-pid';
    public const int    CHAR_GMFLAGS = 0x1 | 0x8 | 0x10 | 0x20; // PLAYER_EXTRA_ :: GM_ON | TAXICHEAT | GM_INVISIBLE | GM_CHAT

    public const int    FETCH_RESULT_OK             = 1;
    public const int    FETCH_RESULT_OK_UNCHANGED   = 2;
    public const int    FETCH_RESULT_ERR_NOT_FOUND  = 3;
    public const int    FETCH_RESULT_ERR_NAME_EMPTY = 4;
    public const int    FETCH_RESULT_ERR_NO_MEMBERS = 5;
    public const int    FETCH_RESULT_ERR_INTERNAL   = 6;

    public const int    COMPLETION_EXCLUDE = 1;
    public const int    COMPLETION_INCLUDE = 2;

    public const int    CHAR_HIDE_HELM   = 0x400;           // PLAYER_FLAGS_HIDE_HELM
    public const int    CHAR_HIDE_CLOAK  = 0x800;           // PLAYER_FLAGS_HIDE_CLOAK

    // bit positions in nomodelMask follow the slot list of Profiler.js, not the SLOT_* CharacterSlot ids
    public const int    NOMODEL_BIT_HEAD = 0;
    public const int    NOMODEL_BIT_BACK = 3;

    public const array  REGIONS      = array(               // see cfg_categories.dbc
        'us' => [2, 3, 4, 5],                               // US (us, oceanic, latin america, americas - tournament)
        'eu' => [8, 9, 10, 11, 12, 13],                     // EU (english, german, french, spanish, russian, eu - tournament)
        'kr' => [6, 7],                                     // KR (kr, tournament)
        'tw' => [14, 15],                                   // TW (tw, tournament)
        'cn' => [16, 17, 18, 19, 20, 21, 22, 23, 24, 25],   // CN (cn, CN1-8, tournament)
       'dev' => [1, 26, 27, 28, 30]                         // Development, Test Server, Test Server - tournament, QA Server, Test Server 2
    );

    private static array $realms  = [];

    public static array $slot2InvType = array(
        1  => [INVTYPE_HEAD],                               // head
        2  => [INVTYPE_NECK],                               // neck
        3  => [INVTYPE_SHOULDERS],                          // shoulder
        4  => [INVTYPE_BODY],                               // shirt
        5  => [INVTYPE_CHEST, INVTYPE_ROBE],                // chest
        6  => [INVTYPE_WAIST],                              // waist
        7  => [INVTYPE_LEGS],                               // legs
        8  => [INVTYPE_FEET],                               // feet
        9  => [INVTYPE_WRISTS],                             // wrists
        10 => [INVTYPE_HANDS],                              // hands
        11 => [INVTYPE_FINGER],                             // finger1
        12 => [INVTYPE_FINGER],                             // finger2
        13 => [INVTYPE_TRINKET],                            // trinket1
        14 => [INVTYPE_TRINKET],                            // trinket2
        15 => [INVTYPE_CLOAK],                              // chest
        16 => [INVTYPE_WEAPONMAINHAND, INVTYPE_WEAPON, INVTYPE_2HWEAPON],                   // mainhand
        17 => [INVTYPE_WEAPONOFFHAND, INVTYPE_WEAPON, INVTYPE_HOLDABLE, INVTYPE_SHIELD],    // offhand
        18 => [INVTYPE_RANGED, INVTYPE_THROWN, INVTYPE_RELIC],                              // ranged + relic
        19 => [INVTYPE_TABARD],                             // tabard
    );

    public static array $raidProgression = array( // statisticAchievement => relevantCriterium ; don't forget to enable this in /js/Profiler.js as well
        1361 => 5100, 1362 => 5101, 1363 => 5102, 1365 => 5104, 1366 => 5108, 1364 => 5110, 1369 => 5112, 1370 => 5113, 1371 => 5114, 1372 => 5117, 1373 => 5119, 1374 => 5120, 1375 => 7805, 1376 => 5122, 1377 => 5123,  // Naxxramas 10
        1367 => 5103, 1368 => 5111, 1378 => 5124, 1379 => 5125, 1380 => 5126, 1381 => 5127, 1382 => 5128, 1383 => 7806, 1384 => 5130, 1385 => 5131, 1386 => 5132, 1387 => 5133, 1388 => 5134, 1389 => 5135, 1390 => 5136, // Naxxramas 25
        2856 => 9938, 2857 => 9939, 2858 => 9940, 2859 => 9941, 2861 => 9943, 2865 => 9947, 2866 => 9948, 2868 => 9950, 2869 => 9951, 2870 => 9952, 2863 => 10558, 2864 => 10559, 2862 => 10560, 2867 => 10565, 2860 => 10580, // Ulduar 10
        2872 => 9954, 2873 => 9955, 2874 => 9956, 2884 => 9957, 2875 => 9959, 2879 => 9963, 2880 => 9964, 2882 => 9966, 2883 => 9967, 3236 => 10542, 3257 => 10561, 3256 => 10562, 3258 => 10563, 2881 => 10566, 2885 => 10581, // Ulduar 25
        1098 => 3271,   // Onyxia's Lair 10
        1756 => 13345,  // Onyxia's Lair 25
        4031 => 12230, 4034 => 12234, 4038 => 12238, 4042 => 12242, 4046 => 12246, // Trial of the Crusader 25 nh
        4029 => 12231, 4035 => 12235, 4039 => 12239, 4043 => 12243, 4047 => 12247, // Trial of the Crusader 25 hc
        4030 => 12229, 4033 => 12233, 4037 => 12237, 4041 => 12241, 4045 => 12245, // Trial of the Crusader 10 hc
        4028 => 12228, 4032 => 12232, 4036 => 12236, 4040 => 12240, 4044 => 12244, // Trial of the Crusader 10 nh
        4642 => 13091, 4656 => 13106, 4661 => 13111, 4664 => 13114, 4667 => 13117, 4670 => 13120, 4673 => 13123, 4676 => 13126, 4679 => 13129, 4682 => 13132, 4685 => 13135, 4688 => 13138, // Icecrown Citadel 25 hc
        4641 => 13092, 4655 => 13105, 4660 => 13109, 4663 => 13112, 4666 => 13115, 4669 => 13118, 4672 => 13121, 4675 => 13124, 4678 => 13127, 4681 => 13130, 4683 => 13133, 4687 => 13136, // Icecrown Citadel 25 nh
        4640 => 13090, 4654 => 13104, 4659 => 13110, 4662 => 13113, 4665 => 13116, 4668 => 13119, 4671 => 13122, 4674 => 13125, 4677 => 13128, 4680 => 13131, 4684 => 13134, 4686 => 13137, // Icecrown Citadel 10 hc
        4639 => 13089, 4643 => 13093, 4644 => 13094, 4645 => 13095, 4646 => 13096, 4647 => 13097, 4648 => 13098, 4649 => 13099, 4650 => 13100, 4651 => 13101, 4652 => 13102, 4653 => 13103, // Icecrown Citadel 10 nh
        4823 => 13467, // Ruby Sanctum 25 hc
        4820 => 13465, // Ruby Sanctum 25 nh
        4822 => 13468, // Ruby Sanctum 10 hc
        4821 => 13466, // Ruby Sanctum 10 nh
    );

    public static function getBuyoutForItem(int $itemId) : int
    {
        if (!$itemId)
            return 0;

        // try, when having filled char-DB at hand
        // return DB::Characters()->selectCell('SELECT SUM(a.buyoutprice) / SUM(ii.count) FROM auctionhouse a JOIN item_instance ii ON ii.guid = a.itemguid WHERE ii.itemEntry = %i', $itemId);
        return 0;
    }

    public static function queueStart(?string &$msg = '') : bool
    {
        if (self::queueStatus())
        {
            $msg = 'queue already running';
            return true;
        }

        if (OS_WIN)                                         // here be gremlins! .. suggested was "start /B php prQueue" as background process. but that closes itself
            pclose(popen('start php prQueue --log=cache/profiling.log', 'r'));
        else
            exec('php prQueue --log=cache/profiling.log > /dev/null 2>/dev/null &');

        usleep(500000);
        if (self::queueStatus())
            return true;
        else
        {
            $msg = 'failed to start queue';
            return false;
        }
    }

    public static function queueStatus() : int
    {
        if (!file_exists(self::PID_FILE))
            return 0;

        if (!($fh = fopen(self::PID_FILE, 'r')))
            return 0;

        if (!flock($fh, LOCK_EX | LOCK_NB, $wouldblock) && $wouldblock)
            $pid = OS_WIN ? -1 : fread($fh, 16);            // Note: flock() is mandatory under WIN; so the pid file can't be read
        else
            Log::info('found unlocked PID file for process', fread($fh, 16));

        fclose($fh);
        return $pid ?? 0;
    }

    public static function queueLock(int $pid) : bool
    {
        if (!(self::$lockFile = fopen(self::PID_FILE, 'c+')))
            return false;

        if (!flock(self::$lockFile, LOCK_EX | LOCK_NB))
        {
            fclose(self::$lockFile);
            CLI::write('another queue is already running', Log::LEVEL_INFO);
            return false;
        }

        ftruncate(self::$lockFile, 0);
        fwrite(self::$lockFile, $pid);
        fflush(self::$lockFile);
        return true;
    }

    public static function queueFree() : void
    {
        if (!self::$lockFile)
            return;

        fclose(self::$lockFile);
        self::$lockFile = null;
     // unlink(self::PID_FILE);                             // don't actually unlink. After fclose() another process might have claimed it and we'd be deleting a foreign pid file.
    }

    public static function urlize(string $str, bool $allowLocales = false, bool $profile = false) : string
    {
        $search  = ['<',    '>',    ' / ', "'"];
        $replace = ['&lt;', '&gt;', '-',   '' ];
        $str = str_replace($search, $replace, $str);

        if ($profile)
        {
            $str = str_replace(['(', ')'], ['', ''], $str);
            $accents = array(
                "ß" => "ss",
                "á" => "a", "ä" => "a", "à" => "a", "â" => "a",
                "è" => "e", "ê" => "e", "é" => "e", "ë" => "e",
                "í" => "i", "î" => "i", "ì" => "i", "ï" => "i",
                "ñ" => "n",
                "ò" => "o", "ó" => "o", "ö" => "o", "ô" => "o",
                "ú" => "u", "ü" => "u", "û" => "u", "ù" => "u",
                "œ" => "oe",
                "Á" => "A", "Ä" => "A", "À" => "A", "Â" => "A",
                "È" => "E", "Ê" => "E", "É" => "E", "Ë" => "E",
                "Í" => "I", "Î" => "I", "Ì" => "I", "Ï" => "I",
                "Ñ" => "N",
                "Ò" => "O", "Ó" => "O", "Ö" => "O", "Ô" => "O",
                "Ú" => "U", "Ü" => "U", "Û" => "U", "Ù" => "U",
                "Œ" => "Oe"
            );
            $str = strtr($str, $accents);
        }

        $str = trim($str);

        if ($allowLocales)
            $str = str_replace(' ', '-', $str);
        else
            $str = preg_replace('/[^a-z0-9]/i', '-', $str);

        $str = str_replace('--', '-', $str);
        $str = str_replace('--', '-', $str);

        $str = rtrim($str, '-');
        $str = strtolower($str);

        return $str;
    }

    public static function getRealms() : array
    {
        if (!DB::isConnectable(DB_AUTH) || self::$realms)
            return self::$realms;

        $realms = DB::Auth()->selectAssoc(
           'SELECT `id` AS ARRAY_KEY,
                   `name`,
                   CASE WHEN `timezone` BETWEEN  2 AND  5 THEN "us" # US, Oceanic, Latin America, Americas-Tournament
                        WHEN `timezone` BETWEEN  6 AND  7 THEN "kr" # KR, KR-Tournament
                        WHEN `timezone` BETWEEN  8 AND 13 THEN "eu" # GB, DE, FR, ES, RU, EU-Tournament
                        WHEN `timezone` BETWEEN 14 AND 15 THEN "tw" # TW, TW-Tournament
                        WHEN `timezone` BETWEEN 16 AND 25 THEN "cn" # CN, CN1-8, CN-Tournament
                        ELSE "dev" END AS "region",                 # 1: Dev, 26: Test, 27: Test Tournament, 28: QA, 30: Test2, 31+: misc
                   `allowedSecurityLevel` AS "access"
            FROM   `realmlist`
            WHERE  `gamebuild` = %i',
            WOW_BUILD
        );

        if (!$realms)
            return [];

        foreach ($realms as $rId => $rData)
        {
            // realm in db but no connection info set
            if (!DB::isConnectable(DB_CHARACTERS . $rId))
                continue;

            // filter by access level
            if ($rData['access'] == SEC_ADMINISTRATOR   && (CLI || User::isInGroup(U_GROUP_DEV | U_GROUP_ADMIN)))
                $rData['access'] = U_GROUP_DEV | U_GROUP_ADMIN;
            else if ($rData['access'] == SEC_GAMEMASTER && (CLI || User::isInGroup(U_GROUP_DEV | U_GROUP_ADMIN | U_GROUP_MOD)))
                $rData['access'] = U_GROUP_DEV | U_GROUP_ADMIN | U_GROUP_MOD;
            else if ($rData['access'] == SEC_MODERATOR  && (CLI || User::isInGroup(U_GROUP_DEV | U_GROUP_ADMIN | U_GROUP_MOD | U_GROUP_BUREAU)))
                $rData['access'] = U_GROUP_DEV | U_GROUP_ADMIN | U_GROUP_MOD | U_GROUP_BUREAU;
            else if ($rData['access'] > SEC_PLAYER && !CLI)
                continue;

            // filter dev realms
            if ($rData['region'] === 'dev')
            {
                if (CLI || User::isInGroup(U_GROUP_DEV | U_GROUP_ADMIN))
                    $rData['access'] = U_GROUP_DEV | U_GROUP_ADMIN;
                else
                    continue;
            }

            self::$realms[$rId] = $rData;
        }

        return self::$realms;
    }

    public static function getRegions() : array
    {
        self::getRealms();

        // sort depends on encountered order in `auth`.`realmlist`. Is that a problem?
        return array_unique(array_column(self::$realms, 'region'));
    }

    private static function queueInsert(int $realmId, int $guid, int $type, int $localId) : void
    {
        if ($row = DB::Aowow()->selectRow('SELECT `status` AS "0", UNIX_TIMESTAMP(`lastUpdated`) AS "1" FROM ::profiler_sync WHERE `realm` = %i AND `realmGUID` = %i AND `type` = %i', $realmId, $guid, $type))
        {
            [$status, $lastUpdated] = $row;
            // don't reschedule profiles set READY within PROFILER_RESYNC_DELAY
            if (!in_array($status, [PR_QUEUE_STATUS_WAITING, PR_QUEUE_STATUS_WORKING]) && ($status != PR_QUEUE_STATUS_READY || Cfg::get('DEBUG') || $lastUpdated + Cfg::get('PROFILER_RESYNC_DELAY') < time()))
                DB::Aowow()->qry('UPDATE ::profiler_sync SET `status` = %i, `errorCode` = 0 WHERE `realm` = %i AND `realmGUID` = %i AND `type` = %i AND `typeId` = %i', PR_QUEUE_STATUS_WAITING, $realmId, $guid, $type, $localId);
        }
        else
            DB::Aowow()->qry('INSERT INTO ::profiler_sync (`realm`, `realmGUID`, `type`, `typeId`, `status`, `errorCode`) VALUES (%i, %i, %i, %i, %i, 0)', $realmId, $guid, $type, $localId, PR_QUEUE_STATUS_WAITING);
    }

    public static function scheduleResync(int $type, int $realmId, int $guid) : int
    {
        $newId = 0;

        switch ($type)
        {
            case Type::PROFILE:
                if ($newId = DB::Aowow()->selectCell('SELECT `id` FROM ::profiler_profiles WHERE `realm` = %i AND `realmGUID` = %i', $realmId, $guid))
                    self::queueInsert($realmId, $guid, Type::PROFILE, $newId);

                break;
            case Type::GUILD:
                if ($newId = DB::Aowow()->selectCell('SELECT `id` FROM ::profiler_guild WHERE `realm` = %i AND `realmGUID` = %i', $realmId, $guid))
                    self::queueInsert($realmId, $guid, Type::GUILD, $newId);

                break;
            case Type::ARENA_TEAM:
                if ($newId = DB::Aowow()->selectCell('SELECT `id` FROM ::profiler_arena_team WHERE `realm` = %i AND `realmGUID` = %i', $realmId, $guid))
                    self::queueInsert($realmId, $guid, Type::ARENA_TEAM, $newId);

                break;
            default:
                Log::warn('scheduling resync for unknown DBType #'.$type.' omiting..');
                return 0;
        }

        if (!$newId)
            Log::warn('tried to resync type #'.$type.' guid #'.$guid.' from realm #'.$realmId.' without preloaded data');
        else if (!self::queueStart($msg))
            Log::error($msg);

        return $newId;
    }

    /*  return
            <status object> [
                nQueueProcesses,
                [statusCode, timeToRefresh, curQueuePos, errorCode, nResyncs],
                [<anotherStatus>]
                ...
            ]

            statusCode:
                0: end the request
                1: waiting
                2: working...
                3: ready; click to view
                4: error / retry
            timeToRefresh:
                msec till the client may ask for another update
            curQueuePos:
                position in the queue
            errorCode:
                0: unk error
                1: char does not exist
                2: armory gone
            nResyncs:
                ??? .. if !nResyncs && !timeToRefresh prints "Adding to queue..." but will not ping the server for updates...?
    */
    public static function resyncStatus(int $type, array $subjectGUIDs) : string
    {
        $response = [Cfg::get('PROFILER_ENABLE') ? 2 : 0];  // in theory you could have multiple queues; used as divisor in wait time estimation: (15 / x) + 2
        if (!$subjectGUIDs)
            $response[] = [PR_QUEUE_STATUS_ENDED, 0, 0, PR_QUEUE_ERROR_CHAR];
        else
        {
            // error out all profiles with status WORKING, that are older than 60sec
            DB::Aowow()->qry('UPDATE ::profiler_sync SET `status` = %i, `errorCode` = %i WHERE `status` = %i AND `lastUpdated` < NOW() - INTERVAL 1 MINUTE', PR_QUEUE_STATUS_ERROR, PR_QUEUE_ERROR_UNK, PR_QUEUE_STATUS_WORKING);

            $subjectStatus = DB::Aowow()->selectAssoc('SELECT `typeId` AS ARRAY_KEY, `status`, `realm`, `errorCode` FROM ::profiler_sync WHERE `type` = %i AND `typeId` IN %in', $type, $subjectGUIDs);
            $queue         = DB::Aowow()->selectCol('SELECT CONCAT(`type`, ":", `typeId`) FROM ::profiler_sync WHERE `status` = %i ORDER BY `lastUpdated` ASC', PR_QUEUE_STATUS_WAITING);
            foreach ($subjectGUIDs as $guid)
            {
                if (empty($subjectStatus[$guid]))           // whelp, thats some error..
                    $response[] = [PR_QUEUE_STATUS_ERROR, 0, 0, PR_QUEUE_ERROR_UNK];
                else if ($subjectStatus[$guid]['status'] == PR_QUEUE_STATUS_ERROR)
                    $response[] = [PR_QUEUE_STATUS_ERROR, 0, 0, $subjectStatus[$guid]['errorCode']];
                else if ($subjectStatus[$guid]['status'] == PR_QUEUE_STATUS_READY)
                    $response[] = [PR_QUEUE_STATUS_READY, 0, 0, 0];
                else
                    $response[] = array(
                        $subjectStatus[$guid]['status'],
                        Cfg::get('PROFILER_RESYNC_PING'),
                        array_search($type.':'.$guid, $queue) + 1,
                        0,
                        1                                   // nResyncs - unsure about this one
                    );
            }
        }

        return Util::toJSON($response);
    }

    public static function getCharFromRealm(int $realmId, int $charGuid) : int
    {
        $char = DB::Characters($realmId)->selectRow('SELECT c.* FROM characters c WHERE c.`guid` = %i', $charGuid);
        if (!$char)
            return self::FETCH_RESULT_ERR_NOT_FOUND;

        if (!$char['name'])
            return self::FETCH_RESULT_ERR_NAME_EMPTY;

        // reminder: this query should not fail: a placeholder entry is created as soon as a char listview is created or profile detail page is called
        $profile = DB::Aowow()->selectRow('SELECT `id`, `lastupdated` FROM ::profiler_profiles WHERE `realm` = %i AND `realmGUID` = %i', $realmId, $char['guid']);
        if (!$profile)
            return self::FETCH_RESULT_ERR_INTERNAL;         // well ... it failed

        $profileId = $profile['id'];

        CLI::write('fetching char '.$char['name'].' (#'.$charGuid.') from realm #'.$realmId, Log::LEVEL_INFO);

        if (!$char['online'] && $char['logout_time'] <= $profile['lastupdated'])
        {
            DB::Aowow()->qry('UPDATE ::profiler_profiles SET `lastupdated` = %i WHERE `id` = %i', time(), $profileId);
            return self::FETCH_RESULT_OK_UNCHANGED;
        }

        $ra = ChrRace::from($char['race']);
        $cl = ChrClass::from($char['class']);


        /*************/
        /* equipment */
        /*************/

        /* enchantment-Indizes
         *  0: permEnchant
         *  3: tempEnchant
         *  6: gem1
         *  9: gem2
         * 12: gem3
         * 15: socketBonus [not used]
         * 18: extraSocket [only check existance]
         * 21 - 30: randomProp enchantments
         */


        DB::Aowow()->qry('DELETE FROM ::profiler_items WHERE `id` = %i', $profileId);
        $items    = DB::Characters($realmId)->selectAssoc('SELECT ci.`slot` AS ARRAY_KEY, ii.`itemEntry`, ii.`enchantments`, ii.`randomPropertyId` FROM character_inventory ci JOIN item_instance ii ON ci.`item` = ii.`guid` WHERE ci.`guid` = %i AND `bag` = 0 AND `slot` BETWEEN 0 AND 18', $char['guid']);

        $gemItems = [];
        $permEnch = [];
        $mhItem   = 0;
        $ohItem   = 0;

        foreach ($items as $slot => $item)
        {
            $ench  = explode(' ', $item['enchantments']);
            $gEnch = [];
            foreach ([6, 9, 12] as $idx)
                if ($ench[$idx])
                    $gEnch[$idx] = $ench[$idx];

            if ($gEnch)
            {
                $gi = DB::Aowow()->selectCol('SELECT `gemEnchantmentId` AS ARRAY_KEY, `id` FROM ::items WHERE `class` = %i AND `gemEnchantmentId` IN %in', ITEM_CLASS_GEM, $gEnch);
                foreach ($gEnch as $eId)
                {
                    if (!isset($gi[$eId]))
                        continue;

                    $gemItems[$eId] ??= [$gi[$eId], 0];
                    $gemItems[$eId][1]++;
                }
            }

            if ($slot + 1 == 16)
                $mhItem = $item['itemEntry'];
            if ($slot + 1 == 17)
                $ohItem = $item['itemEntry'];

            if ($ench[0])
                $permEnch[$slot] = $ench[0];

            $data = array(
                'id'          => $profileId,
                'slot'        => $slot + 1,
                'item'        => $item['itemEntry'],
                'subItem'     => $item['randomPropertyId'],
                'permEnchant' => $ench[0],
                'tempEnchant' => $ench[3],
                'extraSocket' => (int)!!$ench[18],
                'gem1'        => isset($gemItems[$ench[6]])  ? $gemItems[$ench[6]][0]  : 0,
                'gem2'        => isset($gemItems[$ench[9]])  ? $gemItems[$ench[9]][0]  : 0,
                'gem3'        => isset($gemItems[$ench[12]]) ? $gemItems[$ench[12]][0] : 0,
                'gem4'        => 0                  // serverside items cant have more than 3 sockets. (custom profile thing)
            );

            DB::Aowow()->qry('INSERT INTO ::profiler_items %v', $data);
        }

        CLI::write(' ..inventory', Log::LEVEL_INFO, tmpRow: true);


        /**************/
        /* basic info */
        /**************/

        $data = array(
            'realm'             => $realmId,
            'realmGUID'         => $charGuid,
            'name'              => $char['name'],
            'renameItr'         => 0,
            'race'              => $char['race'],
            'class'             => $char['class'],
            'level'             => $char['level'],
            'gender'            => $char['gender'],
            'skincolor'         => $char['skin'],
            'facetype'          => $char['face'],           // maybe features
            'hairstyle'         => $char['hairStyle'],
            'haircolor'         => $char['hairColor'],
            'features'          => $char['facialStyle'],    // maybe facetype
            'title'             => $char['chosenTitle'] ? (DB::Aowow()->selectCell('SELECT `id` FROM ::titles WHERE `bitIdx` = %i', $char['chosenTitle']) ?? 0) : 0,
            'playedtime'        => $char['totaltime'],
            'nomodelMask'       => ($char['playerFlags'] & self::CHAR_HIDE_HELM ? (1 << self::NOMODEL_BIT_HEAD) : 0) | ($char['playerFlags'] & self::CHAR_HIDE_CLOAK ? (1 << self::NOMODEL_BIT_BACK) : 0),
            'talenttree1'       => 0,
            'talenttree2'       => 0,
            'talenttree3'       => 0,
            'talentbuild1'      => '',
            'talentbuild2'      => '',
            'glyphs1'           => '',
            'glyphs2'           => '',
            'activespec'        => $char['activeTalentGroup'],
            'guild'             => null,
            'guildRank'         => null,
            'gearscore'         => 0,
            'achievementpoints' => 0
        );

        // char is flagged for rename
        if ($char['at_login'] & 0x1)
        {
            if ($ri = DB::Aowow()->selectCell('SELECT MAX(`renameItr`) FROM ::profiler_profiles WHERE `realm` = %i AND `realmGUID` = %i', $realmId, $charGuid))
                $data['renameItr'] = $ri;
            else if ($ri = DB::Aowow()->selectCell('SELECT MAX(`renameItr`) FROM ::profiler_profiles WHERE `realm` = %i AND `custom` = 0 AND `name` = %s', $realmId, $char['name']))
                $data['renameItr'] = ++$ri;
            else
                $data['renameItr'] = 1;
        }


        /********************/
        /* talents + glyphs */
        /********************/

        $t = DB::Characters($realmId)->selectCol('SELECT `talentGroup` AS ARRAY_KEY, `spell` AS ARRAY_KEY2, `spell` FROM character_talent WHERE `guid` = %i', $char['guid']);
        $g = DB::Characters($realmId)->selectAssoc('SELECT `talentGroup` AS ARRAY_KEY, `glyph1` AS "g1", `glyph2` AS "g4", `glyph3` AS "g5", `glyph4` AS "g2", `glyph5` AS "g3", `glyph6` AS "g6" FROM character_glyphs WHERE `guid` = %i', $char['guid']);
        for ($i = 0; $i < 2; $i++)
        {
            // talents
            for ($j = 0; $j < 3; $j++)
            {
                $_ = DB::Aowow()->selectCol('SELECT `spell` AS ARRAY_KEY, MAX(IF(`spell` IN %in, `rank`, 0)) FROM ::talents WHERE `class` = %i AND `tab` = %i GROUP BY `id` ORDER BY `row`, `col` ASC', $t[$i] ?? [0], $cl->value, $j);
                $data['talentbuild'.($i + 1)] .= implode('', $_);
                if ($data['activespec'] == $i)
                    $data['talenttree'.($j + 1)] = array_sum($_);
            }

            // glyphs
            if (isset($g[$i]))
            {
                $gProps = [];
                for ($j = 1; $j <= 6; $j++)
                    if ($g[$i]['g'.$j])
                        $gProps[$j] = $g[$i]['g'.$j];

                if ($gProps)
                {
                    $gItems = DB::Aowow()->selectCol(
                       'SELECT i.`id`
                        FROM ::glyphproperties gp
                        JOIN ::spell s ON s.`effect1MiscValue` = gp.`id` AND s.`effect1Id` = %i
                        JOIN ::items i ON i.`class` = %i AND i.`spellId1` = s.`id` AND (i.`cuFlags` & %i) = 0
                        WHERE gp.`id` IN %in',
                        SPELL_EFFECT_APPLY_GLYPH, ITEM_CLASS_GLYPH, CUSTOM_DISABLED | CUSTOM_UNAVAILABLE | CUSTOM_EXCLUDE_FOR_LISTVIEW, $gProps
                    );

                    if ($gItems)
                        $data['glyphs'.($i + 1)] = implode(':', $gItems);
                }
            }
        }

        $t = array(
            'spent' => [$data['talenttree1'], $data['talenttree2'], $data['talenttree3']],
            'spec'  => 0
        );
        if ($t['spent'][0] > $t['spent'][1] && $t['spent'][0] > $t['spent'][2])
            $t['spec'] = 1;
        else if ($t['spent'][1] > $t['spent'][0] && $t['spent'][1] > $t['spent'][2])
            $t['spec'] = 2;
        else if ($t['spent'][2] > $t['spent'][1] && $t['spent'][2] > $t['spent'][0])
            $t['spec'] = 3;

        // calc gearscore
        if ($items)
            $data['gearscore'] += (new ItemList(array(['id', array_column($items, 'itemEntry')])))->getScoreTotal($data['class'], $t, $mhItem, $ohItem);

        if ($gemItems)
        {
            $gemScores = new ItemList(array(['id', array_column($gemItems, 0)]));
            foreach ($gemItems as [$itemId, $mult])
                if (isset($gemScores->json[$itemId]['gearscore']))
                    $data['gearscore'] += $gemScores->json[$itemId]['gearscore'] * $mult;
        }

        if ($permEnch)                                      // fuck this shit .. we are guestimating this!
        {
            // enchantId => multiple spells => multiple items with varying itemlevels, quality, whatevs
            // cant reasonably get to the castItem from enchantId and slot

            $profSpec = DB::Aowow()->selectAssoc('SELECT `id` AS ARRAY_KEY, `skillLevel` AS "1", `skillLine` AS "0" FROM ::itemenchantment WHERE `id` IN %in', $permEnch);
            foreach ($permEnch as $slot => $eId)
            {
                if (!isset($profSpec[$eId]))
                {
                    Log::info('char #'.$charGuid.' on realm #'.$realmId.' has item in slot #'.$slot.' with invalid perm enchantment #'.CLI::bold($eId));
                    continue;
                }

                if ($x = Util::getEnchantmentScore(0, 0, !!$profSpec[$eId][1], $eId))
                    $data['gearscore'] += $x;
                else if ($profSpec[$eId][0] != 776)         // not runeforging
                    $data['gearscore'] += 17;               // assume high quality enchantment for unknown cases
            }
        }

        $data['lastupdated'] = time();

        CLI::write(' ..basic info', Log::LEVEL_INFO, tmpRow: true);


        /***************/
        /* hunter pets */
        /***************/

        if ($cl == ChrClass::HUNTER)
        {
            DB::Aowow()->qry('DELETE FROM ::profiler_pets WHERE `owner` = %i', $profileId);
            $pets = DB::Characters($realmId)->selectAssoc('SELECT `id` AS ARRAY_KEY, `entry`, `modelId`, `name` FROM character_pet WHERE `owner` = %i', $charGuid);
            foreach ($pets as $petGuid => $petData)
            {
                $petSpells = DB::Characters($realmId)->selectCol('SELECT `spell` FROM pet_spell WHERE `guid` = %i', $petGuid);
                $morePet   = DB::Aowow()->selectRow(
                   'SELECT    IFNULL(c3.`id`, IFNULL(c2.`id`, IFNULL(c1.`id`, c.`id`))) AS "entry", p.`type`, c.`family`
                    FROM      ::pet p
                    JOIN      ::creature c ON c.`family` = p.`id`
                    LEFT JOIN ::creature c1 ON c1.`difficultyEntry1` = c.`id`
                    LEFT JOIN ::creature c2 ON c2.`difficultyEntry2` = c.`id`
                    LEFT JOIN ::creature c3 ON c3.`difficultyEntry3` = c.`id`
                    WHERE     c.`id` = %i',
                    $petData['entry']
                );

                if (!$morePet)
                {
                    Log::info('char #'.$charGuid.' on realm #'.$realmId.' owns pet #'.$petGuid.' (creature entry: #'.$petData['entry'].') without pet family. skipping...');
                    continue;
                }

                $_ = DB::Aowow()->selectCol(
                   'SELECT    IFNULL(t2.`rank`, 0)
                    FROM      ::talents t1
                    LEFT JOIN (SELECT `id`, `rank` FROM ::talents WHERE `spell` IN %in) t2 ON t2.`id` = t1.`id`
                    WHERE     `class` = 0 AND `petTypeMask` = %i
                    GROUP BY  t1.`id`
                    ORDER BY  t1.`row`, t1.`col`, t1.`id` ASC',
                    $petSpells ?: [0], 1 << $morePet['type']
                );

                $pet = array(
                    'id'        => $petGuid,
                    'owner'     => $profileId,
                    'name'      => $petData['name'],
                    'family'    => $morePet['family'],
                    'npc'       => $morePet['entry'],
                    'displayId' => $petData['modelId'],
                    'talents'   => implode('', $_)
                );

                DB::Aowow()->qry('INSERT INTO ::profiler_pets %v', $pet);
            }

            CLI::write(' ..hunter pets', Log::LEVEL_INFO, tmpRow: true);
        }


        /*******************/
        /* completion data */
        /*******************/

        // done quests //

        DB::Aowow()->qry('DELETE FROM ::profiler_completion_quests WHERE `id` = %i', $profileId);

        if ($quests = DB::Characters($realmId)->selectCol('SELECT `quest` FROM character_queststatus_rewarded WHERE `guid` = %i', $char['guid']))
            DB::Aowow()->qry('INSERT INTO ::profiler_completion_quests %m', array(
                'id'      => array_fill(0, count($quests), $profileId),
                'questId' => $quests
            ));

        CLI::write(' ..quests', Log::LEVEL_INFO, tmpRow: true);


        // known skills (professions only) //

        DB::Aowow()->qry('DELETE FROM ::profiler_completion_skills WHERE `id` = %i', $profileId);

        $skAllowed = DB::Aowow()->selectCol('SELECT `id` FROM ::skillline WHERE `typeCat` IN (9, 11) AND (`cuFlags` & %i) = 0', CUSTOM_EXCLUDE_FOR_LISTVIEW);
        if ($skills = DB::Characters($realmId)->selectAssoc('SELECT `skill`, `value`, `max` FROM character_skills WHERE `guid` = %i AND `skill` IN %in', $char['guid'], $skAllowed))
        {
            $racials = DB::Aowow()->selectAssoc('SELECT `effect1MiscValue` AS ARRAY_KEY, `effect1DieSides` + `effect1BasePoints` AS qty, `reqRaceMask`, `reqClassMask` FROM ::spell WHERE `typeCat` = -4 AND `effect1Id` = %i AND `effect1AuraId` = %i', SPELL_EFFECT_APPLY_AURA, SPELL_AURA_MOD_SKILL_TALENT);

            foreach ($skills as &$sk)                           // apply racial profession bonuses
            {
                if (!isset($racials[$sk['skill']]))
                    continue;

                $r = $racials[$sk['skill']];
                if ($ra->matches($r['reqRaceMask']) && $cl->matches($r['reqClassMask']))
                {
                    $sk['value'] += $r['qty'];
                    $sk['max']   += $r['qty'];
                }
            }
            unset($sk);

            DB::Aowow()->qry('INSERT INTO ::profiler_completion_skills %m', array(
                'id'      => array_fill(0, count($skills), $profileId),
                'skillId' => array_column($skills, 'skill'),
                'value'   => array_column($skills, 'value'),
                'max'     => array_column($skills, 'max')
            ));
        }

        CLI::write(' ..professions', Log::LEVEL_INFO, tmpRow: true);


        // reputation //

        DB::Aowow()->qry('DELETE FROM ::profiler_completion_reputation WHERE `id` = %i', $profileId);

        // get base values for this race/class
        $reputation = [];
        $baseRep    = DB::Aowow()->selectCol(
           'SELECT `id` AS ARRAY_KEY, `baseRepValue1` FROM ::factions WHERE `baseRepValue1` AND (`baseRepRaceMask1` & %i OR (`baseRepClassMask1` AND NOT `baseRepRaceMask1`)) AND ((`baseRepClassMask1` & %i) OR NOT `baseRepClassMask1`) UNION
            SELECT `id` AS ARRAY_KEY, `baseRepValue2` FROM ::factions WHERE `baseRepValue2` AND (`baseRepRaceMask2` & %i OR (`baseRepClassMask2` AND NOT `baseRepRaceMask2`)) AND ((`baseRepClassMask2` & %i) OR NOT `baseRepClassMask2`) UNION
            SELECT `id` AS ARRAY_KEY, `baseRepValue3` FROM ::factions WHERE `baseRepValue3` AND (`baseRepRaceMask3` & %i OR (`baseRepClassMask3` AND NOT `baseRepRaceMask3`)) AND ((`baseRepClassMask3` & %i) OR NOT `baseRepClassMask3`) UNION
            SELECT `id` AS ARRAY_KEY, `baseRepValue4` FROM ::factions WHERE `baseRepValue4` AND (`baseRepRaceMask4` & %i OR (`baseRepClassMask4` AND NOT `baseRepRaceMask4`)) AND ((`baseRepClassMask4` & %i) OR NOT `baseRepClassMask4`)',
            $ra->toMask(), $cl->toMask(), $ra->toMask(), $cl->toMask(), $ra->toMask(), $cl->toMask(), $ra->toMask(), $cl->toMask()
        );

        $insCols = [];
        if ($reputation = DB::Characters($realmId)->selectAssoc('SELECT `faction`, `standing` FROM character_reputation WHERE `guid` = %i AND (`flags` & 0x4) = 0', $char['guid']))
        {
            // merge back base values for encountered factions
            foreach ($reputation as $set)
            {
                $insCols['id'][]        = $profileId;
                $insCols['factionId'][] = $set['faction'];
                $insCols['standing'][]  = $set['standing'] + ($baseRep[$set['faction']] ?? 0);

                unset($baseRep[$set['faction']]);
            }
        }

        // insert base values for not yet encountered factions
        foreach ($baseRep as $id => $val)
        {
            $insCols['id'][]        = $profileId;
            $insCols['factionId'][] = $id;
            $insCols['standing'][]  = $val;
        }

        DB::Aowow()->qry('INSERT INTO ::profiler_completion_reputation %m', $insCols);

        CLI::write(' ..reputation', Log::LEVEL_INFO, tmpRow: true);


        // known titles //

        DB::Aowow()->qry('DELETE FROM ::profiler_completion_titles WHERE `id` = %i', $profileId);

        if ($indizes = Util::indexBitBlob($char['knownTitles']))
            DB::Aowow()->qry('INSERT INTO ::profiler_completion_titles SELECT %i, `id` FROM ::titles WHERE `bitIdx` IN %in', $profileId, $indizes);

        CLI::write(' ..titles', Log::LEVEL_INFO, tmpRow: true);


        // achievements //

        DB::Aowow()->qry('DELETE FROM ::profiler_completion_achievements WHERE `id` = %i', $profileId);

        if ($achievements = DB::Characters($realmId)->selectAssoc('SELECT `achievement`, `date` FROM character_achievement WHERE `guid` = %i', $char['guid']))
        {
            DB::Aowow()->qry('INSERT INTO ::profiler_completion_achievements %m', array(
                'id'            => array_fill(0, count($achievements), $profileId),
                'achievementId' => array_column($achievements, 'achievement'),
                'date'          => array_column($achievements, 'date')
            ));

            $data['achievementpoints'] = DB::Aowow()->selectCell('SELECT SUM(`points`) FROM ::achievement WHERE `id` IN %in AND (`flags` & %i) = 0', array_column($achievements, 'achievement'), ACHIEVEMENT_FLAG_COUNTER) ?? 0;
        }

        CLI::write(' ..achievements', Log::LEVEL_INFO, tmpRow: true);


        // raid progression //

        DB::Aowow()->qry('DELETE FROM ::profiler_completion_statistics WHERE `id` = %i', $profileId);

        if ($progress = DB::Characters($realmId)->selectAssoc('SELECT `criteria`, `date`, `counter` FROM character_achievement_progress WHERE `guid` = %i AND `criteria` IN %in', $char['guid'], self::$raidProgression))
        {
            array_walk($progress, fn(&$x)  => $x['achievement'] = array_search($x['criteria'], self::$raidProgression));

            DB::Aowow()->qry('INSERT INTO ::profiler_completion_statistics %m', array(
                'id'            => array_fill(0, count($progress), $profileId),
                'achievementId' => array_column($progress, 'achievement'),
                'date'          => array_column($progress, 'date'),
                'counter'       => array_column($progress, 'counter')
            ));
        }

        CLI::write(' ..raid progression', Log::LEVEL_INFO, tmpRow: true);


        // known spells //

        DB::Aowow()->qry('DELETE FROM ::profiler_completion_spells WHERE `id` = %i', $profileId);

        if ($spells = DB::Characters($realmId)->selectCol('SELECT `spell` FROM character_spell WHERE `guid` = %i AND `disabled` = 0', $char['guid']))
            DB::Aowow()->qry('INSERT INTO ::profiler_completion_spells %m', array(
                'id'      => array_fill(0, count($spells), $profileId),
                'spellId' => $spells
            ));

        // apply auto-learned spells from trade skills
        if ($skills)
            DB::Aowow()->qry(
               'INSERT INTO ::profiler_completion_spells
                SELECT      %i, `spellId`
                FROM        ::skilllineability
                WHERE       `skillLineId` IN %in AND
                            `acquireMethod` = 1 AND
                            (`reqRaceMask`  = 0 OR `reqRaceMask`  & %i) AND
                            (`reqClassMask` = 0 OR `reqClassMask` & %i)',
                $profileId,
                array_column($skills, 'skill'),
                $ra->toMask(),
                $cl->toMask()
            );

        CLI::write(' ..known spells (vanity pets & mounts)', Log::LEVEL_INFO, tmpRow: true);


        /****************/
        /* related data */
        /****************/

        // guilds
        if ($guild = DB::Characters($realmId)->selectRow('SELECT g.`name` AS `name`, g.`guildid` AS `id`, gm.`rank` FROM guild_member gm JOIN guild g ON g.`guildid` = gm.`guildid` WHERE gm.`guid` = %i', $char['guid']))
        {
            $guildId = 0;
            if (!($guildId = DB::Aowow()->selectCell('SELECT id FROM ::profiler_guild WHERE realm = %i AND realmGUID = %i', $realmId, $guild['id'])))
            {
                $gData = array(                                  // only most basic data
                    'realm'     => $realmId,
                    'realmGUID' => $guild['id'],
                    'name'      => $guild['name'],
                    'nameUrl'   => self::urlize($guild['name']),
                    'stub'      => 1
                );

                $guildId = DB::Aowow()->qry('INSERT IGNORE INTO ::profiler_guild %v', $gData);
            }

            $data['guild']     = $guildId;
            $data['guildRank'] = $guild['rank'];
        }

        CLI::write(' ..basic guild data', Log::LEVEL_INFO, tmpRow: true);


        // arena teams
        $teams = DB::Characters($realmId)->selectAssoc('SELECT at.`arenaTeamId` AS ARRAY_KEY, at.`name`, at.`type`, IF(at.`captainGuid` = atm.`guid`, 1, 0) AS `captain`, atm.* FROM arena_team at JOIN arena_team_member atm ON atm.`arenaTeamId` = at.`arenaTeamId` WHERE atm.`guid` = %i', $char['guid']);
        foreach ($teams as $rGuid => $t)
        {
            $teamId = 0;
            if (!($teamId = DB::Aowow()->selectCell('SELECT `id` FROM ::profiler_arena_team WHERE `realm` = %i AND `realmGUID` = %i', $realmId, $rGuid)))
            {
                $team = array(                                  // only most basic data
                    'realm'     => $realmId,
                    'realmGUID' => $rGuid,
                    'name'      => $t['name'],
                    'nameUrl'   => self::urlize($t['name']),
                    'type'      => $t['type'],
                    'stub'      => 1
                );

                $teamId = DB::Aowow()->qry('INSERT IGNORE INTO ::profiler_arena_team %v', $team);
            }

            $member = array(
                'arenaTeamId'    => $teamId,
                'profileId'      => $profileId,
                'captain'        => $t['captain'],
                'weekGames'      => $t['weekGames'],
                'weekWins'       => $t['weekWins'],
                'seasonGames'    => $t['seasonGames'],
                'seasonWins'     => $t['seasonWins'],
                'personalRating' => $t['personalRating']
            );

            // delete members from other teams of the same type
            DB::Aowow()->qry(
               'DELETE atm
                FROM   ::profiler_arena_team_member atm
                JOIN   ::profiler_arena_team at ON atm.`arenaTeamId` = at.`id` AND at.`type` = %i
                WHERE  atm.`profileId` = %i AND atm.`arenaTeamId` <> %i',
                $t['type'], $profileId, $teamId
            );

            DB::Aowow()->qry('INSERT INTO ::profiler_arena_team_member %v ON DUPLICATE KEY UPDATE %a', $member, array_slice($member, 2));
        }

        CLI::write(' ..associated arena teams', Log::LEVEL_INFO, tmpRow: true);

        /*********************/
        /* mark char as done */
        /*********************/

        if (DB::Aowow()->qry('UPDATE ::profiler_profiles SET %a WHERE `realm` = %i AND `realmGUID` = %i', $data, $realmId, $charGuid) !== null)
            DB::Aowow()->qry('UPDATE ::profiler_profiles SET `stub` = 0 WHERE `id` = %i', $profileId);

        return self::FETCH_RESULT_OK;
    }

    public static function getGuildFromRealm(int $realmId, int $guildGuid) : int
    {
        $guild = DB::Characters($realmId)->selectRow('SELECT `guildId`, `name`, `createDate`, `info`, `backgroundColor`, `emblemStyle`, `emblemColor`, `borderStyle`, `borderColor` FROM guild WHERE `guildId` = %i', $guildGuid);
        if (!$guild)
            return self::FETCH_RESULT_ERR_NOT_FOUND;

        if (!$guild['name'])
            return self::FETCH_RESULT_ERR_NAME_EMPTY;

        // reminder: this query should not fail: a placeholder entry is created as soon as a guild listview is created or guild detail page is called
        $guildId = DB::Aowow()->selectCell('SELECT `id` FROM ::profiler_guild WHERE `realm` = %i AND `realmGUID` = %i', $realmId, $guild['guildId']);

        CLI::write('fetching guild #'.$guildGuid.' from realm #'.$realmId, Log::LEVEL_INFO);


        /**************/
        /* Guild Data */
        /**************/

        unset($guild['guildId']);
        $guild['nameUrl'] = self::urlize($guild['name']);

        DB::Aowow()->qry('UPDATE ::profiler_guild SET %a WHERE `realm` = %i AND `realmGUID` = %i', $guild, $realmId, $guildGuid);

        // ranks
        DB::Aowow()->qry('DELETE FROM ::profiler_guild_rank WHERE `guildId` = %i', $guildId);
        if ($ranks = DB::Characters($realmId)->selectAssoc('SELECT %i AS `guildId`, `rid` AS "rank", `rname` AS "name" FROM guild_rank WHERE `guildid` = %i', $guildId, $guildGuid))
            foreach ($ranks as $r)                          // at most 10 per guild. don't bother setting up a multi-insert (%m)
                DB::Aowow()->qry('INSERT INTO ::profiler_guild_rank %v', $r);

        CLI::write(' ..guild data', Log::LEVEL_INFO, tmpRow: true);


        /***************/
        /* Member Data */
        /***************/

        $conditions = array(
            ['g.guildid', $guildGuid],
            ['deleteInfos_Account', null],
            ['level', MAX_LEVEL, '<='],                     // prevents JS errors
            [['extra_flags', self::CHAR_GMFLAGS, '&'], 0]   // not a staff char
        );

        // this here should all happen within ProfileList
        $members = new RemoteProfileList($conditions, ['sv' => $realmId]);
        if ($members->error)
            return self::FETCH_RESULT_ERR_NO_MEMBERS;

        $members->initializeLocalEntries();

        CLI::write(' ..guild members', Log::LEVEL_INFO, tmpRow: true);


        /*********************/
        /* mark guild as done */
        /*********************/

        DB::Aowow()->qry('UPDATE ::profiler_guild SET `stub` = 0 WHERE `id` = %i', $guildId);

        return self::FETCH_RESULT_OK;
    }

    public static function getArenaTeamFromRealm(int $realmId, int $teamGuid) : int
    {
        $team = DB::Characters($realmId)->selectRow('SELECT `arenaTeamId`, `name`, `type`, `captainGuid`, `rating`, `seasonGames`, `seasonWins`, `weekGames`, `weekWins`, `rank`, `backgroundColor`, `emblemStyle`, `emblemColor`, `borderStyle`, `borderColor` FROM arena_team WHERE `arenaTeamId` = %i', $teamGuid);
        if (!$team)
            return self::FETCH_RESULT_ERR_NOT_FOUND;

        if (!$team['name'])
            return self::FETCH_RESULT_ERR_NAME_EMPTY;

        // reminder: this query should not fail: a placeholder entry is created as soon as a team listview is created or team detail page is called
        $teamId = DB::Aowow()->selectCell('SELECT `id` FROM ::profiler_arena_team WHERE `realm` = %i AND `realmGUID` = %i', $realmId, $team['arenaTeamId']);

        CLI::write('fetching arena team #'.$teamGuid.' from realm #'.$realmId, Log::LEVEL_INFO);


        /*************/
        /* Team Data */
        /*************/

        $captain = $team['captainGuid'];
        unset($team['captainGuid'], $team['arenaTeamId']);
        $team['nameUrl'] = self::urlize($team['name']);

        DB::Aowow()->qry('UPDATE ::profiler_arena_team SET %a WHERE `realm` = %i AND `realmGUID` = %i', $team, $realmId, $teamGuid);

        CLI::write(' ..team data', Log::LEVEL_INFO, tmpRow: true);


        /***************/
        /* Member Data */
        /***************/

        $members = DB::Characters($realmId)->selectAssoc(
           'SELECT atm.`guid` AS ARRAY_KEY, atm.`arenaTeamId`, atm.`weekGames`, atm.`weekWins`, atm.`seasonGames`, atm.`seasonWins`, atm.`personalrating`
            FROM   arena_team_member atm
            JOIN   characters c ON c.`guid` = atm.`guid` AND
                   c.`deleteInfos_Account` IS NULL AND
                   c.`level` <= %i AND
                   (c.`extra_flags` & %i) = 0
            WHERE  `arenaTeamId` = %i',
            MAX_LEVEL,
            self::CHAR_GMFLAGS,
            $teamGuid
        );

        $conditions = array(
            ['c.guid', array_keys($members)],
            ['deleteInfos_Account', null],
            ['level', MAX_LEVEL, '<='],                     // prevents JS errors
            [['extra_flags', self::CHAR_GMFLAGS, '&'], 0]   // not a staff char
        );

        $mProfiles = new RemoteProfileList($conditions, ['sv' => $realmId]);
        if ($mProfiles->error)
            return self::FETCH_RESULT_ERR_NO_MEMBERS;

        $mProfiles->initializeLocalEntries();
        foreach ($mProfiles->iterate() as $__)
        {

            $mGuid = $mProfiles->getField('guid');

            $members[$mGuid]['arenaTeamId'] = $teamId;
            $members[$mGuid]['captain']     = (int)($mGuid == $captain);
            $members[$mGuid]['profileId']   = $mProfiles->getField('id');
        }

        // delete members from other teams of the same type...
        DB::Aowow()->qry(
           'DELETE atm
            FROM   ::profiler_arena_team_member atm
            JOIN   ::profiler_arena_team at ON atm.`arenaTeamId` = at.`id` AND at.`type` = %i
            WHERE  atm.`profileId` IN %in',
            $team['type'],
            array_column($members, 'profileId')
        );

        // ...and purge this teams member
        DB::Aowow()->qry('DELETE FROM ::profiler_arena_team_member WHERE `arenaTeamId` = %i', $teamId);

        foreach ($members as $m)                            // at most 10 per team (5x2) don't bother setting up multi-insert (%m)
            DB::Aowow()->qry('INSERT INTO ::profiler_arena_team_member %v', $m);

        CLI::write(' ..team members', Log::LEVEL_INFO, tmpRow: true);


        /*********************/
        /* mark team as done */
        /*********************/

        DB::Aowow()->qry('UPDATE ::profiler_arena_team SET `stub` = 0 WHERE `id` = %i', $teamId);

        return self::FETCH_RESULT_OK;
    }
}

?>
