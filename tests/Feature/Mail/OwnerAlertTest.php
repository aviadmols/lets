<?php

namespace Tests\Feature\Mail;

use App\Domain\Lifecycle\SubscriptionLifecycleService;
use App\Events\ChargeFailed;
use App\Events\ChargeSucceeded;
use App\Filament\Pages\ManageMailSettings;
use App\Models\User;
use Livewire\Livewire;
use App\Mail\OwnerAlertMail;
use App\Models\InstallmentPayment;
use App\Models\InstallmentPlan;
use App\Models\MerchantMailSettings;
use App\Models\Shop;
use App\Modules\PayPlusShopifyInstallments\Enums\PaymentStatus;
use App\Modules\PayPlusShopifyInstallments\Enums\PaymentType;
use App\Modules\PayPlusShopifyInstallments\Enums\PlanKind;
use App\Modules\PayPlusShopifyInstallments\Enums\PlanStatus;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * The store owner's alerts: a new subscriber on the first charge, a recurring payment on
 * every later one — each on its own switch, to the owner's addresses, once per payment,
 * and stopped by the master tap.
 */
final class OwnerAlertTest extends TestCase
{
    use RefreshDatabase;

    // === CONSTANTS ===
    private const OWNER = 'owner@example.com';

    protected function tearDown(): void
    {
        Tenant::clear();
        parent::tearDown();
    }

    public function test_first_charge_alerts_the_owner_about_a_new_subscriber(): void
    {
        Mail::fake();
        [$shop, $plan, $payment] = $this->fixture(['owner_alert_new_subscriber' => true]);

        ChargeSucceeded::dispatch($shop->id, $plan, $payment, true, false);

        Mail::assertSent(OwnerAlertMail::class, fn (OwnerAlertMail $m): bool => $m->hasTo(self::OWNER)
            && $m->kind === MerchantMailSettings::OWNER_ALERT_NEW_SUBSCRIBER
            && $m->locale === 'he');
        Mail::assertSent(OwnerAlertMail::class, 1);
    }

    public function test_a_later_charge_alerts_about_a_recurring_payment_only_when_switched_on(): void
    {
        Mail::fake();
        [$shop, $plan, $payment] = $this->fixture(['owner_alert_new_subscriber' => true]);

        ChargeSucceeded::dispatch($shop->id, $plan, $payment, false, false);
        Mail::assertNotSent(OwnerAlertMail::class);

        Tenant::run($shop, fn () => MerchantMailSettings::query()->update(['owner_alert_renewal' => true]));
        ChargeSucceeded::dispatch($shop->id, $plan->fresh(), $payment, false, false);

        Mail::assertSent(OwnerAlertMail::class, fn (OwnerAlertMail $m): bool => $m->kind === MerchantMailSettings::OWNER_ALERT_RENEWAL);
    }

    public function test_one_alert_per_payment_even_when_the_event_fires_twice(): void
    {
        Mail::fake();
        [$shop, $plan, $payment] = $this->fixture(['owner_alert_renewal' => true]);

        ChargeSucceeded::dispatch($shop->id, $plan->fresh(), $payment, false);
        ChargeSucceeded::dispatch($shop->id, $plan->fresh(), $payment, false);

        Mail::assertSent(OwnerAlertMail::class, 1);
    }

    public function test_no_addresses_or_a_closed_master_tap_sends_nothing(): void
    {
        Mail::fake();
        [$shop, $plan, $payment] = $this->fixture(['owner_alert_new_subscriber' => true, 'owner_alert_emails' => []]);
        ChargeSucceeded::dispatch($shop->id, $plan, $payment, true);

        Tenant::run($shop, fn () => MerchantMailSettings::query()->first()->forceFill([
            'owner_alert_emails' => [self::OWNER],
            'emails_enabled' => false,
        ])->save());
        ChargeSucceeded::dispatch($shop->id, $plan->fresh(), $payment, true);

        Mail::assertNotSent(OwnerAlertMail::class);
    }

    public function test_the_alert_renders_with_the_customer_and_a_link_to_the_plan(): void
    {
        [$shop, $plan, $payment] = $this->fixture([]);

        $html = (new OwnerAlertMail($shop, $plan, $payment, MerchantMailSettings::OWNER_ALERT_NEW_SUBSCRIBER))->locale('he')->render();

        $this->assertStringContainsString('Dana', $html);
        $this->assertStringContainsString('/subscriptions/'.$plan->id, $html);
        $this->assertStringContainsString(__('owner_alert.heading.new_subscriber', [], 'he'), $html);
    }

    public function test_a_failed_charge_alerts_with_the_reason_and_the_next_try_once_per_attempt(): void
    {
        Mail::fake();
        [$shop, $plan, $payment] = $this->fixture(['owner_alert_failed' => true]);
        Tenant::run($shop, fn () => $payment->forceFill(['status' => PaymentStatus::FAILED->value, 'attempt_count' => 1, 'next_retry_at' => now()->addDay()])->save());

        ChargeFailed::dispatch($shop->id, $plan->fresh(), $payment->fresh(), '1', 'כרטיס חסום', true);
        ChargeFailed::dispatch($shop->id, $plan->fresh(), $payment->fresh(), '1', 'כרטיס חסום', true);

        Mail::assertSent(OwnerAlertMail::class, 1);
        Mail::assertSent(OwnerAlertMail::class, function (OwnerAlertMail $m): bool {
            $html = $m->render();

            return $m->kind === MerchantMailSettings::OWNER_ALERT_FAILED
                && str_contains($html, 'כרטיס חסום')
                && str_contains($html, e(__('owner_alert.retry.at', ['date' => now()->addDay()->timezone('Asia/Jerusalem')->format('d/m/Y H:i')], 'he')));
        });

        // The next attempt failing is news again.
        Tenant::run($shop, fn () => $payment->forceFill(['attempt_count' => 2])->save());
        ChargeFailed::dispatch($shop->id, $plan->fresh(), $payment->fresh(), '1', 'כרטיס חסום', false);
        Mail::assertSent(OwnerAlertMail::class, 2);
    }

    public function test_a_cancellation_alerts_the_owner_but_a_silent_one_does_not(): void
    {
        Mail::fake();
        [$shop, $plan] = $this->fixture(['owner_alert_cancelled' => true]);
        [, $silent] = $this->fixture(['owner_alert_cancelled' => true], 'silent@example.com');

        Tenant::run($shop, function () use ($plan, $silent): void {
            app(SubscriptionLifecycleService::class)->cancel($plan, 'customer_area');
            app(SubscriptionLifecycleService::class)->cancel($silent, 'order_refunded', notify: false);
        });

        Mail::assertSent(OwnerAlertMail::class, 1);
        Mail::assertSent(OwnerAlertMail::class, fn (OwnerAlertMail $m): bool => $m->kind === MerchantMailSettings::OWNER_ALERT_CANCELLED
            && $m->plan->is($plan)
            && str_contains($m->render(), __('owner_alert.reason.customer_area', [], 'he')));
    }

    public function test_the_email_screen_saves_the_owner_alerts_in_the_admin_language(): void
    {
        [$shop] = $this->fixture([]);
        Tenant::set($shop);
        $this->actingAs(User::factory()->forShop($shop)->create());
        app()->setLocale('en');

        Livewire::test(ManageMailSettings::class)
            ->set('data.owner_alert_emails', ['Boss@Example.com', 'boss@example.com', 'second@example.com'])
            ->set('data.owner_alert_new_subscriber', true)
            ->set('data.owner_alert_renewal', true)
            ->call('save')
            ->assertHasNoErrors();

        $saved = MerchantMailSettings::current()->fresh();
        $this->assertSame(['boss@example.com', 'second@example.com'], $saved->ownerAlertRecipients());
        $this->assertTrue($saved->wantsOwnerAlert(MerchantMailSettings::OWNER_ALERT_NEW_SUBSCRIBER));
        $this->assertTrue($saved->wantsOwnerAlert(MerchantMailSettings::OWNER_ALERT_RENEWAL));
        $this->assertSame('en', $saved->ownerAlertLocale());
    }

    /** @return array{0: Shop, 1: InstallmentPlan, 2: InstallmentPayment} */
    private function fixture(array $alerts, string $customerEmail = 'dana@example.com'): array
    {
        $shop = Shop::query()->firstOrCreate(
            ['shopify_domain' => 'owner-alert.myshopify.com'],
            ['name' => 'Owner Store', 'status' => Shop::STATUS_INSTALLED],
        );

        return Tenant::run($shop, function () use ($shop, $alerts, $customerEmail): array {
            MerchantMailSettings::current()->forceFill($alerts + [
                'owner_alert_emails' => [self::OWNER],
                'owner_alert_locale' => 'he',
            ])->save();

            $plan = InstallmentPlan::create([
                'plan_kind' => PlanKind::RECURRING->value,
                'total_amount' => 59,
                'installment_amount' => 59,
                'currency' => 'ILS',
                'customer_name' => 'Dana',
                'customer_email' => $customerEmail,
                'meta' => ['product_title' => 'Essentials'],
            ]);
            $plan->forceFill(['status' => PlanStatus::ACTIVE->value])->save();

            $payment = InstallmentPayment::create([
                'plan_id' => $plan->id,
                'payment_type' => PaymentType::RECURRING->value,
                'sequence' => 1,
                'amount' => 59,
                'currency' => 'ILS',
            ]);
            $payment->forceFill(['status' => PaymentStatus::SUCCEEDED->value, 'charged_at' => now()])->save();

            return [$shop, $plan, $payment];
        });
    }
}
