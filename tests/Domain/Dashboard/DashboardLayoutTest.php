<?php

declare(strict_types=1);

namespace Tms\Tests\Domain\Dashboard;

use PHPUnit\Framework\TestCase;
use Tms\Domain\Dashboard\DashboardLayout;

final class DashboardLayoutTest extends TestCase
{
    public function testDefaultsAndMalformedInput(): void
    {
        self::assertSame(DashboardLayout::DEFAULTS, DashboardLayout::normalize(null));
        self::assertSame(DashboardLayout::DEFAULTS, DashboardLayout::normalize(['bad' => 'bad']));
        self::assertSame(DashboardLayout::DEFAULTS, DashboardLayout::normalize(['rows' => 'bad']));
        self::assertSame(DashboardLayout::DEFAULTS, DashboardLayout::normalize(DashboardLayout::DEFAULTS));
    }

    public function testRowSizesOrderAndHiddenArePreserved(): void
    {
        $layout = ['rows' => [['next'], ['stats','projects','status'], ['overdue','stuck']], 'hidden' => ['tip','teams']];
        self::assertSame($layout, DashboardLayout::normalize($layout));
    }

    public function testInvalidDuplicatesAndExcessColumnsAreNormalized(): void
    {
        $layout = DashboardLayout::normalize(['rows' => [['next','next','invalid','stats','projects','status'], [], 'wrong'], 'hidden' => ['next','tip','teams','tip',42]]);
        self::assertSame([['next','stats','projects'],['status'],['overdue'],['stuck']], $layout['rows']);
        self::assertSame(['tip','teams'], $layout['hidden']);
    }

    public function testLegacyLayoutIsMigratedWithoutLosingWidgets(): void
    {
        $legacy = ['next'=>'full','stats'=>'hidden','tip'=>'full','status'=>'left','projects'=>'left','teams'=>'hidden','overdue'=>'right','stuck'=>'right'];
        self::assertSame(['rows'=>[['next'],['tip'],['status','overdue'],['projects','stuck']], 'hidden'=>['stats','teams']], DashboardLayout::normalize($legacy));
    }

    public function testAllWidgetsCanBeHidden(): void
    {
        $layout = ['rows'=>[], 'hidden'=>DashboardLayout::WIDGETS];
        self::assertSame($layout, DashboardLayout::normalize($layout));
    }
}
