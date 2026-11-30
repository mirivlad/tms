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
        $layout = DashboardLayout::normalize(['next', 'stats'], ['stats' => 'hidden', 'next' => 'full']);
        self::assertSame(DashboardLayout::DEFAULTS, $repository->getForUser(1));
        $repository->saveForUser(1, $layout);
        self::assertSame($layout, (new DashboardLayoutRepository($db))->getForUser(1));
        self::assertSame(DashboardLayout::DEFAULTS, $repository->getForUser(2));
        $repository->saveForUser(2, ['tip' => 'hidden']);
        $repository->saveForUser(1, ['teams' => 'full']);
        self::assertSame('full', $repository->getForUser(1)['teams']);
        self::assertSame('hidden', $repository->getForUser(2)['tip']);
        $repository->resetForUser(1);
        self::assertSame(DashboardLayout::DEFAULTS, $repository->getForUser(1));
        self::assertSame('hidden', $repository->getForUser(2)['tip']);
    }

    public function testCorruptedStoredLayoutFallsBackToDefaults(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->exec('CREATE TABLE user_dashboard_layouts (user_id INTEGER PRIMARY KEY, layout_json TEXT NOT NULL)');
        $db->exec("INSERT INTO user_dashboard_layouts VALUES (1, 'not json')");
        self::assertSame(DashboardLayout::DEFAULTS, (new DashboardLayoutRepository($db))->getForUser(1));
    }
}
