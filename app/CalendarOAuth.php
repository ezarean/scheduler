<?php
declare(strict_types=1);

/**
 * "Connect with Google / Microsoft": start (POST, CSRF-protected) and callback (GET).
 * The state value is random, single-use, valid for 10 minutes and tied to the
 * signed-in user; PKCE ties the one-time code to this browser session.
 */
final class CalendarOAuth
{
    /** @param string $method 'google' | 'microsoft' */
    public static function handle(string $method): never
    {
        header('Referrer-Policy: no-referrer');
        header('Cache-Control: no-store');
        Auth::requireLogin();

        $svc  = CalendarAccounts::service($method);
        $name = CalendarAccounts::name($method);
        $back = 'admin/calendars.php';
        $uid  = (int) Auth::id();
        $slot = $method . '_oauth';

        if (is_post()) {
            Csrf::validate();
            if (!$svc::isConfigured()) {
                flash('error', Auth::isAdmin() ? "Add your {$name} Client ID and Secret in Settings first." : "{$name} sign-in is not set up yet. Please ask your Super Admin.");
                redirect($back);
            }
            $hint = '';
            if (($id = (int) input('account_id')) > 0) {
                $acc  = Database::fetch('SELECT * FROM calendar_accounts WHERE id = ? AND user_id = ? AND method = ?', [$id, $uid, $method]);
                $hint = $acc ? CalendarAccounts::email($acc) : '';
            }
            $state    = random_token(32);
            $verifier = random_token(48);
            $_SESSION[$slot] = ['state' => $state, 'verifier' => $verifier, 'user' => $uid, 'at' => time()];
            header('Location: ' . $svc::authUrl($state, $verifier, $hint), true, 303);
            exit;
        }

        // ---- callback ----
        $saved = $_SESSION[$slot] ?? null;
        unset($_SESSION[$slot]);   // single use, whatever happens next
        $state = input('state', '', 'get');
        $code  = is_string($_GET['code'] ?? null) ? $_GET['code'] : '';
        $error = input('error', '', 'get');

        if (!is_array($saved) || $state === '' || !hash_equals((string) $saved['state'], $state) || (int) $saved['user'] !== $uid || time() - (int) $saved['at'] > 600) {
            log_message('security', "{$name} OAuth state mismatch for user #{$uid}");
            flash('error', "The {$name} sign-in could not be verified or took too long. Please click \"Connect with {$name}\" again.");
            redirect($back);
        }
        if ($error !== '' || $code === '') {
            flash('warning', $svc::callbackError($error, input('error_description', '', 'get')));
            redirect($back);
        }

        try {
            $t    = $svc::exchangeCode($code, (string) $saved['verifier']);
            $data = [
                'access_token_enc' => encrypt_secret($t['access_token']),
                'token_expires_at' => gmdate('Y-m-d H:i:s', time() + $t['expires_in']),
            ];
            if ($t['refresh_token'] !== '') {
                $data['refresh_token_enc'] = encrypt_secret($t['refresh_token']);
            }
            $account = CalendarAccounts::find(CalendarAccounts::save($uid, $method, $t['email'], $data));
            if (decrypt_secret($account['refresh_token_enc']) === '') {
                throw new RuntimeException("{$name} did not allow long-term access. Remove this app in your {$name} account settings, then connect again.");
            }
            $n = CalendarAccounts::refreshCalendars($account);
            foreach (Database::fetchAll('SELECT * FROM external_calendars WHERE account_id = ? AND is_active = 1 LIMIT 6', [(int) $account['id']]) as $cal) {
                CalendarSync::sync($cal);
            }
            flash('success', "{$name} connected as {$t['email']}: {$n} calendar(s) found. Check below which ones block your time and where bookings go.");
        } catch (InvalidArgumentException | RuntimeException $e) {
            flash('error', $e->getMessage());
        }
        redirect($back);
    }
}
