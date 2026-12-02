<?php

// התראות לבעל החנות (OwnerAlertMail via OwnerAlertSender) + המתגים שלהן בהגדרות → אימייל.
return [
    'subject' => [
        'new_subscriber' => 'מנוי חדש: :customer · :product (:amount)',
        'renewal' => 'תשלום מחזורי: :amount מ־:customer · :product',
        'failed' => 'חיוב נכשל: :amount מ־:customer · :product',
        'cancelled' => 'מנוי בוטל: :customer · :product',
    ],
    'heading' => [
        'new_subscriber' => 'מנוי חדש הצטרף ·',
        'renewal' => 'תשלום מחזורי עבר ·',
        'failed' => 'חיוב לא עבר ·',
        'cancelled' => 'מנוי בוטל',
    ],
    'field' => [
        'customer' => 'לקוח',
        'email' => 'אימייל',
        'product' => 'מנוי',
        'amount' => 'סכום',
        'paid_at' => 'שולם ב־',
        'next_charge' => 'החיוב הבא',
        'reason' => 'סיבה',
        'retry' => 'ניסיון הבא',
    ],
    'retry' => [
        'at' => 'המערכת תנסה שוב ב־:date',
        'none' => 'אין ניסיון אוטומטי נוסף',
    ],
    // קודי סיבת ביטול שהמערכת כותבת; כל דבר אחר מוצג כמו שהוא.
    'reason' => [
        'customer_area' => 'הלקוח ביטל מאזור החשבון שלו',
        'customer_portal' => 'הלקוח ביטל מעמוד המנוי',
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
        'failed' => 'על כל חיוב שנכשל',
        'failed_help' => 'עם הסיבה, והאם המערכת תנסה שוב.',
        'cancelled' => 'על כל ביטול',
        'cancelled_help' => 'כשמנוי מבוטל והלקוח מקבל על כך הודעה.',
        'needs_email' => 'צריך להוסיף לפחות כתובת אחת כדי שההתראות יישלחו.',
    ],
];
