# MedCare Clinic Dashboard — Implementation Guide (React + Vite + TypeScript + Bun)

This file is a **complete, copy-paste build guide** for the MedCare clinic dashboard. It talks to the
MedCare PHP API gateway (`docs/api.md`) using a **JWT Bearer token**.

It is written so that a junior developer **or a small/cheap AI model** can build the whole app by
following the steps in order. Every file is given in full. **Do not improvise.** All of this code was
type-checked, built and tested with the exact versions listed below.

The stylesheet `dashboard.css` (in this same folder) is the single source of the visual design.

---

## 0. Rules for whoever implements this (human or AI)

Read these before writing any code. Breaking one of them is a bug.

1. **Use the exact versions in [Section 3](#3-libraries-exact-versions). No other libraries.** No axios, no
   Redux, no Tailwind, no UI kits, no `jwt-decode`, no Redis/RabbitMQ client.
2. **Create every file exactly as written** in [Section 6](#6-step-by-step-build). Same path, same name, same content.
   Do not "simplify", rename, merge or split files.
3. **The token lives in memory only** (`src/api/tokenStore.ts`). Never use `localStorage`,
   `sessionStorage`, cookies or URLs for the token. Never `console.log` it. The only thing allowed in
   `localStorage` is the UI preference pair (theme, collapsed sidebar) via `src/lib/preferences.ts`.
4. **Never log patient data.** No `console.log(response)`, no logging of form values.
5. **Never add card-number, CVV or expiry inputs.** The API rejects card data. Payments send only
   `amount` and `payment_method`.
6. **`national_id` is write-only.** It can be typed when creating a patient but is never shown.
7. **Every API call goes through `src/api/endpoints.ts` → `src/api/client.ts`.** Components never call
   `fetch` directly.
8. **Styling uses only the CSS classes from `dashboard.css`.** To change the look, edit the CSS tokens
   (Section 8), not the components.
9. **Never auto-retry a POST** (create patient, create appointment, record payment).
10. After finishing, run the checks in [Section 7](#7-run-and-verify). All must pass.

---

## 1. What you are building

A single-page web dashboard for clinic staff.

| Page | URL | What it shows | API routes used |
|---|---|---|---|
| Login | `/login` | Username + password form | `POST /api/login` |
| Dashboard | `/` | 3 KPI cards with trends, open-invoice alert, "Billing overview" area chart (7d/15d/1m/3m), revenue-by-doctor horizontal bars, largest open invoices, upcoming appointments | `GET /api/patients`, `GET /api/appointments`, `GET /api/invoices`, `GET /api/reports/revenue` (this month and last month) |
| Patients | `/patients` | Searchable patient table + "New patient" form | `GET /api/patients`, `POST /api/patients` |
| Patient detail | `/patients/:id` | One patient's details | `GET /api/patients/{id}` |
| Appointments | `/appointments` | Appointment table with status filter + "New appointment" form | `GET /api/appointments`, `POST /api/appointments` |
| Billing | `/invoices` | Invoice table, "Record payment" dialog, "Invoice calculator" dialog | `GET /api/invoices`, `POST /api/invoices/{id}/payments`, `POST /api/invoices/preview-total` |
| Reports | `/reports` | Date-range revenue report, chart, table, CSV export | `GET /api/reports/revenue` (JSON and `?format=csv`) |

**Target look** (screenshots in this folder, made with fictional demo data):

![Dashboard, light theme](preview-dashboard-light.png)

`preview-dashboard-dark.png` (dark theme) and `preview-dashboard-mobile.png` (phone width) show the other modes.

Visual style: a classic **admin-analytics** layout.

- **Sidebar** (dark slate `#313a46`): logo, uppercase section labels (NAVIGATION / CLINIC / INSIGHTS),
  icon + label links, live count badges (green = appointments today, red = open invoices), a
  "Clinic time" card at the bottom. The ☰ button collapses it to an icon-only rail on desktop (choice
  remembered) and opens it as a slide-in drawer on phones.
- **Top bar** (white): ☰ button, patient search box with an attached indigo **Search** button (jumps to
  `/patients?q=…`), light/dark toggle, full-screen toggle, user block (avatar initials, name, role,
  dropdown with **Log out**).
- **Content** (`#fafbfe` background): white cards with a soft shadow and no border, uppercase card
  titles, indigo primary colour `#727cf5`, green area chart `#0acf97`, soft-coloured status badges,
  Nunito font.

```
┌──────────────┬────────────────────────────────────────────────────────────────────────┐
│ (+) MEDCARE  │ ☰  [🔍 Search patients…    ][Search]              ☾  ⛶  │(DU) Demo User ▾│
│              ├────────────────────────────────────────────────────────────────────────┤
│ NAVIGATION   │ Clinic overview                                   [3 Dec 2026 📅] [⟳] │
│ ▣ Dashboard  │ ┌─────────────────┐ ┌──────────────────────────────────────────────┐ │
│ CLINIC       │ │ TOTAL PATIENTS  │ │ ⚠ 22 invoices are still open … Review →   ✕ │ │
│ ☺ Patients   │ │ 24   12 active  │ │ BILLING OVERVIEW            7d [15d] 1m 3m  │ │
│ ▦ Appoint. 3 │ ├─────────────────┤ │ BILLED $12,670   OUTSTANDING $10,238        │ │
│ $ Billing 22 │ │ APPTS TODAY  3  │ │      ╱╲            green area chart   ╱╲╱   │ │
│ INSIGHTS     │ │ ↑3 since yday   │ │ ___╱  ╲__╱╲__╱‾╲______________╱╲╱     │ │
│ ▥ Reports    │ ├─────────────────┤ │ 20 Nov            …                3 Dec    │ │
│              │ │ COLLECTED MONTH │ └──────────────────────────────────────────────┘ │
│              │ │ $5,640 ↓23%     │ ┌──────────────────────────────┐ ┌─────────────┐ │
│              │ │ ▓▓▓▓▓▓▓░░ bar   │ │ REVENUE BY DOCTOR (h-bars)   │ │ LARGEST OPEN│ │
│ ┌──────────┐ │ └─────────────────┘ └──────────────────────────────┘ │ INVOICES    │ │
│ │Clinic    │ │ ┌──────────────────────────────────────────────────┐ └─────────────┘ │
│ │time 11:40│ │ │ UPCOMING APPOINTMENTS (table with avatars)       │                 │
└─┴──────────┴─┴─┴──────────────────────────────────────────────────┴─────────────────┘
```

Every widget shows **real data from the API**. There is no placeholder or fake content.

---

## 2. Architecture — how the dashboard talks to the backend

```
 Browser (this React app)                       PHP API gateway                 Server-side only
 ┌──────────────────────────────┐   HTTPS + JSON  ┌────────────────────┐       ┌──────────────────┐
 │ Pages / components           │                 │ /api/login         │       │ MySQL / MariaDB  │
 │   ↓ hooks (TanStack Query)   │  Authorization: │ /api/patients ...  │──────▶│ Redis (cache)    │
 │   ↓ endpoints.ts (1 fn/route)│  Bearer <JWT>   │ verifies JWT,      │       │ RabbitMQ (queue) │
 │   ↓ client.ts (fetch + zod)  │ ──────────────▶ │ scopes to clinic   │       └──────────────────┘
 │   tokenStore.ts (memory)     │ ◀────────────── │                    │
 └──────────────────────────────┘                 └────────────────────┘
```

**Important — why there is no Redis or RabbitMQ library in the frontend:**

- A browser **must never connect to Redis or RabbitMQ directly**. Redis has no browser protocol and
  would expose the whole cache (including patient data) to anyone. RabbitMQ would need to be exposed
  to the internet and enforce JWT itself.
- Redis and RabbitMQ belong **behind** the PHP backend. The dashboard only talks HTTP/JSON to the PHP
  API with the JWT. If the backend uses Redis/RabbitMQ internally, nothing changes in this app.
- "Live" data is done by **polling**: dashboard lists refresh every 60 seconds and when the browser tab
  regains focus (TanStack Query `refetchInterval` / `refetchOnWindowFocus`).

**Authentication flow (JWT):**

1. User submits the login form → `POST /api/login` with `{username, password}`.
2. The API returns `access_token` (a JWT) and `expires_in` (seconds, usually 300 = 5 minutes).
3. `tokenStore.set(token, expires_in)` keeps it **in memory** and computes the expiry time.
4. Every other request adds the header `Authorization: Bearer <token>` (done in `client.ts`).
5. When the token expires, or any request returns `401`, the app clears the token, clears all cached
   data and shows the login page with "Your session has expired".
6. There is **no refresh token** and no logout endpoint: logging out = deleting the token from memory.
7. A page reload also requires a new login (the token is not persisted, on purpose).

**Error handling:** every failed request becomes an `ApiError` with `status`, `code`, `message` and
optional `field`. Forms show `field` errors under the matching input; other errors are shown in a red
alert. `503` (database busy) GET requests retry automatically after the server's `Retry-After`.

---

## 3. Libraries (exact versions)

All versions were checked against the npm registry (npmjs.com) on **2026-12-03**, installed together,
and scanned with `npm audit`: **0 known vulnerabilities**. TypeScript type-check, production build and
tests all passed with this exact set.

**Supply-chain safety rule used:** a few packages had a new release published less than 7 days ago
(`vite 8.4.1`, `@vitejs/plugin-react 6.3.1`, `lucide-react 1.86.0`, `@testing-library/user-event 14.6.14`).
For those, the newest release that is **at least 7 days old** is pinned instead, because freshly
published versions are the ones most often hit by malicious-package incidents. All versions are pinned
exactly (no `^`), so every install is identical.

### Runtime dependencies

| Package | Version | Why it is needed |
|---|---|---|
| `react` | 19.3.1 | UI library |
| `react-dom` | 19.3.1 | Renders React in the browser |
| `react-router` | 8.5.3 | Pages and URLs (`/patients`, `/login`, …) |
| `@tanstack/react-query` | 5.108.4 | Fetching, caching, polling, retry of API data |
| `zod` | 4.6.7 | Validates every API response and every form |
| `react-hook-form` | 7.92.0 | Form state and validation |
| `@hookform/resolvers` | 7.0.10 | Connects zod schemas to react-hook-form |
| `recharts` | 3.11.3 | Revenue bar chart |
| `react-is` | 19.1.10 | Required peer dependency of recharts |
| `lucide-react` | 1.80.0 | Icons |
| `date-fns` | 4.4.0 | Formatting dates ("2 Dec 2026, 09:30") |
| `clsx` | 2.1.1 | Joining CSS class names conditionally |

HTTP is done with the browser's built-in `fetch` (no extra HTTP library needed).

### Development dependencies

| Package | Version | Why it is needed |
|---|---|---|
| `vite` | 8.3.8 | Dev server (with API proxy) and production build |
| `@vitejs/plugin-react` | 6.3.0 | React support for Vite |
| `typescript` | 7.0.2 | Type checking (`tsc --noEmit`) |
| `@types/react` | 19.3.3 | React types |
| `@types/react-dom` | 19.3.0 | React DOM types |
| `@types/node` | 24.19.4 | Node types for config files (peer of vitest) |
| `@tanstack/react-query-devtools` | 5.108.4 | Query inspector, development only |
| `vitest` | 5.1.2 | Test runner |
| `jsdom` | 31.0.1 | Browser environment for tests |
| `@testing-library/react` | 16.3.3 | Render components in tests |
| `@testing-library/dom` | 10.4.2 | Peer dependency of testing-library/react |
| `@testing-library/jest-dom` | 8.0.0 | `toBeInTheDocument()` etc. |
| `@testing-library/user-event` | 14.6.13 | Simulate typing and clicking in tests |

The install commands are delivered separately (paste them into the terminal). If you are an AI model
and the packages are not installed yet, run exactly:

```bash
bun add --exact react@19.3.1 react-dom@19.3.1 react-router@8.5.3 @tanstack/react-query@5.108.4 zod@4.6.7 react-hook-form@7.92.0 @hookform/resolvers@7.0.10 recharts@3.11.3 react-is@19.1.10 lucide-react@1.80.0 date-fns@4.4.0 clsx@2.1.1
bun add --exact --dev vite@8.3.8 @vitejs/plugin-react@6.3.0 typescript@7.0.2 @types/react@19.3.3 @types/react-dom@19.3.0 @types/node@24.19.4 @tanstack/react-query-devtools@5.108.4 vitest@5.1.2 jsdom@31.0.1 @testing-library/react@16.3.3 @testing-library/dom@10.4.2 @testing-library/jest-dom@8.0.0 @testing-library/user-event@14.6.13
```

---

## 4. Prerequisites

| Requirement | Check with | Notes |
|---|---|---|
| Bun 1.3 or newer | `bun --version` | Install from https://bun.sh |
| MedCare PHP API running | `curl http://localhost:8083/api/health` → `{"status":"ok",...}` | Docker container from the backend repo |
| A clinic user account | — | Ask the backend team; never use real patient data while testing |
| Internet access for the font | — | `index.html` loads the Nunito font from Google Fonts; without it the system font is used |

---

## 5. Final folder structure

```
medcare-dashboard/
├── index.html
├── package.json
├── tsconfig.json
├── vite.config.ts
├── vitest.config.ts
├── .env.example
└── src/
    ├── main.tsx                      app entry: React Query + Auth + Router + CSS
    ├── router.tsx                    all pages / URLs
    ├── config.ts                     API base URL, timezone, timeouts, currency
    ├── vite-env.d.ts                 types for import.meta.env
    ├── styles/
    │   └── dashboard.css             THE stylesheet (copy from this docs folder)
    ├── api/
    │   ├── tokenStore.ts             JWT kept in memory + 401 listener
    │   ├── client.ts                 fetch wrapper, ApiError, retry rules
    │   ├── schemas.ts                zod schemas + TypeScript types for every response
    │   ├── endpoints.ts              one function per API route
    │   └── client.test.ts            tests for client.ts
    ├── auth/
    │   ├── AuthContext.tsx           login / logout / auto-logout on expiry
    │   └── RequireAuth.tsx           redirects to /login when logged out
    ├── hooks/
    │   ├── queries.ts                TanStack Query hooks (usePatients, ...)
    │   ├── useDebouncedValue.ts      debounce for search inputs
    │   └── useTheme.ts               light / dark toggle
    ├── lib/
    │   ├── format.ts                 money / date / clinic-time helpers
    │   └── preferences.ts            theme + sidebar preference (localStorage, safe)
    ├── components/
    │   ├── AppLayout.tsx             sidebar + topbar + user menu + page outlet
    │   ├── KpiCard.tsx               metric card with trend arrow / progress bar
    │   ├── Avatar.tsx                <Person>: initials avatar + name
    │   ├── StatusBadge.tsx
    │   ├── States.tsx                Loading / Error / Empty / FormAlert
    │   ├── Modal.tsx
    │   ├── Field.tsx                 label + input + error
    │   ├── RevenueChart.tsx          grouped bars (Reports page)
    │   ├── TrendAreaChart.tsx        green area chart (Dashboard)
    │   ├── HorizontalBarChart.tsx    ranked horizontal bars (Dashboard)
    │   ├── InvoiceCalculator.tsx
    │   └── forms/
    │       ├── applyApiError.ts
    │       ├── PatientForm.tsx
    │       ├── AppointmentForm.tsx
    │       └── PaymentForm.tsx
    ├── pages/
    │   ├── LoginPage.tsx
    │   ├── DashboardPage.tsx
    │   ├── PatientsPage.tsx
    │   ├── PatientDetailPage.tsx
    │   ├── AppointmentsPage.tsx
    │   ├── InvoicesPage.tsx
    │   ├── ReportsPage.tsx
    │   └── NotFoundPage.tsx
    ├── test/
    │   └── setup.ts
    └── App.test.tsx                  login → dashboard test
```

---

## 6. Step-by-step build

Work from inside the `medcare-dashboard` folder after running the install commands.
Create each file below **in this order**. Create folders as needed (`mkdir -p src/api` etc.).


### 6.1 Project configuration

#### Step 1 — `package.json`

Replace the `package.json` created during install with this one. Versions are identical; it adds the `scripts`. Then run `bun install`.

```json
{
  "name": "medcare-dashboard",
  "private": true,
  "version": "0.1.0",
  "type": "module",
  "scripts": {
    "dev": "vite",
    "build": "tsc --noEmit && vite build",
    "preview": "vite preview",
    "typecheck": "tsc --noEmit",
    "test": "vitest run"
  },
  "dependencies": {
    "@hookform/resolvers": "7.0.10",
    "@tanstack/react-query": "5.108.4",
    "clsx": "2.1.1",
    "date-fns": "4.4.0",
    "lucide-react": "1.80.0",
    "react": "19.3.1",
    "react-dom": "19.3.1",
    "react-hook-form": "7.92.0",
    "react-is": "19.1.10",
    "react-router": "8.5.3",
    "recharts": "3.11.3",
    "zod": "4.6.7"
  },
  "devDependencies": {
    "@tanstack/react-query-devtools": "5.108.4",
    "@testing-library/dom": "10.4.2",
    "@testing-library/jest-dom": "8.0.0",
    "@testing-library/react": "16.3.3",
    "@testing-library/user-event": "14.6.13",
    "@types/node": "24.19.4",
    "@types/react": "19.3.3",
    "@types/react-dom": "19.3.0",
    "@vitejs/plugin-react": "6.3.0",
    "jsdom": "31.0.1",
    "typescript": "7.0.2",
    "vite": "8.3.8",
    "vitest": "5.1.2"
  }
}
```

#### Step 2 — `tsconfig.json`

TypeScript settings (strict mode).

```json
{
  "compilerOptions": {
    "target": "ES2022",
    "lib": ["ES2023", "DOM", "DOM.Iterable"],
    "module": "ESNext",
    "moduleResolution": "bundler",
    "jsx": "react-jsx",
    "types": ["vite/client"],
    "strict": true,
    "noUncheckedIndexedAccess": true,
    "noUnusedLocals": true,
    "noUnusedParameters": true,
    "noFallthroughCasesInSwitch": true,
    "isolatedModules": true,
    "verbatimModuleSyntax": true,
    "skipLibCheck": true,
    "noEmit": true
  },
  "include": ["src", "vite.config.ts", "vitest.config.ts"]
}
```

#### Step 3 — `vite.config.ts`

Dev server on port 5173. Requests to `/api` are forwarded to the PHP API on port 8083, so no CORS setup is needed in development. Change `target` if your API runs elsewhere.

```ts
import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

// In development the browser calls /api/... on the Vite server, which forwards it to the PHP
// backend. Same origin = no CORS setup needed while developing.
export default defineConfig({
  plugins: [react()],
  server: {
    port: 5173,
    proxy: {
      '/api': {
        target: 'http://localhost:8083', // PHP API gateway (docker container)
        changeOrigin: true,
      },
    },
  },
  build: {
    sourcemap: false,
  },
});
```

#### Step 4 — `vitest.config.ts`

Test runner configuration.

```ts
import { defineConfig } from 'vitest/config';
import react from '@vitejs/plugin-react';

export default defineConfig({
  plugins: [react()],
  test: {
    environment: 'jsdom',
    setupFiles: ['./src/test/setup.ts'],
    include: ['src/**/*.test.{ts,tsx}'],
  },
});
```

#### Step 5 — `index.html`

The HTML shell. It loads the **Nunito** font from Google Fonts.

```html
<!doctype html>
<html lang="en">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <meta name="referrer" content="no-referrer" />
    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link href="https://fonts.googleapis.com/css2?family=Nunito:wght@400;500;600;700;800&display=swap" rel="stylesheet" />
    <title>MedCare Dashboard</title>
  </head>
  <body>
    <div id="root"></div>
    <script type="module" src="/src/main.tsx"></script>
  </body>
</html>
```

#### Step 6 — `.env.example`

Copy to `.env.local` only if you need a different API URL. Never put secrets in `VITE_*` variables: they are visible in the browser.

```bash
# Leave empty in development: requests go to /api and the Vite proxy forwards them.
# In production set the public URL of the PHP API gateway (no trailing slash), e.g. https://api.example.com
VITE_API_BASE_URL=
```

### 6.2 Configuration and types

#### Step 7 — `src/vite-env.d.ts`

Types for `import.meta.env`.

```ts
/// <reference types="vite/client" />

interface ImportMetaEnv {
  readonly VITE_API_BASE_URL?: string;
}

interface ImportMeta {
  readonly env: ImportMetaEnv;
}
```

#### Step 8 — `src/config.ts`

All app-wide constants in one place.

```ts
/** Base URL of the PHP API gateway. Empty = same origin (/api via the Vite dev proxy). */
export const API_BASE_URL = (import.meta.env.VITE_API_BASE_URL ?? '').replace(/\/+$/, '');

/** All clinic date-times from the API are in this timezone (no suffix in the JSON). */
export const CLINIC_TIME_ZONE = 'Asia/Singapore';

/** Abort a request that takes longer than this. */
export const REQUEST_TIMEOUT_MS = 15_000;

/** How often dashboard lists refresh themselves (the API has no push channel). */
export const POLL_INTERVAL_MS = 60_000;

/** Currency used when formatting money (the API sends plain numbers). */
export const CURRENCY = 'SGD';
export const LOCALE = 'en-SG';
```

### 6.3 Stylesheet

#### Step 9 — `src/styles/dashboard.css`

Copy `dashboard.css` from this documentation folder to `src/styles/dashboard.css` (the full file is also in [Appendix A](#appendix-a--srcstylesdashboardcss-full-file)). Do not edit class names: the components depend on them.

### 6.4 API layer (JWT, fetch, validation)

#### Step 10 — `src/api/tokenStore.ts`

Keeps the JWT **in memory only** and lets the auth provider know when the API answers 401.

```ts
/**
 * Holds the JWT in memory only (never localStorage, never logged).
 * A page reload means logging in again - this is intentional (see API guide 3.6).
 */
let accessToken: string | null = null;
let expiresAtMs = 0;

export const tokenStore = {
  /** Current token, or null when missing or expired. */
  get(): string | null {
    if (accessToken !== null && Date.now() >= expiresAtMs) {
      accessToken = null;
      expiresAtMs = 0;
    }
    return accessToken;
  },

  /** Save a token. expiresInSeconds comes from the login response (expires_in). */
  set(token: string, expiresInSeconds: number): void {
    accessToken = token;
    expiresAtMs = Date.now() + expiresInSeconds * 1000;
  },

  clear(): void {
    accessToken = null;
    expiresAtMs = 0;
  },

  /** Expiry as a millisecond timestamp (0 when logged out). */
  expiresAt(): number {
    return expiresAtMs;
  },
};

type Listener = () => void;
let unauthorizedListener: Listener | null = null;

/** The AuthProvider registers here to be told when the API answers 401. Returns an unsubscribe. */
export function onUnauthorized(listener: Listener): () => void {
  unauthorizedListener = listener;
  return () => {
    if (unauthorizedListener === listener) {
      unauthorizedListener = null;
    }
  };
}

export function notifyUnauthorized(): void {
  unauthorizedListener?.();
}
```

#### Step 11 — `src/api/client.ts`

The only place that calls `fetch`. It adds `Authorization: Bearer <token>` and `Content-Type: application/json`, applies a 15 s timeout, converts the API error shape into `ApiError`, validates responses with zod, and defines the retry rules (retry GETs on 503/network errors, never POSTs).

```ts
import { z } from 'zod';
import { API_BASE_URL, REQUEST_TIMEOUT_MS } from '../config';
import { notifyUnauthorized, tokenStore } from './tokenStore';

/** Every failed request becomes an ApiError. Switch on `code`, show `message`, highlight `field`. */
export class ApiError extends Error {
  readonly status: number;
  readonly code: string;
  readonly field: string | undefined;
  readonly retryAfterSeconds: number | undefined;

  constructor(status: number, code: string, message: string, field?: string, retryAfterSeconds?: number) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
    this.code = code;
    this.field = field;
    this.retryAfterSeconds = retryAfterSeconds;
  }
}

const errorBodySchema = z.object({
  error: z.object({
    code: z.string(),
    message: z.string(),
    details: z.object({ field: z.string().optional() }).optional(),
  }),
});

export type QueryParams = Record<string, string | undefined>;

export interface RequestOptions {
  method?: 'GET' | 'POST';
  /** JSON body for POST. Sent as {} when omitted (the API requires a JSON object). */
  body?: unknown;
  /** Query string values. Empty strings and undefined are skipped. */
  query?: QueryParams;
  /** false only for /api/login and /api/health. */
  auth?: boolean;
  /** TanStack Query passes this so leaving a page cancels the request. */
  signal?: AbortSignal;
}

function buildUrl(path: string, query?: QueryParams): string {
  const url = new URL(`${API_BASE_URL}${path}`, window.location.origin);
  for (const [key, value] of Object.entries(query ?? {})) {
    if (value !== undefined && value !== '') {
      url.searchParams.set(key, value);
    }
  }
  return url.toString();
}

async function toApiError(response: Response, authenticated: boolean): Promise<ApiError> {
  const retryHeader = Number(response.headers.get('Retry-After'));
  const retryAfter = Number.isFinite(retryHeader) && retryHeader > 0 ? retryHeader : undefined;

  let parsed: z.infer<typeof errorBodySchema> | null = null;
  try {
    const result = errorBodySchema.safeParse(await response.json());
    parsed = result.success ? result.data : null;
  } catch {
    parsed = null; // not JSON (e.g. proxy error page)
  }

  if (response.status === 401 && authenticated) {
    tokenStore.clear();
    notifyUnauthorized();
  }

  if (parsed !== null) {
    const { code, message, details } = parsed.error;
    return new ApiError(response.status, code, message, details?.field, retryAfter);
  }
  if (response.status === 503) {
    return new ApiError(503, 'service_unavailable', 'The service is temporarily unavailable. Please retry shortly.', undefined, retryAfter);
  }
  return new ApiError(response.status, `http_${response.status}`, 'Unexpected server response.');
}

async function send(path: string, options: RequestOptions): Promise<Response> {
  const method = options.method ?? 'GET';
  const authenticated = options.auth !== false;
  const headers: Record<string, string> = { Accept: 'application/json' };

  if (authenticated) {
    const token = tokenStore.get();
    if (token === null) {
      notifyUnauthorized();
      throw new ApiError(401, 'unauthorized', 'Please log in.');
    }
    headers.Authorization = `Bearer ${token}`;
  }

  let body: string | undefined;
  if (method === 'POST') {
    headers['Content-Type'] = 'application/json';
    body = JSON.stringify(options.body ?? {});
  }

  const timeout = AbortSignal.timeout(REQUEST_TIMEOUT_MS);
  const signal = options.signal ? AbortSignal.any([options.signal, timeout]) : timeout;

  let response: Response;
  try {
    response = await fetch(buildUrl(path, options.query), {
      method,
      headers,
      body,
      signal,
      credentials: 'omit', // the API never uses cookies
      cache: 'no-store',
    });
  } catch (error) {
    if (options.signal?.aborted) {
      throw error; // cancelled by the caller: let TanStack Query handle it
    }
    if (timeout.aborted) {
      throw new ApiError(0, 'timeout', 'The server took too long to respond.');
    }
    throw new ApiError(0, 'network_error', 'Cannot reach the server. Check your connection.');
  }

  if (!response.ok) {
    throw await toApiError(response, authenticated);
  }
  return response;
}

/** Calls the API and validates the JSON response with a zod schema. */
export async function apiJson<S extends z.ZodType>(path: string, schema: S, options: RequestOptions = {}): Promise<z.output<S>> {
  const response = await send(path, options);
  const json: unknown = await response.json();
  const result = schema.safeParse(json);
  if (!result.success) {
    // Log only WHICH fields were wrong, never the values (they may contain patient data).
    if (import.meta.env.DEV) {
      console.warn('[api] unexpected response shape for', path, result.error.issues.map((i) => i.path.join('.')));
    }
    throw new ApiError(response.status, 'unexpected_response', 'The server sent an unexpected response.');
  }
  return result.data;
}

/** Calls the API and returns the raw body as a Blob (CSV download). */
export async function apiBlob(path: string, options: RequestOptions = {}): Promise<Blob> {
  const response = await send(path, options);
  return response.blob();
}

/** User-facing text for any error thrown by a query or mutation. */
export function errorMessage(error: unknown): string {
  if (error instanceof ApiError) {
    return error.message;
  }
  return 'Something went wrong. Please try again.';
}

/** TanStack Query retry rule: retry only temporary failures, and only for reads. */
export function shouldRetryQuery(failureCount: number, error: unknown): boolean {
  if (!(error instanceof ApiError)) {
    return false;
  }
  const temporary = error.status === 503 || error.code === 'network_error' || error.code === 'timeout';
  return temporary && failureCount < 2;
}

/** Wait the server's Retry-After (capped at 30 s), otherwise back off 1 s, 2 s, 4 s... */
export function retryDelayMs(attempt: number, error: unknown): number {
  if (error instanceof ApiError && error.retryAfterSeconds !== undefined) {
    return Math.min(error.retryAfterSeconds, 30) * 1000;
  }
  return Math.min(1000 * 2 ** attempt, 8000);
}
```

#### Step 12 — `src/api/schemas.ts`

zod schemas for **every** API response (from `docs/api.md`). TypeScript types are inferred from them, so types and runtime checks never drift apart.

```ts
import { z } from 'zod';

/* Enums -------------------------------------------------------------------------------------- */
export const PATIENT_STATUSES = ['active', 'inactive', 'pending', 'archived'] as const;
export const APPOINTMENT_STATUSES = ['scheduled', 'completed', 'cancelled', 'no_show'] as const;
export const VISIT_TYPES = ['consultation', 'follow_up', 'lab_review', 'vaccination'] as const;
export const INVOICE_STATUSES = ['unpaid', 'partial', 'paid', 'void'] as const;
export const GENDERS = ['M', 'F', 'O'] as const;

export type PatientStatus = (typeof PATIENT_STATUSES)[number];
export type AppointmentStatus = (typeof APPOINTMENT_STATUSES)[number];
export type VisitType = (typeof VISIT_TYPES)[number];
export type InvoiceStatus = (typeof INVOICE_STATUSES)[number];

/* Shared ------------------------------------------------------------------------------------- */
const id = z.number().int().positive();
const money = z.number();
const nullableText = z.string().nullable();
const patientRef = z.object({ id, mrn: z.string(), full_name: z.string() });

/* Health & auth ------------------------------------------------------------------------------ */
export const healthSchema = z.object({
  status: z.enum(['ok', 'unavailable']),
  database: z.string(),
});

export const userSchema = z.object({
  id,
  tenant_id: id,
  username: z.string(),
  full_name: z.string(),
  role: z.string(), // admin | doctor | receptionist
});

export const loginResponseSchema = z.object({
  token_type: z.literal('Bearer'),
  access_token: z.string().min(1),
  expires_in: z.number().int().nonnegative(),
  expires_at: z.string(),
  user: userSchema,
});

export const meResponseSchema = z.object({
  data: userSchema.extend({ expires_at: z.string() }),
});

/* Patients ----------------------------------------------------------------------------------- */
export const patientSchema = z.object({
  id,
  mrn: z.string(),
  first_name: z.string(),
  last_name: z.string(),
  full_name: z.string(),
  dob: nullableText,
  gender: nullableText,
  phone: nullableText,
  email: nullableText,
  insurance_provider: nullableText,
  status: z.enum(PATIENT_STATUSES),
});

export const patientDetailSchema = patientSchema.extend({
  address: nullableText,
  created_at: nullableText,
  updated_at: nullableText,
});

export const patientListResponseSchema = z.object({
  data: z.array(patientSchema),
  meta: z.object({ count: z.number().int(), active: z.number().int(), pending: z.number().int() }),
});

export const patientResponseSchema = z.object({ data: patientDetailSchema });

/* Appointments ------------------------------------------------------------------------------- */
export const appointmentSchema = z.object({
  id,
  appointment_date: z.string(), // clinic local time "YYYY-MM-DD HH:MM:SS"
  duration_minutes: z.number().int(),
  visit_type: z.enum(VISIT_TYPES),
  status: z.enum(APPOINTMENT_STATUSES),
  chief_complaint: nullableText,
  consultation_fee: money,
  patient: patientRef,
  doctor: z.object({ id, full_name: z.string() }),
});

export const appointmentListResponseSchema = z.object({
  data: z.array(appointmentSchema),
  meta: z.object({ count: z.number().int() }),
});

export const appointmentResponseSchema = z.object({ data: appointmentSchema });

/* Invoices & payments ------------------------------------------------------------------------ */
export const invoiceSchema = z.object({
  id,
  invoice_no: z.string(),
  appointment_id: id.nullable(),
  subtotal: money,
  discount_percent: z.number(),
  insurance_coverage: money,
  tax_amount: money,
  total_due: money,
  amount_paid: money,
  balance: money,
  payment_method: nullableText,
  status: z.enum(INVOICE_STATUSES),
  issued_date: z.string(),
  paid_at: nullableText,
  patient: patientRef,
});

export const invoiceListResponseSchema = z.object({
  data: z.array(invoiceSchema),
  meta: z.object({ count: z.number().int() }),
});

export const invoicePreviewResponseSchema = z.object({
  data: z.object({
    subtotal: money,
    discount_amount: money,
    insurance_coverage: money,
    tax_amount: money,
    total_due: money, // can be negative
    tax_rate: z.number(),
  }),
});

export const paymentResponseSchema = z.object({
  data: z.object({
    invoice_id: id,
    reference_no: z.string(),
    amount: money,
    amount_paid: money,
    status: z.enum(INVOICE_STATUSES),
  }),
});

/* Reports ------------------------------------------------------------------------------------ */
export const revenueReportResponseSchema = z.object({
  data: z.object({
    from: nullableText,
    to: nullableText,
    total_billed: money,
    total_collected: money,
    outstanding: money,
    doctors: z.array(
      z.object({
        doctor: z.string(),
        billed: money,
        collected: money,
        invoices: z.array(z.string()),
      }),
    ),
  }),
});

/* Types used by components ------------------------------------------------------------------- */
export type User = z.infer<typeof userSchema>;
export type Patient = z.infer<typeof patientSchema>;
export type PatientDetail = z.infer<typeof patientDetailSchema>;
export type Appointment = z.infer<typeof appointmentSchema>;
export type Invoice = z.infer<typeof invoiceSchema>;
export type InvoicePreview = z.infer<typeof invoicePreviewResponseSchema>['data'];
export type PaymentResult = z.infer<typeof paymentResponseSchema>['data'];
export type RevenueReport = z.infer<typeof revenueReportResponseSchema>['data'];
```

#### Step 13 — `src/api/endpoints.ts`

One function per API route. Components and hooks use `api.xxx()`; they never build URLs themselves.

```ts
import { apiBlob, apiJson } from './client';
import {
  appointmentListResponseSchema,
  appointmentResponseSchema,
  healthSchema,
  invoiceListResponseSchema,
  invoicePreviewResponseSchema,
  loginResponseSchema,
  meResponseSchema,
  patientListResponseSchema,
  patientResponseSchema,
  paymentResponseSchema,
  revenueReportResponseSchema,
  type AppointmentStatus,
  type InvoiceStatus,
  type PatientStatus,
  type VisitType,
} from './schemas';

/* Request bodies ----------------------------------------------------------------------------- */
export interface NewPatientInput {
  mrn: string;
  first_name: string;
  last_name: string;
  dob?: string;
  gender?: 'M' | 'F' | 'O' | '';
  phone?: string;
  email?: string;
  address?: string;
  insurance_provider?: string;
  insurance_policy_no?: string;
  national_id?: string; // write-only: never returned by the API
}

export interface NewAppointmentInput {
  patient_id: number;
  doctor_id: number;
  appointment_date: string; // clinic local time, e.g. "2026-12-02T09:30"
  visit_type: VisitType;
  chief_complaint?: string;
  consultation_fee?: number;
}

export interface InvoicePreviewInput {
  subtotal: number;
  discount_percent?: number;
  insurance_coverage?: number;
}

export interface PaymentInput {
  amount: number;
  payment_method: string; // e.g. "cash", "card", "bank_transfer" - NEVER card numbers
}

export interface DateRange {
  from?: string; // YYYY-MM-DD - send both or neither
  to?: string;
}

/* One function per API route ----------------------------------------------------------------- */
export const api = {
  health: () => apiJson('/api/health', healthSchema, { auth: false }),

  login: (username: string, password: string) =>
    apiJson('/api/login', loginResponseSchema, { method: 'POST', body: { username, password }, auth: false }),

  me: (signal?: AbortSignal) => apiJson('/api/me', meResponseSchema, { signal }),

  patients: (filters: { q?: string; status?: PatientStatus | '' }, signal?: AbortSignal) =>
    apiJson('/api/patients', patientListResponseSchema, { query: filters, signal }),

  patient: (id: number, signal?: AbortSignal) => apiJson(`/api/patients/${id}`, patientResponseSchema, { signal }),

  createPatient: (input: NewPatientInput) =>
    apiJson('/api/patients', patientResponseSchema, { method: 'POST', body: input }),

  appointments: (filters: { status?: AppointmentStatus | '' }, signal?: AbortSignal) =>
    apiJson('/api/appointments', appointmentListResponseSchema, { query: filters, signal }),

  createAppointment: (input: NewAppointmentInput) =>
    apiJson('/api/appointments', appointmentResponseSchema, { method: 'POST', body: input }),

  invoices: (filters: { status?: InvoiceStatus | '' }, signal?: AbortSignal) =>
    apiJson('/api/invoices', invoiceListResponseSchema, { query: filters, signal }),

  previewInvoice: (input: InvoicePreviewInput) =>
    apiJson('/api/invoices/preview-total', invoicePreviewResponseSchema, { method: 'POST', body: input }),

  recordPayment: (invoiceId: number, input: PaymentInput) =>
    apiJson(`/api/invoices/${invoiceId}/payments`, paymentResponseSchema, { method: 'POST', body: input }),

  revenue: (range: DateRange, signal?: AbortSignal) =>
    apiJson('/api/reports/revenue', revenueReportResponseSchema, { query: { ...range }, signal }),

  revenueCsv: (range: DateRange) => apiBlob('/api/reports/revenue', { query: { ...range, format: 'csv' } }),
};
```

### 6.5 Helpers and hooks

#### Step 14 — `src/lib/format.ts`

Money and date formatting. Clinic date-times from the API (`2026-12-02 09:30:00`) are shown **as clinic time**, never converted with the device timezone. Also: date ranges for charts and percentage change for trends.

```ts
import { endOfMonth, format, isValid, parse, startOfMonth, subDays, subMonths } from 'date-fns';
import { CLINIC_TIME_ZONE, CURRENCY, LOCALE } from '../config';

const moneyFormatter = new Intl.NumberFormat(LOCALE, { style: 'currency', currency: CURRENCY });
const numberFormatter = new Intl.NumberFormat(LOCALE);

export function formatMoney(value: number): string {
  return moneyFormatter.format(value);
}

export function formatNumber(value: number): string {
  return numberFormatter.format(value);
}

/**
 * "2026-12-02 09:30:00" (clinic local time from the API) -> "2 Dec 2026, 09:30".
 * parse() + format() both use wall-clock values, so the device timezone does not shift the hour.
 */
export function formatClinicDateTime(value: string | null): string {
  if (!value) return '—';
  const date = parse(value, 'yyyy-MM-dd HH:mm:ss', new Date());
  return isValid(date) ? format(date, 'd MMM yyyy, HH:mm') : value;
}

/** "1990-04-21" -> "21 Apr 1990". */
export function formatDate(value: string | null): string {
  if (!value) return '—';
  const date = parse(value, 'yyyy-MM-dd', new Date());
  return isValid(date) ? format(date, 'd MMM yyyy') : value;
}

/** Current clinic wall-clock time as "YYYY-MM-DD HH:MM:SS" (same format as the API). */
export function clinicNow(): string {
  const parts = new Intl.DateTimeFormat('en-GB', {
    timeZone: CLINIC_TIME_ZONE,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
    hourCycle: 'h23',
  }).formatToParts(new Date());
  const get = (type: Intl.DateTimeFormatPartTypes): string => parts.find((p) => p.type === type)?.value ?? '00';
  return `${get('year')}-${get('month')}-${get('day')} ${get('hour')}:${get('minute')}:${get('second')}`;
}

/** Today's clinic date "YYYY-MM-DD". */
export function clinicToday(): string {
  return clinicNow().slice(0, 10);
}

/** First day of the current clinic month "YYYY-MM-01". */
export function clinicMonthStart(): string {
  return `${clinicToday().slice(0, 7)}-01`;
}

/** "no_show" -> "no show", "follow_up" -> "follow up". */
export function labelize(value: string): string {
  return value.replace(/_/g, ' ');
}

/** "Demo User" -> "DU". */
export function initials(name: string): string {
  return name
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((word) => word[0]?.toUpperCase() ?? '')
    .join('');
}

/** Clinic date N days before today, "YYYY-MM-DD". */
export function clinicDaysAgo(days: number): string {
  return format(subDays(parse(clinicToday(), 'yyyy-MM-dd', new Date()), days), 'yyyy-MM-dd');
}

/** First and last day of the previous clinic month. */
export function clinicPreviousMonth(): { from: string; to: string } {
  const previous = subMonths(parse(clinicToday(), 'yyyy-MM-dd', new Date()), 1);
  return { from: format(startOfMonth(previous), 'yyyy-MM-dd'), to: format(endOfMonth(previous), 'yyyy-MM-dd') };
}

/** "2026-12-02" -> "2 Dec" (chart axis labels). */
export function formatShortDate(value: string): string {
  const date = parse(value, 'yyyy-MM-dd', new Date());
  return isValid(date) ? format(date, 'd MMM') : value;
}

/** Compact money for chart axes: 1250 -> "$1.3K". */
export function formatMoneyCompact(value: number): string {
  return new Intl.NumberFormat(LOCALE, { style: 'currency', currency: CURRENCY, notation: 'compact', maximumFractionDigits: 1 }).format(value);
}

/** Percentage change, or null when the previous value is 0. */
export function percentChange(current: number, previous: number): number | null {
  return previous === 0 ? null : ((current - previous) / previous) * 100;
}
```

#### Step 15 — `src/lib/preferences.ts`

Safe `localStorage` access for the two UI preferences (theme, collapsed sidebar). **Never** store tokens or patient data here.

```ts
/**
 * Tiny per-browser UI preferences (theme, collapsed sidebar). NEVER store tokens or patient data here.
 * Storage can be blocked (private mode), so every access is wrapped in try/catch.
 */
export function readPreference(key: string): string | null {
  try {
    return window.localStorage.getItem(`medcare.${key}`);
  } catch {
    return null;
  }
}

export function writePreference(key: string, value: string | null): void {
  try {
    if (value === null) window.localStorage.removeItem(`medcare.${key}`);
    else window.localStorage.setItem(`medcare.${key}`, value);
  } catch {
    // ignore: preferences are optional
  }
}
```

#### Step 16 — `src/hooks/useDebouncedValue.ts`

Waits until the user stops typing before searching.

```ts
import { useEffect, useState } from 'react';

/** Returns `value` only after it stopped changing for `delayMs` (used for search boxes). */
export function useDebouncedValue<T>(value: T, delayMs = 300): T {
  const [debounced, setDebounced] = useState(value);
  useEffect(() => {
    const id = window.setTimeout(() => setDebounced(value), delayMs);
    return () => window.clearTimeout(id);
  }, [value, delayMs]);
  return debounced;
}
```

#### Step 17 — `src/hooks/useTheme.ts`

Light/dark toggle. Sets `<html data-theme>` which the stylesheet reads.

```ts
import { useCallback, useEffect, useState } from 'react';
import { readPreference, writePreference } from '../lib/preferences';

type Theme = 'light' | 'dark';

function systemTheme(): Theme {
  return window.matchMedia?.('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
}

/** Light/dark theme. Sets <html data-theme="..."> which dashboard.css reads. */
export function useTheme(): { theme: Theme; toggleTheme: () => void } {
  const [theme, setTheme] = useState<Theme>(() => {
    const saved = readPreference('theme');
    return saved === 'light' || saved === 'dark' ? saved : systemTheme();
  });

  useEffect(() => {
    document.documentElement.dataset.theme = theme;
  }, [theme]);

  const toggleTheme = useCallback(() => {
    setTheme((current) => {
      const next: Theme = current === 'dark' ? 'light' : 'dark';
      writePreference('theme', next);
      return next;
    });
  }, []);

  return { theme, toggleTheme };
}
```

#### Step 18 — `src/hooks/queries.ts`

TanStack Query hooks. Reads are cached and polled every 60 s; writes invalidate the related lists.

```ts
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { POLL_INTERVAL_MS } from '../config';
import {
  api,
  type DateRange,
  type InvoicePreviewInput,
  type NewAppointmentInput,
  type NewPatientInput,
  type PaymentInput,
} from '../api/endpoints';
import type { AppointmentStatus, InvoiceStatus, PatientStatus } from '../api/schemas';

/** All query keys in one place, so invalidation is consistent. */
export const queryKeys = {
  patients: (filters: { q?: string; status?: PatientStatus | '' }) => ['patients', filters] as const,
  patient: (id: number) => ['patients', 'detail', id] as const,
  appointments: (filters: { status?: AppointmentStatus | '' }) => ['appointments', filters] as const,
  invoices: (filters: { status?: InvoiceStatus | '' }) => ['invoices', filters] as const,
  invoicePreview: (input: InvoicePreviewInput) => ['invoice-preview', input] as const,
  revenue: (range: DateRange) => ['revenue', range] as const,
};

/* Reads -------------------------------------------------------------------------------------- */
export function usePatients(filters: { q?: string; status?: PatientStatus | '' }) {
  return useQuery({
    queryKey: queryKeys.patients(filters),
    queryFn: ({ signal }) => api.patients(filters, signal),
    placeholderData: keepPreviousData, // keep the old list visible while typing
  });
}

export function usePatient(id: number) {
  return useQuery({
    queryKey: queryKeys.patient(id),
    queryFn: ({ signal }) => api.patient(id, signal),
    enabled: Number.isInteger(id) && id > 0,
  });
}

export function useAppointments(filters: { status?: AppointmentStatus | '' } = {}) {
  return useQuery({
    queryKey: queryKeys.appointments(filters),
    queryFn: ({ signal }) => api.appointments(filters, signal),
    refetchInterval: POLL_INTERVAL_MS,
  });
}

export function useInvoices(filters: { status?: InvoiceStatus | '' } = {}) {
  return useQuery({
    queryKey: queryKeys.invoices(filters),
    queryFn: ({ signal }) => api.invoices(filters, signal),
    refetchInterval: POLL_INTERVAL_MS,
  });
}

export function useRevenue(range: DateRange) {
  return useQuery({
    queryKey: queryKeys.revenue(range),
    queryFn: ({ signal }) => api.revenue(range, signal),
  });
}

/** Live invoice total. Disabled until subtotal is a valid number. Nothing is saved. */
export function useInvoicePreview(input: InvoicePreviewInput, enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.invoicePreview(input),
    queryFn: () => api.previewInvoice(input),
    enabled,
    placeholderData: keepPreviousData,
  });
}

/* Writes (never retried automatically) -------------------------------------------------------- */
export function useCreatePatient() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (input: NewPatientInput) => api.createPatient(input),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ['patients'] }),
  });
}

export function useCreateAppointment() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (input: NewAppointmentInput) => api.createAppointment(input),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ['appointments'] }),
  });
}

export function useRecordPayment() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ invoiceId, input }: { invoiceId: number; input: PaymentInput }) => api.recordPayment(invoiceId, input),
    onSettled: () => {
      // Refresh even on error: the balance may have changed (see API guide 7.11).
      void queryClient.invalidateQueries({ queryKey: ['invoices'] });
      void queryClient.invalidateQueries({ queryKey: ['revenue'] });
    },
  });
}
```

### 6.6 Authentication

#### Step 19 — `src/auth/AuthContext.tsx`

Login, logout, auto-logout exactly at token expiry, and logout on any 401. Logging out also clears all cached patient data.

```tsx
import { createContext, useCallback, useContext, useEffect, useMemo, useState, type ReactNode } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { api } from '../api/endpoints';
import type { User } from '../api/schemas';
import { onUnauthorized, tokenStore } from '../api/tokenStore';

const SESSION_EXPIRED = 'Your session has expired. Please log in again.';

interface AuthContextValue {
  user: User | null;
  /** Message to show on the login page (e.g. "session expired"), or null. */
  notice: string | null;
  login: (username: string, password: string) => Promise<User>;
  logout: (notice?: string) => void;
}

const AuthContext = createContext<AuthContextValue | null>(null);

export function AuthProvider({ children }: { children: ReactNode }) {
  const queryClient = useQueryClient();
  const [user, setUser] = useState<User | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  const logout = useCallback(
    (message?: string) => {
      tokenStore.clear();
      queryClient.clear(); // drop all cached patient data from memory
      setUser(null);
      setNotice(message ?? null);
    },
    [queryClient],
  );

  // Any 401 from the API logs the user out.
  useEffect(() => onUnauthorized(() => logout(SESSION_EXPIRED)), [logout]);

  // Log out exactly when the token expires (there is no refresh token).
  useEffect(() => {
    if (user === null) return;
    const remaining = Math.max(0, tokenStore.expiresAt() - Date.now());
    const id = window.setTimeout(() => logout(SESSION_EXPIRED), remaining);
    return () => window.clearTimeout(id);
  }, [user, logout]);

  const login = useCallback(async (username: string, password: string) => {
    const result = await api.login(username, password);
    tokenStore.set(result.access_token, result.expires_in);
    setNotice(null);
    setUser(result.user);
    return result.user;
  }, []);

  const value = useMemo(() => ({ user, notice, login, logout }), [user, notice, login, logout]);
  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}

export function useAuth(): AuthContextValue {
  const context = useContext(AuthContext);
  if (context === null) {
    throw new Error('useAuth must be used inside <AuthProvider>.');
  }
  return context;
}
```

#### Step 20 — `src/auth/RequireAuth.tsx`

Protects every page except `/login`.

```tsx
import type { ReactNode } from 'react';
import { Navigate, useLocation } from 'react-router';
import { useAuth } from './AuthContext';

/** Sends anonymous users to /login and remembers where they wanted to go. */
export function RequireAuth({ children }: { children: ReactNode }) {
  const { user } = useAuth();
  const location = useLocation();
  if (user === null) {
    return <Navigate to="/login" replace state={{ from: location.pathname + location.search }} />;
  }
  return children;
}
```

### 6.7 Shared components

#### Step 21 — `src/components/StatusBadge.tsx`

Soft-coloured status pill.

```tsx
import { labelize } from '../lib/format';

/** Coloured pill for any status value (patient, appointment or invoice). CSS: .badge--<status> */
export function StatusBadge({ status }: { status: string }) {
  return <span className={`badge badge--${status}`}>{labelize(status)}</span>;
}
```

#### Step 22 — `src/components/KpiCard.tsx`

Metric card: uppercase label, big value, optional trend arrow (↑ green / ↓ red), hint and progress bar, icon top-right.

```tsx
import type { LucideIcon } from 'lucide-react';
import { ArrowDown, ArrowUp, Minus } from 'lucide-react';

export interface Trend {
  direction: 'up' | 'down' | 'neutral';
  /** Short value such as "5.27%" or "3". */
  value: string;
  /** Text after the value, such as "Since last month". */
  label: string;
}

interface KpiCardProps {
  label: string;
  value: string;
  icon: LucideIcon;
  tone?: 'blue' | 'green' | 'amber' | 'rose' | 'plain';
  trend?: Trend;
  hint?: string;
  /** 0-100: shows a progress bar under the value. */
  progress?: number;
  loading?: boolean;
}

const TREND_ICONS = { up: ArrowUp, down: ArrowDown, neutral: Minus } as const;

export function KpiCard({ label, value, icon: Icon, tone = 'plain', trend, hint, progress, loading = false }: KpiCardProps) {
  const TrendIcon = trend ? TREND_ICONS[trend.direction] : null;
  return (
    <article className="kpi-card">
      <div className={`kpi-card__icon kpi-card__icon--${tone}`} aria-hidden="true">
        <Icon size={26} strokeWidth={1.6} />
      </div>
      <div className="kpi-card__body">
        <p className="kpi-card__label">{label}</p>
        {loading ? (
          <span className="skeleton" style={{ width: 120, height: 34, margin: '12px 0 8px' }} />
        ) : (
          <p className="kpi-card__value">{value}</p>
        )}
        {!loading && (trend || hint) && (
          <p className="kpi-card__footer">
            {trend && TrendIcon && (
              <span className={`trend trend--${trend.direction}`}>
                <TrendIcon size={14} strokeWidth={2.5} aria-hidden="true" /> {trend.value}
              </span>
            )}
            <span className="kpi-card__hint">{trend ? trend.label : hint}</span>
          </p>
        )}
        {!loading && progress !== undefined && (
          <div className="progress" role="progressbar" aria-valuenow={Math.round(progress)} aria-valuemin={0} aria-valuemax={100}>
            <div className="progress__bar" style={{ width: `${Math.max(0, Math.min(100, progress))}%` }} />
          </div>
        )}
      </div>
    </article>
  );
}
```

#### Step 23 — `src/components/Avatar.tsx`

`<Person>`: initials avatar + name (+ optional MRN/invoice number) for tables and lists.

```tsx
import { initials } from '../lib/format';

/** Initials in a circle, next to a name and an optional second line. */
export function Person({ name, detail }: { name: string; detail?: string }) {
  return (
    <span className="person">
      <span className="person__avatar" aria-hidden="true">{initials(name)}</span>
      <span>
        <span className="table__strong">{name}</span>
        {detail && <span className="table__muted table__mono" style={{ display: 'block' }}>{detail}</span>}
      </span>
    </span>
  );
}
```

#### Step 24 — `src/components/States.tsx`

Loading, error (with retry), empty and form-error components.

```tsx
import { CircleAlert, Inbox } from 'lucide-react';
import { errorMessage } from '../api/client';

export function LoadingState({ label = 'Loading…' }: { label?: string }) {
  return (
    <div className="state" role="status">
      <span className="spinner" aria-hidden="true" />
      <span>{label}</span>
    </div>
  );
}

export function ErrorState({ error, onRetry }: { error: unknown; onRetry?: () => void }) {
  return (
    <div className="state state--error" role="alert">
      <CircleAlert size={28} aria-hidden="true" />
      <span>{errorMessage(error)}</span>
      {onRetry && (
        <button type="button" className="btn btn--secondary btn--sm" onClick={onRetry}>
          Try again
        </button>
      )}
    </div>
  );
}

export function EmptyState({ message }: { message: string }) {
  return (
    <div className="state">
      <Inbox size={28} aria-hidden="true" />
      <span>{message}</span>
    </div>
  );
}

export function FormAlert({ message }: { message: string | null }) {
  if (!message) return null;
  return (
    <div className="alert alert--error" role="alert">
      <CircleAlert size={16} aria-hidden="true" />
      <span>{message}</span>
    </div>
  );
}
```

#### Step 25 — `src/components/Modal.tsx`

Accessible dialog (Escape / backdrop / X closes it).

```tsx
import { useEffect, useId, type ReactNode } from 'react';
import { X } from 'lucide-react';

interface ModalProps {
  title: string;
  onClose: () => void;
  children: ReactNode;
  size?: 'md' | 'sm';
}

/** Accessible dialog: closes on Escape, on backdrop click and on the X button. */
export function Modal({ title, onClose, children, size = 'md' }: ModalProps) {
  const titleId = useId();

  useEffect(() => {
    const onKey = (event: KeyboardEvent) => {
      if (event.key === 'Escape') onClose();
    };
    document.addEventListener('keydown', onKey);
    const previousOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    return () => {
      document.removeEventListener('keydown', onKey);
      document.body.style.overflow = previousOverflow;
    };
  }, [onClose]);

  return (
    <div className="modal-backdrop" onMouseDown={(event) => event.target === event.currentTarget && onClose()}>
      <div className={size === 'sm' ? 'modal modal--sm' : 'modal'} role="dialog" aria-modal="true" aria-labelledby={titleId}>
        <header className="modal__header">
          <h2 className="modal__title" id={titleId}>
            {title}
          </h2>
          <button type="button" className="btn btn--ghost btn--icon" onClick={onClose} aria-label="Close">
            <X size={18} />
          </button>
        </header>
        <div className="modal__body">{children}</div>
      </div>
    </div>
  );
}
```

#### Step 26 — `src/components/Field.tsx`

Label + input + hint/error wrapper.

```tsx
import type { ReactNode } from 'react';

interface FieldProps {
  label: string;
  htmlFor: string;
  error?: string;
  hint?: string;
  required?: boolean;
  className?: string;
  children: ReactNode;
}

/** Label + input + hint/error, with the CSS classes from dashboard.css. */
export function Field({ label, htmlFor, error, hint, required = false, className, children }: FieldProps) {
  return (
    <div className={className ? `field ${className}` : 'field'}>
      <label className="field__label" htmlFor={htmlFor}>
        {label} {required && <span className="field__required">*</span>}
      </label>
      {children}
      {error ? (
        <span className="field__error" role="alert">
          {error}
        </span>
      ) : (
        hint && <span className="field__hint">{hint}</span>
      )}
    </div>
  );
}
```

#### Step 27 — `src/components/TrendAreaChart.tsx`

Smooth green area chart with a fading gradient (Dashboard "Billing overview"). Colours come from CSS.

```tsx
import { Area, AreaChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';

export interface TrendPoint {
  label: string; // x-axis text, e.g. "2 Dec"
  value: number;
}

interface TrendAreaChartProps {
  data: TrendPoint[];
  valueName: string;
  formatValue: (value: number) => string;
  formatAxis?: (value: number) => string;
}

/** Smooth green area chart. Colours: --chart-area in dashboard.css. */
export function TrendAreaChart({ data, valueName, formatValue, formatAxis = formatValue }: TrendAreaChartProps) {
  return (
    <div className="chart chart--tall" role="img" aria-label={`${valueName} over time`}>
      <ResponsiveContainer width="100%" height="100%">
        <AreaChart data={data} margin={{ top: 12, right: 12, bottom: 0, left: 0 }}>
          <defs>
            <linearGradient id="medcare-area-gradient" x1="0" y1="0" x2="0" y2="1">
              <stop offset="0%" className="area-gradient-top" />
              <stop offset="100%" className="area-gradient-bottom" />
            </linearGradient>
          </defs>
          <CartesianGrid vertical={false} />
          <XAxis dataKey="label" tickLine={false} axisLine={false} minTickGap={16} tickMargin={10} />
          <YAxis tickLine={false} axisLine={false} width={64} tickFormatter={(v: number) => formatAxis(v)} />
          <Tooltip formatter={(value) => [formatValue(Number(value)), valueName]} />
          <Area type="monotone" dataKey="value" name={valueName} className="area-main" activeDot={{ r: 5, strokeWidth: 2 }} />
        </AreaChart>
      </ResponsiveContainer>
    </div>
  );
}
```

#### Step 28 — `src/components/HorizontalBarChart.tsx`

Ranked horizontal indigo bars (Dashboard "Revenue by doctor").

```tsx
import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';

export interface BarItem {
  label: string;
  value: number;
}

interface HorizontalBarChartProps {
  data: BarItem[];
  valueName: string;
  formatValue: (value: number) => string;
  formatAxis?: (value: number) => string;
}

/** Ranked horizontal bars (largest first). Colour: --chart-bar in dashboard.css. */
export function HorizontalBarChart({ data, valueName, formatValue, formatAxis = formatValue }: HorizontalBarChartProps) {
  const height = Math.max(220, data.length * 44 + 40);
  return (
    <div className="chart" style={{ height }} role="img" aria-label={`${valueName} ranking`}>
      <ResponsiveContainer width="100%" height="100%">
        <BarChart data={data} layout="vertical" margin={{ top: 0, right: 16, bottom: 0, left: 8 }} barCategoryGap={10}>
          <CartesianGrid horizontal={false} />
          <XAxis type="number" tickLine={false} axisLine={false} tickFormatter={(v: number) => formatAxis(v)} />
          <YAxis type="category" dataKey="label" tickLine={false} axisLine={false} width={130} />
          <Tooltip formatter={(value) => [formatValue(Number(value)), valueName]} />
          <Bar dataKey="value" name={valueName} className="bar-main" radius={[0, 4, 4, 0]} maxBarSize={22} />
        </BarChart>
      </ResponsiveContainer>
    </div>
  );
}
```

#### Step 29 — `src/components/RevenueChart.tsx`

Grouped billed vs collected bars (Reports page).

```tsx
import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import type { RevenueReport } from '../api/schemas';
import { formatMoney, formatMoneyCompact } from '../lib/format';

/** Billed vs collected per doctor. Colours come from --chart-1 / --chart-2 in dashboard.css. */
export function RevenueChart({ doctors }: { doctors: RevenueReport['doctors'] }) {
  return (
    <>
      <div className="chart-legend" aria-hidden="true">
        <span className="chart-legend__item">
          <span className="chart-legend__swatch chart-legend__swatch--1" /> Billed
        </span>
        <span className="chart-legend__item">
          <span className="chart-legend__swatch chart-legend__swatch--2" /> Collected
        </span>
      </div>
      <div className="chart" role="img" aria-label="Revenue billed and collected per doctor">
        <ResponsiveContainer width="100%" height="100%">
          <BarChart data={doctors} margin={{ top: 16, right: 8, bottom: 0, left: 8 }} barGap={4}>
            <CartesianGrid vertical={false} />
            <XAxis dataKey="doctor" tickLine={false} />
            <YAxis tickLine={false} axisLine={false} width={64} tickFormatter={(v: number) => formatMoneyCompact(v)} />
            <Tooltip formatter={(value) => formatMoney(Number(value))} />
            <Bar dataKey="billed" name="Billed" className="bar-billed" radius={[4, 4, 0, 0]} maxBarSize={36} />
            <Bar dataKey="collected" name="Collected" className="bar-collected" radius={[4, 4, 0, 0]} maxBarSize={36} />
          </BarChart>
        </ResponsiveContainer>
      </div>
    </>
  );
}
```

#### Step 30 — `src/components/AppLayout.tsx`

Sidebar (sections, badges, collapse), top bar (search, theme, full screen, user menu) and the page outlet. To add a menu item, edit `sections`.

```tsx
import { useEffect, useRef, useState, type FormEvent } from 'react';
import { NavLink, Outlet, useNavigate } from 'react-router';
import clsx from 'clsx';
import {
  CalendarDays,
  ChartColumn,
  ChevronDown,
  Expand,
  LayoutDashboard,
  LogOut,
  Menu,
  Moon,
  Receipt,
  Search,
  Shrink,
  Stethoscope,
  Sun,
  Users,
  type LucideIcon,
} from 'lucide-react';
import { useAuth } from '../auth/AuthContext';
import { useAppointments, useInvoices } from '../hooks/queries';
import { useTheme } from '../hooks/useTheme';
import { clinicNow, clinicToday, initials } from '../lib/format';
import { readPreference, writePreference } from '../lib/preferences';

interface NavItem {
  to: string;
  label: string;
  icon: LucideIcon;
  end?: boolean;
  badge?: { value: number; tone: 'success' | 'danger' | 'info' };
}

const MOBILE_QUERY = '(max-width: 900px)';

/** Live counts for the sidebar badges (shared cache with the pages, so no extra requests). */
function useNavBadges() {
  const appointments = useAppointments();
  const invoices = useInvoices();
  const today = clinicToday();
  const todayCount = (appointments.data?.data ?? []).filter((a) => a.appointment_date.startsWith(today)).length;
  const openCount = (invoices.data?.data ?? []).filter((i) => i.status === 'unpaid' || i.status === 'partial').length;
  return { todayCount, openCount };
}

/** Clinic wall-clock time "HH:MM", updated every 30 s. */
function useClinicClock(): string {
  const [now, setNow] = useState(() => clinicNow().slice(11, 16));
  useEffect(() => {
    const id = window.setInterval(() => setNow(clinicNow().slice(11, 16)), 30_000);
    return () => window.clearInterval(id);
  }, []);
  return now;
}

function UserMenu() {
  const { user, logout } = useAuth();
  const [open, setOpen] = useState(false);
  const ref = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (!open) return;
    const onClick = (event: MouseEvent) => {
      if (ref.current && !ref.current.contains(event.target as Node)) setOpen(false);
    };
    const onKey = (event: KeyboardEvent) => event.key === 'Escape' && setOpen(false);
    document.addEventListener('mousedown', onClick);
    document.addEventListener('keydown', onKey);
    return () => {
      document.removeEventListener('mousedown', onClick);
      document.removeEventListener('keydown', onKey);
    };
  }, [open]);

  if (!user) return null;
  return (
    <div className="user-menu" ref={ref}>
      <button type="button" className="user-menu__trigger" aria-haspopup="menu" aria-expanded={open} onClick={() => setOpen((o) => !o)}>
        <span className="user-menu__avatar" aria-hidden="true">{initials(user.full_name)}</span>
        <span className="user-menu__text">
          <span className="user-menu__name">{user.full_name}</span>
          <span className="user-menu__role">{user.role}</span>
        </span>
        <ChevronDown size={16} aria-hidden="true" />
      </button>
      {open && (
        <div className="user-menu__dropdown" role="menu">
          <p className="user-menu__header">Welcome!</p>
          <button type="button" role="menuitem" className="user-menu__item" onClick={() => logout()}>
            <LogOut size={16} aria-hidden="true" /> Log out
          </button>
        </div>
      )}
    </div>
  );
}

export function AppLayout() {
  const navigate = useNavigate();
  const { theme, toggleTheme } = useTheme();
  const { todayCount, openCount } = useNavBadges();
  const clock = useClinicClock();
  const [collapsed, setCollapsed] = useState(() => readPreference('sidebar') === 'collapsed');
  const [mobileOpen, setMobileOpen] = useState(false);
  const [search, setSearch] = useState('');
  const [fullscreen, setFullscreen] = useState(false);

  useEffect(() => {
    const onChange = () => setFullscreen(document.fullscreenElement !== null);
    document.addEventListener('fullscreenchange', onChange);
    return () => document.removeEventListener('fullscreenchange', onChange);
  }, []);

  const toggleMenu = () => {
    if (window.matchMedia(MOBILE_QUERY).matches) {
      setMobileOpen(true);
      return;
    }
    setCollapsed((c) => {
      writePreference('sidebar', c ? null : 'collapsed');
      return !c;
    });
  };

  const toggleFullscreen = () => {
    if (document.fullscreenElement) void document.exitFullscreen();
    else void document.documentElement.requestFullscreen?.();
  };

  const onSearch = (event: FormEvent) => {
    event.preventDefault();
    const q = search.trim();
    navigate(q ? `/patients?q=${encodeURIComponent(q)}` : '/patients');
  };

  const sections: { label: string; items: NavItem[] }[] = [
    { label: 'Navigation', items: [{ to: '/', label: 'Dashboard', icon: LayoutDashboard, end: true }] },
    {
      label: 'Clinic',
      items: [
        { to: '/patients', label: 'Patients', icon: Users },
        { to: '/appointments', label: 'Appointments', icon: CalendarDays, badge: { value: todayCount, tone: 'success' } },
        { to: '/invoices', label: 'Billing', icon: Receipt, badge: { value: openCount, tone: 'danger' } },
      ],
    },
    { label: 'Insights', items: [{ to: '/reports', label: 'Reports', icon: ChartColumn }] },
  ];

  return (
    <div className={clsx('app-shell', collapsed && 'app-shell--collapsed')}>
      <aside className={clsx('sidebar', mobileOpen && 'sidebar--open')} aria-label="Main navigation">
        <div className="sidebar__brand">
          <span className="sidebar__logo" aria-hidden="true"><Stethoscope size={20} /></span>
          <span className="sidebar__brand-text">MedCare</span>
        </div>
        {sections.map((section) => (
          <div key={section.label}>
            <p className="sidebar__section-label">{section.label}</p>
            <nav className="sidebar__nav" aria-label={section.label}>
              {section.items.map(({ to, label, icon: Icon, end, badge }) => (
                <NavLink
                  key={to}
                  to={to}
                  end={end}
                  title={label}
                  onClick={() => setMobileOpen(false)}
                  className={({ isActive }) => clsx('sidebar__link', isActive && 'sidebar__link--active')}
                >
                  <Icon size={19} strokeWidth={1.8} aria-hidden="true" />
                  <span className="sidebar__label">{label}</span>
                  {badge && badge.value > 0 && (
                    <span className={`sidebar__badge sidebar__badge--${badge.tone}`}>{badge.value}</span>
                  )}
                </NavLink>
              ))}
            </nav>
          </div>
        ))}
        <div className="sidebar__footer">
          <div className="sidebar__help">
            <strong>Clinic time {clock}</strong>
            Asia/Singapore · lists refresh every minute
          </div>
        </div>
      </aside>
      <div className={clsx('sidebar-backdrop', mobileOpen && 'sidebar-backdrop--visible')} onClick={() => setMobileOpen(false)} aria-hidden="true" />

      <div className="main">
        <header className="topbar">
          <button type="button" className="topbar__icon-btn" onClick={toggleMenu} aria-label="Toggle menu">
            <Menu size={22} />
          </button>
          <form className="topbar__search" role="search" onSubmit={onSearch}>
            <div className="topbar__search-field">
              <Search size={18} aria-hidden="true" />
              <label htmlFor="topbar-search" className="visually-hidden">Search patients</label>
              <input
                id="topbar-search"
                className="topbar__search-input"
                placeholder="Search patients…"
                maxLength={100}
                value={search}
                onChange={(e) => setSearch(e.target.value)}
              />
            </div>
            <button type="submit" className="topbar__search-btn">Search</button>
          </form>
          <div className="topbar__actions">
            <button type="button" className="topbar__icon-btn" onClick={toggleTheme} aria-label={theme === 'dark' ? 'Switch to light mode' : 'Switch to dark mode'}>
              {theme === 'dark' ? <Sun size={20} /> : <Moon size={20} />}
            </button>
            <button type="button" className="topbar__icon-btn topbar__fullscreen" onClick={toggleFullscreen} aria-label={fullscreen ? 'Exit full screen' : 'Full screen'}>
              {fullscreen ? <Shrink size={20} /> : <Expand size={20} />}
            </button>
            <UserMenu />
          </div>
        </header>
        <main className="page">
          <Outlet />
        </main>
      </div>
    </div>
  );
}
```

### 6.8 Forms

#### Step 31 — `src/components/forms/applyApiError.ts`

Shows server validation errors (`error.details.field`) under the right input.

```ts
import type { FieldValues, Path, UseFormSetError } from 'react-hook-form';
import { ApiError, errorMessage } from '../../api/client';

/**
 * Puts a server validation error under the matching input (error.details.field).
 * Returns a general message to show above the form, or null when it was attached to a field.
 */
export function applyApiError<T extends FieldValues>(
  error: unknown,
  setError: UseFormSetError<T>,
  fields: readonly Path<T>[],
): string | null {
  if (error instanceof ApiError && error.field !== undefined && (fields as readonly string[]).includes(error.field)) {
    setError(error.field as Path<T>, { type: 'server', message: error.message });
    return null;
  }
  return errorMessage(error);
}
```

#### Step 32 — `src/components/forms/PatientForm.tsx`

Create patient. Client rules match the API. `national_id` is write-only and the form is cleared after saving.

```tsx
import { useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { z } from 'zod';
import type { PatientDetail } from '../../api/schemas';
import { useCreatePatient } from '../../hooks/queries';
import { Field } from '../Field';
import { FormAlert } from '../States';
import { applyApiError } from './applyApiError';

// Same rules as the API (POST /api/patients), so most errors are caught before sending.
const optional = (max: number) => z.string().trim().max(max, `Maximum ${max} characters`);
const schema = z.object({
  mrn: z.string().trim().min(1, 'MRN is required').max(32, 'Maximum 32 characters'),
  first_name: z.string().trim().min(1, 'First name is required').max(80, 'Maximum 80 characters'),
  last_name: z.string().trim().min(1, 'Last name is required').max(80, 'Maximum 80 characters'),
  dob: z.string().refine((v) => v === '' || /^\d{4}-\d{2}-\d{2}$/.test(v), 'Use the format YYYY-MM-DD'),
  gender: z.enum(['', 'M', 'F', 'O']),
  phone: optional(32).refine((v) => v === '' || /^\+?[0-9-]{7,18}$/.test(v), 'Use 7–18 digits; only + and - allowed'),
  email: optional(150).refine((v) => v === '' || /^[a-z0-9._-]+@[a-z0-9.-]+\.[a-z]{2,6}$/i.test(v), 'Enter a valid email'),
  address: optional(1000),
  insurance_provider: optional(100),
  insurance_policy_no: optional(64),
  national_id: optional(32),
});
type FormValues = z.infer<typeof schema>;

const FIELDS = Object.keys(schema.shape) as (keyof FormValues)[];
const EMPTY: FormValues = {
  mrn: '', first_name: '', last_name: '', dob: '', gender: '', phone: '', email: '',
  address: '', insurance_provider: '', insurance_policy_no: '', national_id: '',
};

export function PatientForm({ onCreated, onCancel }: { onCreated: (patient: PatientDetail) => void; onCancel: () => void }) {
  const createPatient = useCreatePatient();
  const [formError, setFormError] = useState<string | null>(null);
  const { register, handleSubmit, setError, reset, formState: { errors, isSubmitting } } = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: EMPTY,
  });

  const onSubmit = handleSubmit(async (values) => {
    setFormError(null);
    try {
      const { data } = await createPatient.mutateAsync(values);
      reset(EMPTY); // do not keep the national ID in memory
      onCreated(data);
    } catch (error) {
      setFormError(applyApiError(error, setError, FIELDS));
    }
  });

  return (
    <form onSubmit={onSubmit} noValidate>
      <div className="stack">
        <FormAlert message={formError} />
        <div className="form-grid form-grid--2">
          <Field label="MRN" htmlFor="mrn" required error={errors.mrn?.message}>
            <input id="mrn" className="input" aria-invalid={!!errors.mrn} {...register('mrn')} />
          </Field>
          <Field label="Date of birth" htmlFor="dob" error={errors.dob?.message}>
            <input id="dob" type="date" className="input" aria-invalid={!!errors.dob} {...register('dob')} />
          </Field>
          <Field label="First name" htmlFor="first_name" required error={errors.first_name?.message}>
            <input id="first_name" className="input" autoComplete="off" aria-invalid={!!errors.first_name} {...register('first_name')} />
          </Field>
          <Field label="Last name" htmlFor="last_name" required error={errors.last_name?.message}>
            <input id="last_name" className="input" autoComplete="off" aria-invalid={!!errors.last_name} {...register('last_name')} />
          </Field>
          <Field label="Gender" htmlFor="gender" error={errors.gender?.message}>
            <select id="gender" className="select" {...register('gender')}>
              <option value="">Not specified</option>
              <option value="M">Male</option>
              <option value="F">Female</option>
              <option value="O">Other</option>
            </select>
          </Field>
          <Field label="Phone" htmlFor="phone" hint="e.g. +65-0000-0000" error={errors.phone?.message}>
            <input id="phone" type="tel" className="input" autoComplete="off" aria-invalid={!!errors.phone} {...register('phone')} />
          </Field>
          <Field label="Email" htmlFor="email" className="form-grid__full" error={errors.email?.message}>
            <input id="email" type="email" className="input" autoComplete="off" aria-invalid={!!errors.email} {...register('email')} />
          </Field>
          <Field label="Address" htmlFor="address" className="form-grid__full" error={errors.address?.message}>
            <textarea id="address" className="textarea" aria-invalid={!!errors.address} {...register('address')} />
          </Field>
          <Field label="Insurance provider" htmlFor="insurance_provider" error={errors.insurance_provider?.message}>
            <input id="insurance_provider" className="input" {...register('insurance_provider')} />
          </Field>
          <Field label="Policy number" htmlFor="insurance_policy_no" hint="Saved but not shown again" error={errors.insurance_policy_no?.message}>
            <input id="insurance_policy_no" className="input" autoComplete="off" {...register('insurance_policy_no')} />
          </Field>
          <Field label="National ID" htmlFor="national_id" className="form-grid__full" hint="Write-only: saved securely, never displayed again" error={errors.national_id?.message}>
            <input id="national_id" className="input" autoComplete="off" spellCheck={false} {...register('national_id')} />
          </Field>
        </div>
      </div>
      <div className="form-actions">
        <button type="button" className="btn btn--secondary" onClick={onCancel}>Cancel</button>
        <button type="submit" className="btn btn--primary" disabled={isSubmitting}>
          {isSubmitting ? 'Saving…' : 'Create patient'}
        </button>
      </div>
    </form>
  );
}
```

#### Step 33 — `src/components/forms/AppointmentForm.tsx`

Create appointment. The API has no doctors list, so doctors are collected from existing appointments, with a number-input fallback.

```tsx
import { useMemo, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { z } from 'zod';
import { VISIT_TYPES, type Appointment } from '../../api/schemas';
import { useAuth } from '../../auth/AuthContext';
import { useAppointments, useCreateAppointment, usePatients } from '../../hooks/queries';
import { labelize } from '../../lib/format';
import { Field } from '../Field';
import { FormAlert } from '../States';
import { applyApiError } from './applyApiError';

const schema = z.object({
  patient_id: z.string().regex(/^[1-9]\d*$/, 'Choose a patient'),
  doctor_id: z.string().regex(/^[1-9]\d*$/, 'Choose a doctor'),
  appointment_date: z.string().regex(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/, 'Choose a date and time'),
  visit_type: z.enum(VISIT_TYPES),
  chief_complaint: z.string().trim().max(255, 'Maximum 255 characters'),
  consultation_fee: z
    .string()
    .refine((v) => v === '' || (/^\d+(\.\d{1,2})?$/.test(v) && Number(v) <= 99_999_999.99), 'Enter an amount like 80 or 80.50'),
});
type FormValues = z.infer<typeof schema>;
const FIELDS = Object.keys(schema.shape) as (keyof FormValues)[];

/**
 * The API has no "list doctors" route, so doctor options are collected from existing
 * appointments, plus the logged-in user when they are a doctor.
 */
function useDoctorOptions(): { id: number; name: string }[] {
  const { user } = useAuth();
  const appointments = useAppointments();
  return useMemo(() => {
    const map = new Map<number, string>();
    if (user?.role === 'doctor') map.set(user.id, user.full_name);
    for (const a of appointments.data?.data ?? []) map.set(a.doctor.id, a.doctor.full_name);
    return [...map].map(([id, name]) => ({ id, name })).sort((a, b) => a.name.localeCompare(b.name));
  }, [user, appointments.data]);
}

export function AppointmentForm({ onCreated, onCancel }: { onCreated: (appointment: Appointment) => void; onCancel: () => void }) {
  const patients = usePatients({});
  const doctors = useDoctorOptions();
  const createAppointment = useCreateAppointment();
  const [formError, setFormError] = useState<string | null>(null);
  const { register, handleSubmit, setError, formState: { errors, isSubmitting } } = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: { patient_id: '', doctor_id: '', appointment_date: '', visit_type: 'consultation', chief_complaint: '', consultation_fee: '' },
  });

  const onSubmit = handleSubmit(async (values) => {
    setFormError(null);
    try {
      const { data } = await createAppointment.mutateAsync({
        patient_id: Number(values.patient_id),
        doctor_id: Number(values.doctor_id),
        appointment_date: values.appointment_date, // clinic local time, sent as typed
        visit_type: values.visit_type,
        chief_complaint: values.chief_complaint,
        consultation_fee: values.consultation_fee === '' ? 0 : Number(values.consultation_fee),
      });
      onCreated(data);
    } catch (error) {
      setFormError(applyApiError(error, setError, FIELDS));
    }
  });

  return (
    <form onSubmit={onSubmit} noValidate>
      <div className="stack">
        <FormAlert message={formError} />
        <div className="form-grid form-grid--2">
          <Field label="Patient" htmlFor="patient_id" required error={errors.patient_id?.message}>
            <select id="patient_id" className="select" aria-invalid={!!errors.patient_id} {...register('patient_id')}>
              <option value="">{patients.isLoading ? 'Loading…' : 'Select a patient'}</option>
              {patients.data?.data.map((p) => (
                <option key={p.id} value={p.id}>{p.full_name} ({p.mrn})</option>
              ))}
            </select>
          </Field>
          <Field
            label="Doctor"
            htmlFor="doctor_id"
            required
            error={errors.doctor_id?.message}
            hint={doctors.length === 0 ? 'No doctors known yet - enter the doctor’s user id' : undefined}
          >
            {doctors.length > 0 ? (
              <select id="doctor_id" className="select" aria-invalid={!!errors.doctor_id} {...register('doctor_id')}>
                <option value="">Select a doctor</option>
                {doctors.map((d) => (
                  <option key={d.id} value={d.id}>{d.name}</option>
                ))}
              </select>
            ) : (
              <input id="doctor_id" type="number" min={1} className="input" aria-invalid={!!errors.doctor_id} {...register('doctor_id')} />
            )}
          </Field>
          <Field label="Date & time (clinic time)" htmlFor="appointment_date" required error={errors.appointment_date?.message}>
            <input id="appointment_date" type="datetime-local" className="input" aria-invalid={!!errors.appointment_date} {...register('appointment_date')} />
          </Field>
          <Field label="Visit type" htmlFor="visit_type" required error={errors.visit_type?.message}>
            <select id="visit_type" className="select" {...register('visit_type')}>
              {VISIT_TYPES.map((v) => (
                <option key={v} value={v}>{labelize(v)}</option>
              ))}
            </select>
          </Field>
          <Field label="Chief complaint" htmlFor="chief_complaint" className="form-grid__full" error={errors.chief_complaint?.message}>
            <input id="chief_complaint" className="input" aria-invalid={!!errors.chief_complaint} {...register('chief_complaint')} />
          </Field>
          <Field label="Consultation fee" htmlFor="consultation_fee" hint="Leave empty for 0" error={errors.consultation_fee?.message}>
            <input id="consultation_fee" inputMode="decimal" className="input" aria-invalid={!!errors.consultation_fee} {...register('consultation_fee')} />
          </Field>
        </div>
      </div>
      <div className="form-actions">
        <button type="button" className="btn btn--secondary" onClick={onCancel}>Cancel</button>
        <button type="submit" className="btn btn--primary" disabled={isSubmitting}>
          {isSubmitting ? 'Scheduling…' : 'Schedule appointment'}
        </button>
      </div>
    </form>
  );
}
```

#### Step 34 — `src/components/forms/PaymentForm.tsx`

Record payment. **No card fields, ever.** Amount cannot exceed the balance.

```tsx
import { useMemo, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { z } from 'zod';
import type { Invoice, PaymentResult } from '../../api/schemas';
import { useRecordPayment } from '../../hooks/queries';
import { formatMoney } from '../../lib/format';
import { Field } from '../Field';
import { FormAlert } from '../States';
import { applyApiError } from './applyApiError';

/** Payment method codes. NEVER add card number / CVV inputs: the API rejects card data (PCI DSS). */
const PAYMENT_METHODS = [
  { value: 'cash', label: 'Cash' },
  { value: 'card', label: 'Card (terminal)' },
  { value: 'bank_transfer', label: 'Bank transfer' },
  { value: 'e_wallet', label: 'E-wallet' },
] as const;

type FormValues = { amount: string; payment_method: string };

export function PaymentForm({ invoice, onDone, onCancel }: { invoice: Invoice; onDone: (result: PaymentResult) => void; onCancel: () => void }) {
  const recordPayment = useRecordPayment();
  const [formError, setFormError] = useState<string | null>(null);

  const schema = useMemo(
    () =>
      z.object({
        amount: z
          .string()
          .trim()
          .regex(/^\d+(\.\d{1,2})?$/, 'Enter an amount like 50 or 50.25')
          .refine((v) => Number(v) >= 0.01, 'Amount must be at least 0.01')
          .refine((v) => Number(v) <= invoice.balance, `Amount cannot exceed the balance of ${formatMoney(invoice.balance)}`),
        payment_method: z.string().regex(/^[a-z][a-z_]{1,31}$/, 'Choose a payment method'),
      }),
    [invoice.balance],
  );

  const { register, handleSubmit, setError, formState: { errors, isSubmitting } } = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: { amount: invoice.balance > 0 ? invoice.balance.toFixed(2) : '', payment_method: 'cash' },
  });

  const onSubmit = handleSubmit(async (values) => {
    setFormError(null);
    try {
      const { data } = await recordPayment.mutateAsync({
        invoiceId: invoice.id,
        input: { amount: Number(values.amount), payment_method: values.payment_method },
      });
      onDone(data);
    } catch (error) {
      // Never auto-retry a payment: the invoice list is refreshed so the user can check the balance.
      setFormError(applyApiError(error, setError, ['amount', 'payment_method']));
    }
  });

  return (
    <form onSubmit={onSubmit} noValidate>
      <div className="stack">
        <p className="muted">
          Invoice <strong>{invoice.invoice_no}</strong> · {invoice.patient.full_name} · Balance{' '}
          <strong>{formatMoney(invoice.balance)}</strong>
        </p>
        <FormAlert message={formError} />
        <Field label="Amount" htmlFor="amount" required error={errors.amount?.message}>
          <input id="amount" inputMode="decimal" className="input" aria-invalid={!!errors.amount} {...register('amount')} />
        </Field>
        <Field label="Payment method" htmlFor="payment_method" required error={errors.payment_method?.message}>
          <select id="payment_method" className="select" {...register('payment_method')}>
            {PAYMENT_METHODS.map((m) => (
              <option key={m.value} value={m.value}>{m.label}</option>
            ))}
          </select>
        </Field>
      </div>
      <div className="form-actions">
        <button type="button" className="btn btn--secondary" onClick={onCancel}>Cancel</button>
        <button type="submit" className="btn btn--primary" disabled={isSubmitting}>
          {isSubmitting ? 'Recording…' : 'Record payment'}
        </button>
      </div>
    </form>
  );
}
```

#### Step 35 — `src/components/InvoiceCalculator.tsx`

Live total from the preview endpoint (nothing is saved). A negative total is shown in red.

```tsx
import { useState } from 'react';
import { useInvoicePreview } from '../hooks/queries';
import { useDebouncedValue } from '../hooks/useDebouncedValue';
import { formatMoney } from '../lib/format';
import { Field } from './Field';
import { ErrorState } from './States';

const toNumber = (value: string): number | null => (/^\d+(\.\d{1,2})?$/.test(value.trim()) ? Number(value) : null);

/** Live total from POST /api/invoices/preview-total. Nothing is saved. */
export function InvoiceCalculator() {
  const [subtotal, setSubtotal] = useState('');
  const [discount, setDiscount] = useState('');
  const [insurance, setInsurance] = useState('');

  const input = useDebouncedValue({
    subtotal: toNumber(subtotal) ?? 0,
    discount_percent: Math.min(toNumber(discount) ?? 0, 100),
    insurance_coverage: toNumber(insurance) ?? 0,
  });
  const preview = useInvoicePreview(input, toNumber(subtotal) !== null);
  const result = preview.data?.data;

  return (
    <div className="stack">
      <div className="form-grid form-grid--2">
        <Field label="Subtotal" htmlFor="calc-subtotal" required>
          <input id="calc-subtotal" inputMode="decimal" className="input" value={subtotal} onChange={(e) => setSubtotal(e.target.value)} />
        </Field>
        <Field label="Discount %" htmlFor="calc-discount" hint="0 – 100">
          <input id="calc-discount" inputMode="decimal" className="input" value={discount} onChange={(e) => setDiscount(e.target.value)} />
        </Field>
        <Field label="Insurance coverage" htmlFor="calc-insurance" className="form-grid__full">
          <input id="calc-insurance" inputMode="decimal" className="input" value={insurance} onChange={(e) => setInsurance(e.target.value)} />
        </Field>
      </div>
      {preview.isError && <ErrorState error={preview.error} />}
      {result && (
        <dl className="detail-grid">
          <div><dt>Discount</dt><dd>{formatMoney(result.discount_amount)}</dd></div>
          <div><dt>Tax ({Math.round(result.tax_rate * 100)}%)</dt><dd>{formatMoney(result.tax_amount)}</dd></div>
          <div><dt>Insurance</dt><dd>−{formatMoney(result.insurance_coverage)}</dd></div>
          <div>
            <dt>Total due</dt>
            <dd className={result.total_due < 0 ? 'text-danger table__strong' : 'table__strong'}>{formatMoney(result.total_due)}</dd>
          </div>
        </dl>
      )}
    </div>
  );
}
```

### 6.9 Pages

#### Step 36 — `src/pages/LoginPage.tsx`

Login card with a dark header band. Shows "session expired" notices and returns the user to the page they wanted.

```tsx
import { useState } from 'react';
import { Navigate, useLocation, useNavigate } from 'react-router';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { z } from 'zod';
import { CircleAlert, Stethoscope } from 'lucide-react';
import { ApiError, errorMessage } from '../api/client';
import { useAuth } from '../auth/AuthContext';
import { Field } from '../components/Field';
import { FormAlert } from '../components/States';

const schema = z.object({
  username: z.string().trim().min(1, 'Username is required').max(64, 'Maximum 64 characters'),
  password: z.string().min(1, 'Password is required').max(1024, 'Password is too long'), // not trimmed
});
type FormValues = z.infer<typeof schema>;

export function LoginPage() {
  const { user, notice, login } = useAuth();
  const navigate = useNavigate();
  const location = useLocation();
  const from = (location.state as { from?: string } | null)?.from ?? '/';
  const [formError, setFormError] = useState<string | null>(null);
  const { register, handleSubmit, resetField, formState: { errors, isSubmitting } } = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: { username: '', password: '' },
  });

  if (user !== null) {
    return <Navigate to={from} replace />;
  }

  const onSubmit = handleSubmit(async ({ username, password }) => {
    setFormError(null);
    try {
      await login(username, password);
      navigate(from, { replace: true });
    } catch (error) {
      resetField('password');
      setFormError(
        error instanceof ApiError && error.code === 'invalid_credentials' ? 'Invalid username or password.' : errorMessage(error),
      );
    }
  });

  return (
    <div className="login-page">
      <div className="login-card">
        <div className="login-card__header">
          <span className="sidebar__logo" aria-hidden="true"><Stethoscope size={20} /></span>
          MedCare
        </div>
        <div className="login-card__body">
          <h1 className="login-card__title">Sign in</h1>
          <p className="login-card__subtitle">Enter your clinic username and password to access the dashboard.</p>
          <form onSubmit={onSubmit} noValidate>
            {notice && (
              <div className="alert alert--info" role="status">
                <CircleAlert size={16} aria-hidden="true" />
                <span>{notice}</span>
              </div>
            )}
            <FormAlert message={formError} />
            <Field label="Username" htmlFor="username" error={errors.username?.message}>
              <input id="username" className="input" placeholder="Enter your username" autoComplete="username" autoFocus aria-invalid={!!errors.username} {...register('username')} />
            </Field>
            <Field label="Password" htmlFor="password" error={errors.password?.message}>
              <input id="password" type="password" className="input" placeholder="Enter your password" autoComplete="current-password" aria-invalid={!!errors.password} {...register('password')} />
            </Field>
            <button type="submit" className="btn btn--primary btn--block" disabled={isSubmitting}>
              {isSubmitting ? 'Signing in…' : 'Sign in'}
            </button>
          </form>
        </div>
        <p className="login-card__footer">Protected clinic system · sessions expire automatically</p>
      </div>
    </div>
  );
}
```

#### Step 37 — `src/pages/DashboardPage.tsx`

The analytics dashboard: KPI column, open-invoice alert, billing area chart with range tabs, revenue-by-doctor bars, largest open invoices, upcoming appointments. Every number is computed from API data.

```tsx
import { useMemo, useState } from 'react';
import { Link } from 'react-router';
import { useIsFetching, useQueryClient } from '@tanstack/react-query';
import { CalendarCheck, CalendarDays, CircleDollarSign, RefreshCw, TriangleAlert, Users, X } from 'lucide-react';
import type { Trend } from '../components/KpiCard';
import { Person } from '../components/Avatar';
import { HorizontalBarChart } from '../components/HorizontalBarChart';
import { KpiCard } from '../components/KpiCard';
import { EmptyState, ErrorState, LoadingState } from '../components/States';
import { StatusBadge } from '../components/StatusBadge';
import { TrendAreaChart } from '../components/TrendAreaChart';
import { useAppointments, useInvoices, usePatients, useRevenue } from '../hooks/queries';
import {
  clinicDaysAgo,
  clinicMonthStart,
  clinicNow,
  clinicPreviousMonth,
  clinicToday,
  formatClinicDateTime,
  formatDate,
  formatMoney,
  formatMoneyCompact,
  formatNumber,
  formatShortDate,
  labelize,
  percentChange,
} from '../lib/format';

const RANGES = [
  { key: '7d', label: '7d', days: 7 },
  { key: '15d', label: '15d', days: 15 },
  { key: '1m', label: '1m', days: 30 },
  { key: '3m', label: '3m', days: 90 },
] as const;
type RangeKey = (typeof RANGES)[number]['key'];

export function DashboardPage() {
  const queryClient = useQueryClient();
  const isFetching = useIsFetching() > 0;
  const today = clinicToday();
  const monthRange = useMemo(() => ({ from: clinicMonthStart(), to: today }), [today]);
  const previousMonth = useMemo(() => clinicPreviousMonth(), [today]);
  const [rangeKey, setRangeKey] = useState<RangeKey>('15d');
  const [alertDismissed, setAlertDismissed] = useState(false);

  const patients = usePatients({});
  const appointments = useAppointments();
  const invoices = useInvoices();
  const revenue = useRevenue(monthRange);
  const revenuePrevious = useRevenue(previousMonth);

  /* Appointments: today vs yesterday, and the next scheduled ones ------------------------------ */
  const appointmentStats = useMemo(() => {
    const all = appointments.data?.data ?? [];
    const yesterday = clinicDaysAgo(1);
    const now = clinicNow();
    const todayCount = all.filter((a) => a.appointment_date.startsWith(today)).length;
    const yesterdayCount = all.filter((a) => a.appointment_date.startsWith(yesterday)).length;
    const upcoming = all
      .filter((a) => a.status === 'scheduled' && a.appointment_date >= now)
      .sort((a, b) => a.appointment_date.localeCompare(b.appointment_date))
      .slice(0, 8);
    const diff = todayCount - yesterdayCount;
    const trend: Trend = {
      direction: diff > 0 ? 'up' : diff < 0 ? 'down' : 'neutral',
      value: String(Math.abs(diff)),
      label: 'Since yesterday',
    };
    return { todayCount, upcoming, trend };
  }, [appointments.data, today]);

  /* Invoices: open balance and the billed-per-day series --------------------------------------- */
  const days = RANGES.find((r) => r.key === rangeKey)?.days ?? 15;
  const invoiceStats = useMemo(() => {
    const all = invoices.data?.data ?? [];
    const open = all.filter((i) => i.status === 'unpaid' || i.status === 'partial');
    const outstanding = open.reduce((sum, i) => sum + i.balance, 0);
    const topOpen = [...open].sort((a, b) => b.balance - a.balance).slice(0, 6);

    const byDay = new Map<string, number>();
    for (let n = days - 1; n >= 0; n -= 1) byDay.set(clinicDaysAgo(n), 0);
    for (const invoice of all) {
      if (invoice.status !== 'void' && byDay.has(invoice.issued_date)) {
        byDay.set(invoice.issued_date, (byDay.get(invoice.issued_date) ?? 0) + invoice.total_due);
      }
    }
    const series = [...byDay].map(([date, value]) => ({ label: formatShortDate(date), value: Math.round(value * 100) / 100 }));
    const billedInRange = series.reduce((sum, p) => sum + p.value, 0);
    return { open, outstanding, topOpen, series, billedInRange };
  }, [invoices.data, days]);

  /* Revenue: this month vs last month ---------------------------------------------------------- */
  const collected = revenue.data?.data.total_collected ?? 0;
  const billed = revenue.data?.data.total_billed ?? 0;
  const change = percentChange(collected, revenuePrevious.data?.data.total_collected ?? 0);
  const collectedTrend: Trend | undefined =
    change === null ? undefined : { direction: change >= 0 ? 'up' : 'down', value: `${Math.abs(change).toFixed(2)}%`, label: 'Since last month' };
  const doctorBars = (revenue.data?.data.doctors ?? []).map((d) => ({ label: d.doctor, value: d.billed }));

  const refreshAll = () => void queryClient.invalidateQueries();

  return (
    <>
      <div className="page__header">
        <div>
          <h2 className="page__title">Clinic overview</h2>
          <p className="page__subtitle">All figures are live from the clinic system.</p>
        </div>
        <div className="page__actions">
          <div className="date-chip">
            <span className="date-chip__value">{formatDate(today)}</span>
            <span className="date-chip__icon" aria-hidden="true"><CalendarDays size={16} /></span>
          </div>
          <button type="button" className="btn btn--primary btn--icon" onClick={refreshAll} aria-label="Refresh data" disabled={isFetching}>
            <RefreshCw size={16} className={isFetching ? 'spin' : undefined} />
          </button>
        </div>
      </div>

      <div className="analytics-grid">
        <div className="kpi-stack">
          <KpiCard
            label="Total patients"
            value={formatNumber(patients.data?.meta.count ?? 0)}
            hint={patients.data ? `${patients.data.meta.active} active · ${patients.data.meta.pending} pending` : undefined}
            icon={Users}
            loading={patients.isLoading}
          />
          <KpiCard
            label="Appointments today"
            value={formatNumber(appointmentStats.todayCount)}
            trend={appointmentStats.trend}
            icon={CalendarCheck}
            loading={appointments.isLoading}
          />
          <KpiCard
            label="Collected this month"
            value={formatMoney(collected)}
            trend={collectedTrend}
            hint={`of ${formatMoney(billed)} billed`}
            progress={billed > 0 ? (collected / billed) * 100 : 0}
            icon={CircleDollarSign}
            loading={revenue.isLoading}
          />
        </div>

        <section className="panel">
          <div className="panel__body">
            {!alertDismissed && invoiceStats.open.length > 0 && (
              <div className="alert alert--warning" role="status" style={{ marginBottom: 24 }}>
                <TriangleAlert size={16} aria-hidden="true" />
                <span className="alert__text">
                  {invoiceStats.open.length} invoice{invoiceStats.open.length === 1 ? ' is' : 's are'} still open with{' '}
                  <strong>{formatMoney(invoiceStats.outstanding)}</strong> outstanding. <Link to="/invoices">Review billing →</Link>
                </span>
                <button type="button" className="alert__close" onClick={() => setAlertDismissed(true)} aria-label="Dismiss">
                  <X size={18} />
                </button>
              </div>
            )}
            <div className="panel__header" style={{ padding: 0, marginBottom: 16 }}>
              <h3 className="panel__title">Billing overview</h3>
              <div className="segmented" role="tablist" aria-label="Date range">
                {RANGES.map((r) => (
                  <button
                    key={r.key}
                    type="button"
                    role="tab"
                    aria-selected={rangeKey === r.key}
                    className={rangeKey === r.key ? 'segmented__btn segmented__btn--active' : 'segmented__btn'}
                    onClick={() => setRangeKey(r.key)}
                  >
                    {r.label}
                  </button>
                ))}
              </div>
            </div>
            {invoices.isLoading && <LoadingState />}
            {invoices.isError && <ErrorState error={invoices.error} onRetry={() => void invoices.refetch()} />}
            {invoices.data && (
              <>
                <div className="chart-summary">
                  <div>
                    <p className="chart-summary__label">Billed ({days} days)</p>
                    <p className="chart-summary__value">{formatMoney(invoiceStats.billedInRange)}</p>
                  </div>
                  <div>
                    <p className="chart-summary__label">Outstanding</p>
                    <p className="chart-summary__value text-danger">{formatMoney(invoiceStats.outstanding)}</p>
                  </div>
                </div>
                <TrendAreaChart data={invoiceStats.series} valueName="Billed" formatValue={formatMoney} formatAxis={formatMoneyCompact} />
              </>
            )}
          </div>
        </section>
      </div>

      <div className="dashboard-grid">
        <section className="panel panel--span-2">
          <header className="panel__header">
            <div>
              <h3 className="panel__title">Revenue by doctor</h3>
              <p className="panel__subtitle">Billed this month · {formatDate(monthRange.from)} – {formatDate(monthRange.to)}</p>
            </div>
            <Link to="/reports" className="btn btn--ghost btn--sm">Full report</Link>
          </header>
          <div className="panel__body">
            {revenue.isLoading && <LoadingState />}
            {revenue.isError && <ErrorState error={revenue.error} onRetry={() => void revenue.refetch()} />}
            {revenue.data && (doctorBars.length === 0
              ? <EmptyState message="No invoices this month yet." />
              : <HorizontalBarChart data={doctorBars} valueName="Billed" formatValue={formatMoney} formatAxis={formatMoneyCompact} />)}
          </div>
        </section>

        <section className="panel">
          <header className="panel__header">
            <h3 className="panel__title">Largest open invoices</h3>
            <Link to="/invoices" className="btn btn--ghost btn--sm">View all</Link>
          </header>
          <div className="panel__body panel__body--flush">
            {invoices.isLoading && <LoadingState />}
            {invoices.isError && <ErrorState error={invoices.error} onRetry={() => void invoices.refetch()} />}
            {invoices.data && (invoiceStats.topOpen.length === 0 ? <EmptyState message="No open invoices." /> : (
              <ul className="list">
                {invoiceStats.topOpen.map((invoice) => (
                  <li key={invoice.id} className="list__item">
                    <Person name={invoice.patient.full_name} detail={invoice.invoice_no} />
                    <div className="text-right">
                      <p className="list__primary">{formatMoney(invoice.balance)}</p>
                      <StatusBadge status={invoice.status} />
                    </div>
                  </li>
                ))}
              </ul>
            ))}
          </div>
        </section>
      </div>

      <section className="panel">
        <header className="panel__header">
          <h3 className="panel__title">Upcoming appointments</h3>
          <Link to="/appointments" className="btn btn--ghost btn--sm">View all</Link>
        </header>
        <div className="panel__body panel__body--flush">
          {appointments.isLoading && <LoadingState />}
          {appointments.isError && <ErrorState error={appointments.error} onRetry={() => void appointments.refetch()} />}
          {appointments.data && (appointmentStats.upcoming.length === 0 ? <EmptyState message="No upcoming appointments." /> : (
            <div className="table-wrap">
              <table className="table">
                <thead>
                  <tr><th>Patient</th><th>Date &amp; time</th><th>Doctor</th><th>Visit</th><th className="table__num">Fee</th><th>Status</th></tr>
                </thead>
                <tbody>
                  {appointmentStats.upcoming.map((a) => (
                    <tr key={a.id}>
                      <td><Person name={a.patient.full_name} detail={a.patient.mrn} /></td>
                      <td className="nowrap">{formatClinicDateTime(a.appointment_date)}</td>
                      <td>{a.doctor.full_name}</td>
                      <td className="nowrap" style={{ textTransform: 'capitalize' }}>{labelize(a.visit_type)}</td>
                      <td className="table__num">{formatMoney(a.consultation_fee)}</td>
                      <td><StatusBadge status={a.status} /></td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          ))}
        </div>
      </section>
    </>
  );
}
```

#### Step 38 — `src/pages/PatientsPage.tsx`

Patient search (the text lives in the URL `?q=`, so the top-bar search links here), status filter and "New patient" dialog.

```tsx
import { useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router';
import { Plus, Search } from 'lucide-react';
import { PATIENT_STATUSES, type PatientStatus } from '../api/schemas';
import { PatientForm } from '../components/forms/PatientForm';
import { Person } from '../components/Avatar';
import { Modal } from '../components/Modal';
import { EmptyState, ErrorState, LoadingState } from '../components/States';
import { StatusBadge } from '../components/StatusBadge';
import { usePatients } from '../hooks/queries';
import { useDebouncedValue } from '../hooks/useDebouncedValue';
import { formatDate, labelize } from '../lib/format';

export function PatientsPage() {
  const navigate = useNavigate();
  // The search text lives in the URL (?q=...) so the top-bar search box can link here.
  const [params, setParams] = useSearchParams();
  const search = params.get('q') ?? '';
  const setSearch = (value: string) =>
    setParams((current) => {
      const next = new URLSearchParams(current);
      if (value === '') next.delete('q');
      else next.set('q', value);
      return next;
    }, { replace: true });
  const [status, setStatus] = useState<PatientStatus | ''>('');
  const [creating, setCreating] = useState(false);
  const q = useDebouncedValue(search.trim().slice(0, 100));
  const patients = usePatients({ q, status });

  return (
    <>
      <div className="page__header">
        <div>
          <h2 className="page__title">Patients</h2>
          <p className="page__subtitle">Search by first name, last name or exact MRN.</p>
        </div>
        <div className="page__actions">
          <button type="button" className="btn btn--primary" onClick={() => setCreating(true)}>
            <Plus size={16} aria-hidden="true" /> New patient
          </button>
        </div>
      </div>

      <div className="toolbar">
        <div className="toolbar__search">
          <Search size={16} aria-hidden="true" />
          <label htmlFor="patient-search" className="visually-hidden">Search patients</label>
          <input id="patient-search" className="input" placeholder="Search patients…" value={search} onChange={(e) => setSearch(e.target.value)} />
        </div>
        <label htmlFor="patient-status" className="visually-hidden">Status</label>
        <select id="patient-status" className="select" value={status} onChange={(e) => setStatus(e.target.value as PatientStatus | '')}>
          <option value="">All statuses</option>
          {PATIENT_STATUSES.map((s) => <option key={s} value={s}>{labelize(s)}</option>)}
        </select>
        {patients.data && <span className="muted">{patients.data.meta.count} found</span>}
      </div>

      <section className="panel">
        <div className="panel__body panel__body--flush">
          {patients.isLoading && <LoadingState />}
          {patients.isError && <ErrorState error={patients.error} onRetry={() => void patients.refetch()} />}
          {patients.data && (patients.data.data.length === 0 ? <EmptyState message="No patients match your search." /> : (
            <div className="table-wrap">
              <table className="table">
                <thead>
                  <tr><th>Name</th><th>MRN</th><th>Date of birth</th><th>Phone</th><th>Insurance</th><th>Status</th></tr>
                </thead>
                <tbody>
                  {patients.data.data.map((p) => (
                    <tr key={p.id} className="table__row--link" onClick={() => navigate(`/patients/${p.id}`)}>
                      <td><Person name={p.full_name} /></td>
                      <td className="table__mono">{p.mrn}</td>
                      <td className="nowrap">{formatDate(p.dob)}</td>
                      <td className="nowrap">{p.phone ?? '—'}</td>
                      <td>{p.insurance_provider ?? '—'}</td>
                      <td><StatusBadge status={p.status} /></td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          ))}
        </div>
      </section>

      {creating && (
        <Modal title="New patient" onClose={() => setCreating(false)}>
          <PatientForm
            onCancel={() => setCreating(false)}
            onCreated={(patient) => {
              setCreating(false);
              navigate(`/patients/${patient.id}`);
            }}
          />
        </Modal>
      )}
    </>
  );
}
```

#### Step 39 — `src/pages/PatientDetailPage.tsx`

One patient. A 404 from the API shows "Patient not found".

```tsx
import { Link, useParams } from 'react-router';
import { ApiError } from '../api/client';
import { EmptyState, ErrorState, LoadingState } from '../components/States';
import { StatusBadge } from '../components/StatusBadge';
import { usePatient } from '../hooks/queries';
import { formatClinicDateTime, formatDate } from '../lib/format';

const GENDER_LABELS: Record<string, string> = { M: 'Male', F: 'Female', O: 'Other' };

export function PatientDetailPage() {
  const id = Number(useParams().id);
  const patient = usePatient(id);

  if (!Number.isInteger(id) || id <= 0) return <EmptyState message="Patient not found." />;
  if (patient.isLoading) return <LoadingState />;
  if (patient.isError) {
    return patient.error instanceof ApiError && patient.error.status === 404
      ? <EmptyState message="Patient not found." />
      : <ErrorState error={patient.error} onRetry={() => void patient.refetch()} />;
  }
  const p = patient.data?.data;
  if (!p) return null;

  return (
    <>
      <div className="page__header">
        <div>
          <h2 className="page__title">{p.full_name}</h2>
          <p className="page__subtitle">MRN {p.mrn}</p>
        </div>
        <div className="page__actions">
          <Link to="/patients" className="btn btn--secondary">Back to patients</Link>
        </div>
      </div>
      <section className="panel">
        <header className="panel__header">
          <h3 className="panel__title">Patient details</h3>
          <StatusBadge status={p.status} />
        </header>
        <div className="panel__body">
          {/* national_id and the policy number are never returned by the API, so they are not shown. */}
          <dl className="detail-grid">
            <div><dt>Date of birth</dt><dd>{formatDate(p.dob)}</dd></div>
            <div><dt>Gender</dt><dd>{p.gender ? (GENDER_LABELS[p.gender] ?? p.gender) : '—'}</dd></div>
            <div><dt>Phone</dt><dd>{p.phone ?? '—'}</dd></div>
            <div><dt>Email</dt><dd>{p.email ?? '—'}</dd></div>
            <div><dt>Insurance</dt><dd>{p.insurance_provider ?? '—'}</dd></div>
            <div><dt>Address</dt><dd>{p.address ?? '—'}</dd></div>
            <div><dt>Created</dt><dd>{formatClinicDateTime(p.created_at)}</dd></div>
            <div><dt>Last updated</dt><dd>{formatClinicDateTime(p.updated_at)}</dd></div>
          </dl>
        </div>
      </section>
    </>
  );
}
```

#### Step 40 — `src/pages/AppointmentsPage.tsx`

Appointment list with status filter and "New appointment" dialog.

```tsx
import { useState } from 'react';
import { Plus } from 'lucide-react';
import { APPOINTMENT_STATUSES, type AppointmentStatus } from '../api/schemas';
import { AppointmentForm } from '../components/forms/AppointmentForm';
import { Modal } from '../components/Modal';
import { EmptyState, ErrorState, LoadingState } from '../components/States';
import { StatusBadge } from '../components/StatusBadge';
import { useAppointments } from '../hooks/queries';
import { formatClinicDateTime, formatMoney, labelize } from '../lib/format';

export function AppointmentsPage() {
  const [status, setStatus] = useState<AppointmentStatus | ''>('');
  const [creating, setCreating] = useState(false);
  const appointments = useAppointments({ status });

  return (
    <>
      <div className="page__header">
        <div>
          <h2 className="page__title">Appointments</h2>
          <p className="page__subtitle">Newest first. Times are clinic time.</p>
        </div>
        <div className="page__actions">
          <button type="button" className="btn btn--primary" onClick={() => setCreating(true)}>
            <Plus size={16} aria-hidden="true" /> New appointment
          </button>
        </div>
      </div>

      <div className="toolbar">
        <label htmlFor="appt-status" className="visually-hidden">Status</label>
        <select id="appt-status" className="select" value={status} onChange={(e) => setStatus(e.target.value as AppointmentStatus | '')}>
          <option value="">All statuses</option>
          {APPOINTMENT_STATUSES.map((s) => <option key={s} value={s}>{labelize(s)}</option>)}
        </select>
        {appointments.data && <span className="muted">{appointments.data.meta.count} appointments</span>}
      </div>

      <section className="panel">
        <div className="panel__body panel__body--flush">
          {appointments.isLoading && <LoadingState />}
          {appointments.isError && <ErrorState error={appointments.error} onRetry={() => void appointments.refetch()} />}
          {appointments.data && (appointments.data.data.length === 0 ? <EmptyState message="No appointments found." /> : (
            <div className="table-wrap">
              <table className="table">
                <thead>
                  <tr><th>Date &amp; time</th><th>Patient</th><th>Doctor</th><th>Visit</th><th>Complaint</th><th className="table__num">Fee</th><th>Status</th></tr>
                </thead>
                <tbody>
                  {appointments.data.data.map((a) => (
                    <tr key={a.id}>
                      <td className="nowrap">{formatClinicDateTime(a.appointment_date)}</td>
                      <td>
                        <span className="table__strong">{a.patient.full_name}</span>
                        <div className="table__muted table__mono">{a.patient.mrn}</div>
                      </td>
                      <td>{a.doctor.full_name}</td>
                      <td className="nowrap" style={{ textTransform: 'capitalize' }}>{labelize(a.visit_type)}</td>
                      <td className="table__muted">{a.chief_complaint ?? '—'}</td>
                      <td className="table__num">{formatMoney(a.consultation_fee)}</td>
                      <td><StatusBadge status={a.status} /></td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          ))}
        </div>
      </section>

      {creating && (
        <Modal title="New appointment" onClose={() => setCreating(false)}>
          <AppointmentForm onCancel={() => setCreating(false)} onCreated={() => setCreating(false)} />
        </Modal>
      )}
    </>
  );
}
```

#### Step 41 — `src/pages/InvoicesPage.tsx`

Invoice table, payment dialog and calculator dialog. "Record payment" is hidden for `void` invoices and zero balances.

```tsx
import { useState } from 'react';
import { Calculator, CircleCheck } from 'lucide-react';
import { INVOICE_STATUSES, type Invoice, type InvoiceStatus, type PaymentResult } from '../api/schemas';
import { Person } from '../components/Avatar';
import { PaymentForm } from '../components/forms/PaymentForm';
import { InvoiceCalculator } from '../components/InvoiceCalculator';
import { Modal } from '../components/Modal';
import { EmptyState, ErrorState, LoadingState } from '../components/States';
import { StatusBadge } from '../components/StatusBadge';
import { useInvoices } from '../hooks/queries';
import { formatDate, formatMoney, labelize } from '../lib/format';

export function InvoicesPage() {
  const [status, setStatus] = useState<InvoiceStatus | ''>('');
  const [paying, setPaying] = useState<Invoice | null>(null);
  const [receipt, setReceipt] = useState<PaymentResult | null>(null);
  const [calculatorOpen, setCalculatorOpen] = useState(false);
  const invoices = useInvoices({ status });

  return (
    <>
      <div className="page__header">
        <div>
          <h2 className="page__title">Billing</h2>
          <p className="page__subtitle">Highest amount first.</p>
        </div>
        <div className="page__actions">
          <button type="button" className="btn btn--primary" onClick={() => setCalculatorOpen(true)}>
            <Calculator size={16} aria-hidden="true" /> Invoice calculator
          </button>
        </div>
      </div>

      {receipt && (
        <div className="alert alert--success" role="status" style={{ marginBottom: 16 }}>
          <CircleCheck size={16} aria-hidden="true" />
          <span>
            Payment {receipt.reference_no} recorded: {formatMoney(receipt.amount)}. Invoice is now <strong>{labelize(receipt.status)}</strong>.
          </span>
        </div>
      )}

      <section className="panel">
        <header className="panel__header">
          <h3 className="panel__title">Invoices</h3>
          <select aria-label="Status" className="select" value={status} onChange={(e) => setStatus(e.target.value as InvoiceStatus | '')}>
            <option value="">All statuses</option>
            {INVOICE_STATUSES.map((s) => <option key={s} value={s}>{labelize(s)}</option>)}
          </select>
        </header>
        <div className="panel__body panel__body--flush">
          {invoices.isLoading && <LoadingState />}
          {invoices.isError && <ErrorState error={invoices.error} onRetry={() => void invoices.refetch()} />}
          {invoices.data && (invoices.data.data.length === 0 ? <EmptyState message="No invoices found." /> : (
            <div className="table-wrap">
              <table className="table">
                <thead>
                  <tr><th>Invoice</th><th>Patient</th><th>Issued</th><th className="table__num">Total</th><th className="table__num">Balance</th><th>Status</th><th><span className="visually-hidden">Actions</span></th></tr>
                </thead>
                <tbody>
                  {invoices.data.data.map((invoice) => (
                    <tr key={invoice.id}>
                      <td className="table__mono">{invoice.invoice_no}</td>
                      <td><Person name={invoice.patient.full_name} detail={invoice.patient.mrn} /></td>
                      <td className="nowrap">{formatDate(invoice.issued_date)}</td>
                      <td className="table__num">{formatMoney(invoice.total_due)}</td>
                      <td className="table__num">{formatMoney(invoice.balance)}</td>
                      <td><StatusBadge status={invoice.status} /></td>
                      <td className="text-right">
                        {/* The API does not block payments on void invoices, so the UI must. */}
                        {invoice.status !== 'void' && invoice.balance > 0 && (
                          <button type="button" className="btn btn--secondary btn--sm" onClick={() => { setReceipt(null); setPaying(invoice); }}>
                            Record payment
                          </button>
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          ))}
        </div>
      </section>

      {calculatorOpen && (
        <Modal title="Invoice calculator" size="sm" onClose={() => setCalculatorOpen(false)}>
          <p className="muted" style={{ marginBottom: 16 }}>Preview a total before billing. Nothing is saved.</p>
          <InvoiceCalculator />
        </Modal>
      )}

      {paying && (
        <Modal title="Record payment" size="sm" onClose={() => setPaying(null)}>
          <PaymentForm
            invoice={paying}
            onCancel={() => setPaying(null)}
            onDone={(result) => { setPaying(null); setReceipt(result); }}
          />
        </Modal>
      )}
    </>
  );
}
```

#### Step 42 — `src/pages/ReportsPage.tsx`

Revenue report with date range and CSV export (downloaded with the token through `fetch`, because a plain link cannot send it).

```tsx
import { useState, type FormEvent } from 'react';
import { CircleDollarSign, Download, Receipt, Wallet } from 'lucide-react';
import { errorMessage } from '../api/client';
import { api, type DateRange } from '../api/endpoints';
import { KpiCard } from '../components/KpiCard';
import { RevenueChart } from '../components/RevenueChart';
import { EmptyState, ErrorState, FormAlert, LoadingState } from '../components/States';
import { useRevenue } from '../hooks/queries';
import { clinicMonthStart, clinicToday, formatDate, formatMoney } from '../lib/format';

export function ReportsPage() {
  const [from, setFrom] = useState(clinicMonthStart());
  const [to, setTo] = useState(clinicToday());
  const [range, setRange] = useState<DateRange>({ from, to });
  const [formError, setFormError] = useState<string | null>(null);
  const [downloading, setDownloading] = useState(false);
  const report = useRevenue(range);

  const apply = (event: FormEvent) => {
    event.preventDefault();
    if ((from === '') !== (to === '')) return setFormError('Choose both dates, or clear both for all time.');
    if (from !== '' && from > to) return setFormError('"From" must not be after "To".');
    setFormError(null);
    setRange(from === '' ? {} : { from, to });
  };

  const downloadCsv = async () => {
    setDownloading(true);
    setFormError(null);
    try {
      // A plain <a href> cannot send the Bearer token, so fetch the file and save the blob.
      const blob = await api.revenueCsv(range);
      const url = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.download = 'clinic_report.csv';
      link.click();
      URL.revokeObjectURL(url);
    } catch (error) {
      setFormError(errorMessage(error));
    } finally {
      setDownloading(false);
    }
  };

  const data = report.data?.data;

  return (
    <>
      <div className="page__header">
        <div>
          <h2 className="page__title">Revenue report</h2>
          <p className="page__subtitle">Void invoices are excluded.</p>
        </div>
        <div className="page__actions">
          <button type="button" className="btn btn--secondary" onClick={() => void downloadCsv()} disabled={downloading}>
            <Download size={16} aria-hidden="true" /> {downloading ? 'Preparing…' : 'Export CSV'}
          </button>
        </div>
      </div>

      <form className="toolbar" onSubmit={apply}>
        <label className="row">From <input type="date" className="input" value={from} onChange={(e) => setFrom(e.target.value)} /></label>
        <label className="row">To <input type="date" className="input" value={to} onChange={(e) => setTo(e.target.value)} /></label>
        <button type="submit" className="btn btn--primary">Apply</button>
      </form>
      <div style={{ marginBottom: 16 }}><FormAlert message={formError} /></div>

      <section className="kpi-grid" aria-label="Report totals">
        <KpiCard label="Billed" value={formatMoney(data?.total_billed ?? 0)} icon={Receipt} tone="blue" loading={report.isLoading} />
        <KpiCard label="Collected" value={formatMoney(data?.total_collected ?? 0)} icon={CircleDollarSign} tone="green" loading={report.isLoading} />
        <KpiCard label="Outstanding" value={formatMoney(data?.outstanding ?? 0)} icon={Wallet} tone="rose" loading={report.isLoading} />
      </section>

      <section className="panel">
        <header className="panel__header">
          <h3 className="panel__title">By doctor</h3>
          <span className="panel__subtitle">{data?.from && data.to ? `${formatDate(data.from)} – ${formatDate(data.to)}` : 'All time'}</span>
        </header>
        <div className="panel__body">
          {report.isLoading && <LoadingState />}
          {report.isError && <ErrorState error={report.error} onRetry={() => void report.refetch()} />}
          {data && (data.doctors.length === 0 ? <EmptyState message="No invoices in this period." /> : (
            <div className="stack">
              <RevenueChart doctors={data.doctors} />
              <div className="table-wrap">
                <table className="table">
                  <thead>
                    <tr><th>Doctor</th><th className="table__num">Billed</th><th className="table__num">Collected</th><th className="table__num">Invoices</th></tr>
                  </thead>
                  <tbody>
                    {data.doctors.map((d) => (
                      <tr key={d.doctor}>
                        <td className="table__strong">{d.doctor}</td>
                        <td className="table__num">{formatMoney(d.billed)}</td>
                        <td className="table__num">{formatMoney(d.collected)}</td>
                        <td className="table__num">{d.invoices.length}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </div>
          ))}
        </div>
      </section>
    </>
  );
}
```

#### Step 43 — `src/pages/NotFoundPage.tsx`

Unknown URLs.

```tsx
import { Link } from 'react-router';
import { Stethoscope } from 'lucide-react';

export function NotFoundPage() {
  return (
    <div className="login-page">
      <div className="login-card">
        <div className="login-card__header">
          <span className="sidebar__logo" aria-hidden="true"><Stethoscope size={20} /></span>
          MedCare
        </div>
        <div className="login-card__body">
          <h1 className="login-card__title">Page not found</h1>
          <p className="login-card__subtitle">The page you are looking for does not exist.</p>
          <Link to="/" className="btn btn--primary btn--block">Go to dashboard</Link>
        </div>
      </div>
    </div>
  );
}
```

### 6.10 Router and entry point

#### Step 44 — `src/router.tsx`

All URLs. The layout and pages are lazy-loaded so the login screen stays small.

```tsx
import { lazy, Suspense, type ComponentType, type LazyExoticComponent } from 'react';
import { createBrowserRouter } from 'react-router';
import { RequireAuth } from './auth/RequireAuth';
import { LoadingState } from './components/States';
import { LoginPage } from './pages/LoginPage';
import { NotFoundPage } from './pages/NotFoundPage';

// The layout and pages are loaded on demand, so the login screen stays small and fast.
const AppLayout = lazy(() => import('./components/AppLayout').then((m) => ({ default: m.AppLayout })));
const DashboardPage = lazy(() => import('./pages/DashboardPage').then((m) => ({ default: m.DashboardPage })));
const PatientsPage = lazy(() => import('./pages/PatientsPage').then((m) => ({ default: m.PatientsPage })));
const PatientDetailPage = lazy(() => import('./pages/PatientDetailPage').then((m) => ({ default: m.PatientDetailPage })));
const AppointmentsPage = lazy(() => import('./pages/AppointmentsPage').then((m) => ({ default: m.AppointmentsPage })));
const InvoicesPage = lazy(() => import('./pages/InvoicesPage').then((m) => ({ default: m.InvoicesPage })));
const ReportsPage = lazy(() => import('./pages/ReportsPage').then((m) => ({ default: m.ReportsPage })));

function page(Component: LazyExoticComponent<ComponentType>) {
  return (
    <Suspense fallback={<LoadingState />}>
      <Component />
    </Suspense>
  );
}

export const router = createBrowserRouter([
  { path: '/login', element: <LoginPage /> },
  {
    element: (
      <RequireAuth>
        <Suspense fallback={<LoadingState label="Loading dashboard…" />}>
          <AppLayout />
        </Suspense>
      </RequireAuth>
    ),
    children: [
      { index: true, element: page(DashboardPage) },
      { path: 'patients', element: page(PatientsPage) },
      { path: 'patients/:id', element: page(PatientDetailPage) },
      { path: 'appointments', element: page(AppointmentsPage) },
      { path: 'invoices', element: page(InvoicesPage) },
      { path: 'reports', element: page(ReportsPage) },
    ],
  },
  { path: '*', element: <NotFoundPage /> },
]);
```

#### Step 45 — `src/main.tsx`

Wires React Query (retry rules), auth, router and the stylesheet together.

```tsx
import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { RouterProvider } from 'react-router/dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { ReactQueryDevtools } from '@tanstack/react-query-devtools';
import { retryDelayMs, shouldRetryQuery } from './api/client';
import { AuthProvider } from './auth/AuthContext';
import { router } from './router';
import './styles/dashboard.css';

const queryClient = new QueryClient({
  defaultOptions: {
    queries: {
      staleTime: 30_000,
      refetchOnWindowFocus: true,
      retry: shouldRetryQuery,
      retryDelay: retryDelayMs,
    },
    mutations: {
      retry: false, // never repeat a create or a payment automatically
    },
  },
});

const rootElement = document.getElementById('root');
if (rootElement === null) {
  throw new Error('Missing <div id="root"> in index.html');
}

createRoot(rootElement).render(
  <StrictMode>
    <QueryClientProvider client={queryClient}>
      <AuthProvider>
        <RouterProvider router={router} />
      </AuthProvider>
      {import.meta.env.DEV && <ReactQueryDevtools initialIsOpen={false} />}
    </QueryClientProvider>
  </StrictMode>,
);
```

### 6.11 Tests

#### Step 46 — `src/test/setup.ts`

Test setup.

```ts
import '@testing-library/jest-dom/vitest';
import { cleanup } from '@testing-library/react';
import { afterEach, vi } from 'vitest';

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});
```

#### Step 47 — `src/api/client.test.ts`

Tests the JWT header, JSON body, error mapping, 401 logout and 503 Retry-After.

```ts
import { afterEach, describe, expect, it, vi } from 'vitest';
import { z } from 'zod';
import { ApiError, apiJson } from './client';
import { onUnauthorized, tokenStore } from './tokenStore';

function mockFetch(status: number, body: unknown, headers: Record<string, string> = {}) {
  return vi.spyOn(globalThis, 'fetch').mockResolvedValue(
    new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json', ...headers } }),
  );
}

afterEach(() => tokenStore.clear());

describe('apiJson', () => {
  it('sends the Bearer token and validates the response', async () => {
    tokenStore.set('test-token', 300);
    const fetchSpy = mockFetch(200, { data: { ok: true } });

    const result = await apiJson('/api/me', z.object({ data: z.object({ ok: z.boolean() }) }));

    expect(result.data.ok).toBe(true);
    const init = fetchSpy.mock.calls[0]?.[1];
    expect((init?.headers as Record<string, string>).Authorization).toBe('Bearer test-token');
  });

  it('sends Content-Type and a JSON object body on POST', async () => {
    const fetchSpy = mockFetch(200, { ok: true });
    await apiJson('/api/login', z.object({ ok: z.boolean() }), { method: 'POST', auth: false });
    const init = fetchSpy.mock.calls[0]?.[1];
    expect((init?.headers as Record<string, string>)['Content-Type']).toBe('application/json');
    expect(init?.body).toBe('{}');
  });

  it('turns the API error shape into an ApiError with the field', async () => {
    tokenStore.set('test-token', 300);
    mockFetch(422, { error: { code: 'validation_failed', message: 'dob must be a date.', details: { field: 'dob' } } });

    await expect(apiJson('/api/patients', z.unknown(), { method: 'POST' })).rejects.toMatchObject({
      status: 422,
      code: 'validation_failed',
      field: 'dob',
    });
  });

  it('clears the token and notifies on 401', async () => {
    tokenStore.set('test-token', 300);
    const listener = vi.fn();
    const unsubscribe = onUnauthorized(listener);
    mockFetch(401, { error: { code: 'invalid_token', message: 'The token is invalid or has expired.' } });

    await expect(apiJson('/api/me', z.unknown())).rejects.toBeInstanceOf(ApiError);
    expect(tokenStore.get()).toBeNull();
    expect(listener).toHaveBeenCalledOnce();
    unsubscribe();
  });

  it('reads Retry-After on 503', async () => {
    tokenStore.set('test-token', 300);
    mockFetch(503, { error: { code: 'service_unavailable', message: 'Busy.' } }, { 'Retry-After': '30' });
    await expect(apiJson('/api/patients', z.unknown())).rejects.toMatchObject({ status: 503, retryAfterSeconds: 30 });
  });

  it('does not call fetch without a token', async () => {
    const fetchSpy = vi.spyOn(globalThis, 'fetch');
    await expect(apiJson('/api/me', z.unknown())).rejects.toMatchObject({ code: 'unauthorized' });
    expect(fetchSpy).not.toHaveBeenCalled();
  });
});
```

#### Step 48 — `src/App.test.tsx`

End-to-end UI test: logs in through the form and checks the dashboard renders API data (fetch is mocked).

```tsx
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { describe, expect, it, vi } from 'vitest';
import { AuthProvider } from './auth/AuthContext';
import { RequireAuth } from './auth/RequireAuth';
import { AppLayout } from './components/AppLayout';
import { DashboardPage } from './pages/DashboardPage';
import { LoginPage } from './pages/LoginPage';

const json = (body: unknown, status = 200) =>
  new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });

const fakeApi: Record<string, unknown> = {
  '/api/login': {
    token_type: 'Bearer', access_token: 'test-token', expires_in: 300, expires_at: '2026-12-03T08:05:00Z',
    user: { id: 7, tenant_id: 3, username: 'demo.user', full_name: 'Demo User', role: 'receptionist' },
  },
  '/api/patients': { data: [], meta: { count: 12, active: 10, pending: 2 } },
  '/api/appointments': { data: [], meta: { count: 0 } },
  '/api/invoices': {
    data: [{
      id: 301, invoice_no: 'INV-TEST-0001', appointment_id: null, subtotal: 200, discount_percent: 10,
      insurance_coverage: 50, tax_amount: 16.2, total_due: 146.2, amount_paid: 0, balance: 146.2,
      payment_method: null, status: 'unpaid', issued_date: '2026-12-02', paid_at: null,
      patient: { id: 102, mrn: 'MRN-TEST-0002', full_name: 'Sam Lee' },
    }],
    meta: { count: 1 },
  },
  '/api/reports/revenue': { data: { from: null, to: null, total_billed: 0, total_collected: 0, outstanding: 0, doctors: [] } },
};

describe('login → dashboard', () => {
  it('logs in and shows the KPI cards', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
      const path = new URL(String(input)).pathname;
      return json(fakeApi[path] ?? { error: { code: 'not_found', message: 'nope' } }, fakeApi[path] ? 200 : 404);
    });

    const router = createMemoryRouter(
      [
        { path: '/login', element: <LoginPage /> },
        { element: <RequireAuth><AppLayout /></RequireAuth>, children: [{ index: true, element: <DashboardPage /> }] },
      ],
      { initialEntries: ['/'] },
    );
    render(
      <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
        <AuthProvider>
          <RouterProvider router={router} />
        </AuthProvider>
      </QueryClientProvider>,
    );

    await userEvent.type(await screen.findByLabelText('Username'), 'demo.user');
    await userEvent.type(screen.getByLabelText('Password'), 'example-password');
    await userEvent.click(screen.getByRole('button', { name: 'Sign in' }));

    expect(await screen.findByText('Clinic overview')).toBeInTheDocument();
    expect(await screen.findByText('12')).toBeInTheDocument();
    expect(screen.getByText('10 active · 2 pending')).toBeInTheDocument();
    expect(await screen.findByText('Sam Lee')).toBeInTheDocument();
    expect(screen.getByText('Demo User')).toBeInTheDocument();
  });
});
```

---

## 7. Run and verify

Run these in order. **Every command must succeed.** If one fails, fix it before moving on (see Section 10).

```bash
bun run typecheck   # TypeScript: must print nothing and exit 0
bun run test        # Vitest: "Test Files 2 passed", "Tests 7 passed"
bun run build       # Production build into dist/ (no errors)
bun run dev         # Dev server on http://localhost:5173
```

Manual check in the browser (backend must be running on `http://localhost:8083`):

1. Open `http://localhost:5173` → you are redirected to `/login`.
2. Log in with a test clinic account → the dashboard shows 4 KPI cards, the chart and tables.
3. Click every sidebar link: Patients, Appointments, Billing, Reports.
4. Patients → "New patient" → submit empty → red errors under MRN / first / last name.
5. Billing → "Record payment" → amount larger than balance → error under Amount.
6. Reports → "Export CSV" → `clinic_report.csv` downloads.
7. Wait for the token to expire (5 minutes by default) → you are sent to login with
   "Your session has expired. Please log in again."
8. Click ☰ on desktop → the sidebar collapses to icons; reload → it stays collapsed.
9. Narrow the browser to phone width → ☰ opens the sidebar as a drawer.
10. Click the moon icon → dark theme; the sun icon switches back. The choice is remembered.
11. Type a name in the top search box and press **Search** → the Patients page opens filtered.
12. Click the user block (top right) → dropdown → **Log out**.

---

## 8. Customising the design (matching a mock-up / photo)

All visual decisions are in `src/styles/dashboard.css`. **Change the tokens first** (top of the file);
the components never contain colours.

### 8.1 Tokens to change

| Want to change | Edit these tokens in `:root` (and in the two dark-mode blocks) |
|---|---|
| Brand colour (buttons, active tab, links) | `--primary`, `--primary-hover`, `--primary-soft`, `--primary-contrast`, `--primary-shadow` |
| Status colours | `--success`, `--danger`, `--warning`, `--info`, `--neutral` (each also has `-soft` and `-text`) |
| Page background / cards | `--bg`, `--surface`, `--surface-2`, `--surface-hover`, `--border`, `--border-strong` |
| Text colours | `--text`, `--text-strong`, `--text-muted`, `--text-subtle` |
| Sidebar look | `--sidebar-bg`, `--sidebar-text`, `--sidebar-text-hover`, `--sidebar-text-active`, `--sidebar-label` |
| Top bar | `--topbar-bg`, `--topbar-user-bg`, `--topbar-search-bg` |
| Warning alert | `--alert-warning-bg`, `--alert-warning-border`, `--alert-warning-text` |
| Charts | `--chart-area` (area chart), `--chart-bar` (bars / billed), `--chart-bar-2` (collected), `--chart-grid` |
| Roundness / shadows | `--radius-sm`, `--radius`, `--radius-lg`, `--shadow-card`, `--shadow-sm`, `--shadow-lg` |
| Font | `--font-sans` (and the Google Fonts `<link>` in `index.html`) |
| Sizes | `--sidebar-width`, `--sidebar-width-collapsed`, `--topbar-height`, `--content-max` |

### 8.2 CSS class reference (which component uses what)

| Class | Used in | Purpose |
|---|---|---|
| `.app-shell`, `.app-shell--collapsed` | AppLayout | Sidebar + main grid; `--collapsed` = icon-only sidebar |
| `.sidebar`, `.sidebar--open` | AppLayout | Left menu; `--open` = visible drawer on phones |
| `.sidebar__brand`, `.sidebar__brand-text`, `.sidebar__logo` | AppLayout, LoginPage | Logo |
| `.sidebar__section-label` | AppLayout | NAVIGATION / CLINIC / INSIGHTS labels |
| `.sidebar__nav`, `.sidebar__link`, `.sidebar__link--active`, `.sidebar__label` | AppLayout | Menu items |
| `.sidebar__badge`, `.sidebar__badge--{success,danger,info}` | AppLayout | Count badges |
| `.sidebar__footer`, `.sidebar__help` | AppLayout | "Clinic time" card |
| `.sidebar-backdrop`, `.sidebar-backdrop--visible` | AppLayout | Dark overlay behind the phone drawer |
| `.main`, `.topbar`, `.topbar__icon-btn`, `.topbar__fullscreen`, `.topbar__actions` | AppLayout | Top bar |
| `.topbar__search`, `.topbar__search-field`, `.topbar__search-input`, `.topbar__search-btn` | AppLayout | Search box with attached button |
| `.user-menu`, `.user-menu__trigger`, `.user-menu__avatar`, `.user-menu__text`, `.user-menu__name`, `.user-menu__role`, `.user-menu__dropdown`, `.user-menu__header`, `.user-menu__item` | AppLayout | User block + dropdown |
| `.page`, `.page__header`, `.page__title`, `.page__subtitle`, `.page__actions` | all pages | Page container and heading |
| `.date-chip`, `.date-chip__value`, `.date-chip__icon` | DashboardPage | Date display next to the refresh button |
| `.analytics-grid`, `.kpi-stack` | DashboardPage | KPI column (left) + big chart (right) |
| `.kpi-grid` | ReportsPage | KPI cards in a row |
| `.kpi-card`, `.kpi-card__icon--{blue,green,amber,rose,plain}`, `.kpi-card__body`, `.kpi-card__label`, `.kpi-card__value`, `.kpi-card__footer`, `.kpi-card__hint` | KpiCard | Metric cards |
| `.trend`, `.trend--{up,down,neutral}` | KpiCard | ↑ green / ↓ red change indicator |
| `.progress`, `.progress__bar` | KpiCard | Collected vs billed bar |
| `.card`, `.panel`, `.panel--span-2`, `.panel--span-3`, `.panel__header`, `.panel__title`, `.panel__subtitle`, `.panel__body`, `.panel__body--flush`, `.panel__footer` | pages | Cards |
| `.dashboard-grid` | DashboardPage | 3-column panel grid |
| `.table-wrap`, `.table`, `.table__num`, `.table__muted`, `.table__strong`, `.table__mono`, `.table__row--link`, `.table__empty` | pages | Data tables |
| `.person`, `.person__avatar` | Avatar (`<Person>`) | Initials avatar + name in tables/lists |
| `.list`, `.list__item`, `.list__primary`, `.list__secondary` | DashboardPage | Compact lists |
| `.detail-grid` | PatientDetailPage, InvoiceCalculator | Label/value pairs (`<dl>`) |
| `.badge`, `.badge--{status}` | StatusBadge | Soft status pills for every patient/appointment/invoice status |
| `.btn`, `.btn--primary`, `.btn--secondary`, `.btn--ghost`, `.btn--link`, `.btn--danger`, `.btn--sm`, `.btn--icon`, `.btn--block`, `.spin` | everywhere | Buttons (`.spin` rotates the refresh icon) |
| `.segmented`, `.segmented__btn`, `.segmented__btn--active` | DashboardPage | 7d / 15d / 1m / 3m range tabs |
| `.toolbar`, `.toolbar__search` | list pages | Search + filters row |
| `.input`, `.select`, `.textarea`, `[aria-invalid="true"]` | forms | Inputs (red border when invalid) |
| `.field`, `.field__label`, `.field__required`, `.field__hint`, `.field__error` | Field | Form field wrapper |
| `.form-grid`, `.form-grid--2`, `.form-grid__full`, `.form-actions` | forms | Form layout |
| `.alert`, `.alert--{warning,error,info,success}`, `.alert__text`, `.alert__close` | States, pages | Messages (dismissible with `.alert__close`) |
| `.state`, `.state--error`, `.spinner`, `.skeleton` | States, KpiCard | Loading / empty / error |
| `.modal-backdrop`, `.modal`, `.modal--sm`, `.modal__header`, `.modal__title`, `.modal__body` | Modal | Dialogs |
| `.login-page`, `.login-card`, `.login-card__header`, `.login-card__body`, `.login-card__title`, `.login-card__subtitle`, `.login-card__footer` | LoginPage, NotFoundPage | Login screen |
| `.chart`, `.chart--tall`, `.area-main`, `.area-gradient-top`, `.area-gradient-bottom`, `.bar-main`, `.bar-billed`, `.bar-collected` | chart components | Recharts colours come from CSS, not props |
| `.chart-legend`, `.chart-legend__item`, `.chart-legend__swatch--{1,2}`, `.chart-summary`, `.chart-summary__label`, `.chart-summary__value` | chart components, DashboardPage | Legends and figures above charts |
| `.muted`, `.text-right`, `.text-danger`, `.text-success`, `.nowrap`, `.stack`, `.row`, `.visually-hidden` | everywhere | Utilities |

### 8.3 Responsive breakpoints

| Width | Behaviour |
|---|---|
| > 1280 px | KPI column on the left of the billing chart; 3-column panel grid |
| ≤ 1280 px | Billing chart full width, 3 KPI cards in a row above it |
| ≤ 1100 px | Panels stack in one column |
| ≤ 900 px | Sidebar becomes a ☰ drawer; top search and full-screen button hidden; KPI cards stack |
| ≤ 600 px | 1-column forms, user name hidden (avatar only), tighter padding |

---

## 9. Production deployment

1. **Set the API URL** at build time: create `.env.production` with
   `VITE_API_BASE_URL=https://<your-api-host>` (no trailing slash). Leave it empty if the dashboard is
   served from the **same domain** as the API (then `/api/...` is used directly).
2. **CORS:** if the dashboard and the API are on different domains, ask the backend team to add the
   dashboard's origin (e.g. `https://dashboard.example.com`) to the API's allowed-origins list.
   The app never sends cookies (`credentials: 'omit'`), so no credentials CORS setup is needed.
3. **HTTPS only** in production — the password and the token travel in requests.
4. Build: `bun run build` → upload the `dist/` folder to any static host (Nginx, Apache, S3/CloudFront…).
5. **SPA fallback:** configure the web server so unknown paths serve `index.html`
   (otherwise refreshing `/patients` gives 404). Nginx: `try_files $uri /index.html;`.
   Apache: `FallbackResource /index.html`.
6. Recommended security headers on the static host: `Content-Security-Policy` allowing `connect-src`
   to the API origin, `X-Content-Type-Options: nosniff`, `Referrer-Policy: no-referrer`.
7. `ReactQueryDevtools` is automatically excluded from production builds.

---

## 10. Troubleshooting

| Symptom | Cause | Fix |
|---|---|---|
| Login says "Cannot reach the server" in dev | PHP API not running or wrong port | `curl http://localhost:8083/api/health`; change `target` in `vite.config.ts` if the port differs |
| Every page shows "Service temporarily unavailable" | API returns 503 (database down) | Wait; it retries automatically. Check `/api/health` |
| Logged out every ~5 minutes | Token lifetime is short on the backend and there is no refresh token | Expected. Ask the backend team to increase the token lifetime if needed |
| Logged out after page reload | Token is kept in memory only (security rule) | Expected |
| "The server sent an unexpected response" | Backend response does not match `src/api/schemas.ts` | Open the browser console (dev only): it lists the field paths that did not match. Update the schema only if the API guide changed |
| CORS error in production console | Dashboard origin not allowed by the API | Ask the backend team to add your origin (Section 9) |
| `415 unsupported_media_type` | A POST was sent without JSON content type | Only call the API through `endpoints.ts` (it sets the header) |
| Refreshing `/patients` gives 404 in production | No SPA fallback | Section 9 step 5 |
| Font looks different from the design | Nunito could not load (offline / blocked) | Check the Google Fonts `<link>` in `index.html` or self-host the font |
| Sidebar/theme preference not remembered | Browser blocks storage (private mode) | Expected: preferences are optional and fall back to defaults |
| Doctor dropdown is empty | The API has no "list doctors" route; doctors are collected from existing appointments | Type the doctor's user id in the number box shown instead |
| `bun run typecheck` errors after editing | A rule in Section 0 was broken | Compare the file with this guide again |

---

## 11. Known API limitations (the UI already handles them)

| Limitation | How the dashboard handles it |
|---|---|
| No refresh token; short token lifetime | Auto-logout at expiry with a clear message |
| No logout endpoint | Logout = clear token + clear cached data |
| No pagination | Full lists are loaded; search is debounced (300 ms) |
| No "list doctors" endpoint | Doctor options come from existing appointments (+ the user if they are a doctor); fallback number input |
| No edit/delete routes | No edit/delete buttons in the UI |
| Payments not blocked on `void` invoices | UI hides "Record payment" for `void` invoices and zero balances |
| Invoice preview total can be negative | Shown in red, not hidden |
| Roles are not enforced by the API | The UI shows the same pages to every role; do not treat hidden buttons as security |
| Dates from the API have no timezone | Shown as clinic time (Asia/Singapore) using `src/lib/format.ts` helpers — never converted with the device timezone |

---

## 12. Recipe: adding a new page later (follow this pattern)

1. Add a zod schema + type for the response in `src/api/schemas.ts`.
2. Add one function in `api` in `src/api/endpoints.ts` that calls `apiJson(path, schema, options)`.
3. Add a hook in `src/hooks/queries.ts` with `useQuery` (reads) or `useMutation` (writes, invalidate
   related query keys in `onSuccess`).
4. Create `src/pages/NewPage.tsx` using: `.page__header`, `.panel`, `.table`, `LoadingState`,
   `ErrorState`, `EmptyState`, `StatusBadge`.
5. Register it in `src/router.tsx` with `lazy(...)` + `page(...)` inside the authenticated `children`.
6. Add a sidebar link in `NAV_ITEMS` and a title in `TITLES` in `src/components/AppLayout.tsx`.
7. Run Section 7 checks.

---

## 13. Final checklist

- [ ] Exact library versions from Section 3, no extra libraries.
- [ ] `bun run typecheck`, `bun run test`, `bun run build` all pass.
- [ ] Token only in memory; never in storage, URLs or logs.
- [ ] No card fields anywhere; `national_id` never displayed.
- [ ] No `console.log` of API data or form values.
- [ ] All API calls go through `endpoints.ts`.
- [ ] Production: `VITE_API_BASE_URL` set, HTTPS, CORS origin added by backend, SPA fallback configured.

---

## Appendix A — `src/styles/dashboard.css` (full file)

This is the same file as `dashboard.css` in this documentation folder. Copy either one to
`src/styles/dashboard.css`.

```css
/* =================================================================================================
   MedCare Clinic Dashboard - stylesheet (admin-analytics style)
   React + Vite + TypeScript. Import once in src/main.tsx:  import './styles/dashboard.css';
   Font: Nunito (loaded in index.html). Falls back to the system font.

   How to customise
   - Change colours, radius, spacing and fonts ONLY in the :root tokens below.
   - Dark mode: automatic (OS setting) or forced with <html data-theme="light|dark">
     (the moon/sun button in the top bar sets data-theme).
   - Every class used by the React components is listed in docs/DASHBOARD_IMPLEMENTATION.

   Sections
    1. Tokens (light / dark)        9. Badges
    2. Reset & base                10. Buttons & segmented tabs
    3. App shell & sidebar         11. Forms & toolbar
    4. Collapsed sidebar           12. Alerts & states
    5. Topbar, search, user menu   13. Modal
    6. Page header                 14. Login page
    7. Cards & KPI cards           15. Charts (Recharts overrides)
    8. Grid, tables, lists         16. Utilities & responsive
   ================================================================================================= */

/* 1. Tokens ====================================================================================== */
:root {
  color-scheme: light;

  /* Brand & semantic colours */
  --primary: #727cf5;
  --primary-hover: #5b65e8;
  --primary-soft: rgba(114, 124, 245, 0.14);
  --primary-contrast: #ffffff;
  --primary-shadow: 0 2px 6px 0 rgba(114, 124, 245, 0.5);

  --success: #0acf97;  --success-soft: rgba(10, 207, 151, 0.16);  --success-text: #08a87b;
  --danger: #fa5c7c;   --danger-soft: rgba(250, 92, 124, 0.16);   --danger-text: #e8436a;
  --warning: #ffbc00;  --warning-soft: rgba(255, 188, 0, 0.18);   --warning-text: #b88700;
  --info: #39afd1;     --info-soft: rgba(57, 175, 209, 0.16);     --info-text: #2a8fad;
  --neutral: #6c757d;  --neutral-soft: rgba(108, 117, 125, 0.16); --neutral-text: #5b646b;

  /* Surfaces & text */
  --bg: #fafbfe;
  --surface: #ffffff;
  --surface-2: #f1f3fa;
  --surface-hover: #f5f6fb;
  --border: #eef2f7;
  --border-strong: #dee2e6;
  --text: #6c757d;
  --text-strong: #313a46;
  --text-muted: #98a6ad;
  --text-subtle: #adb5bd;

  /* Sidebar (dark in both themes) */
  --sidebar-bg: #313a46;
  --sidebar-text: #8391a2;
  --sidebar-text-hover: #bccee4;
  --sidebar-text-active: #ffffff;
  --sidebar-label: #a6b0bd;

  /* Topbar */
  --topbar-bg: #ffffff;
  --topbar-user-bg: #fafbfd;
  --topbar-search-bg: #f1f3fa;

  /* Alert (warning) */
  --alert-warning-bg: #fff8e6;
  --alert-warning-border: #ffe7a8;
  --alert-warning-text: #8a6500;

  /* Charts */
  --chart-area: #0acf97;
  --chart-bar: #727cf5;
  --chart-bar-2: #39afd1;
  --chart-grid: #e9ecef;

  /* Shape, depth, motion */
  --radius-sm: 4px;
  --radius: 6px;
  --radius-lg: 8px;
  --shadow-card: 0 0 35px 0 rgba(154, 161, 171, 0.15);
  --shadow-sm: 0 0 12px 0 rgba(154, 161, 171, 0.12);
  --shadow-lg: 0 10px 40px 0 rgba(49, 58, 70, 0.22);
  --focus-ring: 0 0 0 3px rgba(114, 124, 245, 0.3);
  --transition: 150ms ease;

  /* Spacing */
  --space-1: 4px;
  --space-2: 8px;
  --space-3: 12px;
  --space-4: 16px;
  --space-5: 20px;
  --space-6: 24px;
  --space-8: 32px;

  /* Layout */
  --sidebar-width: 260px;
  --sidebar-width-collapsed: 70px;
  --topbar-height: 70px;
  --content-max: 1600px;

  /* Typography */
  --font-sans: "Nunito", system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
  --font-mono: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  --text-xs: 0.75rem;
  --text-sm: 0.875rem;
  --text-base: 0.9rem;
  --text-lg: 1.125rem;
  --text-xl: 1.35rem;
  --text-2xl: 2rem;
}

@media (prefers-color-scheme: dark) {
  :root:not([data-theme="light"]) {
    color-scheme: dark;
    --primary: #8a92f7;
    --primary-hover: #a3a9f9;
    --primary-soft: rgba(138, 146, 247, 0.16);
    --primary-shadow: 0 2px 6px 0 rgba(0, 0, 0, 0.4);
    --success-text: #33dcaa;
    --danger-text: #ff7d98;
    --warning-text: #ffcb3d;
    --info-text: #5cc3e0;
    --neutral-text: #c1c8ce;
    --bg: #343a40;
    --surface: #37404a;
    --surface-2: #404954;
    --surface-hover: #3e4752;
    --border: #464f5b;
    --border-strong: #525c69;
    --text: #aab8c5;
    --text-strong: #e3eaef;
    --text-muted: #8391a2;
    --text-subtle: #6c7a8a;
    --sidebar-bg: #2a3038;
    --topbar-bg: #37404a;
    --topbar-user-bg: #3c4651;
    --topbar-search-bg: #404954;
    --alert-warning-bg: rgba(255, 188, 0, 0.12);
    --alert-warning-border: rgba(255, 188, 0, 0.3);
    --alert-warning-text: #ffcb3d;
    --chart-grid: #464f5b;
    --shadow-card: 0 0 35px 0 rgba(0, 0, 0, 0.25);
    --shadow-sm: 0 0 12px 0 rgba(0, 0, 0, 0.2);
    --shadow-lg: 0 10px 40px 0 rgba(0, 0, 0, 0.5);
  }
}

:root[data-theme="dark"] {
  color-scheme: dark;
  --primary: #8a92f7;
  --primary-hover: #a3a9f9;
  --primary-soft: rgba(138, 146, 247, 0.16);
  --primary-shadow: 0 2px 6px 0 rgba(0, 0, 0, 0.4);
  --success-text: #33dcaa;
  --danger-text: #ff7d98;
  --warning-text: #ffcb3d;
  --info-text: #5cc3e0;
  --neutral-text: #c1c8ce;
  --bg: #343a40;
  --surface: #37404a;
  --surface-2: #404954;
  --surface-hover: #3e4752;
  --border: #464f5b;
  --border-strong: #525c69;
  --text: #aab8c5;
  --text-strong: #e3eaef;
  --text-muted: #8391a2;
  --text-subtle: #6c7a8a;
  --sidebar-bg: #2a3038;
  --topbar-bg: #37404a;
  --topbar-user-bg: #3c4651;
  --topbar-search-bg: #404954;
  --alert-warning-bg: rgba(255, 188, 0, 0.12);
  --alert-warning-border: rgba(255, 188, 0, 0.3);
  --alert-warning-text: #ffcb3d;
  --chart-grid: #464f5b;
  --shadow-card: 0 0 35px 0 rgba(0, 0, 0, 0.25);
  --shadow-sm: 0 0 12px 0 rgba(0, 0, 0, 0.2);
  --shadow-lg: 0 10px 40px 0 rgba(0, 0, 0, 0.5);
}

/* 2. Reset & base ================================================================================ */
*,
*::before,
*::after {
  box-sizing: border-box;
}

html,
body,
#root {
  min-height: 100%;
}

body {
  margin: 0;
  background: var(--bg);
  color: var(--text);
  font-family: var(--font-sans);
  font-size: var(--text-base);
  line-height: 1.5;
  -webkit-font-smoothing: antialiased;
}

h1, h2, h3, h4, p {
  margin: 0;
}

a {
  color: var(--primary);
  text-decoration: none;
}

a:hover {
  color: var(--primary-hover);
}

button,
input,
select,
textarea {
  font: inherit;
  color: inherit;
}

:focus-visible {
  outline: none;
  box-shadow: var(--focus-ring);
}

/* 3. App shell & sidebar ========================================================================= */
.app-shell {
  display: grid;
  grid-template-columns: var(--sidebar-width) minmax(0, 1fr);
  min-height: 100vh;
  transition: grid-template-columns 200ms ease;
}

.sidebar {
  position: sticky;
  top: 0;
  display: flex;
  flex-direction: column;
  height: 100vh;
  background: var(--sidebar-bg);
  color: var(--sidebar-text);
  overflow-x: hidden;
  overflow-y: auto;
  z-index: 40;
  scrollbar-width: thin;
  scrollbar-color: rgba(255, 255, 255, 0.15) transparent;
}

.sidebar__brand {
  display: flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  gap: 10px;
  height: var(--topbar-height);
  color: var(--sidebar-text-active);
  font-size: 1.35rem;
  font-weight: 800;
  letter-spacing: 0.06em;
  text-transform: uppercase;
  white-space: nowrap;
}

.sidebar__logo {
  display: grid;
  flex-shrink: 0;
  place-items: center;
  width: 34px;
  height: 34px;
  border-radius: var(--radius);
  background: linear-gradient(135deg, #727cf5 0%, #39afd1 100%);
  color: #ffffff;
}

.sidebar__section-label {
  padding: 20px 26px 8px;
  color: var(--sidebar-label);
  font-size: 0.7rem;
  font-weight: 700;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  white-space: nowrap;
  opacity: 0.85;
}

.sidebar__nav {
  display: flex;
  flex-direction: column;
}

.sidebar__link {
  position: relative;
  display: flex;
  align-items: center;
  gap: 14px;
  padding: 11px 26px;
  border: 0;
  background: transparent;
  color: var(--sidebar-text);
  font-size: 0.95rem;
  font-weight: 500;
  white-space: nowrap;
  cursor: pointer;
  transition: color var(--transition);
}

.sidebar__link:hover {
  color: var(--sidebar-text-hover);
}

.sidebar__link--active,
.sidebar__link--active:hover {
  color: var(--sidebar-text-active);
}

.sidebar__link svg {
  flex-shrink: 0;
}

.sidebar__label {
  flex: 1;
  overflow: hidden;
  text-overflow: ellipsis;
}

.sidebar__badge {
  min-width: 22px;
  padding: 1px 7px;
  border-radius: var(--radius-sm);
  color: #ffffff;
  font-size: 0.7rem;
  font-weight: 700;
  line-height: 1.6;
  text-align: center;
}

.sidebar__badge--success { background: var(--success); }
.sidebar__badge--danger  { background: var(--danger); }
.sidebar__badge--info    { background: var(--info); }

.sidebar__footer {
  margin-top: auto;
  padding: var(--space-4) 18px var(--space-5);
}

.sidebar__help {
  padding: var(--space-4);
  border-radius: var(--radius-lg);
  background: rgba(255, 255, 255, 0.05);
  font-size: var(--text-xs);
  line-height: 1.5;
  white-space: normal;
}

.sidebar__help strong {
  display: block;
  margin-bottom: 2px;
  color: var(--sidebar-text-active);
  font-size: var(--text-sm);
}

.sidebar-backdrop {
  display: none;
}

.main {
  display: flex;
  flex-direction: column;
  min-width: 0;
}

/* 4. Collapsed sidebar (desktop, toggled by the hamburger) ======================================= */
.app-shell--collapsed {
  grid-template-columns: var(--sidebar-width-collapsed) minmax(0, 1fr);
}

.app-shell--collapsed .sidebar__brand-text,
.app-shell--collapsed .sidebar__label,
.app-shell--collapsed .sidebar__badge,
.app-shell--collapsed .sidebar__section-label,
.app-shell--collapsed .sidebar__help {
  display: none;
}

.app-shell--collapsed .sidebar__link {
  justify-content: center;
  padding: 14px 0;
}

.app-shell--collapsed .sidebar__nav + .sidebar__nav {
  margin-top: var(--space-2);
  padding-top: var(--space-2);
  border-top: 1px solid rgba(255, 255, 255, 0.06);
}

/* 5. Topbar, search, user menu =================================================================== */
.topbar {
  position: sticky;
  top: 0;
  z-index: 30;
  display: flex;
  align-items: center;
  gap: var(--space-4);
  height: var(--topbar-height);
  padding: 0 0 0 var(--space-6);
  background: var(--topbar-bg);
  box-shadow: 0 0 35px 0 rgba(154, 161, 171, 0.15);
}

.topbar__icon-btn {
  display: inline-grid;
  flex-shrink: 0;
  place-items: center;
  width: 42px;
  height: 42px;
  border: 0;
  border-radius: 50%;
  background: transparent;
  color: var(--text);
  cursor: pointer;
  transition: background var(--transition), color var(--transition);
}

.topbar__icon-btn:hover {
  background: var(--surface-hover);
  color: var(--text-strong);
}

.topbar__search {
  display: flex;
  align-items: stretch;
  width: min(440px, 100%);
  height: 44px;
}

.topbar__search-field {
  position: relative;
  flex: 1;
}

.topbar__search-field svg {
  position: absolute;
  top: 50%;
  left: 14px;
  color: var(--text-muted);
  transform: translateY(-50%);
  pointer-events: none;
}

.topbar__search-input {
  width: 100%;
  height: 100%;
  padding: 0 14px 0 42px;
  border: 0;
  border-radius: var(--radius-sm) 0 0 var(--radius-sm);
  background: var(--topbar-search-bg);
  font-size: var(--text-sm);
}

.topbar__search-input::placeholder {
  color: var(--text-muted);
}

.topbar__search-btn {
  padding: 0 22px;
  border: 0;
  border-radius: 0 var(--radius-sm) var(--radius-sm) 0;
  background: var(--primary);
  box-shadow: var(--primary-shadow);
  color: var(--primary-contrast);
  font-size: var(--text-sm);
  font-weight: 600;
  cursor: pointer;
}

.topbar__search-btn:hover {
  background: var(--primary-hover);
}

.topbar__actions {
  display: flex;
  align-items: center;
  gap: var(--space-2);
  height: 100%;
  margin-left: auto;
}

.topbar__clock {
  margin-right: var(--space-2);
  color: var(--text-muted);
  font-size: var(--text-sm);
  white-space: nowrap;
}

.user-menu {
  position: relative;
  height: 100%;
  margin-left: var(--space-2);
}

.user-menu__trigger {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  height: 100%;
  padding: 0 var(--space-6) 0 var(--space-5);
  border: 0;
  border-left: 1px solid var(--border);
  background: var(--topbar-user-bg);
  text-align: left;
  cursor: pointer;
}

.user-menu__avatar {
  display: grid;
  flex-shrink: 0;
  place-items: center;
  width: 38px;
  height: 38px;
  border-radius: 50%;
  background: linear-gradient(135deg, #727cf5 0%, #39afd1 100%);
  color: #ffffff;
  font-size: var(--text-sm);
  font-weight: 700;
}

.user-menu__text {
  display: flex;
  flex-direction: column;
  line-height: 1.25;
}

.user-menu__name {
  color: var(--text-strong);
  font-size: 0.95rem;
  font-weight: 700;
  white-space: nowrap;
}

.user-menu__role {
  color: var(--text-muted);
  font-size: var(--text-xs);
  text-transform: capitalize;
}

.user-menu__dropdown {
  position: absolute;
  top: calc(100% + 4px);
  right: var(--space-4);
  min-width: 200px;
  padding: var(--space-2) 0;
  border: 1px solid var(--border);
  border-radius: var(--radius);
  background: var(--surface);
  box-shadow: var(--shadow-lg);
  animation: drop-in 120ms ease;
}

.user-menu__header {
  padding: var(--space-2) var(--space-4);
  color: var(--text-muted);
  font-size: var(--text-xs);
  font-weight: 700;
  letter-spacing: 0.04em;
  text-transform: uppercase;
}

.user-menu__item {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  width: 100%;
  padding: var(--space-2) var(--space-4);
  border: 0;
  background: transparent;
  color: var(--text);
  font-size: var(--text-sm);
  text-align: left;
  cursor: pointer;
}

.user-menu__item:hover {
  background: var(--surface-hover);
  color: var(--text-strong);
}

@keyframes drop-in {
  from { opacity: 0; transform: translateY(-4px); }
  to   { opacity: 1; transform: translateY(0); }
}

/* 6. Page header ================================================================================= */
.page {
  width: 100%;
  max-width: var(--content-max);
  margin: 0 auto;
  padding: var(--space-6);
}

.page__header {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-4);
  margin-bottom: var(--space-6);
}

.page__title {
  color: var(--text-strong);
  font-size: var(--text-xl);
  font-weight: 700;
}

.page__subtitle {
  margin-top: 2px;
  color: var(--text-muted);
  font-size: var(--text-sm);
}

.page__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-2);
}

.date-chip {
  display: inline-flex;
  align-items: stretch;
  height: 40px;
  border-radius: var(--radius-sm);
  overflow: hidden;
}

.date-chip__value {
  display: flex;
  align-items: center;
  padding: 0 var(--space-5);
  background: var(--surface-2);
  color: var(--text-strong);
  font-size: var(--text-sm);
  font-weight: 600;
  white-space: nowrap;
}

.date-chip__icon {
  display: grid;
  place-items: center;
  width: 44px;
  background: var(--primary);
  color: var(--primary-contrast);
}

/* 7. Cards & KPI cards =========================================================================== */
.card,
.panel {
  display: flex;
  flex-direction: column;
  min-width: 0;
  border: 0;
  border-radius: var(--radius);
  background: var(--surface);
  box-shadow: var(--shadow-card);
}

.panel__header {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-3);
  padding: var(--space-6) var(--space-6) 0;
}

.panel__title {
  color: var(--text-strong);
  font-size: 0.95rem;
  font-weight: 700;
  letter-spacing: 0.02em;
  text-transform: uppercase;
}

.panel__subtitle {
  color: var(--text-muted);
  font-size: var(--text-xs);
}

.panel__body {
  flex: 1;
  padding: var(--space-5) var(--space-6) var(--space-6);
}

.panel__body--flush {
  padding: var(--space-4) 0 0;
}

.panel__footer {
  padding: var(--space-3) var(--space-6);
  border-top: 1px solid var(--border);
  font-size: var(--text-sm);
}

.kpi-stack {
  display: grid;
  gap: var(--space-6);
}

.kpi-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: var(--space-6);
  margin-bottom: var(--space-6);
}

.kpi-card {
  position: relative;
  padding: var(--space-6) var(--space-8) var(--space-6) var(--space-6);
  border-radius: var(--radius);
  background: var(--surface);
  box-shadow: var(--shadow-card);
}

.kpi-card__icon {
  position: absolute;
  top: var(--space-6);
  right: var(--space-6);
  display: grid;
  place-items: center;
  width: 48px;
  height: 48px;
  border-radius: var(--radius);
}

.kpi-card__icon--blue  { background: var(--primary-soft); color: var(--primary); }
.kpi-card__icon--green { background: var(--success-soft); color: var(--success-text); }
.kpi-card__icon--amber { background: var(--warning-soft); color: var(--warning-text); }
.kpi-card__icon--rose  { background: var(--danger-soft);  color: var(--danger-text); }
.kpi-card__icon--plain { background: transparent;          color: var(--text-subtle); }

.kpi-card__body {
  min-width: 0;
  padding-right: 56px;
}

.kpi-card__label {
  color: var(--text);
  font-size: var(--text-sm);
  font-weight: 700;
  letter-spacing: 0.02em;
  text-transform: uppercase;
}

.kpi-card__value {
  margin: var(--space-3) 0 var(--space-2);
  color: var(--text-strong);
  font-size: var(--text-2xl);
  font-weight: 700;
  line-height: 1.15;
  font-variant-numeric: tabular-nums;
  overflow-wrap: anywhere;
}

.kpi-card__footer {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-3);
  color: var(--text-muted);
  font-size: var(--text-sm);
}

.kpi-card__hint {
  color: var(--text-muted);
}

.trend {
  display: inline-flex;
  align-items: center;
  gap: 2px;
  font-weight: 600;
  white-space: nowrap;
}

.trend--up      { color: var(--success-text); }
.trend--down    { color: var(--danger-text); }
.trend--neutral { color: var(--text-muted); }

.progress {
  height: 6px;
  margin-top: var(--space-3);
  border-radius: 999px;
  background: var(--surface-2);
  overflow: hidden;
}

.progress__bar {
  height: 100%;
  border-radius: inherit;
  background: var(--success);
  transition: width 400ms ease;
}

/* 8. Grid, tables, lists ========================================================================= */
.analytics-grid {
  display: grid;
  grid-template-columns: minmax(300px, 5fr) minmax(0, 12fr);
  gap: var(--space-6);
  margin-bottom: var(--space-6);
}

.dashboard-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: var(--space-6);
  margin-bottom: var(--space-6);
}

.panel--span-2 {
  grid-column: span 2;
}

.panel--span-3 {
  grid-column: 1 / -1;
}

.table-wrap {
  width: 100%;
  overflow-x: auto;
}

.table {
  width: 100%;
  border-collapse: collapse;
  font-size: var(--text-sm);
}

.table th {
  padding: 12px var(--space-6);
  background: var(--surface-2);
  color: var(--text-strong);
  font-size: var(--text-xs);
  font-weight: 700;
  letter-spacing: 0.03em;
  text-align: left;
  text-transform: uppercase;
  white-space: nowrap;
}

.table td {
  padding: 14px var(--space-6);
  border-top: 1px solid var(--border);
  vertical-align: middle;
}

.table tbody tr:first-child td {
  border-top: 0;
}

.table tbody tr {
  transition: background var(--transition);
}

.table tbody tr:hover td {
  background: var(--surface-hover);
}

.table__row--link {
  cursor: pointer;
}

.table__num {
  text-align: right;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.table th.table__num {
  text-align: right;
}

.table__muted {
  color: var(--text-muted);
}

.table__strong {
  color: var(--text-strong);
  font-weight: 700;
}

.table__mono {
  font-family: var(--font-mono);
  font-size: var(--text-xs);
  white-space: nowrap;
}

.table__empty {
  padding: var(--space-8) var(--space-6);
  color: var(--text-muted);
  text-align: center;
}

.person {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  white-space: nowrap;
}

.person__avatar {
  display: grid;
  flex-shrink: 0;
  place-items: center;
  width: 36px;
  height: 36px;
  border-radius: 50%;
  background: var(--primary-soft);
  color: var(--primary);
  font-size: var(--text-xs);
  font-weight: 700;
}

.list {
  margin: 0;
  padding: 0;
  list-style: none;
}

.list__item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-3);
  padding: 14px var(--space-6);
  border-top: 1px solid var(--border);
}

.list__item:first-child {
  border-top: 0;
}

.list__primary {
  color: var(--text-strong);
  font-size: var(--text-sm);
  font-weight: 700;
}

.list__secondary {
  color: var(--text-muted);
  font-size: var(--text-xs);
}

.detail-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--space-5) var(--space-6);
  margin: 0;
}

.detail-grid dt {
  color: var(--text-muted);
  font-size: var(--text-xs);
  font-weight: 700;
  letter-spacing: 0.04em;
  text-transform: uppercase;
}

.detail-grid dd {
  margin: var(--space-1) 0 0;
  color: var(--text-strong);
  font-size: var(--text-sm);
  overflow-wrap: anywhere;
}

/* 9. Badges ====================================================================================== */
.badge {
  display: inline-flex;
  align-items: center;
  padding: 3px 10px;
  border-radius: var(--radius-sm);
  font-size: 0.72rem;
  font-weight: 700;
  line-height: 1.4;
  text-transform: capitalize;
  white-space: nowrap;
}

.badge--active,
.badge--completed,
.badge--paid      { background: var(--success-soft); color: var(--success-text); }
.badge--pending,
.badge--partial   { background: var(--warning-soft); color: var(--warning-text); }
.badge--scheduled { background: var(--info-soft);    color: var(--info-text); }
.badge--unpaid,
.badge--cancelled,
.badge--no_show   { background: var(--danger-soft);  color: var(--danger-text); }
.badge--inactive,
.badge--archived,
.badge--void      { background: var(--neutral-soft); color: var(--neutral-text); }

/* 10. Buttons & segmented tabs =================================================================== */
.btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: var(--space-2);
  min-height: 38px;
  padding: 0 18px;
  border: 1px solid transparent;
  border-radius: var(--radius-sm);
  font-size: var(--text-sm);
  font-weight: 600;
  line-height: 1;
  white-space: nowrap;
  cursor: pointer;
  transition: background var(--transition), border-color var(--transition), color var(--transition),
    box-shadow var(--transition);
}

.btn:disabled {
  opacity: 0.6;
  cursor: not-allowed;
}

.btn--primary {
  background: var(--primary);
  box-shadow: var(--primary-shadow);
  color: var(--primary-contrast);
}

.btn--primary:hover:not(:disabled) {
  background: var(--primary-hover);
  color: var(--primary-contrast);
}

.btn--secondary {
  background: var(--surface);
  border-color: var(--border-strong);
  color: var(--text-strong);
}

.btn--secondary:hover:not(:disabled) {
  background: var(--surface-hover);
}

.btn--ghost {
  background: transparent;
  color: var(--text);
}

.btn--ghost:hover:not(:disabled) {
  background: var(--surface-hover);
  color: var(--text-strong);
}

.btn--link {
  min-height: auto;
  padding: 0;
  background: transparent;
  color: var(--primary);
  font-weight: 700;
}

.btn--danger {
  background: var(--danger);
  color: #ffffff;
}

.btn--sm {
  min-height: 30px;
  padding: 0 var(--space-3);
  font-size: var(--text-xs);
}

.btn--icon {
  width: 40px;
  min-height: 40px;
  padding: 0;
}

.btn--block {
  width: 100%;
}

.spin {
  animation: spin 0.8s linear infinite;
}

.segmented {
  display: inline-flex;
  gap: var(--space-1);
}

.segmented__btn {
  padding: 4px 12px;
  border: 0;
  border-radius: var(--radius-sm);
  background: transparent;
  color: var(--text-muted);
  font-size: var(--text-sm);
  font-weight: 600;
  cursor: pointer;
}

.segmented__btn:hover {
  color: var(--text-strong);
}

.segmented__btn--active,
.segmented__btn--active:hover {
  background: var(--primary-soft);
  color: var(--primary);
}

/* 11. Forms & toolbar ============================================================================ */
.toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-3);
  margin-bottom: var(--space-5);
}

.toolbar__search {
  position: relative;
  flex: 1 1 260px;
  max-width: 420px;
}

.toolbar__search svg {
  position: absolute;
  top: 50%;
  left: 12px;
  color: var(--text-muted);
  transform: translateY(-50%);
  pointer-events: none;
}

.toolbar__search .input {
  padding-left: 38px;
}

.input,
.select,
.textarea {
  width: 100%;
  min-height: 40px;
  padding: 8px 14px;
  border: 1px solid var(--border-strong);
  border-radius: var(--radius-sm);
  background: var(--surface);
  color: var(--text-strong);
  font-size: var(--text-sm);
  transition: border-color var(--transition), box-shadow var(--transition);
}

.input::placeholder,
.textarea::placeholder {
  color: var(--text-muted);
}

.select {
  width: auto;
  min-width: 170px;
}

.textarea {
  min-height: 84px;
  resize: vertical;
}

.input:focus,
.select:focus,
.textarea:focus {
  border-color: var(--primary);
  box-shadow: var(--focus-ring);
}

.input[aria-invalid="true"],
.select[aria-invalid="true"],
.textarea[aria-invalid="true"] {
  border-color: var(--danger);
}

.field {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.field__label {
  color: var(--text-strong);
  font-size: var(--text-sm);
  font-weight: 700;
}

.field__required {
  color: var(--danger);
}

.field__hint {
  color: var(--text-muted);
  font-size: var(--text-xs);
}

.field__error {
  color: var(--danger-text);
  font-size: var(--text-xs);
  font-weight: 600;
}

.field .select {
  width: 100%;
}

.form-grid {
  display: grid;
  gap: var(--space-4);
}

.form-grid--2 {
  grid-template-columns: repeat(2, minmax(0, 1fr));
}

.form-grid__full {
  grid-column: 1 / -1;
}

.form-actions {
  display: flex;
  justify-content: flex-end;
  gap: var(--space-2);
  margin-top: var(--space-6);
}

/* 12. Alerts & states ============================================================================ */
.alert {
  display: flex;
  align-items: flex-start;
  gap: var(--space-3);
  padding: 14px var(--space-5);
  border: 1px solid transparent;
  border-radius: var(--radius-sm);
  font-size: var(--text-sm);
}

.alert svg {
  flex-shrink: 0;
  margin-top: 2px;
}

.alert__text {
  flex: 1;
}

.alert__close {
  display: grid;
  flex-shrink: 0;
  place-items: center;
  margin: -2px -6px -2px 0;
  padding: 2px;
  border: 0;
  background: transparent;
  color: inherit;
  opacity: 0.7;
  cursor: pointer;
}

.alert__close:hover {
  opacity: 1;
}

.alert--warning { background: var(--alert-warning-bg); border-color: var(--alert-warning-border); color: var(--alert-warning-text); }
.alert--error   { background: var(--danger-soft);  border-color: color-mix(in srgb, var(--danger) 30%, transparent);  color: var(--danger-text); }
.alert--info    { background: var(--info-soft);    border-color: color-mix(in srgb, var(--info) 30%, transparent);    color: var(--info-text); }
.alert--success { background: var(--success-soft); border-color: color-mix(in srgb, var(--success) 30%, transparent); color: var(--success-text); }

.state {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: var(--space-3);
  min-height: 180px;
  padding: var(--space-8) var(--space-5);
  color: var(--text-muted);
  font-size: var(--text-sm);
  text-align: center;
}

.state--error {
  color: var(--danger-text);
}

.spinner {
  width: 26px;
  height: 26px;
  border: 3px solid var(--primary-soft);
  border-top-color: var(--primary);
  border-radius: 50%;
  animation: spin 0.8s linear infinite;
}

.skeleton {
  display: block;
  height: 1em;
  border-radius: var(--radius-sm);
  background: linear-gradient(90deg, var(--surface-2) 25%, var(--surface-hover) 50%, var(--surface-2) 75%);
  background-size: 200% 100%;
  animation: shimmer 1.2s ease-in-out infinite;
}

@keyframes spin {
  to { transform: rotate(360deg); }
}

@keyframes shimmer {
  from { background-position: 200% 0; }
  to   { background-position: -200% 0; }
}

/* 13. Modal ====================================================================================== */
.modal-backdrop {
  position: fixed;
  inset: 0;
  z-index: 100;
  display: grid;
  place-items: center;
  padding: var(--space-4);
  background: rgba(49, 58, 70, 0.55);
  animation: fade-in 120ms ease;
}

.modal {
  width: 100%;
  max-width: 680px;
  max-height: calc(100vh - 32px);
  overflow-y: auto;
  border-radius: var(--radius);
  background: var(--surface);
  box-shadow: var(--shadow-lg);
}

.modal--sm {
  max-width: 460px;
}

.modal__header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-3);
  padding: var(--space-4) var(--space-6);
  border-bottom: 1px solid var(--border);
}

.modal__title {
  color: var(--text-strong);
  font-size: var(--text-lg);
  font-weight: 700;
}

.modal__body {
  padding: var(--space-6);
}

@keyframes fade-in {
  from { opacity: 0; }
  to   { opacity: 1; }
}

/* 14. Login page ================================================================================= */
.login-page {
  display: grid;
  place-items: center;
  min-height: 100vh;
  padding: var(--space-4);
  background:
    radial-gradient(circle at 10% 10%, rgba(114, 124, 245, 0.18), transparent 40%),
    radial-gradient(circle at 90% 90%, rgba(10, 207, 151, 0.14), transparent 40%),
    var(--bg);
}

.login-card {
  width: 100%;
  max-width: 440px;
  border-radius: var(--radius-lg);
  background: var(--surface);
  box-shadow: var(--shadow-lg);
  overflow: hidden;
}

.login-card__header {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 10px;
  padding: 28px var(--space-6);
  background: var(--sidebar-bg);
  color: #ffffff;
  font-size: 1.35rem;
  font-weight: 800;
  letter-spacing: 0.06em;
  text-transform: uppercase;
}

.login-card__body {
  padding: var(--space-8);
}

.login-card__title {
  color: var(--text-strong);
  font-size: var(--text-xl);
  font-weight: 700;
  text-align: center;
}

.login-card__subtitle {
  margin: var(--space-2) 0 var(--space-6);
  color: var(--text-muted);
  font-size: var(--text-sm);
  text-align: center;
}

.login-card form {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}

.login-card__footer {
  padding: var(--space-4) var(--space-8);
  border-top: 1px solid var(--border);
  color: var(--text-muted);
  font-size: var(--text-xs);
  text-align: center;
}

/* 15. Charts (Recharts overrides) ================================================================ */
.chart {
  width: 100%;
  height: 320px;
}

.chart--tall {
  height: 360px;
}

.chart .recharts-cartesian-grid line {
  stroke: var(--chart-grid);
  stroke-dasharray: 4 4;
}

.chart .recharts-cartesian-axis-line,
.chart .recharts-cartesian-axis-tick-line {
  stroke: transparent;
}

.chart .recharts-cartesian-axis-tick-value {
  fill: var(--text-muted);
  font-size: 12px;
}

.chart .recharts-label {
  fill: var(--text-muted);
}

.chart .area-main .recharts-area-curve {
  stroke: var(--chart-area);
  stroke-width: 3px;
}

.chart .area-main .recharts-area-area {
  fill: url(#medcare-area-gradient);
}

.chart .area-gradient-top {
  stop-color: var(--chart-area);
  stop-opacity: 0.32;
}

.chart .area-gradient-bottom {
  stop-color: var(--chart-area);
  stop-opacity: 0;
}

.chart .area-main .recharts-active-dot circle {
  fill: var(--chart-area);
  stroke: var(--surface);
}

.chart .bar-billed .recharts-rectangle,
.chart .bar-main .recharts-rectangle {
  fill: var(--chart-bar);
}

.chart .bar-collected .recharts-rectangle {
  fill: var(--chart-bar-2);
}

.chart .recharts-tooltip-cursor {
  fill: var(--surface-hover);
  stroke: var(--border-strong);
}

.chart .recharts-default-tooltip {
  border: 0 !important;
  border-radius: var(--radius) !important;
  background: var(--surface) !important;
  box-shadow: var(--shadow-lg);
  color: var(--text-strong);
  font-size: var(--text-sm);
}

.chart .recharts-tooltip-label {
  color: var(--text-strong);
  font-weight: 700;
}

.chart-legend {
  display: flex;
  gap: var(--space-4);
  color: var(--text-muted);
  font-size: var(--text-xs);
}

.chart-legend__item {
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.chart-legend__swatch {
  width: 10px;
  height: 10px;
  border-radius: 3px;
}

.chart-legend__swatch--1 { background: var(--chart-bar); }
.chart-legend__swatch--2 { background: var(--chart-bar-2); }

.chart-summary {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
  margin-bottom: var(--space-2);
}

.chart-summary__label {
  color: var(--text-muted);
  font-size: var(--text-xs);
  font-weight: 700;
  letter-spacing: 0.04em;
  text-transform: uppercase;
}

.chart-summary__value {
  color: var(--text-strong);
  font-size: var(--text-lg);
  font-weight: 700;
}

/* 16. Utilities & responsive ===================================================================== */
.muted        { color: var(--text-muted); }
.text-right   { text-align: right; }
.text-danger  { color: var(--danger-text); }
.text-success { color: var(--success-text); }
.nowrap       { white-space: nowrap; }
.stack        { display: flex; flex-direction: column; gap: var(--space-4); }
.row          { display: flex; align-items: center; gap: var(--space-2); }

.visually-hidden {
  position: absolute;
  width: 1px;
  height: 1px;
  margin: -1px;
  padding: 0;
  overflow: hidden;
  clip: rect(0, 0, 0, 0);
  white-space: nowrap;
  border: 0;
}

@media (max-width: 1280px) {
  .analytics-grid {
    grid-template-columns: minmax(0, 1fr);
  }

  .kpi-stack {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }

  .topbar__clock {
    display: none;
  }
}

@media (max-width: 1100px) {
  .dashboard-grid {
    grid-template-columns: minmax(0, 1fr);
  }

  .panel--span-2 {
    grid-column: auto;
  }
}

@media (max-width: 900px) {
  .app-shell,
  .app-shell--collapsed {
    grid-template-columns: minmax(0, 1fr);
  }

  .sidebar {
    position: fixed;
    inset: 0 auto 0 0;
    width: var(--sidebar-width);
    transform: translateX(-100%);
    transition: transform 200ms ease;
  }

  /* On phones the menu always shows labels, even if "collapsed" was chosen on desktop. */
  .app-shell--collapsed .sidebar__brand-text,
  .app-shell--collapsed .sidebar__label,
  .app-shell--collapsed .sidebar__section-label {
    display: revert;
  }

  .app-shell--collapsed .sidebar__badge {
    display: inline-block;
  }

  .app-shell--collapsed .sidebar__link {
    justify-content: flex-start;
    padding: 11px 26px;
  }

  .sidebar--open {
    transform: translateX(0);
    box-shadow: var(--shadow-lg);
  }

  .sidebar-backdrop--visible {
    position: fixed;
    inset: 0;
    z-index: 35;
    display: block;
    background: rgba(49, 58, 70, 0.5);
  }

  .topbar {
    gap: var(--space-2);
    padding-left: var(--space-3);
  }

  .topbar__search {
    display: none;
  }

  .topbar__fullscreen {
    display: none;
  }

  .user-menu__trigger {
    padding: 0 var(--space-4);
  }

  .page {
    padding: var(--space-4);
  }

  .kpi-stack,
  .kpi-grid {
    grid-template-columns: minmax(0, 1fr);
    gap: var(--space-4);
  }

  .analytics-grid,
  .dashboard-grid {
    gap: var(--space-4);
  }
}

@media (max-width: 600px) {
  .form-grid--2,
  .detail-grid {
    grid-template-columns: minmax(0, 1fr);
  }

  .user-menu__text {
    display: none;
  }

  .toolbar__search {
    max-width: none;
  }

  .select {
    flex: 1 1 140px;
  }

  .table th,
  .table td {
    padding-right: var(--space-3);
    padding-left: var(--space-3);
  }

  .panel__header {
    padding: var(--space-4) var(--space-4) 0;
  }

  .panel__body {
    padding: var(--space-4);
  }

  .list__item {
    padding-right: var(--space-4);
    padding-left: var(--space-4);
  }

  .kpi-card__value {
    font-size: 1.6rem;
  }
}

@media (prefers-reduced-motion: reduce) {
  *,
  *::before,
  *::after {
    animation-duration: 1ms !important;
    transition-duration: 1ms !important;
  }
}
```
