<?php

declare(strict_types=1);

/**
 * MedCare CRM - API gateway route table.
 *
 * Every API endpoint is declared here and nowhere else. routes/api.php matches the request
 * against this list and calls the named handler; public/api.php is the only web entry point
 * (Apache rewrites /api and /api/* to it - see docker/Dockerfile.php83).
 *
 * The endpoints mirror the existing pages in docs/architecture.md, which keep working unchanged:
 *
 *   public/index.php         -> /api/login, /api/me
 *   public/patients.php      -> /api/patients
 *   public/appointments.php  -> /api/appointments
 *   public/billing.php       -> /api/invoices
 *   public/reports.php       -> /api/reports/revenue
 *   public/health.php        -> /api/health
 *
 * Route fields
 *   method   HTTP method (GET or POST).
 *   path     Literal path; {name} segments match a positive integer id and are passed to the
 *            handler as $params['name'].
 *   handler  Function defined in routes/api.php.
 *   public   true  => no token required (only login and health).
 *            false => requires "Authorization: Bearer <JWT>" (config/jwt.php). The tenant and
 *                     user are taken from the verified token, never from the request.
 *
 * @return list<array{method: string, path: string, handler: string, public: bool}>
 */

return [
    // --- Public ------------------------------------------------------------------------------
    ['method' => 'GET',  'path' => '/api/health',                     'handler' => 'api_health',               'public' => true],
    ['method' => 'POST', 'path' => '/api/login',                      'handler' => 'api_login',                'public' => true],

    // --- Session / identity ------------------------------------------------------------------
    ['method' => 'GET',  'path' => '/api/me',                         'handler' => 'api_me',                   'public' => false],

    // --- Patients (public/patients.php, classes/PatientManager.php) ----------------------------
    ['method' => 'GET',  'path' => '/api/patients',                   'handler' => 'api_patients_index',       'public' => false],
    ['method' => 'POST', 'path' => '/api/patients',                   'handler' => 'api_patients_store',       'public' => false],
    ['method' => 'GET',  'path' => '/api/patients/{id}',              'handler' => 'api_patients_show',        'public' => false],

    // --- Appointments (public/appointments.php) ------------------------------------------------
    ['method' => 'GET',  'path' => '/api/appointments',               'handler' => 'api_appointments_index',   'public' => false],
    ['method' => 'POST', 'path' => '/api/appointments',               'handler' => 'api_appointments_store',   'public' => false],

    // --- Billing (public/billing.php, classes/BillingManager.php) ------------------------------
    ['method' => 'GET',  'path' => '/api/invoices',                   'handler' => 'api_invoices_index',       'public' => false],
    ['method' => 'POST', 'path' => '/api/invoices/preview-total',     'handler' => 'api_invoices_preview',     'public' => false],
    ['method' => 'POST', 'path' => '/api/invoices/{id}/payments',     'handler' => 'api_payments_store',       'public' => false],

    // --- Reports (public/reports.php) ----------------------------------------------------------
    ['method' => 'GET',  'path' => '/api/reports/revenue',            'handler' => 'api_reports_revenue',      'public' => false],
];
