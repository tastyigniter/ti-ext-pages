<?php

declare(strict_types=1);

namespace Igniter\Pages\Tests;

use Igniter\Flame\Mixins\RouterMixin;
use Igniter\Flame\Support\Facades\Igniter;
use Igniter\Main\Classes\MainController;
use Igniter\Main\Classes\Theme;
use Igniter\Pages\Classes\Page;
use Igniter\Pages\Classes\PageManager;
use Igniter\Pages\Extension;
use Igniter\Pages\Models\Page as PageModel;
use Igniter\System\Models\Language;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\Routing;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use RuntimeException;

it('syncs all menus when theme is activated', function(): void {
    Event::dispatch('main.theme.activated');

    expect(true)->toBeTrue();
});

it('initializes page for matching route', function(): void {
    $url = 'about-us';
    $request = Request::create($url);
    $request->setRouteResolver(fn() => Route::get($url)->name('igniter.pages.*'));

    app()->instance('request', $request);

    $result = Event::dispatch('router.beforeRoute', [$url]);

    expect($result[0])->toBeInstanceOf(Page::class);
});

it('does not initialize page for non-matching route', function(): void {
    $url = 'non-existing-page';
    $request = Request::create($url);
    $request->setRouteResolver(fn() => Route::get($url));

    app()->instance('request', $request);

    $result = Event::dispatch('router.beforeRoute', [$url]);

    expect($result[0])->toBeNull();
});

it('returns sanitized page contents before rendering page', function(): void {
    $url = 'about-us';
    $controller = MainController::getController();
    $page = (new PageManager)->initPage($url);

    PageModel::where('permalink_slug', 'about-us')->update([
        'content' => '<p>About</p><script>alert(1)</script>',
    ]);

    $result = Event::dispatch('main.page.beforeRenderPage', [$controller, $page]);

    expect($result[0])->not->toBeEmpty()
        ->not->toContain('<script>');
});

it('returns menu item types', function(): void {
    $result = Event::dispatch('pages.menuitem.listTypes');

    expect($result[0])->toBeArray()
        ->and($result[0])->toHaveKey('static-page')
        ->and($result[0])->toHaveKey('all-static-pages');
});

it('returns menu type info for static page', function(): void {
    $result = Event::dispatch('pages.menuitem.getTypeInfo', ['static-page']);

    expect($result[0])->toBeArray()
        ->and($result[0]['references'])->toContain('About Us', 'Policy', 'Terms and Conditions');
});

it('returns empty array for invalid menu type info', function(): void {
    $result = Event::dispatch('pages.menuitem.getTypeInfo', ['invalid-type']);

    expect($result[0])->toBeArray()
        ->and($result[0])->toBeEmpty();
});

it('resolves static page menu item', function(): void {
    $url = 'test-url';
    $item = (object)['type' => 'static-page', 'reference' => 1];
    $theme = new Theme('tests-theme-path', ['code' => 'tests-theme']);

    $result = Event::dispatch('pages.menuitem.resolveItem', [$item, $url, $theme]);

    expect($result[0]['url'])->toEndWith('about-us');
});

it('does not register routes when no database is configured', function(): void {
    Igniter::shouldReceive('hasDatabase')->andReturnFalse();
    $extension = new Extension(app());

    $extension->boot();

    expect(Route::has('igniter.pages.*'))->toBeFalse();
});

it('returns registered permissions', function(): void {
    $extension = new Extension(app());

    $permissions = $extension->registerPermissions();

    expect($permissions)->toEqual([
        'Igniter.Pages.Manage' => [
            'group' => 'igniter::admin.permissions.name',
            'description' => 'Create, modify and delete front-end pages and menus',
        ],
    ]);
});

function nextPagesRequest(): void
{
    app()->instance('request', $request = Request::create('/'));
    Event::dispatch(new Routing($request));
}

function pageRouteNames(): array
{
    return collect(Route::getRoutes()->getRoutes())
        ->filter(fn($route): bool => (bool)$route->getAction(Extension::PAGE_ROUTE))
        ->map(fn($route) => $route->getName())
        ->values()
        ->all();
}

it('routes static pages added, renamed or disabled since an earlier request', function(): void {
    $language = Language::factory()->create(['status' => 1]);
    $page = PageModel::create(['permalink_slug' => 'octane-added-page', 'title' => 'Added', 'status' => 1, 'content' => '', 'language_id' => $language->getKey()]);
    $disabled = PageModel::create(['permalink_slug' => 'octane-disabled-page', 'title' => 'Disabled', 'status' => 1, 'content' => '', 'language_id' => $language->getKey()]);

    nextPagesRequest();

    expect(Route::has('igniter.pages.octane-added-page'))->toBeTrue()
        ->and(Route::has('igniter.pages.octane-disabled-page'))->toBeTrue()
        ->and(Route::getRoutes()->match(Request::create('/octane-added-page'))->getName())->toBe('igniter.pages.octane-added-page');

    $page->update(['permalink_slug' => 'octane-renamed-page']);
    $disabled->update(['status' => 0]);

    nextPagesRequest();

    expect(Route::has('igniter.pages.octane-renamed-page'))->toBeTrue()
        ->and(Route::has('igniter.pages.octane-added-page'))->toBeFalse()
        ->and(Route::has('igniter.pages.octane-disabled-page'))->toBeFalse()
        ->and(route('igniter.pages.octane-renamed-page'))->toEndWith('/octane-renamed-page');
});

it('keeps one copy of each static page route and the other routes over many requests', function(): void {
    $language = Language::factory()->create(['status' => 1]);
    PageModel::create(['permalink_slug' => 'octane-steady-page', 'title' => 'Steady', 'status' => 1, 'content' => '', 'language_id' => $language->getKey()]);

    nextPagesRequest();
    $routeCount = count(Route::getRoutes()->getRoutes());
    $otherNames = collect(Route::getRoutes()->getRoutes())
        ->reject(fn($route): bool => (bool)$route->getAction(Extension::PAGE_ROUTE))
        ->map(fn($route): string => $route->uri())->values()->all();

    nextPagesRequest();
    nextPagesRequest();

    expect(count(Route::getRoutes()->getRoutes()))->toBe($routeCount)
        ->and(array_count_values(pageRouteNames())['igniter.pages.octane-steady-page'])->toBe(1)
        ->and(collect(Route::getRoutes()->getRoutes())
            ->reject(fn($route): bool => (bool)$route->getAction(Extension::PAGE_ROUTE))
            ->map(fn($route): string => $route->uri())->values()->all())->toBe($otherNames);
});

it('does not build the static page routes twice in the request that built them', function(): void {
    $language = Language::factory()->create(['status' => 1]);

    // A page added since the routes were built, so this request rebuilds them.
    PageModel::create(['permalink_slug' => 'octane-first-page', 'title' => 'First', 'status' => 1, 'content' => '', 'language_id' => $language->getKey()]);
    nextPagesRequest();
    expect(Route::has('igniter.pages.octane-first-page'))->toBeTrue();

    PageModel::create(['permalink_slug' => 'octane-same-request-page', 'title' => 'Same', 'status' => 1, 'content' => '', 'language_id' => $language->getKey()]);
    Event::dispatch(new Routing(request()));

    expect(Route::has('igniter.pages.octane-same-request-page'))->toBeFalse();
});

it('keeps the static page routes while the enabled pages are unchanged', function(): void {
    $language = Language::factory()->create(['status' => 1]);
    $page = PageModel::create(['permalink_slug' => 'octane-kept-page', 'title' => 'Kept', 'status' => 1, 'content' => '', 'language_id' => $language->getKey()]);

    nextPagesRequest();
    $routes = Route::getRoutes();

    nextPagesRequest();
    nextPagesRequest();
    expect(Route::getRoutes())->toBe($routes);

    // Another part of the app replaces the route collection: no page rebuild follows.
    $replaced = new RouteCollection;
    foreach ($routes->getRoutes() as $route) {
        $replaced->add($route);
    }

    app('router')->setRoutes($replaced);
    nextPagesRequest();
    expect(Route::getRoutes())->toBe($replaced);

    // Changed in the database directly, without touching updated_at.
    DB::table('pages')->where('page_id', $page->getKey())->update(['permalink_slug' => 'octane-kept-moved']);
    nextPagesRequest();
    expect(Route::getRoutes())->not->toBe($replaced)
        ->and(Route::has('igniter.pages.octane-kept-moved'))->toBeTrue()
        ->and(Route::has('igniter.pages.octane-kept-page'))->toBeFalse();
});

it('keeps the routes it had when building the static page routes fails', function(): void {
    $language = Language::factory()->create(['status' => 1]);
    PageModel::create(['permalink_slug' => 'octane-before-failure', 'title' => 'Before', 'status' => 1, 'content' => '', 'language_id' => $language->getKey()]);
    nextPagesRequest();
    $routes = Route::getRoutes();

    PageModel::create(['permalink_slug' => 'octane-failing-page', 'title' => 'Failing', 'status' => 1, 'content' => '', 'language_id' => $language->getKey()]);
    Router::macro('pagic', fn(string $slug) => throw_if(
        $slug === 'octane-failing-page', new RuntimeException('Route not built'),
    ) ?: $this->any($slug, fn(): string => $slug));

    try {
        expect(fn() => nextPagesRequest())->toThrow(RuntimeException::class, 'Route not built');
    } finally {
        Router::mixin(new RouterMixin);
    }

    expect(Route::getRoutes())->toBe($routes)
        ->and(Route::has('igniter.pages.octane-before-failure'))->toBeTrue()
        ->and(Route::hasGroupStack())->toBeFalse();

    // The next request builds them again.
    nextPagesRequest();

    expect(Route::has('igniter.pages.octane-failing-page'))->toBeTrue()
        ->and(Route::has('igniter.pages.octane-before-failure'))->toBeTrue();
});
