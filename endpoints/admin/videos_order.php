<?php

namespace Aowow;

if (!defined('AOWOW_REVISION'))
    die('illegal access');


class AdminVideosActionOrderResponse extends TextResponse
{
    protected int   $requiredUserGroup = U_GROUP_ADMIN | U_GROUP_BUREAU | U_GROUP_VIDEO;

    protected array $expectedGET       = array(
        'id'   => ['filter' => FILTER_CALLBACK,     'options' => [self::class, 'checkIdListUnsigned'] ],
        'move' => ['filter' => FILTER_VALIDATE_INT, 'options' => ['min_range' => -1, 'max_range' => 1]] // -1 = up, 1 = down
    );

    protected function generate() : void
    {
        if (!$this->assertGET('id', 'move') || $this->_get['move'] === 0)
        {
            Log::info('Id or move empty');
            return;
        }

        $id = $this->_get['id'][0];

        $videos = DB::Aowow()->selectCol('SELECT a.`id` AS ARRAY_KEY, a.`pos` FROM ::videos a, ::videos b WHERE a.`type` = b.`type` AND a.`typeId` = b.`typeId` AND (a.`status` & %i) = 0 AND b.`id` = %i ORDER BY a.`pos` ASC', CC_FLAG_DELETED, $id);
        if (!$videos || count($videos) == 1)
        {
            Log::info('Not enough videos to sort');
            return;
        }

        $dir    = $this->_get['move'];
        $curPos = $videos[$id];

        if ($dir == -1 && $curPos == 0)
        {
            Log::info('Video #'.$id.' already in top position');
            return;
        }

        if ($dir == 1 && $curPos + 1 == count($videos))
        {
            Log::info('Video #'.$id.' already in bottom position');
            return;
        }

        $oldKey = array_search($curPos + $dir, $videos);
        $videos[$oldKey] -= $dir;
        $videos[$id]     += $dir;

        foreach ($videos as $id => $pos)
            DB::Aowow()->qry('UPDATE ::videos SET `pos` = %i WHERE `id` = %i', $pos, $id);
    }
}
