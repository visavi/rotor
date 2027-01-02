<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Comment;
use App\Models\Search;
use App\Support\Registry;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

/**
 * Полнотекстовый поиск по сайту, общий для страницы поиска и API,
 * и разбор запроса для поиска через like
 */
class SearchService
{
    public const MIN_LENGTH = 3;

    public const MAX_LENGTH = 64;

    /**
     * Минимум для поиска через like: в диалоге, в теме форума
     */
    public const LIKE_MIN_LENGTH = 2;

    public const SORTS = ['relevance', 'date', 'date_asc'];

    /**
     * Разделы, участвующие в поиске
     */
    public static function types(): array
    {
        return Search::getRelateTypes();
    }

    /**
     * Очищает запрос от пунктуации, ломающей fulltext
     */
    public static function clean(string $query): string
    {
        return trim(preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $query) ?? '');
    }

    /**
     * Готовит поисковый запрос: убирает слова короче минимальной длины
     */
    public static function terms(string $query): string
    {
        $words = array_filter(
            explode(' ', self::clean($query)),
            static fn (string $word) => mb_strlen($word) >= self::MIN_LENGTH,
        );

        return implode(' ', $words);
    }

    /**
     * Слова запроса для поиска через like, пустой массив — искать нечего
     *
     * @return array<int, string>
     */
    public static function words(string $query): array
    {
        // Битая кодировка в адресе: искать нечего, а preg_* на ней падает
        if (! mb_check_encoding($query, 'UTF-8')) {
            return [];
        }

        $query = Str::squish(mb_substr($query, 0, self::MAX_LENGTH));

        return mb_strlen($query) < self::LIKE_MIN_LENGTH ? [] : array_values(array_unique(explode(' ', $query)));
    }

    /**
     * Текст запроса: ?query[]= приходит массивом, Stringable на нём падал с 500
     */
    public static function query(Request $request): string
    {
        $query = $request->input('query');

        return is_string($query) ? $query : '';
    }

    /**
     * Приводит сортировку к допустимой
     */
    public static function sort(mixed $sort): string
    {
        return in_array($sort, self::SORTS, true) ? $sort : 'relevance';
    }

    /**
     * Приводит раздел к допустимому, неизвестный раздел означает поиск везде
     */
    public static function type(mixed $type): ?string
    {
        return is_string($type) && isset(self::types()[$type]) ? $type : null;
    }

    /**
     * Ищет записи по подготовленному запросу
     */
    public static function paginate(string $terms, ?string $type, string $sort, int $perPage): LengthAwarePaginator
    {
        $order = match ($sort) {
            'date'     => ['created_at desc'],
            'date_asc' => ['created_at asc'],
            default    => ['match(text) against(? in boolean mode) desc', [$terms . '*']],
        };

        $posts = Search::query()
            ->whereIn('relate_type', array_keys(self::types()))
            ->when($type, static function ($query) use ($type) {
                $query->where('relate_type', $type);
            })
            // Удаленные и скрытые комментарии в выдаче не нужны
            ->where(static function ($query) {
                $query->where('relate_type', '!=', Comment::$morphName)
                    ->orWhereIn('relate_id', Comment::visible()->select('id'));
            })
            ->whereFullText('text', $terms . '*', ['mode' => 'boolean'])
            ->with('relate')
            ->orderByRaw(...$order)
            ->orderByDesc('id')
            ->paginate($perPage);

        $morphWith = array_filter(array_column(Registry::$search, 'with', 'class'));
        $posts->loadMorph('relate', [Comment::class => ['relate'], ...$morphWith]);

        return $posts;
    }
}
