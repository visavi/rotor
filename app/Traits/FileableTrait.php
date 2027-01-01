<?php

declare(strict_types=1);

namespace App\Traits;

use App\Models\File;
use App\Services\AdultService;
use App\Services\HtmlRenderer;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\MorphMany;

trait FileableTrait
{
    /**
     * Возвращает загруженные файлы
     *
     * @return MorphMany<File, $this>
     */
    public function files(): MorphMany
    {
        return $this->morphMany(File::class, 'relate')
            ->ordered();
    }

    /**
     * Возвращает файлы
     *
     * @return Collection<int, File>
     */
    public function getFiles(): Collection
    {
        return $this->files->filter(static fn (File $f) => ! $f->isImage() && ! $f->isVideo());
    }

    /**
     * Возвращает медиафайлы (картинки и видео)
     *
     * @return Collection<int, File>
     */
    public function getMedia(): Collection
    {
        return $this->files->filter(static fn (File $f) => $f->isImage() || $f->isVideo());
    }

    /**
     * Возвращает медиафайлы, не вставленные в текст
     *
     * @return Collection<int, File>
     */
    public function getDetachedMedia(): Collection
    {
        return $this->getMedia()->reject(fn (File $f) => str_contains($this->text ?? '', $f->path));
    }

    /**
     * Возвращает ссылку на первую картинку записи для og:image
     *
     * Картинка из скрытого от гостей блока не годится: og:image видят все
     *
     * Пустая строка, а не null: значение уходит в однострочный @section,
     * а он на null открывает буфер вывода и не закрывает его
     */
    public function getOgImage(): string
    {
        if (AdultService::hides($this)) {
            return '';
        }

        $text = (string) ($this->text ?? '');
        $visible = HtmlRenderer::replaceHidden($text);

        return $this->getMedia()
            ->first(static fn (File $f) => $f->isImage() && (str_contains($visible, $f->path) || ! str_contains($text, $f->path)))
            ?->getUrl() ?? '';
    }
}
