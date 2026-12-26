<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';

// Logout only via POST + CSRF (a GET link could be triggered by other sites).
if (is_post()) {
    Csrf::validate();
    Auth::logout();
    start_secure_session();
    flash('success', 'You have been signed out.');
}
redirect('admin/login.php');
