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

use SalaVipGsm\App;
use SalaVipGsm\Database;
use SalaVipGsm\DhruClient;
use SalaVipGsm\Env;
use SalaVipGsm\PricingService;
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
    $name = trim((string) ($body['name'] ?? ''));
    $email = WalletService::normalize((string) ($body['email'] ?? ''));
    $password = trim((string) ($body['password'] ?? ''));
    if (strlen($name) < 2 || !str_contains($email, '@') || strlen($password) < 6) {
        App::json(['ok' => false, 'error' => 'Dados inválidos.'], 400);
    }
    try {
        $stmt = Database::pdo()->prepare('INSERT INTO users (name, email, password_hash, role) VALUES (?, ?, ?, \'client\')');
        $stmt->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT)]);
        WalletService::ensure($email);
        $_SESSION['user'] = ['id' => (int) Database::pdo()->lastInsertId(), 'name' => $name, 'email' => $email, 'role' => 'client'];
        App::json(['ok' => true, 'user' => $_SESSION['user']]);
    } catch (Throwable) {
        App::json(['ok' => false, 'error' => 'E-mail já existe.'], 409);
    }
}

if ($path === '/api/auth/login' && $method === 'POST') {
    $body = App::body();
    $email = WalletService::normalize((string) ($body['email'] ?? ''));
    $password = trim((string) ($body['password'] ?? ''));
    $adminPass = Env::get('ADMIN_PASS');
    if ($adminPass !== '' && $password === $adminPass && in_array($email, ['admin', 'admin@salavipgsm.local'], true)) {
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

if ($path === '/api/manual-tools' && $method === 'GET') {
    App::json(['ok' => true, 'tools' => App::manualTools()]);
}

if ($path === '/api/services' && $method === 'GET') {
    try {
        $supplier = DhruClient::defaultSupplier();
        if (!$supplier) {
            App::json(['ok' => false, 'error' => 'Nenhum fornecedor ativo.'], 400);
        }
        $fx = PricingService::getUsdBrlRate();
        $margin = (float) ($supplier['margin_pct'] ?? PricingService::marginPct());
        $raw = DhruClient::call('imeiservicelist', [], $supplier);
        $erro = DhruClient::errorMessage($raw);
        if ($erro) {
            App::json(['ok' => false, 'error' => $erro], 502);
        }
        $services = DhruClient::extractServices($raw, $margin, (float) $fx['rate']);
        $admin = (App::user()['role'] ?? '') === 'admin';
        if (!$admin) {
            $services = array_map(static function (array $item): array {
                return [
                    'id' => $item['id'],
                    'name' => $item['name'],
                    'group' => $item['group'],
                    'time' => $item['time'],
                    'price_brl' => $item['price_brl'],
                    'sell_brl' => $item['sell_brl'],
                ];
            }, $services);
        }
        App::json([
            'ok' => true,
            'services' => $services,
            'fx_rate' => $fx['rate'],
            'fx_source' => $fx['source'],
            'margin_pct' => $margin,
        ]);
    } catch (Throwable $e) {
        App::json(['ok' => false, 'error' => 'Não foi possível carregar os serviços agora.'], 502);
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
    $imei = preg_replace('/\s+/', '', (string) ($body['imei'] ?? '')) ?? '';
    if (str_starts_with($serviceId, 'tool-')) {
        App::json(['ok' => false, 'error' => 'Este item é sob consulta. Fale pelo WhatsApp ' . Env::get('WHATSAPP_RENTAL', '31988122950') . '.'], 400);
    }
    if ($serviceId === '' || $imei === '') {
        App::json(['ok' => false, 'error' => 'Informe Service ID e IMEI/Serial.'], 400);
    }
    try {
        $supplier = DhruClient::defaultSupplier();
        if (!$supplier) {
            App::json(['ok' => false, 'error' => 'Nenhum fornecedor ativo.'], 400);
        }
        $fx = PricingService::getUsdBrlRate();
        $margin = (float) ($supplier['margin_pct'] ?? PricingService::marginPct());
        $catalog = DhruClient::extractServices(DhruClient::call('imeiservicelist', [], $supplier), $margin, (float) $fx['rate']);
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
        $price = PricingService::calcServicePricing((float) $service['cost_usd'], $margin, (float) $fx['rate']);
        $account = DhruClient::parseAccount(DhruClient::call('accountinfo', [], $supplier));
        if ($account['saldo_numerico'] < $price['cost_usd']) {
            App::json(['ok' => false, 'error' => 'Saldo do fornecedor insuficiente para este serviço.'], 400);
        }
        $userKey = WalletService::normalize((string) $user['email']);
        if (WalletService::balance($userKey) < $price['sell_brl']) {
            App::json(['ok' => false, 'error' => 'Saldo da carteira insuficiente.'], 400);
        }
        $raw = DhruClient::call('placeimeiorder', [
            'parameters' => DhruClient::parametersXml(['ID' => $serviceId, 'IMEI' => $imei]),
        ], $supplier);
        $erro = DhruClient::errorMessage($raw);
        if ($erro) {
            App::json(['ok' => false, 'error' => $erro], 502);
        }
        $block = DhruClient::successBlock($raw);
        $reference = trim((string) ($block['REFERENCEID'] ?? $block['referenceid'] ?? ''));
        $resultText = DhruClient::resultText($block);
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
            'PENDING',
        ]);
        App::json([
            'ok' => true,
            'reference_id' => $reference,
            'price_brl' => $price['sell_brl'],
            'balance_brl' => WalletService::balance($userKey),
            'message' => (string) ($block['MESSAGE'] ?? 'Pedido enviado.'),
        ]);
    } catch (Throwable $e) {
        App::json(['ok' => false, 'error' => $e->getMessage() ?: 'Não foi possível enviar o pedido.'], 500);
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
        $raw = DhruClient::call('getimeiorder', [
            'parameters' => DhruClient::parametersXml(['ID' => $reference]),
        ], $supplier);
        $erro = DhruClient::errorMessage($raw);
        if ($erro) {
            App::json(['ok' => false, 'error' => $erro], 502);
        }
        $block = DhruClient::successBlock($raw);
        $code = trim((string) ($block['STATUS'] ?? ''));
        $names = ['0' => 'Novo', '1' => 'Em processamento', '2' => 'Em processamento', '3' => 'Rejeitado', '4' => 'Concluído'];
        $status = $names[$code] ?? ($code !== '' ? $code : 'PENDING');
        $resultText = DhruClient::resultText($block);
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
    header { display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; }
    .brand { display:flex; align-items:center; gap:10px; }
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
  </style>
</head>
<body>
  <header>
    <div class="brand"><img src="/assets/logo.jpg" alt="Sala VIP GSM" /><b>Sala VIP GSM</b></div>
    <div id="authBar"><span class="muted">Carteira: R$ 0,00</span></div>
  </header>
  <main>
    <div class="hero">
      <div class="kpi"><small>Cotação USD/BRL</small><strong id="kpiRate">-</strong></div>
      <div class="kpi"><small>Margem</small><strong id="kpiMargin">30%</strong></div>
      <div class="kpi"><small>Serviços</small><strong id="kpiCount">0</strong></div>
      <div class="kpi"><small>Fornecedor</small><strong>Sala VIP GSM</strong></div>
    </div>

    <div class="card">
      <h2>Catálogo de Serviços</h2>
      <div class="row">
        <input id="searchInput" placeholder="Buscar por ID ou nome..." oninput="renderServices()" />
        <select id="groupFilter" onchange="renderServices()"><option value="">Todas as categorias</option></select>
        <button class="sec" onclick="loadServices()">Sincronizar</button>
      </div>
      <table>
        <thead id="servicesHead"><tr><th>ID</th><th>Serviço</th><th>Prazo</th><th>Preço</th></tr></thead>
        <tbody id="servicesBody"><tr><td colspan="4">Carregando...</td></tr></tbody>
      </table>
    </div>

    <div class="card">
      <h2>Ferramentas / Aluguel (Atendimento WhatsApp)</h2>
      <div class="warn">Serviços de ativação, créditos e aluguel são confirmados diretamente via WhatsApp (<?= $whatsapp ?>), sem consumir saldo da carteira.</div>
      <table>
        <thead><tr><th>Ferramenta</th><th>Prazo</th><th>Valor</th><th>Ação</th></tr></thead>
        <tbody id="toolsBody"></tbody>
      </table>
    </div>

    <div class="card" id="topupBox">
      <h2>Adicionar Créditos</h2>
      <div class="row">
        <select id="topupMethod" onchange="renderTopupMethod()">
          <option value="pix">PIX</option>
          <option value="binance">Binance Pay</option>
        </select>
        <input id="topupAmount" type="number" min="1" step="0.01" placeholder="Valor em R$" oninput="renderTopupMethod()" />
      </div>
      <div id="pixPane">
        <p>Chave PIX: <b id="pixKey">Configure PIX_KEY no .env / Render</b></p>
        <p class="muted">Recebedor: <span id="pixName">-</span></p>
        <button class="sec" type="button" onclick="copyText(document.getElementById('pixKey').textContent)">Copiar Chave PIX</button>
        <div class="warn">Depois de pagar, informe o comprovante abaixo. Se precisar, envie também no WhatsApp <?= $whatsapp ?>.</div>
      </div>
      <div id="binancePane" hidden>
        <p>Binance ID: <b id="binanceId">181601956</b></p>
        <button class="sec" type="button" onclick="copyText(document.getElementById('binanceId').textContent)">Copiar Binance ID</button>
        <p class="muted">Equivalente agora: <b id="usdEq">USDT 0.00</b></p>
        <input id="binanceTxid" placeholder="Order ID / TXID do pagamento" />
      </div>
      <h3 style="margin-top:14px;">Informar Pagamento</h3>
      <div class="row">
        <input id="topupUser" placeholder="Usuário / E-mail" />
        <input id="topupTxid" placeholder="TXID / Comprovante" />
        <button type="button" onclick="submitTopup()">Enviar recarga</button>
      </div>
    </div>

    <div class="card">
      <h2>Meus Pedidos</h2>
      <table>
        <thead><tr><th>#</th><th>Serviço</th><th>IMEI</th><th>Ref ID</th><th>Status</th><th>Resultado</th></tr></thead>
        <tbody id="ordersBody"><tr><td colspan="6">Faça login para ver pedidos.</td></tr></tbody>
      </table>
    </div>

    <div class="card" id="authBox">
      <h2 id="authTitle">Entrar na Conta</h2>
      <div class="row"><input id="authName" placeholder="Seu nome" /></div>
      <div class="row"><input id="authEmail" placeholder="E-mail" /></div>
      <div class="row"><input id="authPass" type="password" placeholder="Senha" /></div>
      <div class="row">
        <button onclick="submitAuth()">Confirmar</button>
        <button class="sec" onclick="toggleAuth()">Login / Cadastro</button>
      </div>
    </div>

    <div class="card">
      <h2>Enviar Pedido</h2>
      <div class="warn">O valor em R$ é recalculado no servidor com margem e câmbio do dia.</div>
      <div class="row"><input id="orderServiceId" placeholder="Service ID" /><input id="orderPrice" placeholder="Preço R$" readonly /></div>
      <div class="row"><input id="orderServiceName" placeholder="Nome do serviço" readonly /></div>
      <div class="row"><input id="orderImei" placeholder="IMEI / Serial" /></div>
      <button onclick="placeOrder()">Enviar Pedido</button>
      <h3 style="margin-top:14px;">Consultar Status</h3>
      <div class="row"><input id="refInput" placeholder="REFERENCEID" /><button class="sec" onclick="checkStatus()">Consultar</button></div>
      <pre id="apiOutput">Pronto.</pre>
    </div>

    <div class="card" id="adminBox" hidden>
      <h2>Admin — Recargas Pendentes</h2>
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
    let authMode = "login", currentUser = null, allServices = [], ordersCache = [], appConfig = {};
    const out = (d) => document.getElementById("apiOutput").textContent = typeof d === "string" ? d : JSON.stringify(d, null, 2);
    const esc = (v) => String(v ?? "").replace(/[&<>"']/g, (c) => ({ "&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;" }[c]));
    async function api(url, opts) {
      const res = await fetch(url, opts);
      return res.json();
    }
    function copyText(texto) {
      navigator.clipboard.writeText(texto || "").then(() => out("Copiado.")).catch(() => out("Não foi possível copiar."));
    }
    function toggleAuth() { authMode = authMode === "login" ? "register" : "login"; document.getElementById("authTitle").textContent = authMode === "login" ? "Entrar na Conta" : "Criar Conta"; }
    async function submitAuth() {
      const url = authMode === "login" ? "/api/auth/login" : "/api/auth/register";
      const data = await api(url, { method:"POST", headers:{ "Content-Type":"application/json" }, body: JSON.stringify({
        name: document.getElementById("authName").value.trim(),
        email: document.getElementById("authEmail").value.trim(),
        password: document.getElementById("authPass").value.trim()
      })});
      if (!data.ok) return out(data);
      await loadSession();
    }
    async function logout() { await api("/api/auth/logout", { method:"POST" }); await loadSession(); }
    async function loadSession() {
      const data = await api("/api/session");
      currentUser = data.user;
      appConfig = data.config || {};
      document.getElementById("kpiRate").textContent = "R$ " + Number(appConfig.fx_rate || 0).toFixed(2);
      document.getElementById("kpiMargin").textContent = (appConfig.margin_pct || 30) + "%";
      document.getElementById("pixKey").textContent = appConfig.pix_key || "Configure PIX_KEY no .env / Render";
      document.getElementById("pixName").textContent = appConfig.pix_receiver_name || "-";
      document.getElementById("binanceId").textContent = appConfig.binance_pay_id || "181601956";
      const bar = document.getElementById("authBar");
      if (currentUser) {
        bar.innerHTML = `<span>${esc(currentUser.email)}</span> <b>Carteira: R$ ${Number(currentUser.balance_brl || 0).toFixed(2)}</b> <button class="sec" onclick="logout()">Sair</button>`;
        document.getElementById("authBox").hidden = true;
        document.getElementById("topupUser").value = currentUser.email;
        document.getElementById("adminBox").hidden = currentUser.role !== "admin";
        if (currentUser.role === "admin") loadTopups();
        loadOrders();
      } else {
        bar.innerHTML = `<span class="muted">Carteira: R$ 0,00</span>`;
        document.getElementById("authBox").hidden = false;
        document.getElementById("adminBox").hidden = true;
      }
      renderTopupMethod();
      renderServices();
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
      out(data);
    }
    async function loadServices() {
      const data = await api("/api/services");
      if (!data.ok) {
        document.getElementById("servicesBody").innerHTML = `<tr><td colspan="4">${esc(data.error || "Falha ao carregar.")}</td></tr>`;
        return;
      }
      allServices = data.services || [];
      document.getElementById("kpiCount").textContent = allServices.length;
      const groups = [...new Set(allServices.map(s => s.group))].sort();
      document.getElementById("groupFilter").innerHTML = '<option value="">Todas as categorias</option>' + groups.map(g => `<option>${esc(g)}</option>`).join("");
      renderServices();
    }
    function renderServices() {
      const q = document.getElementById("searchInput").value.toLowerCase().trim();
      const g = document.getElementById("groupFilter").value;
      const admin = currentUser && currentUser.role === "admin";
      const rows = allServices.filter(s => (!g || s.group === g) && (!q || String(s.id).includes(q) || String(s.name).toLowerCase().includes(q))).slice(0, 200);
      const head = document.getElementById("servicesHead");
      const body = document.getElementById("servicesBody");
      if (admin) {
        head.innerHTML = "<tr><th>ID</th><th>Serviço</th><th>Custo USD</th><th>Margem %</th><th>Venda USD</th><th>Câmbio</th><th>Venda BRL (R$)</th></tr>";
        body.innerHTML = rows.map(s => `<tr onclick="selectService('${esc(s.id)}')"><td>${esc(s.id)}</td><td>${esc(s.name)}</td><td>$${Number(s.cost_usd||0).toFixed(4)}</td><td>${Number(s.margin_pct||0).toFixed(1)}%</td><td>$${Number(s.price_usd||0).toFixed(4)}</td><td>${Number(s.fx_rate||0).toFixed(4)}</td><td>R$ ${Number(s.price_brl||0).toFixed(2)}</td></tr>`).join("") || '<tr><td colspan="7">Nenhum serviço.</td></tr>';
      } else {
        head.innerHTML = "<tr><th>ID</th><th>Serviço</th><th>Prazo</th><th>Preço</th></tr>";
        body.innerHTML = rows.map(s => `<tr onclick="selectService('${esc(s.id)}')"><td>${esc(s.id)}</td><td>${esc(s.name)}<br><small class="muted">${esc(s.group)}</small></td><td>${esc(s.time)}</td><td>R$ ${Number(s.price_brl||0).toFixed(2)}</td></tr>`).join("") || '<tr><td colspan="4">Nenhum serviço.</td></tr>';
      }
    }
    function selectService(id) {
      const s = allServices.find(item => String(item.id) === String(id));
      if (!s) return;
      document.getElementById("orderServiceId").value = s.id;
      document.getElementById("orderPrice").value = "R$ " + Number(s.price_brl || 0).toFixed(2);
      document.getElementById("orderServiceName").value = s.name;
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
      out(await api("/api/orders/place", { method:"POST", headers:{ "Content-Type":"application/json" }, body: JSON.stringify({
        service_id: document.getElementById("orderServiceId").value.trim(),
        imei: document.getElementById("orderImei").value.trim()
      })}));
      loadSession();
    }
    async function checkStatus() {
      out(await api("/api/orders/status", { method:"POST", headers:{ "Content-Type":"application/json" }, body: JSON.stringify({ reference_id: document.getElementById("refInput").value.trim() }) }));
      loadOrders();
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
