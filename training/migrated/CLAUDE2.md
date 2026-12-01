# MedCare CRM — Migration Reference (Documentation Only)

> **Note:** This file is for documentation purposes only. It summarises the legacy architecture and the
> target coding standards for the PHP 8.3 migration. It is not the active project instruction file —
> see `CLAUDE.md` for that.
>
> Sources: `docs/architecture.md`, `docs/coding-standards.md`

---

## 1. Overview

| Item | Legacy | Target (`migrated/`) |
|------|--------|----------------------|
| Version | `v5.7.2-legacy` | — |
| Runtime | PHP 5.6 | PHP 8.3 (`declare(strict_types=1);`) |
| Database | MySQL 5.7 via `mysql_*` | MySQL / MariaDB via **PDO** |
| Tenancy | `$_SESSION['tenant_id']` set at login | Explicit `int $tenantId` passed to every repository method |

MedCare CRM is a multi-tenant clinic management application. Each clinic is isolated by `tenant_id`.

---

## 2. Legacy Architecture

### 2.1 Entry Points (`public/`)

| File | Responsibility |
|------|----------------|
| `public/index.php` | Session login/logout and main menu |
| `public/patients.php` | Patient directory, search, inline patient creation |
| `public/appointments.php` | Appointment listing and scheduling |
| `public/billing.php` | Invoice list, total preview, payment recording |
| `public/reports.php` | Clinic revenue and doctor utilisation report, CSV export |

### 2.2 Core Layers

| File | Responsibility | Migration concern |
|------|----------------|-------------------|
| `config/config.php` | Global constants (`TAX_RATE`, DB credentials, `APP_VERSION`) | Move credentials out of source |
| `config/db.php` | Procedural `mysql_*` wrapper, global `$db_conn` | `mysql_*` removed in PHP 7 → replace with PDO |
| `includes/auth.php` | Session guard, `md5()` auth, `current_tenant_id()` | Replace `md5()` with `password_hash()` / `password_verify()` |
| `includes/helpers.php` | Sanitisation, `ereg`/`eregi` validation, invoice math, `mcrypt` note encryption, file logging | `ereg*` and `mcrypt` removed → `preg_match()`, OpenSSL/Sodium; redact PII in logs |
| `classes/PatientManager.php` | Patient search, lookup, creation | Tenant scoping, prepared statements |
| `classes/BillingManager.php` | Invoice listing, payment recording | Transactions for payment + invoice update |

---

## 3. Compliance & Security Boundaries

1. **Multi-tenant isolation** — Every query on `patients`, `appointments`, `invoices`, `payments`, and
   `audit_logs` must scope strictly to the authenticated `tenant_id`. Any `OR` condition must be wrapped
   in parentheses so it cannot escape the tenant filter.

   ```sql
   -- Wrong: OR escapes the tenant filter
   WHERE tenant_id = :tenant_id AND name LIKE :q OR email LIKE :q

   -- Right
   WHERE tenant_id = :tenant_id AND (name LIKE :q OR email LIKE :q)
   ```

2. **PCI DSS & PII** — Patient `national_id`, DOB, clinical notes, email, phone and payment card details
   must never be logged in plain text, nor pasted into external AI prompts, embeddings or chat logs.

3. **Database integrity** — Recording a payment (`payments` insert + `invoices` update) must be atomic.

---

## 4. Target Coding Standards (PHP 8.3)

### 4.1 Runtime
- PHP 8.3, with `declare(strict_types=1);` on newly extracted or refactored classes.

### 4.2 Database Access
- PDO with:
  - `PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION`
  - `PDO::ATTR_EMULATE_PREPARES => false`
- Parameterised queries only (`?` or named placeholders). Never interpolate variables into SQL.

### 4.3 Multi-Tenant Guard
- Every repository method accepts an explicit `int $tenantId` and enforces `tenant_id = :tenant_id`.

### 4.4 Transactions
- Multi-table writes run inside `beginTransaction()` / `commit()` / `rollBack()`.

```php
$pdo->beginTransaction();
try {
    // INSERT INTO payments ...  (scoped by tenant_id)
    // UPDATE invoices ...       (scoped by tenant_id)
    $pdo->commit();
} catch (\Throwable $e) {
    $pdo->rollBack();
    throw $e;
}
```

### 4.5 Security Replacements

| Legacy | Replacement |
|--------|-------------|
| `md5()` passwords | `password_hash()` / `password_verify()` |
| `ereg()` / `eregi()` | `preg_match()` |
| `mysql_*` | PDO |
| Raw payload logging | Redact `national_id`, `email`, `phone`, card data before logging |

### 4.6 Testing
- PHPUnit tests for every bug fix and refactored service.
- Test results are only reported from real CLI execution output.

### 4.7 Change Discipline
- Keep changes small and reviewable.
- Separate PHP 8 compatibility fixes from optional structural refactors.
