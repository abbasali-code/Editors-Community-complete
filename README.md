# Editors Community — Complete

نسخهٔ مستقل و بازطراحی‌شدهٔ انجمن ادیتوران طراحی.

> این مخزن از نسخهٔ قبلی جداست. نسخهٔ قبلی تغییر نمی‌کند.

## پشتهٔ فنی

- PHP 8.4 (هدف استقرار اولیه روی cPanel)
- MySQL 8.x / InnoDB
- PDO با prepared statements
- REST API هم‌دامنه با فرانت‌اند
- HTML، CSS و JavaScript بدون نیاز اجباری به فریم‌ورک فرانت‌اند
- PHP Sessions، CSRF tokens و کنترل دسترسی سمت سرور

## اصول معماری

1. مرورگر فقط رابط کاربری است؛ قوانین کسب‌وکار در PHP اجرا می‌شوند.
2. همهٔ عملیات حساس از API عبور می‌کنند و مجوز هر درخواست در سرور بررسی می‌شود.
3. تراکنش‌ها برای عملیات چندمرحله‌ای مانند پذیرش پیشنهاد استفاده می‌شوند.
4. فایل خصوصی با URL عمومی ارائه نمی‌شود؛ API مجوز دسترسی را بررسی می‌کند.
5. اطلاعات محرمانه در فایل‌های محیطی خارج از مخزن نگهداری می‌شوند.
6. تحلیل داده با رویدادهای حداقلی و بدون ثبت محتوای پیام‌ها یا اطلاعات حساس طراحی می‌شود.

## وضعیت پروژه

این مخزن از صفر ساخته می‌شود. اولین commit صرفاً آغاز مستندات معماری است؛ تا آماده‌شدن پیاده‌سازی و آزمون‌های استقرار، این پروژه را نسخهٔ عملیاتی یا آمادهٔ انتشار تلقی نکنید.

## نقشهٔ راه

- [ ] معماری سیستم و مدل داده
- [ ] ساختار امن PHP و API
- [ ] مدیریت حساب و نقش‌ها
- [ ] پروفایل ادیتور و کارفرما
- [ ] سفارش‌ها، پیشنهادها و پروژه‌ها
- [ ] چت و فایل‌های خصوصی
- [ ] پرداخت دستی، رسید و تحویل امن
- [ ] نمونه‌کارها و آکادمی
- [ ] پنل مدیریت و گزارش‌ها
- [ ] تحلیل داده و داشبورد
- [ ] آزمون‌های امنیتی، عملکردی و استقرار cPanel

## راه‌اندازی محلی

1. از `.env.example` یک فایل `.env` بسازید.
2. مقدار `APP_KEY` را با اجرای `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"` تولید کنید.
3. در هاست واقعی حتماً `SESSION_SECURE=true` باشد؛ مقدار نمونهٔ false فقط برای توسعهٔ HTTP محلی است.
4. دیتابیس MySQL خالی بسازید و `database/schema.sql` را روی آن اجرا کنید.
5. اطلاعات دیتابیس را فقط در فایل `.env` قرار دهید.
6. برای اجرای محلی از PHP built-in server با DocumentRoot پوشهٔ `public` استفاده کنید.

## استقرار

راهنمای نصب نهایی پس از تکمیل زیرساخت و تأیید مشخصات هاست نوشته می‌شود. هیچ رمز دیتابیس، کلید API یا مشخصات FTP/SFTP نباید در Git ذخیره شود.


## Backend implementation status

Implemented in this repository:
- PHP 8.4 front controller, versioned JSON API, PDO and MySQL schema.
- Session authentication, CSRF protection, role and ownership checks.
- Editor registration, employer application approval and profile/profession management.
- Profession-filtered orders, offers and transactional assignment.
- Project lifecycle, chat messaging and purpose-scoped private media.
- Manual receipt review, locked final delivery, notifications and audit events.
- Private media quarantine and separate public portfolio-image delivery.
- Portfolio management, profession leaderboards and privacy-conscious analytics.
- CLI-only first administrator bootstrap.

Not yet complete:
- Full production frontend for all user roles.
- Academy course/application workflow.
- External download-host/SFTP storage adapter.
- Automated antivirus integration (uploads remain quarantined until reviewed).
- SEP/Bank Saman live payment gateway.
- End-to-end browser tests and deployment verification on the target cPanel account.

The MySQL schema and APIs are versioned in this repository. Do not treat this implementation as production-ready until the remaining items and target-host checks are complete.
