<?php

namespace Aowow;

if (!defined('AOWOW_REVISION'))
    die('illegal access');


class ZonesBaseResponse extends TemplateResponse implements ICache
{
    use TrListPage, TrCache;

    protected  int    $type       = Type::ZONE;
    protected  int    $cacheType  = CACHE_TYPE_LIST_PAGE;

    protected  string $template   = 'list-page-generic';
    protected  string $pageName   = 'zones';
    protected ?int    $activeTab  = parent::TAB_DATABASE;
    protected  array  $breadcrumb = [0, 6];

    protected  array  $scripts    = [[SC_JS_FILE, 'js/ShowOnMap.js']];
    protected  array  $validCats  = [true, true, [0, 1, 2], [0, 1, 2], false, false, true, false, true, true, true];

    public ?array $map = null;

    public function __construct(string $rawParam)
    {
        $this->getCategoryFromUrl($rawParam);

        parent::__construct($rawParam);
    }

    protected function generate() : void
    {
        $this->h1 = Util::ucFirst(Lang::game('zones'));


        /*************/
        /* Menu Path */
        /*************/

        foreach ($this->category as $c)
            $this->breadcrumb[] = $c;


        /**************/
        /* Page Title */
        /**************/

        if (isset($this->category[1]))
            array_unshift($this->title, Lang::game('expansions', $this->category[1]));

        if (isset($this->category[0]))
            array_unshift($this->title, Lang::zone('cat', $this->category[0]));


        /****************/
        /* Main Content */
        /****************/

        $this->redButtons[BUTTON_WOWHEAD] = true;

        $conditions  = [];                                  // do not limit
        $visibleCols = [];
        $hiddenCols  = [];

        if (!User::isInGroup(U_GROUP_EMPLOYEE))             // sub-areas and unused zones
            $conditions[] = [['cuFlags', CUSTOM_EXCLUDE_FOR_LISTVIEW, '&'], 0];

        if ($this->category)
        {
            $conditions[] = ['z.category', $this->category[0]];
            $hiddenCols[] = 'category';

            if (isset($this->category[1]) && in_array($this->category[0], [2, 3]))
                $conditions[] = ['z.expansion', $this->category[1]];

            switch ($this->category[0])
            {
                case 6:
                case 2:
                case 3:
                    array_push($visibleCols, 'level', 'players');
                case 9:
                    $hiddenCols[] = 'territory';
                    break;
            }
        }

        $zones = new ZoneList($conditions);

        if (!$zones->hasSetFields('type'))
            $hiddenCols[] = 'instancetype';

        $lvData = $zones->getListviewData();
        foreach ($zones->iterate() as $id => $zoneEntry)
        {
            if (!$zoneEntry['parentArea'])
                continue;

            $lvData[$id]['parent']   = 1;
            $lvData[$id]['subzones'] = [$zoneEntry['parentArea']];
        }

        if ($parentIds = array_filter(array_unique($zones->getAllFields('parentArea'))))
            $this->extendGlobalData((new ZoneList([['id', $parentIds]]))->getJSGlobals());

        $this->lvTabs = new Tabs(['parent' => "\$\$WH.ge('tabs-generic')"]);

        $this->lvTabs->addListviewTab(new Listview(array(
            'data'          => $lvData,
            'nItemsPerPage' => 50,                          // lvTemplate has -1 (all); WH doesn't show subzones, so it works for them.
            'visibleCols'   => $visibleCols ?: null,
            'hiddenCols'    => $hiddenCols  ?: null
        ), ZoneList::$brickFile));


        /**************/
        /* Flight Map */
        /**************/

        [$mapFile, $spawnMap] = match ($this->category[0] ?? null)
        {
             0      => [-3,   0],
             1      => [-6,   1],
             8      => [-2, 530],
            10      => [-5, 571],
            default => [ 0,  -1]
        };

        if ($mapFile)
        {
            $somData = ['flightmaster' => []];
            $nodes   = DB::Aowow()->selectAssoc('SELECT `id` AS ARRAY_KEY, tn.* FROM ::taxinodes tn WHERE `mapId` = %i AND `type` <> 0 AND `typeId` <> 0', $spawnMap);
            $paths   = DB::Aowow()->selectAssoc(
               'SELECT IF(tn1.`reactA` = tn1.`reactH` AND tn2.`reactA` = tn2.`reactH`, 1, 0) AS "neutral",
                       tp.`startNodeId` AS "startId", tn1.`mapX` AS "startPosX", tn1.`mapY` AS "startPosY",
                       tp.`endNodeId`   AS "endId",   tn2.`mapX` AS "endPosX",   tn2.`mapY` AS "endPosY"
                FROM   ::taxipath tp, ::taxinodes tn1, ::taxinodes tn2
                WHERE  tn1.`id` = tp.`endNodeId` AND tn2.`id` = tp.`startNodeId` AND
                       tn1.`type` <> 0 AND tn2.`type` <> 0 AND
                       (tp.`startNodeId` IN %in OR tp.`EndNodeId` IN %in)',
                array_keys($nodes), array_keys($nodes)
            );

            foreach ($nodes as $i => $n)
            {
                $neutral = $n['reactH'] == $n['reactA'];

                $data = array(
                    'coords'        => [[$n['mapX'], $n['mapY']]],
                    'level'         => 0,                   // floor
                    'name'          => Util::localizedString($n, 'name'),
                    'type'          => $n['type'],
                    'id'            => $n['typeId'],
                    'reacthorde'    => $n['reactH'],
                    'reactalliance' => $n['reactA'],
                    'paths'         => []
                );

                foreach ($paths as $j => $p)
                {
                    if ($i != $p['startId'] && $i != $p['endId'])
                        continue;

                    if ($i == $p['startId'] && (!$neutral || $p['neutral']))
                    {
                        $data['paths'][] = [$p['startPosX'], $p['startPosY']];
                        unset($paths[$j]);
                    }
                    else if ($i == $p['endId'] && (!$neutral || $p['neutral']))
                    {
                        $data['paths'][] = [$p['endPosX'], $p['endPosY']];
                        unset($paths[$j]);
                    }
                }

                if (empty($data['paths']))
                    unset($data['paths']);

                $somData['flightmaster'][] = $data;
            }

            $this->map = array(
                array(                                      // Mapper
                    'parent'   => 'mapper-generic',
                    'zone'     => $mapFile,
                    'zoom'     => 1,
                    'overlay'  => true,
                    'zoomable' => false
                ),
                null,                                       // mapperData
                $somData,                                   // ShowOnMap
                null                                        // foundIn
            );
        }

        parent::generate();
    }

    protected function generateMetadata(bool $useArticle = true) : void
    {
        $keywords = array_reverse(array_slice($this->title, 0, -1));

        $this->metaTags[] = ['property' => 'og:title', 'content' => implode(' ', $keywords ?: [$this->h1])];
        $this->metaTags[] = ['property' => 'og:type',  'content' => 'website'];

        $keywords[] = $this->h1;

        array_unshift($this->metaTags, ['name' => 'keywords', 'content' => [...$keywords, ...Lang::meta('tags', 'generic')]]);

        $this->buildBasicMetadata(Lang::meta('description', 'genList', [implode(' ', $keywords)]));

        $this->buildLdJson();
    }
}

?>
