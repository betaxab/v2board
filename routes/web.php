<?php

use App\Services\ThemeService;
use Illuminate\Http\Request;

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

Route::get('/', function (Request $request) {
    if (config('v2board.app_url') && config('v2board.safe_mode_enable', 0)) {
        if ($request->server('HTTP_HOST') !== parse_url(config('v2board.app_url'))['host']) {
            abort(403);
        }
    }
    $renderParams = [
        'title' => config('v2board.app_name', 'V2Board'),
        'theme' => config('v2board.frontend_theme', 'default'),
        'version' => config('app.version'),
        'description' => config('v2board.app_description', 'V2Board is best'),
        'logo' => config('v2board.logo')
    ];

    if (!config("theme.{$renderParams['theme']}")) {
        $themeService = new ThemeService($renderParams['theme']);
        $themeService->init();
    }

    $renderParams['theme_config'] = config('theme.' . config('v2board.frontend_theme', 'default'));
    return view('theme::' . config('v2board.frontend_theme', 'default') . '.dashboard', $renderParams);
});

if (!empty(config('v2board.subscribe_path'))) {
    Route::get(config('v2board.subscribe_path'), 'V1\\Client\\ClientController@subscribe')->middleware('client');
}

$adminPath = config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key'))));

// 兼容试运行期间的 /v2 书签，跳转时保留筛选参数。
Route::get('/' . $adminPath . '/v2/{page?}', function (Request $request, ?string $page = null) use ($adminPath) {
    $target = '/' . $adminPath . ($page ? '/' . $page : '');
    $query = $request->getQueryString();
    return redirect($target . ($query ? '?' . $query : ''));
})->where('page', '[a-zA-Z0-9_-]+');

// 后台入口和子页面共用同一模板。
Route::get('/' . $adminPath . '/{path?}', function () use ($adminPath) {
    $script = public_path('assets/admin-v2/app.js');
    $style = public_path('assets/admin-v2/app.css');
    abort_unless(is_file($script) && is_file($style), 404);

    return response()->view('admin-v2', [
        'settings' => [
            'title' => config('v2board.app_name', 'V2Board'),
            'version' => config('app.version'),
            'secure_path' => $adminPath,
            'logo' => config('v2board.logo'),
            'background_url' => config('v2board.frontend_background_url'),
            'theme' => [
                'sidebar' => config('v2board.frontend_theme_sidebar', 'light'),
                'header' => config('v2board.frontend_theme_header', 'dark'),
                'color' => config('v2board.frontend_theme_color', 'default'),
            ],
        ],
        'scriptVersion' => filemtime($script),
        'styleVersion' => filemtime($style),
    ])->header('Cache-Control', 'private, no-store');
})->where('path', '.*');
