<?php

// Alerts to the STORE OWNER (OwnerChargeAlertMail) + their switches on Settings → Email.
return [
    'subject' => [
        'new_subscriber' => 'New subscriber: :customer · :product (:amount)',
        'renewal' => 'Recurring payment: :amount from :customer · :product',
    ],
    'heading' => [
        'new_subscriber' => 'A new subscriber joined ·',
        'renewal' => 'A recurring payment went through ·',
    ],
    'field' => [
        'customer' => 'Customer',
        'email' => 'Email',
        'product' => 'Subscription',
        'amount' => 'Amount',
        'paid_at' => 'Paid at',
        'next_charge' => 'Next charge',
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
        'needs_email' => 'Add at least one address to turn alerts on.',
    ],
];
