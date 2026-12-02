<?php

namespace App\Listeners;

use App\Domain\Mail\MailPolicy;
use App\Events\ChargeSucceeded;
use App\Mail\OwnerChargeAlertMail;
use App\Mail\Support\CampaignMailer;
use App\Models\InstallmentPlan;
use App\Models\MerchantMailSettings;
use App\Models\Shop;
use App\Support\Tenant;
use Illuminate\Support\Facades\Log;

/**
 * Tells the STORE OWNER about a successful charge: the first one is "a new subscriber
 * joined", every later one is "a recurring payment went through". Each on its own
 * switch, to the addresses on Settings → Email → Alerts to you.
 *
 * The same event as the customer's welcome / receipt (SendChargeSucceededNotification),
 * so every rail that charges — checkout activation, the renewal engine, a paid manual
 * link — alerts the owner exactly when it emails the customer, and never otherwise.
 *
 * TENANT-SAFE: binds the shop from $event->shopId, never from global state.
 * MONEY-SAFE: the money already moved and is ledgered; a mail failure is logged and
 * swallowed, never thrown back into the charge.
 * IDEMPOTENT: one alert per payment, guarded by meta.owner_alert_sent:payment:{id}.
 */
final class SendOwnerChargeAlert
{
    // === CONSTANTS ===
    public const GUARD_PREFIX = 'owner_alert_sent:payment:';

    public function handle(ChargeSucceeded $event): void
    {
        $shop = Shop::query()->whereKey($event->shopId)->first();
        if (! $shop instanceof Shop) {
            return;
        }

        Tenant::run($shop, function () use ($event, $shop): void {
            $settings = MerchantMailSettings::query()->first();
            $kind = $event->isFirstPayment
                ? MerchantMailSettings::OWNER_ALERT_NEW_SUBSCRIBER
                : MerchantMailSettings::OWNER_ALERT_RENEWAL;

            if ($settings === null || ! $settings->wantsOwnerAlert($kind)) {
                return;
            }

            $plan = $event->plan;
            $guard = self::GUARD_PREFIX.$event->payment->getKey();
            if (! empty(($plan->meta ?? [])[$guard] ?? null)) {
                return;
            }

            // The master tap: "send no email at all" covers the owner's alerts too.
            if (! app(MailPolicy::class)->allowsAndLogs($shop, MerchantMailSettings::CHANNEL_OWNER_ALERT, ['plan_id' => $plan->getKey()])) {
                return;
            }

            try {
                $mail = (new OwnerChargeAlertMail($shop, $plan, $event->payment, $kind))
                    ->locale($settings->ownerAlertLocale());

                // Per shop at RUN time (the worker-safe path) — see SendChargeSucceededNotification.
                CampaignMailer::for($shop)->to($settings->ownerAlertRecipients())->send($mail);

                $this->markSent($plan, $guard);
            } catch (\Throwable $e) {
                Log::warning('mail.owner_alert.send_failed', [
                    'shop_id' => $event->shopId,
                    'plan_id' => $plan->getKey(),
                    'kind' => $kind,
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                ]);
            }
        });
    }

    private function markSent(InstallmentPlan $plan, string $key): void
    {
        $meta = (array) ($plan->meta ?? []);
        $meta[$key] = now()->toIso8601String();
        $plan->meta = $meta;
        $plan->save();
    }
}
