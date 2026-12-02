<?php

namespace App\Providers\Filament;

use App\Domain\Loyalty\Http\Controllers\AdminLoyaltyPreviewController;
use App\Domain\Tenancy\ShopHosts;
use App\Domain\Upsell\Http\Controllers\AdminUpsellPreviewController;
use App\Domain\Upsell\Http\Controllers\PostPurchaseController;
use App\Domain\Upsell\Rendering\UpsellCardPresenter;
use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Auth\TwoFactorChallenge;
use App\Filament\Pages\Insights\Joins;
use App\Filament\Pages\TwoFactorSecurity;
use App\Filament\Search\TenantGlobalSearchProvider;
use App\Http\Controllers\Admin\AdminAccountPreviewController;
use App\Http\Controllers\Admin\AdminCustomerAccountViewController;
use App\Http\Middleware\BindDevTenant;
use App\Http\Middleware\BindTenantFromUser;
use App\Http\Middleware\DevAutoLogin;
use App\Http\Middleware\EmbeddedAuthenticate;
use App\Http\Middleware\EnsureEmbeddedSession;
use App\Http\Middleware\PersistEmbeddedContext;
use App\Http\Middleware\RequireTwoFactorEnrollment;
use App\Http\Middleware\ResolveShopFromHost;
use App\Http\Middleware\SetAdminLocale;
use App\Support\RequestedShop;
use App\Support\Ui\PanelAccess;
use BezhanSalleh\FilamentLanguageSwitch\LanguageSwitch;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\MenuItem;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Assets\Css;
use Filament\Support\Assets\Js;
use Filament\Support\Colors\Color;
use Filament\Support\Facades\FilamentAsset;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View as ViewFacade;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * The Recharge-skinned admin panel. Owns the brand, the off-white surface, the
 * token-backed theme (loaded as a published CSS asset — Vite-free, see
 * build-theme.mjs), the nav-group order, the EN/HE language switch, and the RTL
 * <html dir> flip. CONST-at-top: the nav group order is data, not scattered
 * ->navigationSort() calls.
 *
 * Tokens live ONLY in resources/css/filament/admin/theme.css; here we just point
 * Filament's primary ramp at the brand blue and register the published sheet.
 */
class AdminPanelProvider extends PanelProvider
{
    // === CONSTANTS ===
    /** The app ships as LETS; this is the accessible name behind the logo lockup. */
    public const BRAND_NAME = 'Let’s Subscribe';

    public const THEME_ASSET_ID = 'rc-admin-theme';

    public const THEME_ASSET_PATH = 'css/rc-admin.css';

    /**
     * The campaign composer's live-preview script — a PANEL asset, not an inline
     * script beside its component: the panel is SPA-mode, and a body <script> is
     * not executed when wire:navigate swaps a page in, so the component's
     * factory would exist after a hard refresh and be undefined after a sidebar
     * click (an Alpine error on x-data, a permanently blank preview).
     */
    public const CAMPAIGN_PREVIEW_ASSET_ID = 'rc-campaign-preview';

    public const CAMPAIGN_PREVIEW_ASSET_PATH = 'js/rc-campaign-preview.js';

    /** Expands any sidebar group a browser remembers as collapsed (public/js/rc-sidebar-groups.js). */
    public const SIDEBAR_GROUPS_ASSET_ID = 'rc-sidebar-groups';

    public const SIDEBAR_GROUPS_ASSET_PATH = 'js/rc-sidebar-groups.js';

    /** The analytics screens' bar + line charts (public/js/rc-insights-charts.js) — a panel asset for SPA mode. */
    public const INSIGHTS_CHARTS_ASSET_ID = 'rc-insights-charts';

    public const INSIGHTS_CHARTS_ASSET_PATH = 'js/rc-insights-charts.js';

    /** Standalone brand files for slots that cannot render Blade (favicon, docs). */
    public const LOGO_PATH = 'images/lets-logo.svg';

    public const MARK_PATH = 'images/lets-mark.svg';

    public const LOCALES = ['en', 'he'];

    /** Horizon's dashboard — on the platform root host, never a shop host. */
    public const HORIZON_PATH = '/horizon';

    /** The LETS panel's sidebar: 272px (theme.css --rc-sidebar-w). */
    public const SIDEBAR_WIDTH = '17rem';

    /** Top-bar search: wait for a pause in typing, and focus on Ctrl/Cmd+K. */
    public const SEARCH_DEBOUNCE = '300ms';

    public const SEARCH_KEY_BINDINGS = ['mod+k'];

    /** The brand accent: ink (theme.css --rc-blue — the LETS Agent panel language). */
    public const BRAND_ACCENT = '#0B0B0C';

    /** Status hues — theme.css --rc-green / --rc-amber / --rc-red. */
    public const STATUS_SUCCESS = '#157F3D';

    public const STATUS_WARNING = '#9A5B00';

    public const STATUS_DANGER = '#B42318';

    /** Cool neutral ramp (RGB triplets, Filament's format) — theme.css --gray-*. */
    public const WARM_GRAY = [
        50 => '246, 246, 247',
        100 => '239, 239, 241',
        200 => '228, 228, 231',
        300 => '210, 210, 215',
        400 => '163, 163, 171',
        500 => '100, 100, 108',
        600 => '77, 77, 84',
        700 => '52, 52, 58',
        800 => '29, 29, 32',
        900 => '11, 11, 12',
        950 => '5, 5, 6',
    ];

    /**
     * The LETS panel pair, in ONE request: Google Sans draws Latin and the digits
     * (it has no Hebrew glyphs), Heebo draws Hebrew. theme.css lists them in that
     * order, so every character falls to the face that has it.
     */
    public const FONT_FAMILY = 'Google Sans';

    public const FONT_URL = 'https://fonts.googleapis.com/css2?family=Google+Sans:wght@400;500;600;700&family=Heebo:wght@400;500;600;700;800&display=swap';

    /**
     * Sidebar nav-group order (docs/ux/01-navigation.md). Resources/pages declare
     * their group by the *translated* label; the panel renders groups in this
     * order. Keys are nav.group.* translation keys.
     */
    public const NAV_GROUP_ORDER = [
        // Platform group: ONLY ever visible to a platform admin (ShopResource gates
        // its own nav registration on the role). Listed first so the owner's Shops
        // list sits at the top; merchants never see this group at all.
        'nav.group.platform',
        // The merchant's analytics screens lead the sidebar: joins, active
        // subscriptions, churn, abandoned carts, forecast, payment problems.
        'nav.group.insights',
        'nav.group.customers',
        'nav.group.products',
        'nav.group.payments',
        'nav.group.upsell',
        'nav.group.settings',
    ];

    public function boot(): void
    {
        // EN default, HE second. The switch sits in the topbar; flips to RTL.
        // Text labels (no flag image URLs — the package's flags() expects asset
        // URLs, not emoji; labels read cleanly and stay on-brand).
        LanguageSwitch::configureUsing(function (LanguageSwitch $switch): void {
            $switch->locales(self::LOCALES)
                ->labels(['en' => 'English', 'he' => 'עברית']);
        });
    }

    /**
     * The theme stylesheet URL with a content cache-buster. The bundle is registered
     * by URL (not a Filament-managed local asset), so without a ?v= query a browser
     * keeps serving a STALE rc-admin.css after the tokens/components change — the page
     * then renders with the OLD CSS (unstyled tabs, unsized icons) even though prod
     * serves the correct file. filemtime changes on every deploy, so the URL changes
     * whenever the bundle does and the browser re-fetches; it stays cacheable otherwise.
     */
    private static function themeAssetUrl(): string
    {
        return self::versionedAssetUrl(self::THEME_ASSET_PATH);
    }

    /** A public asset URL with a content cache-buster (see themeAssetUrl's note). */
    private static function versionedAssetUrl(string $assetPath): string
    {
        $url = asset($assetPath);
        $path = public_path($assetPath);

        return is_file($path) ? $url.'?v='.filemtime($path) : $url;
    }

    public function panel(Panel $panel): Panel
    {
        // HTTPS FIRST — panel() runs in the REGISTER phase, BEFORE TrustProxies
        // (middleware) and BEFORE AppServiceProvider::boot()'s forceScheme. Behind
        // Railway's TLS-terminating proxy the register-phase request scheme is http,
        // so the asset()/favicon() URLs below would bake http:// and the browser blocks
        // them as mixed content on the https page (unstyled admin). Force https here,
        // before any URL is generated.
        if ($this->app->environment('production')) {
            URL::forceScheme('https');
        }

        // The brand blue: re-map Filament's primary onto BRAND_ACCENT so native
        // components inherit it. The full --rc-* ramp is re-pointed in theme.css.
        FilamentAsset::register([
            Css::make(self::THEME_ASSET_ID, self::themeAssetUrl()),
            Js::make(self::CAMPAIGN_PREVIEW_ASSET_ID, self::versionedAssetUrl(self::CAMPAIGN_PREVIEW_ASSET_PATH)),
            // Clears a stale remembered "collapsed" sidebar group (groups are not
            // collapsible here, yet Filament honours the remembered state).
            Js::make(self::SIDEBAR_GROUPS_ASSET_ID, self::versionedAssetUrl(self::SIDEBAR_GROUPS_ASSET_PATH)),
            Js::make(self::INSIGHTS_CHARTS_ASSET_ID, self::versionedAssetUrl(self::INSIGHTS_CHARTS_ASSET_PATH)),
        ]);

        // RTL is automatic: Filament reads <html dir> from the translation key
        // filament-panels::layout.direction, whose bundled `he` value is "rtl".
        // SetAdminLocale sets the locale → the whole shell mirrors. Logical CSS
        // properties do the rest (no per-screen left/right anywhere).

        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            // Password login with a second step for users who enabled an
            // authenticator app (Pages\Auth\Login → TwoFactorChallenge).
            ->login(Login::class)
            // Account → Security (two-factor) lives in the user menu: it belongs
            // to the person, not the shop, so it is not a sidebar item.
            ->userMenuItems([
                MenuItem::make()
                    ->label(fn (): string => __('two_factor.page.menu'))
                    ->icon('heroicon-o-shield-check')
                    ->url(fn (): string => TwoFactorSecurity::getUrl()),
            ])
            // Home is the /admin landing (PanelHome, approved 2026-11-23): it sends a
            // merchant to Overview → Joins and a platform admin who has not entered a
            // shop to the Shops list — the logo never lands anyone on a 403.
            ->homeUrl(fn (): string => \App\Filament\Pages\PanelHome::getUrl())
            ->brandName(self::BRAND_NAME)
            // The brand slot renders the LETS lockup (inline SVG mark + wordmark in
            // the panel font) instead of the app name as text — brandName stays as
            // the accessible name Filament uses for the alt/title.
            ->brandLogo(fn (): View => view('components.rc.logo'))
            ->favicon(asset(self::MARK_PATH))
            ->colors([
                // Recharge palette (docs/ux/00-design-system.md): blue primary +
                // a warm neutral ramp that sits on the #F8F8F5 canvas. theme.css
                // declares the same ramps; this keeps Filament's inline vars equal.
                'primary' => Color::hex(self::BRAND_ACCENT),
                'gray' => self::WARM_GRAY,
                // Filament's own badges, toggles and notifications speak the
                // same status palette as the rc-badge (theme.css 1.3).
                'success' => Color::hex(self::STATUS_SUCCESS),
                'warning' => Color::hex(self::STATUS_WARNING),
                'danger' => Color::hex(self::STATUS_DANGER),
                'info' => Color::hex(self::BRAND_ACCENT),
            ])
            // Google Sans + Heebo from one stylesheet; theme.css sets the stack
            // ("Google Sans", "Heebo") so Hebrew falls through to Heebo.
            ->font(self::FONT_FAMILY, url: self::FONT_URL)
            // LIGHT ONLY. Left on, Filament follows the visitor's OS theme
            // (ThemeMode::System) and a merchant whose computer is in dark mode
            // got an all-black panel the LETS tokens were never drawn for. Off,
            // Filament also writes theme=light over any remembered "dark" choice
            // and drops the theme switcher from the user menu.
            ->darkMode(false)
            // The LETS panel's shell: a 272px ink sidebar whose group headings
            // are labels, not accordions.
            ->sidebarWidth(self::SIDEBAR_WIDTH)
            ->collapsibleNavigationGroups(false)
            // The top bar's search: customers, subscriptions and orders of the
            // BOUND shop only (TenantGlobalSearchProvider fails closed without
            // one). Drawn at the start of the bar by App\Livewire\TopbarSearch.
            ->globalSearch(TenantGlobalSearchProvider::class)
            ->globalSearchDebounce(self::SEARCH_DEBOUNCE)
            ->globalSearchKeyBindings(self::SEARCH_KEY_BINDINGS)
            ->renderHook(
                PanelsRenderHook::TOPBAR_START,
                fn (): View => ViewFacade::make('filament.partials.topbar-start'),
            )
            // Bell (failed charges + documents needing attention) and help,
            // before the language pill and the user menu.
            ->renderHook(
                PanelsRenderHook::GLOBAL_SEARCH_BEFORE,
                fn (): View => ViewFacade::make('filament.partials.topbar-actions'),
            )
            // SPA navigation (wire:navigate): swap only the page content over AJAX +
            // keep the shell, assets, fonts, and (when embedded) App Bridge alive across
            // tab switches — instead of a FULL page reload per navigation (re-downloading
            // assets, re-running the whole middleware stack, re-rendering the shell + its
            // per-page Shop queries). This is the big nav-latency win. The external
            // /horizon link is a normal new-tab link (shouldOpenInNewTab), so SPA never
            // tries to intercept it.
            ->spa()
            // Persistent "Viewing as {shop} — Exit" banner: rendered at the top of
            // the panel body ONLY while a platform admin is entered into a shop
            // (PlatformContext). The Blade renders nothing otherwise, so a merchant
            // never sees it. rc-token classes only — zero inline CSS.
            ->renderHook(
                PanelsRenderHook::BODY_START,
                fn (): View => ViewFacade::make('filament.platform.viewing-as-banner'),
            )
            // Shopify App Bridge, FIRST in <head>, for embedded sessions ONLY (the
            // partial is a no-op without a Shopify `host`). Loading it makes Shopify
            // issue a session token and auto-attach it to backend requests, which
            // EmbeddedAuthenticate verifies → managed install + merchant auto-login.
            ->renderHook(
                PanelsRenderHook::HEAD_START,
                fn (): View => ViewFacade::make('filament.embedded.app-bridge'),
            )
            // WordPress (WooCommerce) embed marker. Emits a single inert <meta> for
            // a session that arrived through /embed/woocommerce/{token}; the theme
            // sheet keys on it to drop the chrome wp-admin already provides (the
            // user menu + the language switch). Renders NOTHING for a standalone
            // login or the Shopify embed, so those are untouched.
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): View => ViewFacade::make('filament.embedded.woocommerce'),
            )
            // The store this session works on, pinned at the foot of the sidebar
            // (the approved sketch): its name and platform, so a platform admin
            // entered into a shop — or a merchant with two — never loses track.
            // Renders nothing without a bound tenant. rc-token classes only.
            ->renderHook(
                PanelsRenderHook::SIDEBAR_FOOTER,
                fn (): View => ViewFacade::make('filament.partials.sidebar-shop'),
            )
            // Platform-admin SHOP SWITCHER in the top bar, just left of the user menu.
            // The Blade renders nothing for a merchant (one shop, no switching), so only
            // the owner sees it. Lets the owner see + change which shop they are entered
            // into from ANY page (the Shopify-style store switcher). rc-token classes
            // only — zero inline CSS.
            ->renderHook(
                PanelsRenderHook::USER_MENU_BEFORE,
                fn (): View => ViewFacade::make('filament.platform.shop-switcher'),
            )
            // Tenant-scoped, Filament-authed PREVIEW of the post-purchase card (Phase 3). Registered
            // on the panel so it inherits the persistent middleware (session + BindTenantFromUser +
            // SetAdminLocale); the explicit Authenticate is a belt on top. offer=0 renders the
            // built-in sample.
            //
            // `platform` is an explicit WHITELIST, and it is the surface the preview draws: each
            // value maps to a different renderer, so an unlisted one must 404 rather than fall back
            // to the wrong card. shopify_post_purchase joined it when that surface got its own view
            // — without this line the Shopify preview iframe resolves to 404, which is exactly what
            // it did.
            //   → GET /admin/upsell/preview/{platform}/{offer}  (name filament.admin.upsell.preview)
            ->routes(function (): void {
                // Step two of the password login: the authenticator-app code. A
                // GUEST route (nobody is logged in until the code passes); the
                // page itself refuses anyone without a pending password step.
                //   → GET /admin/two-factor-challenge  (name filament.admin.auth.two-factor-challenge)
                Route::get(TwoFactorChallenge::ROUTE_SLUG, TwoFactorChallenge::class)
                    ->name('auth.two-factor-challenge');

                Route::get('upsell/preview/{platform}/{offer}', AdminUpsellPreviewController::class)
                    ->middleware(Authenticate::class)
                    ->whereIn('platform', [
                        UpsellCardPresenter::PLATFORM_WOOCOMMERCE,
                        PostPurchaseController::PLATFORM,
                    ])
                    ->whereNumber('offer')
                    ->name('upsell.preview');

                // The loyalty club's members page as the merchant's own shoppers
                // will see it — the REAL page + stylesheet with a sample member,
                // so tuning colours here cannot drift from the live surface.
                //   → GET /admin/loyalty/preview  (name filament.admin.loyalty.preview)
                Route::get('loyalty/preview', AdminLoyaltyPreviewController::class)
                    ->middleware(Authenticate::class)
                    ->name('loyalty.preview');

                // The shopper's personal area, drawn by the SAME stylesheet and the
                // SAME renderer the storefront ships (public/account/lets-account.*)
                // with a sample subscriber behind it. Not a mock-up of the page —
                // the page, so preview and production cannot diverge.
                //   → GET /admin/account/preview  (name filament.admin.account.preview)
                Route::get('account/preview', AdminAccountPreviewController::class)
                    ->middleware(Authenticate::class)
                    ->name('account.preview');

                // The same page with ONE REAL shopper's data behind it — the
                // read-only "view as customer" window CustomerDetail opens.
                // Every open is logged + pinned to the customer's Timeline.
                //   → GET /admin/account/view-as/{customer}  (name filament.admin.account.view_as)
                Route::get('account/view-as/{customer}', AdminCustomerAccountViewController::class)
                    ->middleware(Authenticate::class)
                    ->name('account.view_as');
            })
            ->navigationGroups($this->navigationGroups())
            // Platform-admin link to the Horizon dashboard (queues, throughput, FAILED
            // jobs) — "see every background run + whether it works". A separate SPA at
            // /horizon (gated by HorizonServiceProvider's viewHorizon → isPlatformAdmin);
            // merchants never see the link, and the gate denies them the URL too.
            ->navigationItems([
                NavigationItem::make('horizon')
                    ->label(__('platform.jobs.nav'))
                    // Horizon lives on the root host only — from a shop host, link there.
                    ->url(fn (): string => RequestedShop::check() ? ShopHosts::rootOrigin().self::HORIZON_PATH : self::HORIZON_PATH, shouldOpenInNewTab: true)
                    ->icon('heroicon-o-cpu-chip')
                    ->group(__('nav.group.platform'))
                    ->sort(99)
                    ->visible(fn (): bool => PanelAccess::isPlatformAdmin()),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            // Settings is ONE sidebar item with an in-page index (Clusters\Settings).
            ->discoverClusters(in: app_path('Filament/Clusters'), for: 'App\\Filament\\Clusters')
            ->middleware([
                // FIRST: which store does the HOST name? `<handle>.app.lets.co.il` →
                // RequestedShop (an alias 301s, an unknown host 404s — never the login
                // form); the root host → nothing, the panel behaves as before. A wall
                // only: BindTenantFromUser still binds from the user and refuses a
                // user whose shop differs. Livewire-persistent (AppServiceProvider).
                ResolveShopFromHost::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                // Persist the Shopify embedded `host` in the session so App Bridge
                // (the HEAD_START partial) loads on every page of an embedded session,
                // not just the first load that carries ?host=…
                PersistEmbeddedContext::class,
                // EMBEDDED AUTH: runs right after StartSession (so a session exists
                // for Auth::login) and BEFORE AuthenticateSession / the panel's
                // Authenticate. For an embedded App Bridge load it verifies the
                // session token, performs managed install on first load (token
                // exchange → ShopInstaller), logs in the shop-scoped merchant user,
                // and binds the verified shop as tenant. For a NON-embedded request
                // (no/invalid token) it is a transparent no-op, so the normal
                // platform-admin login still works. Tenant is derived ONLY from the
                // verified JWT — never from client input.
                EmbeddedAuthenticate::class,
                // BOUNCE an embedded request that is still unauthenticated (deep-link
                // / expired token) to App Bridge for a fresh session token, instead of
                // 302→login (a dead end for a passwordless merchant). Must run after
                // EmbeddedAuthenticate (knows if auth succeeded) and before the panel's
                // Authenticate. No-op for authenticated or non-embedded requests.
                EnsureEmbeddedSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                SetAdminLocale::class,   // resolves en/he + ?locale override
                DevAutoLogin::class,     // DEV-ONLY: sign in the demo admin (gated by isLocal + dev_tenant)
                // PRODUCTION tenant binding — deliberately in the PERSISTENT panel
                // middleware (NOT authMiddleware) so it ALSO runs on Livewire
                // /livewire/update requests. In authMiddleware it bound only the initial
                // page GET, so a table/header action's Livewire POST lost the tenant →
                // ShopScopedScreen::canAccess() (= Tenant::check()) was false → Filament
                // 403'd the action (e.g. "Refresh products" for an entered platform admin
                // or a direct-login merchant). It safely no-ops for an unauthenticated
                // request (runs before Authenticate) and respects an already-bound
                // embedded session (EmbeddedAuthenticate ran above). BindDevTenant stays
                // a dev-only no-op once a real tenant is bound.
                BindTenantFromUser::class,
                BindDevTenant::class,
                // Platform admins must enrol an authenticator app before any other
                // page opens (merchants opt in). Persistent, after auth is known.
                RequireTwoFactorEnrollment::class,
            ])
            ->authMiddleware([
                // Require an authenticated user (redirects to login otherwise). The
                // tenant binding moved to the PERSISTENT ->middleware() above so it runs
                // on Livewire updates too — authMiddleware is not persistent in Filament.
                Authenticate::class,
            ]);
    }

    /** @return list<NavigationGroup> */
    protected function navigationGroups(): array
    {
        // The label is a CLOSURE: panel() runs before SetAdminLocale, so a label
        // translated here is always English — in Hebrew no item's group matched it
        // and the groups fell out of order. Filament evaluates it at render time.
        return array_map(
            fn (string $key): NavigationGroup => NavigationGroup::make(fn (): string => __($key)),
            self::NAV_GROUP_ORDER,
        );
    }
}
