<?php

declare(strict_types=1);

namespace Tms\Tests\Domain\Discussion;

use PDO;
use PHPUnit\Framework\TestCase;
use Tms\Domain\Discussion\DiscussionReadRepository;
use Tms\Domain\Discussion\DiscussionRepository;

final class DiscussionReadRepositoryTest extends TestCase
{
    private PDO $db;
    private DiscussionRepository $discussions;
    private DiscussionReadRepository $reads;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->db->exec('PRAGMA foreign_keys = ON');

        $this->db->exec('CREATE TABLE users (
            id INTEGER PRIMARY KEY,
            username TEXT NOT NULL
        )');
        $this->db->exec('CREATE TABLE teams (
            id INTEGER PRIMARY KEY
        )');
        $this->db->exec('CREATE TABLE team_members (
            team_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            role TEXT NOT NULL,
            PRIMARY KEY (team_id, user_id)
        )');
        $this->db->exec('CREATE TABLE projects (
            id INTEGER PRIMARY KEY,
            owner_user_id INTEGER NULL,
            owner_team_id INTEGER NULL,
            name TEXT NOT NULL
        )');
        $this->db->exec('CREATE TABLE tasks (
            id INTEGER PRIMARY KEY,
            project_id INTEGER NULL,
            created_by INTEGER NOT NULL,
            title TEXT NOT NULL
        )');
        $this->db->exec('CREATE TABLE discussion_comments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            project_id INTEGER NULL,
            task_id INTEGER NULL,
            team_id INTEGER NULL,
            parent_comment_id INTEGER NULL,
            author_user_id INTEGER NULL,
            body_html TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            deleted_at TEXT NULL
        )');
        $this->db->exec('CREATE TABLE discussion_read_markers (
            user_id INTEGER NOT NULL,
            team_id INTEGER NOT NULL,
            context_type TEXT NOT NULL,
            context_id INTEGER NOT NULL,
            last_read_comment_id INTEGER NOT NULL DEFAULT 0,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id, team_id, context_type, context_id)
        )');

        $this->db->exec("INSERT INTO users (id, username) VALUES
            (1, 'lead'), (2, 'member'), (4, 'owner'), (5, 'other')");
        $this->db->exec('INSERT INTO teams (id) VALUES (7)');
        $this->db->exec("INSERT INTO team_members (team_id,user_id,role) VALUES (7,1,'lead'),(7,2,'member')");
        $this->db->exec("INSERT INTO projects (id,owner_user_id,owner_team_id,name) VALUES
            (10,NULL,7,'Team project'),(20,4,NULL,'Personal project'),(40,5,NULL,'Other personal project')");
        $this->db->exec("INSERT INTO tasks (id,project_id,created_by,title) VALUES
            (100,10,1,'Team task'),(200,20,4,'Personal task'),(300,NULL,4,'Standalone task'),
            (400,20,4,'Second personal task')");

        $this->discussions = new DiscussionRepository($this->db);
        $this->reads = new DiscussionReadRepository($this->db);
    }

    public function testPersonalStatsCountCommentsWithoutMarkersAndIgnoreForeignProjects(): void
    {
        $this->discussions->createForProject(4, 20, '<p>Project root</p>');
        $this->discussions->createForTask(4, 200, '<p>Task note</p>');
        $this->discussions->createForTask(4, 300, '<p>Standalone note</p>');
        $this->discussions->createForProject(5, 40, '<p>Foreign private note</p>');

        $projects = $this->reads->statsForProjects(4, [20, 40]);
        self::assertSame(['count' => 2, 'unread' => 0], $projects[20]);
        self::assertSame(['count' => 0, 'unread' => 0], $projects[40]);

        $tasks = $this->reads->statsForTasks(4, [200, 300, 100]);
        self::assertSame(['count' => 1, 'unread' => 0], $tasks[200]);
        self::assertSame(['count' => 1, 'unread' => 0], $tasks[300]);
        self::assertSame(['count' => 0, 'unread' => 0], $tasks[100]);

        $foreign = $this->reads->statsForTasks(5, [200, 300, 400]);
        self::assertSame(['count' => 0, 'unread' => 0], $foreign[200]);
        self::assertSame(['count' => 0, 'unread' => 0], $foreign[300]);
        self::assertSame(['count' => 0, 'unread' => 0], $foreign[400]);

        self::assertSame(0, (int) $this->db->query(
            'SELECT COUNT(*) FROM discussion_read_markers'
        )->fetchColumn());
    }

    public function testPersonalStatsStayWithOriginalOwnerAcrossTeamAndAnotherOwner(): void
    {
        $this->discussions->createForProject(4, 20, '<p>A project note</p>');
        $this->discussions->createForTask(4, 200, '<p>A task note</p>');
        $this->discussions->createForTask(4, 300, '<p>A standalone note</p>');
        self::assertSame(['count' => 2, 'unread' => 0], $this->reads->statsForProjects(4, [20])[20]);
        self::assertSame(['count' => 1, 'unread' => 0], $this->reads->statsForTasks(4, [200])[200]);

        // A personal -> team -> B personal.
        $this->db->exec('UPDATE projects SET owner_user_id = NULL, owner_team_id = 7 WHERE id = 20');
        $this->db->exec('UPDATE projects SET owner_user_id = 5, owner_team_id = NULL WHERE id = 20');
        self::assertSame(['count' => 0, 'unread' => 0], $this->reads->statsForProjects(5, [20])[20]);
        self::assertSame(['count' => 0, 'unread' => 0], $this->reads->statsForTasks(5, [200])[200]);
        self::assertSame(['count' => 0, 'unread' => 0], $this->reads->statsForTasks(5, [300])[300]);
        self::assertSame(['count' => 0, 'unread' => 0], $this->reads->statsForProjects(4, [20])[20]);

        $this->discussions->createForProject(5, 20, '<p>B project note</p>');
        $this->discussions->createForTask(5, 200, '<p>B task note</p>');
        self::assertSame(['count' => 2, 'unread' => 0], $this->reads->statsForProjects(5, [20])[20]);
        self::assertSame(['count' => 1, 'unread' => 0], $this->reads->statsForTasks(5, [200])[200]);

        // Back through the team to original owner A.
        $this->db->exec('UPDATE projects SET owner_user_id = NULL, owner_team_id = 7 WHERE id = 20');
        $this->db->exec('UPDATE projects SET owner_user_id = 4, owner_team_id = NULL WHERE id = 20');
        self::assertSame(['count' => 2, 'unread' => 0], $this->reads->statsForProjects(4, [20])[20]);
        self::assertSame(['count' => 1, 'unread' => 0], $this->reads->statsForTasks(4, [200])[200]);
        self::assertSame(['count' => 0, 'unread' => 0], $this->reads->statsForProjects(5, [20])[20]);
        self::assertSame(['count' => 0, 'unread' => 0], $this->reads->statsForTasks(5, [200])[200]);
    }

    public function testTeamStatsStillRequireMembership(): void
    {
        $this->discussions->createForProject(1, 10, '<p>Team root</p>');
        $this->discussions->createForTask(1, 100, '<p>Team task note</p>');

        $stats = $this->reads->statsForProjects(2, [10]);
        self::assertSame(2, $stats[10]['count']);
        $taskStats = $this->reads->statsForTasks(2, [100]);
        self::assertSame(1, $taskStats[100]['count']);

        $foreign = $this->reads->statsForProjects(5, [10]);
        self::assertSame(['count' => 0, 'unread' => 0], $foreign[10]);
    }
}
