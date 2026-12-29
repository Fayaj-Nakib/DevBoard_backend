<?php

namespace App\Records\Import;

/** A parsed upload: column names and rows keyed by them. Nothing here is stored. */
final class ParsedFile
{
    /**
     * @param  list<string>  $columns
     * @param  list<array{row: int, cells: array<string, mixed>}>  $rows  row = the spreadsheet row number (header is 1)
     * @param  bool  $devboard  a DevBoard export: values are already in stored form, columns are field keys
     */
    public function __construct(
        public readonly string $format,
        public readonly array $columns,
        public readonly array $rows,
        public readonly string $hash,
        public readonly bool $devboard = false,
    ) {}
}
