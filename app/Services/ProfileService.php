<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\HttpException;
use PDO;
use PDOException;

final class ProfileService
{
    public function __construct(private readonly PDO $database)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function show(int $userId): array
    {
        $statement = $this->database->prepare(
            'SELECT id, username, display_name, email, phone, role, status, created_at
             FROM users
             WHERE id = :id AND deleted_at IS NULL
             LIMIT 1'
        );
        $statement->execute(['id' => $userId]);
        $user = $statement->fetch();

        if (!is_array($user)) {
            throw new HttpException(404, 'user_not_found', 'حساب کاربری پیدا نشد.');
        }

        $profile = [];
        if ($user['role'] === 'editor') {
            $profileQuery = $this->database->prepare(
                'SELECT bio, city, avatar_media_id, is_available, completed_projects,
                        rating_average, rating_count
                 FROM editor_profiles WHERE user_id = :user_id'
            );
            $profileQuery->execute(['user_id' => $userId]);
            $profile = $profileQuery->fetch() ?: [];

            $professions = $this->database->prepare(
                'SELECT p.id, p.slug, p.title_fa, p.title_en
                 FROM user_professions AS up
                 INNER JOIN professions AS p ON p.id = up.profession_id
                 WHERE up.user_id = :user_id
                 ORDER BY p.sort_order ASC'
            );
            $professions->execute(['user_id' => $userId]);
            $profile['professions'] = $professions->fetchAll();
        } elseif ($user['role'] === 'employer') {
            $profileQuery = $this->database->prepare(
                'SELECT organization_name, city, contact_channel, contact_value, website_url
                 FROM employer_profiles WHERE user_id = :user_id'
            );
            $profileQuery->execute(['user_id' => $userId]);
            $profile = $profileQuery->fetch() ?: [];
        }

        return [
            'user' => [
                'id' => (int) $user['id'],
                'username' => (string) $user['username'],
                'display_name' => (string) $user['display_name'],
                'email' => $user['email'],
                'phone' => $user['phone'],
                'role' => (string) $user['role'],
                'status' => (string) $user['status'],
                'created_at' => $user['created_at'],
            ],
            'profile' => $profile,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function update(int $userId, array $input): array
    {
        $displayName = $this->requiredString($input, 'display_name', 2, 100);
        $emailProvided = array_key_exists('email', $input);
        $email = $input['email'] ?? null;
        $phoneProvided = array_key_exists('phone', $input);
        $phone = $input['phone'] ?? null;

        if ($email !== null && !is_string($email)) {
            throw new HttpException(422, 'validation_error', 'ایمیل معتبر نیست.');
        }
        if ($phone !== null && !is_string($phone)) {
            throw new HttpException(422, 'validation_error', 'شماره تماس معتبر نیست.');
        }

        $email = is_string($email) ? strtolower(trim($email)) : null;
        if ($email === '') {
            $email = null;
        }
        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new HttpException(422, 'validation_error', 'ایمیل معتبر نیست.', [
                'email' => 'invalid_email',
            ]);
        }

        $phone = is_string($phone) ? trim($phone) : null;
        if ($phone === '') {
            $phone = null;
        }
        if ($phone !== null && mb_strlen($phone) > 32) {
            throw new HttpException(422, 'validation_error', 'شماره تماس بیش از حد طولانی است.');
        }

        try {
            $this->database->beginTransaction();

            $roleQuery = $this->database->prepare(
                'SELECT role, email, phone
                 FROM users
                 WHERE id = :id AND status = \'active\' AND deleted_at IS NULL
                 FOR UPDATE'
            );
            $roleQuery->execute(['id' => $userId]);
            $userRow = $roleQuery->fetch();

            if (!is_array($userRow)) {
                throw new HttpException(404, 'user_not_found', 'حساب کاربری پیدا نشد.');
            }

            $role = (string) $userRow['role'];
            if (!$emailProvided) {
                $email = $userRow['email'];
            } elseif ($email !== $userRow['email']) {
                throw new HttpException(409, 'email_change_requires_verification', 'تغییر ایمیل تا زمان فعال‌شدن فرایند تأیید ایمیل در دسترس نیست.');
            }

            if (!$phoneProvided) {
                $phone = $userRow['phone'];
            }

            $userUpdate = $this->database->prepare(
                'UPDATE users
                 SET display_name = :display_name, email = :email, phone = :phone
                 WHERE id = :id'
            );
            $userUpdate->execute([
                'display_name' => $displayName,
                'email' => $email,
                'phone' => $phone,
                'id' => $userId,
            ]);

            if ($role === 'editor') {
                $bio = $input['bio'] ?? null;
                $city = $input['city'] ?? null;
                $available = $input['is_available'] ?? null;

                if ($bio !== null && !is_string($bio)) {
                    throw new HttpException(422, 'validation_error', 'معرفی کوتاه معتبر نیست.');
                }
                if ($city !== null && !is_string($city)) {
                    throw new HttpException(422, 'validation_error', 'شهر معتبر نیست.');
                }
                if ($available !== null && !is_bool($available)) {
                    throw new HttpException(422, 'validation_error', 'وضعیت همکاری معتبر نیست.');
                }

                $bio = is_string($bio) ? trim($bio) : null;
                $city = is_string($city) ? trim($city) : null;
                if ($bio !== null && mb_strlen($bio) > 3000) {
                    throw new HttpException(422, 'validation_error', 'معرفی کوتاه بیش از حد طولانی است.');
                }
                if ($city !== null && mb_strlen($city) > 100) {
                    throw new HttpException(422, 'validation_error', 'نام شهر بیش از حد طولانی است.');
                }

                $profileUpdate = $this->database->prepare(
                    'UPDATE editor_profiles
                     SET bio = COALESCE(:bio, bio),
                         city = COALESCE(:city, city),
                         is_available = COALESCE(:is_available, is_available)
                     WHERE user_id = :user_id'
                );
                $profileUpdate->execute([
                    'bio' => $bio,
                    'city' => $city,
                    'is_available' => $available === null ? null : ($available ? 1 : 0),
                    'user_id' => $userId,
                ]);
            } elseif ($role === 'employer') {
                $organization = $input['organization_name'] ?? null;
                $city = $input['city'] ?? null;
                $contactChannel = $input['contact_channel'] ?? null;
                $contactValue = $input['contact_value'] ?? null;
                $website = $input['website_url'] ?? null;

                foreach ([$organization, $city, $contactChannel, $contactValue, $website] as $value) {
                    if ($value !== null && !is_string($value)) {
                        throw new HttpException(422, 'validation_error', 'اطلاعات پروفایل کارفرما معتبر نیست.');
                    }
                }

                $organization = is_string($organization) ? trim($organization) : null;
                $city = is_string($city) ? trim($city) : null;
                $contactValue = is_string($contactValue) ? trim($contactValue) : null;
                $website = is_string($website) ? trim($website) : null;

                $allowedChannels = ['phone', 'rubika', 'eitaa', 'telegram', 'email', 'other'];
                if ($contactChannel !== null && !in_array($contactChannel, $allowedChannels, true)) {
                    throw new HttpException(422, 'validation_error', 'روش ارتباطی معتبر نیست.');
                }
                if ($website !== null && $website !== '' && filter_var($website, FILTER_VALIDATE_URL) === false) {
                    throw new HttpException(422, 'validation_error', 'آدرس وب‌سایت معتبر نیست.');
                }

                $profileUpdate = $this->database->prepare(
                    'UPDATE employer_profiles
                     SET organization_name = COALESCE(:organization_name, organization_name),
                         city = COALESCE(:city, city),
                         contact_channel = COALESCE(:contact_channel, contact_channel),
                         contact_value = COALESCE(:contact_value, contact_value),
                         website_url = COALESCE(:website_url, website_url)
                     WHERE user_id = :user_id'
                );
                $profileUpdate->execute([
                    'organization_name' => $organization,
                    'city' => $city,
                    'contact_channel' => $contactChannel,
                    'contact_value' => $contactValue,
                    'website_url' => $website === '' ? null : $website,
                    'user_id' => $userId,
                ]);
            }

            $this->database->commit();

            return $this->show($userId);
        } catch (PDOException $exception) {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }
            if ($exception->getCode() === '23000') {
                throw new HttpException(409, 'contact_already_used', 'این ایمیل یا اطلاعات تماس قبلاً ثبت شده است.');
            }
            throw $exception;
        } catch (\Throwable $exception) {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * @param mixed $value
     * @return list<int>
     */
    public function updateProfessions(int $editorId, mixed $value): array
    {
        if (!is_array($value) || count($value) > 4) {
            throw new HttpException(422, 'validation_error', 'حداکثر می‌توانید چهار تخصص انتخاب کنید.');
        }

        $ids = [];
        foreach ($value as $item) {
            $id = filter_var($item, FILTER_VALIDATE_INT);
            if ($id === false || $id < 1) {
                throw new HttpException(422, 'validation_error', 'شناسهٔ تخصص معتبر نیست.');
            }
            $ids[] = (int) $id;
        }
        $ids = array_values(array_unique($ids));

        if (count($ids) !== count($value)) {
            throw new HttpException(422, 'validation_error', 'تخصص تکراری یا نامعتبر است.');
        }

        try {
            $this->database->beginTransaction();

            $userQuery = $this->database->prepare(
                'SELECT id FROM users
                 WHERE id = :id AND role = \'editor\' AND status = \'active\'
                   AND deleted_at IS NULL
                 FOR UPDATE'
            );
            $userQuery->execute(['id' => $editorId]);

            if ($userQuery->fetchColumn() === false) {
                throw new HttpException(403, 'editor_required', 'فقط ادیتور فعال می‌تواند تخصص‌های خود را تغییر دهد.');
            }

            if ($ids !== []) {
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $activeQuery = $this->database->prepare(
                    "SELECT id FROM professions WHERE is_active = 1 AND id IN ($placeholders)"
                );
                $activeQuery->execute($ids);

                if (count($activeQuery->fetchAll(PDO::FETCH_COLUMN)) !== count($ids)) {
                    throw new HttpException(422, 'validation_error', 'یکی از تخصص‌های انتخاب‌شده فعال نیست.');
                }
            }

            $this->database->prepare('DELETE FROM user_professions WHERE user_id = :user_id')
                ->execute(['user_id' => $editorId]);

            if ($ids !== []) {
                $insert = $this->database->prepare(
                    'INSERT INTO user_professions (user_id, profession_id)
                     VALUES (:user_id, :profession_id)'
                );
                foreach ($ids as $professionId) {
                    $insert->execute([
                        'user_id' => $editorId,
                        'profession_id' => $professionId,
                    ]);
                }
            }

            $this->database->commit();

            return $ids;
        } catch (\Throwable $exception) {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * @param array<string, mixed> $input
     */
    private function requiredString(array $input, string $key, int $minLength, int $maxLength): string
    {
        $value = isset($input[$key]) && is_string($input[$key]) ? trim($input[$key]) : '';

        if (mb_strlen($value) < $minLength || mb_strlen($value) > $maxLength) {
            throw new HttpException(422, 'validation_error', 'اطلاعات پروفایل معتبر نیست.', [
                $key => 'invalid_length',
            ]);
        }

        return $value;
    }
}
