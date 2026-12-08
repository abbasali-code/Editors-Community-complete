<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Env;
use App\Core\HttpException;
use PDO;
use PDOException;
use RuntimeException;

final class AuthService
{
    private const CONTACT_CHANNELS = ['phone', 'rubika', 'eitaa', 'telegram', 'email', 'other'];

    public function __construct(private readonly PDO $database)
    {
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function register(array $input): array
    {
        $username = strtolower($this->requiredString($input, 'username', 3, 40));
        if (!preg_match('/^[a-z0-9._-]+$/', $username)) {
            throw new HttpException(422, 'validation_error', 'نام کاربری فقط می‌تواند شامل حروف انگلیسی، عدد، نقطه، خط تیره و زیرخط باشد.', [
                'username' => 'invalid_format',
            ]);
        }

        $displayName = $this->requiredString($input, 'display_name', 2, 100);
        $password = $this->requiredString($input, 'password', 12, 200);
        $confirmation = $this->requiredString($input, 'password_confirmation', 12, 200);
        if (!hash_equals($password, $confirmation)) {
            throw new HttpException(422, 'validation_error', 'تکرار رمز عبور با رمز عبور یکسان نیست.', [
                'password_confirmation' => 'does_not_match',
            ]);
        }
        // PASSWORD_DEFAULT currently uses bcrypt, whose input is limited to 72 bytes.
        // Reject longer byte sequences instead of silently accepting a truncated password.
        if (strlen($password) > 72) {
            throw new HttpException(422, 'validation_error', 'رمز عبور بیش از حد طولانی است.', [
                'password' => 'too_long',
            ]);
        }

        $role = $input['role'] ?? null;
        if (!in_array($role, ['editor', 'employer'], true)) {
            throw new HttpException(422, 'validation_error', 'نوع حساب معتبر نیست.', [
                'role' => 'invalid_choice',
            ]);
        }

        $emailValue = $input['email'] ?? null;
        if ($emailValue !== null && !is_string($emailValue)) {
            throw new HttpException(422, 'validation_error', 'ایمیل معتبر نیست.', ['email' => 'invalid_type']);
        }
        $email = is_string($emailValue) ? trim($emailValue) : '';
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new HttpException(422, 'validation_error', 'ایمیل معتبر نیست.', [
                'email' => 'invalid_email',
            ]);
        }
        $email = $email === '' ? null : strtolower($email);

        $phoneValue = $input['phone'] ?? null;
        if ($phoneValue !== null && !is_string($phoneValue)) {
            throw new HttpException(422, 'validation_error', 'شماره تماس معتبر نیست.', ['phone' => 'invalid_type']);
        }
        $phone = is_string($phoneValue) ? trim($phoneValue) : '';
        $phone = $phone === '' ? null : $phone;
        if ($phone !== null && mb_strlen($phone) > 32) {
            throw new HttpException(422, 'validation_error', 'شماره تماس بیش از حد طولانی است.', [
                'phone' => 'too_long',
            ]);
        }

        $professionIds = $role === 'editor' ? $this->professionIds($input['professions'] ?? []) : [];
        $cityValue = $input['city'] ?? null;
        if ($cityValue !== null && !is_string($cityValue)) {
            throw new HttpException(422, 'validation_error', 'شهر معتبر نیست.', ['city' => 'invalid_type']);
        }
        $city = is_string($cityValue) ? trim($cityValue) : null;

        $employerFullName = null;
        $employerContactChannel = null;
        $employerContactValue = null;
        $employerDescription = null;

        if ($role === 'employer') {
            $employerFullName = $this->requiredString($input, 'full_name', 2, 120);
            $city = $this->requiredString($input, 'city', 2, 100);
            $employerContactValue = $this->requiredString($input, 'contact_value', 3, 190);
            $channelValue = $input['contact_channel'] ?? null;
            if (!is_string($channelValue) || !in_array($channelValue, self::CONTACT_CHANNELS, true)) {
                throw new HttpException(422, 'validation_error', 'روش ارتباطی معتبر نیست.', [
                    'contact_channel' => 'invalid_choice',
                ]);
            }
            $employerContactChannel = $channelValue;

            $descriptionValue = $input['description'] ?? null;
            if ($descriptionValue !== null && !is_string($descriptionValue)) {
                throw new HttpException(422, 'validation_error', 'توضیحات معتبر نیست.', ['description' => 'invalid_type']);
            }
            $employerDescription = is_string($descriptionValue) ? trim($descriptionValue) : null;
            if ($employerDescription !== null && mb_strlen($employerDescription) > 4000) {
                throw new HttpException(422, 'validation_error', 'توضیحات بیش از حد طولانی است.', ['description' => 'too_long']);
            }
        }

        $status = $role === 'editor' ? 'active' : 'pending';

        try {
            $this->database->beginTransaction();

            $statement = $this->database->prepare(
                'INSERT INTO users (username, display_name, email, phone, password_hash, role, status)
                 VALUES (:username, :display_name, :email, :phone, :password_hash, :role, :status)'
            );
            $statement->execute([
                'username' => $username,
                'display_name' => $displayName,
                'email' => $email,
                'phone' => $phone,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'role' => $role,
                'status' => $status,
            ]);

            $userId = (int) $this->database->lastInsertId();

            if ($role === 'editor') {
                $profile = $this->database->prepare(
                    'INSERT INTO editor_profiles (user_id, city) VALUES (:user_id, :city)'
                );
                $profile->execute(['user_id' => $userId, 'city' => $city]);

                if ($professionIds !== []) {
                    $insertProfession = $this->database->prepare(
                        'INSERT INTO user_professions (user_id, profession_id) VALUES (:user_id, :profession_id)'
                    );
                    foreach ($professionIds as $professionId) {
                        $insertProfession->execute([
                            'user_id' => $userId,
                            'profession_id' => $professionId,
                        ]);
                    }
                }
            } else {
                $profile = $this->database->prepare(
                    'INSERT INTO employer_profiles (user_id, city, contact_channel, contact_value)
                     VALUES (:user_id, :city, :contact_channel, :contact_value)'
                );
                $profile->execute([
                    'user_id' => $userId,
                    'city' => $city,
                    'contact_channel' => $employerContactChannel,
                    'contact_value' => $employerContactValue,
                ]);

                $application = $this->database->prepare(
                    'INSERT INTO employer_applications
                     (user_id, full_name, city, contact_channel, contact_value, description, status)
                     VALUES (:user_id, :full_name, :city, :contact_channel, :contact_value, :description, \'pending\')'
                );
                $application->execute([
                    'user_id' => $userId,
                    'full_name' => $employerFullName,
                    'city' => $city,
                    'contact_channel' => $employerContactChannel,
                    'contact_value' => $employerContactValue,
                    'description' => $employerDescription,
                ]);
            }

            $this->database->commit();

            $analytics = new AnalyticsService($this->database);
            $analytics->record('signup_completed', $userId, ['source' => $role]);
            if ($role === 'employer') {
                $analytics->record('employer_application_submitted', $userId, ['source' => 'signup']);
            }

            return [
                'id' => $userId,
                'username' => $username,
                'display_name' => $displayName,
                'role' => $role,
                'status' => $status,
            ];
        } catch (PDOException $exception) {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }

            if ($exception->getCode() === '23000') {
                throw new HttpException(409, 'account_already_exists', 'این نام کاربری یا ایمیل قبلاً استفاده شده است.');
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
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function login(array $input, string $remoteAddress): array
    {
        $identifierValue = $input['identifier'] ?? null;
        $passwordValue = $input['password'] ?? null;
        $identifier = is_string($identifierValue) ? trim($identifierValue) : '';
        $password = is_string($passwordValue) ? $passwordValue : '';

        if ($identifier === '' || $password === '' || mb_strlen($identifier) > 190) {
            throw new HttpException(422, 'validation_error', 'نام کاربری و رمز عبور الزامی است.');
        }

        $secret = (string) Env::get('APP_KEY', '');
        if (strlen($secret) < 32) {
            throw new RuntimeException('APP_KEY must contain at least 32 characters.');
        }

        $attemptKey = hash_hmac('sha256', mb_strtolower($identifier) . '|' . $remoteAddress, $secret);
        $this->database->exec(
            'DELETE FROM auth_login_attempts WHERE attempted_at < UTC_TIMESTAMP() - INTERVAL 1 DAY'
        );

        $count = $this->database->prepare(
            'SELECT COUNT(*) FROM auth_login_attempts
             WHERE attempt_key = :attempt_key
               AND attempted_at >= UTC_TIMESTAMP() - INTERVAL 15 MINUTE'
        );
        $count->execute(['attempt_key' => $attemptKey]);

        if ((int) $count->fetchColumn() >= 10) {
            throw new HttpException(429, 'too_many_attempts', 'تعداد تلاش‌های ورود بیش از حد مجاز است. کمی بعد دوباره تلاش کنید.');
        }

        $lookup = $this->database->prepare(
            'SELECT id, username, display_name, password_hash, role, status
             FROM users
             WHERE (username = :username OR email = :email) AND deleted_at IS NULL
             LIMIT 1'
        );
        $lookup->execute([
            'username' => $identifier,
            'email' => $identifier,
        ]);
        $user = $lookup->fetch();

        if (!is_array($user) || !password_verify($password, (string) $user['password_hash'])) {
            $record = $this->database->prepare(
                'INSERT INTO auth_login_attempts (attempt_key, attempted_at)
                 VALUES (:attempt_key, UTC_TIMESTAMP())'
            );
            $record->execute(['attempt_key' => $attemptKey]);

            throw new HttpException(401, 'invalid_credentials', 'اطلاعات ورود صحیح نیست.');
        }

        if ($user['status'] !== 'active') {
            throw new HttpException(
                403,
                $user['status'] === 'pending' ? 'account_pending' : 'account_unavailable',
                $user['status'] === 'pending'
                    ? 'درخواست حساب شما هنوز تأیید نشده است.'
                    : 'این حساب در حال حاضر امکان ورود ندارد.'
            );
        }

        $this->database->prepare('DELETE FROM auth_login_attempts WHERE attempt_key = :attempt_key')
            ->execute(['attempt_key' => $attemptKey]);

        session_regenerate_id(true);
        unset($_SESSION['_csrf_token']);
        $_SESSION['user_id'] = (int) $user['id'];

        $this->database->prepare('UPDATE users SET last_login_at = UTC_TIMESTAMP() WHERE id = :id')
            ->execute(['id' => (int) $user['id']]);

        return [
            'id' => (int) $user['id'],
            'username' => (string) $user['username'],
            'display_name' => (string) $user['display_name'],
            'role' => (string) $user['role'],
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    private function requiredString(array $input, string $key, int $minLength, int $maxLength): string
    {
        $value = isset($input[$key]) && is_string($input[$key]) ? trim($input[$key]) : '';

        if (mb_strlen($value) < $minLength || mb_strlen($value) > $maxLength) {
            throw new HttpException(422, 'validation_error', 'برخی از اطلاعات واردشده معتبر نیستند.', [
                $key => 'invalid_length',
            ]);
        }

        return $value;
    }

    /**
     * @param mixed $value
     * @return list<int>
     */
    private function professionIds(mixed $value): array
    {
        if (!is_array($value) || count($value) > 4) {
            throw new HttpException(422, 'validation_error', 'حداکثر می‌توانید چهار تخصص انتخاب کنید.', [
                'professions' => 'maximum_four',
            ]);
        }

        $ids = [];
        foreach ($value as $item) {
            $id = filter_var($item, FILTER_VALIDATE_INT);
            if ($id === false || $id < 1) {
                throw new HttpException(422, 'validation_error', 'شناسهٔ تخصص معتبر نیست.', [
                    'professions' => 'invalid_id',
                ]);
            }
            $ids[] = (int) $id;
        }

        $ids = array_values(array_unique($ids));
        if (count($ids) > 4) {
            throw new HttpException(422, 'validation_error', 'حداکثر می‌توانید چهار تخصص انتخاب کنید.', [
                'professions' => 'maximum_four',
            ]);
        }

        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $query = $this->database->prepare(
            "SELECT id FROM professions WHERE is_active = 1 AND id IN ($placeholders)"
        );
        $query->execute($ids);
        $available = array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN));

        if (count($available) !== count($ids)) {
            throw new HttpException(422, 'validation_error', 'یکی از تخصص‌های انتخاب‌شده فعال نیست.', [
                'professions' => 'unavailable_profession',
            ]);
        }

        return $ids;
    }
}
