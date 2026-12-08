<?php

namespace Pterodactyl\BlueprintFramework\Libraries\ExtensionLibrary;

/** Test stub: in-memory stand-in for Blueprint's database, shared by the admin and client libraries. */
trait FakeStore
{
    public function dbGet(string $table, string $record, mixed $default = null): mixed
    {
        return FakeDb::$data["$table::$record"] ?? $default;
    }

    public function dbSet(string $table, string $record, mixed $value): void
    {
        FakeDb::$data["$table::$record"] = $value;
        FakeDb::$writes[] = $value;
    }

    public function dbForget(string $table, string $record): bool
    {
        $existed = array_key_exists("$table::$record", FakeDb::$data);
        unset(FakeDb::$data["$table::$record"]);

        return $existed;
    }

    /** Like Blueprint's: with no records, every record of the table (keys starting with "$table::"). */
    public function dbGetMany(string $table, array $records = [], mixed $default = null): array
    {
        $out = [];
        foreach (FakeDb::$data as $key => $value) {
            if (str_starts_with($key, "$table::")) {
                $out[substr($key, strlen($table) + 2)] = $value;
            }
        }
        if ($records === []) {
            return $out;
        }

        return array_combine($records, array_map(fn ($r) => $out[$r] ?? $default, $records));
    }

    /** Like Blueprint's: deletes keys starting with "$table::". */
    public function dbForgetAll(string $table): bool
    {
        $found = false;
        foreach (array_keys(FakeDb::$data) as $key) {
            if (str_starts_with($key, "$table::")) {
                unset(FakeDb::$data[$key]);
                $found = true;
            }
        }

        return $found;
    }
}
