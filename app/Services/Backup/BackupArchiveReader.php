<?php

namespace App\Services\Backup;

use App\Exceptions\BackupValidationException;
use App\Support\Backup\TableRegistry;
use Generator;
use JsonException;
use ZipArchive;

/**
 * Opens a backup archive and hands its tables over (issue #1375).
 *
 * The reader is the first gate of a restore: a file that is not a zip, a
 * document that is not JSON, or a table that is not part of the registry is
 * refused here — before a single row is touched.
 *
 * ## Why the archive is not decoded up front (issue #1418)
 *
 * `read()` used to decode every table into one nested PHP array. On a
 * 200,000-row table that alone peaked at ~658 MB, so the restore failed long
 * before the database did. `inspect()` now reads only entry names (and the
 * manifest), while `rows()` streams one table through
 * {@see JsonArrayRowStream}. Memory is one chunk plus one row.
 */
class BackupArchiveReader
{
    public function __construct(private readonly TableRegistry $registry) {}

    /**
     * Inspect the archive without decoding a single table.
     *
     * An archive with more than one table (or a manifest) is a FULL backup;
     * an archive with exactly one table is a per-table backup. A manifest
     * must list every archived table with a non-negative integer row count;
     * the counts themselves are verified while the restore validator streams
     * the rows (issue #2332).
     *
     * @return array{tables: list<string>, full: bool, rowCounts: array<string, int>}
     *
     * @throws BackupValidationException
     */
    public function inspect(string $path): array
    {
        $zip = $this->open($path);

        try {
            $tables = [];
            $hasManifest = false;
            /** @var list<string> $manifestTables */
            $manifestTables = [];
            /** @var array<string, int> $rowCounts */
            $rowCounts = [];

            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = (string) $zip->getNameIndex($index);

                if ($name === 'manifest.json') {
                    $hasManifest = true;
                    $contents = $zip->getFromIndex($index);
                    $manifest = $this->parseManifest($contents === false ? '' : $contents, $name);
                    $manifestTables = $manifest['tables'];
                    $rowCounts = $manifest['rowCounts'];

                    continue;
                }

                // Table documents live at the archive root. Nested entries
                // are not tables — older archives may carry extra payload
                // files under a subdirectory — so they are ignored and
                // never extracted.
                if (str_contains($name, '/')) {
                    continue;
                }

                if (! str_ends_with($name, '.json')) {
                    continue;
                }

                $table = substr($name, 0, -5);

                if (! $this->registry->isRegistered($table)) {
                    throw new BackupValidationException("جدول «{$table}» در رجیستری بک‌آپ نیست.");
                }

                $tables[] = $table;
            }

            if ($tables === []) {
                throw new BackupValidationException('فایل بک‌آپ هیچ جدولی ندارد.');
            }

            if ($hasManifest) {
                $missingFromArchive = array_values(array_diff($manifestTables, $tables));

                if ($missingFromArchive !== []) {
                    throw new BackupValidationException(
                        'جدول «'.implode('»، «', $missingFromArchive).'» در مانیفست هست ولی در فایل بک‌آپ نیست.'
                    );
                }

                $missingFromManifest = array_values(array_diff($tables, $manifestTables));

                if ($missingFromManifest !== []) {
                    throw new BackupValidationException(
                        'جدول «'.implode('»، «', $missingFromManifest).'» در فایل بک‌آپ هست ولی در مانیفست نیست.'
                    );
                }
            }

            return [
                'tables' => $tables,
                'full' => $hasManifest || count($tables) > 1,
                'rowCounts' => $rowCounts,
            ];
        } finally {
            $zip->close();
        }
    }

    /**
     * Stream the rows of one table.
     *
     * @return Generator<int, array<string, mixed>>
     *
     * @throws BackupValidationException
     */
    public function rows(string $path, string $table): Generator
    {
        if (! $this->registry->isRegistered($table)) {
            throw new BackupValidationException("جدول «{$table}» در رجیستری بک‌آپ نیست.");
        }

        $zip = $this->open($path);

        try {
            $index = $zip->locateName($table.'.json');

            if ($index === false) {
                throw new BackupValidationException("جدول «{$table}» در فایل بک‌آپ نیست.");
            }

            $stream = $zip->getStreamIndex($index);

            if ($stream === false) {
                throw new BackupValidationException("محتوای «{$table}.json» در فایل بک‌آپ خوانده نشد.");
            }

            try {
                yield from (new JsonArrayRowStream($stream, $table.'.json'))->rows();
            } finally {
                fclose($stream);
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * @throws BackupValidationException
     */
    private function open(string $path): ZipArchive
    {
        if (! is_file($path)) {
            throw new BackupValidationException('فایل بک‌آپ پیدا نشد.');
        }

        $zip = $this->newZipArchive();

        if ($zip->open($path) !== true) {
            throw new BackupValidationException('فایل انتخاب‌شده یک فایل zip معتبر نیست.');
        }

        return $zip;
    }

    protected function newZipArchive(): ZipArchive
    {
        return new ZipArchive;
    }

    /**
     * Parse and validate the manifest document's table list and optional
     * per-table row counts.
     *
     * Older manifests may list table names only (or omit `rows` from an
     * entry) with no row-count metadata: those tables are accepted and the
     * count is simply not verified on restore. A `rows` value that IS present
     * must be a non-negative integer.
     *
     * @return array{tables: list<string>, rowCounts: array<string, int>}
     *
     * @throws BackupValidationException
     */
    private function parseManifest(string $contents, string $entry): array
    {
        try {
            $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new BackupValidationException("محتوای «{$entry}» در فایل بک‌آپ JSON معتبر نیست.");
        }

        if (! is_array($decoded) || ! isset($decoded['tables']) || ! is_array($decoded['tables'])) {
            throw new BackupValidationException("ساختار «{$entry}» در فایل بک‌آپ نامعتبر است.");
        }

        $tables = [];
        $seen = [];
        $rowCounts = [];

        foreach ($decoded['tables'] as $manifestTable) {
            if (is_string($manifestTable)) {
                $table = $manifestTable;
            } elseif (is_array($manifestTable)
                && isset($manifestTable['table'])
                && is_string($manifestTable['table'])) {
                $table = $manifestTable['table'];

                if (array_key_exists('rows', $manifestTable)) {
                    if (! is_int($manifestTable['rows']) || $manifestTable['rows'] < 0) {
                        throw new BackupValidationException("ساختار «{$entry}» در فایل بک‌آپ نامعتبر است.");
                    }

                    $rowCounts[$table] = $manifestTable['rows'];
                }
            } else {
                throw new BackupValidationException("ساختار «{$entry}» در فایل بک‌آپ نامعتبر است.");
            }

            if (! $this->registry->isRegistered($table)) {
                throw new BackupValidationException("جدول «{$table}» در مانیفست بک‌آپ در رجیستری نیست.");
            }

            if (isset($seen[$table])) {
                throw new BackupValidationException("جدول «{$table}» در مانیفست بک‌آپ بیش از یک بار آمده است.");
            }

            $seen[$table] = true;
            $tables[] = $table;
        }

        return ['tables' => $tables, 'rowCounts' => $rowCounts];
    }
}
