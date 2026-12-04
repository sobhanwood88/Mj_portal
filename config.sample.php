<?php
/**
 * تنظیمات دکوتاک — این فایل را با نام config.php ذخیره کنید و کلیدها را پر کنید.
 * امن‌ترین جا: بالاتر از public_html با نام  decotak-config.php  (مثلاً /home/USER/decotak-config.php).
 * هرگز در گیتهاب یا چت نگذارید.
 */
return [
    // پنل sms.ir ← بخش API ← کلید API
    'SMSIR_API_KEY' => '',

    // شماره خط: فقط برای پیام‌های بدون قالب (مثل «تأیید کیفی»، «تشکر»، «مراحل تولید»)
    'SMSIR_LINE' => '',

    // اختیاری: شناسه‌ی قالب‌های اضافه، مثلاً ['wh' => 123456, 'thanks' => 123457]
    'SMS_TEMPLATES' => [],

    // ایمیل admin@decotak.com — مشخصات از cPanel ← Email Accounts ← Connect Devices
    'SMTP_HOST' => '',          // معمولاً mail.دامنه‌ی شما
    'SMTP_PORT' => '465',
    'SMTP_SECURE' => '1',
    'SMTP_USER' => 'admin@decotak.com',
    'SMTP_PASS' => '',
    'MAIL_FROM' => 'Decotak <admin@decotak.com>',

    // یا Resend (اختیاری)
    'RESEND_API_KEY' => '',

    // آدرس اصلی سایت (برای سایت‌مپ، لینک‌های مجله و فید). بعد از فعال‌شدن SSL حتماً https باشد.
    'SITE_URL' => 'https://decotak.com',

    // کد تأیید مالکیت Google Search Console (فقط مقدار content از متاتگ، مثلاً 'AbC123...'). اختیاری.
    'GOOGLE_SITE_VERIFICATION' => '',

    // متن تصادفی بلند (۴۰ نویسه یا بیشتر) برای کد تأیید. بعد از راه‌اندازی عوضش نکنید.
    'OTP_SECRET' => '',

    // اختیاری: فقط این دامنه‌ها، مثلاً 'https://decotak.com,https://www.decotak.com'
    'ALLOWED_ORIGINS' => '',

    // فقط اگر پشت کلودفلر یا پروکسی هستید true کنید
    'TRUST_PROXY' => false,

    // در زمان تست true کنید تا علت خطای پنل پیامک در پاسخ دیده شود؛ بعد خاموش کنید
    'DEBUG' => false,
];
