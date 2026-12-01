<?php
declare(strict_types=1);

namespace Tms\Domain\Dashboard;

/** A dashboard is an ordered list of rows, each containing one to three widgets. */
final class DashboardLayout
{
    public const WIDGETS = ['stats', 'tip', 'status', 'projects', 'teams', 'overdue', 'next', 'stuck'];
    public const MAX_COLUMNS = 3;
    public const DEFAULTS = [
        'rows' => [['stats'], ['tip'], ['status', 'overdue'], ['projects', 'next'], ['teams', 'stuck']],
        'hidden' => [],
    ];

    /** @return array{rows: list<list<string>>, hidden: list<string>} */
    public static function normalize(mixed $value): array
    {
        if (!is_array($value)) {
            return self::DEFAULTS;
        }
        if (!array_key_exists('rows', $value)) {
            return self::fromLegacy($value);
        }
        if (!is_array($value['rows']) || !is_array($value['hidden'] ?? [])) {
            return self::DEFAULTS;
        }
        $seen = [];
        $rows = [];
        $hidden = [];
        foreach (array_slice($value['rows'], 0, 32) as $row) {
            if (!is_array($row)) continue;
            $clean = [];
            foreach (array_slice($row, 0, 32) as $id) {
                if (!is_string($id) || !in_array($id, self::WIDGETS, true) || isset($seen[$id])) continue;
                $seen[$id] = true;
                $clean[] = $id;
            }
            foreach (array_chunk($clean, self::MAX_COLUMNS) as $chunk) {
                $rows[] = $chunk;
            }
        }
        foreach (array_slice($value['hidden'] ?? [], 0, 32) as $id) {
            if (!is_string($id) || !in_array($id, self::WIDGETS, true) || isset($seen[$id])) continue;
            $seen[$id] = true;
            $hidden[] = $id;
        }
        // Future widgets and omitted IDs remain available instead of disappearing.
        foreach (self::WIDGETS as $id) {
            if (!isset($seen[$id])) $rows[] = [$id];
        }
        return ['rows' => $rows, 'hidden' => $hidden];
    }

    /** Convert the v0.6.4 ordered left/right/full map to row groups.
     * @param array<mixed> $legacy
     * @return array{rows:list<list<string>>,hidden:list<string>}
     */
    private static function fromLegacy(array $legacy): array
    {
        $recognized = array_intersect(array_keys($legacy), self::WIDGETS);
        if ($recognized === []) return self::DEFAULTS;
        $defaults = ['stats' => 'full', 'tip' => 'full', 'status' => 'left', 'projects' => 'left', 'teams' => 'left', 'overdue' => 'right', 'next' => 'right', 'stuck' => 'right'];
        $legacy = array_intersect_key($legacy, $defaults) + $defaults;
        $rows = [];
        $hidden = [];
        $left = [];
        $right = [];
        foreach ($legacy as $id => $placement) {
            if (!in_array($placement, ['left', 'right', 'full', 'hidden'], true)) $placement = $defaults[$id];
            if ($placement === 'hidden') $hidden[] = $id;
            elseif ($placement === 'full') {
                $rows = array_merge($rows, self::pairColumns($left, $right));
                $left = $right = [];
                $rows[] = [$id];
            } elseif ($placement === 'left') $left[] = $id;
            else $right[] = $id;
        }
        $rows = array_merge($rows, self::pairColumns($left, $right));
        return ['rows' => $rows, 'hidden' => $hidden];
    }

    /** @param list<string> $left
     * @param list<string> $right
     * @return list<list<string>>
     */
    private static function pairColumns(array $left, array $right): array
    {
        $rows = [];
        for ($i = 0; $i < max(count($left), count($right)); ++$i) {
            $row = [];
            if (isset($left[$i])) $row[] = $left[$i];
            if (isset($right[$i])) $row[] = $right[$i];
            $rows[] = $row;
        }
        return $rows;
    }
}
