<?php

namespace App\Services\Tenancy\DatabaseTransfer;

use Illuminate\Support\Facades\DB;

/** The metadata needed by transfers, fetched once per catalog rather than per table. */
final class MySqlTransferMetadata
{
    public array $columns = [];

    public array $foreignKeys = [];

    public array $indexes = [];

    public function __construct()
    {
        $connection = DB::connection();
        $database = $connection->getDatabaseName();
        foreach ($connection->selectFromWriteConnection(
            'select table_name as table_name, column_name as name, column_type as type, is_nullable as nullable
             from information_schema.columns where table_schema = ? order by table_name, ordinal_position',
            [$database],
        ) as $column) {
            $this->columns[$column->table_name][] = ['name' => $column->name, 'type' => $column->type, 'nullable' => $column->nullable === 'YES'];
        }

        $keys = [];
        foreach ($connection->selectFromWriteConnection(
            'select table_name as table_name, constraint_name as name, column_name as column_name,
                    referenced_table_name as foreign_table, referenced_column_name as foreign_column
             from information_schema.key_column_usage
             where table_schema = ? and referenced_table_name is not null
             order by table_name, constraint_name, ordinal_position',
            [$database],
        ) as $key) {
            $entry = &$keys[$key->table_name][$key->name];
            $entry['columns'][] = $key->column_name;
            $entry['foreign_table'] = $key->foreign_table;
            $entry['foreign_columns'][] = $key->foreign_column;
            unset($entry);
        }
        foreach ($keys as $table => $tableKeys) {
            $this->foreignKeys[$table] = array_values($tableKeys);
        }

        $indexes = [];
        foreach ($connection->selectFromWriteConnection(
            'select table_name as table_name, index_name as name, column_name as column_name, non_unique as non_unique
             from information_schema.statistics where table_schema = ?
             order by table_name, index_name, seq_in_index',
            [$database],
        ) as $index) {
            $entry = &$indexes[$index->table_name][$index->name];
            $entry['columns'][] = $index->column_name;
            $entry['unique'] = ! (bool) $index->non_unique;
            $entry['primary'] = strtolower($index->name) === 'primary';
            unset($entry);
        }
        foreach ($indexes as $table => $tableIndexes) {
            $this->indexes[$table] = array_values($tableIndexes);
        }
    }
}
