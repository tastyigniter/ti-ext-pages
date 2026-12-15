<?php

declare(strict_types=1);

namespace Igniter\Pages\Tests\Classes;

use Igniter\Flame\Exception\ApplicationException;
use Igniter\Flame\Pagic\Model;
use Igniter\Main\Events\ThemeGetActiveEvent;
use Igniter\Main\Models\Theme;
use Igniter\Pages\Classes\PageManager;
use Igniter\Pages\Models\Page;
use Illuminate\Support\Facades\Event;

beforeEach(function(): void {
    Theme::syncAll();
});

it('initializes page with valid URL', function(): void {
    $url = 'about-us';

    $page = (new PageManager)->initPage($url);

    expect($page)->not->toBeNull()
        ->and($page->permalink)->toEqual($url)
        ->and($page['staticPage']->content)->not->toBeEmpty();
});

it('returns null for uninitialized page with invalid URL', function(): void {
    $url = 'invalid-url';

    expect((new PageManager)->initPage($url))->toBeNull();
});

it('gets page contents for initialized page', function(): void {
    $url = 'about-us';

    $pageManager = new PageManager;

    $page = $pageManager->initPage($url);

    expect($pageManager->getPageContents($page))->not->toBeEmpty();
});

it('gets empty page contents for non static page', function(): void {
    $url = 'empty-page';

    $pageManager = new PageManager;

    $page = $pageManager->initPage($url);

    expect($pageManager->getPageContents($page))->toBeNull();
});

it('throws exception when no active theme', function(): void {
    Event::forget(ThemeGetActiveEvent::eventName());
    Event::listen(ThemeGetActiveEvent::eventName(), fn(): string => 'invalid-theme');

    $url = 'about-us';

    $pageManager = new PageManager;

    expect(fn(): ?Model => $pageManager->initPage($url))->toThrow(ApplicationException::class);
});

it('lists page slugs for enabled pages', function(): void {
    $slugs = (new PageManager)->listPageSlugs();

    expect($slugs)->toContain('about-us', 'policy', 'terms-and-conditions');
});

it('never compiles static page content as a Blade template', function(): void {
    // Purify keeps the entity-encoded text; the content getter decodes it into a
    // <script> element, which renderPageContents() then removes entirely.
    $staticPage = Page::create([
        'title' => 'Blade probe',
        'permalink_slug' => 'blade-probe',
        'content' => '&lt;script&gt;{{ 7*191 }}&lt;/script&gt;',
        'status' => 1,
    ]);

    $pageManager = new PageManager;
    $page = $pageManager->initPage('blade-probe');

    expect($page)->not->toBeNull()
        ->and($page->markup)->toBe('')
        ->and($page->content)->toBe('')
        ->and((string)$pageManager->renderPageContents(null, $page))->not->toContain('1337')
        ->and(pagic()->renderSource($page, []))->not->toContain('1337')
        ->and($staticPage->exists)->toBeTrue();
});

it('serves a static page whose content cleans to nothing without running it', function(): void {
    Page::create([
        'title' => 'Blade probe',
        'permalink_slug' => 'blade-probe-http',
        'content' => '&lt;script&gt;{{ 7*191 }}&lt;/script&gt;',
        'status' => 1,
    ]);

    $response = $this->get('/blade-probe-http');

    expect($response->getContent())->not->toContain('1337');
});
