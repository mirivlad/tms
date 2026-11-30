<?php
declare(strict_types=1);

namespace Tms\Tests\Domain\Dashboard;

use PHPUnit\Framework\TestCase;
use Tms\Domain\Dashboard\DashboardLayout;

final class DashboardLayoutTest extends TestCase
{
    public function testDefaultLayoutAndInvalidInput(): void
    {
        self::assertSame(DashboardLayout::DEFAULTS, DashboardLayout::normalize(null, null));
        self::assertSame(DashboardLayout::DEFAULTS, DashboardLayout::normalize(['bad', [], 4], ['stats' => 'malicious']));
    }

    public function testReorderHideAndResizeWithoutLosingWidgets(): void
    {
        $layout = DashboardLayout::normalize(['next', 'status', 'next', 'tip'], ['next' => 'full', 'status' => 'hidden', 'tip' => 'right']);
        self::assertSame(['next', 'status', 'tip'], array_slice(array_keys($layout), 0, 3));
        self::assertCount(8, $layout);
        self::assertSame('full', $layout['next']);
        self::assertSame('hidden', $layout['status']);
        self::assertSame('right', $layout['tip']);
        self::assertSame(['next'], DashboardLayout::bands($layout)[0]['full']);
    }

    public function testDefaultIndependentColumns(): void
    {
        $bands = DashboardLayout::bands(DashboardLayout::DEFAULTS);
        self::assertSame(['stats'], $bands[0]['full']);
        self::assertSame(['tip'], $bands[1]['full']);
        self::assertSame(['status', 'projects', 'teams'], $bands[2]['left']);
        self::assertSame(['overdue', 'next', 'stuck'], $bands[2]['right']);
    }
}
