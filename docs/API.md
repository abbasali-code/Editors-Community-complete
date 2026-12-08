# API contract

Base path: `/api/v1`  
Transport: HTTPS, same-origin JSON.

## Response shape

Success:

```json
{
  "data": {},
  "meta": {}
}
```

Error:

```json
{
  "error": {
    "code": "validation_error",
    "message": "درخواست معتبر نیست.",
    "fields": {}
  }
}
```

State-changing requests must include the current `X-CSRF-Token` obtained from `GET /api/v1/session`. Cookies are sent with same-origin credentials.

## Implemented foundation endpoints

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/v1/health` | Liveness check |
| GET | `/api/v1/session` | Session state and CSRF token |
| GET | `/api/v1/me/profile` | Read current account and private profile |
| POST | `/api/v1/me/profile` | Update current display name, phone and role profile |
| POST | `/api/v1/me/professions` | Editor replaces profession selection (maximum four) |
| GET | `/api/v1/portfolio?editor_id={id}` | List public portfolio items for an editor |
| GET | `/api/v1/portfolio/mine` | List the authenticated editor's own portfolio |
| POST | `/api/v1/portfolio` | Create a portfolio item using reviewed portfolio-purpose media |
| POST | `/api/v1/portfolio/update` | Update an owned portfolio item |
| POST | `/api/v1/portfolio/delete` | Soft-delete an owned portfolio item |
| GET | `/api/v1/professions` | Active profession catalog and editor selection limit |
| GET | `/api/v1/leaderboards?profession={slug}` | Top 10 active editors for a profession |
| POST | `/api/v1/session/logout` | Destroy current session |
| POST | `/api/v1/auth/register` | Register editor or submit employer application |
| POST | `/api/v1/auth/login` | Sign in with username/email and password |
| GET | `/api/v1/admin/analytics/overview` | Admin-only aggregate analytics; optional `from` and `to` dates (`YYYY-MM-DD`) |
| POST | `/api/v1/orders` | Employer creates an order |
| GET | `/api/v1/orders/open` | Editor sees open orders matching selected professions |
| GET | `/api/v1/orders/mine` | Employer lists their orders |
| POST | `/api/v1/offers` | Editor submits one offer for an order |
| GET | `/api/v1/offers/mine` | Editor lists submitted offers |
| GET | `/api/v1/offers?order_id={id}` | Employer lists offers for an owned order |
| POST | `/api/v1/offers/accept` | Employer accepts one offer and creates a project |
| POST | `/api/v1/offers/reject` | Employer rejects one pending offer |
| GET | `/api/v1/conversations` | List conversations for the authenticated participant |
| GET | `/api/v1/messages?conversation_id={id}` | List messages for a conversation participant |
| POST | `/api/v1/messages` | Send a text message or attach up to five previously reviewed files to a conversation |
| POST | `/api/v1/messages/read` | Mark a conversation as read |
| GET | `/api/v1/projects/mine` | List projects for the authenticated user |
| POST | `/api/v1/projects/start` | Assigned editor starts work |
| POST | `/api/v1/projects/deliver` | Editor submits a private final-delivery media record |
| POST | `/api/v1/projects/complete` | Employer completes a paid and released project |
| POST | `/api/v1/projects/dispute` | Project participant opens a dispute |
| POST | `/api/v1/payments/receipt` | Employer submits a manual payment receipt media record |
| POST | `/api/v1/admin/payments/review` | Admin approves or rejects a submitted receipt |
| GET | `/api/v1/admin/employer-applications` | Admin lists employer applications |
| POST | `/api/v1/admin/employer-applications/review` | Admin approves or rejects an employer application |
| GET | `/api/v1/notifications` | List notifications for the current user |
| POST | `/api/v1/notifications/read` | Mark one owned notification as read |
| POST | `/api/v1/notifications/read-all` | Mark all current-user notifications as read |
| GET | `/api/v1/media/public-image?id={id}` | Read an approved public portfolio image without a login |
| POST | `/api/v1/media/upload` | Multipart private-file upload; field name is `file`; uploads start quarantined |
| GET | `/api/v1/media/download?id={id}` | Download a clean file after ownership, participant and delivery-state checks |
| POST | `/api/v1/admin/media/review` | Admin marks a pending file clean or blocked after an external safety scan |

The implemented endpoints form the first account and order-workflow slice. Other modules are still planned.

## Planned endpoint families

- `/auth/logout` (session endpoint above)
- `/me/profile`, `/me/professions`
- `/employer/applications`
- `/projects/{id}`, `/projects/{id}/deliveries`
- `/projects/{id}/payments`, `/payments/{id}/receipt`
- `/conversations`, `/conversations/{id}/messages`
- `/media/{id}/content`
- `/portfolio`, `/academy/courses`, `/academy/applications`
- Additional `/admin/*` administration endpoints

All identifiers require authorization and ownership checks. Knowing a record ID is never sufficient permission. Email changes are intentionally disabled until a verification flow is implemented.
