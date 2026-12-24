<?php

declare(strict_types=1);

namespace App\Traits;

use App\Models\Search;
use App\Services\HtmlRenderer;

trait SearchableTrait
{
    /**
     * Поля модели, которые должны быть включены в поиск
     */
    public function searchableFields(): array
    {
        return [];
    }

    /**
     * Boot the trait
     */
    public static function bootSearchableTrait(): void
    {
        static::created(static function ($model) {
            if ($model->shouldBeSearchable()) {
                $model->updateSearchIndex();
            }
        });

        static::updated(static function ($model) {
            // Переиндексируем только при изменении поисковых полей или видимости,
            // иначе каждый апдейт (визиты, баллы, счетчики) дергает таблицу search
            if (! $model->wasChanged([...$model->searchableFields(), 'active'])) {
                return;
            }

            if ($model->shouldBeSearchable()) {
                $model->updateSearchIndex();
            } else {
                $model->removeFromSearchIndex();
            }
        });

        static::deleted(static function ($model) {
            $model->removeFromSearchIndex();
        });
    }

    /**
     * Проверяет, нужно ли добавлять запись в поисковый индекс
     */
    public function shouldBeSearchable(): bool
    {
        // Не $this->active: без колонки в атрибутах Laravel позвал бы scope active() модели как связь
        return (bool) ($this->getAttributes()['active'] ?? true);
    }

    /**
     * Обновляет запись в поисковом индексе
     */
    public function updateSearchIndex(): void
    {
        if (! $this->searchableFields()) {
            return;
        }

        $text = $this->buildSearchText();

        Search::query()->updateOrCreate(
            [
                'relate_type' => $this->getMorphClass(),
                'relate_id'   => $this->getKey(),
            ],
            [
                'text'       => $text,
                'created_at' => $this->created_at,
            ]
        );
    }

    /**
     * Удаляет запись из поискового индекса
     */
    public function removeFromSearchIndex(): void
    {
        Search::query()
            ->where('relate_type', $this->getMorphClass())
            ->where('relate_id', $this->getKey())
            ->delete();
    }

    /**
     * Подготавливает текст для поиска из указанных полей
     */
    public function buildSearchText(): string
    {
        $values = [];
        $fields = $this->searchableFields();

        foreach ($fields as $field) {
            if (isset($this->$field)) {
                $values[] = $this->$field;
            }
        }

        // Индекс один на всех: по слову из скрытого блока гость узнавал бы его содержимое
        $searchText = strip_tags(HtmlRenderer::replaceHidden(implode(' ', $values), ' '));
        $searchText = html_entity_decode($searchText, ENT_QUOTES, 'UTF-8');

        // убираем BB-код скобки и символы которые мешают fulltext
        $searchText = preg_replace('/\[(.*?)]/u', ' ', $searchText) ?? ''; // Удалить после перехода на теги
        $searchText = preg_replace('/[<>{}\[\]|\\\\^~*?+\-()":;!@#$%\/=\'`]/u', ' ', $searchText) ?? '';

        // схлопываем множественные пробелы
        $searchText = preg_replace('/\s+/u', ' ', $searchText) ?? '';

        return trim($searchText);
    }
}
