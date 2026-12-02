<?php

namespace App\Domain\Mail;

use App\Mail\OwnerAlertMail;
use App\Mail\Support\CampaignMailer;
use App\Models\InstallmentPayment;
use App\Models\InstallmentPlan;
use App\Models\MerchantMailSettings;
use App\Models\Shop;
use App\Support\Tenant;
use Illuminate\Support\Facades\Log;

/**
 * The ONE door for alerts to the STORE OWNER (Settings → Email → Alerts to you): a new
 * subscriber, a recurring payment, a failed charge, a cancellation.
 *
 * Every caller gets the same walls, in the same order: the shop's switch for that kind
 * (and at least one address), a once-only guard in the plan's meta, the master tap
 * (MailPolicy), then the send. A mail failure is logged and swallowed — the alert is a
 * side effect of money or state that has already moved, never a participant in it.
 *
 * TENANT-SAFE: the shop is the argument, bound with Tenant::run, never read from global
 * state.
 */
final class OwnerAlertSender
{
    // === CONSTANTS ===
    /** Prefix of the plan-meta key that marks one alert as sent. */
    public const GUARD_PREFIX = 'owner_alert_sent:';

    /**
     * @param  string  $kind  MerchantMailSettings::OWNER_ALERT_*
     * @param  string  $once  what makes this alert unique on the plan (e.g. "payment:12")
     * @param  array<string, scalar|null>  $extra  kind-specific lines (reason, retry date)
     */
    public function send(Shop $shop, InstallmentPlan $plan, string $kind, ?InstallmentPayment $payment, string $once, array $extra = []): void
    {
        Tenant::run($shop, function () use ($shop, $plan, $kind, $payment, $once, $extra): void {
            $settings = MerchantMailSettings::query()->first();
            if ($settings === null || ! $settings->wantsOwnerAlert($kind)) {
                return;
            }

            $guard = self::GUARD_PREFIX.$kind.':'.$once;
            if (! empty(((array) ($plan->meta ?? []))[$guard] ?? null)) {
                return;
            }

            // The master tap: "send no email at all" covers the owner's alerts too.
            if (! app(MailPolicy::class)->allowsAndLogs($shop, MerchantMailSettings::CHANNEL_OWNER_ALERT, ['plan_id' => $plan->getKey(), 'kind' => $kind])) {
                return;
            }

            try {
                $mail = (new OwnerAlertMail($shop, $plan, $payment, $kind, $extra))->locale($settings->ownerAlertLocale());

                // Per shop at RUN time (the worker-safe path; see SendChargeSucceededNotification).
                CampaignMailer::for($shop)->to($settings->ownerAlertRecipients())->send($mail);

                $meta = (array) ($plan->meta ?? []);
                $meta[$guard] = now()->toIso8601String();
                $plan->meta = $meta;
                $plan->save();
            } catch (\Throwable $e) {
                Log::warning('mail.owner_alert.send_failed', [
                    'shop_id' => $shop->getKey(),
                    'plan_id' => $plan->getKey(),
                    'kind' => $kind,
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                ]);
            }
        });
    }
}
