<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Ban;
use App\Models\Error;
use App\Services\AdultService;
use App\Services\CaptchaService;
use App\Services\FeedService;
use App\Services\SearchService;
use App\Support\Locale;
use App\Support\Registry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class HomeController extends Controller
{
    /**
     * Главная страница
     */
    public function index(FeedService $feed): View
    {
        // Главная выключенного модуля не зарегистрирована — показывается лента
        $homepage = Registry::$homepages[(string) setting('homepage')] ?? null;

        // Колбэк и сервис, а не готовая вью: рендер внутри шаблона сохраняет её @push
        return view('index', ['homepage' => $homepage['view'] ?? null, 'feed' => $feed]);
    }

    /**
     * Лента (AJAX)
     */
    public function feed(Request $request, FeedService $feed): string|RedirectResponse
    {
        if (! $request->ajax()) {
            return redirect()->route('home', $request->has('page') ? ['page' => $request->integer('page')] : []);
        }

        return (string) $feed->getFeed();
    }

    /**
     * Закрытие сайта
     */
    public function closed(): Response
    {
        if (setting('closedsite') !== 2) {
            return redirect()->route('home');
        }

        return response()->view('pages/closed', [], 503);
    }

    /**
     * Поиск по сайту
     */
    public function search(Request $request): View|RedirectResponse
    {
        $posts = paginate([], 10);
        $query = SearchService::clean(SearchService::query($request));
        $searchQuery = SearchService::terms($query);

        $types = SearchService::types();
        // Значения сверяются со списком, поэтому идут как есть: ?sort[]= — массив, check() его пропускал
        $sort = SearchService::sort($request->input('sort'));
        $type = SearchService::type($request->input('type'));

        if ($query) {
            $length = mb_strlen($searchQuery);

            if ($length >= SearchService::MIN_LENGTH && $length <= SearchService::MAX_LENGTH) {
                $posts = SearchService::paginate($searchQuery, $type, $sort, 10)
                    ->appends(compact('query', 'sort', 'type'));
            } else {
                // GET-страница рендерится сразу, редирект тут неуместен —
                // now() показывает сообщение в этом же ответе и не тянет его на следующую страницу
                session()->now('danger', __('main.request_length'));
            }
        }

        return view('search/index', compact('posts', 'types', 'type', 'sort', 'query'));
    }

    /**
     * Подтверждение возраста для контента 18+
     */
    public function adult(): RedirectResponse
    {
        if (! AdultService::canConfirm()) {
            return redirect()->back()->withErrors(__('main.adult_denied'));
        }

        AdultService::confirm();

        return redirect()->back();
    }

    /**
     * Бан по IP
     */
    public function ipban(Request $request): Response
    {
        $ban = Ban::query()
            ->where('ip', getIp())
            ->first();

        if (! $ban) {
            clearCache('ipBan');

            return redirect()->route('home');
        }

        if (
            ! $ban->user_id
            && $ban->created_at->lt(now()->subMinute())
            && $request->isMethod('post')
            && captchaVerify()
        ) {
            $ban->delete();
            $this->markUnbanned();

            return redirect()->route('home')
                ->with('success', __('pages.ip_success_unbanned'));
        }

        return response()->view('pages/ipban', compact('ban'), 429);
    }

    /**
     * Отмечает разбан в логе автобанов: автобан пишет запись 666, и без пометки
     * по логу не отличить ip, который отсидел бан, от того, что сидит до сих пор
     */
    private function markUnbanned(): void
    {
        $error = Error::query()
            ->where('code', 666)
            ->where('ip', getIp())
            ->latest('created_at')
            ->first();

        $error?->update([
            // original: дата уходит в лог навсегда, «сегодня» назавтра соврёт
            'message' => __('pages.ip_unbanned_log', ['date' => dateFixed(now(), original: true)]),
        ]);
    }

    /**
     * Защитная картинка
     */
    public function captcha(Request $request, CaptchaService $service): Response
    {
        $captcha = $service->build();

        $request->session()->put('protect', $captcha['phrase']);

        return response($captcha['image'])
            ->header('Content-Type', $captcha['mime'])
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache')
            ->header('Expires', 'Sat, 26 Jul 1997 05:00:00 GMT');
    }

    /**
     * Быстрое изменение языка
     */
    public function language(string $lang, Request $request): JsonResponse
    {
        $languages = Locale::available();

        if (preg_match('/^[a-z]+$/', $lang) && in_array($lang, $languages, true)) {
            if ($user = $request->user()) {
                $user->update([
                    'language' => $lang,
                ]);
            } else {
                $request->session()->put('language', $lang);
            }
        }

        return response()->json(['success' => true]);
    }

    public function error403(): View
    {
        abort(403);
    }

    public function error404(): View
    {
        abort(404);
    }
}
