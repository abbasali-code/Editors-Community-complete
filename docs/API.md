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
| GET | `/api/v1/professions` | Active profession catalog and editor selection limit |
| POST | `/api/v1/session/logout` | Destroy current session |
| POST | `/api/v1/auth/register` | Register editor or submit employer application |
| POST | `/api/v1/auth/login` | Sign in with username/email and password |
| GET | `/api/v1/admin/analytics/overview` | Admin-only aggregate analytics; optional `from` and `to` dates (`YYYY-MM-DD`) |

These endpoints are the initial foundation only. The remaining endpoint families below are design targets, not implemented routes yet.

## Planned endpoint families

- `/auth/logout` (session endpoint above)
- `/me/profile`, `/me/professions`
- `/employer/applications`
- `/orders`, `/orders/{id}`, `/orders/{id}/offers`
- `/offers/{id}/accept`, `/offers/{id}/reject`
- `/projects/{id}`, `/projects/{id}/deliveries`
- `/projects/{id}/payments`, `/payments/{id}/receipt`
- `/conversations`, `/conversations/{id}/messages`
- `/media/{id}/content`
- `/portfolio`, `/academy/courses`, `/academy/applications`
- Additional `/admin/*` administration endpoints

All identifiers require authorization and ownership checks. Knowing a record ID is never sufficient permission.
