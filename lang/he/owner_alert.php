<?php

// התראות לבעל החנות (OwnerChargeAlertMail) + המתגים שלהן בהגדרות → אימייל.
return [
    'subject' => [
        'new_subscriber' => 'מנוי חדש: :customer · :product (:amount)',
        'renewal' => 'תשלום מחזורי: :amount מ־:customer · :product',
    ],
    'heading' => [
        'new_subscriber' => 'מנוי חדש הצטרף ·',
        'renewal' => 'תשלום מחזורי עבר ·',
    ],
    'field' => [
        'customer' => 'לקוח',
        'email' => 'אימייל',
        'product' => 'מנוי',
        'amount' => 'סכום',
        'paid_at' => 'שולם ב־',
        'next_charge' => 'החיוב הבא',
    ],
    'cta' => 'לפתיחת מנוי #:id',
    'footer' => 'המייל הזה נשלח אליך כי הכתובת שלך רשומה בהגדרות → אימייל → התראות אליך.',

    'settings' => [
        'heading' => 'התראות אליך',
        'intro' => 'מייל קצר אליך (לא ללקוח) כשמשהו קורה בחנות.',
        'emails' => 'לשלוח אל',
        'emails_help' => 'עד 5 כתובות. Enter אחרי כל כתובת.',
        'new_subscriber' => 'על כל מנוי חדש',
        'new_subscriber_help' => 'כשלקוח מצטרף והתשלום הראשון שלו עובר.',
        'renewal' => 'על כל תשלום מחזורי',
        'renewal_help' => 'בכל פעם שחידוש או תשלום של מנוי עובר בהצלחה.',
        'needs_email' => 'צריך להוסיף לפחות כתובת אחת כדי שההתראות יישלחו.',
    ],
];
