<?php

namespace {
    class D3R_Db_Select
    {
    }
}

namespace D3R\Indexable\Indexer {
    abstract class AbstractIndexer
    {
    }

    class Multi
    {
        /**
         * @param AbstractIndexer $indexer
         * @param \D3R_Db_Select|null $select Global legacy select, not a namespaced class.
         * @param int $numPerPage
         * @param int $maxDocuments
         * @return void
         */
        public function addIndexer(AbstractIndexer $indexer, $select = null, $numPerPage = 250, $maxDocuments = 1000)
        {
        }
    }
}
