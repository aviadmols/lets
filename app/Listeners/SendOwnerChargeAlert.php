<?php

namespace App\Listeners;

use App\Domain\Mail\OwnerAlertSender;
use App\Events\ChargeSucceeded;
use App\Models\MerchantMailSettings;
use App\Models\Shop;

/**
 * A successful charge, told to the STORE OWNER: the first one is "a new subscriber
 * joined", every later one is "a recurring payment went through" — each on its own
 * switch. The same event as the customer's welcome / receipt, so every charging rail is
 * covered. Walls + send live in OwnerAlertSender (MailPolicy, once per payment).
 *
 * Auto-discovered from app/Listeners — no Event::listen line (that would run it twice).
 */
final class SendOwnerChargeAlert
{
    public function handle(ChargeSucceeded $event): void
    {
        $shop = Shop::query()->whereKey($event->shopId)->first();
        if (! $shop instanceof Shop) {
            return;
        }

        app(OwnerAlertSender::class)->send(
            $shop,
            $event->plan,
            $event->isFirstPayment ? MerchantMailSettings::OWNER_ALERT_NEW_SUBSCRIBER : MerchantMailSettings::OWNER_ALERT_RENEWAL,
            $event->payment,
            'payment:'.$event->payment->getKey(),
        );
    }
}
