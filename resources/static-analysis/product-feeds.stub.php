<?php

namespace D3R\ProductFeeds;

// Analysis-only: native feed sources return arrays as well as countable collections.
interface SyncableInterface
{
    /** @return mixed[]|\Countable */
    public function getSyncableItems();
}
