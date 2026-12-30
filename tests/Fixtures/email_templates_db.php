<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

/** Run the editor and Language queries against the same in-memory tables. */
final class DB
{
    public static SQLite3 $connection;
    public static array $events = [];

    /** Bind the string and string-list placeholders used by these queries. */
    private static function bind(string $sql, array $params): string
    {
        return preg_replace_callback('/%ls|%s/', static function ($match) use (&$params): string {
            $value = array_shift($params);
            $quoted = array_map(static fn ($v) => "'" . SQLite3::escapeString($v) . "'", (array) $value);
            return $match[0] === '%ls' ? '(' . implode(',', $quoted) . ')' : $quoted[0];
        }, $sql);
    }

    /** Run the editor's SELECT statements. */
    public static function query(string $sql, mixed ...$params): array
    {
        $result = self::$connection->query(self::bind($sql, $params));
        $rows = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $rows[] = $row;
        }
        return $rows;
    }

    /** Return a setting or the language count. */
    public static function queryFirstField(string $sql, mixed ...$params): mixed
    {
        $row = self::query($sql, ...$params)[0] ?? null;
        return $row === null ? null : reset($row);
    }

    /** Store one customization, replacing the previous one. */
    public static function insertUpdate(string $table, array $row): void
    {
        self::$connection->exec(self::bind(
            'REPLACE INTO ' . $table . ' (' . implode(',', array_keys($row)) . ') VALUES %ls',
            [array_map('strval', array_values($row))]
        ));
    }

    /** Return the number of rows removed by the actual reset predicate. */
    public static function delete(string $table, string $where, mixed ...$params): int
    {
        self::$connection->exec(self::bind('DELETE FROM ' . $table . ' WHERE ' . $where, $params));
        return self::$connection->changes();
    }
}

/** Isolate the fixture from any installed tables. */
function prefixTable(string $name): string
{
    return 'editor_' . $name;
}

/** Only the decoded request and JSON response are relevant here. */
function prepareExchangedData(array $payload, string $direction): array|string
{
    return $direction === 'decode' ? $payload : json_encode($payload, JSON_THROW_ON_ERROR);
}

/** Capture the audit label without writing a log. */
function logEvents(array $settings, string $type, string $event): void
{
    DB::$events[] = $event;
}
