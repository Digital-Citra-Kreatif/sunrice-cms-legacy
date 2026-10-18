<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\URL;
use Spatie\ResponseCache\CacheProfiles\CacheAllSuccessfulGetRequests;
use Spatie\ResponseCache\Facades\ResponseCache;
use Spatie\ResponseCache\Middlewares\CacheResponse;
use Spatie\ResponseCache\ResponseCacheServiceProvider;
use Sunrice\Cache\FullPageCacheProfile;
use Sunrice\Facades\Sunrice;
use Sunrice\Frontend\RouteMatcher;
use Sunrice\Frontend\TemplateContext;
use Sunrice\Models\Entry;

use function Pest\Laravel\get;

$responseCacheMissing = ! class_exists(CacheAllSuccessfulGetRequests::class);

beforeEach(function () {
    RouteMatcher::flush();
    $this->pages = createCollection('pages', ['route' => '/{slug}', 'template' => 'sunrice::defaults.show']);
    createEntry($this->pages, 'About');
    createEntry($this->pages, 'Cart');
    // The shop's cart differs per visitor: keep it out of the full-page cache.
    Sunrice::cachePageUsing(fn (Request $request, ?TemplateContext $page) => $page?->entry?->translations->first()?->slug !== 'cart');
});

it('asks every hook with the rendered page', function () {
    $seen = [];
    Sunrice::cachePageUsing(function (Request $request, ?TemplateContext $page) use (&$seen) {
        $seen[] = [$request->path(), $page?->pageType];

        return true;
    });

    get('/about')->assertOk();
    expect(Sunrice::shouldCachePage(request()))->toBeTrue();
    get('/cart')->assertOk();
    expect(Sunrice::shouldCachePage(request()))->toBeFalse();

    // Outside a Sunrice page there is no page context.
    expect(Sunrice::shouldCachePage(Request::create('/elsewhere')))->toBeTrue()
        ->and($seen)->toBe([['about', 'entry'], ['elsewhere', null]]);
});

it('never caches signed previews or drafts shown to editors', function () {
    $entry = Entry::query()->firstOrFail();
    $url = URL::temporarySignedRoute('sunrice.frontend.preview', now()->addMinutes(30), ['entry' => $entry->id, 'locale' => 'id']);

    get($url)->assertOk();
    expect(request()->attributes->get('sunrice.preview'))->toBeTrue()
        ->and(Sunrice::shouldCachePage(request()))->toBeFalse();

    $draft = Request::create('/draft');
    $draft->attributes->set('sunrice.draft', true);
    expect(Sunrice::shouldCachePage($draft))->toBeFalse();
});

it('caches only what the default profile and every hook allow', function () {
    $profile = new FullPageCacheProfile;

    get('/about')->assertOk();
    expect($profile->shouldCacheResponse(new Response('ok', 200, ['Content-Type' => 'text/html'])))->toBeTrue()
        ->and($profile->shouldCacheResponse(new Response('no', 500, ['Content-Type' => 'text/html'])))->toBeFalse();

    get('/cart')->assertOk();
    expect($profile->shouldCacheResponse(new Response('ok', 200, ['Content-Type' => 'text/html'])))->toBeFalse();
})->skip($responseCacheMissing, 'spatie/laravel-responsecache is not installed');

it('becomes the cache profile unless the site set its own', function () {
    config(['responsecache.cache_profile' => CacheAllSuccessfulGetRequests::class]);
    FullPageCacheProfile::useUnlessConfigured();
    expect(config('responsecache.cache_profile'))->toBe(FullPageCacheProfile::class);

    config(['responsecache.cache_profile' => 'App\\Cache\\MyProfile']);
    FullPageCacheProfile::useUnlessConfigured();
    expect(config('responsecache.cache_profile'))->toBe('App\\Cache\\MyProfile');
})->skip($responseCacheMissing, 'spatie/laravel-responsecache is not installed');

it('leaves pages a hook refuses out of the full-page cache', function () {
    app()->register(ResponseCacheServiceProvider::class);
    config(['sunrice.cache.full_page' => true, 'responsecache.enabled' => true, 'responsecache.cache.store' => 'array']);
    FullPageCacheProfile::useUnlessConfigured();
    // What the service provider adds to the frontend routes when full_page is on at boot.
    app(Kernel::class)->appendMiddlewareToGroup('web', CacheResponse::class);

    get('/about')->assertOk();
    get('/cart')->assertOk();

    expect(ResponseCache::hasBeenCached(Request::create('/about')))->toBeTrue()
        ->and(ResponseCache::hasBeenCached(Request::create('/cart')))->toBeFalse();
})->skip($responseCacheMissing, 'spatie/laravel-responsecache is not installed');

it('skips the cache for requests carrying flashed session data', function () {
    $request = Request::create('/about');
    $request->setLaravelSession(app('session.store'));
    expect(Sunrice::bypassesPageCache($request))->toBeFalse();

    // Old form input and messages from the last request (e.g. a comment form's
    // refilled name and email) must never be stored for other visitors.
    $request->session()->flash('_old_input', ['author_email' => 'me@example.com']);
    expect(Sunrice::bypassesPageCache($request))->toBeTrue()
        ->and(Sunrice::shouldCachePage($request))->toBeFalse();

    $request->session()->ageFlashData();
    expect(Sunrice::bypassesPageCache($request))->toBeTrue();

    $request->session()->ageFlashData();
    expect(Sunrice::bypassesPageCache($request))->toBeFalse();
});

it('lets packages bypass the cache for some visitors', function () {
    Sunrice::bypassPageCacheUsing(fn (Request $request) => $request->cookies->has('cart'));

    $shopper = Request::create('/about', cookies: ['cart' => 'abc']);
    expect(Sunrice::bypassesPageCache($shopper))->toBeTrue()
        ->and(Sunrice::shouldCachePage($shopper))->toBeFalse()
        ->and(Sunrice::bypassesPageCache(Request::create('/about')))->toBeFalse();
});

it('takes the shortest page lifetime a hook asks for', function () {
    expect(Sunrice::pageCacheLifetime(Request::create('/about')))->toBeNull();

    Sunrice::pageCacheLifetimeUsing(fn (Request $request, ?TemplateContext $page) => null);
    Sunrice::pageCacheLifetimeUsing(fn (Request $request, ?TemplateContext $page) => $request->is('products/*') ? 300 : null);
    Sunrice::pageCacheLifetimeUsing(fn (Request $request, ?TemplateContext $page) => $request->is('products/sale') ? 60 : null);

    expect(Sunrice::pageCacheLifetime(Request::create('/about')))->toBeNull()
        ->and(Sunrice::pageCacheLifetime(Request::create('/products/shoe')))->toBe(300)
        ->and(Sunrice::pageCacheLifetime(Request::create('/products/sale')))->toBe(60);
});

it('neither serves nor stores cached pages for bypassed visitors, and shortens lifetimes', function () {
    app()->register(ResponseCacheServiceProvider::class);
    config(['sunrice.cache.full_page' => true, 'responsecache.enabled' => true, 'responsecache.cache.store' => 'array',
        'responsecache.cache.lifetime_in_seconds' => 3600]);
    FullPageCacheProfile::useUnlessConfigured();
    app(Kernel::class)->appendMiddlewareToGroup('web', CacheResponse::class);
    Sunrice::bypassPageCacheUsing(fn (Request $request) => $request->cookies->has('cart'));
    Sunrice::pageCacheLifetimeUsing(fn (Request $request, ?TemplateContext $page) => $page?->entry ? 120 : null);

    $profile = new FullPageCacheProfile;
    expect($profile->cacheLifetimeInSeconds(Request::create('/elsewhere')))->toBe(3600);
    get('/about')->assertOk();
    expect($profile->cacheLifetimeInSeconds(request()))->toBe(120);

    // A visitor with flashed input renders the page fresh and it isn't stored.
    ResponseCache::clear();
    $this->withSession(['_flash.old' => ['_old_input'], '_old_input' => ['author_email' => 'me@example.com']])->get('/about')->assertOk();
    expect(ResponseCache::hasBeenCached(Request::create('/about')))->toBeFalse();
    $this->flushSession();
    get('/about')->assertOk();
    expect(ResponseCache::hasBeenCached(Request::create('/about')))->toBeTrue();

    // A shopper with a cart isn't served the anonymous copy.
    $this->withUnencryptedCookie('cart', 'abc')->get('/about')->assertOk();
    expect($profile->enabled(request()))->toBeFalse();
})->skip($responseCacheMissing, 'spatie/laravel-responsecache is not installed');
