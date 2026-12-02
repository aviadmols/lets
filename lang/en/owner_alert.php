<?php

// Alerts to the STORE OWNER (OwnerAlertMail via OwnerAlertSender) + their switches on Settings → Email.
return [
    'subject' => [
        'new_subscriber' => 'New subscriber: :customer · :product (:amount)',
        'renewal' => 'Recurring payment: :amount from :customer · :product',
        'failed' => 'Charge failed: :amount from :customer · :product',
        'cancelled' => 'Subscription cancelled: :customer · :product',
    ],
    'heading' => [
        'new_subscriber' => 'A new subscriber joined ·',
        'renewal' => 'A recurring payment went through ·',
        'failed' => 'A charge did not go through ·',
        'cancelled' => 'A subscription was cancelled',
    ],
    'field' => [
        'customer' => 'Customer',
        'email' => 'Email',
        'product' => 'Subscription',
        'amount' => 'Amount',
        'paid_at' => 'Paid at',
        'next_charge' => 'Next charge',
        'reason' => 'Reason',
        'retry' => 'Next try',
    ],
    'retry' => [
        'at' => 'The system will try again on :date',
        'none' => 'No further automatic attempt',
    ],
    // Cancellation reason codes the system writes; anything else is shown as given.
    'reason' => [
        'customer_area' => 'The customer cancelled from their account area',
        'customer_portal' => 'The customer cancelled from the subscription page',
    ],
    'cta' => 'Open subscription #:id',
    'footer' => 'You get this because your address is listed under Settings → Email → Alerts to you.',

    'settings' => [
        'heading' => 'Alerts to you',
        'intro' => 'A short email to you (not to the customer) when something happens in the store.',
        'emails' => 'Send to',
        'emails_help' => 'Up to 5 addresses. Press Enter after each one.',
        'new_subscriber' => 'Every new subscriber',
        'new_subscriber_help' => 'When a customer joins and their first payment goes through.',
        'renewal' => 'Every recurring payment',
        'renewal_help' => 'Each time a renewal or instalment is charged successfully.',
        'failed' => 'Every failed charge',
        'failed_help' => 'With the reason, and whether the system will try again.',
        'cancelled' => 'Every cancellation',
        'cancelled_help' => 'Whenever a subscription is cancelled and the customer is told.',
        'needs_email' => 'Add at least one address to turn alerts on.',
    ],
];
