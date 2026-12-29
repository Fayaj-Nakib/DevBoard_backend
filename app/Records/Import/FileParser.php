<?php

namespace App\Records\Import;

/**
 * Reads an uploaded CSV or JSON file in memory. The file is never written to disk or stored.
 *
 * CSV: UTF-8 (a BOM is stripped), comma, semicolon or tab detected from the header line, Excel's
 * "sep=;" first line honoured, quoted fields with line breaks per RFC 4180.
 * JSON: an array of objects, or DevBoard's own tracker export ({"format": "devboard-tracker"}).
 */
final class FileParser
{
    public const MAX_BYTES = 2 * 1024 * 1024;

    public const MAX_ROWS = 5000;

    public const MAX_COLUMNS = 80;

    public const MAX_CELL = 20000;

    public static function parse(string $content, string $fileName): ParsedFile
    {
        if (strlen($content) > self::MAX_BYTES) {
            throw new ImportFileException('The file is larger than 2 MB. Split it into smaller files.');
        }
        $hash = hash('sha256', $content);
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }
        if (trim($content) === '') {
            throw new ImportFileException('The file is empty.');
        }
        if (! mb_check_encoding($content, 'UTF-8')) {
            throw new ImportFileException('The file is not UTF-8. Save it as "CSV UTF-8" (or UTF-8 JSON) and try again.');
        }

        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $looksJson = in_array(ltrim($content)[0] ?? '', ['[', '{'], true);

        return ($ext === 'json' || ($ext !== 'csv' && $looksJson))
            ? self::json($content, $hash)
            : self::csv($content, $hash);
    }

    /* ── CSV ───────────────────────────────────────────────────────────── */

    private static function csv(string $content, string $hash): ParsedFile
    {
        $content = str_replace("\r\n", "\n", $content);
        $delimiter = null;
        $rowOffset = 0;
        // Excel writes "sep=;" as the first line to name the delimiter.
        if (preg_match('/^"?sep=(.)"?\n/i', $content, $m)) {
            $delimiter = $m[1] === '\t' ? "\t" : $m[1];
            $content = substr($content, strlen($m[0]));
            $rowOffset = 1;
        }
        $delimiter ??= self::detectDelimiter(strtok($content, "\n") ?: '');

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $content);
        rewind($handle);

        $header = null;
        $rows = [];
        $line = $rowOffset;
        // An empty escape character gives RFC 4180 quoting ("" inside quotes is one quote).
        while (($cells = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
            $line++;
            if ($cells === [null]) {
                continue; // a blank line
            }
            if ($header === null) {
                $header = self::header($cells);

                continue;
            }
            if (count(array_filter($cells, fn ($c) => trim((string) $c) !== '')) === 0) {
                continue;
            }
            if (count($rows) >= self::MAX_ROWS) {
                fclose($handle);
                throw new ImportFileException('The file has more than '.self::MAX_ROWS.' rows. Split it into smaller files.');
            }
            $row = [];
            foreach ($header as $i => $name) {
                $cell = (string) ($cells[$i] ?? '');
                if (mb_strlen($cell) > self::MAX_CELL) {
                    fclose($handle);
                    throw new ImportFileException("Row {$line}, column \"{$name}\" is longer than ".self::MAX_CELL.' characters.');
                }
                $row[$name] = $cell;
            }
            $rows[] = ['row' => $line, 'cells' => $row];
        }
        fclose($handle);

        if ($header === null) {
            throw new ImportFileException('The file has no header row.');
        }
        if ($rows === []) {
            throw new ImportFileException('The file has no rows below the header.');
        }

        return new ParsedFile('csv', $header, $rows, $hash);
    }

    /** The delimiter that splits the header line into the most columns (outside quotes). */
    private static function detectDelimiter(string $line): string
    {
        $counts = [',' => 0, ';' => 0, "\t" => 0];
        $quoted = false;
        foreach (mb_str_split($line) as $ch) {
            if ($ch === '"') {
                $quoted = ! $quoted;
            } elseif (! $quoted && isset($counts[$ch])) {
                $counts[$ch]++;
            }
        }
        arsort($counts);

        return reset($counts) > 0 ? array_key_first($counts) : ',';
    }

    /** @return list<string> unique, non-empty column names */
    private static function header(array $cells): array
    {
        if (count($cells) > self::MAX_COLUMNS) {
            throw new ImportFileException('The file has more than '.self::MAX_COLUMNS.' columns.');
        }
        // Trailing empty header cells (a spreadsheet's unused columns) are dropped.
        while ($cells !== [] && trim((string) end($cells)) === '') {
            array_pop($cells);
        }
        $names = [];
        foreach ($cells as $i => $cell) {
            $name = mb_substr(trim((string) $cell), 0, 120);
            $name = $name === '' ? 'Column '.($i + 1) : $name;
            $base = $name;
            for ($n = 2; in_array($name, $names, true); $n++) {
                $name = "{$base} ({$n})";
            }
            $names[] = $name;
        }
        if ($names === []) {
            throw new ImportFileException('The file has no header row.');
        }

        return $names;
    }

    /* ── JSON ──────────────────────────────────────────────────────────── */

    private static function json(string $content, string $hash): ParsedFile
    {
        try {
            $data = json_decode($content, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ImportFileException('The file is not valid JSON.');
        }

        $devboard = is_array($data) && ($data['format'] ?? null) === 'devboard-tracker';
        if ($devboard) {
            $items = $data['records'] ?? null;
            if (! is_array($items) || ! array_is_list($items)) {
                throw new ImportFileException('This DevBoard export has no records list.');
            }
            $items = array_map(function ($r) {
                if (! is_array($r) || ! is_array($r['values'] ?? null)) {
                    throw new ImportFileException('A record in this DevBoard export has no values.');
                }

                return $r['values']
                    + (isset($r['external_id']) ? ['external_id' => $r['external_id']] : [])
                    + (isset($r['id']) ? ['devboard_id' => $r['id']] : []);
            }, $items);
        } elseif (is_array($data) && array_is_list($data)) {
            $items = $data;
        } else {
            throw new ImportFileException('Use a JSON array of objects, one per row, or a DevBoard tracker export.');
        }

        if (count($items) > self::MAX_ROWS) {
            throw new ImportFileException('The file has more than '.self::MAX_ROWS.' rows. Split it into smaller files.');
        }

        $columns = [];
        $rows = [];
        foreach ($items as $i => $item) {
            if (! is_array($item) || array_is_list($item) && $item !== []) {
                throw new ImportFileException('Row '.($i + 1).' is not an object.');
            }
            foreach (array_keys($item) as $key) {
                $key = mb_substr(trim((string) $key), 0, 120);
                if ($key !== '' && ! in_array($key, $columns, true)) {
                    $columns[] = $key;
                    if (count($columns) > self::MAX_COLUMNS) {
                        throw new ImportFileException('The file has more than '.self::MAX_COLUMNS.' columns.');
                    }
                }
            }
            $rows[] = ['row' => $i + 1, 'cells' => $item];
        }
        if ($columns === []) {
            throw new ImportFileException('The file has no rows.');
        }

        return new ParsedFile('json', $columns, $rows, $hash, $devboard);
    }
}
