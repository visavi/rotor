<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Comment;
use App\Models\Message;
use App\Models\Spam;
use App\Support\Registry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Жалобы на записи
 *
 * Типы записей приходят от модулей: ядро знает только комментарии и личные сообщения
 */
class ComplaintService
{
    /**
     * Типы, на которые можно пожаловаться
     *
     * @return array<int, string>
     */
    public static function types(): array
    {
        return array_values(array_unique(array_merge(
            [Comment::$morphName, Message::$morphName],
            array_keys(Registry::$complaintTypes),
        )));
    }

    /**
     * Запись жалобы, вторая жалоба на ту же запись не принимается
     *
     * @return array{success: false, status: int, message: string}|array{success: true, message: string}
     */
    public function create(string $type, int $id, mixed $page = null): array
    {
        // Модули подставляют страницу в ссылку: массив или длинная строка давали 500
        $page = is_scalar($page) ? max(1, (int) $page) : 1;

        [$model, $path] = $this->resolve($type, $id, $page);

        if (! $model) {
            return ['success' => false, 'status' => 404, 'message' => __('main.message_not_found')];
        }

        if (Spam::query()->where(['relate_type' => $type, 'relate_id' => $id])->exists()) {
            return ['success' => false, 'status' => 422, 'message' => __('ajax.complaint_already_sent')];
        }

        Spam::query()->create([
            'relate_type' => $type,
            'relate_id'   => $model->getKey(),
            'user_id'     => auth()->id(),
            'path'        => $path,
        ]);

        return ['success' => true, 'message' => __('ajax.complaint_success_sent')];
    }

    /**
     * Запись и ссылка на неё
     *
     * @return array{0: ?Model, 1: ?string}
     */
    private function resolve(string $type, int $id, int $page): array
    {
        if ($type === Message::$morphName) {
            // Только из своего диалога: иначе перебором id чужая переписка уходила в панель жалоб
            $message = Message::query()
                ->whereHas('dialogues', static fn (Builder $query) => $query->where('user_id', auth()->id()))
                ->find($id);

            return [$message, null];
        }

        if ($type === Comment::$morphName) {
            $model = Comment::query()->find($id);

            return [$model, $model?->getViewUrl(false)];
        }

        if (isset(Registry::$complaintTypes[$type])) {
            $result = (Registry::$complaintTypes[$type])($id, $page);

            return [$result['model'] ?? null, $result['path'] ?? null];
        }

        return [null, null];
    }
}
