<?php

declare(strict_types=1);

namespace Tms\Tests\Domain\Discussion;

use DomainException;
use PDO;
use PHPUnit\Framework\TestCase;
use Tms\Domain\Discussion\DiscussionRepository;

final class DiscussionRepositoryTest extends TestCase
{
    private PDO $db;
    private DiscussionRepository $discussions;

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
            name TEXT NOT NULL DEFAULT ""
        )');
        $this->db->exec('CREATE TABLE tasks (
            id INTEGER PRIMARY KEY,
            project_id INTEGER NULL,
            created_by INTEGER NOT NULL DEFAULT 0,
            title TEXT NOT NULL DEFAULT ""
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
            deleted_at TEXT NULL,
            FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE,
            FOREIGN KEY (task_id) REFERENCES tasks (id) ON DELETE CASCADE,
            FOREIGN KEY (team_id) REFERENCES teams (id) ON DELETE CASCADE,
            FOREIGN KEY (parent_comment_id) REFERENCES discussion_comments (id) ON DELETE CASCADE,
            FOREIGN KEY (author_user_id) REFERENCES users (id) ON DELETE SET NULL
        )');

        $this->db->exec("INSERT INTO users (id, username) VALUES
            (1, 'lead'), (2, 'member'), (3, 'otherlead'), (4, 'owner'), (5, 'other')");
        $this->db->exec('INSERT INTO teams (id) VALUES (7), (8)');
        $this->db->exec("INSERT INTO team_members (team_id,user_id,role) VALUES
            (7,1,'lead'),(7,2,'member'),(8,3,'lead')");
        $this->db->exec("INSERT INTO projects (id,owner_user_id,owner_team_id,name) VALUES
            (10,NULL,7,'Team project'),(20,4,NULL,'Personal project'),(30,NULL,8,'Other team project'),
            (40,5,NULL,'Other personal project')");
        $this->db->exec("INSERT INTO tasks (id,project_id,created_by,title) VALUES
            (100,10,1,'Team task'),(200,20,4,'Personal task'),(300,NULL,4,'Standalone personal task')");

        $this->discussions = new DiscussionRepository($this->db);
    }

    public function testTeamMembersCanCreateProjectAndTaskThreads(): void
    {
        $root = $this->discussions->createForProject(2, 10, '<p>Project context</p>');
        $reply = $this->discussions->createForProject(1, 10, '<p>Lead reply</p>', $root);
        $taskComment = $this->discussions->createForTask(1, 100, '<p>Task context</p>');

        $project = $this->discussions->listForProject(2, 10);
        self::assertSame([$root, $reply], array_map(static fn ($comment): int => $comment->id, $project));
        self::assertNull($project[0]->parentCommentId);
        self::assertSame($root, $project[1]->parentCommentId);
        self::assertSame('member', $project[0]->authorUsername);
        self::assertSame('7', (string) $this->db->query(
            'SELECT team_id FROM discussion_comments WHERE id = ' . $root
        )->fetchColumn());
        self::assertSame([$taskComment], array_map(
            static fn ($comment): int => $comment->id,
            $this->discussions->listForTask(2, 100),
        ));
    }

    public function testPersonalProjectAndTaskOwnerCanManageOwnThreadAndOthersCannotAccess(): void
    {
        $root = $this->discussions->createForProject(4, 20, '<p>private root</p>');
        $reply = $this->discussions->createForProject(4, 20, '<p>private reply</p>', $root);
        $taskRoot = $this->discussions->createForTask(4, 200, '<p>private task</p>');
        $standalone = $this->discussions->createForTask(4, 300, '<p>standalone task</p>');

        $projectComments = $this->discussions->listForProject(4, 20);
        self::assertSame([$root, $reply], array_map(static fn ($comment): int => $comment->id, $projectComments));
        self::assertNull($this->db->query('SELECT team_id FROM discussion_comments WHERE id = ' . $root)->fetchColumn());
        self::assertSame([$taskRoot], array_map(
            static fn ($comment): int => $comment->id,
            $this->discussions->listForTask(4, 200),
        ));
        self::assertSame([$standalone], array_map(
            static fn ($comment): int => $comment->id,
            $this->discussions->listForTask(4, 300),
        ));
        self::assertCount(1, $this->discussions->listTaskCommentsForProject(4, 20)[200] ?? []);

        self::assertSame([], $this->discussions->listForProject(2, 20));
        self::assertSame([], $this->discussions->listForProject(3, 20));
        self::assertSame([], $this->discussions->listForTask(2, 200));
        self::assertSame([], $this->discussions->listForTask(5, 200));
        self::assertSame([], $this->discussions->listForTask(5, 300));

        self::assertFalse($this->discussions->updateForProject(2, 20, $root, '<p>forged</p>'));
        self::assertFalse($this->discussions->updateForTask(5, 200, $taskRoot, '<p>forged</p>'));
        self::assertFalse($this->discussions->deleteForProject(2, 20, $root));
        self::assertFalse($this->discussions->deleteForTask(5, 300, $standalone));
        self::assertTrue($this->discussions->updateForProject(4, 20, $root, '<p>edited root</p>'));
        self::assertTrue($this->discussions->updateForTask(4, 200, $taskRoot, '<p>edited task</p>'));
        self::assertTrue($this->discussions->deleteForProject(4, 20, $root));
        self::assertTrue($this->discussions->deleteForTask(4, 300, $standalone));

        foreach ([
            fn () => $this->discussions->createForProject(2, 20, '<p>forbidden</p>'),
            fn () => $this->discussions->createForProject(5, 20, '<p>forbidden</p>'),
            fn () => $this->discussions->createForTask(2, 200, '<p>forbidden</p>'),
            fn () => $this->discussions->createForTask(5, 300, '<p>forbidden</p>'),
        ] as $attempt) {
            try {
                $attempt();
                self::fail('Foreign personal discussion mutation should be rejected.');
            } catch (DomainException $error) {
                self::assertSame('Discussion is unavailable.', $error->getMessage());
            }
        }
    }

    public function testPersonalAndTeamContextsStayIsolatedAcrossOwnershipTransfer(): void
    {
        $personalComment = $this->discussions->createForProject(4, 20, '<p>personal history</p>');

        $this->db->exec("INSERT INTO team_members (team_id,user_id,role) VALUES (7,4,'lead')");
        $this->db->exec('UPDATE projects SET owner_user_id = NULL, owner_team_id = 7 WHERE id = 20');

        self::assertSame([], $this->discussions->listForProject(4, 20));
        self::assertSame([], $this->discussions->listForProject(2, 20));
        self::assertFalse($this->discussions->updateForProject(4, 20, $personalComment, '<p>forged</p>'));
        self::assertFalse($this->discussions->deleteForProject(4, 20, $personalComment));

        $teamComment = $this->discussions->createForProject(2, 20, '<p>team history</p>');
        self::assertSame([$teamComment], array_map(
            static fn ($comment): int => $comment->id,
            $this->discussions->listForProject(2, 20),
        ));
        self::assertSame([$teamComment], array_map(
            static fn ($comment): int => $comment->id,
            $this->discussions->listForProject(4, 20),
        ));

        $this->db->exec('UPDATE projects SET owner_user_id = 4, owner_team_id = NULL WHERE id = 20');
        self::assertSame([$personalComment], array_map(
            static fn ($comment): int => $comment->id,
            $this->discussions->listForProject(4, 20),
        ));
        self::assertSame([], $this->discussions->listForProject(2, 20));
        self::assertFalse($this->discussions->deleteForProject(4, 20, $teamComment));
        self::assertTrue($this->discussions->deleteForProject(4, 20, $personalComment));
    }

    public function testPersonalHistoryIsScopedToOriginalOwnerAcrossTeamAndAnotherOwner(): void
    {
        $aRoot = $this->discussions->createForProject(4, 20, '<p>A root</p>');
        $aReply = $this->discussions->createForProject(4, 20, '<p>A reply</p>', $aRoot);
        $aTask = $this->discussions->createForTask(4, 200, '<p>A task note</p>');
        $aTaskReply = $this->discussions->createForTask(4, 200, '<p>A task reply</p>', $aTask);

        $this->db->exec("INSERT INTO team_members (team_id,user_id,role) VALUES (7,4,'lead'),(7,5,'lead')");
        $this->db->exec('UPDATE projects SET owner_user_id = NULL, owner_team_id = 7 WHERE id = 20');
        self::assertSame([], $this->discussions->listForProject(4, 20));
        self::assertSame([], $this->discussions->listForProject(5, 20));
        self::assertSame([], $this->discussions->listForTask(5, 200));
        $teamComment = $this->discussions->createForProject(5, 20, '<p>team history</p>');
        self::assertSame([$teamComment], array_map(
            static fn ($comment): int => $comment->id,
            $this->discussions->listForProject(4, 20),
        ));

        // A team lead B takes the project into personal ownership.
        $this->db->exec('UPDATE projects SET owner_user_id = 5, owner_team_id = NULL WHERE id = 20');
        self::assertSame([], $this->discussions->listForProject(5, 20));
        self::assertSame([], $this->discussions->listForTask(5, 200));
        self::assertSame([], $this->discussions->listTaskCommentsForProject(5, 20));
        self::assertNull($this->discussions->notificationContextForMember(5, $aRoot));
        self::assertNull($this->discussions->notificationContextForMember(5, $teamComment));

        $bRoot = $this->discussions->createForProject(5, 20, '<p>B root</p>');
        $bReply = $this->discussions->createForProject(5, 20, '<p>B reply</p>', $bRoot);
        $bTask = $this->discussions->createForTask(5, 200, '<p>B task note</p>');
        self::assertSame([$bRoot, $bReply], array_map(
            static fn ($comment): int => $comment->id,
            $this->discussions->listForProject(5, 20),
        ));
        self::assertSame([$bTask], array_map(
            static fn ($comment): int => $comment->id,
            $this->discussions->listForTask(5, 200),
        ));
        $bContext = $this->discussions->notificationContextForMember(5, $bRoot);
        self::assertNotNull($bContext);
        self::assertSame(5, $bContext['visibility_user_id']);
        self::assertNull($bContext['team_id']);

        self::assertFalse($this->discussions->updateForProject(5, 20, $aRoot, '<p>forged</p>'));
        self::assertFalse($this->discussions->deleteForProject(5, 20, $aReply));
        self::assertFalse($this->discussions->updateForTask(5, 200, $aTask, '<p>forged</p>'));
        self::assertFalse($this->discussions->deleteForTask(5, 200, $aTaskReply));
        foreach ([
            fn () => $this->discussions->createForProject(5, 20, '<p>bad reply</p>', $aRoot),
            fn () => $this->discussions->createForTask(5, 200, '<p>bad reply</p>', $aTask),
        ] as $attempt) {
            try {
                $attempt();
                self::fail('Reply to another owner history should be rejected.');
            } catch (DomainException $error) {
                self::assertSame('Reply target is unavailable.', $error->getMessage());
            }
        }

        // Returning to the team hides both personal histories and restores team history.
        $this->db->exec('UPDATE projects SET owner_user_id = NULL, owner_team_id = 7 WHERE id = 20');
        self::assertSame([$teamComment], array_map(
            static fn ($comment): int => $comment->id,
            $this->discussions->listForProject(4, 20),
        ));
        self::assertSame([], $this->discussions->listForTask(4, 200));

        // Returning to original owner A restores only A's history, never B's.
        $this->db->exec('UPDATE projects SET owner_user_id = 4, owner_team_id = NULL WHERE id = 20');
        self::assertSame([$aRoot, $aReply], array_map(
            static fn ($comment): int => $comment->id,
            $this->discussions->listForProject(4, 20),
        ));
        self::assertSame([$aTask, $aTaskReply], array_map(
            static fn ($comment): int => $comment->id,
            $this->discussions->listForTask(4, 200),
        ));
        self::assertSame([], $this->discussions->listForProject(5, 20));
        self::assertFalse($this->discussions->updateForProject(4, 20, $bRoot, '<p>forged</p>'));
        self::assertFalse($this->discussions->deleteForProject(4, 20, $bReply));
        self::assertFalse($this->discussions->deleteForTask(4, 200, $bTask));
        self::assertTrue($this->discussions->updateForProject(4, 20, $aRoot, '<p>A edited</p>'));
        $aContext = $this->discussions->notificationContextForMember(4, $aRoot);
        self::assertNotNull($aContext);
        self::assertSame(4, $aContext['visibility_user_id']);
        self::assertNull($this->discussions->notificationContextForMember(4, $bRoot));
        try {
            $this->discussions->createForProject(4, 20, '<p>A bad reply</p>', $bRoot);
            self::fail('Reply to another owner history should be rejected after return.');
        } catch (DomainException $error) {
            self::assertSame('Reply target is unavailable.', $error->getMessage());
        }

        // Repeating the ownership cycle keeps each owner's history isolated.
        $this->db->exec('UPDATE projects SET owner_user_id = NULL, owner_team_id = 7 WHERE id = 20');
        $this->db->exec('UPDATE projects SET owner_user_id = 5, owner_team_id = NULL WHERE id = 20');
        self::assertSame([$bRoot, $bReply], array_map(
            static fn ($comment): int => $comment->id,
            $this->discussions->listForProject(5, 20),
        ));
        self::assertSame([$bTask], array_map(
            static fn ($comment): int => $comment->id,
            $this->discussions->listForTask(5, 200),
        ));
        $this->db->exec('UPDATE projects SET owner_user_id = NULL, owner_team_id = 7 WHERE id = 20');
        $this->db->exec('UPDATE projects SET owner_user_id = 4, owner_team_id = NULL WHERE id = 20');
        self::assertSame([$aRoot, $aReply], array_map(
            static fn ($comment): int => $comment->id,
            $this->discussions->listForProject(4, 20),
        ));
        self::assertSame([$aTask, $aTaskReply], array_map(
            static fn ($comment): int => $comment->id,
            $this->discussions->listForTask(4, 200),
        ));
    }

    public function testRepliesAreLimitedToOneLevelAndSameContext(): void
    {
        $root = $this->discussions->createForProject(1, 10, '<p>Root</p>');
        $reply = $this->discussions->createForProject(2, 10, '<p>Reply</p>', $root);

        try {
            $this->discussions->createForProject(1, 10, '<p>Too deep</p>', $reply);
            self::fail('Reply to reply should be rejected.');
        } catch (DomainException $error) {
            self::assertSame('Replies can only be one level deep.', $error->getMessage());
        }

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Reply target is unavailable.');
        $this->discussions->createForTask(1, 100, '<p>Wrong context</p>', $root);
    }

    public function testAuthorEditsOwnCommentAndLeadCanModerateAnyComment(): void
    {
        $root = $this->discussions->createForProject(2, 10, '<p>Original</p>');
        self::assertFalse($this->discussions->updateForProject(1, 10, $root, '<p>Lead edit forbidden</p>'));
        self::assertTrue($this->discussions->updateForProject(2, 10, $root, '<p>Edited by author</p>'));
        self::assertStringContainsString('Edited by author', $this->discussions->listForProject(2, 10)[0]->bodyHtml);

        self::assertTrue($this->discussions->deleteForProject(1, 10, $root));
        $deleted = $this->discussions->listForProject(2, 10)[0];
        self::assertTrue($deleted->isDeleted());
        self::assertSame('', $deleted->bodyHtml);
    }

    public function testMemberCannotDeleteAnotherMembersCommentAndSoftDeleteKeepsReplies(): void
    {
        $root = $this->discussions->createForProject(1, 10, '<p>Lead root</p>');
        $reply = $this->discussions->createForProject(2, 10, '<p>Member reply</p>', $root);

        self::assertFalse($this->discussions->deleteForProject(2, 10, $root));
        self::assertTrue($this->discussions->deleteForProject(1, 10, $root));

        $comments = $this->discussions->listForProject(2, 10);
        self::assertCount(2, $comments);
        self::assertTrue($comments[0]->isDeleted());
        self::assertSame($reply, $comments[1]->id);
        self::assertFalse($comments[1]->isDeleted());
    }

    public function testTaskDiscussionKeepsOriginalTeamContextAfterMove(): void
    {
        $oldComment = $this->discussions->createForTask(2, 100, '<p>Before move</p>');
        self::assertCount(1, $this->discussions->listForTask(1, 100));
        self::assertSame('7', (string) $this->db->query(
            'SELECT team_id FROM discussion_comments WHERE id = ' . $oldComment
        )->fetchColumn());

        $this->db->exec('UPDATE tasks SET project_id = 30 WHERE id = 100');

        // The original Team 7 thread is no longer reachable through a task
        // that now belongs to Team 8, and it must not leak to Team 8 either.
        self::assertSame([], $this->discussions->listForTask(1, 100));
        self::assertSame([], $this->discussions->listForTask(2, 100));
        self::assertSame([], $this->discussions->listForTask(3, 100));

        $newComment = $this->discussions->createForTask(3, 100, '<p>After move</p>');
        self::assertSame('8', (string) $this->db->query(
            'SELECT team_id FROM discussion_comments WHERE id = ' . $newComment
        )->fetchColumn());
        self::assertSame([$newComment], array_map(
            static fn ($item): int => $item->id,
            $this->discussions->listForTask(3, 100),
        ));
    }

    public function testDeletingAuthorKeepsCommentAsHistoricalContext(): void
    {
        $commentId = $this->discussions->createForProject(2, 10, '<p>Keep me</p>');
        $this->db->exec('DELETE FROM users WHERE id = 2');

        $comment = $this->discussions->listForProject(1, 10)[0];
        self::assertSame($commentId, $comment->id);
        self::assertNull($comment->authorUserId);
        self::assertNull($comment->authorUsername);
    }

    public function testEmptySanitizedLikeBodyIsRejected(): void
    {
        $this->expectException(DomainException::class);
        $this->discussions->createForProject(1, 10, '<p>&nbsp;</p>');
    }
}
