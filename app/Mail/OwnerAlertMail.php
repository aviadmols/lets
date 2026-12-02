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
 * An alert to the STORE OWNER (OwnerAlertSender): a new subscriber, a recurring payment,
 * a failed charge, or a cancellation. Not a customer email, so it has no merchant-editable
 * template — a fixed, trusted Blade view (every value escaped by {{ }}), in the owner's
 * language (the sender sets ->locale()).
 */
final class OwnerAlertMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    // === CONSTANTS ===
    public const VIEW = 'emails.owner-alert';

    public const TIMEZONE = 'Asia/Jerusalem';

    /** Banner accent per kind: lime for money in, red for money that did not come, grey for a goodbye. */
    public const ACCENTS = [
        MerchantMailSettings::OWNER_ALERT_NEW_SUBSCRIBER => '#e2ff78',
        MerchantMailSettings::OWNER_ALERT_RENEWAL => '#e2ff78',
        MerchantMailSettings::OWNER_ALERT_FAILED => '#ff8a80',
        MerchantMailSettings::OWNER_ALERT_CANCELLED => '#d4d4d8',
    ];

    /**
     * @param  string  $kind  MerchantMailSettings::OWNER_ALERT_*
     * @param  array<string, scalar|null>  $extra  reason / retry_at
     */
    public function __construct(
        public readonly Shop $shop,
        public readonly InstallmentPlan $plan,
        public readonly ?InstallmentPayment $payment,
        public readonly string $kind,
        public readonly array $extra = [],
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: (string) __('owner_alert.subject.'.$this->kind, [
            'customer' => $this->plan->customerLabel(),
            'product' => $this->product(),
            'amount' => $this->amount(),
        ]));
    }

    public function content(): Content
    {
        $next = $this->plan->next_charge_at;
        $paidAt = $this->payment?->charged_at ?? $this->payment?->created_at;

        return new Content(view: self::VIEW, with: [
            'heading' => (string) __('owner_alert.heading.'.$this->kind),
            'accent' => self::ACCENTS[$this->kind] ?? self::ACCENTS[MerchantMailSettings::OWNER_ALERT_RENEWAL],
            'businessName' => (string) ($this->shop->business_name ?: $this->shop->name),
            'customer' => $this->plan->customerLabel(),
            'customerEmail' => (string) ($this->plan->customer_email ?? ''),
            'product' => $this->product(),
            'amount' => $this->payment !== null ? $this->amount() : '',
            'paidAt' => $this->kind !== MerchantMailSettings::OWNER_ALERT_FAILED && $paidAt !== null ? $paidAt->timezone(self::TIMEZONE)->format('d/m/Y H:i') : '',
            'nextCharge' => $this->kind !== MerchantMailSettings::OWNER_ALERT_CANCELLED && $next !== null ? $next->timezone(self::TIMEZONE)->format('d/m/Y') : '',
            'reason' => $this->reason(),
            'retryAt' => (string) ($this->extra['retry_at'] ?? ''),
            'isFailed' => $this->kind === MerchantMailSettings::OWNER_ALERT_FAILED,
            'planId' => (int) $this->plan->getKey(),
            'planUrl' => $this->shop->adminUrl('/subscriptions/'.$this->plan->getKey()),
        ]);
    }

    private function product(): string
    {
        return trim((string) ($this->plan->productTitle() ?? '')) ?: (string) __('common.none');
    }

    private function amount(): string
    {
        $value = $this->payment !== null ? (float) $this->payment->amount : (float) $this->plan->installment_amount;
        $currency = strtoupper((string) ($this->payment?->currency ?: $this->plan->currency ?: 'ILS'));
        $symbol = ['ILS' => '₪', 'USD' => '$', 'EUR' => '€'][$currency] ?? $currency.' ';

        return $symbol.number_format($value, 2);
    }

    /** A known reason code in words; anything else (an admin's own note, a provider message) as given. */
    private function reason(): string
    {
        $raw = trim((string) ($this->extra['reason'] ?? ''));
        if ($raw === '') {
            return '';
        }
        $key = 'owner_alert.reason.'.$raw;
        $text = __($key);

        return $text !== $key ? (string) $text : $raw;
    }
}
