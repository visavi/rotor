<?php

declare(strict_types=1);

use App\Http\Controllers\AjaxController;
use App\Http\Controllers\ApiController;
use App\Http\Controllers\CommentController;
use App\Http\Controllers\FileController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\InstallController;
use App\Http\Controllers\MailController;
use App\Http\Controllers\MessageController;
use App\Http\Controllers\OnlineController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\User\AccountController;
use App\Http\Controllers\User\BanController;
use App\Http\Controllers\User\ListController;
use App\Http\Controllers\User\PictureController;
use App\Http\Controllers\User\RecoveryController;
use App\Http\Controllers\User\UserController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

/*Route::get('/', function () {
    return view('welcome');
});*/

Route::controller(HomeController::class)
    ->group(function () {
        Route::get('/', 'index')->name('home');
        Route::get('/feed', 'feed')->name('feed');
        Route::get('/closed', 'closed')->name('closed');
        Route::get('/search', 'search')->name('search');
        Route::get('/captcha', 'captcha')->name('captcha');
        Route::post('/language/{lang}', 'language')->where('lang', '[a-z]+')->name('language');
        Route::post('/adult', 'adult')->name('adult');
        Route::match(['get', 'post'], '/ipban', 'ipban')->name('ipban')
            ->withoutMiddleware('web');

        Route::get('/403', 'error403')->name('errors.403');
        Route::get('/404', 'error404')->name('errors.404');
    });

/* Карта сайта */
Route::controller(SitemapController::class)
    ->group(function () {
        Route::get('/sitemap.xml', 'index')->name('sitemap');
        Route::get('/sitemap/{page}.xml', 'page')->where('page', '[a-z]+')->name('sitemap.page');
    });

/* Ajax */
Route::controller(AjaxController::class)
    ->middleware(['check.user'])
    ->prefix('ajax')
    ->group(function () {
        Route::get('/getstickers', 'getStickers');
        // Каждый вызов — запрос с сервера наружу
        Route::get('/resolve-image', 'resolveImage')->middleware('throttle:30,1');
        Route::post('/rating', 'rating');
        Route::post('/complaint', 'complaint');
        Route::post('/file/upload', 'uploadFile');
        Route::post('/file/delete', 'deleteFile');
        Route::post('/file/sort', 'sortFiles');
        Route::get('/places/{field}', 'places')->whereIn('field', ['city', 'country'])->name('ajax.places');
        Route::post('/set-theme', 'setTheme')->withoutMiddleware('check.user');
        Route::post('/set-sidebar', 'setSidebar')->withoutMiddleware('check.user');
    });

Route::controller(CommentController::class)
    ->middleware(['check.user'])
    ->prefix('comments')
    ->group(function () {
        Route::get('/{id}', 'show')->name('comments.show');
        Route::patch('/{id}', 'update');
        Route::delete('/{id}', 'destroy');
    });

/* Фото профиля */
Route::controller(PictureController::class)
    ->prefix('pictures')
    ->middleware('check.user')
    ->name('pictures.')
    ->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::delete('/delete', 'delete')->name('delete');
    });

/* Личные сообщения */
Route::controller(MessageController::class)
    ->prefix('messages')
    ->name('messages.')
    ->middleware('check.user')
    ->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/new', 'newMessages')->name('new');
        Route::get('/search', 'search')->name('search');
        Route::get('/talk/{login}', 'talk')->name('talk');
        Route::get('/talk/{login}/files', 'files')->name('files');
        Route::delete('/delete/{uid}', 'delete')->whereNumber('uid')->name('delete');
        Route::post('/send', 'send')->name('send');
    });

/* API */
Route::get('/api', [ApiController::class, 'index'])->name('api');

/* Бан */
Route::get('/ban', [BanController::class, 'ban'])->name('ban');
Route::post('/ban', [BanController::class, 'explain'])->name('ban.explain');

/* Страницы сайта */
Route::get('/files/{page?}', [FileController::class, 'index'])->where('page', '.+')->name('files');

/* Рейтинг пользователей */
Route::prefix('users')
    ->group(function () {
        Route::match(['get', 'post'], '/', [ListController::class, 'userlist'])->name('users.index');
    });

/* Профиль пользователя */
Route::controller(UserController::class)
    ->prefix('users')
    ->group(function () {
        Route::get('/{login}', 'index')->name('users.user');
    });

/* Почта */
Route::controller(MailController::class)
    ->name('mails.')
    ->group(function () {
        Route::get('/mails', 'index')->name('index');
    });

/* Авторизация - регистрация */
Route::controller(UserController::class)
    ->group(function () {
        Route::post('/logout', 'logout')->name('logout');
        Route::get('/verify', 'verify')->name('verify');
        Route::post('/verify', 'resendVerify')->name('verify.send');
        Route::get('/confirm/{token}', 'confirm')->name('confirm')->where('token', '[\w]+');
        Route::get('/login', 'login')->name('login');
        Route::post('/login', 'authenticate');
        Route::get('/register', 'register')->name('register');
        Route::post('/register', 'storeRegister');
        Route::get('/profile', 'profile')->middleware('check.user')->name('profile');
        Route::post('/profile', 'updateProfile')->middleware('check.user');
        Route::get('/settings', 'setting')->middleware('check.user')->name('settings');
        Route::post('/settings', 'updateSetting')->middleware('check.user');
        Route::post('/check-login', 'checkLogin')->name('check-login');
        Route::get('/search-users', 'searchUsers')->name('search-users');
    });

Route::controller(RecoveryController::class)
    ->group(function () {
        Route::get('/recovery', 'recovery')->name('recovery');
        Route::post('/recovery', 'sendRecovery');
        Route::get('/restore/{token}', 'confirmRestore')->name('restore')->where('token', '[\w]+');
        Route::post('/restore/{token}', 'restore')->where('token', '[\w]+');
    });

/* Мои данные */
Route::controller(AccountController::class)
    ->middleware('check.user')
    ->prefix('accounts')
    ->name('accounts.')
    ->group(function () {
        Route::post('/changemail', 'changeMail')->name('change-mail');
        Route::get('/editmail/{token}', 'editMail')->name('edit-mail');
        Route::post('/editstatus', 'editStatus')->name('edit-status');
        Route::post('/editcolor', 'editColor')->name('edit-color');
        Route::post('/editpassword', 'editPassword')->name('edit-password');
        Route::post('/apikey', 'apikey')->name('apikey');
    });

/* Страницы сайта */
Route::controller(PageController::class)
    ->group(function () {
        Route::get('/faq', 'faq')->name('faq');
        Route::get('/statusfaq', 'statusfaq')->name('statusfaq');
        Route::get('/pages/{page?}', 'index')->where('page', '[\w\-]+')->name('pages');
        Route::get('/rules', 'rules')->name('rules');
        Route::get('/stickers', 'stickers')->name('stickers');
        Route::get('/stickers/{id}', 'stickersCategory')->name('stickers.category');
    });

/* Онлайн */
Route::controller(OnlineController::class)
    ->prefix('online')
    ->group(function () {
        Route::get('/', 'index')->name('online');
        Route::get('/all', 'all')->name('online.all');
    });

require __DIR__ . '/admin.php';

if (file_exists(app_path('Http/Controllers/InstallController.php'))) {
    Route::controller(InstallController::class)
        ->prefix('install')
        ->withoutMiddleware('web')
        ->group(function () {
            Route::get('/', 'index')->name('install');
            Route::get('/status', 'status')->name('install.status');
            Route::get('/migrate/next', 'migrateNext')->name('install.migrate-next');
            Route::get('/seed', 'seed')->name('install.seed');
            Route::match(['get', 'post'], '/account', 'account')->name('install.account');
            Route::get('/finish', 'finish')->name('install.finish');
        });
}
