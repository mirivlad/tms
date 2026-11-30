<?php
declare(strict_types=1);

namespace Tms\Domain\Dashboard;

/** A full-width widget starts a new band; half-width widgets stack independently. */
final class DashboardLayout
{
    /** @var array<string, string> */
    public const DEFAULTS = [
        'stats' => 'full', 'tip' => 'full',
        'status' => 'left', 'projects' => 'left', 'teams' => 'left',
        'overdue' => 'right', 'next' => 'right', 'stuck' => 'right',
    ];
    public const PLACEMENTS = ['left', 'right', 'full', 'hidden'];

    /** @return array<string,string> */
    public static function normalize(mixed $order, mixed $placements): array
    {
        $result = [];
        $order = is_array($order) ? $order : [];
        $placements = is_array($placements) ? $placements : [];
        foreach (array_merge(array_slice($order, 0, 32), array_keys(self::DEFAULTS)) as $id) {
            if (!is_string($id) || !isset(self::DEFAULTS[$id]) || isset($result[$id])) {
                continue;
            }
            $placement = $placements[$id] ?? self::DEFAULTS[$id];
            $result[$id] = is_string($placement) && in_array($placement, self::PLACEMENTS, true)
                ? $placement : self::DEFAULTS[$id];
        }
        return $result;
    }

    /** @param array<string,string> $layout
     * @return list<array{full:list<string>,left:list<string>,right:list<string>}>
     */
    public static function bands(array $layout): array
    {
        $bands = [];
        $half = ['full' => [], 'left' => [], 'right' => []];
        foreach ($layout as $id => $placement) {
            if ($placement === 'hidden') continue;
            if ($placement === 'full') {
                if ($half['left'] !== [] || $half['right'] !== []) {
                    $bands[] = $half;
                    $half = ['full' => [], 'left' => [], 'right' => []];
                }
                $bands[] = ['full' => [$id], 'left' => [], 'right' => []];
            } elseif ($placement === 'left' || $placement === 'right') {
                $half[$placement][] = $id;
            }
        }
        if ($half['left'] !== [] || $half['right'] !== []) $bands[] = $half;
        return $bands;
    }
}
