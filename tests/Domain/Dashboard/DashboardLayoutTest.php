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
        self::assertSame(DashboardLayout::DEFAULTS, DashboardLayout::normalize(['bad'=>'bad']));
        self::assertSame(DashboardLayout::DEFAULTS, DashboardLayout::normalize(['bands'=>'bad']));
        self::assertSame(DashboardLayout::DEFAULTS, DashboardLayout::normalize(DashboardLayout::DEFAULTS));
    }

    public function testIndependentColumnsAndHiddenArePreserved(): void
    {
        $layout = ['bands'=>[[['status','projects'],['overdue','stats','next'],['stuck']]], 'hidden'=>['tip','teams']];
        self::assertSame($layout, DashboardLayout::normalize($layout));
    }

    public function testInvalidDuplicatesAndExcessColumnsAreNormalized(): void
    {
        $layout = DashboardLayout::normalize(['bands'=>[[['next','next','invalid'],['stats','projects'],['status'],['overdue']], [], 'wrong'], 'hidden'=>['next','tip','teams','tip',42]]);
        self::assertSame([[['next'],['stats','projects'],['status']],[['overdue']],[['stuck']]], $layout['bands']);
        self::assertSame(['tip','teams'], $layout['hidden']);
    }

    public function testLegacyLayoutsAreConvertedWithoutLosingWidgets(): void
    {
        $legacy = ['next'=>'full','stats'=>'hidden','tip'=>'full','status'=>'left','projects'=>'left','teams'=>'hidden','overdue'=>'right','stuck'=>'right'];
        self::assertSame(['bands'=>[[['next']],[['tip']],[['status','projects'],['overdue','stuck']]], 'hidden'=>['stats','teams']], DashboardLayout::normalize($legacy));
        $rows = ['rows'=>[['next','stats'],['tip'],['status','projects','overdue']], 'hidden'=>['teams','stuck']];
        self::assertSame(['bands'=>[[['next'],['stats']],[['tip']],[['status'],['projects'],['overdue']]],'hidden'=>['teams','stuck']], DashboardLayout::normalize($rows));
    }

    public function testAllWidgetsCanBeHidden(): void
    {
        $layout = ['bands'=>[], 'hidden'=>DashboardLayout::WIDGETS];
        self::assertSame($layout, DashboardLayout::normalize($layout));
    }
}
