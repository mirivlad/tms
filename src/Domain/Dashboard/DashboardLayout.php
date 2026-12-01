<?php
declare(strict_types=1);

namespace Tms\Domain\Dashboard;

/** Ordered full-width bands, each with up to three independent vertical stacks. */
final class DashboardLayout
{
    public const WIDGETS = ['stats', 'tip', 'status', 'projects', 'teams', 'overdue', 'next', 'stuck'];
    public const MAX_COLUMNS = 3;
    public const DEFAULTS = [
        'bands' => [[['stats']], [['tip']], [['status', 'projects', 'teams'], ['overdue', 'next', 'stuck']]],
        'hidden' => [],
    ];

    /** @return array{bands:list<list<list<string>>>,hidden:list<string>} */
    public static function normalize(mixed $value): array
    {
        if (!is_array($value)) return self::DEFAULTS;
        if (!array_key_exists('bands', $value)) {
            if (array_key_exists('rows', $value)) {
                if (!is_array($value['rows'])) return self::DEFAULTS;
                $bands = [];
                foreach (array_slice($value['rows'], 0, 32) as $row) {
                    if (!is_array($row)) continue;
                    $bands[] = array_map(static fn ($id): array => [$id], array_slice($row, 0, 32));
                }
                $value = ['bands' => $bands, 'hidden' => $value['hidden'] ?? []];
            } else {
                return self::fromLegacy($value);
            }
        }
        if (!is_array($value['bands']) || !is_array($value['hidden'] ?? [])) return self::DEFAULTS;
        $seen = [];
        $bands = [];
        $hidden = [];
        foreach (array_slice($value['bands'], 0, 32) as $band) {
            if (!is_array($band)) continue;
            $columns = [];
            foreach (array_slice($band, 0, 32) as $column) {
                if (!is_array($column)) continue;
                $clean = [];
                foreach (array_slice($column, 0, 32) as $id) {
                    if (!is_string($id) || !in_array($id, self::WIDGETS, true) || isset($seen[$id])) continue;
                    $seen[$id] = true;
                    $clean[] = $id;
                }
                if ($clean !== []) $columns[] = $clean;
            }
            foreach (array_chunk($columns, self::MAX_COLUMNS) as $chunk) $bands[] = $chunk;
        }
        foreach (array_slice($value['hidden'] ?? [], 0, 32) as $id) {
            if (!is_string($id) || !in_array($id, self::WIDGETS, true) || isset($seen[$id])) continue;
            $seen[$id] = true;
            $hidden[] = $id;
        }
        foreach (self::WIDGETS as $id) {
            if (!isset($seen[$id])) $bands[] = [[$id]];
        }
        return ['bands' => $bands, 'hidden' => $hidden];
    }

    /** @param array<mixed> $legacy
     * @return array{bands:list<list<list<string>>>,hidden:list<string>}
     */
    private static function fromLegacy(array $legacy): array
    {
        if (array_intersect(array_keys($legacy), self::WIDGETS) === []) return self::DEFAULTS;
        $defaults = ['stats'=>'full','tip'=>'full','status'=>'left','projects'=>'left','teams'=>'left','overdue'=>'right','next'=>'right','stuck'=>'right'];
        $legacy = array_intersect_key($legacy, $defaults) + $defaults;
        $bands = [];
        $hidden = [];
        $left = [];
        $right = [];
        foreach ($legacy as $id => $placement) {
            if (!in_array($placement, ['left','right','full','hidden'], true)) $placement = $defaults[$id];
            if ($placement === 'hidden') $hidden[] = $id;
            elseif ($placement === 'full') {
                if ($left !== [] || $right !== []) $bands[] = array_values(array_filter([$left,$right]));
                $left = $right = [];
                $bands[] = [[$id]];
            } elseif ($placement === 'left') $left[] = $id;
            else $right[] = $id;
        }
        if ($left !== [] || $right !== []) $bands[] = array_values(array_filter([$left,$right]));
        return ['bands'=>$bands,'hidden'=>$hidden];
    }
}
