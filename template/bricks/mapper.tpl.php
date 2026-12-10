<?php
    namespace Aowow\Template;

    use \Aowow\Lang;

    /** @var PageTemplate $this */

if ([$mapper, $mapperData, $som, $foundIn] = $this->map):
    if ($foundIn):
        echo '            <div>'.$foundIn[0].' <span id="mapper-zone-generic">';
        echo Lang::concat($mapperData, callback: function ($areaData, $areaId) use ($foundIn) {
            $qty = '';
            if ($_ = array_sum(array_column($areaData, 'count')))
                $qty = '&nbsp;('.$_.')';

            return '<a href="javascript:;" onclick="myMapper.update({zone: '.$areaId.'}); g_setSelectedLink(this, \'mapper\'); return false" onmousedown="return false">'.$foundIn[$areaId].'</a>'.$qty;
        });
        echo '.</span></div>'.PHP_EOL;
    else:
        echo '            <div id="mapper-zone-generic"></div>'.PHP_EOL;
    endif;

    if (isset($mapper['zone']) && $mapper['zone'] < 0):
?>

            <div id="mapper" style="width: 778px; margin: 0 auto">

<?php
        if ($som):
?>

                <div id="som-generic"></div>

<?php
        endif;
?>

                <div id="mapper-generic"></div>
                <div class="pad clear"></div>
            </div>

<?php
    elseif ($mapper):
        if ($som):
?>

            <div class="pad"></div>
            <div id="som-generic"></div>

<?php
        endif;
?>

            <div id="mapper-generic"></div>
            <div style="clear: left"></div>

<?php
    else:
?>

            <?=Lang::zone('noMap');?>
            <div class="pad"></div>

<?php
    endif;
?>

            <script type="text/javascript">//<![CDATA[

<?php if (isset($mapper['zone']) && $this->gPageInfo): ?>
                $.extend(g_pageInfo, {id: <?=$mapper['zone'];?>});

<?php elseif (isset($mapper['zone'])): ?>
                var g_pageInfo = {id: <?=$mapper['zone'];?>};

<?php elseif ($mapperData): ?>
                var g_mapperData = <?=$this->json($mapperData);?>;

<?php endif; ?>

                var myMapper = new Mapper(<?=$this->json($mapper);?>);

<?php if ($som): ?>
                new ShowOnMap(<?=$this->json($som);?>);

<?php endif;
      if ($foundIn): ?>
                $WH.gE($WH.ge('mapper-zone-generic'), 'a')[0].onclick();

<?php endif;
      if ($this->user::isInGroup(U_GROUP_MODERATOR)): ?>

                function spawnposfix(type, typeguid, area, floor, withRange)
                {
                    let range = withRange ? prompt('Range units (max. 1000)', 100) : undefined;

                    // hit cancel on prompt()
                    if (range === null || range === "")
                        return;

                    let data = { type: type, guid: typeguid, area : area, floor: floor};

                    if (range !== undefined && (range = parseInt(range)) && range > 0)
                        data.range = Math.min(range, 1000);

                    $.ajax({
                        type: 'GET',
                        url: '?admin=spawn-override',
                        data: data,
                        dataType: 'json',
                        success: function (rsp)
                        {
                            if (rsp)
                                return $WH.error('move failed. ' + ({
                                    1: 'Failed to calculate zone coordinates.',
                                    2: 'No world position found.',
                                    3: 'Tried to move unsupported type.',
                                    4: 'Failed to write to db.'
                                }[rsp] || 'Unknown error.'));

                            if (location.search.match("&refresh"))
                                location.reload();
                            else
                                location.search += "&refresh";
                        },
                    });
                }

<?php endif; ?>

            //]]></script>

<?php endif; ?>
