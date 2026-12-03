<?php

declare(strict_types=1);

/**
 * MedCare CRM - Entry Point & Login / Dashboard (PHP 8.3)
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';

$error = '';

if (($_GET['action'] ?? '') === 'logout') {
    logout_user();
    header('Location: index.php');
    exit;
}

// Session left over from an expired / missing / tampered JWT: end it so the login form is shown.
// (This page is the only one reachable without a token.)
if (isset($_SESSION['user_id']) && !auth_check()) {
    logout_user();
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['username'])) {
    // Non-string input (missing field, or username[]=x) must not reach the string-typed
    // authenticate_user() signature, which would throw a TypeError under PHP 8.
    $username = is_string($_POST['username']) ? trim($_POST['username']) : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

    try {
        if (authenticate_user($username, $password)) {
            header('Location: patients.php');
            exit;
        }
        $error = 'Invalid clinic credentials.';
    } catch (RuntimeException) {
        // jwt_issue() refuses to sign without JWT_SECRET, or the DB circuit is open; the cause is
        // already in the error log (never shown to the user).
        $error = 'Sign-in is temporarily unavailable. Please contact your administrator.';
    }
}
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title><?php echo APP_NAME; ?> - Login</title>
</head>
<body>
    <h1><?php echo APP_NAME; ?> (v<?php echo APP_VERSION; ?>)</h1>
    <?php if ($error != ''): ?>
        <p style="color:red;"><?php echo htmlspecialchars($error); ?></p>
    <?php endif; ?>

    <?php if (auth_check()): ?>
        <p>Logged in as <strong><?php echo htmlspecialchars((string) ($_SESSION['full_name'] ?? '')); ?></strong> (Tenant #<?php echo current_tenant_id(); ?>)</p>
        <ul>
            <li><a href="patients.php">Patients Directory</a></li>
            <li><a href="appointments.php">Appointments</a></li>
            <li><a href="billing.php">Billing &amp; Invoices</a></li>
            <li><a href="reports.php">Clinic Reports</a></li>
            <li><a href="index.php?action=logout">Logout</a></li>
        </ul>
    <?php else: ?>
        <form method="post" action="index.php">
            <label>Username: <input type="text" name="username" value="admin_sunrise"></label><br>
            <label>Password: <input type="password" name="password" value="password123"></label><br>
            <button type="submit">Sign In</button>
        </form>
    <?php endif; ?>
</body>
</html>
