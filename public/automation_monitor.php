<?php
require __DIR__ . '/_bootstrap.php';

$cfg = foxgreen_load_config();
$user = foxgreen_require_auth_or_redirect();
$client = foxgreen_station_slug((string)($_GET['client'] ?? 'betvip'));
if ($client === '') $client = 'betvip';
if (!in_array($client, ['betvip', 'anagaming'], true)) $client = 'betvip';
$automation = foxgreen_station_slug((string)($_GET['automation'] ?? 'child_solved_notify_parent'));
if (!in_array($automation, ['close_ticket_after_solved', 'child_solved_notify_parent', 'whatsapp_group_report'], true)) {
  $automation = 'child_solved_notify_parent';
}
if ($client === 'anagaming' && $automation === 'close_ticket_after_solved') {
  $automation = 'child_solved_notify_parent';
}

function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

function fg_tail_lines(string $path, int $lines = 120): array {
  if (!is_file($path)) return [];
  $fp = @fopen($path, 'rb');
  if (!$fp) return [];
  $buffer = '';
  $chunkSize = 8192;
  $pos = -1;
  $lineCount = 0;
  fseek($fp, 0, SEEK_END);
  $fileSize = ftell($fp);
  while ($fileSize + $pos >= 0 && $lineCount <= $lines) {
    $seek = max($fileSize + $pos - $chunkSize, 0);
    $read = ($fileSize + $pos) - $seek;
    fseek($fp, $seek, SEEK_SET);
    $chunk = fread($fp, $read);
    if ($chunk === false) break;
    $buffer = $chunk . $buffer;
    $lineCount = substr_count($buffer, "\n");
    $pos -= $chunkSize;
    if ($seek === 0) break;
  }
  fclose($fp);
  $all = preg_split("/\r\n|\n|\r/", trim($buffer));
  if (!is_array($all)) return [];
  return array_slice($all, -$lines);
}

function fg_extract_errors(array $lines, string $station, string $automation): array {
  $out = [];
  foreach ($lines as $line) {
    $s = (string)$line;
    $isErr = (stripos($s, 'failed') !== false || stripos($s, 'error') !== false);
    if (!$isErr) continue;

    if ($automation === 'child_solved_notify_parent') {
      if (strpos($s, 'child_solved') === false) continue;
      if (strpos($s, "station=$station") === false && $station !== 'betvip') continue;
      if (preg_match('/child_id=(\d+)/', $s, $m) !== 1) continue;
      $id = (int)$m[1];
      if ($id <= 0) continue;
      $out[$id] = ['id' => $id, 'line' => $s];
      continue;
    }

    if ($automation === 'close_ticket_after_solved') {
      if (strpos($s, 'close failed') === false && strpos($s, 'ticket fetch failed') === false) continue;
      if (preg_match('/ticket_id=(\d+)/', $s, $m) !== 1) continue;
      $id = (int)$m[1];
      if ($id <= 0) continue;
      $out[$id] = ['id' => $id, 'line' => $s];
      continue;
    }

    if ($automation === 'whatsapp_group_report') {
      if (strpos($s, 'send_failed') === false && strpos($s, 'whatsapp_group ok=0') === false && strpos($s, 'telegram_send ok=0') === false) continue;
      $id = crc32($s);
      $out[$id] = ['id' => $id, 'line' => $s];
      continue;
    }
  }
  $rows = array_values($out);
  usort($rows, fn($a, $b) => ((int)$b['id']) <=> ((int)$a['id']));
  return $rows;
}

function fg_client_webhook_id(PDO $pdo, string $slug, string $automation): string {
  $settingKey = $automation === 'close_ticket_after_solved'
    ? 'CLOSE_AFTER_SOLVED_WEBHOOK_ID'
    : 'CHILD_SOLVED_WEBHOOK_ID';
  $st = $pdo->prepare("
    SELECT cs.setting_value
    FROM client_settings cs
    JOIN clients c ON c.id = cs.client_id
    WHERE c.slug = :slug AND cs.setting_key = :setting_key
    LIMIT 1
  ");
  $st->execute([':slug' => $slug, ':setting_key' => $settingKey]);
  $v = $st->fetchColumn();
  return is_string($v) ? trim($v) : '';
}

function fg_webhook_status(array $cfg, string $station, string $webhookId): array {
  if ($webhookId === '') return ['ok' => false, 'error' => 'missing_webhook_id'];
  $creds = foxgreen_zendesk_credentials_for_station($cfg, $station);
  $subdomain = (string)($creds['subdomain'] ?? '');
  $email = (string)($creds['email'] ?? '');
  $apiToken = (string)($creds['api_token'] ?? '');
  if ($subdomain === '' || $email === '' || $apiToken === '') {
    return ['ok' => false, 'error' => 'missing_zendesk_credentials'];
  }
  $auth = base64_encode($email . '/token:' . $apiToken);
  $base = 'https://' . $subdomain . '.zendesk.com/api/v2';
  $headers = [
    'Authorization: Basic ' . $auth,
    'Content-Type: application/json',
    'Accept: application/json',
    'Zendesk-Api-Version: 2023-02-01',
  ];
  $r = foxgreen_http_json('GET', $base . '/webhooks/' . rawurlencode($webhookId), $headers, null);
  if ($r['code'] < 200 || $r['code'] >= 300) {
    return ['ok' => false, 'error' => 'http_error', 'http_code' => $r['code'], 'raw' => substr((string)$r['raw'], 0, 300)];
  }
  $data = json_decode((string)$r['raw'], true);
  if (!is_array($data)) return ['ok' => false, 'error' => 'invalid_json'];
  $w = $data['webhook'] ?? [];
  return [
    'ok' => true,
    'id' => (string)($w['id'] ?? $webhookId),
    'name' => (string)($w['name'] ?? ''),
    'status' => (string)($w['status'] ?? ''),
    'endpoint' => (string)($w['endpoint'] ?? ''),
    'http_method' => (string)($w['http_method'] ?? ''),
    'request_format' => (string)($w['request_format'] ?? ''),
  ];
}

$pdo = foxgreen_hub_pdo($cfg);
if (!$pdo) {
  foxgreen_json_response(500, ['error' => 'hub_db_unavailable']);
  exit;
}

$clientName = $client === 'anagaming' ? 'Ana Gaming' : 'BetVip';
$logDir = (string)($cfg['LOG_DIR'] ?? (foxgreen_base_dir() . '/log'));
$runnerLog = rtrim($logDir, '/') . '/runner.log';
$webhookLog = rtrim($logDir, '/') . '/webhook.log';
$flashLog = rtrim($logDir, '/') . '/flash_report.log';
$waGroupLog = rtrim($logDir, '/') . '/whatsapp_group.log';
$runnerLines = fg_tail_lines($runnerLog, 150);
$webhookLines = fg_tail_lines($webhookLog, 150);
$flashLines = fg_tail_lines($flashLog, 150);
$waGroupLines = fg_tail_lines($waGroupLog, 150);
$errors = fg_extract_errors($automation === 'whatsapp_group_report' ? $waGroupLines : $runnerLines, $client, $automation);

$webhookId = fg_client_webhook_id($pdo, $client, $automation);
if ($webhookId === '') {
  if ($automation === 'child_solved_notify_parent') {
    $webhookId = $client === 'anagaming'
      ? '01KK40VFSDYFVG5ZXA999WBBFY'
      : '01KHHFRJ0AZCZ62VRNGYNVPRM4';
  }
}
$webhookInfo = ($automation === 'whatsapp_group_report')
  ? ['ok' => true, 'name' => 'N/A (automação por cron)', 'status' => 'active']
  : fg_webhook_status($cfg, $client, $webhookId);
$retryBase = 'retry_child_solved_parent.php?station=' . rawurlencode($client);
$clearRedirect = 'automation_monitor.php?client=' . rawurlencode($client) . '&automation=' . rawurlencode($automation);
$titleMap = [
  'close_ticket_after_solved' => 'Fechar chamado após 45 segundos',
  'child_solved_notify_parent' => 'Filho resolvido -> Comentário interno + tag no pai',
  'whatsapp_group_report' => 'Envio de mensagem no grupo WhatsApp (10 min)',
];
$automationTitle = $titleMap[$automation] ?? $automation;

header('Content-Type: text/html; charset=UTF-8');
?>
<!doctype html>
<html lang="pt-BR">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Monitor - <?php echo h($clientName); ?></title>
  <style>
    body{font-family:Arial,sans-serif;background:#0f172a;color:#e2e8f0;margin:0}
    .layout{display:flex;min-height:100vh}
    .sidebar{width:240px;background:#0b1220;border-right:1px solid #243244;padding:16px;box-sizing:border-box}
    .nav{display:flex;flex-direction:column;gap:8px}
    .nav a{display:block;padding:10px 12px;border-radius:8px;text-decoration:none;color:#cbd5e1;background:#111827;border:1px solid #243244}
    .nav a:hover{background:#1f2937;color:#fff}
    .main{flex:1;padding:16px}
    .card{background:#111827;border:1px solid #334155;border-radius:12px;padding:16px;margin-bottom:14px}
    h1,h2{margin:0 0 10px 0}
    .muted{color:#94a3b8;font-size:12px}
    .ok{color:#34d399}.bad{color:#f87171}
    code{background:#0b1220;border:1px solid #243244;padding:1px 6px;border-radius:6px}
    table{width:100%;border-collapse:collapse}
    th,td{border-bottom:1px solid #243244;padding:8px;text-align:left;font-size:13px}
    th{color:#cbd5e1}
    .log{background:#0b1220;border:1px solid #243244;border-radius:8px;padding:12px;max-height:300px;overflow:auto;font-family:monospace;font-size:12px;white-space:pre-wrap}
    .btn{display:inline-block;padding:6px 10px;background:#2563eb;color:#fff;border-radius:6px;text-decoration:none;border:0;cursor:pointer}
    .btn.warn{background:#b45309}
    .btn[disabled]{opacity:.55;cursor:not-allowed}
    .actions{display:flex;gap:8px;flex-wrap:wrap}
    .status-chip{display:inline-block;padding:4px 8px;border-radius:999px;font-size:12px;border:1px solid #243244;background:#0b1220}
    .result-box{margin-top:10px;background:#0b1220;border:1px solid #243244;border-radius:8px;padding:10px;font-family:monospace;font-size:12px;white-space:pre-wrap}
    .modal{position:fixed;inset:0;background:rgba(2,6,23,.78);display:none;align-items:center;justify-content:center;z-index:9999}
    .modal.show{display:flex}
    .modal-card{width:min(1100px,95vw);height:min(760px,92vh);background:#111827;border:1px solid #334155;border-radius:12px;display:flex;flex-direction:column;overflow:hidden}
    .modal-head{display:flex;justify-content:space-between;align-items:center;padding:10px 12px;border-bottom:1px solid #243244}
    .modal-title{font-weight:700}
    .modal-body{flex:1}
    .modal-body iframe{width:100%;height:100%;border:0;background:#fff}
  </style>
</head>
<body>
<div class="layout">
  <aside class="sidebar">
    <div style="font-weight:700;margin-bottom:12px">ConvertaX Hub</div>
    <nav class="nav">
      <a href="hub_automacoes.php">Hub Automacoes</a>
      <a href="automation_monitor.php?client=betvip&automation=close_ticket_after_solved">BetVip - Fechar em 45s</a>
      <a href="automation_monitor.php?client=betvip&automation=child_solved_notify_parent">BetVip - Mensagem/tag no pai</a>
      <a href="automation_monitor.php?client=anagaming&automation=child_solved_notify_parent">Ana - Mensagem/tag no pai</a>
      <a href="automation_monitor.php?client=betvip&automation=whatsapp_group_report">WhatsApp - Relatório 10 min</a>
      <a href="queues.php">Filas e Runner</a>
      <a href="logout.php">Sair</a>
    </nav>
    <div class="muted" style="margin-top:14px">Logado: <?php echo h((string)$user['email']); ?></div>
  </aside>
  <main class="main">
    <div class="card">
      <h1>Monitor Operacional - <?php echo h($clientName); ?></h1>
      <div><strong><?php echo h($automationTitle); ?></strong></div>
      <div class="muted">Sem recarregamento automático da página (evita interromper testes). Atualize manualmente quando quiser.</div>
    </div>

    <div class="card">
      <h2>Regras da automação</h2>
      <?php if ($automation === 'child_solved_notify_parent'): ?>
        <ul>
          <li>Receber webhook quando ticket <strong>filho</strong> é marcado como <code>solved</code>.</li>
          <li>Validar segredo no header <code>X-Foxgreen-Webhook-Secret</code>.</li>
          <li>Enfileirar job <code>child_solved_notify_parent</code> e processar via <code>run_jobs.php</code>.</li>
          <li>Ler <code>Linked Data</code> (<code>child_of:ID</code>) no filho.</li>
          <li>Atualizar ticket pai com comentário interno + tag <code>filho_resolvido_n2</code>.</li>
        </ul>
      <?php elseif ($automation === 'close_ticket_after_solved'): ?>
        <ul>
          <li>Receber webhook quando ticket estiver <code>solved</code>.</li>
          <li>Enfileirar job <code>close_ticket_if_still_solved</code> com atraso de 45s.</li>
          <li>No runner, validar se ticket ainda está solved.</li>
          <li>Se ainda solved, alterar para <code>closed</code>.</li>
        </ul>
      <?php else: ?>
        <ul>
          <li>Cron dispara <code>run_flash_report.php</code> a cada 10 minutos.</li>
          <li>Sistema gera resumo operacional.</li>
          <li>Envia mensagem no grupo WhatsApp via Z-API.</li>
          <li>Falhas de envio ficam no <code>whatsapp_group.log</code>.</li>
        </ul>
      <?php endif; ?>
    </div>

    <?php if ($automation === 'child_solved_notify_parent'): ?>
    <div class="card">
      <h2>Auditoria de recuperação (dia)</h2>
      <div class="muted" style="margin-bottom:8px">
        Consulta BetVip + Ana Gaming via API Zendesk para validar filhos resolvidos no dia e conferir se o pai recebeu comentário/tag.
      </div>
      <div class="actions">
        <input type="date" id="auditDate" value="<?php echo h((new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d')); ?>" style="background:#0b1220;color:#e2e8f0;border:1px solid #243244;border-radius:6px;padding:6px 8px">
        <input type="number" id="auditLimit" min="20" max="400" value="120" style="width:110px;background:#0b1220;color:#e2e8f0;border:1px solid #243244;border-radius:6px;padding:6px 8px" title="Limite por estação">
        <button class="btn" type="button" id="btnAuditToday">Auditar BetVip + Ana Gaming</button>
        <button class="btn" type="button" id="btnRecoverDry">Simular reprocessamento</button>
        <button class="btn warn" type="button" id="btnRecoverReal">Reprocessar pendentes (REAL)</button>
      </div>
      <div class="muted" style="margin-top:8px">
        <span class="status-chip" id="statusAudit">Auditoria: pendente</span>
      </div>
      <div class="result-box" id="auditResult">Nenhuma auditoria executada ainda.</div>
    </div>
    <?php endif; ?>

    <?php if ($automation === 'whatsapp_group_report'): ?>
    <div class="card">
      <h2>Testes da automação WhatsApp</h2>
      <div class="muted" style="margin-bottom:8px">
        Fluxo recomendado: 1) carregar prévia/captura -> 2) validar API -> 3) enviar teste no grupo.
      </div>
      <div class="actions">
        <button class="btn" type="button" id="btnPreview">1) Carregar prévia/captura</button>
        <button class="btn" type="button" id="btnApi">2) Testar API Z-API</button>
        <button class="btn" type="button" id="btnDry" disabled>3) Testar envio no grupo (dry-run)</button>
        <button class="btn warn" type="button" id="btnSend" disabled>4) Enviar mensagem REAL no grupo</button>
      </div>
      <div class="muted" style="margin-top:8px">
        <span class="status-chip" id="statusPreview">Prévia: pendente</span>
        <span class="status-chip" id="statusApi">API: pendente</span>
        <span class="status-chip" id="statusSend">Envio: pendente</span>
      </div>
      <div class="result-box" id="testResult">Aguardando execução dos testes...</div>
    </div>
    <?php endif; ?>

    <?php if ($automation !== 'whatsapp_group_report'): ?>
      <div class="card">
        <h2>Webhook Zendesk associado</h2>
        <div>ID: <code><?php echo h($webhookId !== '' ? $webhookId : 'nao_configurado'); ?></code></div>
        <?php if (($webhookInfo['ok'] ?? false) === true): ?>
          <div>Status: <strong class="<?php echo (($webhookInfo['status'] ?? '') === 'active') ? 'ok' : 'bad'; ?>"><?php echo h((string)$webhookInfo['status']); ?></strong></div>
          <div>Nome: <?php echo h((string)$webhookInfo['name']); ?></div>
          <?php if (isset($webhookInfo['http_method'])): ?>
            <div>Método/Formato: <code><?php echo h((string)$webhookInfo['http_method']); ?></code> / <code><?php echo h((string)$webhookInfo['request_format']); ?></code></div>
            <div>Endpoint: <code><?php echo h((string)$webhookInfo['endpoint']); ?></code></div>
          <?php endif; ?>
        <?php else: ?>
          <div class="bad">Falha ao consultar webhook na API Zendesk (<?php echo h((string)($webhookInfo['error'] ?? 'unknown')); ?>)</div>
          <?php if (isset($webhookInfo['http_code'])): ?><div>HTTP: <?php echo (int)$webhookInfo['http_code']; ?></div><?php endif; ?>
        <?php endif; ?>
      </div>
    <?php else: ?>
      <div class="card">
        <h2>Execução da automação (sem webhook)</h2>
        <div>Tipo: <strong>Cron Job + API Z-API</strong></div>
        <div>Runner: <code>run_flash_report.php</code> a cada <code>10 min</code></div>
        <div>Envio: <code>send_whatsapp_group.php</code> (manual/teste no monitor)</div>
        <div>Destino atual: <code><?php echo h((string)($cfg['WHATSAPP_GROUP_IDS'] ?? 'nao_configurado')); ?></code></div>
      </div>
    <?php endif; ?>

    <div class="card">
      <h2>Erros detectados (reprocessar)</h2>
      <?php if (!$errors): ?>
        <div class="ok">Nenhum erro recente encontrado.</div>
      <?php else: ?>
        <table>
          <tr><th>ID</th><th>Linha de erro</th><th>Ação</th></tr>
          <?php foreach ($errors as $e): ?>
          <tr>
            <td><code><?php echo (int)$e['id']; ?></code></td>
            <td><?php echo h((string)$e['line']); ?></td>
            <td>
              <?php if ($automation === 'child_solved_notify_parent'): ?>
                <a class="btn" href="<?php echo h($retryBase . '&ticket_id=' . (int)$e['id']); ?>" target="_blank" rel="noopener">Reprocessar</a>
              <?php elseif ($automation === 'close_ticket_after_solved'): ?>
                <a class="btn" href="run_jobs.php" target="_blank" rel="noopener">Rodar runner</a>
              <?php else: ?>
                <a class="btn" href="run_flash_report.php?force_send=1" target="_blank" rel="noopener">Forçar envio</a>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>
        </table>
      <?php endif; ?>
    </div>

    <div class="card">
      <h2>Controle de logs</h2>
      <div class="muted" style="margin-bottom:8px">Limpa arquivos de log para facilitar acompanhamento operacional.</div>
      <div class="actions">
        <form method="post" action="clear_logs.php" onsubmit="return confirm('Limpar webhook.log?');">
          <input type="hidden" name="which" value="webhook">
          <input type="hidden" name="redirect_to" value="<?php echo h($clearRedirect); ?>">
          <button class="btn warn" type="submit">Limpar webhook.log</button>
        </form>
        <form method="post" action="clear_logs.php" onsubmit="return confirm('Limpar runner.log?');">
          <input type="hidden" name="which" value="runner">
          <input type="hidden" name="redirect_to" value="<?php echo h($clearRedirect); ?>">
          <button class="btn warn" type="submit">Limpar runner.log</button>
        </form>
        <form method="post" action="clear_logs.php" onsubmit="return confirm('Limpar flash_report.log?');">
          <input type="hidden" name="which" value="flash_report">
          <input type="hidden" name="redirect_to" value="<?php echo h($clearRedirect); ?>">
          <button class="btn warn" type="submit">Limpar flash_report.log</button>
        </form>
        <form method="post" action="clear_logs.php" onsubmit="return confirm('Limpar whatsapp_group.log?');">
          <input type="hidden" name="which" value="whatsapp_group">
          <input type="hidden" name="redirect_to" value="<?php echo h($clearRedirect); ?>">
          <button class="btn warn" type="submit">Limpar whatsapp_group.log</button>
        </form>
        <form method="post" action="clear_logs.php" onsubmit="return confirm('Limpar TODOS os logs operacionais?');">
          <input type="hidden" name="which" value="all">
          <input type="hidden" name="redirect_to" value="<?php echo h($clearRedirect); ?>">
          <button class="btn warn" type="submit">Limpar todos</button>
        </form>
      </div>
    </div>

    <div class="card">
      <h2>Webhook log (tempo real)</h2>
      <div class="log"><?php echo h(implode("\n", $automation === 'whatsapp_group_report' ? $flashLines : $webhookLines)); ?></div>
    </div>

    <div class="card">
      <h2><?php echo $automation === 'whatsapp_group_report' ? 'WhatsApp group log (tempo real)' : 'Runner log (tempo real)'; ?></h2>
      <div class="log"><?php echo h(implode("\n", $automation === 'whatsapp_group_report' ? $waGroupLines : $runnerLines)); ?></div>
    </div>
  </main>
</div>
<?php if ($automation === 'child_solved_notify_parent'): ?>
<script>
  (function () {
    const btnAudit = document.getElementById('btnAuditToday');
    const statusAudit = document.getElementById('statusAudit');
    const auditResult = document.getElementById('auditResult');
    const auditDate = document.getElementById('auditDate');
    const auditLimit = document.getElementById('auditLimit');
    const btnRecoverDry = document.getElementById('btnRecoverDry');
    const btnRecoverReal = document.getElementById('btnRecoverReal');
    if (!btnAudit || !statusAudit || !auditResult || !auditDate || !auditLimit || !btnRecoverDry || !btnRecoverReal) return;

    function setStatus(text) { statusAudit.textContent = text; }
    function setResult(text) { auditResult.textContent = text; }

    function stationSummary(name, s) {
      if (!s || !s.ok) {
        const err = s && s.error ? s.error : 'erro_desconhecido';
        const http = s && s.http_code ? ' (HTTP ' + s.http_code + ')' : '';
        return name + ': falha na consulta -> ' + err + http;
      }
      const st = s.stats || {};
      const total = st.tickets_solved_found || 0;
      const withParent = st.children_with_parent_link || 0;
      const ok = st.updated_ok || 0;
      const missingTag = st.missing_tag || 0;
      const missingComment = st.missing_comment || 0;
      const noParent = st.without_parent_link || 0;
      const truncated = s.truncated ? ' (resultado truncado pelo limite)' : '';
      return name + ': solved=' + total + ' | com_pai=' + withParent + ' | ok=' + ok + ' | sem_tag=' + missingTag + ' | sem_coment=' + missingComment + ' | sem_child_of=' + noParent + truncated;
    }

    function collectPendings(stationName, s) {
      if (!s || !s.ok || !Array.isArray(s.rows)) return [];
      const out = [];
      for (const row of s.rows) {
        if (row && !row.ok) {
          out.push(stationName + ' child=' + row.child_id + ' parent=' + row.parent_id + ' motivo=' + (row.reason || 'pendente') + ' tag=' + (row.has_tag ? 'ok' : 'nao') + ' coment=' + (row.has_comment ? 'ok' : 'nao'));
        }
      }
      return out;
    }

    btnAudit.addEventListener('click', async function () {
      const date = (auditDate.value || '').trim();
      const limit = Math.max(20, Math.min(400, parseInt(auditLimit.value || '120', 10) || 120));
      setStatus('Auditoria: consultando API...');
      setResult('Executando auditoria do dia via API Zendesk...');
      try {
        const url = 'audit_child_solved_today.php?date=' + encodeURIComponent(date) + '&limit=' + encodeURIComponent(String(limit));
        const r = await fetch(url, { credentials: 'same-origin' });
        const j = await r.json();
        if (!j || typeof j !== 'object') {
          setStatus('Auditoria: falha');
          setResult('Resposta inválida da auditoria.');
          return;
        }
        const b = j.stations && j.stations.betvip ? j.stations.betvip : null;
        const a = j.stations && j.stations.anagaming ? j.stations.anagaming : null;
        const lines = [];
        lines.push('Data: ' + (j.date || date) + ' | TZ: ' + (j.timezone || 'America/Sao_Paulo'));
        lines.push(stationSummary('BetVip', b));
        lines.push(stationSummary('Ana Gaming', a));
        const pend = []
          .concat(collectPendings('betvip', b))
          .concat(collectPendings('anagaming', a));
        if (pend.length > 0) {
          lines.push('');
          lines.push('Pendentes encontrados (' + pend.length + '):');
          for (const p of pend.slice(0, 80)) lines.push('- ' + p);
          if (pend.length > 80) lines.push('- ... e mais ' + (pend.length - 80) + ' pendentes');
        } else {
          lines.push('');
          lines.push('Sem pendências: todos os filhos com pai vinculado estão com comentário + tag.');
        }
        setStatus(j.ok ? 'Auditoria: OK' : 'Auditoria: atenção');
        setResult(lines.join('\n'));
      } catch (err) {
        setStatus('Auditoria: falha');
        setResult('Erro ao executar auditoria: ' + (err && err.message ? err.message : String(err)));
      }
    });

    async function runRecover(dryRun) {
      const date = (auditDate.value || '').trim();
      const limit = Math.max(20, Math.min(400, parseInt(auditLimit.value || '120', 10) || 120));
      setStatus(dryRun ? 'Auditoria: simulando recuperação...' : 'Auditoria: reprocessando pendentes...');
      setResult(dryRun ? 'Executando simulação de reprocessamento...' : 'Executando reprocessamento REAL dos pendentes...');
      try {
        const url = 'reprocess_child_solved_today.php?date=' + encodeURIComponent(date)
          + '&limit=' + encodeURIComponent(String(limit))
          + '&dry_run=' + (dryRun ? '1' : '0');
        const r = await fetch(url, { credentials: 'same-origin' });
        const j = await r.json();
        if (!j || typeof j !== 'object') {
          setStatus('Auditoria: falha');
          setResult('Resposta inválida do reprocessamento.');
          return;
        }
        const s = j.summary || {};
        const lines = [];
        lines.push('Reprocessamento ' + (j.dry_run ? 'SIMULADO' : 'REAL') + ' | Data: ' + (j.date || date));
        lines.push('Pendentes encontrados: ' + (s.pending_found || 0));
        lines.push('Aplicados: ' + (s.applied || 0));
        lines.push('Já atualizados: ' + (s.already_updated || 0));
        lines.push('Filho não solved (pulados): ' + (s.child_not_solved || 0));
        lines.push('Erros: ' + (s.errors || 0));

        const b = j.stations && j.stations.betvip ? j.stations.betvip : null;
        const a = j.stations && j.stations.anagaming ? j.stations.anagaming : null;
        function stationLine(name, st) {
          if (!st || !st.ok) return name + ': falha';
          return name + ': pendentes=' + (st.pending_found || 0)
            + ' | aplicados=' + (st.applied || 0)
            + ' | ja_atualizados=' + (st.already_updated || 0)
            + ' | filho_nao_solved=' + (st.child_not_solved || 0)
            + ' | erros=' + (st.errors || 0);
        }
        lines.push('');
        lines.push(stationLine('BetVip', b));
        lines.push(stationLine('Ana Gaming', a));
        lines.push('');
        lines.push('Regra aplicada: só processa quando o FILHO está solved.');

        setStatus((s.errors || 0) === 0 ? 'Auditoria: recuperação concluída' : 'Auditoria: recuperação com erros');
        setResult(lines.join('\n'));
      } catch (err) {
        setStatus('Auditoria: falha');
        setResult('Erro no reprocessamento: ' + (err && err.message ? err.message : String(err)));
      }
    }

    btnRecoverDry.addEventListener('click', async function () {
      await runRecover(true);
    });

    btnRecoverReal.addEventListener('click', async function () {
      if (!confirm('Confirma reprocessar pendentes do dia em modo REAL?')) return;
      await runRecover(false);
    });
  })();
</script>
<?php endif; ?>
<?php if ($automation === 'whatsapp_group_report'): ?>
<div class="modal" id="previewModal" aria-hidden="true">
  <div class="modal-card">
    <div class="modal-head">
      <div class="modal-title">Prévia do relatório (captura de informações)</div>
      <button class="btn" type="button" id="btnClosePreview">Fechar</button>
    </div>
    <div class="modal-body">
      <iframe id="previewFrame" src="about:blank" title="Prévia do relatório"></iframe>
    </div>
  </div>
</div>
<script>
  (function () {
    const btnPreview = document.getElementById('btnPreview');
    const btnApi = document.getElementById('btnApi');
    const btnDry = document.getElementById('btnDry');
    const btnSend = document.getElementById('btnSend');
    const statusPreview = document.getElementById('statusPreview');
    const statusApi = document.getElementById('statusApi');
    const statusSend = document.getElementById('statusSend');
    const testResult = document.getElementById('testResult');
    const modal = document.getElementById('previewModal');
    const frame = document.getElementById('previewFrame');
    const btnClosePreview = document.getElementById('btnClosePreview');

    function setResult(msg) { testResult.textContent = msg; }
    function setChip(el, text) { el.textContent = text; }

    btnPreview.addEventListener('click', function () {
      setResult('Carregando prévia do relatório...');
      setChip(statusPreview, 'Prévia: carregando');
      modal.classList.add('show');
      frame.src = 'run_flash_report.php?preview=1&format=html';
    });

    frame.addEventListener('load', function () {
      if (!frame.src || frame.src === 'about:blank') return;
      setChip(statusPreview, 'Prévia: OK');
      btnDry.disabled = false;
      btnSend.disabled = false;
      setResult('Prévia carregada com sucesso. Agora você pode testar o envio no grupo.');
    });

    btnClosePreview.addEventListener('click', function () {
      modal.classList.remove('show');
    });
    modal.addEventListener('click', function (e) {
      if (e.target === modal) modal.classList.remove('show');
    });

    btnApi.addEventListener('click', async function () {
      setResult('Testando conectividade com Z-API...');
      setChip(statusApi, 'API: testando');
      try {
        const r = await fetch('test_zapi_connectivity.php', { credentials: 'same-origin' });
        const j = await r.json();
        if (j && j.ok) {
          setChip(statusApi, 'API: OK');
          setResult('Conectividade Z-API OK.\n\n' + JSON.stringify(j, null, 2));
        } else {
          setChip(statusApi, 'API: falha');
          setResult('Falha no teste de API.\n\n' + JSON.stringify(j, null, 2));
        }
      } catch (err) {
        setChip(statusApi, 'API: falha');
        setResult('Erro ao testar API: ' + (err && err.message ? err.message : String(err)));
      }
    });

    btnDry.addEventListener('click', async function () {
      setResult('Executando teste de envio (dry-run)...');
      setChip(statusSend, 'Envio: testando dry-run');
      try {
        const r = await fetch('send_whatsapp_group.php?dry_run=1', { credentials: 'same-origin' });
        const j = await r.json();
        if (j && j.ok) {
          setChip(statusSend, 'Envio: dry-run OK');
          setResult('Dry-run concluído com sucesso.\n\n' + JSON.stringify(j, null, 2));
        } else {
          setChip(statusSend, 'Envio: dry-run falhou');
          setResult('Dry-run com falha.\n\n' + JSON.stringify(j, null, 2));
        }
      } catch (err) {
        setChip(statusSend, 'Envio: dry-run falhou');
        setResult('Erro no dry-run: ' + (err && err.message ? err.message : String(err)));
      }
    });

    btnSend.addEventListener('click', async function () {
      if (!confirm('Enviar mensagem REAL no grupo agora?')) return;
      setResult('Enviando mensagem REAL no grupo...');
      setChip(statusSend, 'Envio: real em andamento');
      try {
        const r = await fetch('send_whatsapp_group.php?dry_run=0', { credentials: 'same-origin' });
        const j = await r.json();
        if (j && j.ok) {
          setChip(statusSend, 'Envio: real OK');
          setResult('Envio real concluído com sucesso.\n\n' + JSON.stringify(j, null, 2));
        } else {
          setChip(statusSend, 'Envio: real falhou');
          setResult('Envio real com falha.\n\n' + JSON.stringify(j, null, 2));
        }
      } catch (err) {
        setChip(statusSend, 'Envio: real falhou');
        setResult('Erro no envio real: ' + (err && err.message ? err.message : String(err)));
      }
    });
  })();
</script>
<?php endif; ?>
</body>
</html>
