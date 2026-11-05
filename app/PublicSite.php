<?php
declare(strict_types=1);

/**
 * The public pages (book a court, order coffee, track, customer portal, payment gateway callback).
 *
 *   - The company comes from ?c=<company id> when several companies run on this installation, otherwise the only one.
 *   - Requests act as nobody (Auth::anonymous), even when a staff member is signed in on the same browser.
 *   - A customer signs in with an account of mb_customer_accounts (email and password); the session keeps one
 *     customer per company.
 *   - Submissions are throttled per session (a few a minute) to keep scripts from filling the schedule.
 */
final class PublicSite
{
    private static ?int $companyId = null;

    public static function boot(): void
    {
        if (Master::enabled()) {
            $cid = (int)($_GET['c'] ?? $_POST['c'] ?? 0) ?: (int)Master::primaryCompanyId();
            $co = $cid ? Master::company($cid) : null;
            if (!$co || $co['status'] !== 'active' || (string)$co['db_name'] === '') {
                http_response_code(404);
                exit('This page is not available.');
            }
            Tenant::use($co);
            self::$companyId = (int)$co['id'];
        }
        Auth::anonymous();
        if (!MB::ready()) {
            http_response_code(503);
            exit('Online services are not set up yet.');
        }
    }

    /** Link to a public page of this company */
    public static function url(string $page, array $params = []): string
    {
        if (self::$companyId && Master::enabled() && self::$companyId !== (int)Master::primaryCompanyId()) {
            $params = ['c' => self::$companyId] + $params;
        }
        return base_url() . '/' . $page . ($params ? '?' . http_build_query($params) : '');
    }

    private static function key(): string
    {
        return 'portal_' . (self::$companyId ?? 0);
    }

    /** The signed-in customer (row of customers + account), or null */
    public static function customer(): ?array
    {
        $cid = (int)($_SESSION[self::key()] ?? 0);
        if (!$cid) {
            return null;
        }
        $c = DB::row("SELECT c.*, a.email AS login_email, a.id AS account_id FROM customers c JOIN mb_customer_accounts a ON a.customer_id = c.id AND a.status = 'active' WHERE c.id = :id", ['id' => $cid]);
        if (!$c) {
            unset($_SESSION[self::key()]);
        }
        return $c ?: null;
    }

    public static function login(string $email, string $password): void
    {
        $a = DB::row('SELECT * FROM mb_customer_accounts WHERE email = :e', ['e' => strtolower(trim($email))]);
        if ($a && $a['locked_until'] && strtotime($a['locked_until']) > time()) {
            fail('Too many tries. Please wait 15 minutes and try again.');
        }
        if (!$a || $a['status'] !== 'active' || !password_verify($password, (string)$a['password_hash'])) {
            if ($a) {
                $n = (int)$a['failed_attempts'] + 1;
                DB::update('mb_customer_accounts', ['failed_attempts' => $n, 'locked_until' => $n >= 5 ? date('Y-m-d H:i:s', time() + 900) : null], 'id = :id', ['id' => $a['id']]);
            }
            fail('The email or password is not correct.');
        }
        if (password_needs_rehash((string)$a['password_hash'], PASSWORD_DEFAULT)) {
            DB::update('mb_customer_accounts', ['password_hash' => password_hash($password, PASSWORD_DEFAULT)], 'id = :id', ['id' => $a['id']]);
        }
        DB::update('mb_customer_accounts', ['failed_attempts' => 0, 'locked_until' => null, 'last_login_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $a['id']]);
        session_regenerate_id(true);
        $_SESSION[self::key()] = (int)$a['customer_id'];
    }

    public static function register(string $name, string $mobile, string $email, string $password): void
    {
        $email = strtolower(trim($email));
        if (trim($name) === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            fail('Enter your name and a valid email address.');
        }
        if (strlen($password) < 8 || !preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
            fail('Use a password of at least 8 characters with letters and numbers.');
        }
        if (DB::value('SELECT id FROM mb_customer_accounts WHERE email = :e', ['e' => $email])) {
            fail('An account with this email already exists. Sign in instead.');
        }
        DB::tx(function () use ($name, $mobile, $email, $password) {
            $cid = MB::findOrCreateCustomer(trim($name), preg_replace('/[^0-9+]/', '', $mobile), $email);
            if (DB::value('SELECT id FROM mb_customer_accounts WHERE customer_id = :c', ['c' => $cid])) {
                fail('This mobile number already has an online account. Sign in with its email.');
            }
            DB::insert('mb_customer_accounts', ['customer_id' => $cid, 'email' => $email, 'password_hash' => password_hash($password, PASSWORD_DEFAULT), 'status' => 'active']);
            DB::run('UPDATE mb_customer_profiles SET consent_marketing = :m WHERE customer_id = :c', ['m' => !empty($_POST['consent']) ? 1 : 0, 'c' => $cid]);
            $_SESSION[self::key()] = $cid;
        });
        session_regenerate_id(true);
    }

    public static function logout(): void
    {
        unset($_SESSION[self::key()]);
    }

    /** The customer of a public form: the signed-in one, or found / made from the name, mobile and email typed */
    public static function formCustomer(): int
    {
        if ($c = self::customer()) {
            return (int)$c['id'];
        }
        $name = trim((string)p('name'));
        $mobile = preg_replace('/[^0-9+]/', '', (string)p('mobile'));
        if ($name === '' || strlen($mobile) < 10) {
            fail('Enter your name and mobile number.');
        }
        $email = trim((string)p('email'));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            fail('Check the email address.');
        }
        return MB::findOrCreateCustomer($name, $mobile, $email);
    }

    /** At most $max submissions of one kind per 10 minutes from one browser session */
    public static function throttle(string $kind, int $max = 5): void
    {
        $k = 'pub_rate_' . $kind;
        $now = time();
        $_SESSION[$k] = array_values(array_filter((array)($_SESSION[$k] ?? []), fn($t) => $t > $now - 600));
        if (count($_SESSION[$k]) >= $max) {
            fail('Too many requests from this device. Please wait a few minutes.');
        }
        $_SESSION[$k][] = $now;
    }

    /** E-wallet and bank methods offered online: [id => row] */
    public static function onlineMethods(): array
    {
        $out = [];
        foreach (DB::all("SELECT * FROM payment_methods WHERE is_active = 1 AND method_type IN ('ewallet','bank_transfer') ORDER BY id") as $m) {
            $out[(int)$m['id']] = $m;
        }
        return $out;
    }
}
