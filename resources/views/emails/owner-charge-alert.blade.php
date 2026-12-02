{{--
  OwnerChargeAlertMail — the store owner's alert: a new subscriber, or a recurring payment.
  TOKENS (inline, the email exception — clients strip <style>):
    ink #0b0b0c · muted #5f5f67 · surface #f6f6f7 · accent #e2ff78 · card #ffffff
  Trusted platform view: every value below is escaped by {{ }}. EN/HE via __('owner_alert.*').
--}}
@extends('emails.layout')

@section('body')
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#ffffff;border-radius:16px;font-family:Arial,Helvetica,sans-serif;color:#0b0b0c;">
    <tr>
        <td style="background:#0b0b0c;border-radius:16px 16px 0 0;padding:22px 26px;">
            <div style="font-size:13px;color:#a9a9b2;">{{ $businessName }}</div>
            <div style="margin-top:8px;font-size:24px;font-weight:bold;color:#ffffff;">
                {{ $isNew ? __('owner_alert.heading.new_subscriber') : __('owner_alert.heading.renewal') }}
                <span style="color:#e2ff78;">{{ $amount }}</span>
            </div>
        </td>
    </tr>
    <tr>
        <td style="padding:22px 26px 8px;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f6f6f7;border-radius:12px;font-size:14px;">
                <tr><td style="padding:12px 16px 4px;color:#5f5f67;">{{ __('owner_alert.field.customer') }}</td><td style="padding:12px 16px 4px;font-weight:bold;">{{ $customer }}</td></tr>
                @if ($customerEmail !== '')
                    <tr><td style="padding:4px 16px;color:#5f5f67;">{{ __('owner_alert.field.email') }}</td><td style="padding:4px 16px;" dir="ltr">{{ $customerEmail }}</td></tr>
                @endif
                <tr><td style="padding:4px 16px;color:#5f5f67;">{{ __('owner_alert.field.product') }}</td><td style="padding:4px 16px;">{{ $product }}</td></tr>
                <tr><td style="padding:4px 16px;color:#5f5f67;">{{ __('owner_alert.field.amount') }}</td><td style="padding:4px 16px;" dir="ltr">{{ $amount }}</td></tr>
                <tr><td style="padding:4px 16px;color:#5f5f67;">{{ __('owner_alert.field.paid_at') }}</td><td style="padding:4px 16px;" dir="ltr">{{ $paidAt }}</td></tr>
                @if ($nextCharge !== '')
                    <tr><td style="padding:4px 16px 12px;color:#5f5f67;">{{ __('owner_alert.field.next_charge') }}</td><td style="padding:4px 16px 12px;" dir="ltr">{{ $nextCharge }}</td></tr>
                @endif
            </table>
            <p style="margin:20px 0 22px;">
                <a href="{{ $planUrl }}" style="display:inline-block;padding:12px 22px;background:#0b0b0c;color:#e2ff78;border-radius:999px;text-decoration:none;font-size:14px;font-weight:bold;">{{ __('owner_alert.cta', ['id' => $planId]) }}</a>
            </p>
            <p style="margin:0 0 20px;font-size:12px;color:#5f5f67;">{{ __('owner_alert.footer') }}</p>
        </td>
    </tr>
</table>
@endsection
