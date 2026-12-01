<?php
declare(strict_types=1);

namespace Tms\Domain\Dashboard;

use PDO;

final class DashboardLayoutRepository
{
    public function __construct(private readonly PDO $db) {}

    /** @return array{bands:list<list<list<string>>>,hidden:list<string>} */
    public function getForUser(int $userId): array
    {
        $stmt = $this->db->prepare('SELECT layout_json FROM user_dashboard_layouts WHERE user_id = :user_id');
        $stmt->execute(['user_id' => $userId]);
        $raw = $stmt->fetchColumn();
        $data = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($data)
            ? DashboardLayout::normalize($data)
            : DashboardLayout::DEFAULTS;
    }

    /** @param array{bands:list<list<list<string>>>,hidden:list<string>} $layout */
    public function saveForUser(int $userId, array $layout): void
    {
        $sql = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? 'INSERT INTO user_dashboard_layouts (user_id, layout_json) VALUES (:user_id, :layout) ON CONFLICT(user_id) DO UPDATE SET layout_json = excluded.layout_json'
            : 'INSERT INTO user_dashboard_layouts (user_id, layout_json) VALUES (:user_id, :layout) ON DUPLICATE KEY UPDATE layout_json = VALUES(layout_json)';
        $this->db->prepare($sql)->execute([
            'user_id' => $userId,
            'layout' => json_encode(DashboardLayout::normalize($layout), JSON_THROW_ON_ERROR),
        ]);
    }

    public function resetForUser(int $userId): void
    {
        $this->db->prepare('DELETE FROM user_dashboard_layouts WHERE user_id = :user_id')->execute(['user_id' => $userId]);
    }
}
