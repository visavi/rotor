<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Comment;
use App\Models\Feed as FeedModel;
use App\Models\Poll;
use App\Support\Registry;
use App\Traits\FileableTrait;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Throwable;

class FeedService
{
    private mixed $user;

    public function __construct()
    {
        $this->user = auth()->user();
    }

    /**
     * Встроенные типы плюс зарегистрированные модулями
     */
    public static function allTypes(): array
    {
        return array_merge([
            'comments' => [
                'class' => Comment::class,
                'with'  => ['relate', 'user', 'files'],
                'scope' => fn ($query) => $query->visible(),
                'title' => fn (Comment $post) => $post->relate?->getAttribute('title'),
                // Комментарий отдаёт запись, к которой оставлен, чтобы клиент мог её открыть
                'api' => fn (Comment $post): array => [
                    'relate' => [
                        'type'  => $post->relate_type,
                        'id'    => $post->relate_id,
                        'title' => $post->relate?->getAttribute('title'),
                        'url'   => $post->relate && method_exists($post->relate, 'getViewUrl')
                            ? $post->relate->getViewUrl()
                            : null,
                    ],
                ],
            ],
        ], Registry::$feeds);
    }

    /**
     * Конфигурация типа ленты
     */
    public static function typeConfig(string $type): array
    {
        return self::allTypes()[$type] ?? [];
    }

    public function getFeed(): HtmlString
    {
        $posts = $this->getItems();
        $posts->setPath(route('home'));
        $posts->setCollection($this->render($posts->getCollection()));

        return new HtmlString((string) view('feeds/_feed', compact('posts')));
    }

    /**
     * Возвращает записи ленты без рендера
     *
     * @return Paginator<int, Model>
     */
    public function getItems(): Paginator
    {
        $allTypes = self::allTypes();

        $enabledTypes = array_keys(array_filter(
            $allTypes,
            static fn ($type, $key) => setting("feed_{$key}_show"),
            ARRAY_FILTER_USE_BOTH
        ));

        $perPage = setting('feed_per_page');
        $currentPage = Paginator::resolveCurrentPage();

        $query = FeedModel::query()
            ->whereIn('relate_type', $enabledTypes)
            ->orderByDesc('pinned')
            ->orderByDesc('created_at');

        // Отсекаем невидимые записи каждого типа прямо в запросе,
        // чтобы они не попадали в выборку и не ломали пагинацию
        $this->whereVisible($query, array_intersect_key($allTypes, array_flip($enabledTypes)), true);

        // Дефолт 0: после сброса кеша первый increment на отсутствующем ключе даёт 1,
        // и он должен отличаться от версии, под которой закеширована лента
        $version = cache()->get('feed_version', 0);
        $cacheKey = "feed_{$version}_{$currentPage}_" . implode(',', $enabledTypes);

        $items = cache()->remember($cacheKey, (int) setting('feed_cache_time'), function () use ($query, $currentPage, $perPage, $allTypes) {
            // Берём на одну запись больше, чтобы Paginator определил наличие следующей страницы без отдельного count()
            $rows = $query->skip(($currentPage - 1) * $perPage)->take($perPage + 1)->get();

            return $this->loadModels($rows, $allTypes);
        });

        return new Paginator($items, $perPage, $currentPage);
    }

    /**
     * Последние записи выбранных типов, без пагинации и кеша
     *
     * Для вывода записей вне ленты: показ типов и минимальный рейтинг
     * из настроек ленты не учитываются, видимость записей — как в ленте
     *
     * @param array<int, string> $types
     *
     * @return Collection<int, Model>
     */
    public function getLatest(array $types, int $limit): Collection
    {
        $selectedTypes = array_intersect_key(self::allTypes(), array_flip($types));

        if (! $selectedTypes) {
            return collect();
        }

        $query = FeedModel::query()
            ->whereIn('relate_type', array_keys($selectedTypes))
            ->orderByDesc('created_at');

        $this->whereVisible($query, $selectedTypes, false);

        return $this->loadModels($query->limit($limit)->get(), $selectedTypes);
    }

    /**
     * Оставляет в выборке ленты только видимые записи каждого типа
     *
     * @param Builder<FeedModel> $query
     */
    private function whereVisible(Builder $query, array $types, bool $withRating): void
    {
        foreach ($types as $type => $info) {
            $idQuery = $this->visibleIdsQuery($type, $info, $withRating);

            $query->where(function ($q) use ($type, $idQuery) {
                $q->where('relate_type', '!=', $type)
                    ->orWhereIn('relate_id', $idQuery);
            });
        }
    }

    /**
     * Модели записей ленты в порядке строк выборки
     *
     * @param Collection<int, FeedModel> $rows
     *
     * @return Collection<int, Model>
     */
    private function loadModels(Collection $rows, array $types): Collection
    {
        $loadedModels = [];

        foreach ($rows->groupBy('relate_type') as $type => $typeRows) {
            $class = $types[$type]['class'];
            $with = self::eagerLoads($class, $types[$type]['with']);
            $ids = $typeRows->pluck('relate_id')->all();

            $loadedModels[$type] = $class::with($with)->whereIn('id', $ids)->get()->keyBy('id');
        }

        return $rows
            ->map(fn ($row) => $loadedModels[$row->relate_type][$row->relate_id] ?? null)
            ->filter()
            ->values();
    }

    /**
     * Связи для выборки типа: файлы добавляются сами, иначе забытый ключ with
     * молча оставляет запись в API без вложений
     *
     * @param class-string<Model> $class
     * @param array<int, string>  $with
     *
     * @return array<int, string>
     */
    private static function eagerLoads(string $class, array $with): array
    {
        if (in_array('files', $with, true) || ! in_array(FileableTrait::class, class_uses_recursive($class), true)) {
            return $with;
        }

        $with[] = 'files';

        return $with;
    }

    /**
     * Проставляет записям свежий рейтинг и голос текущего пользователя (атрибут user_vote)
     *
     * @param Collection<int, Model> $items
     */
    public function applyVotes(Collection $items): void
    {
        $targets = self::pollTargets($items);
        $this->refreshRatings($items, $targets);

        $polls = $this->loadPolls($targets);

        foreach ($items as $post) {
            [$type, $id] = self::pollTarget($post);

            $post->setAttribute('user_vote', $id ? ($polls[$type][$id] ?? null) : null);
        }
    }

    /**
     * Запись, за которую идёт голосование: сама запись либо связанная (тема -> последний пост)
     *
     * @return array{0: string, 1: int|null}
     */
    public static function pollTarget(Model $post): array
    {
        $morphName = $post->getMorphClass();

        if ($resolver = Registry::$feeds[$morphName]['poll'] ?? null) {
            [$type, $id] = $resolver($post) ?: [$morphName, null];

            return [$type, $id];
        }

        return [$morphName, $post->getKey()];
    }

    /**
     * Записи порции, за которые идёт голосование: тип => номера
     *
     * @param Collection<int, Model> $posts
     *
     * @return array<string, array<int, int>>
     */
    private static function pollTargets(Collection $posts): array
    {
        $targets = [];

        foreach ($posts as $post) {
            // Голосование может быть привязано к связанной записи (тема -> последний пост)
            [$type, $id] = self::pollTarget($post);

            if ($id) {
                $targets[$type][] = $id;
            }
        }

        return $targets;
    }

    /**
     * Рендер элементов ленты с изоляцией
     *
     * @param Collection<int, Model> $items
     */
    public function render(Collection $items): Collection
    {
        $targets = self::pollTargets($items);
        Registry::announcePosts($targets);
        $this->refreshRatings($items, $targets);

        $polls = $this->loadPolls($targets);
        $allowDownload = $this->user || setting('down_guest_download');

        return $items
            ->map(function ($post) use ($polls, $allowDownload) {
                $view = Registry::$feeds[$post->getMorphClass()]['view'] ?? 'feeds._' . $post->getMorphClass();

                try {
                    return view()->make($view, [
                        'post'          => $post,
                        'polls'         => $polls,
                        'user'          => $this->user,
                        'allowDownload' => $allowDownload,
                    ])->render();
                } catch (Throwable $e) {
                    report($e);

                    return null;
                }
            })
            ->filter()
            ->values();
    }

    /**
     * Подзапрос видимых id для типа: scope типа и минимальный рейтинг ленты
     */
    private function visibleIdsQuery(string $type, array $info, bool $withRating): Builder
    {
        /** @var class-string<Model> $class */
        $class = $info['class'];

        $idQuery = $class::query();

        // Scope задаёт условия видимости (активность, срок) и при необходимости join,
        // чтобы у темы стало доступно поле rating из присоединённого последнего поста
        if (! empty($info['scope'])) {
            ($info['scope'])($idQuery);
        }

        if ($withRating && $minRating = setting("feed_{$type}_rating")) {
            $idQuery->where('rating', '>', $minRating);
        }

        return $idQuery->select($idQuery->getModel()->getQualifiedKeyName());
    }

    /**
     * Обновляет рейтинг записей, взятых из кеша
     *
     * Голос кеш ленты не сбрасывает: стрелка показывала бы новый голос,
     * а число — старое. Один запрос по первичным ключам на все типы сразу
     *
     * @param Collection<int, Model>         $items
     * @param array<string, array<int, int>> $targets тип записи => номера
     */
    private function refreshRatings(Collection $items, array $targets): void
    {
        $query = null;

        // Только типы с голосованием: у остальных колонки rating может не быть
        foreach (array_intersect_key($targets, array_flip(RatingService::types())) as $type => $ids) {
            /** @var class-string<Model> $class */
            $class = Relation::getMorphedModel($type);

            $part = $class::query()
                ->withoutGlobalScopes()
                ->toBase()
                ->selectRaw('? AS type, id, rating', [$type])
                ->whereIn('id', $ids);

            $query = $query ? $query->unionAll($part) : $part;
        }

        if (! $query) {
            return;
        }

        $ratings = [];
        foreach ($query->get() as $row) {
            $ratings[$row->type][$row->id] = $row->rating;
        }

        foreach ($items as $post) {
            // Рейтинг выводится у носителя контента: у темы форума это последнее сообщение
            $source = self::typeConfig($post->getMorphClass())['source'] ?? null;
            $model = $source ? $source($post) : $post;
            $rating = $model ? $ratings[$model->getMorphClass()][(int) $model->getKey()] ?? null : null;

            if ($rating !== null) {
                $model->setAttribute('rating', $rating)->syncOriginalAttribute('rating');
            }
        }
    }

    /**
     * Голоса текущего пользователя за записи
     *
     * @param array<string, array<int, int>> $pairs тип записи => номера
     */
    private function loadPolls(array $pairs): array
    {
        if (! $this->user) {
            return [];
        }

        if (empty($pairs)) {
            return [];
        }

        $query = Poll::query()
            ->where('user_id', $this->user->id)
            ->where(function ($q) use ($pairs) {
                foreach ($pairs as $morphName => $ids) {
                    $q->orWhere(fn ($inner) => $inner->where('relate_type', $morphName)->whereIn('relate_id', $ids));
                }
            });

        $polls = [];
        foreach ($query->get(['relate_type', 'relate_id', 'vote']) as $poll) {
            $polls[$poll->relate_type][$poll->relate_id] = $poll->vote;
        }

        return $polls;
    }
}
