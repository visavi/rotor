<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Dialogue;
use App\Models\File;
use App\Models\Message;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * Поиск по личным сообщениям и файлы диалога
 *
 * Всё берётся через dialogues — личную копию переписки: чужие и удалённые
 * у себя сообщения сюда не попадают
 */
class DialogueService
{
    public const int MIN_LENGTH = 2;

    public const int FILES_PER_PAGE = 30;

    private const int EXCERPT_LENGTH = 250;

    /**
     * Слова запроса, пустой массив — искать нечего
     *
     * @return array<int, string>
     */
    public static function words(string $query): array
    {
        // Битая кодировка в адресе: искать нечего, а preg_* на ней падает
        if (! mb_check_encoding($query, 'UTF-8')) {
            return [];
        }

        $query = Str::squish(mb_substr($query, 0, SearchService::MAX_LENGTH));

        return mb_strlen($query) < self::MIN_LENGTH ? [] : array_values(array_unique(explode(' ', $query)));
    }

    /**
     * Сообщения, в которых есть все слова, новые первыми
     *
     * @param array<int, string> $words
     * @param int|null           $authorId собеседник, null — все диалоги
     */
    public function search(User $me, array $words, ?int $authorId, int $perPage): LengthAwarePaginator
    {
        return Message::query()
            ->select('d.*', 'm.id', 'm.text')
            ->from('messages as m')
            ->join('dialogues as d', 'd.message_id', 'm.id')
            ->where('d.user_id', $me->id)
            ->when($authorId !== null, static fn (Builder $query) => $query->where('d.author_id', $authorId))
            ->where(static function (Builder $query) use ($words) {
                foreach ($words as $word) {
                    self::whereWord($query, $word);
                }
            })
            ->with('author')
            ->orderByDesc('d.created_at')
            ->orderByDesc('d.id')
            ->paginate($perPage);
    }

    /**
     * Собеседники, у которых логин или имя содержит запрос
     *
     * @param array<int, string> $words
     *
     * @return Collection<int, User>
     */
    public function interlocutors(User $me, array $words): Collection
    {
        $like = self::like(implode(' ', $words));

        return User::query()
            ->whereIn('id', Dialogue::query()->select('author_id')->where('user_id', $me->id))
            ->where(static fn (Builder $query) => $query->whereLike('login', $like)->orWhereLike('name', $like))
            ->orderBy('login')
            ->limit(10)
            ->get();
    }

    /**
     * Страница диалога, на которой стоит сообщение, null — сообщения в нём нет
     */
    public function page(User $me, int $authorId, int $messageId, int $perPage): ?int
    {
        $dialogues = Dialogue::query()
            ->where('user_id', $me->id)
            ->where('author_id', $authorId);

        $found = $dialogues->clone()->where('message_id', $messageId)->first();

        if (! $found) {
            return null;
        }

        // Порядок тот же, что на странице диалога: по дате, затем по id
        $newer = $dialogues
            ->where(static fn (Builder $query) => $query
                ->where('created_at', '>', $found->created_at)
                ->orWhere(static fn (Builder $query) => $query
                    ->where('created_at', $found->created_at)
                    ->where('id', '>', $found->id)))
            ->count();

        return intdiv($newer, $perPage) + 1;
    }

    /**
     * Число файлов диалога по видам: media, files
     *
     * @return array{media: int, files: int}
     */
    public function countFiles(User $me, int $authorId): array
    {
        $counts = ['media' => 0, 'files' => 0];

        $extensions = $this->filesQuery($me, $authorId)
            ->select('extension', DB::raw('count(*) as total'))
            ->groupBy('extension')
            ->toBase()
            ->get();

        foreach ($extensions as $row) {
            $type = in_array($row->extension, self::mediaExtensions(), true) ? 'media' : 'files';
            $counts[$type] += (int) $row->total;
        }

        return $counts;
    }

    /**
     * Файлы диалога одного вида, из новых сообщений первыми
     */
    public function files(User $me, int $authorId, string $type): LengthAwarePaginator
    {
        $query = $this->filesQuery($me, $authorId);

        match ($type) {
            'media' => $query->whereIn('extension', self::mediaExtensions()),
            // Без расширения — тоже файл: not in такие строки отбросил бы
            default => $query->where(static fn (Builder $query) => $query
                ->whereNull('extension')
                ->orWhereNotIn('extension', self::mediaExtensions())),
        };

        return $query
            ->orderByDesc('relate_id')
            ->ordered()
            ->paginate(self::FILES_PER_PAGE);
    }

    /**
     * Кусок сообщения вокруг найденного, слова запроса подсвечены
     *
     * @param array<int, string> $words
     */
    public static function excerpt(string $html, array $words): HtmlString
    {
        // Пробел вместо тега: иначе слова соседних абзацев слипаются
        $text = Str::squish(html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES | ENT_HTML5));

        $pattern = '/(' . implode('|', array_map(static fn (string $word) => preg_quote($word, '/'), $words)) . ')/iu';
        $before = (string) (preg_split($pattern, $text, 2) ?: [''])[0];
        $start = $before === $text ? 0 : max(0, mb_strlen($before) - 80);

        $excerpt = ($start ? '…' : '')
            . mb_substr($text, $start, self::EXCERPT_LENGTH)
            . (mb_strlen($text) > $start + self::EXCERPT_LENGTH ? '…' : '');

        $parts = preg_split($pattern, $excerpt, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$excerpt];

        // Нечётные части — найденные слова
        foreach ($parts as $index => $part) {
            $parts[$index] = $index % 2 ? '<mark>' . e($part) . '</mark>' : e($part);
        }

        return new HtmlString(implode('', $parts));
    }

    /**
     * @return Builder<File>
     */
    private function filesQuery(User $me, int $authorId): Builder
    {
        return File::query()
            ->where('relate_type', Message::$morphName)
            ->whereIn('relate_id', Dialogue::query()
                ->select('message_id')
                ->where('user_id', $me->id)
                ->where('author_id', $authorId));
    }

    /**
     * Слово есть в тексте сообщения, а не внутри тега
     *
     * Текст хранится с разметкой: strong или png нашлись бы в тегах и адресах картинок.
     * Разметка латинская, поэтому проверяется только латиница: после слова
     * ближайшая скобка должна открывать тег, а не закрывать
     *
     * @param Builder<Message> $query
     */
    private static function whereWord(Builder $query, string $word): void
    {
        // Кавычка и & лежат в базе сущностями: без замены запрос 34 нашёл бы любую кавычку.
        // Скобки остаются сущностями, иначе их не отличить от тегов
        $text = DB::raw("replace(replace(text, '&#34;', '\"'), '&amp;', '&')");
        $word = str_replace(['<', '>'], ['&lt;', '&gt;'], $word);

        $query->whereLike($text, self::like($word));

        if (mb_check_encoding($word, 'ASCII')) {
            $operator = DB::getDriverName() === 'pgsql' ? '~*' : 'regexp';
            $query->where($text, $operator, preg_quote($word) . '[^<>]*(<|$)');
        }
    }

    private static function like(string $value): string
    {
        return '%' . addcslashes($value, '%_\\') . '%';
    }

    /**
     * Картинки, видео и аудио: всё, что смотрят и слушают прямо на странице
     *
     * @return array<int, string>
     */
    private static function mediaExtensions(): array
    {
        return [...File::IMAGE_EXTENSIONS, ...File::VIDEO_EXTENSIONS, ...File::AUDIO_EXTENSIONS];
    }
}
