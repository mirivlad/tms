<?php
declare(strict_types=1);

namespace Tms\Tests\Domain\Dashboard;

use PDO;
use PHPUnit\Framework\TestCase;
use Tms\Domain\Dashboard\DashboardLayout;
use Tms\Domain\Dashboard\DashboardLayoutRepository;

final class DashboardLayoutRepositoryTest extends TestCase
{
    public function testLayoutPersistenceIsolationAndReset(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec('CREATE TABLE user_dashboard_layouts (user_id INTEGER PRIMARY KEY, layout_json TEXT NOT NULL)');
        $repository = new DashboardLayoutRepository($db);
        $layout = DashboardLayout::normalize(['next' => 'full', 'stats' => 'hidden']);
        self::assertSame(DashboardLayout::DEFAULTS, $repository->getForUser(1));
        $repository->saveForUser(1, $layout);
        self::assertSame($layout, (new DashboardLayoutRepository($db))->getForUser(1));
        self::assertSame(DashboardLayout::DEFAULTS, $repository->getForUser(2));
        $repository->saveForUser(2, DashboardLayout::normalize(['tip' => 'hidden']));
        $repository->saveForUser(1, DashboardLayout::normalize(['teams' => 'full']));
        self::assertSame([['teams']], $repository->getForUser(1)['bands'][0]);
        self::assertSame(['tip'], $repository->getForUser(2)['hidden']);
        $repository->resetForUser(1);
        self::assertSame(DashboardLayout::DEFAULTS, $repository->getForUser(1));
        self::assertSame(['tip'], $repository->getForUser(2)['hidden']);
    }

    public function testLegacyStoredLayoutIsReadableAndCanBeSavedInNewFormat(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->exec('CREATE TABLE user_dashboard_layouts (user_id INTEGER PRIMARY KEY, layout_json TEXT NOT NULL)');
        $legacy = ['stats'=>'full','tip'=>'hidden','status'=>'left','projects'=>'left','teams'=>'hidden','overdue'=>'right','next'=>'right','stuck'=>'full'];
        $db->prepare('INSERT INTO user_dashboard_layouts VALUES (1, ?)')->execute([json_encode($legacy, JSON_THROW_ON_ERROR)]);
        $repository = new DashboardLayoutRepository($db);
        $expected = ['bands'=>[[['stats']],[['status','projects'],['overdue','next']],[['stuck']]], 'hidden'=>['tip','teams']];
        self::assertSame($expected, $repository->getForUser(1));
        $repository->saveForUser(1, $expected);
        self::assertSame($expected, $repository->getForUser(1));
    }

    public function testCorruptedStoredLayoutFallsBackToDefaults(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->exec('CREATE TABLE user_dashboard_layouts (user_id INTEGER PRIMARY KEY, layout_json TEXT NOT NULL)');
        $db->exec("INSERT INTO user_dashboard_layouts VALUES (1, 'not json')");
        self::assertSame(DashboardLayout::DEFAULTS, (new DashboardLayoutRepository($db))->getForUser(1));
    }
}
