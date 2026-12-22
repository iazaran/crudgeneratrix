<?php

namespace iazaran\crudgeneratrix;

use InvalidArgumentException;
use mysqli_result;

class GeneratrixCRUD
{
    public static GeneratrixDB $generatrixDB;
    public static string $responseType;

    /**
     * What search() accepts between conditions, and between a column and its value
     */
    private const CONDITION_OPERATORS = ['AND', 'OR', 'XOR', '&&', '||'];
    private const COMPARISON_OPERATORS = [
        '=', '<=>', '!=', '<>', '<', '<=', '>', '>=', '&',
        'LIKE', 'NOT LIKE', 'LIKE BINARY', 'NOT LIKE BINARY', 'SOUNDS LIKE',
        'REGEXP', 'NOT REGEXP', 'RLIKE', 'NOT RLIKE',
    ];

    /**
     * Assign inputs to the CRUD generator
     *
     * @param GeneratrixDB $generatrixDB
     * @param string $responseType
     */
    public function __construct(
        GeneratrixDB $generatrixDB,
        string       $responseType = 'JSON',
    )
    {
        self::$generatrixDB = $generatrixDB;
        self::$responseType = $responseType;
    }

    /**
     * Quote a value for use in a query
     *
     * Escaped rather than bound: prepared statements return native types, which
     * would change every number in the responses from "1" to 1.
     *
     * @param mixed $value
     * @return string
     */
    private static function value(mixed $value): string
    {
        return "'" . self::$generatrixDB->dbConnection->real_escape_string((string)$value) . "'";
    }

    /**
     * Quote a table or column name, with or without its schema or table
     *
     * @param mixed $name
     * @return string
     */
    private static function name(mixed $name): string
    {
        $parts = array_map(
            fn(string $part): string => '`' . str_replace('`', '``', trim($part, " `")) . '`',
            explode('.', (string)$name)
        );

        return implode('.', $parts);
    }

    /**
     * Quote the columns to select from a table
     *
     * @param string $tableName Quoted table name
     * @param array $columns
     * @return string
     */
    private static function columns(string $tableName, array $columns): string
    {
        if (reset($columns) == '*') {
            return "$tableName.*";
        }

        return implode(', ', array_map(
            fn($column): string => "$tableName." . ($column === '*' ? '*' : self::name($column)),
            $columns
        ));
    }

    /**
     * Make sure an operator is a known one
     *
     * @param mixed $operator
     * @param array $allowed
     * @return string
     */
    private static function operator(mixed $operator, array $allowed): string
    {
        $normalized = strtoupper(preg_replace('/\s+/', ' ', trim((string)$operator)));
        if (!in_array($normalized, $allowed, true)) {
            throw new InvalidArgumentException("Unsupported operator '$operator'. Use one of: " . implode(', ', $allowed));
        }

        return $normalized;
    }

    /**
     * Return information of given table(s)
     *
     * @param array $table
     * @return array|string|bool
     */
    public static function information(array $table): array|string|bool
    {
        $tableName = array_key_first($table);
        $sql = "SELECT COLUMN_NAME, DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_NAME = " . self::value($tableName);

        $columnNames = [];
        if ($table[$tableName][0] != '*') {
            foreach ($table[$tableName] as $column) {
                $columnNames[] = 'COLUMN_NAME = ' . self::value($column);
            }
        }

        if (count($columnNames) > 0) {
            $sql .= " AND (" . implode(' OR ', $columnNames) . ")";
        }

        $result = self::$generatrixDB->dbConnection->query($sql);

        $response = [];
        if ($result->num_rows > 0) {
            while ($row = $result->fetch_assoc()) {
                $response[] = $row;
            }
        }

        return match (self::$responseType) {
            'JSON' => json_encode($response),
            default => $response,
        };
    }

    /**
     * Handle CREATE request
     *
     * @param array $table
     * @param array $callback
     * @return bool|mysqli_result|string
     */
    public static function create(array $table, array $callback = []): mysqli_result|bool|string
    {
        $tableName = array_key_first($table);
        $sql = 'INSERT INTO ' . self::name($tableName);

        $columnNames = [];
        $rowCounter = 0;
        foreach ($table[$tableName] as $key => $value) {
            $columnNames[] = self::name($key);
            $rowCounter = count($value);
        }

        $sql .= " (" . implode(', ', $columnNames) . ") VALUES";

        for ($i = 0; $i < $rowCounter; $i++) {
            $sql .= " (";
            $columnValues = [];
            foreach ($table[$tableName] as $value) {
                $columnValues[] = self::value($value[$i]);
            }
            $sql .= implode(', ', $columnValues) . ")";
            if ($i < $rowCounter - 1) {
                $sql .= ", ";
            }
        }

        $result = self::$generatrixDB->dbConnection->query($sql);

        if (count($callback) == 2 && is_callable($callback)) {
            $result = call_user_func_array($callback, (array)$result);
        }

        return match (self::$responseType) {
            'JSON' => json_encode($result),
            default => $result,
        };
    }

    /**
     * Handle READ request
     *
     * @param array $table
     * @param int $id
     * @param array $relationships
     * @param string $relationshipDirection
     * @param array $callback
     * @return array|false|string
     */
    public static function read(array $table, int $id, array $relationships = [], string $relationshipDirection = 'LEFT', array $callback = []): bool|array|string
    {
        $tableName = array_key_first($table);

        $quotedTable = self::name($tableName);
        $sql = 'SELECT ' . self::columns($quotedTable, $table[$tableName]);

        $relatedSql = [];
        if (count($relationships) > 0) {
            foreach ($relationships as $key => $value) {
                $relatedSql[$key] = ' JOIN ' . self::name($key);
                $columnNames = self::columns(self::name($key), $value);
            }

            $sql .= ", $columnNames";
        }

        $sql .= " FROM $quotedTable";

        if (count($relatedSql) > 0) {
            foreach ($relatedSql as $key => $value) {
                $quotedKey = self::name($key);
                if ($relationshipDirection == 'LEFT') {
                    $relationship = self::$generatrixDB->dbRelationships[$key];
                    $sql .= $value . " ON $quotedTable." . self::name($relationship['REFERENCED_COLUMN_NAME']) . " = $quotedKey." . self::name($relationship['COLUMN_NAME']);
                } else {
                    $relationship = self::$generatrixDB->dbRelationships[$tableName];
                    $sql .= $value . " ON $quotedTable." . self::name($relationship['COLUMN_NAME']) . " = $quotedKey." . self::name($relationship['REFERENCED_COLUMN_NAME']);
                }
            }
        }

        $sql .= " WHERE $quotedTable.id = $id";

        $result = self::$generatrixDB->dbConnection->query($sql);

        $response = [];
        if ($result->num_rows > 0) {
            while ($row = $result->fetch_assoc()) {
                $response[] = $row;
            }
        }

        if (count($callback) == 2 && is_callable($callback)) {
            $response = call_user_func_array($callback, $response);
        }

        return match (self::$responseType) {
            'JSON' => json_encode($response),
            default => $response,
        };
    }

    /**
     * Handle UPDATE request
     *
     * @param array $table
     * @param int $id
     * @param array $callback
     * @return bool|mysqli_result|string
     */
    public static function update(array $table, int $id, array $callback = []): mysqli_result|bool|string
    {
        $tableName = array_key_first($table);
        $sql = 'UPDATE ' . self::name($tableName);

        $columns = [];
        foreach ($table[$tableName] as $key => $value) {
            $columns[] = self::name($key) . ' = ' . self::value($value);
        }

        $sql .= " SET " . implode(', ', $columns) . " WHERE id = $id";

        $result = self::$generatrixDB->dbConnection->query($sql);

        if (count($callback) == 2 && is_callable($callback)) {
            $result = call_user_func_array($callback, (array)$result);
        }

        return match (self::$responseType) {
            'JSON' => json_encode($result),
            default => $result,
        };
    }

    /**
     * Handle DELETE request
     *
     * @param array $table
     * @param int $id
     * @param array $callback
     * @return bool|mysqli_result|string
     */
    public static function delete(array $table, int $id, array $callback = []): mysqli_result|bool|string
    {
        $sql = 'DELETE FROM ' . self::name($table[0]) . " WHERE id = $id";

        $result = self::$generatrixDB->dbConnection->query($sql);

        if (count($callback) == 2 && is_callable($callback)) {
            $result = call_user_func_array($callback, (array)$result);
        }

        return match (self::$responseType) {
            'JSON' => json_encode($result),
            default => $result,
        };
    }

    /**
     * Handle SEARCH request
     *
     * @param array $search
     * @param array $table
     * @param array $relationships
     * @param string $relationshipDirection
     * @param int $offset
     * @param int $limit
     * @param array $callback
     * @return array|false|string
     */
    public static function search(array $search, array $table, array $relationships = [], string $relationshipDirection = 'LEFT', int $offset = 0, int $limit = 1000, array $callback = []): bool|array|string
    {
        $tableName = array_key_first($table);

        $quotedTable = self::name($tableName);
        $sql = 'SELECT ' . self::columns($quotedTable, $table[$tableName]);

        $relatedSql = [];
        if (count($relationships) > 0) {
            foreach ($relationships as $key => $value) {
                $relatedSql[$key] = ' JOIN ' . self::name($key);
                $columnNames = self::columns(self::name($key), $value);
            }

            $sql .= ", $columnNames";
        }

        $sql .= " FROM $quotedTable";

        if (count($relatedSql) > 0) {
            foreach ($relatedSql as $key => $value) {
                $quotedKey = self::name($key);
                if ($relationshipDirection == 'LEFT') {
                    $relationship = self::$generatrixDB->dbRelationships[$key];
                    $sql .= $value . " ON $quotedTable." . self::name($relationship['REFERENCED_COLUMN_NAME']) . " = $quotedKey." . self::name($relationship['COLUMN_NAME']);
                } else {
                    $relationship = self::$generatrixDB->dbRelationships[$tableName];
                    $sql .= $value . " ON $quotedTable." . self::name($relationship['COLUMN_NAME']) . " = $quotedKey." . self::name($relationship['REFERENCED_COLUMN_NAME']);
                }
            }
        }

        $sql .= ' WHERE ';
        $searchesArray = [];
        foreach ($search as $key => $value) {
            $searchArray = [];
            // Not used, and so not checked, when there is nothing to join
            $conditionsOperator = count($value) > 1 ? self::operator($key, self::CONDITION_OPERATORS) : '';
            foreach ($value as $k => $v) {
                $column = "$quotedTable." . self::name(array_key_first($v));
                $searchValue = $v[array_key_first($v)];
                $searchArray[] = "$column " . self::operator($k, self::COMPARISON_OPERATORS) . ' ' . self::value($k == 'LIKE' ? "%$searchValue%" : $searchValue);
            }
            $searchesArray[] = '(' . implode(" $conditionsOperator ", $searchArray) . ')';
        }
        $sql .= implode(' AND ', $searchesArray) . " LIMIT $offset, $limit";

        $result = self::$generatrixDB->dbConnection->query($sql);

        $response = [];
        if ($result->num_rows > 0) {
            while ($row = $result->fetch_assoc()) {
                $response[] = $row;
            }
        }

        if (count($callback) == 2 && is_callable($callback)) {
            $response = call_user_func_array($callback, $response);
        }

        return match (self::$responseType) {
            'JSON' => json_encode($response),
            default => $response,
        };
    }

    /**
     * To use as a single method for all type of features
     *
     * @param string $type
     * @param array $table
     * @param int|null $id
     * @param array $relationships
     * @param string $relationshipDirection
     * @param array $search
     * @param int $offset
     * @param int $limit
     * @param array $callback
     * @return array|bool|mysqli_result|string
     */
    public static function api(string $type, array $table, ?int $id = null, array $relationships = [], string $relationshipDirection = 'LEFT', array $search = [], int $offset = 0, int $limit = 1000, array $callback = []): mysqli_result|bool|array|string
    {
        return match ($type) {
            'information' => self::information($table),
            'create' => self::create($table, $callback),
            'read' => self::read($table, $id, $relationships, $relationshipDirection, $callback),
            'update' => self::update($table, $id, $callback),
            'delete' => self::delete($table, $id, $callback),
            'search' => self::search($search, $table, $relationships, $relationshipDirection, $offset, $limit, $callback),
        };
    }
}
