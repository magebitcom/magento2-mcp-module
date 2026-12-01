<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Ui\Component\Listing;

use Magento\Framework\View\Element\UiComponent\DataProvider\SearchResult;

/**
 * Data source of the connections grid: every `magebit_mcp_token` column except the token hash, which the grid
 * never shows and which should not travel to the browser in its JSON.
 */
class TokenGridCollection extends SearchResult
{
    private const HIDDEN_COLUMNS = ['token_hash'];

    /**
     * @param array<int, string> $tableColumns
     * @return array<int, string>
     */
    public static function visibleColumns(array $tableColumns): array
    {
        return array_values(array_diff($tableColumns, self::HIDDEN_COLUMNS));
    }

    /**
     * @return $this
     */
    protected function _initSelect()
    {
        $columns = array_keys($this->getConnection()->describeTable($this->getMainTable()));
        $this->getSelect()->from(['main_table' => $this->getMainTable()], self::visibleColumns($columns));
        return $this;
    }
}
