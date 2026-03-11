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

$dryRun = (int)($_GET['dry_run'] ?? 1) === 1;

const FG_RECOVER_TAG = 'filho_resolvido_n2';
const FG_RECOVER_COMMENT = 'O Chamado Filho Foi fechado, verificar e realizar devolutiva para o cliente se necessário.';

function fg_station_headers(array $cfg, string $station): array {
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

function fg_station_subdomain(array $cfg, string $station): string {
  $creds = foxgreen_zendesk_credentials_for_station($cfg, $station);
  return (string)($creds['subdomain'] ?? '');
}

function fg_child_parent_id(array $ticket, int $linkedFieldId): int {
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

function fg_parent_has_comment_marker(array $cfg, string $station, int $parentId): array {
  $subdomain = fg_station_subdomain($cfg, $station);
  $headers = fg_station_headers($cfg, $station);
  if ($subdomain === '' || !$headers) return ['ok' => false, 'has_comment' => false];
  $url = 'https://' . $subdomain . '.zendesk.com/api/v2/tickets/' . $parentId . '/comments.json?sort_order=desc';
  $r = foxgreen_http_json('GET', $url, $headers, null);
  if ($r['code'] < 200 || $r['code'] >= 300) return ['ok' => false, 'has_comment' => false, 'http_code' => (int)$r['code']];
  $payload = json_decode((string)$r['raw'], true);
  if (!is_array($payload)) return ['ok' => false, 'has_comment' => false];
  $comments = $payload['comments'] ?? [];
  if (!is_array($comments)) $comments = [];
  foreach ($comments as $c) {
    if (!is_array($c)) continue;
    $body = (string)($c['body'] ?? '');
    if ($body !== '' && stripos($body, FG_RECOVER_COMMENT) !== false) return ['ok' => true, 'has_comment' => true];
  }
  return ['ok' => true, 'has_comment' => false];
}

function fg_collect_pending_rows(array $cfg, string $station, DateTimeImmutable $start, DateTimeImmutable $end, int $limit): array {
  $subdomain = fg_station_subdomain($cfg, $station);
  $headers = fg_station_headers($cfg, $station);
  if ($subdomain === '' || !$headers) return ['ok' => false, 'error' => 'missing_credentials', 'rows' => []];

  $linkedFieldId = foxgreen_linked_data_field_id_for_station($cfg, $station);
  $query = sprintf(
    'type:ticket status:solved updated>=%s updated<%s',
    $start->format('Y-m-d'),
    $end->format('Y-m-d')
  );
  $url = 'https://' . $subdomain . '.zendesk.com/api/v2/search.json?query=' . rawurlencode($query) . '&sort_by=updated_at&sort_order=desc';
  $rows = [];
  $pages = 0;

  while ($url !== '' && count($rows) < $limit && $pages < 10) {
    $pages++;
    $r = foxgreen_http_json('GET', $url, $headers, null);
    if ($r['code'] < 200 || $r['code'] >= 300) {
      return ['ok' => false, 'error' => 'search_http_error', 'http_code' => (int)$r['code'], 'rows' => []];
    }
    $payload = json_decode((string)$r['raw'], true);
    if (!is_array($payload)) {
      return ['ok' => false, 'error' => 'invalid_search_json', 'rows' => []];
    }
    $results = $payload['results'] ?? [];
    if (!is_array($results)) $results = [];
    foreach ($results as $ticket) {
      if (count($rows) >= $limit) break;
      if (!is_array($ticket)) continue;
      $childId = (int)($ticket['id'] ?? 0);
      if ($childId <= 0) continue;
      $parentId = fg_child_parent_id($ticket, $linkedFieldId);
      if ($parentId <= 0) continue;

      $rParent = foxgreen_http_json('GET', 'https://' . $subdomain . '.zendesk.com/api/v2/tickets/' . $parentId . '.json', $headers, null);
      if ($rParent['code'] < 200 || $rParent['code'] >= 300) continue;
      $parentPayload = json_decode((string)$rParent['raw'], true);
      $parent = is_array($parentPayload) ? ($parentPayload['ticket'] ?? null) : null;
      if (!is_array($parent)) continue;
      $tags = $parent['tags'] ?? [];
      if (!is_array($tags)) $tags = [];
      $hasTag = in_array(FG_RECOVER_TAG, $tags, true);
      $commentCheck = fg_parent_has_comment_marker($cfg, $station, $parentId);
      $hasComment = (bool)($commentCheck['has_comment'] ?? false);
      if ($hasTag && $hasComment) continue;

      $rows[] = [
        'child_id' => $childId,
        'parent_id' => $parentId,
      ];
    }
    $url = (string)($payload['next_page'] ?? '');
  }

  return ['ok' => true, 'rows' => $rows];
}

function fg_apply_recover(array $cfg, string $station, int $childId, int $parentId, bool $dryRun): array {
  $subdomain = fg_station_subdomain($cfg, $station);
  $headers = fg_station_headers($cfg, $station);
  if ($subdomain === '' || !$headers) return ['ok' => false, 'reason' => 'missing_credentials'];

  // Regra solicitada: só processa se o FILHO estiver solved.
  $rChild = foxgreen_http_json('GET', 'https://' . $subdomain . '.zendesk.com/api/v2/tickets/' . $childId . '.json', $headers, null);
  if ($rChild['code'] < 200 || $rChild['code'] >= 300) {
    return ['ok' => false, 'reason' => 'child_fetch_error', 'http_code' => (int)$rChild['code']];
  }
  $childPayload = json_decode((string)$rChild['raw'], true);
  $childStatus = is_array($childPayload) ? (string)($childPayload['ticket']['status'] ?? '') : '';
  if ($childStatus !== 'solved') {
    return ['ok' => false, 'reason' => 'child_not_solved', 'child_status' => $childStatus];
  }

  $rParent = foxgreen_http_json('GET', 'https://' . $subdomain . '.zendesk.com/api/v2/tickets/' . $parentId . '.json', $headers, null);
  if ($rParent['code'] < 200 || $rParent['code'] >= 300) {
    return ['ok' => false, 'reason' => 'parent_fetch_error', 'http_code' => (int)$rParent['code']];
  }
  $parentPayload = json_decode((string)$rParent['raw'], true);
  $parent = is_array($parentPayload) ? ($parentPayload['ticket'] ?? null) : null;
  if (!is_array($parent)) return ['ok' => false, 'reason' => 'invalid_parent_json'];
  $parentStatus = (string)($parent['status'] ?? '');
  $tags = $parent['tags'] ?? [];
  if (!is_array($tags)) $tags = [];
  $hasTag = in_array(FG_RECOVER_TAG, $tags, true);
  $commentCheck = fg_parent_has_comment_marker($cfg, $station, $parentId);
  $hasComment = (bool)($commentCheck['has_comment'] ?? false);
  if ($hasTag && $hasComment) {
    return ['ok' => true, 'changed' => false, 'reason' => 'already_updated'];
  }

  if ($dryRun) return ['ok' => true, 'changed' => true, 'reason' => 'dry_run'];

  if ($parentStatus === 'closed') {
    $rFu = foxgreen_http_json('POST', 'https://' . $subdomain . '.zendesk.com/api/v2/tickets.json', $headers, [
      'ticket' => [
        'via_followup_source_id' => $parentId,
        'comment' => ['body' => FG_RECOVER_COMMENT, 'public' => false],
      ],
    ]);
    if ($rFu['code'] < 200 || $rFu['code'] >= 300) {
      return ['ok' => false, 'reason' => 'follow_up_create_failed', 'http_code' => (int)$rFu['code']];
    }
    $fuPayload = json_decode((string)$rFu['raw'], true);
    $fuId = is_array($fuPayload) ? (int)($fuPayload['ticket']['id'] ?? 0) : 0;
    if ($fuId > 0) {
      $rTagFu = foxgreen_http_json('PUT', 'https://' . $subdomain . '.zendesk.com/api/v2/tickets/' . $fuId . '/tags.json', $headers, [
        'tags' => [FG_RECOVER_TAG],
      ]);
      return ['ok' => true, 'changed' => true, 'reason' => 'follow_up_created', 'follow_up_id' => $fuId, 'follow_up_tag_http' => (int)$rTagFu['code']];
    }
    return ['ok' => true, 'changed' => true, 'reason' => 'follow_up_created_no_id'];
  }

  $rComment = foxgreen_http_json('PUT', 'https://' . $subdomain . '.zendesk.com/api/v2/tickets/' . $parentId . '.json', $headers, [
    'ticket' => [
      'comment' => ['body' => FG_RECOVER_COMMENT, 'public' => false],
    ],
  ]);
  if ($rComment['code'] < 200 || $rComment['code'] >= 300) {
    return ['ok' => false, 'reason' => 'parent_comment_failed', 'http_code' => (int)$rComment['code']];
  }

  $rTag = foxgreen_http_json('PUT', 'https://' . $subdomain . '.zendesk.com/api/v2/tickets/' . $parentId . '/tags.json', $headers, [
    'tags' => [FG_RECOVER_TAG],
  ]);
  return [
    'ok' => true,
    'changed' => true,
    'reason' => ((int)$rTag['code'] >= 200 && (int)$rTag['code'] < 300) ? 'updated_ok' : 'comment_ok_tag_failed',
    'tag_http' => (int)$rTag['code'],
  ];
}

$stations = ['betvip', 'anagaming'];
$out = [];
$global = [
  'pending_found' => 0,
  'applied' => 0,
  'already_updated' => 0,
  'child_not_solved' => 0,
  'dry_run' => 0,
  'errors' => 0,
];

foreach ($stations as $station) {
  $collect = fg_collect_pending_rows($cfg, $station, $dayStart, $dayEnd, $limit);
  if (($collect['ok'] ?? false) !== true) {
    $out[$station] = ['ok' => false, 'error' => (string)($collect['error'] ?? 'collect_failed')];
    $global['errors']++;
    continue;
  }
  $rows = $collect['rows'] ?? [];
  if (!is_array($rows)) $rows = [];

  $stationRes = [
    'ok' => true,
    'pending_found' => count($rows),
    'applied' => 0,
    'already_updated' => 0,
    'child_not_solved' => 0,
    'dry_run' => 0,
    'errors' => 0,
    'processed_rows' => [],
  ];
  $global['pending_found'] += count($rows);

  foreach ($rows as $row) {
    if (!is_array($row)) continue;
    $childId = (int)($row['child_id'] ?? 0);
    $parentId = (int)($row['parent_id'] ?? 0);
    if ($childId <= 0 || $parentId <= 0) continue;

    $r = fg_apply_recover($cfg, $station, $childId, $parentId, $dryRun);
    $reason = (string)($r['reason'] ?? 'unknown');
    if (($r['ok'] ?? false) === true) {
      if ($reason === 'already_updated') {
        $stationRes['already_updated']++;
        $global['already_updated']++;
      } elseif ($reason === 'dry_run') {
        $stationRes['dry_run']++;
        $global['dry_run']++;
      } else {
        $stationRes['applied']++;
        $global['applied']++;
      }
    } else {
      if ($reason === 'child_not_solved') {
        $stationRes['child_not_solved']++;
        $global['child_not_solved']++;
      } else {
        $stationRes['errors']++;
        $global['errors']++;
      }
    }
    $stationRes['processed_rows'][] = [
      'child_id' => $childId,
      'parent_id' => $parentId,
      'ok' => (bool)($r['ok'] ?? false),
      'reason' => $reason,
      'child_status' => (string)($r['child_status'] ?? ''),
    ];
  }

  $out[$station] = $stationRes;
}

foxgreen_json_response(200, [
  'ok' => $global['errors'] === 0,
  'date' => $dayStart->format('Y-m-d'),
  'timezone' => $tz->getName(),
  'dry_run' => $dryRun,
  'summary' => $global,
  'stations' => $out,
]);
