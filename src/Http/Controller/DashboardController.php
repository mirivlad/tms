<?php

declare(strict_types=1);

namespace Tms\Http\Controller;

use DateTimeImmutable;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use Tms\Application\DashboardTipProvider;
use Tms\Domain\Dashboard\DashboardLayout;
use Tms\Domain\Dashboard\DashboardLayoutRepository;
use Tms\Domain\Project\ProjectRepository;
use Tms\Domain\Status\StatusRecord;
use Tms\Domain\Status\StatusRepository;
use Tms\Domain\Task\TaskRecord;
use Tms\Domain\Task\TaskRepository;
use Tms\Domain\Team\TeamRepository;
use Tms\I18n\Translator;
use Tms\Security\SessionManager;

final class DashboardController
{
    public function __construct(
        private readonly Twig $view,
        private readonly SessionManager $sessions,
        private readonly TaskRepository $tasks,
        private readonly StatusRepository $statuses,
        private readonly ProjectRepository $projects,
        private readonly TeamRepository $teams,
        private readonly DashboardTipProvider $tips,
        private readonly Translator $translator,
        private readonly DashboardLayoutRepository $layouts,
    ) {
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $userId = $this->sessions->currentUserId() ?? 0;
        $tasks = $this->tasks->listForUser($userId);
        $statuses = $this->statuses->listAccessibleForUser($userId);
        $projects = $this->projects->listForUser($userId);
        $teams = $this->teams->listForUser($userId);

        $projectMap = [];
        $projectOpenCounts = [];
        $teamMap = [];
        $teamProjectCounts = [];
        $teamOpenCounts = [];
        foreach ($teams as $team) {
            $teamMap[$team->id] = $team;
            $teamProjectCounts[$team->id] = 0;
            $teamOpenCounts[$team->id] = 0;
        }
        foreach ($projects as $project) {
            $projectMap[$project->id] = $project;
            $projectOpenCounts[$project->id] = 0;
            if ($project->ownerTeamId !== null && isset($teamProjectCounts[$project->ownerTeamId])) {
                ++$teamProjectCounts[$project->ownerTeamId];
            }
        }

        $completionIds = [];
        $statusMap = [];
        $statusCounts = [];
        foreach ($statuses as $status) {
            $statusMap[$status->id] = $status;
            $statusCounts[$status->id] = 0;
            if ($status->isCompletion) {
                $completionIds[$status->id] = true;
            }
        }

        $now = new DateTimeImmutable();
        $today = $now->setTime(0, 0);
        $tomorrow = $today->modify('+1 day');
        $weekEnd = $today->modify('+8 days');
        $staleCutoff = $now->modify('-5 days');

        $openTasks = [];
        $urgent = 0;
        $todayCount = 0;
        $weekCount = 0;
        $overdue = 0;
        $stuckTasks = [];
        $nextTasks = [];
        $overdueTasks = [];
        $openProjectTasks = 0;
        $openUnassignedTasks = 0;

        foreach ($tasks as $task) {
            if ($this->isCompleted($task, $completionIds)) {
                continue;
            }

            $openTasks[] = $task;
            if ($task->projectId !== null && isset($projectMap[$task->projectId])) {
                ++$projectOpenCounts[$task->projectId];
                ++$openProjectTasks;
                $ownerTeamId = $projectMap[$task->projectId]->ownerTeamId;
                if ($ownerTeamId !== null && isset($teamOpenCounts[$ownerTeamId])) {
                    ++$teamOpenCounts[$ownerTeamId];
                }
            } else {
                ++$openUnassignedTasks;
            }
            if ($task->priority === 3) {
                ++$urgent;
            }
            if ($task->statusId !== null && array_key_exists($task->statusId, $statusCounts)) {
                ++$statusCounts[$task->statusId];
            }

            if ($task->deadline !== null) {
                $deadline = new DateTimeImmutable($task->deadline);
                if ($deadline < $now) {
                    ++$overdue;
                    $overdueTasks[] = $task;
                } else {
                    $nextTasks[] = $task;
                }
                if ($deadline >= $today && $deadline < $tomorrow) {
                    ++$todayCount;
                } elseif ($deadline >= $tomorrow && $deadline < $weekEnd) {
                    ++$weekCount;
                }
            }

            if (new DateTimeImmutable($task->updatedAt) < $staleCutoff) {
                $stuckTasks[] = $task;
            }
        }

        usort($stuckTasks, static fn (TaskRecord $a, TaskRecord $b): int => strcmp($a->updatedAt, $b->updatedAt));
        $statusBreakdown = $this->statusBreakdown($statuses, $statusCounts);
        $unclassified = count($openTasks) - array_sum($statusCounts);
        if ($unclassified > 0) {
            $statusBreakdown[] = [
                'id' => 0,
                'name' => $this->translator->trans('task.no_status'),
                'color' => '#64748b',
                'count' => $unclassified,
                'members' => [],
            ];
        }
        $byDeadline = static fn (TaskRecord $a, TaskRecord $b): int => strcmp((string) $a->deadline, (string) $b->deadline) ?: ($b->priority <=> $a->priority) ?: ($a->id <=> $b->id);
        usort($nextTasks, $byDeadline);
        usort($overdueTasks, $byDeadline);

        $projectSummaries = [];
        foreach ($projects as $project) {
            if ($project->lifecycleStatus === 'archived') {
                continue;
            }
            $projectSummaries[] = [
                'id' => $project->id,
                'name' => $project->name,
                'lifecycle_status' => $project->lifecycleStatus,
                'open_tasks' => $projectOpenCounts[$project->id] ?? 0,
                'team_name' => $project->ownerTeamId === null
                    ? null
                    : ($teamMap[$project->ownerTeamId]->name ?? null),
            ];
            if (count($projectSummaries) >= 6) {
                break;
            }
        }

        $teamSummaries = [];
        foreach ($teams as $team) {
            $teamSummaries[] = [
                'id' => $team->id,
                'name' => $team->name,
                'projects' => $teamProjectCounts[$team->id] ?? 0,
                'open_tasks' => $teamOpenCounts[$team->id] ?? 0,
            ];
            if (count($teamSummaries) >= 6) {
                break;
            }
        }

        $layout = $this->layouts->getForUser($userId);
        return $this->view->render($response, 'dashboard.twig', [
            'widget_layout' => $layout,
            'csrf_token' => $this->csrfToken($request),
            'username' => $this->sessions->currentUsername(),
            'open_tasks' => count($openTasks),
            'today_tasks' => $todayCount,
            'week_tasks' => $weekCount,
            'urgent_tasks' => $urgent,
            'overdue_tasks' => $overdue,
            'today_date' => $today->format('Y-m-d'),
            'tomorrow_date' => $tomorrow->format('Y-m-d'),
            'week_end_date' => $weekEnd->modify('-1 day')->format('Y-m-d'),
            'next_tasks' => array_slice($nextTasks, 0, 8),
            'overdue_task_list' => array_slice($overdueTasks, 0, 8),
            'project_map' => $projectMap,
            'stuck_tasks' => array_slice($stuckTasks, 0, 8),
            'status_breakdown' => $statusBreakdown,
            'status_chart_gradient' => $this->statusChartGradient($statusBreakdown),
            'status_map' => $statusMap,
            'priority_labels' => $this->priorityLabels(),
            'projects_count' => count($projects),
            'teams_count' => count($teams),
            'open_project_tasks' => $openProjectTasks,
            'open_unassigned_tasks' => $openUnassignedTasks,
            'project_summaries' => $projectSummaries,
            'team_summaries' => $teamSummaries,
            'tip' => $this->tips->forDay($this->translator->locale(), $userId, $now),
        ]);
    }

    public function saveLayout(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $userId = $this->sessions->currentUserId() ?? 0;
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        if (($body['action'] ?? '') === 'reset') {
            $this->layouts->resetForUser($userId);
        } else {
            $raw = $body['layout'] ?? null;
            $data = is_string($raw) && strlen($raw) <= 8192 ? json_decode($raw, true) : null;
            if (!is_array($data) || !is_array($data['bands'] ?? $data['rows'] ?? null) || !is_array($data['hidden'] ?? null)) {
                return $response->withStatus(422);
            }
            $this->layouts->saveForUser($userId, DashboardLayout::normalize($data));
        }
        return $response->withHeader('Location', '/dashboard')->withStatus(303);
    }

    /** @param array<int, true> $completionIds */
    private function isCompleted(TaskRecord $task, array $completionIds): bool
    {
        return $task->statusId !== null && isset($completionIds[$task->statusId]);
    }

    /**
     * @param list<StatusRecord> $statuses
     * @param array<int, int> $counts
     * @return list<array{id: int, name: string, color: string, count: int, members: list<array{id: int, project_id: ?int, count: int}>}>
     */
    private function statusBreakdown(array $statuses, array $counts): array
    {
        $result = [];
        foreach ($statuses as $status) {
            $count = $counts[$status->id] ?? 0;
            if ($count < 1) {
                continue;
            }
            // Copies of the same status may be independently renamed or repurposed.
            // Keep unrelated statuses and renamed copies separate.
            $key = serialize([$status->sourceStatusId ?? $status->id, $status->name, $status->isCompletion]);
            if (!isset($result[$key])) {
                $result[$key] = [
                    'id' => $status->id,
                    'name' => $this->translator->statusLabel($status),
                    'color' => $status->color,
                    'count' => 0,
                    'members' => [],
                ];
            }
            $result[$key]['count'] += $count;
            $result[$key]['members'][] = ['id' => $status->id, 'project_id' => $status->projectId, 'count' => $count];
        }
        return array_values($result);
    }

    /** @param list<array{id: int, name: string, color: string, count: int}> $breakdown */
    private function statusChartGradient(array $breakdown): string
    {
        $total = array_sum(array_column($breakdown, 'count'));
        if ($total < 1) {
            return '#252c35 0 100%';
        }

        $segments = [];
        $start = 0.0;
        foreach ($breakdown as $item) {
            $end = $start + ($item['count'] / $total * 100);
            $segments[] = sprintf('%s %.4F%% %.4F%%', $item['color'], $start, $end);
            $start = $end;
        }
        return implode(', ', $segments);
    }

    /** @return array<int, string> */
    private function priorityLabels(): array
    {
        return [
            0 => $this->translator->trans('priority.low'),
            1 => $this->translator->trans('priority.medium'),
            2 => $this->translator->trans('priority.high'),
            3 => $this->translator->trans('priority.urgent'),
        ];
    }

    private function csrfToken(ServerRequestInterface $request): string
    {
        $token = $request->getAttribute('csrf_token');
        return is_string($token) ? $token : '';
    }
}
