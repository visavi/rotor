<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\EmailChange;
use App\Models\PasswordReset;
use App\Models\User;
use App\Support\Registry;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Intervention\Gif\Builder as GifBuilder;
use Intervention\Image\Format;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;

/**
 * Регистрация и доступы аккаунта
 *
 * Письма и сохранение одни на сайт и API. Правила — в App\Http\Requests\User,
 * тоже общие: разойдись они, требования к паролю в приложении отличались бы от сайта
 */
class UserService
{
    /** Сторона аватара, меньшее фото не растягивается: на странице до 64px, запас под плотные экраны */
    private const int AVATAR_SIZE = 128;

    /** Вес анимированного аватара: в тяжёлом пропускается часть кадров, на странице их бывают десятки */
    public const int AVATAR_ANIMATED_MAX = 500 * 1024;

    /** На маленькой картинке разница с 256 не видна, а gif почти вдвое легче */
    private const int AVATAR_ANIMATED_COLORS = 64;

    /** Поле почты при регистрации не показывается */
    public const string EMAIL_HIDDEN = 'hidden';

    /** Почту можно не указывать */
    public const string EMAIL_OPTIONAL = 'optional';

    /** Почта обязательна */
    public const string EMAIL_REQUIRED = 'required';

    /** Почта обязательна, аккаунт ждёт подтверждения по письму */
    public const string EMAIL_CONFIRM = 'confirm';

    public function __construct(
        private readonly MailService $mail,
        private readonly ImageManager $imageManager,
    ) {
        //
    }

    /**
     * Режим почты при регистрации
     */
    public static function emailMode(): string
    {
        $mode = (string) setting('email_mode');
        $modes = [self::EMAIL_HIDDEN, self::EMAIL_OPTIONAL, self::EMAIL_REQUIRED, self::EMAIL_CONFIRM];

        // Неизвестное значение считаем обязательной почтой — безопасный дефолт
        return in_array($mode, $modes, true) ? $mode : self::EMAIL_REQUIRED;
    }

    /**
     * Поле почты скрыто, аккаунт заводится без адреса
     */
    public static function isEmailHidden(): bool
    {
        return self::emailMode() === self::EMAIL_HIDDEN;
    }

    /**
     * Почта обязательна: подтверждение без адреса невозможно, поэтому входит сюда же
     */
    public static function isEmailRequired(): bool
    {
        return in_array(self::emailMode(), [self::EMAIL_REQUIRED, self::EMAIL_CONFIRM], true);
    }

    /**
     * Регистрацию нужно подтвердить письмом
     */
    public static function isEmailConfirm(): bool
    {
        return self::emailMode() === self::EMAIL_CONFIRM;
    }

    /**
     * Создание аккаунта с приветственным сообщением, письмом и полями модулей
     *
     * Хуки onRegisterSave здесь, а не в контроллерах: любая точка регистрации их не потеряет
     */
    public function register(string $login, string $password, string $email, Request $request): User
    {
        // Ссылка подтверждения ведёт на сайт: письмо открывают в браузере, а не в приложении
        $confirmToken = self::isEmailConfirm() ? Str::random(32) : null;
        $confirmUrl = $confirmToken ? $this->siteUrl('confirm', $confirmToken) : null;

        // Пустую строку в email хранить нельзя: уникальный индекс пропускает только NULL
        $user = User::query()->create([
            'login'         => $login,
            'password'      => Hash::make($password),
            'email'         => $email ?: null,
            'level'         => self::isEmailConfirm() ? User::PENDED : User::USER,
            'themes'        => setting('themes'),
            'point'         => 0,
            'language'      => setting('language'),
            'money'         => setting('registermoney'),
            'subscribe'     => Str::random(32),
            'confirm_token' => $confirmToken,
            'updated_at'    => now(),
        ]);

        $user->sendMessage(null, textNotice('register', ['username' => $login]));

        if ($email !== '') {
            $this->mail->queue('mailer.register', [
                'to'         => $email,
                'subject'    => 'Регистрация на ' . setting('title'),
                'login'      => $login,
                'password'   => $password,
                'confirmUrl' => $confirmUrl,
            ]);
        }

        foreach (Registry::$onRegisterSave as $handler) {
            $handler($user, $request);
        }

        return $user;
    }

    /**
     * Повторное письмо подтверждения регистрации, адрес можно сменить
     */
    public function resendConfirmation(User $user, string $email): void
    {
        $token = Str::random(32);

        $user->update([
            'email'         => $email,
            'confirm_token' => $token,
        ]);

        $this->mail->queue('mailer.register', [
            'to'         => $email,
            'subject'    => 'Регистрация на ' . setting('title'),
            'login'      => $user->login,
            'password'   => '*****',
            'confirmUrl' => $this->siteUrl('confirm', $token),
        ]);
    }

    /**
     * Сохранение профиля с полями модулей
     *
     * @param array<string, mixed> $data
     */
    public function saveProfile(User $user, array $data, Request $request): void
    {
        $user->update($data);

        foreach (Registry::$onProfileSave as $handler) {
            $handler($user, $request);
        }
    }

    /**
     * Сохранение настроек с полями модулей
     *
     * @param array<string, mixed> $data
     */
    public function saveSettings(User $user, array $data, Request $request): void
    {
        $user->update($data);

        foreach (Registry::$onSettingsSave as $handler) {
            $handler($user, $request);
        }
    }

    /**
     * Смена пароля с уведомлением на почту, API-токен меняется вместе с ним
     */
    public function changePassword(User $user, string $password): void
    {
        $user->setPassword($password);

        if ($user->email) {
            $this->mail->queue('mailer.change_password', [
                'to'       => $user->email,
                'subject'  => 'Изменение пароля на ' . setting('title'),
                'username' => $user->getName(),
                'password' => $password,
            ]);
        }
    }

    /**
     * Загрузка фото профиля: старое фото удаляется
     *
     * @param array{x?: int|string|null, y?: int|string|null, size?: int|string|null, rotate?: int|string|null} $crop область аватара
     */
    public function savePhoto(User $user, UploadedFile $photo, array $crop = []): void
    {
        [$extension, $data] = $this->makeAvatar($photo, $crop);

        // Каталог не хранится в репозитории, сам он не создаётся
        $avatarPath = $user->uploadAvatarPath . '/' . uniqueName($extension);
        File::ensureDirectoryExists(public_path($user->uploadAvatarPath));
        File::put(public_path($avatarPath), $data);

        $file = $user->uploadFile($photo, false);

        // Старые файлы — в последнюю очередь: на битой картинке пользователь остался бы без фото
        $this->deletePhotoFiles($user);

        $user->update([
            'picture' => $file['path'],
            'avatar'  => $avatarPath,
        ]);
    }

    /**
     * Удаление фото профиля и аватара
     */
    public function deletePhoto(User $user): void
    {
        $this->deletePhotoFiles($user);

        $user->update(['picture' => null, 'avatar' => null]);
    }

    /**
     * Есть ли незавершённая заявка на смену почты
     */
    public function hasPendingEmailChange(User $user): bool
    {
        EmailChange::query()
            ->where('created_at', '<', now()->subHour())
            ->delete();

        return EmailChange::query()->where('user_id', $user->id)->exists();
    }

    /**
     * Заявка на смену почты, подтверждение уходит письмом
     */
    public function requestEmailChange(User $user, string $email): void
    {
        $token = Str::random(32);

        $this->mail->queue('mailer.change_mail', [
            'to'        => $email,
            'subject'   => 'Изменение email на ' . setting('title'),
            'username'  => $user->getName(),
            'changeUrl' => $this->siteUrl('accounts.edit-mail', $token),
        ]);

        EmailChange::query()->create([
            'user_id'    => $user->id,
            'email'      => $email,
            'token'      => $token,
            'created_at' => now(),
        ]);
    }

    /**
     * Заявка на восстановление пароля, ссылка уходит письмом
     */
    public function requestRecovery(User $user): void
    {
        $token = Str::random(32);

        PasswordReset::query()->create([
            'email'      => $user->email,
            'token'      => $token,
            'created_at' => now(),
        ]);

        $this->mail->queue('mailer.recovery', [
            'to'       => $user->email,
            'subject'  => 'Восстановление пароля на ' . setting('title'),
            'username' => $user->getName(),
            'resetUrl' => $this->siteUrl('restore', $token),
        ]);
    }

    /**
     * Есть ли незавершённая заявка на восстановление
     */
    public function hasPendingRecovery(User $user): bool
    {
        PasswordReset::query()
            ->where('created_at', '<', now()->subHour())
            ->delete();

        return PasswordReset::query()->where('email', $user->email)->exists();
    }

    /**
     * Ссылка с токеном для письма
     *
     * Домен из APP_URL, а не из запроса: route() берёт его из заголовка Host,
     * и гость мог прислать жертве письмо сайта со ссылкой на свой домен.
     * APP_URL=http://localhost из .env.example — адрес не задан: ссылка на него никуда
     * не ведёт, поэтому остаётся домен запроса, а админка просит заполнить настройку
     */
    private function siteUrl(string $route, string $token): string
    {
        if (in_array(parse_url((string) config('app.url'), PHP_URL_HOST), ['localhost', '127.0.0.1', null, false], true)) {
            return route($route, ['token' => $token]);
        }

        return rtrim((string) config('app.url'), '/') . route($route, ['token' => $token], false);
    }

    /**
     * Вырезает аватар из фото: без области — середину
     *
     * @param array<string, int|string|null> $crop
     *
     * @return array{string, string} расширение и содержимое файла
     */
    private function makeAvatar(UploadedFile $photo, array $crop): array
    {
        $manager = setting('avatar_animated')
            ? $this->imageManager
            : new ImageManager(config('image.driver'), decodeAnimation: false);

        $image = $manager->decode($photo);

        if ($rotate = (int) ($crop['rotate'] ?? 0)) {
            $image->rotate($rotate);
        }

        if ($size = (int) ($crop['size'] ?? 0)) {
            // Область могла выйти за край: пустое место залилось бы фоном
            $size = min($size, $image->width(), $image->height());
            $x = min((int) ($crop['x'] ?? 0), $image->width() - $size);
            $y = min((int) ($crop['y'] ?? 0), $image->height() - $size);
            $image->crop($size, $size, $x, $y);
        }

        $image->coverDown(self::AVATAR_SIZE, self::AVATAR_SIZE);

        return $image->isAnimated()
            ? ['gif', $this->encodeAnimatedAvatar($image)]
            : ['png', (string) $image->encodeUsingFormat(Format::PNG)];
    }

    /**
     * Если кадры вместе тяжелее лимита, остаётся каждый второй, третий и так далее.
     * Он показывается и за пропущенные, поэтому скорость анимации прежняя
     */
    private function encodeAnimatedAvatar(ImageInterface $image): string
    {
        $frames = [];
        $size = 0;

        foreach ($image as $frame) {
            $data = (string) $frame->toImage($image->driver())
                // Без прозрачного фона прозрачные места стали бы белыми
                ->reduceColors(self::AVATAR_ANIMATED_COLORS, 'ffffff00')
                ->encodeUsingFormat(Format::GIF);

            // Задержку до 0,01 с браузеры показывают как 0,1: сложенные как есть, такие кадры ускорились бы
            $frames[] = ['data' => $data, 'delay' => $frame->delay() < 0.02 ? 0.1 : $frame->delay()];
            $size += strlen($data);
        }

        $step = max(1, (int) ceil($size / self::AVATAR_ANIMATED_MAX));
        $gif = GifBuilder::canvas($image->width(), $image->height());

        foreach (array_chunk($frames, $step) as $group) {
            $gif->addFrame($group[0]['data'], array_sum(array_column($group, 'delay')));
        }

        return $gif->setLoops($image->loops())->encode();
    }

    /**
     * Удаляет файлы фото и аватара, запись пользователя не трогает
     */
    private function deletePhotoFiles(User $user): void
    {
        if ($user->picture) {
            File::delete(public_path($user->picture));
        }

        if ($user->avatar) {
            File::delete(public_path($user->avatar));
        }
    }
}
