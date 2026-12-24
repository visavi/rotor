<?php

declare(strict_types=1);

namespace App\Models;

use App\Jobs\FetchRegistryJob;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Http;

/**
 * @property int                  $id
 * @property string               $url
 * @property string               $name
 * @property bool                 $active
 * @property array                $cached_data
 * @property CarbonImmutable|null $cached_at
 * @property CarbonImmutable      $created_at
 * @property CarbonImmutable      $updated_at
 */
class ModuleRegistry extends Model
{
    /** @use HasFactory<\Database\Factories\ModuleRegistryFactory> */
    use HasFactory;
    /**
     * Настройка Http: перенаправление на http тоже не принимается
     */
    public const array HTTPS_ONLY = ['allow_redirects' => ['protocols' => ['https']]];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'active'      => 'bool',
            'cached_data' => 'array',
            'cached_at'   => 'datetime',
        ];
    }

    /**
     * Fetches the data from the registry.
     */
    public bool $fetchFailed = false;

    public function fetch(bool $force = false): array
    {
        // Реестр, добавленный раньше по http: подменённый по дороге ответ увёл бы на чужие архивы
        if (! self::isSecureUrl($this->url)) {
            $this->fetchFailed = true;

            return self::normalize($this->cached_data);
        }

        $ttl = (int) config('modules.registry_cache_ttl');

        // Реестр уже опрашивался: отдаём кэш сразу (даже пустой у недоступного реестра),
        // протухший обновляем после отправки ответа. Синхронный путь — только для
        // нового реестра и force
        if (! $force && $this->cached_at !== null) {
            if (! $this->cached_at->gt(now()->subSeconds($ttl))) {
                // Без очереди опрос уходит в afterResponse: соединение уже закрыто,
                // и ожидание достаётся не посетителю страницы
                if (! $this->queueFetch()) {
                    dispatch(fn () => $this->fetch(true))->afterResponse();
                }
            }

            return self::normalize($this->cached_data);
        }

        try {
            $response = Http::timeout(10)
                ->withOptions(self::HTTPS_ONLY)
                ->withHeaders(['User-Agent' => 'Rotor/' . ROTOR_VERSION])
                ->get($this->url);

            if (! $response->ok()) {
                return $this->markFailed();
            }

            $data = $response->json();

            if (! is_array($data)) {
                return $this->markFailed();
            }

            $data = self::normalize($data);

            $this->update([
                'name'        => $data['name'] ?? $this->name,
                'cached_data' => $data,
                'cached_at'   => now(),
            ]);

            return $data;
        } catch (\Exception) {
            return $this->markFailed();
        }
    }

    /**
     * Реестры и архивы модулей берутся только по https: код из архива сразу исполняется
     */
    public static function isSecureUrl(string $url): bool
    {
        return filter_var($url, FILTER_VALIDATE_URL) && parse_url($url, PHP_URL_SCHEME) === 'https';
    }

    /**
     * Ставит опрос реестра в очередь, если она настроена
     *
     * Реестр живёт за сетью: недоступный сервер держит запрос до десяти секунд
     * таймаута, и на странице это ожидание ничем не оправдано
     *
     * @return bool false — очереди нет, опрашивать придётся вызывающему
     */
    public function queueFetch(): bool
    {
        if (config('queue.default') === 'sync') {
            return false;
        }

        FetchRegistryJob::dispatch($this->id);

        return true;
    }

    /**
     * Помечает реестр недоступным и продлевает кэш, чтобы не опрашивать его каждый запрос.
     */
    private function markFailed(): array
    {
        $this->fetchFailed = true;
        $this->update(['cached_at' => now()]);

        return self::normalize($this->cached_data);
    }

    /**
     * Ставит в очередь опрос всех включённых реестров
     *
     * @return bool false — очереди нет, реестры придётся опрашивать по месту
     */
    public static function queueFetchAll(): bool
    {
        if (config('queue.default') === 'sync') {
            return false;
        }

        self::query()->where('active', true)->get()->each->queueFetch();

        return true;
    }

    /**
     * Приводит ответ реестра к ожидаемому виду, лишнее отбрасывает
     *
     * Ответ пишет чужой сервер и он хранится в базе: одно поле не того типа роняло
     * все страницы модулей, и отключить такой реестр в админке было нельзя.
     * Чистится и при чтении — у установленных сайтов битый ответ мог сохраниться раньше
     */
    public static function normalize(mixed $data): array
    {
        $data = is_array($data) ? $data : [];
        $modules = [];

        foreach (is_array($data['modules'] ?? null) ? $data['modules'] : [] as $module) {
            if (! is_array($module) || ! is_string($module['module'] ?? null) || ! preg_match('/^[a-z]\w*$/iD', $module['module'])) {
                continue;
            }

            $versions = [];

            foreach (is_array($module['versions'] ?? null) ? $module['versions'] : [] as $version) {
                if (is_array($version) && is_scalar($version['version'] ?? null)) {
                    $versions[] = self::scalarFields($version);
                }
            }

            $screenshots = array_values(array_filter((array) ($module['screenshots'] ?? []), is_string(...)));

            $modules[] = [
                ...self::scalarFields($module),
                ...($screenshots ? ['screenshots' => $screenshots] : []),
                'versions' => $versions,
            ];
        }

        return [...self::scalarFields($data), 'modules' => $modules];
    }

    /**
     * Простые поля записи строками: version_compare() и вывод ждут строку
     *
     * @return array<string, string>
     */
    private static function scalarFields(array $fields): array
    {
        return array_map(strval(...), array_filter($fields, is_scalar(...)));
    }

    /**
     * Returns an array of available modules.
     */
    public static function getAvailableModules(bool $force = false): array
    {
        $registries = self::query()->where('active', true)->get();
        $modules = [];

        foreach ($registries as $registry) {
            $data = $registry->fetch($force);
            $registryLabel = $registry->name ?: $registry->url;

            foreach ($data['modules'] as $module) {
                $name = $module['module'];

                if (isset($modules[$name])) {
                    $modules[$name]['conflict'][] = $registryLabel;
                    continue;
                }

                $versions = $module['versions'];
                $best = self::bestCompatibleVersion($versions);
                $latest = $versions[0] ?? [];
                $version = $best ?? $latest;

                $extra = ['registry' => $registryLabel, 'conflict' => []];

                if ($best && isset($latest['version']) && version_compare($latest['version'], $best['version'], '>')) {
                    $extra['latest_version'] = $latest['version'];
                    $extra['latest_requires'] = $latest['requires'] ?? null;
                }

                $modules[$name] = array_merge(
                    array_diff_key($module, ['versions' => true]),
                    $version,
                    $extra,
                );

                // Адрес из чужого реестра, у версии бывает свой: javascript: сработал бы по клику босса
                $homepage = $modules[$name]['homepage'] ?? null;

                if (! is_string($homepage) || ! preg_match('~^https?://~i', $homepage)) {
                    unset($modules[$name]['homepage']);
                }
            }
        }

        return $modules;
    }

    /**
     * Returns the best compatible version of a module.
     */
    private static function bestCompatibleVersion(array $versions): ?array
    {
        $compatible = array_filter(
            $versions,
            static fn (array $v) => empty($v['requires']) || version_compare(ROTOR_VERSION, $v['requires'], '>='),
        );

        if (empty($compatible)) {
            return null;
        }

        usort($compatible, static fn ($a, $b) => version_compare($b['version'], $a['version']));

        return $compatible[0];
    }
}
