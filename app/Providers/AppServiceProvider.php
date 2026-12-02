<?php

namespace App\Providers;

use App\Domain\Installments\Contracts\DepositTokenResolver;
use App\Domain\OutboundWebhooks\Listeners\PublishChargeFailedWebhook;
use App\Domain\OutboundWebhooks\Listeners\PublishLedgerSucceededWebhook;
use App\Domain\Tenancy\ShopHosts;
use App\Events\ChargeFailed;
use App\Events\ChargeSucceeded;
use App\Events\LedgerRowRefunded;
use App\Events\LedgerRowSucceeded;
use App\Http\Middleware\BindDevTenant;
use App\Http\Middleware\BindTenantFromUser;
use App\Http\Middleware\ResolveShopFromHost;
use App\Http\Responses\HostAwareLoginResponse;
use App\Listeners\Loyalty\AccruePointsFromLedger;
use App\Listeners\Loyalty\AccruePointsFromShopifyOrder;
use App\Listeners\Loyalty\ClawbackPointsOnRefund;
use App\Listeners\SendChargeFailedNotification;
use App\Listeners\SendChargeSucceededNotification;
use App\Services\Orders\PlatformDepositTokenResolver;
use App\Services\Shopify\Orders\DefaultShopifyOrderStrategy;
use App\Services\Shopify\Orders\ShopifyOrderStrategy;
use App\Support\DestructiveCommandGuard;
use App\Support\PublicRouteLimits;
use App\Support\RequestedShop;
use Filament\Http\Responses\Auth\Contracts\LoginResponse as LoginResponseContract;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The Shopify boundary's order strategy. Binding it here lets the
        // billing engine's ChargeOrchestrator receive it via constructor
        // injection (as a nullable dependency) and materialize Shopify state
        // after a succeeded ledger row — without the engine depending on a
        // concrete Shopify class. Swap the binding (or null it) to decouple.
        $this->app->bind(ShopifyOrderStrategy::class, DefaultShopifyOrderStrategy::class);

        // The deposit token-capture seam. PlanActivationService takes an OPTIONAL
        // DepositTokenResolver; binding the platform router here lets it capture the
        // reusable PayPlus token from a paid deposit and vault it as the plan's payment
        // method. The router dispatches on the verified shop's platform: WooCommerce →
        // WooDepositTokenResolver (extracts the token from the PayPlus callback body),
        // Shopify/unknown → null (unchanged — no token via this seam, as before).
        $this->app->bind(DepositTokenResolver::class, PlatformDepositTokenResolver::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // TABLE-DROPPING COMMANDS ARE REFUSED AGAINST A REMOTE DATABASE.
        // Registered FIRST so it runs before anything else can act. Laravel's own
        // ConfirmableTrait only prompts when the ENVIRONMENT is production, but a
        // laptop is `local` while its .env points at production — the environment
        // was never the risk, the connection is. See DestructiveCommandGuard for
        // the incident this prevents.
        Event::listen(CommandStarting::class, static function (CommandStarting $event): void {
            DestructiveCommandGuard::assertSafe($event->command, $event->input);
        });

        // FILAMENT TABLES LOAD EAGERLY, NOT "WHEN VISIBLE".
        // In SPA mode Filament marks a table x-load="visible": its Alpine component
        // is fetched only once the table scrolls into view. A table that starts
        // BELOW THE FOLD (Active subscriptions, under its hero and export card) was
        // initialised before that fetch — "table is not defined" — and the list, its
        // filters and the page's header buttons (New subscription) stopped responding.
        // The component is a few KB, so it is loaded at once instead. A literal
        // rewrite at compile time: if Filament ever changes the attribute, this is a
        // no-op, never a breakage.
        Blade::precompiler(
            static fn (string $template): string => str_replace('x-load="visible"', 'x-load', $template),
        );

        // Throttles for the public routes that do real work per hit (plugin zip,
        // OAuth install) — see PublicRouteLimits.
        PublicRouteLimits::register();

        // STAFF PASSWORD POLICY (docs/security/security-policies.md §4): every
        // password set through the app — merchant claim-via-reset, platform
        // admins, profile changes — must be 12+ chars with letters, mixed case
        // and numbers, and must not appear in known breach corpora (k-anonymity
        // check; skipped silently offline). Filament's reset/profile forms
        // validate with Password::default(), so this single default IS the rule.
        Password::defaults(fn () => Password::min(12)
            ->letters()
            ->mixedCase()
            ->numbers()
            ->uncompromised());

        // Belt-and-suspenders for HTTPS behind Railway's proxy (alongside
        // trustProxies in bootstrap/app.php): force every generated URL to https
        // in production so assets/redirects/OAuth callbacks are never http:// on
        // an https page. Local dev (http://localhost) is untouched.
        if ($this->app->environment('production')) {
            URL::forceScheme('https');
        }

        // Charge-attempt notifications. The orchestrator fires these AFTER the
        // money truth (ledger + Timeline) is written; the listeners are tenant-
        // bound, idempotent, and wrap sends so a mail failure never blocks a
        // charge. Registered explicitly (not relying on auto-discovery) so the
        // wiring is greppable.
        Event::listen(ChargeSucceeded::class, SendChargeSucceededNotification::class);
        // The store owner's alert (App\Listeners\SendOwnerChargeAlert) is NOT listed here:
        // Laravel's listener discovery already registers every app/Listeners class, so an
        // explicit line runs it twice (event:list shows the line above doubled the same way —
        // harmless only because both listeners guard once-per-payment in plan meta).
        Event::listen(ChargeFailed::class, SendChargeFailedNotification::class);

        // LOYALTY ACCRUAL — observers on money that already moved, never a
        // participant in moving it (both listeners swallow their own failures).
        // The ledger event covers every PayPlus-side success; the Shopify
        // order event covers the sales that never reach our ledger (plain
        // Shopify Payments checkouts + Shopify-billed subscription cycles).
        Event::listen(LedgerRowSucceeded::class, AccruePointsFromLedger::class);
        Event::listen('shopify.order.paid', AccruePointsFromShopifyOrder::class);
        // ...and the reverse: a refund takes back what the refunded money earned.
        Event::listen(LedgerRowRefunded::class, ClawbackPointsOnRefund::class);

        // OUTBOUND WEBHOOKS — the merchant's own URL hears every paid order and
        // every recurring charge, won or lost. Observers again: the publisher
        // waits for the commit and never throws. (The Shopify-Payments rail's
        // cycles are announced by SubscriptionWebhookHandler, where they resolve.)
        Event::listen(LedgerRowSucceeded::class, PublishLedgerSucceededWebhook::class);
        Event::listen(ChargeFailed::class, PublishChargeFailedWebhook::class);

        // TENANT BINDING ON LIVEWIRE UPDATES. Filament does NOT make the panel's
        // ->middleware() persistent for /livewire/update requests (only a hardcoded
        // Filament set is). Without this, BindTenantFromUser binds the tenant on the
        // initial page GET but NOT on a table/header-action POST → Tenant is unbound on
        // the action → ShopScopedScreen::canAccess() (= Tenant::check()) is false →
        // Filament 403s the action (e.g. "Refresh products", "Create new") for an
        // entered platform admin / a direct-login merchant. Registering them persistent
        // re-runs them on every Livewire update. Both safely no-op without an authed
        // user and respect an already-bound embedded session, so this never weakens
        // tenant isolation — it only restores the binding the page load already had.
        // ResolveShopFromHost joins them: a component update on a shop host must
        // re-read the host, or the host wall (inside BindTenantFromUser) would see
        // no requested shop on every Livewire POST.
        Livewire::addPersistentMiddleware([
            ResolveShopFromHost::class,
            BindTenantFromUser::class,
            BindDevTenant::class,
        ]);

        // ONE SUBDOMAIN PER SHOP — where a link points. Inside a request on a shop
        // host (`<handle>.app.lets.co.il`) the admin's own routes stay on that host
        // (Laravel's default: the request's root), but every OTHER route — the
        // customer pages, signed links, callbacks — is built on APP_URL, because
        // customer-facing pages stay on app.lets.co.il (owner decision C). A signed
        // link is signed over the URL this produces, so it verifies where it lands.
        // Off the shop hosts (root, console, queue) this is a no-op.
        URL::formatHostUsing(static function (string $root, $route): string {
            if (! RequestedShop::check() || ShopHosts::isAdminRoute($route)) {
                return $root;
            }

            return ShopHosts::appOrigin();
        });

        // After a password (or two-factor) login a merchant lands on THEIR store's
        // host; everyone else stays where they signed in. Bound in boot(), after
        // Filament registered its own default in the register phase.
        $this->app->bind(LoginResponseContract::class, HostAwareLoginResponse::class);

        // TEMP perf trace (gated by the PERF_TRACE=1 env var, read from the live OS env so
        // it works under cached config). Logs, per request, the total wall time, the DB
        // query count + time, peak memory, and whether OPcache is actually active — to
        // pinpoint where slow admin page loads spend their time. Remove once diagnosed.
        if (getenv('PERF_TRACE') === '1') {
            $start = defined('LARAVEL_START') ? LARAVEL_START : microtime(true);
            $queries = 0;
            $queryMs = 0.0;
            DB::listen(function ($q) use (&$queries, &$queryMs): void {
                $queries++;
                $queryMs += (float) $q->time;
            });
            $this->app->terminating(function () use ($start, &$queries, &$queryMs): void {
                $ocOn = false;
                if (function_exists('opcache_get_status')) {
                    $st = @opcache_get_status(false);
                    $ocOn = is_array($st) && ! empty($st['opcache_enabled']);
                }
                Log::channel('stderr')->info('perf.request', [
                    'path' => request()->path(),
                    'total_ms' => round((microtime(true) - $start) * 1000),
                    'db_queries' => $queries,
                    'db_ms' => round($queryMs, 1),
                    'mem_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
                    'opcache' => $ocOn ? 'on' : 'off',
                ]);
            });
        }
    }
}
