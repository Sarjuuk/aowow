<?php

namespace Aowow;

if (!defined('AOWOW_REVISION'))
    die('illegal access');


class AreatriggerContainer extends DBTypeContainer
{
    public static int $dbType = Type::AREATRIGGER;

    /**
     * iterate over fetched sets
     *
     * @return \Generator<int, AreatriggerEntry> id => areatrigger template
     */
    public function iterate() : \Generator
    {
        yield from parent::iterate();
    }

    /**
     * @return ?AreatriggerEntry
     */
    public function getEntry(?int $key = null) : ?AreatriggerEntry
    {
        return parent::getEntry($key);
    }

    /** returns data portion of a listview js object */
    public function getListviewData(int $addInfoMask = 0x0) : array
    {
        $data = [];
        $location = WorldPosition::createZoneSpawns(set: $this);

        foreach ($this->iterate() as $id => $entry)
            $data[$id] = $entry->getListviewRow($addInfoMask, $location[$id] ?? null);

        return $data;
    }
}

?>
