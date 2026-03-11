<?php
require __DIR__ . '/_bootstrap.php';

$cfg = foxgreen_load_config();
if (!foxgreen_is_authenticated() && !foxgreen_has_valid_token($cfg)) {
  foxgreen_json_response(401, ['ok' => false, 'error' => 'unauthorized']);
  exit;
}

$tzName = (string)($cfg['FLASH_REPORT_TIMEZONE'] ?? 'America/Sao_Paulo');
try {
  $tz = new DateTimeZone($tzName);
} catch (Throwable $e) {
  $tz = new DateTimeZone('America/Sao_Paulo');
}

$dateStr = trim((string)($_GET['date'] ?? ''));
if ($dateStr === '') {
  $dateStr = (new DateTimeImmutable('now', $tz))->format('Y-m-d');
}

try {
  $dayStart = new DateTimeImmutable($dateStr . ' 00:00:00', $tz);
  $dayEnd = $dayStart->modify('+1 day');
} catch (Throwable $e) {
  foxgreen_json_response(400, ['ok' => false, 'error' => 'invalid_date', 'hint' => 'Use ?date=YYYY-MM-DD']);
  exit;
}

$limit = (int)($_GET['limit'] ?? 120);
if ($limit <= 0) $limit = 120;
if ($limit > 400) $limit = 400;

const FG_CHILD_SOLVED_TAG = 'filho_resolvido_n2';
const FG_CHILD_SOLVED_COMMENT = 'O Chamado Filho Foi fechado, verificar e realizar devolutiva para o cliente se necessário.';

function fg_headers_for_station(array $cfg, string $station): array {
  $creds = foxgreen_zendesk_credentials_for_station($cfg, $station);
  $subdomain = (string)($creds['subdomain'] ?? '');
  $email = (string)($creds['email'] ?? '');
  $apiToken = (string)($creds['api_token'] ?? '');
  if ($subdomain === '' || $email === '' || $apiToken === '' || $apiToken === 'REPLACE_ME') {
    return [];
  }
  $auth = base64_encode($email . '/token:' . $apiToken);
  return [
    'Authorization: Basic ' . $auth,
    'Content-Type: application/json',
    'Accept: application/json',
  ];
}

function fg_extract_parent_id_from_child(array $ticket, int $linkedFieldId): int {
  $customFields = $ticket['custom_fields'] ?? [];
  if (!is_array($customFields)) return 0;
  foreach ($customFields as $cf) {
    if (!is_array($cf)) continue;
    if ((int)($cf['id'] ?? 0) !== $linkedFieldId) continue;
    $value = (string)($cf['value'] ?? '');
    if (preg_match('/child_of\s*:\s*(\d+)/i', $value, $m) === 1) return (int)$m[1];
    return 0;
  }
  return 0;
}

function fg_parent_has_comment(array $cfg, string $station, int $parentId): array {
  $creds = foxgreen_zendesk_credentials_for_station($cfg, $station);
  $subdomain = (string)($creds['subdomain'] ?? '');
  $headers = fg_headers_for_station($cfg, $station);
  if (!$headers || $subdomain === '') return ['ok' => false, 'has_comment' => false, 'error' => 'missing_credentials'];

  $url = 'https://' . $subdomain . '.zendesk.com/api/v2/tickets/' . $parentId . '/comments.json?sort_order=desc';
  $r = foxgreen_http_json('GET', $url, $headers, null);
  if ($r['code'] < 200 || $r['code'] >= 300) {
    return ['ok' => false, 'has_comment' => false, 'error' => 'comments_http_error', 'http_code' => (int)$r['code']];
  }
  $payload = json_decode((string)$r['raw'], true);
  if (!is_array($payload)) {
    return ['ok' => false, 'has_comment' => false, 'error' => 'invalid_comments_json'];
  }
  $comments = $payload['comments'] ?? [];
  if (!is_array($comments)) $comments = [];
  foreach ($comments as $c) {
    if (!is_array($c)) continue;
    $body = (string)($c['body'] ?? '');
    if ($body !== '' && stripos($body, FG_CHILD_SOLVED_COMMENT) !== false) {
      return ['ok' => true, 'has_comment' => true];
    }
  }
  return ['ok' => true, 'has_comment' => false];
}

function fg_audit_station(array $cfg, string $station, DateTimeImmutable $start, DateTimeImmutable $end, int $limit): array {
  $linkedFieldId = foxgreen_linked_data_field_id_for_station($cfg, $station);
  $creds = foxgreen_zendesk_credentials_for_station($cfg, $station);
  $subdomain = (string)($creds['subdomain'] ?? '');
  $headers = fg_headers_for_station($cfg, $station);
  if (!$headers || $subdomain === '') {
    return ['ok' => false, 'station' => $station, 'error' => 'missing_credentials'];
  }

  $query = sprintf(
    'type:ticket status:solved updated>=%s updated<%s',
    $start->format('Y-m-d'),
    $end->format('Y-m-d')
  );
  $url = 'https://' . $subdomain . '.zendesk.com/api/v2/search.json?query=' . rawurlencode($query) . '&sort_by=updated_at&sort_order=desc';

  $rows = [];
  $stats = [
    'tickets_solved_found' => 0,
    'children_with_parent_link' => 0,
    'updated_ok' => 0,
    'missing_tag' => 0,
    'missing_comment' => 0,
    'without_parent_link' => 0,
    'parent_fetch_error' => 0,
    'comment_fetch_error' => 0,
  ];
  $pages = 0;
  $truncated = false;

  while ($url !== '' && count($rows) < $limit && $pages < 10) {
    $pages++;
    $r = foxgreen_http_json('GET', $url, $headers, null);
    if ($r['code'] < 200 || $r['code'] >= 300) {
      return [
        'ok' => false,
        'station' => $station,
        'error' => 'search_http_error',
        'http_code' => (int)$r['code'],
        'pages' => $pages,
      ];
    }
    $payload = json_decode((string)$r['raw'], true);
    if (!is_array($payload)) {
      return ['ok' => false, 'station' => $station, 'error' => 'invalid_search_json', 'pages' => $pages];
    }
    $results = $payload['results'] ?? [];
    if (!is_array($results)) $results = [];

    foreach ($results as $ticket) {
      if (count($rows) >= $limit) {
        $truncated = true;
        break;
      }
      if (!is_array($ticket)) continue;
      $childId = (int)($ticket['id'] ?? 0);
      if ($childId <= 0) continue;
      $stats['tickets_solved_found']++;

      $parentId = fg_extract_parent_id_from_child($ticket, $linkedFieldId);
      if ($parentId <= 0) {
        $stats['without_parent_link']++;
        continue;
      }
      $stats['children_with_parent_link']++;

      $rParent = foxgreen_http_json('GET', 'https://' . $subdomain . '.zendesk.com/api/v2/tickets/' . $parentId . '.json', $headers, null);
      if ($rParent['code'] < 200 || $rParent['code'] >= 300) {
        $stats['parent_fetch_error']++;
        $rows[] = [
          'child_id' => $childId,
          'parent_id' => $parentId,
          'child_updated_at' => (string)($ticket['updated_at'] ?? ''),
          'ok' => false,
          'reason' => 'parent_fetch_error',
          'parent_http_code' => (int)$rParent['code'],
        ];
        continue;
      }
      $parentPayload = json_decode((string)$rParent['raw'], true);
      $parent = is_array($parentPayload) ? ($parentPayload['ticket'] ?? null) : null;
      if (!is_array($parent)) {
        $stats['parent_fetch_error']++;
        $rows[] = [
          'child_id' => $childId,
          'parent_id' => $parentId,
          'child_updated_at' => (string)($ticket['updated_at'] ?? ''),
          'ok' => false,
          'reason' => 'invalid_parent_json',
        ];
        continue;
      }

      $tags = $parent['tags'] ?? [];
      if (!is_array($tags)) $tags = [];
      $hasTag = in_array(FG_CHILD_SOLVED_TAG, $tags, true);
      if (!$hasTag) $stats['missing_tag']++;

      $commentCheck = fg_parent_has_comment($cfg, $station, $parentId);
      $hasComment = (bool)($commentCheck['has_comment'] ?? false);
      if (($commentCheck['ok'] ?? false) !== true) $stats['comment_fetch_error']++;
      if (!$hasComment) $stats['missing_comment']++;

      $ok = $hasTag && $hasComment;
      if ($ok) $stats['updated_ok']++;

      $rows[] = [
        'child_id' => $childId,
        'parent_id' => $parentId,
        'child_updated_at' => (string)($ticket['updated_at'] ?? ''),
        'parent_updated_at' => (string)($parent['updated_at'] ?? ''),
        'parent_status' => (string)($parent['status'] ?? ''),
        'has_tag' => $hasTag,
        'has_comment' => $hasComment,
        'ok' => $ok,
        'reason' => $ok ? 'ok' : 'missing_update',
      ];
    }

    $next = (string)($payload['next_page'] ?? '');
    $url = $next !== '' ? $next : '';
    if ($url !== '' && count($rows) >= $limit) $truncated = true;
  }

  return [
    'ok' => true,
    'station' => $station,
    'query' => $query,
    'date' => $start->format('Y-m-d'),
    'linked_field_id' => $linkedFieldId,
    'limit' => $limit,
    'pages' => $pages,
    'truncated' => $truncated,
    'stats' => $stats,
    'rows' => $rows,
  ];
}

$betvip = fg_audit_station($cfg, 'betvip', $dayStart, $dayEnd, $limit);
$anagaming = fg_audit_station($cfg, 'anagaming', $dayStart, $dayEnd, $limit);

$globalOk = (($betvip['ok'] ?? false) === true) && (($anagaming['ok'] ?? false) === true);
foxgreen_json_response(200, [
  'ok' => $globalOk,
  'date' => $dayStart->format('Y-m-d'),
  'timezone' => $tz->getName(),
  'stations' => [
    'betvip' => $betvip,
    'anagaming' => $anagaming,
  ],
]);
