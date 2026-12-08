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

هستهٔ PHP/MySQL، APIهای اصلی و رابط اولیهٔ متصل به API برای پنل ادیتور، کارفرما و مدیر در مخزن پیاده‌سازی شده‌اند. این نسخه هنوز **آمادهٔ انتشار عمومی یا استفادهٔ عملیاتی نیست**؛ آزمون CI، بازبینی امنیتی و نصب آزمایشی روی هاست مقصد باید با موفقیت انجام شوند.

## نقشهٔ راه

- [x] معماری سیستم، مدل داده و ساختار امن PHP/API
- [x] ثبت‌نام، ورود، نشست، نقش‌ها و کنترل دسترسی سمت سرور
- [x] پروفایل ادیتور و کارفرما و مدیریت تخصص‌ها
- [x] ثبت سفارش، پیشنهاد قیمت/زمان، پذیرش و رد پیشنهاد و لغو سفارش باز
- [x] پروژه‌ها، گفت‌وگوهای پروژه و اعلان‌ها
- [x] رابط اولیهٔ پنل‌های ادیتور، کارفرما و مدیر
- [x] رابط چت، بارگذاری پیوست و کنترل دسترسی فایل خصوصی
- [x] گردش‌کار رسید دستی، بررسی مدیر و قفل/آزادسازی فایل تحویل
- [x] گزارش‌های آماری حداقلی و صف بررسی مدیر
- [ ] نمونه‌کارها و آکادمی در رابط نهایی
- [ ] ذخیره‌سازی روی هاست دانلود از طریق FTP
- [ ] نصب اولیه و ساخت مدیر از طریق cPanel بدون PHP CLI
- [ ] اسکن خودکار بدافزار و درگاه واقعی SEP/بانک سامان
- [ ] آزمون مرورگری End-to-End و تأیید استقرار روی هاست مقصد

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

Frontend milestone completed in this repository:
- Initial Persian RTL dashboards for editor, employer and administrator, connected to the existing JSON API.
- Employer order creation, offer review, safe cancellation, project status and manual payment receipt workflow.
- Editor profession-matched orders, offer submission and project delivery workflow.
- Project chat, attachments, notifications and owner-scoped private-media listing.
- Admin review queues for employer applications, manual receipts and quarantined uploads.
- JavaScript syntax validation is included in CI.

Still pending:
- Final UI for academy and remaining portfolio workflows.
- External download-host storage adapter. The provider confirmed ordinary FTP is available but FTPS is not. FTP credentials and private files must not be sent over an unencrypted connection without a separately approved risk decision.
- cPanel first-admin bootstrap and installation flow without PHP CLI/Composer CLI.
- Automated antivirus scanning (the current manual review queue is not an antivirus).
- Live SEP/Bank Saman payment gateway (the current payment process is manual receipt review).
- Browser End-to-End tests and deployment verification on the target cPanel account.

The two host-dependent items intentionally remain out of this milestone: remote FTP storage and cPanel no-CLI installation/bootstrap.

The MySQL schema and APIs are versioned in this repository. Do not treat this implementation as production-ready until the remaining items and target-host checks are complete.
