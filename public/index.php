<?php

declare(strict_types=1);

$healthPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$healthPath = rtrim($healthPath, '/') ?: '/';
$healthMethod = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($healthPath === '/health' && $healthMethod === 'GET') {
    http_response_code(200);
    header('Content-Type: application/json');
    echo '{"ok":true,"app":"Sala VIP GSM"}';
    exit;
}

if (PHP_SAPI === 'cli-server') {
    $staticFile = __DIR__ . $healthPath;
    if ($healthPath !== '/' && is_file($staticFile)) {
        return false;
    }
}

$root = dirname(__DIR__);
$autoload = $root . '/vendor/autoload.php';
if (is_file($autoload)) {
    require $autoload;
} else {
    spl_autoload_register(static function (string $class) use ($root): void {
        $prefix = 'SalaVipGsm\\';
        if (!str_starts_with($class, $prefix)) {
            return;
        }
        $file = $root . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    });
}
spl_autoload_register(static function (string $class) use ($root): void {
    $webauthn = 'lbuchs\\WebAuthn\\';
    if (!str_starts_with($class, $webauthn)) {
        return;
    }
    $file = $root . '/lib/WebAuthn/' . str_replace('\\', '/', substr($class, strlen($webauthn))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

use SalaVipGsm\AccountGate;
use SalaVipGsm\App;
use SalaVipGsm\CatalogOrders;
use SalaVipGsm\Database;
use SalaVipGsm\DhruClient;
use SalaVipGsm\Env;
use SalaVipGsm\PricingService;
use SalaVipGsm\SupplierClient;
use SalaVipGsm\Passkey;
use SalaVipGsm\WalletService;

App::boot($root);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$path = rtrim($path, '/') ?: '/';
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

if ($path === '/api/config' && $method === 'GET') {
    App::json(['ok' => true, 'config' => App::publicConfig()]);
}

if ($path === '/api/session' && $method === 'GET') {
    $user = App::user();
    if ($user) {
        $user['balance_brl'] = WalletService::balance((string) $user['email']);
    }
    App::json(['ok' => true, 'user' => $user, 'config' => App::publicConfig()]);
}

if ($path === '/api/auth/register' && $method === 'POST') {
    $body = App::body();
    if (trim((string) ($body['website'] ?? '')) !== '') {
        App::json([
            'ok' => true,
            'pending' => true,
            'message' => 'Conta criada. Aguarde a liberação do login.',
        ]);
    }
    if (AccountGate::tooManyAttempts('register', 5, 3600)) {
        App::json(['ok' => false, 'error' => 'Muitas tentativas de cadastro. Aguarde um pouco e tente de novo.'], 429);
    }
    AccountGate::hitAttempt('register', 3600);
    $name = trim((string) ($body['name'] ?? ''));
    $email = WalletService::normalize((string) ($body['email'] ?? ''));
    $password = (string) ($body['password'] ?? '');
    if (strlen($name) < 2 || !filter_var($email, FILTER_VALIDATE_EMAIL) || !AccountGate::passwordOk($password)) {
        App::json(['ok' => false, 'error' => 'Informe nome, e-mail válido e senha com pelo menos 8 caracteres, letras e números.'], 400);
    }
    $token = AccountGate::newToken();
    $expires = AccountGate::tokenExpiresAt();
    $existingStmt = Database::pdo()->prepare('SELECT id, password_hash, verified FROM users WHERE email = ?');
    $existingStmt->execute([$email]);
    $existing = $existingStmt->fetch();
    if ($existing) {
        if ((int) ($existing['verified'] ?? 1) === 1 || !password_verify($password, (string) $existing['password_hash'])) {
            App::json(['ok' => false, 'error' => 'E-mail já existe.'], 409);
        }
        Database::pdo()->prepare('UPDATE users SET name = ?, verify_token = ?, verify_expires = ? WHERE id = ? AND verified = 0')
            ->execute([$name, $token, $expires, (int) $existing['id']]);
    } else {
        try {
            $stmt = Database::pdo()->prepare(
                'INSERT INTO users (name, email, password_hash, role, verified, verify_token, verify_expires) VALUES (?, ?, ?, \'client\', 0, ?, ?)'
            );
            $stmt->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT), $token, $expires]);
        } catch (Throwable) {
            App::json(['ok' => false, 'error' => 'E-mail já existe.'], 409);
        }
    }
    WalletService::ensure($email);
    if (AccountGate::emailConfigured()) {
        $url = AccountGate::verifyUrl($token);
        if (!AccountGate::sendActivation($email, $name, $url)) {
            App::json(['ok' => false, 'error' => 'Conta criada, mas o e-mail de liberação não saiu. Tente de novo em instantes.'], 502);
        }
        App::json([
            'ok' => true,
            'pending' => true,
            'message' => 'Conta criada. Abra o e-mail e clique no link para liberar o login. O link vale por 45 minutos.',
        ]);
    }
    App::json([
        'ok' => true,
        'pending' => true,
        'confirm' => 'whatsapp',
        'whatsapp_url' => AccountGate::whatsappConfirmUrl($name, $email),
        'message' => 'Conta criada e bloqueada até a liberação. Envie seu e-mail no WhatsApp para o administrador aprovar o cadastro.',
    ]);
}

if ($path === '/auth/verify' && $method === 'GET') {
    $token = trim((string) ($_GET['token'] ?? ''));
    if ($token === '') {
        header('Location: /?login=link-invalido');
        exit;
    }
    $stmt = Database::pdo()->prepare('SELECT id, verify_expires FROM users WHERE verify_token = ? AND verified = 0');
    $stmt->execute([$token]);
    $row = $stmt->fetch();
    if (!$row) {
        header('Location: /?login=link-invalido');
        exit;
    }
    if (AccountGate::tokenExpired((string) ($row['verify_expires'] ?? ''))) {
        Database::pdo()->prepare('UPDATE users SET verify_token = \'\', verify_expires = \'\' WHERE id = ?')->execute([(int) $row['id']]);
        header('Location: /?login=link-expirado');
        exit;
    }
    Database::pdo()->prepare('UPDATE users SET verified = 1, verify_token = \'\', verify_expires = \'\' WHERE id = ? AND verify_token = ? AND verified = 0')
        ->execute([(int) $row['id'], $token]);
    $check = Database::pdo()->prepare('SELECT verified, verify_token FROM users WHERE id = ?');
    $check->execute([(int) $row['id']]);
    $after = $check->fetch();
    if (!$after || (int) $after['verified'] !== 1 || (string) $after['verify_token'] !== '') {
        header('Location: /?login=link-invalido');
        exit;
    }
    header('Location: /?login=liberado');
    exit;
}

if ($path === '/auth/google' && $method === 'GET') {
    if (!AccountGate::googleConfigured()) {
        header('Location: /?login=google-indisponivel');
        exit;
    }
    $state = AccountGate::newToken();
    $_SESSION['google_state'] = $state;
    header('Location: ' . AccountGate::googleStartUrl($state));
    exit;
}

if ($path === '/auth/google/callback' && $method === 'GET') {
    if (!AccountGate::googleConfigured()) {
        header('Location: /?login=google-indisponivel');
        exit;
    }
    $state = trim((string) ($_GET['state'] ?? ''));
    $code = trim((string) ($_GET['code'] ?? ''));
    $expected = (string) ($_SESSION['google_state'] ?? '');
    unset($_SESSION['google_state']);
    if ($code === '' || $expected === '' || !hash_equals($expected, $state)) {
        header('Location: /?login=google-falhou');
        exit;
    }
    $profile = AccountGate::googleProfile($code);
    if (!$profile) {
        header('Location: /?login=google-falhou');
        exit;
    }
    $stmt = Database::pdo()->prepare('SELECT * FROM users WHERE email = ?');
    $stmt->execute([$profile['email']]);
    $user = $stmt->fetch();
    if ($user) {
        $linked = trim((string) ($user['google_sub'] ?? ''));
        if ($linked !== '' && !hash_equals($linked, $profile['sub'])) {
            header('Location: /?login=google-falhou');
            exit;
        }
        Database::pdo()->prepare('UPDATE users SET verified = 1, verify_token = \'\', verify_expires = \'\', google_sub = ? WHERE id = ?')
            ->execute([$profile['sub'], (int) $user['id']]);
        $userId = (int) $user['id'];
        $name = (string) $user['name'];
        $role = (string) $user['role'];
    } else {
        $stmt = Database::pdo()->prepare(
            'INSERT INTO users (name, email, password_hash, role, verified, verify_token, verify_expires, google_sub) VALUES (?, ?, ?, \'client\', 1, \'\', \'\', ?)'
        );
        $stmt->execute([$profile['name'], $profile['email'], password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT), $profile['sub']]);
        $userId = Database::lastInsertId('users');
        $name = $profile['name'];
        $role = 'client';
    }
    WalletService::ensure($profile['email']);
    session_regenerate_id(true);
    $_SESSION['user'] = ['id' => $userId, 'name' => $name, 'email' => $profile['email'], 'role' => $role];
    header('Location: /');
    exit;
}

if ($path === '/api/auth/login' && $method === 'POST') {
    if (AccountGate::tooManyAttempts('login', 10, 900)) {
        App::json(['ok' => false, 'error' => 'Muitas tentativas de login. Aguarde alguns minutos.'], 429);
    }
    AccountGate::hitAttempt('login', 900);
    $body = App::body();
    $email = WalletService::normalize((string) ($body['email'] ?? ''));
    $password = trim((string) ($body['password'] ?? ''));
    $adminPass = Env::get('ADMIN_PASS');
    $isAdminLogin = App::sameSecret('admin', $email) || App::sameSecret('admin@salavipgsm.local', $email);
    if ($isAdminLogin && App::sameSecret($adminPass, $password)) {
        session_regenerate_id(true);
        $_SESSION['user'] = ['id' => 0, 'name' => 'Admin Sala VIP', 'email' => 'admin@salavipgsm.local', 'role' => 'admin'];
        WalletService::ensure('admin@salavipgsm.local');
        App::json(['ok' => true, 'user' => $_SESSION['user']]);
    }
    $stmt = Database::pdo()->prepare('SELECT * FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $user = $stmt->fetch();
    if (!$user || !password_verify($password, (string) $user['password_hash'])) {
        App::json(['ok' => false, 'error' => 'Credenciais inválidas.'], 401);
    }
    if ((int) ($user['verified'] ?? 1) !== 1) {
        App::json(['ok' => false, 'error' => 'Login ainda não liberado. Envie seu e-mail no WhatsApp e aguarde a aprovação do administrador.'], 403);
    }
    session_regenerate_id(true);
    $_SESSION['user'] = [
        'id' => (int) $user['id'],
        'name' => (string) $user['name'],
        'email' => (string) $user['email'],
        'role' => (string) $user['role'],
    ];
    WalletService::ensure((string) $user['email']);
    App::json(['ok' => true, 'user' => $_SESSION['user']]);
}

if ($path === '/api/auth/logout' && $method === 'POST') {
    $_SESSION = [];
    session_destroy();
    App::json(['ok' => true]);
}

if ($path === '/api/webauthn/register/options' && $method === 'POST') {
    $user = App::requireUser();
    if (($user['role'] ?? '') === 'admin' || (int) ($user['id'] ?? 0) <= 0) {
        App::json(['ok' => false, 'error' => 'A biometria fica disponível para a conta do cliente.'], 400);
    }
    try {
        $options = Passkey::createOptions($user);
        App::json(['ok' => true, 'publicKey' => $options['publicKey'] ?? $options]);
    } catch (Throwable $e) {
        App::json(['ok' => false, 'error' => $e->getMessage() ?: 'Não foi possível iniciar a biometria.'], 400);
    }
}

if ($path === '/api/webauthn/register/verify' && $method === 'POST') {
    $user = App::requireUser();
    try {
        Passkey::storeCredential($user, App::body());
        App::json(['ok' => true, 'message' => 'Biometria ou senha do aparelho ativada.']);
    } catch (Throwable $e) {
        App::json(['ok' => false, 'error' => $e->getMessage() ?: 'Não foi possível ativar a biometria.'], 400);
    }
}

if ($path === '/api/webauthn/login/options' && $method === 'POST') {
    try {
        $email = WalletService::normalize((string) (App::body()['email'] ?? ''));
        $options = Passkey::loginOptions($email);
        App::json(['ok' => true, 'publicKey' => $options['publicKey'] ?? $options]);
    } catch (Throwable $e) {
        App::json(['ok' => false, 'error' => $e->getMessage() ?: 'Não foi possível iniciar o login biométrico.'], 400);
    }
}

if ($path === '/api/webauthn/login/verify' && $method === 'POST') {
    try {
        $user = Passkey::login(App::body());
        session_regenerate_id(true);
        $_SESSION['user'] = [
            'id' => (int) $user['id'],
            'name' => (string) $user['name'],
            'email' => (string) $user['email'],
            'role' => (string) $user['role'],
        ];
        WalletService::ensure((string) $user['email']);
        App::json(['ok' => true, 'user' => $_SESSION['user']]);
    } catch (Throwable $e) {
        App::json(['ok' => false, 'error' => $e->getMessage() ?: 'Não foi possível entrar com a biometria.'], 401);
    }
}

if ($path === '/api/manual-tools' && $method === 'GET') {
    App::json(['ok' => true, 'tools' => App::manualTools()]);
}

if ($path === '/api/services' && $method === 'GET') {
    try {
        if (!SupplierClient::configured()) {
            $fx = PricingService::getUsdBrlRate();
            App::json([
                'ok' => true,
                'services' => [],
                'warning' => App::missingDhruMessage(),
                'fx_rate' => $fx['rate'],
                'fx_source' => $fx['source'],
            ]);
        }
        $supplier = DhruClient::defaultSupplier();
        if (!$supplier) {
            $fx = PricingService::getUsdBrlRate();
            App::json([
                'ok' => true,
                'services' => [],
                'warning' => App::missingDhruMessage(),
                'fx_rate' => $fx['rate'],
                'fx_source' => $fx['source'],
            ]);
        }
        $fx = PricingService::getUsdBrlRate();
        $margin = (float) ($supplier['margin_pct'] ?? PricingService::marginPct());
        $services = CatalogOrders::tag(SupplierClient::services($supplier, $margin, (float) $fx['rate']));
        if ($services === []) {
            App::json([
                'ok' => true,
                'services' => [],
                'warning' => App::catalogUserMessage('Fornecedor ativo, mas a API não retornou serviços.'),
                'fx_rate' => $fx['rate'],
                'fx_source' => $fx['source'],
            ]);
        }
        $admin = (App::user()['role'] ?? '') === 'admin';
        if (!$admin) {
            $services = array_map(static function (array $item): array {
                return [
                    'id' => $item['id'],
                    'name' => $item['name'],
                    'group' => $item['group'],
                    'time' => $item['time'],
                    'order_type' => $item['order_type'],
                    'order_label' => $item['order_label'],
                    'fulfillment' => $item['fulfillment'] ?? 'imei',
                    'input_kind' => $item['input_kind'] ?? 'imei',
                    'input_label' => $item['input_label'] ?? 'IMEI / Serial',
                    'action_label' => $item['action_label'] ?? 'Enviar Pedido',
                    'needs_input' => (bool) ($item['needs_input'] ?? true),
                    'price_brl' => $item['price_brl'],
                    'sell_brl' => $item['sell_brl'],
                ];
            }, $services);
        }
        $payload = [
            'ok' => true,
            'services' => $services,
            'fx_rate' => $fx['rate'],
            'fx_source' => $fx['source'],
        ];
        if ($admin) {
            $payload['margin_pct'] = $margin;
        }
        App::json($payload);
    } catch (Throwable $e) {
        App::json(['ok' => false, 'error' => App::catalogUserMessage(SupplierClient::redact($e->getMessage() ?: 'Falha ao consultar o fornecedor.'))], 502);
    }
}

if ($path === '/api/topups' && $method === 'POST') {
    $user = App::requireUser();
    $body = App::body();
    $userKey = WalletService::normalize((string) ($body['user_key'] ?? $user['email']));
    if (($user['role'] ?? '') !== 'admin' && $userKey !== WalletService::normalize((string) $user['email'])) {
        App::json(['ok' => false, 'error' => 'Informe o seu próprio usuário.'], 403);
    }
    try {
        $created = WalletService::createTopup(
            $userKey,
            (string) ($body['method'] ?? ''),
            (float) ($body['amount_brl'] ?? 0),
            (string) ($body['txid'] ?? '')
        );
        App::json(['ok' => true, 'topup' => $created, 'message' => 'Pagamento informado. Aguarde a aprovação.']);
    } catch (Throwable $e) {
        App::json(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}

if ($path === '/api/admin/pending-users' && $method === 'GET') {
    App::requireAdmin();
    $rows = Database::pdo()->query(
        "SELECT id, name, email, created_at FROM users WHERE verified = 0 AND role = 'client' ORDER BY id DESC LIMIT 100"
    )->fetchAll();
    App::json(['ok' => true, 'users' => $rows]);
}

if ($path === '/api/admin/users/approve' && $method === 'POST') {
    App::requireAdmin();
    $id = (int) (App::body()['id'] ?? 0);
    if ($id <= 0) {
        App::json(['ok' => false, 'error' => 'Informe o cadastro.'], 400);
    }
    Database::pdo()->prepare('UPDATE users SET verified = 1, verify_token = \'\', verify_expires = \'\' WHERE id = ? AND verified = 0 AND role = \'client\'')
        ->execute([$id]);
    App::json(['ok' => true]);
}

if ($path === '/api/admin/users/reject' && $method === 'POST') {
    App::requireAdmin();
    $id = (int) (App::body()['id'] ?? 0);
    if ($id <= 0) {
        App::json(['ok' => false, 'error' => 'Informe o cadastro.'], 400);
    }
    Database::pdo()->prepare('DELETE FROM users WHERE id = ? AND verified = 0 AND role = \'client\'')->execute([$id]);
    App::json(['ok' => true]);
}

if ($path === '/api/admin/topups' && $method === 'GET') {
    App::requireAdmin();
    App::json(['ok' => true, 'topups' => WalletService::pending()]);
}

if ($path === '/api/admin/topups/approve' && $method === 'POST') {
    App::requireAdmin();
    $id = (int) (App::body()['id'] ?? 0);
    try {
        App::json(['ok' => true] + WalletService::approve($id));
    } catch (Throwable $e) {
        App::json(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}

if ($path === '/api/admin/topups/reject' && $method === 'POST') {
    App::requireAdmin();
    $id = (int) (App::body()['id'] ?? 0);
    try {
        WalletService::reject($id);
        App::json(['ok' => true]);
    } catch (Throwable $e) {
        App::json(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}

if ($path === '/api/admin/suppliers' && $method === 'GET') {
    App::requireAdmin();
    App::json(['ok' => true, 'suppliers' => Database::publicSuppliers()]);
}

if ($path === '/api/admin/suppliers' && $method === 'POST') {
    App::requireAdmin();
    $body = App::body();
    $id = (int) ($body['id'] ?? 0);
    $margin = (float) ($body['margin_pct'] ?? -1);
    if ($id <= 0 || $margin < 0) {
        App::json(['ok' => false, 'error' => 'Informe o fornecedor e a margem.'], 400);
    }
    $stmt = Database::pdo()->prepare('UPDATE suppliers SET margin_pct = ? WHERE id = ?');
    $stmt->execute([$margin, $id]);
    App::json(['ok' => true, 'suppliers' => Database::publicSuppliers()]);
}

if ($path === '/api/admin/dhru-test' && $method === 'POST') {
    App::requireAdmin();
    try {
        $supplier = DhruClient::defaultSupplier();
        if (!$supplier) {
            App::json(['ok' => false, 'status' => 'sem_fornecedor', 'error' => App::missingDhruMessage()], 400);
        }
        $account = SupplierClient::account($supplier);
        App::json([
            'ok' => true,
            'status' => 'conectado',
            'supplier' => [
                'name' => (string) $supplier['name'],
                'base_url' => (string) $supplier['base_url'],
                'username' => (string) $supplier['username'],
                'active' => (int) $supplier['active'],
                'margin_pct' => (float) $supplier['margin_pct'],
            ],
            'account' => [
                'currency' => $account['currency'],
                'credit' => $account['saldo_numerico'],
            ],
        ]);
    } catch (Throwable $e) {
        App::json([
            'ok' => false,
            'status' => 'falha',
            'error' => SupplierClient::redact($e->getMessage() ?: 'Falha ao consultar o fornecedor.'),
            'server_ip' => DhruClient::outboundIp(),
        ], 502);
    }
}

if ($path === '/api/orders' && $method === 'GET') {
    $user = App::requireUser();
    $pdo = Database::pdo();
    if (($user['role'] ?? '') === 'admin') {
        $rows = $pdo->query('SELECT * FROM orders ORDER BY id DESC LIMIT 100')->fetchAll();
    } else {
        $stmt = $pdo->prepare('SELECT * FROM orders WHERE user_key = ? ORDER BY id DESC LIMIT 100');
        $stmt->execute([WalletService::normalize((string) $user['email'])]);
        $rows = $stmt->fetchAll();
        $rows = array_map(static function (array $row): array {
            unset($row['cost_usd'], $row['sell_usd'], $row['fx_rate'], $row['supplier_id']);
            return $row;
        }, $rows);
    }
    App::json(['ok' => true, 'orders' => $rows]);
}

if ($path === '/api/orders/place' && $method === 'POST') {
    $user = App::requireUser();
    $body = App::body();
    $serviceId = trim((string) ($body['service_id'] ?? ''));
    $email = strtolower(trim((string) ($body['email'] ?? '')));
    $imei = preg_replace('/\s+/', '', (string) ($body['imei'] ?? '')) ?? '';
    if (str_starts_with($serviceId, 'tool-')) {
        App::json(['ok' => false, 'error' => 'Este item é sob consulta. Fale pelo WhatsApp ' . Env::get('WHATSAPP_RENTAL', '31988122950') . '.'], 400);
    }
    if ($serviceId === '') {
        App::json(['ok' => false, 'error' => 'Informe o serviço.'], 400);
    }
    try {
        if (!SupplierClient::configured()) {
            App::json(['ok' => false, 'error' => App::missingDhruMessage()], 400);
        }
        $supplier = DhruClient::defaultSupplier();
        if (!$supplier) {
            App::json(['ok' => false, 'error' => App::missingDhruMessage()], 400);
        }
        $fx = PricingService::getUsdBrlRate();
        $margin = (float) ($supplier['margin_pct'] ?? PricingService::marginPct());
        $catalog = CatalogOrders::tag(SupplierClient::services($supplier, $margin, (float) $fx['rate']));
        $service = null;
        foreach ($catalog as $item) {
            if ((string) $item['id'] === $serviceId) {
                $service = $item;
                break;
            }
        }
        if (!$service) {
            App::json(['ok' => false, 'error' => 'Serviço não encontrado.'], 404);
        }
        $fulfillment = CatalogOrders::fulfillment($service);
        $extra = [];
        if ($fulfillment['input'] === 'email') {
            $imei = $email !== '' ? $email : strtolower(trim((string) ($body['imei'] ?? '')));
            if (!filter_var($imei, FILTER_VALIDATE_EMAIL)) {
                App::json(['ok' => false, 'error' => 'Informe o e-mail cadastrado na ferramenta.'], 400);
            }
            $extra = ['Email' => $imei, 'EMAIL' => $imei, 'Username' => $imei, 'USERNAME' => $imei];
        } elseif ($fulfillment['input'] === 'none') {
            if ($imei === '') {
                $imei = (string) $user['email'];
            }
        } elseif ($imei === '' && (!SupplierClient::usesShru() || !empty($service['input_required']) || !array_key_exists('input_required', $service))) {
            App::json(['ok' => false, 'error' => 'Informe Service ID e IMEI/Serial.'], 400);
        }
        $price = PricingService::applyFixedSell(
            $service,
            PricingService::calcServicePricing((float) $service['cost_usd'], (float) ($service['margin_pct'] ?? $margin), (float) $fx['rate'])
        );
        $account = SupplierClient::account($supplier);
        if ($account['saldo_numerico'] < $price['cost_usd']) {
            App::json(['ok' => false, 'error' => 'Saldo do fornecedor insuficiente para este serviço.'], 400);
        }
        $userKey = WalletService::normalize((string) $user['email']);
        if (WalletService::balance($userKey) < $price['sell_brl']) {
            App::json(['ok' => false, 'error' => 'Saldo da carteira insuficiente.'], 400);
        }
        $placed = SupplierClient::place($supplier, $service, $imei, $extra);
        $reference = trim((string) ($placed['reference_id'] ?? ''));
        $resultText = (string) ($placed['result_text'] ?? '');
        WalletService::debit($userKey, (float) $price['sell_brl']);
        $stmt = Database::pdo()->prepare(
            'INSERT INTO orders (user_key, service_id, service_name, imei, reference_id, supplier_id, cost_usd, sell_usd, fx_rate, sell_brl, result_text, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $userKey,
            $service['id'],
            $service['name'],
            $imei,
            $reference,
            $supplier['id'],
            $price['cost_usd'],
            $price['sell_usd'],
            $price['fx_rate'],
            $price['sell_brl'],
            $resultText,
            (string) ($placed['status'] ?? 'PENDING'),
        ]);
        App::json([
            'ok' => true,
            'reference_id' => $reference,
            'price_brl' => $price['sell_brl'],
            'balance_brl' => WalletService::balance($userKey),
            'message' => (string) ($placed['message'] ?? 'Pedido enviado.'),
        ]);
    } catch (Throwable $e) {
        App::json(['ok' => false, 'error' => SupplierClient::redact($e->getMessage() ?: 'Não foi possível enviar o pedido.')], 500);
    }
}

if ($path === '/api/orders/status' && $method === 'POST') {
    $user = App::requireUser();
    $reference = trim((string) (App::body()['reference_id'] ?? ''));
    if ($reference === '') {
        App::json(['ok' => false, 'error' => 'Informe o REFERENCEID.'], 400);
    }
    $stmt = Database::pdo()->prepare('SELECT * FROM orders WHERE reference_id = ?');
    $stmt->execute([$reference]);
    $order = $stmt->fetch();
    if (!$order) {
        App::json(['ok' => false, 'error' => 'Pedido não encontrado.'], 404);
    }
    if (($user['role'] ?? '') !== 'admin' && $order['user_key'] !== WalletService::normalize((string) $user['email'])) {
        App::json(['ok' => false, 'error' => 'Pedido não encontrado.'], 404);
    }
    try {
        $supplier = DhruClient::defaultSupplier();
        $checked = SupplierClient::status($supplier, $reference);
        $status = (string) ($checked['status'] ?? 'PENDING');
        $resultText = (string) ($checked['result_text'] ?? '');
        Database::pdo()->prepare('UPDATE orders SET status = ?, result_text = ? WHERE id = ?')
            ->execute([$status, $resultText, $order['id']]);
        App::json(['ok' => true, 'reference_id' => $reference, 'status' => $status, 'result_text' => $resultText]);
    } catch (Throwable) {
        App::json(['ok' => false, 'error' => 'Não foi possível consultar o pedido agora.'], 502);
    }
}

if ($path !== '/' || $method !== 'GET') {
    App::json(['ok' => false, 'error' => 'Rota não encontrada.'], 404);
}

$config = App::publicConfig();
$whatsapp = htmlspecialchars($config['whatsapp'], ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Sala VIP GSM</title>
  <link rel="icon" href="/assets/logo.jpg" type="image/jpeg" />
  <style>
    :root { --bg:#0b0d12; --card:#131720; --gold:#d4af37; --text:#f3f4f6; --muted:#9ca3af; --border:#283042; }
    * { box-sizing:border-box; margin:0; padding:0; font-family:system-ui,sans-serif; }
    body { background:var(--bg); color:var(--text); }
    header, main, footer { max-width:1280px; margin:0 auto; padding:16px 20px; }
    header { display:flex; justify-content:flex-start; align-items:center; gap:16px; flex-wrap:wrap; }
    #authBar { margin:0; display:flex; align-items:center; justify-content:flex-start; gap:8px; flex-wrap:wrap; }
    .login-label { color:var(--gold); font-weight:700; white-space:nowrap; }
    #authBar input { width:150px; }
    .badge { border:1px solid var(--gold); color:var(--gold); border-radius:999px; padding:4px 10px; font-size:0.85rem; white-space:nowrap; }
    .brand { display:flex; align-items:center; gap:10px; }
    @media (max-width:720px) {
      header { align-items:flex-start; }
      #authBar { width:100%; justify-content:flex-start; }
      #authBar input { width:100%; }
    }
    .brand img { width:46px; height:46px; border-radius:50%; }
    .card { background:var(--card); border:1px solid var(--border); border-radius:12px; padding:16px; margin-bottom:16px; }
    .row { display:flex; gap:8px; flex-wrap:wrap; margin:8px 0; }
    input, select, button { background:#0f141d; color:var(--text); border:1px solid var(--border); border-radius:8px; padding:10px 12px; }
    button { background:var(--gold); color:#111; font-weight:700; cursor:pointer; border:0; }
    button.sec { background:transparent; color:var(--text); border:1px solid var(--border); }
    table { width:100%; border-collapse:collapse; font-size:0.92rem; }
    th, td { text-align:left; padding:8px; border-bottom:1px solid var(--border); vertical-align:top; }
    .muted { color:var(--muted); }
    .warn { background:#2a2110; color:#f5d78e; padding:10px; border-radius:8px; margin:8px 0; }
    .hero { display:grid; grid-template-columns:repeat(auto-fit,minmax(160px,1fr)); gap:10px; margin-bottom:16px; }
    .kpi { background:var(--card); border:1px solid var(--border); border-radius:12px; padding:12px; }
    .kpi strong { display:block; margin-top:4px; }
    .modal-bg { position:fixed; inset:0; background:rgba(0,0,0,.72); display:none; align-items:center; justify-content:center; padding:16px; }
    .modal { background:var(--card); border:1px solid var(--gold); border-radius:12px; max-width:680px; width:100%; padding:16px; }
    pre { white-space:pre-wrap; background:#0b0d12; padding:10px; border-radius:8px; max-height:280px; overflow:auto; }
    a { color:var(--gold); }
    .order-block { margin-top:18px; }
    .order-block h3 { color:var(--gold); font-size:1rem; margin-bottom:8px; }
    .search-options { display:grid; grid-template-columns:repeat(auto-fit,minmax(220px,1fr)); gap:10px; margin:12px 0 4px; }
    .search-option { background:#0f141d; border:1px solid var(--border); border-radius:10px; padding:12px; }
    .search-option strong { display:block; margin-bottom:6px; }
    .search-option .price { color:var(--gold); font-weight:700; margin:6px 0 10px; }
    .search-option button { width:100%; }
    .hp { position:absolute; left:-9999px; width:1px; height:1px; opacity:0; }
    .topup-hero { border:2px solid var(--gold); box-shadow:0 0 0 1px rgba(212,175,55,.25); }
    .topup-hero h2 { font-size:1.35rem; }
    .topup-balance { font-size:1.25rem; color:var(--gold); margin:6px 0 10px; }
    .topup-steps { display:grid; grid-template-columns:repeat(auto-fit,minmax(180px,1fr)); gap:8px; margin:10px 0 14px; }
    .topup-steps div { background:#0f141d; border:1px solid var(--border); border-radius:10px; padding:10px; }
    .topup-steps b { color:var(--gold); display:block; margin-bottom:4px; }
    .saldo-btn { background:var(--gold); color:#111; font-weight:700; border:0; border-radius:8px; padding:10px 12px; text-decoration:none; }
  </style>
</head>
<body>
  <header>
    <div id="authBar">
      <span class="login-label">Entrar na conta</span>
      <input id="authName" placeholder="Seu nome" autocomplete="name" hidden />
      <input id="authEmail" placeholder="E-mail ou admin" autocomplete="username" />
      <input id="authPass" type="password" placeholder="Senha" autocomplete="current-password" />
      <input id="authWebsite" class="hp" tabindex="-1" autocomplete="off" aria-hidden="true" />
      <button type="button" id="authSubmit" onclick="submitAuth()">Entrar</button>
      <button class="sec" type="button" onclick="toggleAuth()">Criar conta</button>
      <button class="sec" type="button" id="googleCreate" onclick="startGoogleLogin()">Entrar com Google</button>
      <a class="saldo-btn" href="#topupBox">Adicionar saldo</a>
      <p class="warn" id="loginError" hidden></p>
      <p class="muted" id="activationBox" hidden></p>
    </div>
    <div class="brand"><img src="/assets/logo.jpg" alt="Sala VIP GSM" /><b>Sala VIP GSM</b></div>
  </header>
  <main>
    <div class="hero">
      <div class="kpi"><small>Cotação USD/BRL</small><strong id="kpiRate">-</strong></div>
      <div class="kpi" id="kpiMarginBox" hidden><small>Margem</small><strong id="kpiMargin">50% / 35%</strong></div>
      <div class="kpi"><small>Serviços</small><strong id="kpiCount">0</strong></div>
      <div class="kpi"><small>Seu saldo</small><strong id="kpiBalance">Faça login</strong></div>
    </div>

    <div class="card topup-hero" id="topupBox">
      <h2>Adicionar saldo</h2>
      <p class="topup-balance" id="topupBalanceLine">Entre na conta para ver seu saldo e enviar a recarga.</p>
      <div class="topup-steps">
        <div><b>1. Entre na conta</b>O saldo entra na carteira do e-mail logado.</div>
        <div><b>2. Escolha o valor</b>Informe quanto quer adicionar em reais.</div>
        <div><b>3. Pague</b>Use PIX ou Binance Pay e guarde o comprovante.</div>
        <div><b>4. Envie o comprovante</b>O admin confere e libera o saldo na carteira.</div>
      </div>
      <div class="row">
        <select id="topupMethod" onchange="renderTopupMethod()">
          <option value="pix">PIX</option>
          <option value="binance">Binance Pay</option>
        </select>
        <input id="topupAmount" type="number" min="1" step="0.01" placeholder="Valor em R$" oninput="renderTopupMethod()" />
      </div>
      <div id="pixPane">
        <?php $pixKey = (string) ($config['pix_key'] ?? ''); $pixName = (string) ($config['pix_receiver_name'] ?? ''); ?>
        <div id="pixMissing" class="warn"<?= $pixKey !== '' ? ' hidden' : '' ?>>A chave PIX ainda não está disponível. Fale no WhatsApp <?= $whatsapp ?> para adicionar saldo.</div>
        <p id="pixKeyLine"<?= $pixKey === '' ? ' hidden' : '' ?>>Chave PIX: <b id="pixKey"><?= htmlspecialchars($pixKey, ENT_QUOTES, 'UTF-8') ?></b></p>
        <p class="muted">Recebedor: <span id="pixName"><?= $pixName !== '' ? htmlspecialchars($pixName, ENT_QUOTES, 'UTF-8') : '-' ?></span></p>
        <button id="copyPix" class="sec" type="button" onclick="copyText(document.getElementById('pixKey').textContent)"<?= $pixKey === '' ? ' disabled' : '' ?>>Copiar Chave PIX</button>
        <div class="warn">Depois de pagar, informe o comprovante abaixo. Se precisar, envie também no WhatsApp <?= $whatsapp ?>.</div>
      </div>
      <div id="binancePane" hidden>
        <p>Binance ID: <b id="binanceId">181601956</b></p>
        <button class="sec" type="button" onclick="copyText(document.getElementById('binanceId').textContent)">Copiar Binance ID</button>
        <p class="muted">Equivalente agora: <b id="usdEq">USDT 0.00</b></p>
        <input id="binanceTxid" placeholder="Order ID / TXID do pagamento" />
      </div>
      <h3 style="margin-top:14px;">Informar pagamento</h3>
      <div class="row">
        <input id="topupUser" placeholder="Usuário / E-mail" />
        <input id="topupTxid" placeholder="TXID / Comprovante" />
        <button type="button" onclick="submitTopup()">Enviar recarga</button>
      </div>
      <p class="muted" id="topupNotice" hidden></p>
    </div>

    <div class="card">
      <h2>Catálogo de Serviços</h2>
      <div id="catalogNotice" class="warn"<?= !empty($config['dhru_configured']) ? ' hidden' : '' ?>>Catálogo temporariamente indisponível. Tente novamente em instantes.</div>
      <div class="row">
        <input id="searchInput" placeholder="Buscar ferramenta, ID ou nome... Ex: tsm" oninput="renderServices()" />
        <select id="orderFilter" onchange="renderServices()">
          <option value="">Todas as ordens</option>
          <option value="imei_order">Ordem IMEI</option>
          <option value="request_order">Ordem Pedido</option>
          <option value="remote_order">Ordem Remoto</option>
          <option value="rental_order">Ordem Aluguel de Ferramentas</option>
        </select>
        <select id="groupFilter" onchange="renderServices()"><option value="">Todas as categorias</option></select>
        <button class="sec" onclick="loadServices()">Sincronizar</button>
      </div>
      <div id="searchOptions"></div>
      <div id="catalogOrders"><p class="muted">Carregando...</p></div>
    </div>

    <div class="card">
      <h2>Ferramentas / Aluguel</h2>
      <div class="warn">Busque a ferramenta no catálogo, por exemplo TSM, AMT, Alien ou UnlockTool. Aluguel usa o botão Alugar ativação. Ativação de 1 ano, 6 meses ou 3 meses pede o e-mail cadastrado. Se precisar de ajuda, fale no WhatsApp <?= $whatsapp ?>.</div>
      <table>
        <thead><tr><th>Ferramenta</th><th>Prazo</th><th>Valor</th><th>Ação</th></tr></thead>
        <tbody id="toolsBody"></tbody>
      </table>
    </div>

    <div class="card">
      <h2>Meus Pedidos</h2>
      <table>
        <thead><tr><th>#</th><th>Serviço</th><th>IMEI / E-mail</th><th>Ref ID</th><th>Status</th><th>Resultado</th></tr></thead>
        <tbody id="ordersBody"><tr><td colspan="6">Faça login para ver pedidos.</td></tr></tbody>
      </table>
    </div>


    <div class="card">
      <h2>Enviar Pedido</h2>
      <div class="warn">O valor em R$ é recalculado no servidor com o câmbio do dia.</div>
      <div class="row"><input id="orderServiceId" placeholder="Service ID" /><input id="orderPrice" placeholder="Preço R$" readonly /></div>
      <div class="row"><input id="orderServiceName" placeholder="Nome do serviço" readonly /></div>
      <div class="row" id="orderInputRow"><input id="orderImei" placeholder="IMEI / Serial" /></div>
      <p class="muted" id="orderHint">Escolha um serviço no catálogo. Ativações pedem o e-mail cadastrado; aluguel usa o botão Alugar ativação.</p>
      <button id="orderSubmitBtn" onclick="placeOrder()">Enviar Pedido</button>
      <h3 style="margin-top:14px;">Consultar Status</h3>
      <div class="row"><input id="refInput" placeholder="REFERENCEID" /><button class="sec" onclick="checkStatus()">Consultar</button></div>
      <pre id="apiOutput">Pronto.</pre>
    </div>

    <div class="card" id="adminBox" hidden>
      <h2>Admin — Fornecedores</h2>
      <p id="supplierLine" class="muted">Carregando fornecedor...</p>
      <p class="muted">Margem automática: abaixo de US$ 5 = 50%. A partir de US$ 5 = 35%.</p>
      <div class="row">
        <button class="sec" type="button" onclick="testDhru()">Testar conexão Ra1n</button>
      </div>
      <pre id="dhruTestOut">Aguardando teste.</pre>
      <h3 style="margin-top:14px;">Cadastros pendentes</h3>
      <table>
        <thead><tr><th>#</th><th>Nome</th><th>E-mail</th><th>Quando</th><th>Ações</th></tr></thead>
        <tbody id="pendingUsersBody"><tr><td colspan="5">Nenhum cadastro pendente.</td></tr></tbody>
      </table>
      <h3 style="margin-top:14px;">Recargas pendentes</h3>
      <table>
        <thead><tr><th>#</th><th>Usuário</th><th>Método</th><th>R$</th><th>USD</th><th>TXID</th><th>Ações</th></tr></thead>
        <tbody id="topupsBody"><tr><td colspan="7">Nenhuma recarga pendente.</td></tr></tbody>
      </table>
    </div>
  </main>
  <div class="modal-bg" id="resultModal" onclick="if (event.target.id === 'resultModal') closeResult()">
    <div class="modal">
      <h2>Resultado do pedido</h2>
      <pre id="resultText"></pre>
      <div class="row">
        <button type="button" onclick="copyText(document.getElementById('resultText').textContent)">Copiar</button>
        <button class="sec" type="button" onclick="closeResult()">Fechar</button>
      </div>
    </div>
  </div>
  <footer>
    <span>Sala VIP GSM</span>
    <a href="https://wa.me/55<?= $whatsapp ?>" target="_blank" rel="noopener">WhatsApp: <?= $whatsapp ?></a>
  </footer>
  <script>
    let authMode = "login", currentUser = null, allServices = [], ordersCache = [], appConfig = {}, catalogWarning = "";
    const out = (d) => document.getElementById("apiOutput").textContent = typeof d === "string" ? d : JSON.stringify(d, null, 2);
    const esc = (v) => String(v ?? "").replace(/[&<>"']/g, (c) => ({ "&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;" }[c]));
    async function api(url, opts) {
      const res = await fetch(url, opts);
      return res.json();
    }
    function copyText(texto) {
      navigator.clipboard.writeText(texto || "").then(() => out("Copiado.")).catch(() => out("Não foi possível copiar."));
    }
    function renderLoggedOut() {
      document.getElementById("authBar").innerHTML = `
        <span class="login-label">Entrar na conta</span>
        <input id="authName" placeholder="Seu nome" autocomplete="name" hidden />
        <input id="authEmail" placeholder="E-mail ou admin" autocomplete="username" />
        <input id="authPass" type="password" placeholder="Senha" autocomplete="current-password" />
        <input id="authWebsite" class="hp" tabindex="-1" autocomplete="off" aria-hidden="true" />
        <button type="button" id="authSubmit" onclick="submitAuth()">Entrar</button>
        <button class="sec" type="button" onclick="toggleAuth()">Criar conta</button>
        <button class="sec" type="button" id="googleCreate" onclick="startGoogleLogin()">Entrar com Google</button>
        <button class="sec" type="button" id="passkeyLogin" onclick="loginPasskey()">Entrar com biometria</button>
        <p class="muted" id="passkeyHint">Depois do cadastro, entre com a senha e toque em Ativar biometria. No próximo acesso, use a digital, o rosto ou a senha do aparelho.</p>
        <a class="saldo-btn" href="#topupBox">Adicionar saldo</a>
        <p class="warn" id="loginError" hidden></p>
        <p class="muted" id="activationBox" hidden></p>`;
      authMode = "login";
      showLoginNotice();
    }
    function toggleAuth() {
      authMode = authMode === "login" ? "register" : "login";
      const name = document.getElementById("authName");
      const submit = document.getElementById("authSubmit");
      const google = document.getElementById("googleCreate");
      const label = document.querySelector("#authBar .login-label");
      if (name) name.hidden = authMode === "login";
      if (google) google.hidden = false;
      const passkey = document.getElementById("passkeyLogin");
      const passkeyHint = document.getElementById("passkeyHint");
      if (passkey) passkey.hidden = authMode !== "login";
      if (passkeyHint) passkeyHint.hidden = authMode !== "login";
      if (submit) submit.textContent = authMode === "login" ? "Entrar" : "Cadastrar";
      if (label) label.textContent = authMode === "login" ? "Entrar na conta" : "Criar conta";
      const pass = document.getElementById("authPass");
      if (pass) pass.placeholder = authMode === "login" ? "Senha" : "Senha com letras e números";
    }
    function startGoogleLogin() {
      window.location.href = "/auth/google";
    }
    function bufferToBase64(buffer) {
      const bytes = new Uint8Array(buffer);
      let text = "";
      bytes.forEach(b => { text += String.fromCharCode(b); });
      return btoa(text);
    }
    function base64UrlToBuffer(value) {
      const text = String(value || "").replace(/-/g, "+").replace(/_/g, "/");
      const pad = "=".repeat((4 - text.length % 4) % 4);
      const raw = atob(text + pad);
      const out = new Uint8Array(raw.length);
      for (let i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i);
      return out.buffer;
    }
    function revivePublicKey(options) {
      const copy = JSON.parse(JSON.stringify(options || {}));
      if (copy.challenge) copy.challenge = base64UrlToBuffer(copy.challenge);
      if (copy.user && copy.user.id) copy.user.id = base64UrlToBuffer(copy.user.id);
      (copy.excludeCredentials || []).forEach(item => { item.id = base64UrlToBuffer(item.id); });
      (copy.allowCredentials || []).forEach(item => { item.id = base64UrlToBuffer(item.id); });
      return copy;
    }
    async function registerPasskey() {
      if (!window.PublicKeyCredential || !navigator.credentials) {
        alert("Este aparelho não oferece biometria ou senha do aparelho neste navegador.");
        return;
      }
      const start = await api("/api/webauthn/register/options", { method:"POST", headers:{ "Content-Type":"application/json" }, body:"{}" });
      if (!start.ok) { alert(start.error || "Não foi possível iniciar a biometria."); return; }
      try {
        const cred = await navigator.credentials.create({ publicKey: revivePublicKey(start.publicKey) });
        const done = await api("/api/webauthn/register/verify", { method:"POST", headers:{ "Content-Type":"application/json" }, body: JSON.stringify({
          clientDataJSON: bufferToBase64(cred.response.clientDataJSON),
          attestationObject: bufferToBase64(cred.response.attestationObject)
        })});
        alert(done.ok ? (done.message || "Biometria ativada.") : (done.error || "Não foi possível ativar a biometria."));
        if (done.ok) loadSession();
      } catch (err) {
        alert(err && err.message ? err.message : "A biometria foi cancelada.");
      }
    }
    async function loginPasskey() {
      const err = document.getElementById("loginError");
      if (!window.PublicKeyCredential || !navigator.credentials) {
        if (err) { err.hidden = false; err.textContent = "Este aparelho não oferece biometria ou senha do aparelho neste navegador."; }
        return;
      }
      const email = (document.getElementById("authEmail") || {}).value || "";
      const start = await api("/api/webauthn/login/options", { method:"POST", headers:{ "Content-Type":"application/json" }, body: JSON.stringify({ email }) });
      if (!start.ok) {
        if (err) { err.hidden = false; err.textContent = start.error || "Não foi possível iniciar a biometria."; }
        return;
      }
      try {
        const cred = await navigator.credentials.get({ publicKey: revivePublicKey(start.publicKey) });
        const done = await api("/api/webauthn/login/verify", { method:"POST", headers:{ "Content-Type":"application/json" }, body: JSON.stringify({
          id: cred.id,
          clientDataJSON: bufferToBase64(cred.response.clientDataJSON),
          authenticatorData: bufferToBase64(cred.response.authenticatorData),
          signature: bufferToBase64(cred.response.signature)
        })});
        if (!done.ok) {
          if (err) { err.hidden = false; err.textContent = done.error || "Não foi possível entrar com a biometria."; }
          return;
        }
        await loadSession();
      } catch (e) {
        if (err) { err.hidden = false; err.textContent = e && e.message ? e.message : "A biometria foi cancelada."; }
      }
    }
    function showLoginNotice() {
      const err = document.getElementById("loginError");
      if (!err) return;
      const code = new URLSearchParams(location.search).get("login") || "";
      const messages = {
        "liberado": "Login liberado. Entre com seu e-mail e senha.",
        "link-invalido": "Link de liberação inválido ou já usado.",
        "google-indisponivel": "O login com Google está temporariamente indisponível. Cadastre-se com e-mail e senha e peça a liberação no WhatsApp.",
        "google-falhou": "Não foi possível confirmar a conta Google. Tente de novo ou entre com e-mail e senha.",
        "link-expirado": "O link de liberação expirou. Crie a conta de novo ou peça um novo link."
      };
      if (!messages[code]) return;
      err.hidden = false;
      err.textContent = messages[code];
    }
    async function submitAuth() {
      const err = document.getElementById("loginError");
      const box = document.getElementById("activationBox");
      err.hidden = true;
      if (box) box.hidden = true;
      const url = authMode === "login" ? "/api/auth/login" : "/api/auth/register";
      const data = await api(url, { method:"POST", headers:{ "Content-Type":"application/json" }, body: JSON.stringify({
        name: document.getElementById("authName").value.trim(),
        email: document.getElementById("authEmail").value.trim(),
        password: document.getElementById("authPass").value,
        website: (document.getElementById("authWebsite") || {}).value || ""
      })});
      if (!data.ok) {
        err.hidden = false;
        err.textContent = data.error || "Não foi possível entrar.";
        return;
      }
      if (data.pending) {
        err.hidden = false;
        err.textContent = data.message || "Conta criada. Libere o login para entrar.";
        if (box && data.whatsapp_url) {
          box.hidden = false;
          box.innerHTML = 'Para liberar o login, <a href="' + esc(data.whatsapp_url) + '" target="_blank" rel="noopener">envie seu e-mail no WhatsApp</a>. O administrador precisa aprovar o cadastro.';
        }
        return;
      }
      await loadSession();
    }
    async function logout() { await api("/api/auth/logout", { method:"POST" }); await loadSession(); }
    async function loadSession() {
      const data = await api("/api/session");
      currentUser = data.user;
      appConfig = data.config || {};
      document.getElementById("kpiRate").textContent = "R$ " + Number(appConfig.fx_rate || 0).toFixed(2);
      const marginBox = document.getElementById("kpiMarginBox");
      const isAdmin = currentUser && currentUser.role === "admin";
      if (marginBox) marginBox.hidden = !isAdmin;
      if (isAdmin) document.getElementById("kpiMargin").textContent = "50% / 35%";
      const pixKey = String(appConfig.pix_key || "").trim();
      document.getElementById("pixMissing").hidden = pixKey !== "";
      document.getElementById("pixKeyLine").hidden = pixKey === "";
      document.getElementById("pixKey").textContent = pixKey;
      document.getElementById("copyPix").disabled = pixKey === "";
      document.getElementById("pixName").textContent = appConfig.pix_receiver_name || "-";
      document.getElementById("binanceId").textContent = appConfig.binance_pay_id || "181601956";
      const balanceLine = document.getElementById("topupBalanceLine");
      const kpiBalance = document.getElementById("kpiBalance");
      if (currentUser) {
        const saldo = "R$ " + Number(currentUser.balance_brl || 0).toFixed(2);
        if (kpiBalance) kpiBalance.textContent = saldo;
        if (balanceLine) balanceLine.textContent = "Saldo atual: " + saldo + ". Depois da aprovação do admin, o valor entra nesta carteira.";
      } else {
        if (kpiBalance) kpiBalance.textContent = "Faça login";
        if (balanceLine) balanceLine.textContent = "Entre na conta para ver seu saldo e enviar a recarga.";
      }
      if (appConfig.dhru_configured === false) {
        catalogWarning = isAdmin
          ? "Configure SHRU_KEY_ID e SHRU_SECRET da Ra1n Unlocker no Environment do Render para ativar o catálogo. O painel continua no ar."
          : "Catálogo temporariamente indisponível. Tente novamente em instantes.";
        document.getElementById("catalogNotice").hidden = false;
        document.getElementById("catalogNotice").textContent = catalogWarning;
      }
      const bar = document.getElementById("authBar");
      if (currentUser) {
        const badge = currentUser.role === "admin" ? "Admin" : esc(currentUser.name || currentUser.email);
        const adminLink = currentUser.role === "admin" ? `<a href="#adminBox">Fornecedores</a>` : "";
        const passkeyBtn = currentUser.role === "admin" ? "" : `<button class="sec" type="button" onclick="registerPasskey()">${appConfig.passkey_registered ? "Biometria ativa" : "Ativar biometria"}</button>`;
        bar.innerHTML = `<span class="badge">${badge}</span> <b>R$ ${Number(currentUser.balance_brl || 0).toFixed(2)}</b> <a class="saldo-btn" href="#topupBox">Adicionar saldo</a> ${passkeyBtn} ${adminLink} <button class="sec" type="button" onclick="logout()">Sair</button>`;
        document.getElementById("topupUser").value = currentUser.email;
        document.getElementById("adminBox").hidden = currentUser.role !== "admin";
        if (currentUser.role === "admin") { loadTopups(); loadSuppliers(); loadPendingUsers(); }
        loadOrders();
      } else {
        renderLoggedOut();
        document.getElementById("adminBox").hidden = true;
      }
      renderTopupMethod();
      renderServices();
      if (!currentUser) showLoginNotice();
    }
    function renderTopupMethod() {
      const method = document.getElementById("topupMethod").value;
      document.getElementById("pixPane").hidden = method !== "pix";
      document.getElementById("binancePane").hidden = method !== "binance";
      const amount = Number(document.getElementById("topupAmount").value || 0);
      const rate = Number(appConfig.fx_rate || 0) || 5.8;
      document.getElementById("usdEq").textContent = "USDT " + (amount > 0 ? (amount / rate).toFixed(2) : "0.00");
    }
    async function submitTopup() {
      const method = document.getElementById("topupMethod").value;
      const txid = method === "binance"
        ? (document.getElementById("binanceTxid").value.trim() || document.getElementById("topupTxid").value.trim())
        : document.getElementById("topupTxid").value.trim();
      const data = await api("/api/topups", { method:"POST", headers:{ "Content-Type":"application/json" }, body: JSON.stringify({
        user_key: document.getElementById("topupUser").value.trim(),
        method,
        amount_brl: document.getElementById("topupAmount").value,
        txid
      })});
      const notice = document.getElementById("topupNotice");
      if (notice) {
        notice.hidden = false;
        notice.textContent = data.ok
          ? "Recarga enviada. O saldo entra depois que o admin aprovar o comprovante."
          : (data.error || "Não foi possível enviar a recarga.");
      }
      out(data);
    }
    async function loadServices() {
      const data = await api("/api/services");
      const notice = document.getElementById("catalogNotice");
      if (!data.ok) {
        catalogWarning = data.error || "Falha ao carregar.";
        notice.hidden = false;
        notice.textContent = catalogWarning;
        allServices = [];
        document.getElementById("kpiCount").textContent = "0";
        renderServices();
        return;
      }
      if (data.warning) {
        catalogWarning = data.warning;
        notice.hidden = false;
        notice.textContent = catalogWarning;
        allServices = [];
        document.getElementById("kpiCount").textContent = "0";
        renderServices();
        return;
      }
      catalogWarning = "";
      notice.hidden = true;
      allServices = data.services || [];
      document.getElementById("kpiCount").textContent = allServices.length;
      const groups = [...new Set(allServices.map(s => s.group))].sort();
      document.getElementById("groupFilter").innerHTML = '<option value="">Todas as categorias</option>' + groups.map(g => `<option>${esc(g)}</option>`).join("");
      renderServices();
    }
    function compactText(value) {
      return String(value || "").toLowerCase().replace(/[^a-z0-9]+/g, "");
    }
    function serviceMatches(service, query) {
      if (!query) return true;
      const hay = `${service.id || ""} ${service.name || ""} ${service.group || ""}`.toLowerCase();
      const aliases = {
        amt: ["amt", "android multi", "android multitool"],
        unlocktool: ["unlocktool", "unlock tool"]
      };
      const terms = aliases[compactText(query)] || [query];
      const termHit = terms.some(term => {
        if (String(service.id || "") === term) return true;
        if (term.length <= 3) return new RegExp("(^|[^a-z0-9])" + term.replace(/[.*+?^${}()|[\]\\]/g, "\\$&") + "([^a-z0-9]|$)").test(hay);
        return hay.includes(term);
      });
      if (termHit) return true;
      const compactQuery = compactText(query);
      return compactQuery.length >= 6 && compactText(hay).includes(compactQuery);
    }
    function optionRank(service) {
      const kind = service.fulfillment || "imei";
      if (kind === "rental") return 0;
      if (kind === "activation") return 1;
      if (kind === "credits") return 2;
      return 3;
    }
    function renderSearchOptions(query, group) {
      const box = document.getElementById("searchOptions");
      if (!box) return;
      if (!query) {
        box.innerHTML = "";
        return;
      }
      const rows = allServices
        .filter(s => (!group || s.group === group) && serviceMatches(s, query) && ["rental", "activation", "credits"].includes(s.fulfillment || ""))
        .sort((a, b) => optionRank(a) - optionRank(b) || String(a.name).localeCompare(String(b.name), "pt-BR"));
      if (!rows.length) {
        box.innerHTML = `<p class="muted">Nenhuma opção de aluguel ou ativação para esta busca.</p>`;
        return;
      }
      box.innerHTML = `<section class="order-block"><h3>Opções encontradas <small class="muted">${rows.length}</small></h3><div class="search-options">${rows.map(s => {
        const action = s.action_label || (s.fulfillment === "rental" ? "Alugar ativação" : "Escolher");
        const click = s.fulfillment === "rental" ? `rentService('${esc(s.id)}')` : `selectService('${esc(s.id)}')`;
        return `<article class="search-option"><strong>${esc(s.name)}</strong><small class="muted">${esc(s.group)}</small><div class="price">R$ ${Number(s.price_brl||0).toFixed(2)}</div><button type="button" onclick="${click}">${esc(action)}</button></article>`;
      }).join("")}</div></section>`;
    }
    function renderServices() {
      const box = document.getElementById("catalogOrders");
      if (catalogWarning) {
        box.innerHTML = `<p class="warn">${esc(catalogWarning)}</p>`;
        const options = document.getElementById("searchOptions");
        if (options) options.innerHTML = "";
        return;
      }
      const q = document.getElementById("searchInput").value.toLowerCase().trim();
      const g = document.getElementById("groupFilter").value;
      const order = document.getElementById("orderFilter").value;
      const admin = currentUser && currentUser.role === "admin";
      renderSearchOptions(q, g);
      const orders = [
        ["imei_order", "Ordem IMEI"],
        ["request_order", "Ordem Pedido"],
        ["remote_order", "Ordem Remoto"],
        ["rental_order", "Ordem Aluguel de Ferramentas"]
      ];
      const head = admin
        ? "<tr><th>ID</th><th>Serviço</th><th>Custo USD</th><th>Margem %</th><th>Venda USD</th><th>Câmbio</th><th>Venda BRL (R$)</th></tr>"
        : "<tr><th>ID</th><th>Serviço</th><th>Prazo</th><th>Preço</th></tr>";
      const cols = admin ? 7 : 4;
      box.innerHTML = orders.filter(([key]) => !order || key === order).map(([key, label]) => {
        const rows = allServices.filter(s => s.order_type === key && (!g || s.group === g) && serviceMatches(s, q));
        const body = rows.map(s => admin
          ? `<tr onclick="selectService('${esc(s.id)}')"><td>${esc(s.id)}</td><td>${esc(s.name)}<br><small class="muted">${esc(s.group)}</small></td><td>$${Number(s.cost_usd||0).toFixed(4)}</td><td>${Number(s.margin_pct||0).toFixed(1)}%</td><td>$${Number(s.price_usd||0).toFixed(4)}</td><td>${Number(s.fx_rate||0).toFixed(4)}</td><td>R$ ${Number(s.price_brl||0).toFixed(2)}</td></tr>`
          : `<tr onclick="selectService('${esc(s.id)}')"><td>${esc(s.id)}</td><td>${esc(s.name)}<br><small class="muted">${esc(s.group)}</small></td><td>${esc(s.time)}</td><td>R$ ${Number(s.price_brl||0).toFixed(2)}</td></tr>`
        ).join("") || `<tr><td colspan="${cols}">Nenhum serviço nesta ordem.</td></tr>`;
        return `<section class="order-block"><h3>${esc(label)} <small class="muted">${rows.length}</small></h3><table><thead>${head}</thead><tbody>${body}</tbody></table></section>`;
      }).join("");
    }
    function applyOrderForm(service) {
      const input = document.getElementById("orderImei");
      const row = document.getElementById("orderInputRow");
      const hint = document.getElementById("orderHint");
      const button = document.getElementById("orderSubmitBtn");
      const kind = (service && service.fulfillment) || "imei";
      if (kind === "rental") {
        row.hidden = true;
        input.value = "";
        input.placeholder = "";
        hint.textContent = "Aluguel: clique em Alugar ativação. O login temporário chega no resultado do pedido.";
        button.textContent = "Alugar ativação";
        return;
      }
      row.hidden = false;
      if (kind === "activation" || kind === "credits") {
        input.placeholder = "E-mail cadastrado";
        input.value = (currentUser && currentUser.email && currentUser.email !== "admin") ? currentUser.email : "";
        hint.textContent = "Informe o e-mail cadastrado na ferramenta para concluir a ativação.";
        button.textContent = service.action_label || "Enviar ativação";
        input.focus();
        return;
      }
      input.placeholder = "IMEI / Serial";
      hint.textContent = "Informe o IMEI ou serial para enviar o pedido.";
      button.textContent = "Enviar Pedido";
    }
    function selectService(id) {
      const s = allServices.find(item => String(item.id) === String(id));
      if (!s) return;
      document.getElementById("orderServiceId").value = s.id;
      document.getElementById("orderPrice").value = "R$ " + Number(s.price_brl || 0).toFixed(2);
      document.getElementById("orderServiceName").value = s.name;
      applyOrderForm(s);
      document.getElementById("orderServiceId").scrollIntoView({ behavior: "smooth", block: "center" });
    }
    function rentService(id) {
      const s = allServices.find(item => String(item.id) === String(id));
      if (!s) return;
      if (!confirm(`Alugar ${s.name} por R$ ${Number(s.price_brl || 0).toFixed(2)}?`)) return;
      selectService(id);
      placeOrder();
    }
    async function loadTools() {
      const data = await api("/api/manual-tools");
      document.getElementById("toolsBody").innerHTML = (data.tools || []).map(t => `<tr><td>${esc(t.name)}</td><td>${esc(t.time)}</td><td>Sob consulta</td><td><button class="sec" onclick="window.open('https://wa.me/55<?= $whatsapp ?>?text=' + encodeURIComponent('Olá, quero consultar: ${t.name}'), '_blank')">Consultar</button></td></tr>`).join("");
    }
    async function loadOrders() {
      if (!currentUser) return;
      const data = await api("/api/orders");
      ordersCache = data.orders || [];
      document.getElementById("ordersBody").innerHTML = ordersCache.map(o => `<tr><td>${esc(o.id)}</td><td>${esc(o.service_name)}</td><td>${esc(o.imei)}</td><td>${esc(o.reference_id || "-")}</td><td>${esc(o.status)}</td><td><button class="sec" onclick="showResult(${Number(o.id)})">Ver resultado</button> ${o.reference_id ? `<button class="sec" onclick="refreshStatus('${esc(o.reference_id)}')">Atualizar Status</button>` : ""}</td></tr>`).join("") || '<tr><td colspan="6">Sem pedidos.</td></tr>';
    }
    function showResult(id) {
      const order = ordersCache.find(item => Number(item.id) === Number(id));
      document.getElementById("resultText").textContent = (order && order.result_text) ? order.result_text : "Sem resultado ainda.";
      document.getElementById("resultModal").style.display = "flex";
    }
    function closeResult() { document.getElementById("resultModal").style.display = "none"; }
    async function refreshStatus(ref) {
      out(await api("/api/orders/status", { method:"POST", headers:{ "Content-Type":"application/json" }, body: JSON.stringify({ reference_id: ref }) }));
      loadOrders();
    }
    async function placeOrder() {
      const serviceId = document.getElementById("orderServiceId").value.trim();
      const service = allServices.find(item => String(item.id) === String(serviceId));
      const value = document.getElementById("orderImei").value.trim();
      const payload = { service_id: serviceId, imei: value };
      if (service && (service.fulfillment === "activation" || service.fulfillment === "credits" || service.input_kind === "email")) {
        payload.email = value;
      }
      out(await api("/api/orders/place", { method:"POST", headers:{ "Content-Type":"application/json" }, body: JSON.stringify(payload)}));
      loadSession();
    }
    async function checkStatus() {
      out(await api("/api/orders/status", { method:"POST", headers:{ "Content-Type":"application/json" }, body: JSON.stringify({ reference_id: document.getElementById("refInput").value.trim() }) }));
      loadOrders();
    }
    let supplierId = 0;
    async function loadSuppliers() {
      const data = await api("/api/admin/suppliers");
      const row = (data.suppliers || []).find(s => Number(s.active) === 1) || (data.suppliers || [])[0];
      const line = document.getElementById("supplierLine");
      if (!data.ok || !row) {
        line.textContent = data.error || "Nenhum fornecedor ativo.";
        return;
      }
      supplierId = Number(row.id);
      line.textContent = `${row.name} · ${row.base_url} · ${row.username} · ativo ${row.active} · margem abaixo de US$ 5: 50% · a partir de US$ 5: 35%`;
    }
    async function testDhru() {
      const data = await api("/api/admin/dhru-test", { method:"POST" });
      document.getElementById("dhruTestOut").textContent = JSON.stringify(data, null, 2);
    }
    async function loadPendingUsers() {
      const data = await api("/api/admin/pending-users");
      const rows = data.users || [];
      document.getElementById("pendingUsersBody").innerHTML = rows.map(u => `<tr><td>${esc(u.id)}</td><td>${esc(u.name)}</td><td>${esc(u.email)}</td><td>${esc(u.created_at || "-")}</td><td><button onclick="reviewUser(${Number(u.id)}, true)">Aprovar</button> <button class="sec" onclick="reviewUser(${Number(u.id)}, false)">Recusar</button></td></tr>`).join("") || '<tr><td colspan="5">Nenhum cadastro pendente.</td></tr>';
    }
    async function reviewUser(id, approve) {
      out(await api(approve ? "/api/admin/users/approve" : "/api/admin/users/reject", { method:"POST", headers:{ "Content-Type":"application/json" }, body: JSON.stringify({ id }) }));
      loadPendingUsers();
    }
    async function loadTopups() {
      const data = await api("/api/admin/topups");
      const rows = data.topups || [];
      document.getElementById("topupsBody").innerHTML = rows.map(t => `<tr><td>${esc(t.id)}</td><td>${esc(t.user_key)}</td><td>${esc(t.method)}</td><td>R$ ${Number(t.amount_brl).toFixed(2)}</td><td>${Number(t.amount_usd).toFixed(2)}</td><td>${esc(t.txid || "-")}</td><td><button onclick="reviewTopup(${Number(t.id)}, true)">Aprovar</button> <button class="sec" onclick="reviewTopup(${Number(t.id)}, false)">Recusar</button></td></tr>`).join("") || '<tr><td colspan="7">Nenhuma recarga pendente.</td></tr>';
    }
    async function reviewTopup(id, approve) {
      out(await api(approve ? "/api/admin/topups/approve" : "/api/admin/topups/reject", { method:"POST", headers:{ "Content-Type":"application/json" }, body: JSON.stringify({ id }) }));
      loadTopups(); loadSession();
    }
    loadSession(); loadServices(); loadTools();
  </script>
</body>
</html>
