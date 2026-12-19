import os
import sqlite3
from functools import wraps
from pathlib import Path
from xml.sax.saxutils import escape

import requests
from flask import Flask, g, jsonify, render_template_string, request, session
from werkzeug.security import check_password_hash, generate_password_hash

BASE_DIR = Path(__file__).resolve().parent
ENV_PATH = BASE_DIR / ".env"
DB_PATH = BASE_DIR / "sala_vip.db"


def ensure_env_file():
    if not ENV_PATH.exists():
        ENV_PATH.write_text(
            "DHRU_BASE_URL=https://gsx.info\n"
            "DHRU_USERNAME=salavipgsm22\n"
            "DHRU_API_KEY=SUA_API_ACCESS_KEY\n"
            "FLASK_SECRET_KEY=sala-vip-gsm-local-secret\n"
            "USD_BRL_RATE=5.80\n"
            "PROFIT_MARGIN_PCT=30\n",
            encoding="utf-8",
        )


def load_simple_env():
    if os.getenv("DHRU_API_KEY"):
        return
    ensure_env_file()
    for line in ENV_PATH.read_text(encoding="utf-8").splitlines():
        line = line.strip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        k, v = line.split("=", 1)
        os.environ.setdefault(k.strip(), v.strip())


load_simple_env()

app = Flask(__name__)
app.secret_key = os.getenv("FLASK_SECRET_KEY", "sala-vip-gsm-local-secret")

BASE_URL = os.getenv("DHRU_BASE_URL", "https://gsx.info").rstrip("/")
USERNAME = os.getenv("DHRU_USERNAME", "salavipgsm22")
API_KEY = os.getenv("DHRU_API_KEY", "")
ENDPOINT = BASE_URL if BASE_URL.endswith("/api/index.php") else f"{BASE_URL}/api/index.php"

MANUAL_TOOLS = [
    {"id": "tool-unlocktool", "name": "UnlockTool — Aluguel / Ativação", "group": "Ferramentas / Aluguel", "time": "Sob consulta", "price_brl": 0.0, "mode": "whatsapp"},
    {"id": "tool-chimera", "name": "Chimera Tool — Licença / Créditos", "group": "Ferramentas / Aluguel", "time": "Sob consulta", "price_brl": 0.0, "mode": "whatsapp"},
    {"id": "tool-tsm", "name": "TSM Tool — Aluguel / Ativação", "group": "Ferramentas / Aluguel", "time": "Sob consulta", "price_brl": 0.0, "mode": "whatsapp"},
    {"id": "tool-dft", "name": "DFT Pro — Aluguel / Licença", "group": "Ferramentas / Aluguel", "time": "Sob consulta", "price_brl": 0.0, "mode": "whatsapp"},
    {"id": "tool-octopus", "name": "Octopus Box / Digital — Créditos", "group": "Ferramentas / Aluguel", "time": "Sob consulta", "price_brl": 0.0, "mode": "whatsapp"},
    {"id": "tool-amt", "name": "AMT (Android Multi Tool) — Créditos", "group": "Ferramentas / Aluguel", "time": "Sob consulta", "price_brl": 0.0, "mode": "whatsapp"},
    {"id": "tool-pandora", "name": "Pandora Box / Digital — Licença", "group": "Ferramentas / Aluguel", "time": "Sob consulta", "price_brl": 0.0, "mode": "whatsapp"},
]

HTML_TEMPLATE = """<!DOCTYPE html>
<html lang="pt-BR">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Sala VIP GSM — Painel Único</title>
  <style>
    :root {
      --bg: #0b0d12; --card: #131720; --card2: #1a202c;
      --gold: #d4af37; --text: #f3f4f6; --muted: #9ca3af;
      --border: #283042; --warn: #f59e0b;
    }
    * { box-sizing: border-box; margin: 0; padding: 0; font-family: system-ui, sans-serif; }
    body { background: var(--bg); color: var(--text); }
    header {
      background: var(--card); border-bottom: 1px solid var(--border);
      padding: 14px 24px; display: flex; flex-wrap: wrap; gap: 12px;
      align-items: center; justify-content: space-between;
    }
    .brand { display: flex; align-items: center; gap: 10px; }
    .gear { width: 22px; height: 22px; border-radius: 50%; border: 3px solid var(--gold); }
    .brand b { color: var(--gold); font-size: 1.1rem; }
    .nav-actions { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
    .pill { background: var(--card2); border: 1px solid var(--border); padding: 6px 12px; border-radius: 8px; font-size: 0.86rem; }
    .pill.gold { border-color: var(--gold); color: var(--gold); font-weight: 700; }
    button, input, select { border-radius: 8px; border: 1px solid var(--border); padding: 9px 12px; font-size: 0.9rem; }
    input, select { background: var(--card2); color: var(--text); }
    button { background: var(--gold); color: #111; font-weight: 700; cursor: pointer; border: none; }
    button.sec { background: var(--card2); color: var(--text); border: 1px solid var(--border); font-weight: 500; }
    .hero {
      max-width: 1280px; margin: 18px auto 0; padding: 0 20px;
      display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 12px;
    }
    .kpi { background: var(--card); border: 1px solid var(--border); border-radius: 12px; padding: 14px; }
    .kpi small { color: var(--muted); display: block; margin-bottom: 4px; }
    .kpi strong { color: var(--gold); font-size: 1.05rem; }
    main { max-width: 1280px; margin: 18px auto 28px; padding: 0 20px; display: grid; grid-template-columns: 1.7fr 1fr; gap: 18px; }
    @media (max-width: 960px) { main { grid-template-columns: 1fr; } }
    .card { background: var(--card); border: 1px solid var(--border); border-radius: 12px; padding: 18px; margin-bottom: 16px; }
    h2 { color: var(--gold); font-size: 1.02rem; margin-bottom: 12px; }
    .row { display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 10px; }
    .row > * { flex: 1; min-width: 135px; }
    .table-wrap { max-height: 460px; overflow: auto; border: 1px solid var(--border); border-radius: 8px; }
    table { width: 100%; border-collapse: collapse; font-size: 0.85rem; }
    th, td { padding: 9px 10px; border-bottom: 1px solid var(--border); text-align: left; }
    th { position: sticky; top: 0; background: var(--card2); color: var(--gold); }
    tr:hover td { background: rgba(212, 175, 55, 0.12); cursor: pointer; }
    .warn { background: rgba(245, 158, 11, 0.12); border: 1px solid var(--warn); color: #fcd34d; padding: 10px; border-radius: 8px; font-size: 0.84rem; margin-bottom: 10px; }
    pre { background: var(--bg); border: 1px solid var(--border); padding: 10px; border-radius: 8px; font-size: 0.78rem; max-height: 200px; overflow: auto; white-space: pre-wrap; }
    footer { max-width: 1280px; margin: 0 auto 28px; padding: 0 20px; display: flex; justify-content: space-between; flex-wrap: wrap; color: var(--muted); font-size: 0.88rem; }
    footer a { color: var(--gold); text-decoration: none; font-weight: 700; }
  </style>
</head>
<body>
  <header>
    <div class="brand"><span class="gear"></span><b>Sala VIP GSM</b></div>
    <div class="nav-actions" id="authBar">
      <span class="pill gold">Carteira: $0.00</span>
      <button class="sec" onclick="openAuth('login')">Entrar</button>
      <button onclick="openAuth('register')">Criar Conta</button>
    </div>
  </header>
  <section class="hero">
    <div class="kpi"><small>Cotação USD/BRL</small><strong id="kpiRate">-</strong></div>
    <div class="kpi"><small>Margem Configurada</small><strong id="kpiMargin">-</strong></div>
    <div class="kpi"><small>Serviços Carregados</small><strong id="kpiCount">0</strong></div>
    <div class="kpi"><small>Fornecedor</small><strong>gsx.info</strong></div>
  </section>
  <main>
    <section>
      <div class="card">
        <h2>Catálogo de Serviços</h2>
        <div class="row">
          <input id="searchInput" placeholder="Buscar por ID ou nome..." oninput="renderServices()" />
          <select id="groupFilter" onchange="renderServices()"><option value="">Todas as categorias</option></select>
          <button class="sec" onclick="loadServices()">Sincronizar</button>
        </div>
        <div class="table-wrap">
          <table>
            <thead><tr><th>ID</th><th>Serviço</th><th>Prazo</th><th>Venda (USD / BRL)</th></tr></thead>
            <tbody id="servicesBody"><tr><td colspan="4">Carregando...</td></tr></tbody>
          </table>
        </div>
      </div>
      <div class="card">
        <h2>Ferramentas / Aluguel (Atendimento WhatsApp)</h2>
        <div class="warn" style="margin-bottom:12px;">
          Serviços de ativação, créditos e aluguel são confirmados diretamente via WhatsApp (31988122950), sem consumir saldo da API gsx.info.
        </div>
        <div class="table-wrap" style="max-height: 300px;">
          <table>
            <thead>
              <tr>
                <th>Ferramenta</th>
                <th>Prazo</th>
                <th>Valor</th>
                <th>Ação</th>
              </tr>
            </thead>
            <tbody id="manualToolsBody">
              <tr><td colspan="4">Carregando ferramentas...</td></tr>
            </tbody>
          </table>
        </div>
      </div>
      <div class="card">
        <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; margin-bottom:10px;">
          <h2 style="margin:0;">Meus Pedidos</h2>
          <div style="display:flex; gap:8px; align-items:center;">
            <small id="ordersCount" style="color:#9ca3af;">0 pedidos</small>
            <button class="sec" id="btnLoadMoreOrders" style="display:none;" onclick="loadOrders(true)">Carregar mais</button>
          </div>
        </div>
        <div class="table-wrap" style="max-height: 280px;">
          <table>
            <thead><tr><th>#</th><th>Serviço</th><th>IMEI</th><th>Ref ID</th><th>Status</th></tr></thead>
            <tbody id="ordersBody"><tr><td colspan="5">Faça login para ver pedidos.</td></tr></tbody>
          </table>
        </div>
      </div>
    </section>
    <aside>
      <div class="card" id="authBox">
        <h2 id="authTitle">Entrar na Conta</h2>
        <div class="row" id="nameRow" style="display:none;"><input id="authName" placeholder="Seu nome" /></div>
        <div class="row"><input id="authEmail" placeholder="E-mail" /></div>
        <div class="row"><input id="authPass" type="password" placeholder="Senha" /></div>
        <div class="row">
          <button onclick="submitAuth()">Confirmar</button>
          <button class="sec" onclick="toggleAuthMode()">Login / Cadastro</button>
        </div>
      </div>
      <div class="card">
        <h2>Enviar Pedido</h2>
        <div class="warn">Pedidos reais exigem saldo no fornecedor (gsx.info) e na carteira do cliente.</div>
        <div class="row"><input id="orderServiceId" placeholder="Service ID" /><input id="orderPrice" placeholder="Preço USD" readonly /></div>
        <div class="row"><input id="orderServiceName" placeholder="Nome do serviço" readonly /></div>
        <div class="row"><input id="orderImei" placeholder="IMEI / Serial" /></div>
        <button style="width:100%" onclick="placeOrder()">Enviar Pedido</button>
        <h2 style="margin-top:16px;">Consultar Status (getimeiorder)</h2>
        <div class="row"><input id="refInput" placeholder="REFERENCEID" /><button class="sec" onclick="checkStatus()">Consultar</button></div>
        <pre id="apiOutput">Pronto.</pre>
      </div>
      <div class="card" id="adminBox" style="display:none;">
        <h2>Admin — Sala VIP GSM</h2>
        <div class="row"><input id="cfgRate" placeholder="USD/BRL" /><input id="cfgMargin" placeholder="Margem %" /><button class="sec" onclick="saveSettings()">Salvar</button></div>
        <div class="row"><input id="creditEmail" placeholder="E-mail cliente" /><input id="creditAmount" placeholder="Valor USD" /><button onclick="addCredit()">Dar Saldo</button></div>
        <button class="sec" style="width:100%" onclick="checkProviderAccount()">Checar Saldo Master (accountinfo)</button>
      </div>
    </aside>
  </main>
  <footer>
    <span>Sala VIP GSM — Arquivo Único</span>
    <a href="https://wa.me/5531988122950" target="_blank" rel="noopener">WhatsApp: 31988122950</a>
  </footer>
  <script>
    let authMode = "login", currentUser = null, allServices = [];
    const out = (d) => document.getElementById("apiOutput").textContent = typeof d === "string" ? d : JSON.stringify(d, null, 2);
    const esc = (v) => String(v ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
    function openAuth(m) { authMode = m; updateAuthUI(); }
    function toggleAuthMode() { authMode = authMode === "login" ? "register" : "login"; updateAuthUI(); }
    function updateAuthUI() {
      document.getElementById("authTitle").textContent = authMode === "login" ? "Entrar na Conta" : "Criar Conta";
      document.getElementById("nameRow").style.display = authMode === "register" ? "flex" : "none";
    }
    async function submitAuth() {
      const url = authMode === "login" ? "/api/auth/login" : "/api/auth/register";
      const res = await fetch(url, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({
        name: document.getElementById("authName").value.trim(),
        email: document.getElementById("authEmail").value.trim(),
        password: document.getElementById("authPass").value.trim(),
      })});
      const data = await res.json();
      if (!data.ok) return out(data);
      await loadSession(); out("Autenticado.");
    }
    async function logout() { await fetch("/api/auth/logout", { method: "POST" }); await loadSession(); }
    async function loadSession() {
      const data = await (await fetch("/api/session")).json();
      currentUser = data.user;
      const p = data.pricing || {};
      document.getElementById("kpiRate").textContent = `R$ ${Number(p.usd_brl_rate || 0).toFixed(2)}`;
      document.getElementById("kpiMargin").textContent = `${p.profit_margin_pct || 0}%`;
      document.getElementById("cfgRate").value = p.usd_brl_rate || 5.8;
      document.getElementById("cfgMargin").value = p.profit_margin_pct || 30;
      const bar = document.getElementById("authBar");
      if (currentUser) {
        bar.innerHTML = `<span class="pill">${esc(currentUser.email)}</span><span class="pill gold">Carteira: $${Number(currentUser.balance_usd).toFixed(2)}</span><button class="sec" onclick="logout()">Sair</button>`;
        document.getElementById("authBox").style.display = "none";
        document.getElementById("adminBox").style.display = currentUser.role === "admin" ? "block" : "none";
        loadOrders();
      } else {
        bar.innerHTML = `<span class="pill gold">Carteira: $0.00</span><button class="sec" onclick="openAuth('login')">Entrar</button><button onclick="openAuth('register')">Criar Conta</button>`;
        document.getElementById("authBox").style.display = "block";
        document.getElementById("adminBox").style.display = "none";
        ordersOffset = 0;
        document.getElementById("ordersBody").innerHTML = '<tr><td colspan="5">Faça login para ver pedidos.</td></tr>';
        document.getElementById("ordersCount").textContent = "0 pedidos";
        document.getElementById("btnLoadMoreOrders").style.display = "none";
      }
    }
    async function loadServices() {
      const data = await (await fetch("/api/services")).json();
      if (!data.ok) return out(data);
      let tools = [];
      try {
        const manual = await (await fetch("/api/manual-tools")).json();
        if (manual.ok) tools = manual.tools || [];
      } catch (e) {}
      allServices = [...tools, ...(data.services || [])];
      document.getElementById("kpiCount").textContent = allServices.length;
      const groups = [...new Set(allServices.map(s => s.group).filter(Boolean))].sort();
      const sel = document.getElementById("groupFilter"), cur = sel.value;
      sel.innerHTML = '<option value="">Todas as categorias</option>' + groups.map(g => `<option value="${esc(g)}">${esc(g)}</option>`).join("");
      sel.value = cur;
      renderServices();
    }
    let manualToolsList = [];
    function renderManualTools(tools) {
      const tb = document.getElementById("manualToolsBody");
      tb.innerHTML = tools.length ? tools.map(t => {
        const valor = Number(t.price_brl) > 0 ? "R$ " + Number(t.price_brl).toFixed(2) : "Sob consulta";
        return `<tr><td>${esc(t.name)}</td><td>${esc(t.time)}</td><td>${esc(valor)}</td><td><button class="sec" type="button" onclick="consultarFerramenta('${esc(t.id)}')">Consultar</button></td></tr>`;
      }).join("") : '<tr><td colspan="4">Nenhuma ferramenta.</td></tr>';
    }
    async function loadManualTools() {
      const manual = await (await fetch("/api/manual-tools")).json();
      if (!manual.ok) {
        document.getElementById("manualToolsBody").innerHTML = `<tr><td colspan="4">${esc(manual.error || "Falha ao carregar.")}</td></tr>`;
        return;
      }
      manualToolsList = manual.tools || [];
      renderManualTools(manualToolsList);
    }
    function consultarFerramenta(id) {
      const t = manualToolsList.find(item => String(item.id) === String(id));
      if (!t) return;
      const texto = encodeURIComponent("Olá, quero consultar: " + t.name);
      window.open("https://wa.me/5531988122950?text=" + texto, "_blank", "noopener");
      out("Consulta aberta no WhatsApp. Nenhum pedido foi enviado ao fornecedor.");
    }
    function renderServices() {
      const q = document.getElementById("searchInput").value.toLowerCase().trim(), g = document.getElementById("groupFilter").value;
      const rows = allServices.filter(s => (!g || s.group === g) && (!q || String(s.id).toLowerCase().includes(q) || String(s.name).toLowerCase().includes(q))).slice(0, 200);
      const tb = document.getElementById("servicesBody");
      tb.innerHTML = rows.length ? rows.map(s => `<tr onclick="selectService('${esc(s.id)}')"><td>${esc(s.id)}</td><td><b>${esc(s.name)}</b><br><small style="color:#9ca3af">${esc(s.group)}</small></td><td>${esc(s.time)}</td><td>${s.mode === "whatsapp" ? "Sob consulta" : "$" + Number(s.price_usd).toFixed(2) + " / R$ " + Number(s.price_brl).toFixed(2)}</td></tr>`).join("") : '<tr><td colspan="4">Nenhum serviço.</td></tr>';
    }
    function selectService(id) {
      const s = allServices.find(item => String(item.id) === String(id));
      if (!s) return;
      document.getElementById("orderServiceId").value = s.id;
      document.getElementById("orderPrice").value = s.mode === "whatsapp" ? "Sob consulta" : s.price_usd;
      document.getElementById("orderServiceName").value = s.name;
    }
    let ordersOffset = 0;
    const ORDERS_PAGE_SIZE = 50;

    async function loadOrders(append = false) {
      if (!currentUser) return;
      if (!append) ordersOffset = 0;

      const data = await (await fetch(`/api/orders?limit=${ORDERS_PAGE_SIZE}&offset=${ordersOffset}`)).json();
      if (!data.ok) return out(data);

      const orders = data.orders || [];
      const tb = document.getElementById("ordersBody");
      const btn = document.getElementById("btnLoadMoreOrders");
      const countEl = document.getElementById("ordersCount");

      const htmlRows = orders.map(o =>
        `<tr><td>${esc(o.id)}</td><td>${esc(o.service_name)}</td><td>${esc(o.imei)}</td><td>${esc(o.reference_id || "-")}</td><td>${esc(o.status)}</td></tr>`
      ).join("");

      if (append) {
        if (ordersOffset === 0) tb.innerHTML = "";
        tb.insertAdjacentHTML("beforeend", htmlRows);
      } else {
        tb.innerHTML = htmlRows || '<tr><td colspan="5">Sem pedidos.</td></tr>';
      }

      ordersOffset += orders.length;
      countEl.textContent = `${ordersOffset} de ${data.total ?? ordersOffset}`;
      btn.style.display = data.has_more ? "inline-block" : "none";
    }
    async function placeOrder() {
      const serviceId = document.getElementById("orderServiceId").value.trim();
      const servico = allServices.find(item => String(item.id) === serviceId);
      if (servico && servico.mode === "whatsapp") {
        const texto = encodeURIComponent("Olá, quero consultar: " + servico.name);
        window.open("https://wa.me/5531988122950?text=" + texto, "_blank", "noopener");
        out("Consulta aberta no WhatsApp. Nenhum pedido foi enviado ao fornecedor.");
        return;
      }
      const res = await fetch("/api/orders/place", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({
        service_id: serviceId,
        imei: document.getElementById("orderImei").value.trim(),
      })});
      out(await res.json()); loadSession(); loadOrders();
    }
    async function checkStatus() {
      const res = await fetch("/api/orders/status", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ reference_id: document.getElementById("refInput").value.trim() }) });
      out(await res.json()); loadOrders();
    }
    async function saveSettings() {
      const res = await fetch("/api/settings", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ usd_brl_rate: document.getElementById("cfgRate").value.trim(), profit_margin_pct: document.getElementById("cfgMargin").value.trim() }) });
      out(await res.json()); loadSession(); loadServices();
    }
    async function addCredit() {
      const res = await fetch("/api/admin/credit", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ email: document.getElementById("creditEmail").value.trim(), amount_usd: document.getElementById("creditAmount").value.trim() }) });
      out(await res.json()); loadSession();
    }
    async function checkProviderAccount() { out(await (await fetch("/api/provider/account")).json()); }
    loadSession(); loadServices(); loadManualTools();
  </script>
</body>
</html>
"""


def get_db():
    if "db" not in g:
        g.db = sqlite3.connect(DB_PATH)
        g.db.row_factory = sqlite3.Row
    return g.db


@app.teardown_appcontext
def close_db(error):
    db = g.pop("db", None)
    if db is not None:
        db.close()


def init_db():
    db = sqlite3.connect(DB_PATH)
    db.executescript(
        """
        CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, email TEXT NOT NULL UNIQUE,
            password_hash TEXT NOT NULL, role TEXT NOT NULL DEFAULT 'client', balance_usd REAL NOT NULL DEFAULT 0.0
        );
        CREATE TABLE IF NOT EXISTS settings (key TEXT PRIMARY KEY, value TEXT NOT NULL);
        CREATE TABLE IF NOT EXISTS orders (
            id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, service_id TEXT NOT NULL,
            service_name TEXT NOT NULL, imei TEXT NOT NULL, reference_id TEXT DEFAULT '',
            price_usd REAL NOT NULL DEFAULT 0.0, status TEXT NOT NULL DEFAULT 'PENDING'
        );
        """
    )
    db.execute("INSERT OR IGNORE INTO settings (key, value) VALUES ('usd_brl_rate', ?)", (os.getenv("USD_BRL_RATE", "5.80"),))
    db.execute("INSERT OR IGNORE INTO settings (key, value) VALUES ('profit_margin_pct', ?)", (os.getenv("PROFIT_MARGIN_PCT", "30"),))
    if not db.execute("SELECT id FROM users WHERE email = 'admin@salavipgsm.local'").fetchone():
        db.execute(
            "INSERT INTO users (name, email, password_hash, role, balance_usd) VALUES (?, ?, ?, 'admin', 0.0)",
            ("Admin Sala VIP", "admin@salavipgsm.local", generate_password_hash("SalaVip@2026")),
        )
    db.commit()
    db.close()


def login_required(fn):
    @wraps(fn)
    def w(*a, **kw):
        if "user_id" not in session:
            return jsonify({"ok": False, "error": "Faça login."}), 401
        return fn(*a, **kw)
    return w


def admin_required(fn):
    @wraps(fn)
    def w(*a, **kw):
        if session.get("role") != "admin":
            return jsonify({"ok": False, "error": "Acesso admin."}), 403
        return fn(*a, **kw)
    return w


def dhru_call(action: str, extra: dict | None = None) -> dict:
    if not API_KEY or API_KEY == "SUA_API_ACCESS_KEY":
        raise RuntimeError("Configure DHRU_API_KEY no arquivo .env")
    payload = {"username": USERNAME, "apiaccesskey": API_KEY, "action": action, "requestformat": "JSON"}
    if extra:
        payload.update(extra)
    r = requests.post(ENDPOINT, data=payload, headers={"User-Agent": "Mozilla/5.0 (SalaVipGSM-Single/1.0)"}, timeout=25)
    r.raise_for_status()
    return r.json()


def bloco_sucesso(dados: dict) -> dict:
    sucesso = dados.get("SUCCESS") if isinstance(dados, dict) else None
    if isinstance(sucesso, list) and sucesso and isinstance(sucesso[0], dict):
        return sucesso[0]
    if isinstance(sucesso, dict):
        return sucesso
    return dados if isinstance(dados, dict) else {}


def mensagem_erro(dados: dict) -> str | None:
    erro = dados.get("ERROR") if isinstance(dados, dict) else None
    if not erro:
        return None
    if isinstance(erro, list) and erro:
        item = erro[0]
        if isinstance(item, dict):
            return str(item.get("MESSAGE") or item.get("message") or "A API recusou a solicitação.")
        return str(item)
    if isinstance(erro, dict):
        return str(erro.get("MESSAGE") or erro.get("message") or "A API recusou a solicitação.")
    return str(erro)


def parse_account(dados: dict) -> dict:
    origem = bloco_sucesso(dados)
    bloco = origem.get("AccountInfo") or origem.get("AccoutInfo") or dados.get("AccountInfo") or dados.get("AccoutInfo") or {}
    if isinstance(bloco, list) and bloco:
        bloco = bloco[0]
    if not isinstance(bloco, dict):
        bloco = {}
    raw_credit = bloco.get("creditraw", bloco.get("credit", "0"))
    try:
        saldo = float(str(raw_credit).replace("$", "").strip())
    except ValueError:
        saldo = 0.0
    return {
        "email": bloco.get("mail", ""),
        "currency": bloco.get("currency", "USD"),
        "credit": bloco.get("credit", "$0.000"),
        "saldo_numerico": saldo,
        "tem_saldo": saldo > 0,
    }


def get_pricing():
    rows = get_db().execute("SELECT key, value FROM settings").fetchall()
    cfg = {r["key"]: r["value"] for r in rows}
    return {"usd_brl_rate": float(cfg.get("usd_brl_rate", "5.80")), "profit_margin_pct": float(cfg.get("profit_margin_pct", "30"))}


def parameters_xml(pares: dict) -> str:
    miolo = "".join(f"<{chave}>{escape(str(valor))}</{chave}>" for chave, valor in pares.items())
    return f"<PARAMETERS>{miolo}</PARAMETERS>"


def extract_services(data: dict, pricing: dict) -> list:
    raiz = bloco_sucesso(data)
    lista = raiz.get("LIST") if isinstance(raiz.get("LIST"), dict) else raiz
    mult = 1.0 + (pricing["profit_margin_pct"] / 100.0)
    rate = pricing["usd_brl_rate"]
    out = []
    if not isinstance(lista, dict):
        return out
    for chave, valor in lista.items():
        if not isinstance(valor, dict) or not isinstance(valor.get("SERVICES"), dict):
            continue
        grupo = valor.get("GROUPNAME") or chave
        for sid, srv in valor["SERVICES"].items():
            if not isinstance(srv, dict):
                continue
            try:
                custo = float(str(srv.get("CREDIT", "0")).replace("$", "").strip())
            except ValueError:
                custo = 0.0
            venda_usd = round(custo * mult, 4)
            out.append({
                "id": str(srv.get("SERVICEID") or sid),
                "name": srv.get("SERVICENAME", ""),
                "group": srv.get("GROUPNAME") or grupo,
                "time": srv.get("TIME", "-"),
                "cost_usd": custo,
                "price_usd": venda_usd,
                "price_brl": round(venda_usd * rate, 2),
            })
    out.sort(key=lambda item: (str(item["group"]).lower(), str(item["name"]).lower()))
    return out


def servicos_publicos(servicos: list) -> list:
    return [{k: v for k, v in item.items() if k != "cost_usd"} for item in servicos]


@app.route("/")
def index():
    return render_template_string(HTML_TEMPLATE)


@app.route("/api/auth/register", methods=["POST"])
def register():
    b = request.get_json(silent=True) or {}
    name, email, pwd = str(b.get("name", "")).strip(), str(b.get("email", "")).strip().lower(), str(b.get("password", "")).strip()
    if len(name) < 2 or "@" not in email or len(pwd) < 6:
        return jsonify({"ok": False, "error": "Dados inválidos."}), 400
    try:
        cur = get_db().execute("INSERT INTO users (name, email, password_hash) VALUES (?, ?, ?)", (name, email, generate_password_hash(pwd)))
        get_db().commit()
        session["user_id"], session["role"] = cur.lastrowid, "client"
        return jsonify({"ok": True})
    except sqlite3.IntegrityError:
        return jsonify({"ok": False, "error": "E-mail já existe."}), 409


@app.route("/api/auth/login", methods=["POST"])
def login():
    b = request.get_json(silent=True) or {}
    u = get_db().execute("SELECT * FROM users WHERE email = ?", (str(b.get("email", "")).strip().lower(),)).fetchone()
    if not u or not check_password_hash(u["password_hash"], str(b.get("password", "")).strip()):
        return jsonify({"ok": False, "error": "Credenciais inválidas."}), 401
    session["user_id"], session["role"] = u["id"], u["role"]
    return jsonify({"ok": True})


@app.route("/api/auth/logout", methods=["POST"])
def logout():
    session.clear()
    return jsonify({"ok": True})


@app.route("/api/session")
def api_session():
    user = None
    if "user_id" in session:
        u = get_db().execute("SELECT id, name, email, role, balance_usd FROM users WHERE id = ?", (session["user_id"],)).fetchone()
        if u:
            user = dict(u)
    return jsonify({"ok": True, "user": user, "pricing": get_pricing()})


@app.route("/api/settings", methods=["POST"])
@login_required
@admin_required
def save_settings():
    b = request.get_json(silent=True) or {}
    try:
        rate = float(b.get("usd_brl_rate", 5.8))
        margin = float(b.get("profit_margin_pct", 30))
    except (TypeError, ValueError):
        return jsonify({"ok": False, "error": "Cotação ou margem inválida."}), 400
    if rate <= 0 or margin < 0:
        return jsonify({"ok": False, "error": "Cotação ou margem inválida."}), 400
    db = get_db()
    db.execute("INSERT OR REPLACE INTO settings (key, value) VALUES ('usd_brl_rate', ?)", (str(rate),))
    db.execute("INSERT OR REPLACE INTO settings (key, value) VALUES ('profit_margin_pct', ?)", (str(margin),))
    db.commit()
    return jsonify({"ok": True})


@app.route("/api/admin/credit", methods=["POST"])
@login_required
@admin_required
def add_credit():
    b = request.get_json(silent=True) or {}
    email = str(b.get("email", "")).strip().lower()
    try:
        amount = float(b.get("amount_usd", 0))
    except (TypeError, ValueError):
        return jsonify({"ok": False, "error": "Valor inválido."}), 400
    if not email or amount <= 0:
        return jsonify({"ok": False, "error": "Informe e-mail e um valor maior que zero."}), 400
    db = get_db()
    user = db.execute("SELECT id, balance_usd FROM users WHERE email = ?", (email,)).fetchone()
    if not user:
        return jsonify({"ok": False, "error": "Cliente não encontrado."}), 404
    db.execute("UPDATE users SET balance_usd = balance_usd + ? WHERE id = ?", (amount, user["id"]))
    db.commit()
    atualizado = db.execute("SELECT email, balance_usd FROM users WHERE id = ?", (user["id"],)).fetchone()
    return jsonify({"ok": True, "email": atualizado["email"], "balance_usd": atualizado["balance_usd"]})


@app.route("/api/provider/account")
@login_required
@admin_required
def provider_account():
    try:
        raw = dhru_call("accountinfo")
        erro = mensagem_erro(raw)
        if erro:
            return jsonify({"ok": False, "error": erro}), 502
        return jsonify({"ok": True, "account": parse_account(raw)})
    except Exception as e:
        return jsonify({"ok": False, "error": str(e)}), 500


@app.route("/api/manual-tools")
def manual_tools():
    return jsonify({"ok": True, "tools": MANUAL_TOOLS})


@app.route("/api/services")
def services():
    try:
        pricing = get_pricing()
        raw = dhru_call("imeiservicelist")
        erro = mensagem_erro(raw)
        if erro:
            return jsonify({"ok": False, "error": erro}), 502
        return jsonify({"ok": True, "services": servicos_publicos(extract_services(raw, pricing))})
    except Exception as e:
        return jsonify({"ok": False, "error": str(e)}), 500


@app.route("/api/orders")
@login_required
def orders():
    try:
        limit = max(1, min(int(request.args.get("limit", 50)), 1000))
        offset = max(0, int(request.args.get("offset", 0)))
    except ValueError:
        limit, offset = 50, 0

    db = get_db()
    if session.get("role") == "admin":
        total = db.execute("SELECT COUNT(*) AS c FROM orders").fetchone()["c"]
        rows = db.execute(
            "SELECT * FROM orders ORDER BY id DESC LIMIT ? OFFSET ?",
            (limit, offset),
        ).fetchall()
    else:
        total = db.execute(
            "SELECT COUNT(*) AS c FROM orders WHERE user_id = ?",
            (session["user_id"],),
        ).fetchone()["c"]
        rows = db.execute(
            "SELECT * FROM orders WHERE user_id = ? ORDER BY id DESC LIMIT ? OFFSET ?",
            (session["user_id"], limit, offset),
        ).fetchall()

    return jsonify({
        "ok": True,
        "orders": [dict(r) for r in rows],
        "total": total,
        "offset": offset,
        "limit": limit,
        "has_more": (offset + len(rows)) < total,
    })


@app.route("/api/orders/place", methods=["POST"])
@login_required
def place_order():
    b = request.get_json(silent=True) or {}
    service_id = str(b.get("service_id", "")).strip()
    imei = "".join(str(b.get("imei", "")).split())
    if service_id.startswith("tool-"):
        return jsonify({"ok": False, "error": "Este item é sob consulta. Fale pelo WhatsApp 31988122950."}), 400
    if not service_id or not imei:
        return jsonify({"ok": False, "error": "Informe Service ID e IMEI/Serial."}), 400
    if len(imei) < 8 or len(imei) > 20 or not imei.isalnum():
        return jsonify({"ok": False, "error": "IMEI ou serial inválido."}), 400
    try:
        pricing = get_pricing()
        catalogo = extract_services(dhru_call("imeiservicelist"), pricing)
        servico = next((item for item in catalogo if item["id"] == service_id), None)
        if not servico:
            return jsonify({"ok": False, "error": "Serviço não encontrado."}), 404
        conta = parse_account(dhru_call("accountinfo"))
        if conta["saldo_numerico"] <= 0:
            return jsonify({"ok": False, "error": "Saldo zerado ($0.000) no fornecedor. O pedido não foi enviado."}), 400
        if conta["saldo_numerico"] < servico["cost_usd"]:
            return jsonify({"ok": False, "error": "Saldo do fornecedor insuficiente para este serviço."}), 400
        db = get_db()
        usuario = db.execute("SELECT id, balance_usd FROM users WHERE id = ?", (session["user_id"],)).fetchone()
        if not usuario or usuario["balance_usd"] < servico["price_usd"]:
            return jsonify({"ok": False, "error": "Saldo da carteira insuficiente."}), 400
        raw = dhru_call("placeimeiorder", {"parameters": parameters_xml({"ID": service_id, "IMEI": imei})})
        erro = mensagem_erro(raw)
        if erro:
            return jsonify({"ok": False, "error": erro}), 502
        bloco = bloco_sucesso(raw)
        referencia = str(bloco.get("REFERENCEID") or bloco.get("referenceid") or "").strip()
        db.execute(
            "UPDATE users SET balance_usd = balance_usd - ? WHERE id = ? AND balance_usd >= ?",
            (servico["price_usd"], usuario["id"], servico["price_usd"]),
        )
        db.execute(
            "INSERT INTO orders (user_id, service_id, service_name, imei, reference_id, price_usd, status) VALUES (?, ?, ?, ?, ?, ?, ?)",
            (usuario["id"], servico["id"], servico["name"], imei, referencia, servico["price_usd"], "PENDING"),
        )
        db.commit()
        return jsonify({"ok": True, "reference_id": referencia, "message": bloco.get("MESSAGE") or "Pedido enviado."})
    except Exception as e:
        return jsonify({"ok": False, "error": str(e)}), 500


@app.route("/api/orders/status", methods=["POST"])
@login_required
def order_status():
    b = request.get_json(silent=True) or {}
    referencia = str(b.get("reference_id", "")).strip()
    if not referencia:
        return jsonify({"ok": False, "error": "Informe o REFERENCEID."}), 400
    db = get_db()
    pedido = db.execute("SELECT * FROM orders WHERE reference_id = ?", (referencia,)).fetchone()
    if not pedido:
        return jsonify({"ok": False, "error": "Pedido não encontrado."}), 404
    if session.get("role") != "admin" and pedido["user_id"] != session["user_id"]:
        return jsonify({"ok": False, "error": "Pedido não encontrado."}), 404
    try:
        raw = dhru_call("getimeiorder", {"parameters": parameters_xml({"ID": referencia})})
        erro = mensagem_erro(raw)
        if erro:
            return jsonify({"ok": False, "error": erro}), 502
        bloco = bloco_sucesso(raw)
        codigo = str(bloco.get("STATUS", "")).strip()
        nomes = {"0": "Novo", "1": "Em processamento", "2": "Em processamento", "3": "Rejeitado", "4": "Concluído"}
        status = nomes.get(codigo, codigo or "PENDING")
        db.execute("UPDATE orders SET status = ? WHERE id = ?", (status, pedido["id"]))
        db.commit()
        return jsonify({
            "ok": True,
            "reference_id": referencia,
            "status": status,
            "result": bloco.get("CODE") or "",
            "comments": bloco.get("COMMENTS") or "",
        })
    except Exception as e:
        return jsonify({"ok": False, "error": str(e)}), 500


init_db()

if __name__ == "__main__":
    port = int(os.environ.get("PORT", 5000))
    app.run(host="0.0.0.0", port=port, debug=False)
