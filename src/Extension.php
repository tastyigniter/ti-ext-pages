<?php

declare(strict_types=1);

namespace Igniter\Pages;

use Igniter\Flame\Support\Facades\Igniter;
use Igniter\Pages\Classes\MenuManager;
use Igniter\Pages\Classes\Page as StaticPage;
use Igniter\Pages\Classes\PageManager;
use Igniter\Pages\Models\Menu;
use Igniter\Pages\Models\MenuItem;
use Igniter\Pages\Models\Observers\MenuObserver;
use Igniter\Pages\Models\Observers\PageObserver;
use Igniter\Pages\Models\Page;
use Igniter\System\Classes\BaseExtension;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Routing\Events\Routing;
use Illuminate\Routing\Route as IlluminateRoute;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Override;
use Stevebauman\Purify\PurifyServiceProvider;
use Throwable;
use WeakMap;

class Extension extends BaseExtension
{
    /** Route action key marking the static page routes, so they can be rebuilt in place. */
    public const string PAGE_ROUTE = 'igniterPagesRoute';

    /** Request attribute set when the static page routes were built during the current request. */
    protected const string ROUTES_BUILT_ATTRIBUTE = 'igniter.pages.routesBuilt';

    /**
     * The enabled page slugs each router's static page routes were built from. Keyed by the router
     * (one per worker, or per test application), which keeps its routes between requests.
     *
     * @var WeakMap<Router, array>|null
     */
    protected static ?WeakMap $builtWith = null;

    protected array $morphMap = [
        'pages' => Page::class,
        'static_menus' => Menu::class,
        'static_menu_items' => MenuItem::class,
    ];

    protected $observers = [
        Page::class => PageObserver::class,
        Menu::class => MenuObserver::class,
    ];

    #[Override]
    public function register(): void
    {
        parent::register();

        $this->app->register(PurifyServiceProvider::class);

        // Scoped: it keeps the menus' themes, which must not outlive the request (see TI-16).
        $this->app->scoped(MenuManager::class);
        $this->app->singleton(PageManager::class);
    }

    #[Override]
    public function boot(): void
    {
        Event::listen('main.theme.activated', function(): void {
            Menu::syncAll();
        });

        Event::listen('router.beforeRoute', function($url) {
            if (!request()->routeIs('igniter.pages.*')) {
                return;
            }

            return resolve(PageManager::class)->initPage($url);
        });

        Event::listen('main.page.beforeRenderPage', fn($controller, $page): ?string => resolve(PageManager::class)->renderPageContents($controller->getTheme(), $page));

        Event::listen('pages.menuitem.listTypes', fn(): array => [
            'static-page' => 'igniter.pages::default.menu.text_static_page',
            'all-static-pages' => 'igniter.pages::default.menu.text_all_static_pages',
        ]);

        Event::listen('pages.menuitem.getTypeInfo', function($type): ?array {
            if ($type == 'static-page') {
                return StaticPage::getMenuTypeInfo($type);
            }

            return [];
        });

        Event::listen('pages.menuitem.resolveItem', function($item, string $url, $theme) {
            if ($theme && ($item->type == 'static-page' || $item->type == 'all-static-pages')) {
                return StaticPage::resolveMenuItem($item, $url, $theme);
            }
        });

        Relation::morphMap(['pages' => Page::class]);

        $this->defineRoutes();

        Event::listen(Routing::class, function(): void {
            $this->refreshRoutes();
        });
    }

    #[Override]
    public function registerNavigation(): array
    {
        return [
            'design' => [
                'child' => [
                    'pages' => [
                        'priority' => 15,
                        'class' => 'pages',
                        'href' => admin_url('igniter/pages/pages'),
                        'title' => lang('admin::lang.side_menu.page'),
                        'permission' => 'Igniter.Pages.*',
                    ],
                ],
            ],
        ];
    }

    #[Override]
    public function registerPermissions(): array
    {
        return [
            'Igniter.Pages.Manage' => [
                'group' => 'igniter::admin.permissions.name',
                'description' => 'Create, modify and delete front-end pages and menus',
            ],
        ];
    }

    protected function defineRoutes()
    {
        if (!Igniter::hasDatabase()) {
            return;
        }

        request()->attributes->set(self::ROUTES_BUILT_ATTRIBUTE, true);

        $slugs = $this->enabledPageSlugs();
        $failure = null;
        Route::middleware(config('igniter-routes.middleware', []))
            ->domain(config('igniter-routes.domain'))
            ->name('igniter.pages.')
            ->prefix(Igniter::uri())
            ->group(function(Router $router) use ($slugs, &$failure): void {
                try {
                    collect($slugs)->each(function($slug) use ($router): void {
                        $route = $router->pagic($slug)->name($slug);
                        $route->setAction(array_merge($route->getAction(), [self::PAGE_ROUTE => true]));
                    });
                } catch (Throwable $throwable) {
                    // Rethrown once the group has ended, so a worker's router keeps no group attributes.
                    $failure = $throwable;
                }
            });

        if ($failure instanceof Throwable) {
            throw $failure;
        }

        static::builtWith()[app('router')] = $slugs;
    }

    /**
     * Builds the static page routes again for the current request, in place of the ones built
     * before, so pages added, renamed or disabled since are routed as they are now.
     *
     * Long-running workers such as Octane register routes once, when they boot. The routes are
     * rebuilt only when the enabled pages' slugs differ from the ones they were built from.
     * Nothing is done when the routes were built during this request (FPM boots the application
     * in the request it handles) or when the routes are cached.
     */
    public function refreshRoutes(): void
    {
        $router = app('router');
        $existingRoutes = $router->getRoutes();
        if (
            app()->routesAreCached()
            || !$existingRoutes instanceof RouteCollection
            || request()->attributes->get(self::ROUTES_BUILT_ATTRIBUTE)
            || !Igniter::hasDatabase()
            || (static::builtWith()[$router] ?? null) === $this->enabledPageSlugs()
        ) {
            return;
        }

        $otherRoutes = [];
        $position = null;
        foreach ($existingRoutes->getRoutes() as $route) {
            if ($route->getAction(self::PAGE_ROUTE)) {
                $position ??= count($otherRoutes);

                continue;
            }

            $otherRoutes[] = $route;
        }

        // Build the page routes on their own, then put them back among the other routes.
        // A worker keeps its router between requests, so never leave it without its routes.
        try {
            $router->setRoutes(new RouteCollection);
            $this->defineRoutes();
            $pageRoutes = $router->getRoutes()->getRoutes();
        } catch (Throwable $throwable) {
            $router->setRoutes($existingRoutes);

            throw $throwable;
        }

        $position ??= count($otherRoutes);
        $routes = new RouteCollection;
        foreach (array_merge(
            array_slice($otherRoutes, 0, $position),
            $pageRoutes,
            array_slice($otherRoutes, $position),
        ) as $route) {
            /** @var IlluminateRoute $route */
            $routes->add($route);
        }

        // Replaces the collection, with its name and action lookups, for route matching and URLs.
        $router->setRoutes($routes);
    }

    protected function enabledPageSlugs(): array
    {
        return resolve(PageManager::class)->listPageSlugs()->all();
    }

    /**
     * @return WeakMap<Router, array>
     */
    protected static function builtWith(): WeakMap
    {
        return static::$builtWith ??= new WeakMap;
    }
}
