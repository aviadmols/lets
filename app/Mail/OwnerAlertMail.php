<?php

namespace App\Mail;

use App\Models\InstallmentPayment;
use App\Models\InstallmentPlan;
use App\Models\MerchantMailSettings;
use App\Models\Shop;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * An alert to the STORE OWNER: a new subscriber joined, or a recurring payment went
 * through. Not a customer email, so it has no merchant-editable template — a fixed,
 * trusted Blade view (every value escaped by {{ }}), in the owner's language (the
 * caller sets ->locale()).
 */
final class OwnerChargeAlertMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    // === CONSTANTS ===
    public const VIEW = 'emails.owner-charge-alert';

    public function __construct(
        public readonly Shop $shop,
        public readonly InstallmentPlan $plan,
        public readonly InstallmentPayment $payment,
        /** MerchantMailSettings::OWNER_ALERT_* */
        public readonly string $kind,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: (string) __('owner_alert.subject.'.$this->kind, [
            'customer' => $this->customer(),
            'product' => $this->product(),
            'amount' => $this->amount(),
        ]));
    }

    public function content(): Content
    {
        $next = $this->plan->next_charge_at;

        return new Content(view: self::VIEW, with: [
            'kind' => $this->kind,
            'isNew' => $this->kind === MerchantMailSettings::OWNER_ALERT_NEW_SUBSCRIBER,
            'businessName' => (string) ($this->shop->business_name ?: $this->shop->name),
            'customer' => $this->customer(),
            'customerEmail' => (string) ($this->plan->customer_email ?? ''),
            'product' => $this->product(),
            'amount' => $this->amount(),
            'paidAt' => optional($this->payment->charged_at ?? $this->payment->created_at)->timezone('Asia/Jerusalem')?->format('d/m/Y H:i') ?? '',
            'nextCharge' => $next !== null ? $next->timezone('Asia/Jerusalem')->format('d/m/Y') : '',
            'planId' => (int) $this->plan->getKey(),
            'planUrl' => $this->shop->adminUrl('/subscriptions/'.$this->plan->getKey()),
        ]);
    }

    private function customer(): string
    {
        return $this->plan->customerLabel();
    }

    private function product(): string
    {
        return trim((string) ($this->plan->productTitle() ?? '')) ?: (string) __('common.none');
    }

    private function amount(): string
    {
        $currency = strtoupper((string) ($this->payment->currency ?: $this->plan->currency ?: 'ILS'));
        $symbol = ['ILS' => '₪', 'USD' => '$', 'EUR' => '€'][$currency] ?? $currency.' ';

        return $symbol.number_format((float) $this->payment->amount, 2);
    }
}
