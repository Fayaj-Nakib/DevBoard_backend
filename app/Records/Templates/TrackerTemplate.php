<?php

namespace App\Records\Templates;

use App\Models\RecordType;

/**
 * A ready-made tracker: its fields (with stable option ids), row title, duplicate rule and
 * shared views. Installing one creates an ordinary tracker that stays fully editable; a later
 * template version never changes an installed tracker.
 */
abstract class TrackerTemplate
{
    abstract public function key(): string;

    abstract public function name(): string;

    abstract public function description(): string;

    abstract public function icon(): string;

    public function version(): int
    {
        return 1;
    }

    /** Field key used for the title column (and the quick-add row). */
    abstract public function titleField(): string;

    /** Fields joined into the row title ("Company · Role"). */
    abstract public function titleFields(): array;

    abstract public function dedupFields(): array;

    /** Name of the project "Create task" uses when none is chosen yet. */
    abstract public function defaultProjectName(): string;

    /** @return list<array{key: string, label: string, type: string, required?: bool, config?: array}> */
    abstract public function fields(string $currency): array;

    /**
     * Shared views: name, filters ({match, rules}), sort ([{field, dir}]).
     *
     * @return list<array{name: string, filters: array, sort: array}>
     */
    abstract public function views(): array;

    /**
     * Values the template fills in by itself when a row is saved. Never overwrites a value
     * the user set; the default does nothing.
     */
    public function derive(RecordType $type, array $before, array $after, string $today): array
    {
        return $after;
    }

    /* ── helpers for the definitions ───────────────────────────────────── */

    /**
     * Options with stable ids: opt_{prefix}_{slug}. Labels listed in $closed are in the
     * "closed" group (a finished row); the rest are "open" when $grouped.
     *
     * @return list<array{id: string, label: string, color: string, group: ?string}>
     */
    protected static function options(string $prefix, array $labels, array $closed = [], bool $grouped = false, array $colors = []): array
    {
        $palette = ['gray', 'blue', 'teal', 'green', 'amber', 'orange', 'red', 'purple', 'pink'];
        $out = [];
        foreach (array_values($labels) as $i => $label) {
            $slug = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($label)), '_');
            $out[] = [
                'id' => "opt_{$prefix}_{$slug}",
                'label' => $label,
                'color' => $colors[$label] ?? $palette[$i % count($palette)],
                'group' => $grouped || $closed !== [] ? (in_array($label, $closed, true) ? 'closed' : 'open') : null,
            ];
        }

        return $out;
    }

    /** @return list<string> ids of the options whose label is in $labels */
    protected static function ids(array $options, array $labels): array
    {
        return array_values(array_map(fn ($o) => $o['id'], array_filter($options, fn ($o) => in_array($o['label'], $labels, true))));
    }

    /** @return list<string> ids of the options in a group */
    protected static function group(array $options, string $group): array
    {
        return array_values(array_map(fn ($o) => $o['id'], array_filter($options, fn ($o) => $o['group'] === $group)));
    }

    protected static function all(array ...$rules): array
    {
        return ['match' => 'all', 'rules' => $rules];
    }

    protected static function any(array ...$rules): array
    {
        return ['match' => 'any', 'rules' => $rules];
    }

    protected static function rule(string $field, string $op, mixed $value = null): array
    {
        return ['field' => $field, 'op' => $op, 'value' => $value];
    }

    /** The template's options for a field, as defined in fields() (ids do not depend on currency). */
    protected function optionsOf(string $key): array
    {
        foreach ($this->fields('BDT') as $f) {
            if ($f['key'] === $key) {
                return $f['config']['options'] ?? [];
            }
        }

        return [];
    }
}
