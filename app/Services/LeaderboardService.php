<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\HttpException;
use PDO;

final class LeaderboardService
{
    public function __construct(private readonly PDO $database)
    {
    }

    /**
     * @return array{profession:array<string,mixed>,editors:list<array<string,mixed>>}
     */
    public function topEditors(string $professionSlug): array
    {
        if (!preg_match('/^[a-z0-9-]{2,60}$/', $professionSlug)) {
            throw new HttpException(422, 'invalid_profession', 'شناسهٔ تخصص معتبر نیست.');
        }

        $professionQuery = $this->database->prepare(
            'SELECT id, slug, title_fa, title_en
             FROM professions WHERE slug = :slug AND is_active = 1 LIMIT 1'
        );
        $professionQuery->execute(['slug' => $professionSlug]);
        $profession = $professionQuery->fetch();

        if (!is_array($profession)) {
            throw new HttpException(404, 'profession_not_found', 'تخصص موردنظر پیدا نشد.');
        }

        $statement = $this->database->prepare(
            'SELECT u.id, u.username, u.display_name,
                    ep.city, ep.is_available, ep.completed_projects,
                    ep.rating_average, ep.rating_count
             FROM users AS u
             INNER JOIN editor_profiles AS ep ON ep.user_id = u.id
             INNER JOIN user_professions AS up ON up.user_id = u.id
             WHERE up.profession_id = :profession_id
               AND u.role = \'editor\'
               AND u.status = \'active\'
               AND u.deleted_at IS NULL
             ORDER BY
               (ep.rating_average IS NULL) ASC,
               ep.rating_average DESC,
               ep.rating_count DESC,
               ep.completed_projects DESC,
               u.id ASC
             LIMIT 10'
        );
        $statement->execute(['profession_id' => (int) $profession['id']]);

        $editors = array_map(
            static fn (array $row): array => [
                'user_id' => (int) $row['id'],
                'username' => (string) $row['username'],
                'display_name' => (string) $row['display_name'],
                'city' => $row['city'],
                'is_available' => (bool) $row['is_available'],
                'completed_projects' => (int) $row['completed_projects'],
                'rating_average' => $row['rating_average'] === null ? null : (float) $row['rating_average'],
                'rating_count' => (int) $row['rating_count'],
            ],
            $statement->fetchAll()
        );

        return [
            'profession' => $profession,
            'editors' => $editors,
        ];
    }
}
