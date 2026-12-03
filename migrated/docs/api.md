# MedCare CRM — API Gateway Guide (for Frontend & Mobile Developers)

This document explains **everything a web or mobile client needs** to talk to the MedCare CRM JSON API:
how to log in, how the token (JWT) works, every route, every field, every error, and the rules the
server enforces.

It is written so that a junior developer (or a small AI model) can follow it step by step.
When something is **not** possible with the API today, it is listed in
[Section 9 — Not available yet](#9-not-available-yet--known-limitations). Do not guess endpoints
that are not in this document: they do not exist.

> All example values in this document (names, ids, tokens, phone numbers, MRNs) are **fictional**.
> Never paste real patient data into tickets, chats, logs, screenshots or AI prompts.

---

## Table of contents

1. [Quick start (5 minutes)](#1-quick-start-5-minutes)
2. [Base URL and request conventions](#2-base-url-and-request-conventions)
3. [Authentication and JWT — how it works](#3-authentication-and-jwt--how-it-works)
4. [Security & data-protection policies](#4-security--data-protection-policies)
5. [Errors](#5-errors)
6. [Route summary (cheat sheet)](#6-route-summary-cheat-sheet)
7. [Route reference (every endpoint in detail)](#7-route-reference-every-endpoint-in-detail)
8. [Client recipes (retry, re-login, CORS, timezones)](#8-client-recipes)
9. [Not available yet / known limitations](#9-not-available-yet--known-limitations)
10. [Infrastructure notes (cache, queues, push)](#10-infrastructure-notes)
11. [Checklist before you ship a client](#11-checklist-before-you-ship-a-client)

---

## 1. Quick start (5 minutes)

Replace `{BASE_URL}` with the server address the backend team gives you
(for a local Docker setup it is usually `http://localhost:8083`).

**Step 1 — Check the API is up (no login needed)**

```bash
curl -i {BASE_URL}/api/health
```

```json
{"status":"ok","database":"closed"}
```

**Step 2 — Log in and get a token**

```bash
curl -i -X POST {BASE_URL}/api/login \
  -H "Content-Type: application/json" \
  -d '{"username":"demo.user","password":"example-password"}'
```

```json
{
  "token_type": "Bearer",
  "access_token": "eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJpc3MiOi...<shortened>",
  "expires_in": 300,
  "expires_at": "2026-12-03T08:05:00Z",
  "user": {
    "id": 7,
    "tenant_id": 3,
    "username": "demo.user",
    "full_name": "Demo User",
    "role": "receptionist"
  }
}
```

**Step 3 — Call a protected route with the token**

```bash
curl -i {BASE_URL}/api/me \
  -H "Authorization: Bearer <ACCESS_TOKEN>"
```

**Step 4 — Search patients**

```bash
curl -i "{BASE_URL}/api/patients?q=tan&status=active" \
  -H "Authorization: Bearer <ACCESS_TOKEN>"
```

That is the whole pattern: **log in once → send `Authorization: Bearer <ACCESS_TOKEN>` on every other
call → log in again when you get a `401`.**

---

## 2. Base URL and request conventions

### 2.1 URL

| Item | Value |
|---|---|
| API prefix | `{BASE_URL}/api` |
| Alternative prefix (only if the server has no URL rewriting) | `{BASE_URL}/api.php` — e.g. `{BASE_URL}/api.php/patients` behaves exactly like `{BASE_URL}/api/patients` |
| Trailing slash | Ignored. `/api/patients/` = `/api/patients` |
| Double slashes | Collapsed. `/api//patients` = `/api/patients` |
| Query string | Allowed on any route; only the documented parameters are read |
| Path ids (`{id}`) | Positive integer, 1–10 digits, no leading zero (`1`, `42`, `1234567890`). Anything else (`0`, `abc`, `-1`, `007`) → **404 not_found** (the route does not match) |

### 2.2 Headers you send

| Header | When | Value |
|---|---|---|
| `Authorization` | Every route except `/api/health` and `/api/login` | `Bearer <ACCESS_TOKEN>` (exactly one space-separated token, no quotes) |
| `Content-Type` | **Every `POST`**, even when the body is empty | `application/json` (a `; charset=utf-8` suffix is fine) |
| `Accept` | Optional | `application/json` |

> ⚠️ **Common mistake:** sending a POST without `Content-Type: application/json` (for example as a
> form post) returns **415 unsupported_media_type**, not a validation error.

### 2.3 Request body rules (POST)

- The body must be a **JSON object** (`{...}`). A JSON array (`[...]`), string or number → **400 invalid_json**.
- Broken JSON → **400 invalid_json**.
- An **empty body** is treated as `{}` (so you will then get `422 validation_failed` for the first required field).
- Maximum nesting depth: 16 levels (you will never need more than 1).
- Maximum body size: **64 KB** → otherwise **413 payload_too_large**.
- Strings are trimmed (leading/trailing spaces removed) before validation.
- Strings must be valid UTF-8. Length limits are counted in **characters**, not bytes.
- Sending `null` for an optional string is the same as not sending it.
- Unknown keys are ignored (except card-data keys on the payment route — see [4.3](#43-card-data-pci-dss)).
- Any `tenant_id` you send is **ignored**. Your clinic is always taken from your token.

### 2.4 Query string rules (GET)

- Each parameter must be a single value. `?status[]=active` or `?status=a&status[]=b` → **422 validation_failed** ("must be a string").
- Values are trimmed. An empty value (`?status=`) means "no filter".
- Enum filters are **case-sensitive** and lower-case (`active`, not `Active`).

### 2.5 Headers you receive

Every response contains:

| Header | Value | Meaning |
|---|---|---|
| `Content-Type` | `application/json; charset=utf-8` | Except the CSV report (`text/csv`) and `204` responses (no body) |
| `Cache-Control` | `no-store` | Never cache API responses (on disk, in a service worker, or in an HTTP cache) |
| `X-Content-Type-Options` | `nosniff` | Browser hardening |

Some responses add: `Location` (after creating a patient), `Allow` (on 405 / OPTIONS),
`WWW-Authenticate` (on 401), `Retry-After` (on 503), `Content-Disposition` (CSV download).

### 2.6 Response body shape

| Situation | Shape |
|---|---|
| A single object | `{"data": { ... }}` |
| A list | `{"data": [ ... ], "meta": {"count": 3, ...}}` |
| Login | Special flat shape (see [7.2](#72-post-apilogin)) |
| Health | Special flat shape (see [7.1](#71-get-apihealth)) |
| Any error | `{"error": {"code": "...", "message": "...", "details": {...}}}` (see [Section 5](#5-errors)) |

### 2.7 Data types in responses

| Kind | JSON type | Example | Notes |
|---|---|---|---|
| Ids | integer | `42` | |
| Money | number with 2 decimals | `80.0`, `196.2` | Always a number, never a string. Whole amounts keep `.0`. Format to 2 decimals in the UI yourself |
| Date | string `YYYY-MM-DD` | `"1990-04-21"` | |
| Date-time (clinic data) | string `YYYY-MM-DD HH:MM:SS` | `"2026-12-02 09:30:00"` | **Clinic local time** (Asia/Singapore, UTC+8), no timezone suffix |
| Token times | string ISO-8601 UTC | `"2026-12-03T08:05:00Z"` | Ends with `Z` = UTC |
| Optional fields | value or `null` | `"phone": null` | Always present as a key, may be `null` |

---

## 3. Authentication and JWT — how it works

### 3.1 The big picture

```
 Client                                   API gateway                         Database
   |  POST /api/login {username,password}     |                                    |
   |----------------------------------------->|  look up active user, verify       |
   |                                          |  password (Argon2id)  ------------>|
   |                                          |<-----------------------------------|
   |  200 {access_token, expires_in, user}    |  sign a JWT (HS256)                |
   |<-----------------------------------------|                                    |
   |                                          |                                    |
   |  GET /api/patients                       |                                    |
   |  Authorization: Bearer <ACCESS_TOKEN>    |                                    |
   |----------------------------------------->| 1. check signature + expiry        |
   |                                          | 2. check user is still active ---->|
   |                                          | 3. run query scoped to YOUR clinic>|
   |  200 {data:[...]}                        |                                    |
   |<-----------------------------------------|                                    |
```

- The API is **stateless**: there is no session and no cookie. The token *is* your login.
- You get a token from `POST /api/login` and send it in the `Authorization` header on every protected call.
- The browser cookie used by the old HTML pages is **not accepted** by the API. Even if a browser
  sends it, the API ignores it. Only the `Authorization: Bearer` header works.

### 3.2 What a JWT is (short version)

A JWT is three base64url strings joined by dots: `HEADER.PAYLOAD.SIGNATURE`.

| Part | What it contains in MedCare |
|---|---|
| Header | Always exactly `{"alg":"HS256","typ":"JWT"}` |
| Payload (claims) | Who you are and when the token expires (see 3.3) |
| Signature | HMAC-SHA256 of `HEADER.PAYLOAD`, made with a secret key that **only the server** knows |

Because the client does not have the secret, **the client cannot create or modify a token**. If even
one character of the header or payload changes, the signature no longer matches and the server
rejects the token.

### 3.3 Claims inside the token

The payload is **signed, not encrypted** — anyone holding the token can base64-decode and read it.
That is why it contains only ids and the role, never names or medical data.

| Claim | Type | Meaning |
|---|---|---|
| `iss` | string | Issuer. Always `"medcare-crm"` |
| `sub` | string | Your user id, as a string (e.g. `"7"`) |
| `tid` | integer | Your tenant (clinic) id |
| `role` | string | Your role at login time: `admin`, `doctor` or `receptionist` |
| `iat` | integer | Issued-at time (Unix seconds) |
| `nbf` | integer | Not valid before (Unix seconds) — same as `iat` |
| `exp` | integer | Expiry time (Unix seconds) |
| `jti` | string | Random unique token id (32 hex characters) |

**Rule for clients: treat the token as an opaque string.** Store it and send it back unchanged. Do not
build logic on decoding it. Use the `user` object from the login response and `GET /api/me` for
display data instead. (If you really want to read `exp`, that is fine, but `expires_in` from the login
response is easier and safer — see 3.5.)

### 3.4 What the server checks on every protected request

The server rejects the token (→ `401`) if **any** of these fail, in this order:

1. The `Authorization` header is present and looks like `Bearer <token>` (the word `Bearer` is
   case-insensitive; the token must contain no spaces). Missing/wrong format → `401 unauthorized`.
2. The token has exactly 3 parts and is at most 4096 characters.
3. The **signature** is valid (checked in constant time).
4. The header is exactly `{"alg":"HS256","typ":"JWT"}`. Tokens with `"alg":"none"`, RS256, HS384,
   extra header fields, etc. are rejected. (This blocks the well-known "algorithm confusion" attacks.)
5. `exp` is in the future (expired → rejected). There is **no grace period**.
6. `nbf` is not in the future.
7. `iss` is `"medcare-crm"`.
8. `sub` (user id) and `tid` (tenant id) are positive integers.
9. **The user still exists, belongs to that tenant and is still active in the database.**
   A user who is deactivated loses access **immediately**, even if their token has not expired yet.

Failures 2–9 all return the same `401 invalid_token` response (the API deliberately does not tell
you *which* check failed).

The user's current **role, username and full name are read fresh from the database** on every call
(`GET /api/me` shows them), so a role change is visible without logging in again.

### 3.5 Token lifetime, expiry and "logging out"

| Topic | Behaviour |
|---|---|
| Lifetime | Short — typically **5 minutes** (300 s), but it is configured on the server and may differ per environment. **Always read `expires_in` from the login response; never hard-code it.** |
| Refresh tokens | **None.** There is no refresh endpoint. When the token expires, call `POST /api/login` again. |
| Sliding expiry | **None.** Using the token does not extend it. |
| Logout | There is **no logout endpoint**. To log out, the client deletes the token from memory/storage. The token itself stays technically valid until `exp`, so make sure it is really deleted. |
| Revocation | Only by deactivating the user account (takes effect immediately, see 3.4 step 9). |
| Multiple devices | Allowed. Each login creates an independent token. |
| Device clock | Do not trust the phone/browser clock for expiry. Compute `expiresAtLocal = now() + expires_in` **at the moment you receive the login response**, and refresh a little early (e.g. 30 s before). |

### 3.6 Where to store the token

| Platform | Recommended | Avoid |
|---|---|---|
| iOS | Keychain | `UserDefaults`, plain files |
| Android | EncryptedSharedPreferences / Android Keystore | plain `SharedPreferences`, logs |
| Web SPA | In memory (a JS variable / state store); re-login after page reload, or `sessionStorage` if the product team accepts the risk | `localStorage` (readable by any injected script), URLs, query strings |
| All | — | Writing the token to console logs, crash reports, analytics, or error tickets |

Never put the token in a URL (`?token=...`). The API only reads it from the `Authorization` header.

### 3.7 Login policy details

- Username: required, max 64 characters (trimmed). Usernames are unique across the whole system.
- Password: required, max 1024 bytes, sent **exactly as typed** (not trimmed — spaces count).
- Only **active** accounts can log in.
- Wrong username and wrong password give the **same** response (`401 invalid_credentials`) and take
  about the same time, so an attacker cannot discover which usernames exist. Show a generic
  message like "Invalid username or password".
- Passwords are stored as Argon2id hashes on the server; older hashes are upgraded automatically
  on a successful login. Nothing changes for the client.
- A successful login records the user's last login time.
- There is currently **no lockout and no rate limit** on the server. Clients should still slow down
  repeated failures (e.g. disable the button for a few seconds after 3 failed attempts).
- Always use **HTTPS** outside local development — the password and token travel in the request.

---

## 4. Security & data-protection policies

### 4.1 Multi-tenant isolation (each clinic sees only its own data)

- Every user belongs to exactly one clinic (tenant). The tenant comes **only** from the verified token.
- Every patient, appointment, invoice and payment query is filtered by your clinic on the server.
- `tenant_id` in a request body or query string is **ignored** — you cannot switch clinics.
- Asking for another clinic's record returns **404 not_found** (not 403), so the API does not even
  reveal that the record exists.
- When creating an appointment, the `patient_id` and `doctor_id` must belong to your clinic, otherwise
  `422 validation_failed`.

### 4.2 Personal / sensitive data (PII)

- Responses **never** contain: the national ID number, clinical notes, card data, or password hashes.
- The patient field `national_id` is **write-only**: you may send it when creating a patient, but it
  is never returned by any endpoint. Do not show a "national ID" value in your UI after saving —
  there is no way to read it back.
- Validation errors name the **field** only, never the value you sent (so error messages are safe to
  display and log).
- The server never logs request bodies.
- Client rule: do **not** log request/response bodies of patient routes in your app either
  (no `console.log(response)`, no network logging interceptors in production builds, no crash-report
  breadcrumbs with patient data).

### 4.3 Card data (PCI DSS)

The API **never accepts card data**. If the body of `POST /api/invoices/{id}/payments` contains
**any** of these keys — even empty or `null` — the request is rejected with
`422 card_data_not_accepted` and nothing is recorded:

```
card_number, card_no, pan, cvv, cvc, card_expiry, expiry
```

To take a card payment, process the card with the payment terminal/provider outside this API, then
record the payment here with `"payment_method": "card"` and the amount only.

### 4.4 CSRF / cookies

Because the API only accepts the `Authorization` header (no cookies), a malicious website cannot
make a logged-in browser perform API actions. No CSRF token is needed.

### 4.5 CORS (browser apps on a different domain)

- **Mobile apps and server-to-server calls are not affected by CORS.**
- Browser apps served from a different origin can only call the API if the backend team has added
  that origin to the server's allow-list. **Ask the backend team** to add your origin (for example
  `https://app.example.com`). If the allow-list is empty, no CORS headers are sent and the browser
  blocks cross-origin calls.
- When allowed, the server sends `Access-Control-Allow-Origin` and exposes these response headers to
  JavaScript: `Location`, `Retry-After`, `WWW-Authenticate`.
- Preflight (`OPTIONS`) responses allow the request headers `Authorization` and `Content-Type`, list
  the methods available on that path, and may be cached by the browser for 10 minutes.
- No cookies are used, so do **not** set `credentials: 'include'` / `withCredentials = true`.

### 4.6 Caching

All responses carry `Cache-Control: no-store`. Do not cache API responses in a service worker,
HTTP cache, or on disk. Keeping data in memory while a screen is open is fine.

---

## 5. Errors

### 5.1 Error shape (always the same)

```json
{
  "error": {
    "code": "validation_failed",
    "message": "dob must be a date in YYYY-MM-DD format.",
    "details": { "field": "dob" }
  }
}
```

| Key | Always present? | Use it for |
|---|---|---|
| `error.code` | Yes | **Program logic.** Stable machine-readable value — switch on this |
| `error.message` | Yes | Human-readable English text. OK to show, but do not parse it |
| `error.details.field` | Only for field errors | Highlight the input field with this name |

Validation stops at the **first** invalid field, so you get at most one field error per request.
Validate on the client too, so users see all problems at once.

### 5.2 All error codes

| HTTP | `code` | When it happens | What the client should do |
|---|---|---|---|
| 400 | `invalid_json` | Body is not valid JSON, or is not a JSON object | Fix the request (developer bug) |
| 401 | `unauthorized` | No `Authorization: Bearer ...` header | Send the token; if you have none, show login |
| 401 | `invalid_token` | Token expired, tampered, wrong format, or account deactivated | Delete the token, log in again |
| 401 | `invalid_credentials` | Wrong username or password on login | Show "Invalid username or password" |
| 404 | `not_found` | Unknown route, bad path id, or record not found in your clinic | Show "not found"; do not retry |
| 405 | `method_not_allowed` | Path exists but not with this method. `Allow` header lists valid methods | Fix the request (developer bug) |
| 409 | `conflict` | Creating a patient with an MRN that already exists in your clinic (`details.field = "mrn"`) | Ask the user for a different MRN |
| 413 | `payload_too_large` | Body bigger than 64 KB | Send less data |
| 415 | `unsupported_media_type` | POST without `Content-Type: application/json` | Add the header |
| 422 | `validation_failed` | A field is missing/invalid. `details.field` names it | Highlight the field, show `message` |
| 422 | `card_data_not_accepted` | Card data keys sent to the payment route | Remove card data; never send it |
| 500 | `create_failed` | Database refused to create the patient/appointment | Show a generic error; allow retry later |
| 500 | `payment_failed` | Payment could not be saved (nothing was charged/recorded) | Show a generic error; check the invoice before retrying |
| 500 | `internal_error` | Unexpected server error | Show a generic error; report to backend team with the time of the request |
| 503 | `service_unavailable` | Database temporarily unreachable. Has `Retry-After: 30` header | Wait `Retry-After` seconds, then retry (see [8.1](#81-retry-on-503)) |

### 5.3 Order of checks (useful when debugging)

For every request the server checks, in this order:

1. **Route match** → `404 not_found` / `405 method_not_allowed` (no token needed to get these).
2. **Token** (protected routes only) → `401`.
3. **Body format** → `415`, `413`, `400`.
4. **Field validation** → `422` (first bad field only), `409`.
5. **Business rules / lookups** → `404` (e.g. invoice not found), `422` (e.g. overpayment).

So a request with a bad token **and** a bad body returns `401`, not `422`.

### 5.4 401 header

401 responses include a `WWW-Authenticate` header:

- No token: `WWW-Authenticate: Bearer realm="medcare-api"`
- Bad/expired token: `WWW-Authenticate: Bearer realm="medcare-api", error="invalid_token"`

---

## 6. Route summary (cheat sheet)

| # | Method | Path | Auth | Purpose |
|---|---|---|---|---|
| 1 | GET | `/api/health` | Public | Is the API and database up? |
| 2 | POST | `/api/login` | Public | Exchange username + password for a token |
| 3 | GET | `/api/me` | Bearer | Who am I? (current user + token expiry) |
| 4 | GET | `/api/patients` | Bearer | Search / list patients |
| 5 | POST | `/api/patients` | Bearer | Create a patient |
| 6 | GET | `/api/patients/{id}` | Bearer | Get one patient (with address + timestamps) |
| 7 | GET | `/api/appointments` | Bearer | List appointments |
| 8 | POST | `/api/appointments` | Bearer | Schedule an appointment |
| 9 | GET | `/api/invoices` | Bearer | List invoices |
| 10 | POST | `/api/invoices/preview-total` | Bearer | Calculate an invoice total (nothing is saved) |
| 11 | POST | `/api/invoices/{id}/payments` | Bearer | Record a payment on an invoice |
| 12 | GET | `/api/reports/revenue` | Bearer | Revenue per doctor (JSON or CSV) |
| — | OPTIONS | any path above | Public | CORS preflight / list allowed methods |

**These 12 routes are the complete API.** Any other path returns `404 not_found`. Any other method
on these paths (PUT, PATCH, DELETE, HEAD …) returns `405 method_not_allowed`.

---

## 7. Route reference (every endpoint in detail)

Conventions used below:
- **Auth: Bearer** means header `Authorization: Bearer <ACCESS_TOKEN>` is required. All Bearer routes
  can also return `401 unauthorized`, `401 invalid_token`, `503 service_unavailable` and
  `500 internal_error`; these are not repeated on every route.
- All POST routes can also return `415`, `413` and `400 invalid_json` (see [2.3](#23-request-body-rules-post)).

---

### 7.1 `GET /api/health`

**Auth:** Public. **Purpose:** Check that the API and its database are reachable (status pages,
app start-up checks, load balancers). Reads no clinic data.

**Request:** no parameters.

**Responses**

`200 OK` — healthy
```json
{"status":"ok","database":"closed"}
```

`503 Service Unavailable` — database unreachable
```json
{"status":"unavailable","database":"open"}
```

| Field | Values | Meaning |
|---|---|---|
| `status` | `ok`, `unavailable` | Overall health |
| `database` | `closed`, `open`, `half_open` | State of the server's database **circuit breaker**: `closed` = normal; `open` = database recently failed, requests are being refused quickly for ~30 s; `half_open` = the server is testing whether the database is back |

Note: unlike other errors, the 503 here uses the flat shape above, not the `{"error":...}` shape.

---

### 7.2 `POST /api/login`

**Auth:** Public. **Purpose:** Get an access token.

**Body (JSON)**

| Field | Type | Required | Rules |
|---|---|---|---|
| `username` | string | Yes | Max 64 characters, trimmed |
| `password` | string | Yes | Max 1024 bytes, **not** trimmed |

```bash
curl -X POST {BASE_URL}/api/login \
  -H "Content-Type: application/json" \
  -d '{"username":"demo.user","password":"example-password"}'
```

**`200 OK`**
```json
{
  "token_type": "Bearer",
  "access_token": "<ACCESS_TOKEN>",
  "expires_in": 300,
  "expires_at": "2026-12-03T08:05:00Z",
  "user": {
    "id": 7,
    "tenant_id": 3,
    "username": "demo.user",
    "full_name": "Demo User",
    "role": "receptionist"
  }
}
```

| Field | Type | Meaning |
|---|---|---|
| `token_type` | string | Always `"Bearer"` |
| `access_token` | string | The JWT. Send as `Authorization: Bearer <access_token>` |
| `expires_in` | integer | Seconds until the token expires (use this, not a hard-coded value) |
| `expires_at` | string | Expiry time in UTC (ISO-8601 with `Z`) |
| `user.id` | integer | Your user id |
| `user.tenant_id` | integer | Your clinic id (informational — never send it back) |
| `user.username` | string | |
| `user.full_name` | string | For display ("Logged in as …") |
| `user.role` | string | `admin`, `doctor` or `receptionist` |

**Errors**

| HTTP | code | Cause |
|---|---|---|
| 422 | `validation_failed` | `username` or `password` missing/too long/not a string (`details.field`) |
| 401 | `invalid_credentials` | Wrong username/password or inactive account |
| 503 | `service_unavailable` | Database or token signing temporarily unavailable |

---

### 7.3 `GET /api/me`

**Auth:** Bearer. **Purpose:** Return the logged-in user (fresh from the database) and token expiry.
Good for "restore session on app start": if this returns `401`, show the login screen.

**`200 OK`**
```json
{
  "data": {
    "id": 7,
    "tenant_id": 3,
    "username": "demo.user",
    "full_name": "Demo User",
    "role": "receptionist",
    "expires_at": "2026-12-03T08:05:00Z"
  }
}
```

---

### 7.4 `GET /api/patients`

**Auth:** Bearer. **Purpose:** List or search patients of your clinic.

**Query parameters**

| Param | Type | Required | Rules |
|---|---|---|---|
| `q` | string | No | Max 100 characters. Matches **part of** first name or last name, **or exactly** the MRN |
| `status` | string | No | One of `active`, `inactive`, `pending`, `archived`. Empty/omitted = all |

```bash
curl "{BASE_URL}/api/patients?q=tan&status=active" -H "Authorization: Bearer <ACCESS_TOKEN>"
```

**`200 OK`** — sorted by last name, then first name. **No pagination**: all matches are returned.
```json
{
  "data": [
    {
      "id": 101,
      "mrn": "MRN-TEST-0001",
      "first_name": "Alex",
      "last_name": "Tan",
      "full_name": "Alex Tan",
      "dob": "1990-04-21",
      "gender": "M",
      "phone": "+6500000000",
      "email": "alex.tan@example.com",
      "insurance_provider": "Example Insurance",
      "status": "active"
    }
  ],
  "meta": { "count": 1, "active": 1, "pending": 0 }
}
```

**Patient (list) fields**

| Field | Type | Notes |
|---|---|---|
| `id` | integer | Use for `GET /api/patients/{id}` and appointments |
| `mrn` | string | Medical record number (unique per clinic) |
| `first_name`, `last_name`, `full_name` | string | `full_name` = first + " " + last |
| `dob` | string \| null | `YYYY-MM-DD` |
| `gender` | string \| null | `M`, `F` or `O` |
| `phone`, `email`, `insurance_provider` | string \| null | |
| `status` | string | `active`, `inactive`, `pending`, `archived` |

**`meta`**: `count` = number of rows returned; `active` / `pending` = how many of the **returned**
rows have that status (not clinic-wide totals).

**Errors:** `422 validation_failed` (`q` too long, `status` not allowed, or array parameter).

---

### 7.5 `POST /api/patients`

**Auth:** Bearer. **Purpose:** Create a patient in your clinic. New patients always get
`status = "active"`.

**Body (JSON)**

| Field | Type | Required | Max length | Rules |
|---|---|---|---|---|
| `mrn` | string | **Yes** | 32 | Must be unique within your clinic, else `409 conflict` |
| `first_name` | string | **Yes** | 80 | |
| `last_name` | string | **Yes** | 80 | |
| `dob` | string | No | 10 | Real calendar date `YYYY-MM-DD` (e.g. `2026-02-30` is rejected) |
| `gender` | string | No | 1 | `M`, `F` or `O` (lower-case is accepted and converted to upper-case). Omitted → stored as `O` |
| `phone` | string | No | 32 | Optional leading `+`, then 7–18 digits or hyphens. Example: `+65-0000-0000`. No spaces or brackets |
| `email` | string | No | 150 | Simple format `name@domain.tld` (letters, digits, `.`, `_`, `-`; TLD 2–6 letters) |
| `address` | string | No | 1000 | |
| `insurance_provider` | string | No | 100 | |
| `insurance_policy_no` | string | No | 64 | Stored, **not** returned in responses |
| `national_id` | string | No | 32 | **Write-only.** Stored, never returned by any endpoint |
| `tenant_id` | — | — | — | Ignored if sent |

```bash
curl -i -X POST {BASE_URL}/api/patients \
  -H "Authorization: Bearer <ACCESS_TOKEN>" \
  -H "Content-Type: application/json" \
  -d '{
        "mrn": "MRN-TEST-0002",
        "first_name": "Sam",
        "last_name": "Lee",
        "dob": "1985-11-03",
        "gender": "F",
        "phone": "+6500000001",
        "email": "sam.lee@example.com",
        "address": "1 Example Street",
        "insurance_provider": "Example Insurance"
      }'
```

**`201 Created`** — header `Location: /api/patients/102`
```json
{
  "data": {
    "id": 102,
    "mrn": "MRN-TEST-0002",
    "first_name": "Sam",
    "last_name": "Lee",
    "full_name": "Sam Lee",
    "dob": "1985-11-03",
    "gender": "F",
    "phone": "+6500000001",
    "email": "sam.lee@example.com",
    "insurance_provider": "Example Insurance",
    "status": "active",
    "address": "1 Example Street",
    "created_at": "2026-12-03 16:00:00",
    "updated_at": "2026-12-03 16:00:00"
  }
}
```

**Errors**

| HTTP | code | `details.field` | Cause |
|---|---|---|---|
| 422 | `validation_failed` | the field | Required field missing, wrong type, too long, bad `dob`, bad `gender`, bad `phone`, bad `email` |
| 409 | `conflict` | `mrn` | MRN already used in your clinic |
| 500 | `create_failed` | — | Database refused the insert |

> Tip: empty optional fields can be sent as `""`, `null`, or left out — all mean "not provided".

---

### 7.6 `GET /api/patients/{id}`

**Auth:** Bearer. **Purpose:** Get one patient, with extra detail fields.

```bash
curl {BASE_URL}/api/patients/102 -H "Authorization: Bearer <ACCESS_TOKEN>"
```

**`200 OK`** — same fields as the list (7.4) **plus**:

| Extra field | Type | Notes |
|---|---|---|
| `address` | string \| null | |
| `created_at` | string \| null | Clinic local time `YYYY-MM-DD HH:MM:SS` |
| `updated_at` | string \| null | Clinic local time |

**Errors:** `404 not_found` — no such patient **in your clinic** (or `{id}` is not a positive integer).

---

### 7.7 `GET /api/appointments`

**Auth:** Bearer. **Purpose:** List appointments of your clinic, **newest first** (by appointment
date, descending). **No pagination.**

**Query parameters**

| Param | Type | Required | Rules |
|---|---|---|---|
| `status` | string | No | One of `scheduled`, `completed`, `cancelled`, `no_show`. Empty/omitted = all |

```bash
curl "{BASE_URL}/api/appointments?status=scheduled" -H "Authorization: Bearer <ACCESS_TOKEN>"
```

**`200 OK`**
```json
{
  "data": [
    {
      "id": 501,
      "appointment_date": "2026-12-02 09:30:00",
      "duration_minutes": 30,
      "visit_type": "consultation",
      "status": "scheduled",
      "chief_complaint": "Follow-up visit",
      "consultation_fee": 80.0,
      "patient": { "id": 102, "mrn": "MRN-TEST-0002", "full_name": "Sam Lee" },
      "doctor":  { "id": 12,  "full_name": "Dr Example" }
    }
  ],
  "meta": { "count": 1 }
}
```

**Appointment fields**

| Field | Type | Notes |
|---|---|---|
| `id` | integer | |
| `appointment_date` | string | Clinic local time `YYYY-MM-DD HH:MM:SS` (no timezone suffix) |
| `duration_minutes` | integer | Set by the server (not accepted on create) |
| `visit_type` | string | `consultation`, `follow_up`, `lab_review`, `vaccination` |
| `status` | string | `scheduled`, `completed`, `cancelled`, `no_show` |
| `chief_complaint` | string \| null | Short reason for visit |
| `consultation_fee` | number | Money |
| `patient.id`, `patient.mrn`, `patient.full_name` | | |
| `doctor.id`, `doctor.full_name` | | |

**Errors:** `422 validation_failed` (`status` not allowed).

---

### 7.8 `POST /api/appointments`

**Auth:** Bearer. **Purpose:** Schedule a new appointment. New appointments always get
`status = "scheduled"`.

**Body (JSON)**

| Field | Type | Required | Rules |
|---|---|---|---|
| `patient_id` | integer (or digit string) | **Yes** | Positive id of a patient **in your clinic**. `true`/`false`/decimals are rejected |
| `doctor_id` | integer (or digit string) | **Yes** | Positive id of a user **in your clinic** |
| `appointment_date` | string | **Yes** | Clinic local time in one of these formats: `2026-12-02T09:30`, `2026-12-02T09:30:00`, `2026-12-02 09:30`, `2026-12-02 09:30:00`. Must be a real date/time. **Do not** add `Z` or a timezone offset |
| `visit_type` | string | **Yes** | `consultation`, `follow_up`, `lab_review`, `vaccination` |
| `chief_complaint` | string | No | Max 255 characters |
| `consultation_fee` | number (or numeric string) | No | 0 to 99,999,999.99. Default `0`. Rounded to 2 decimals |

> Tip: the HTML `<input type="datetime-local">` value (`2026-12-02T09:30`) can be sent as-is.

```bash
curl -i -X POST {BASE_URL}/api/appointments \
  -H "Authorization: Bearer <ACCESS_TOKEN>" \
  -H "Content-Type: application/json" \
  -d '{
        "patient_id": 102,
        "doctor_id": 12,
        "appointment_date": "2026-12-02T09:30",
        "visit_type": "consultation",
        "chief_complaint": "Follow-up visit",
        "consultation_fee": 80
      }'
```

**`201 Created`** — body is one appointment (same shape as 7.7):
```json
{
  "data": {
    "id": 502,
    "appointment_date": "2026-12-02 09:30:00",
    "duration_minutes": 30,
    "visit_type": "consultation",
    "status": "scheduled",
    "chief_complaint": "Follow-up visit",
    "consultation_fee": 80.0,
    "patient": { "id": 102, "mrn": "MRN-TEST-0002", "full_name": "Sam Lee" },
    "doctor":  { "id": 12,  "full_name": "Dr Example" }
  }
}
```

Note: unlike patient creation, this response has **no `Location` header** (there is no
"get one appointment" route).

**Errors**

| HTTP | code | `details.field` | Cause |
|---|---|---|---|
| 422 | `validation_failed` | `patient_id` | Missing/invalid, or patient not in your clinic |
| 422 | `validation_failed` | `doctor_id` | Missing/invalid, or user not in your clinic |
| 422 | `validation_failed` | `appointment_date` | Missing or not a valid date/time in an accepted format |
| 422 | `validation_failed` | `visit_type` | Missing or not one of the allowed values |
| 422 | `validation_failed` | `chief_complaint` / `consultation_fee` | Too long / not a number / out of range |
| 500 | `create_failed` | — | Database refused the insert |

---

### 7.9 `GET /api/invoices`

**Auth:** Bearer. **Purpose:** List invoices of your clinic, sorted by `total_due` **highest first**.
**No pagination.**

**Query parameters**

| Param | Type | Required | Rules |
|---|---|---|---|
| `status` | string | No | One of `unpaid`, `partial`, `paid`, `void`. Empty/omitted = all |

```bash
curl "{BASE_URL}/api/invoices?status=unpaid" -H "Authorization: Bearer <ACCESS_TOKEN>"
```

**`200 OK`**
```json
{
  "data": [
    {
      "id": 301,
      "invoice_no": "INV-TEST-0001",
      "appointment_id": 502,
      "subtotal": 200.0,
      "discount_percent": 10.0,
      "insurance_coverage": 50.0,
      "tax_amount": 16.2,
      "total_due": 146.2,
      "amount_paid": 0.0,
      "balance": 146.2,
      "payment_method": null,
      "status": "unpaid",
      "issued_date": "2026-12-02",
      "paid_at": null,
      "patient": { "id": 102, "mrn": "MRN-TEST-0002", "full_name": "Sam Lee" }
    }
  ],
  "meta": { "count": 1 }
}
```

**Invoice fields**

| Field | Type | Notes |
|---|---|---|
| `id` | integer | Use for `POST /api/invoices/{id}/payments` |
| `invoice_no` | string | Human-readable invoice number |
| `appointment_id` | integer \| null | Linked appointment, if any |
| `subtotal`, `discount_percent`, `insurance_coverage`, `tax_amount`, `total_due`, `amount_paid` | number | Money / percent |
| `balance` | number | `total_due - amount_paid`, rounded to 2 decimals (calculated by the API) |
| `payment_method` | string \| null | |
| `status` | string | `unpaid`, `partial`, `paid`, `void` |
| `issued_date` | string | `YYYY-MM-DD` |
| `paid_at` | string \| null | Clinic local time when fully paid |
| `patient.id`, `patient.mrn`, `patient.full_name` | | |

Card details are never returned.

**Errors:** `422 validation_failed` (`status` not allowed).

---

### 7.10 `POST /api/invoices/preview-total`

**Auth:** Bearer. **Purpose:** Calculate what an invoice total would be. **Nothing is saved.** Use it
to show a live total while the user types.

**Body (JSON)**

| Field | Type | Required | Rules |
|---|---|---|---|
| `subtotal` | number (or numeric string) | **Yes** | 0 to 99,999,999.99 |
| `discount_percent` | number | No | 0 to 100. Default `0` |
| `insurance_coverage` | number | No | 0 to 99,999,999.99. Default `0` |

**Formula used by the server (current business rule):**

```
discount_amount = subtotal × discount_percent / 100
after_discount  = subtotal − discount_amount
tax_amount      = round(after_discount × tax_rate, 2)          # tax_rate = 0.09 (9% GST)
total_due       = round(after_discount − insurance_coverage + tax_amount, 2)
```

Important:
- Tax is calculated **before** insurance is subtracted.
- `total_due` is **not** floored at zero: if insurance is larger than the bill, `total_due` can be
  **negative**. Your UI should handle (display) a negative value; do not crash or hide it.
- Use the server's numbers as the source of truth; do not re-implement the formula with
  different rounding.

```bash
curl -X POST {BASE_URL}/api/invoices/preview-total \
  -H "Authorization: Bearer <ACCESS_TOKEN>" \
  -H "Content-Type: application/json" \
  -d '{"subtotal": 200, "discount_percent": 10, "insurance_coverage": 50}'
```

**`200 OK`**
```json
{
  "data": {
    "subtotal": 200.0,
    "discount_amount": 20.0,
    "insurance_coverage": 50.0,
    "tax_amount": 16.2,
    "total_due": 146.2,
    "tax_rate": 0.09
  }
}
```

**Errors:** `422 validation_failed` (missing `subtotal`, not a number, out of range).

---

### 7.11 `POST /api/invoices/{id}/payments`

**Auth:** Bearer. **Purpose:** Record a payment (full or partial) against an invoice of your clinic.
The server saves the payment and updates the invoice in one database transaction: either both
happen or neither does.

**Path:** `{id}` = invoice id.

**Body (JSON)**

| Field | Type | Required | Rules |
|---|---|---|---|
| `amount` | number (or numeric string) | **Yes** | 0.01 to 99,999,999.99. Rounded to 2 decimals. Must not exceed the invoice's remaining balance |
| `payment_method` | string | **Yes** | A short code: converted to lower-case, then must be 2–32 characters of letters and underscores, starting with a letter. Examples: `cash`, `card`, `bank_transfer`, `e_wallet`. Digits, spaces and hyphens are rejected |
| card keys | — | **Forbidden** | `card_number`, `card_no`, `pan`, `cvv`, `cvc`, `card_expiry`, `expiry` → `422 card_data_not_accepted` |

```bash
curl -X POST {BASE_URL}/api/invoices/301/payments \
  -H "Authorization: Bearer <ACCESS_TOKEN>" \
  -H "Content-Type: application/json" \
  -d '{"amount": 50.00, "payment_method": "cash"}'
```

**`201 Created`**
```json
{
  "data": {
    "invoice_id": 301,
    "reference_no": "PAY-20261203160000-123",
    "amount": 50.0,
    "amount_paid": 50.0,
    "status": "partial"
  }
}
```

| Field | Meaning |
|---|---|
| `invoice_id` | The invoice paid |
| `reference_no` | Payment reference — show it on the receipt |
| `amount` | This payment |
| `amount_paid` | Total paid on the invoice **after** this payment |
| `status` | New invoice status: `partial` (balance remains) or `paid` (fully paid) |

**Errors**

| HTTP | code | `details.field` | Cause |
|---|---|---|---|
| 422 | `card_data_not_accepted` | the card key | Card data was sent |
| 422 | `validation_failed` | `amount` | Missing, not a number, below 0.01, too large, **or larger than the remaining balance** (message: "Payment amount exceeds remaining balance of X.XX"). A fully paid invoice has a balance of 0.00, so any further payment is rejected |
| 422 | `validation_failed` | `payment_method` | Missing or wrong format |
| 404 | `not_found` | — | No such invoice in your clinic |
| 500 | `payment_failed` | — | Payment was **not** recorded (transaction rolled back) |

> **Do not automatically retry a payment** after a timeout or network error — first reload the
> invoice list (`GET /api/invoices`) and check `amount_paid`, to avoid recording the same payment twice.
> Body fields are validated before the invoice is looked up, so a bad body on a wrong invoice id
> returns `422`, not `404`.

---

### 7.12 `GET /api/reports/revenue`

**Auth:** Bearer. **Purpose:** Revenue summary of your clinic grouped by doctor. Void invoices are
excluded. Doctors are sorted by amount billed, highest first. Invoices without an appointment or
doctor are grouped as `"Unassigned"`.

**Query parameters**

| Param | Type | Required | Rules |
|---|---|---|---|
| `from` | string | Only together with `to` | `YYYY-MM-DD`. Filters on invoice issued date (inclusive) |
| `to` | string | Only together with `from` | `YYYY-MM-DD`, must be ≥ `from` (inclusive) |
| `format` | string | No | `json` (default) or `csv` |

Send **both** `from` and `to`, or **neither** (= all time). Sending only one → `422`.

```bash
curl "{BASE_URL}/api/reports/revenue?from=2026-11-01&to=2026-11-30" \
  -H "Authorization: Bearer <ACCESS_TOKEN>"
```

**`200 OK` (JSON)**
```json
{
  "data": {
    "from": "2026-11-01",
    "to": "2026-11-30",
    "total_billed": 1250.5,
    "total_collected": 900.0,
    "outstanding": 350.5,
    "doctors": [
      {
        "doctor": "Dr Example",
        "billed": 1000.5,
        "collected": 800.0,
        "invoices": ["INV-TEST-0001", "INV-TEST-0002"]
      },
      {
        "doctor": "Unassigned",
        "billed": 250.0,
        "collected": 100.0,
        "invoices": ["INV-TEST-0003"]
      }
    ]
  }
}
```

`from` / `to` are `null` when no range was given. `outstanding = total_billed − total_collected`.

**`200 OK` (CSV)** — `?format=csv`

Headers: `Content-Type: text/csv; charset=utf-8` and
`Content-Disposition: attachment; filename="clinic_report.csv"`.

```
Doctor,Billed,Collected,Invoices
"Dr Example",1000.50,800.00,"INV-TEST-0001; INV-TEST-0002"
"Unassigned",250.00,100.00,"INV-TEST-0003"
```

- Text cells are quoted; invoice numbers are joined with `"; "`.
- For spreadsheet safety, a text cell that starts with `=`, `+`, `-` or `@` is prefixed with `'`.
- In a browser, download it with `fetch` (sending the `Authorization` header) and save the blob — a
  plain `<a href>` link cannot send the token.

**Errors:** `422 validation_failed` — only one of `from`/`to` given, invalid date, `from` after `to`,
or `format` not `json`/`csv`.

---

### 7.13 `OPTIONS` (any route path)

**Auth:** Public. Browsers send this automatically before cross-origin requests (CORS preflight). You
normally never call it yourself.

**`204 No Content`** with headers, e.g. for `/api/patients`:
```
Allow: GET, POST, OPTIONS
Access-Control-Allow-Methods: GET, POST, OPTIONS
Access-Control-Allow-Headers: Authorization, Content-Type
Access-Control-Max-Age: 600
```

Unknown path → `404 not_found`.

---

## 8. Client recipes

### 8.1 Retry on 503

`503 service_unavailable` means the database is temporarily unreachable. The server protects itself
with a **circuit breaker**: after several failures in a row it stops trying the database for about
30 seconds and answers `503` immediately.

- Read the `Retry-After` header (seconds, currently `30`), wait, then retry.
- Retry **GET** requests and `preview-total` automatically (max 2–3 times).
- Do **not** auto-retry `POST /api/patients`, `POST /api/appointments` or payments — show a
  message ("Service busy, please try again") and let the user retry, after re-checking the data.
- Show a non-blocking banner while waiting rather than an error page.

### 8.2 Handle 401 (expired token)

```text
on response:
  if status == 401:
      delete stored token
      if error.code == "invalid_credentials": show "Invalid username or password"
      else: go to login screen (keep the user's unsaved form data if possible)
```

Proactive refresh: when `now >= expiresAtLocal - 30 seconds`, ask the user to log in again (or
re-use securely held credentials only if your product/security team has approved that).

### 8.3 Example: a minimal JavaScript client

```js
const BASE_URL = "https://api.example.com"; // from your app configuration
let token = null;           // keep in memory
let tokenExpiresAt = 0;     // ms timestamp computed from expires_in

async function login(username, password) {
  const res = await fetch(`${BASE_URL}/api/login`, {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ username, password }),
  });
  const body = await res.json();
  if (!res.ok) throw body.error;              // { code, message, details? }
  token = body.access_token;
  tokenExpiresAt = Date.now() + body.expires_in * 1000;
  return body.user;
}

async function api(method, path, data) {
  const headers = { Authorization: `Bearer ${token}` };
  if (method === "POST") headers["Content-Type"] = "application/json";
  const res = await fetch(`${BASE_URL}${path}`, {
    method,
    headers,
    body: method === "POST" ? JSON.stringify(data ?? {}) : undefined,
  });
  if (res.status === 204) return null;
  const body = await res.json();
  if (res.status === 401) { token = null; /* navigate to login */ }
  if (!res.ok) throw { status: res.status, ...body.error };
  return body;                                // { data, meta? }
}

// usage
// await login("demo.user", "example-password");
// const { data: patients } = await api("GET", "/api/patients?q=tan");
// await api("POST", "/api/invoices/301/payments", { amount: 50, payment_method: "cash" });
```

Remember to URL-encode query values: `encodeURIComponent(searchText)`.

### 8.4 Timezones

| Value | Timezone |
|---|---|
| `expires_at` (login, `/me`) | **UTC**, ends with `Z` |
| `appointment_date`, `created_at`, `updated_at`, `paid_at` | **Clinic local time** (Asia/Singapore, UTC+8), no suffix |
| `appointment_date` you send | Clinic local time, no suffix |

Do **not** convert appointment times with the device's timezone (a phone set to London would show
the wrong hour). Display them as clinic time, and send what the user picked as clinic time.

### 8.5 Search UX

- Debounce search input (e.g. 300 ms) — every keystroke is a database query.
- `q` matches partial first/last names and **exact** MRN. A partial MRN will not match.
- Because there is no pagination, avoid loading "all patients" on very large clinics without a filter.

---

## 9. Not available yet / known limitations

Do **not** try to call these — they will return `404` or `405`. Ask the backend team if you need them.

| Missing | Workaround today |
|---|---|
| Refresh token / token renewal | Log in again |
| Logout endpoint / token revocation | Delete the token on the client |
| Update or delete anything (no `PUT`, `PATCH`, `DELETE`) | Use the web application |
| Get one appointment / one invoice by id | Use the list endpoints and filter on the client |
| Create an invoice | Use the web application |
| List doctors / users | No endpoint. `doctor_id` values can only be taken from existing appointments (`doctor.id`) or your own `/api/me` id |
| Change appointment status (cancel, complete) | Use the web application |
| Pagination, sorting options, field selection | Not supported — full lists are returned |
| Role-based permissions | **Not enforced by the API.** Every logged-in user of a clinic can call every route. Your UI may hide features by `role`, but that is cosmetic, not security |
| Rate limiting / login lockout | Not implemented on the server — throttle on the client |
| Blocking payments on `void` invoices | Not checked by the API — the client should not offer "Pay" on `void` invoices |
| Clinical notes, national ID, card data | Never exposed (by design) |
| File uploads, push notifications, websockets | Not available |

---

## 10. Infrastructure notes

- **No cache layer, message queue or push channel** (no Redis, no RabbitMQ, no websockets) is used by
  the API gateway today. Every request reads directly from the database, so data is always current.
- There are **no server-sent events or push notifications**. To see changes made by other users,
  re-fetch (on screen focus, pull-to-refresh, or a polling interval of no less than ~30 seconds).
- The API runs side by side with the existing web application; both use the same database, so a
  patient created in one appears in the other immediately.
- Resilience: the database connection is protected by a circuit breaker (see [8.1](#81-retry-on-503))
  and `/api/health` reports its state.

---

## 11. Checklist before you ship a client

- [ ] All calls go over **HTTPS** (except local development).
- [ ] Every POST sends `Content-Type: application/json` and a JSON **object** body.
- [ ] Every protected call sends `Authorization: Bearer <ACCESS_TOKEN>`; no token in URLs.
- [ ] Token stored securely (Keychain / Keystore / memory), never logged.
- [ ] Token expiry computed from `expires_in`; app returns to login on any `401`.
- [ ] Logic switches on `error.code`; `error.details.field` highlights the form field.
- [ ] `503` handled with `Retry-After`; payments and creates are **not** auto-retried.
- [ ] No card data is ever sent; card payments are recorded with `payment_method: "card"` only.
- [ ] No patient data in console logs, analytics, crash reports, screenshots in tickets, or AI prompts.
- [ ] `national_id` treated as write-only (never expected in responses).
- [ ] Money displayed with 2 decimals; negative `total_due` from preview is handled.
- [ ] Appointment times shown and sent in **clinic local time**; `expires_at` treated as UTC.
- [ ] Browser apps: origin added to the server's CORS allow-list by the backend team.
