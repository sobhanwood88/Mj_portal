<?php
/**
 * تنظیمات خصوصی دکوتاک — این فایل را فقط روی سرور بگذارید.
 * ❌ هرگز در گیتهاب، Netlify یا چت نگذارید. (کلیدهای واقعی داخل این فایل است.)
 * جای پیشنهادی: بالاتر از public_html با نام  decotak-config.php
 *   یا کنار notify.php در public_html با نام  config.php
 */
return [
    // کلید API پنل sms.ir (ثبت‌شده طبق درخواست شما)
    'SMSIR_API_KEY' => 'i5K1JE7w63hwhuiA2Lif1BtlXGlLpIe9VYNlZuvX78h4ajNS',

    // شماره خط: فقط برای پیام‌های بدون قالب (تأیید کیفی، تشکر، مراحل تولید). اگر دارید اینجا بنویسید.
    'SMSIR_LINE' => '',

    // شناسه‌ی قالب‌های اضافه، مثلاً ['wh' => 123456, 'thanks' => 123457]
    'SMS_TEMPLATES' => [],

    // ایمیل admin@decotak.com — فقط رمز ایمیل را بنویسید (از Email Accounts ← Connect Devices بررسی کنید)
    'SMTP_HOST' => 'mail.decotak.com',
    'SMTP_PORT' => '465',
    'SMTP_SECURE' => '1',
    'SMTP_USER' => 'admin@decotak.com',
    'SMTP_PASS' => '',
    'MAIL_FROM' => 'Decotak <admin@decotak.com>',
    'RESEND_API_KEY' => '',

    // رمز امضای کد تأیید (طبق درخواست شما). ⚠ کوتاه و قابل حدس است؛ بهتر است یک متن تصادفی ۴۰ نویسه‌ای بگذارید.
    'OTP_SECRET' => '@123456789@',

    // کلید راه‌اندازی اولیه‌ی پنل مدیریت: اولین ورود روی هر دستگاه فقط با این کلید ممکن است.
    'SETUP_KEY' => 'GOwcWLeKixgG4Ri8DuUKA15y',

    'ALLOWED_ORIGINS' => '',
    'TRUST_PROXY' => false,

    // برای تست true بماند تا علت خطای sms.ir در پاسخ دیده شود؛ بعد از راه‌اندازی false کنید.
    'DEBUG' => true,
];
