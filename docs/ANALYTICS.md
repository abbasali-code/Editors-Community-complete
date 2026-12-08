# Analytics module

The first analytics endpoint is available at:

`GET /api/v1/admin/analytics/overview?from=2026-11-01&to=2026-11-30`

It requires an active administrator session. Authorization is checked against the database on every request; a role value from the browser is never trusted.

## Data minimization

Allowed event names:
- signup_completed
- employer_application_submitted
- order_created
- offer_submitted
- offer_accepted
- project_completed
- payment_receipt_submitted
- academy_application_submitted

Allowed properties are limited to short categorical values such as profession slug, order status, course level, payment type, source and result code.

The module must never store message bodies, passwords, phone numbers, emails, receipt contents, uploaded file names, full URLs, raw IP addresses or raw session IDs. Session correlation uses an HMAC hash, not the original identifier.

## Current overview metrics

- Orders created in the selected date range
- Offers submitted in the selected date range
- Projects completed in the selected date range
- Orders from the selected date range that have a project
- Pending employer applications
- Allowlisted event counts by event name

Dates are interpreted as UTC calendar dates. The `to` date is inclusive in the URL and converted to an exclusive next-day boundary for SQL.

## Implementation status

The event recorder and protected aggregate endpoint are in place. Domain modules must call `AnalyticsService::record()` after their business transaction commits. Analytics failures are logged and do not roll back a completed business operation.
