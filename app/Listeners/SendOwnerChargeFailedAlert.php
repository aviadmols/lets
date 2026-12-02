<?php

namespace App\Listeners;

use App\Domain\Mail\OwnerAlertSender;
use App\Events\ChargeFailed;
use App\Models\MerchantMailSettings;
use App\Models\Shop;

/**
 * A failed charge, told to the STORE OWNER: who, how much, the provider's reason, and
 * whether (and when) the system will try again. One alert per ATTEMPT, so a retry that
 * fails again is news too — the same once-key the customer's failure email uses.
 *
 * Auto-discovered from app/Listeners — no Event::listen line (that would run it twice).
 */
final class SendOwnerChargeFailedAlert
{
    public function handle(ChargeFailed $event): void
    {
        $shop = Shop::query()->whereKey($event->shopId)->first();
        if (! $shop instanceof Shop) {
            return;
        }

        $retryAt = $event->payment->next_retry_at;

        app(OwnerAlertSender::class)->send(
            $shop,
            $event->plan,
            MerchantMailSettings::OWNER_ALERT_FAILED,
            $event->payment,
            'payment:'.$event->payment->getKey().':attempt:'.(int) $event->payment->attempt_count,
            [
                'reason' => trim((string) ($event->errorMessage ?? $event->errorCode ?? '')),
                'retry_at' => $event->willRetry && $retryAt !== null ? $retryAt->timezone('Asia/Jerusalem')->format('d/m/Y H:i') : null,
            ],
        );
    }
}
