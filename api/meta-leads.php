<?php
// =============================================================
// Webhook de formularios instantáneos de Meta (Lead Ads) -> WhatsApp
// URL: https://presupuestos.construyedigital.es/api/meta-leads
//
// Cuando alguien rellena el formulario del anuncio, Meta avisa aquí (campo
// "leadgen" de la página). Este archivo:
//   1) comprueba que el aviso viene de Meta (firma con el secreto de la app),
//   2) pide a Meta el nombre y el teléfono del contacto,
//   3) le envía al momento la plantilla de WhatsApp "bienvenida_formulario":
//      «Hola {{1}}, somos el equipo de Construye Digital. ...»
//   4) apunta el contacto para no escribirle dos veces.
//
// Claves en /homez.1566/btgdnzn/secretos-presupuestos.php (NO en GitHub):
//   META_LEADS_VERIFY_TOKEN   Texto inventado; el mismo que se pone en la app de Meta
//   META_APP_SECRET           Secreto de la app «Construye Digital CRM»
//   META_PAGE_ID              ID de la página de Facebook de Construye Digital
//   WHATSAPP_TOKEN / WHATSAPP_PHONE_ID   (los mismos de api/whatsapp.php)
//     El token del usuario del sistema «whatsapp_presupuestos» debe tener la
//     página asignada y los permisos de páginas/clientes potenciales: con él se
//     obtiene solo el token de la página, que no caduca.
// Opcionales:
//   META_PAGE_TOKEN           Token de página fijo (si se pone, se usa este)
//   WHATSAPP_PLANTILLA_FORMULARIO   Por defecto: bienvenida_formulario
//   WHATSAPP_WABA_ID          Por defecto: 2149721425909866
//
// Comprobación (solo lectura, no envía nada ni muestra claves):
//   https://presupuestos.construyedigital.es/api/meta-leads?comprobar=1
// =============================================================

require __DIR__ . '/whatsapp.php';

header('Content-Type: application/json; charset=utf-8');

function ml_responder($estado, $cuerpo) {
  http_response_code($estado);
  echo is_string($cuerpo) ? $cuerpo : json_encode($cuerpo, JSON_UNESCAPED_UNICODE);
  exit;
}

// ---------- Llamadas de lectura a la API Graph ----------
// Devuelve [codigo_http, respuesta_decodificada]
function ml_graph_get($ruta, $token) {
  $ch = curl_init('https://graph.facebook.com/v21.0/' . $ruta);
  curl_setopt_array($ch, [
    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 15,
  ]);
  $txt = curl_exec($ch);
  $codigo = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  $j = json_decode((string)$txt, true);
  return [$codigo, is_array($j) ? $j : []];
}

// Token de la página: el fijo si existe; si no, se pide con el token del usuario del sistema.
function ml_token_pagina() {
  $fijo = cd_conf('META_PAGE_TOKEN');
  if ($fijo !== '') return [$fijo, 'ok'];
  $pagina = cd_conf('META_PAGE_ID');
  $sistema = cd_conf('WHATSAPP_TOKEN');
  if ($pagina === '' || $sistema === '') return ['', 'META_PAGE_ID o WHATSAPP_TOKEN sin configurar'];
  list($codigo, $j) = ml_graph_get(rawurlencode($pagina) . '?fields=access_token,name', $sistema);
  if ($codigo === 200 && !empty($j['access_token'])) return [(string)$j['access_token'], 'ok'];
  $msg = (string)($j['error']['message'] ?? ('error ' . $codigo));
  cd_log('Token de página: no se pudo obtener -> ' . $codigo . ' ' . substr($msg, 0, 200));
  return ['', 'token de página: ' . $msg];
}

// ---------- 0) Comprobación de la configuración (solo lectura) ----------
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && isset($_GET['comprobar'])) {
  $r = ['claves' => [
    'META_LEADS_VERIFY_TOKEN' => cd_conf('META_LEADS_VERIFY_TOKEN') !== '',
    'META_APP_SECRET' => cd_conf('META_APP_SECRET') !== '',
    'META_PAGE_ID' => cd_conf('META_PAGE_ID') !== '',
    'WHATSAPP_TOKEN' => cd_conf('WHATSAPP_TOKEN') !== '',
    'WHATSAPP_PHONE_ID' => cd_conf('WHATSAPP_PHONE_ID') !== '',
  ]];
  $plantilla = cd_conf('WHATSAPP_PLANTILLA_FORMULARIO', 'bienvenida_formulario');

  // Página: token y suscripción de la app al campo leadgen
  list($tp, $estadoTp) = ml_token_pagina();
  $r['pagina'] = ['token' => $estadoTp];
  if ($tp !== '') {
    list($c, $j) = ml_graph_get('me?fields=name', $tp);
    $r['pagina']['nombre'] = $c === 200 ? (string)($j['name'] ?? '') : ('error ' . $c);
    list($c, $j) = ml_graph_get('me/subscribed_apps', $tp);
    $apps = [];
    foreach (($j['data'] ?? []) as $a) {
      $apps[] = ['app' => (string)($a['name'] ?? ''), 'campos' => $a['subscribed_fields'] ?? []];
    }
    $r['pagina']['apps_suscritas'] = $c === 200 ? $apps : ('error ' . $c . ' ' . (string)($j['error']['message'] ?? ''));
  }

  // Número de WhatsApp y plantilla
  $wt = cd_conf('WHATSAPP_TOKEN');
  if ($wt !== '' && cd_conf('WHATSAPP_PHONE_ID') !== '') {
    list($c, $j) = ml_graph_get(rawurlencode(cd_conf('WHATSAPP_PHONE_ID')) . '?fields=display_phone_number,verified_name,name_status,status,quality_rating', $wt);
    $r['whatsapp_numero'] = $c === 200 ? $j : ('error ' . $c . ' ' . (string)($j['error']['message'] ?? ''));
    $waba = cd_conf('WHATSAPP_WABA_ID', '2149721425909866');
    list($c, $j) = ml_graph_get(rawurlencode($waba) . '/message_templates?fields=name,status,category,language&name=' . rawurlencode($plantilla), $wt);
    $r['plantilla'] = $c === 200 ? ($j['data'] ?? []) : ('error ' . $c . ' ' . (string)($j['error']['message'] ?? ''));
  }
  ml_responder(200, $r);
}

// ---------- 1) Verificación de la suscripción (Meta hace un GET una vez) ----------
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
  $token = cd_conf('META_LEADS_VERIFY_TOKEN');
  if ($token !== '' && ($_GET['hub_mode'] ?? '') === 'subscribe' && hash_equals($token, (string)($_GET['hub_verify_token'] ?? ''))) {
    header('Content-Type: text/plain');
    ml_responder(200, (string)($_GET['hub_challenge'] ?? ''));
  }
  ml_responder(403, ['error' => 'verificación']);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') ml_responder(405, ['error' => 'method']);

// ---------- 2) Comprobar la firma ----------
$bruto = file_get_contents('php://input');
$secreto = cd_conf('META_APP_SECRET');
if ($secreto === '') ml_responder(503, ['error' => 'META_APP_SECRET sin configurar']);
$firma = (string)($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
if (!hash_equals('sha256=' . hash_hmac('sha256', $bruto, $secreto), $firma)) {
  cd_log('Aviso de Meta rechazado: firma no válida (¿META_APP_SECRET correcto?)');
  ml_responder(401, ['error' => 'firma']);
}

$ev = json_decode($bruto, true);
if (!is_array($ev)) ml_responder(400, ['error' => 'json']);

// ---------- Utilidades ----------
function ml_ruta_registro() { return dirname(__DIR__, 2) . '/leads-formulario.json'; }

// Marca el lead como visto. Devuelve false si ya estaba (Meta puede repetir avisos).
function ml_marcar_nuevo($leadId) {
  $f = ml_ruta_registro();
  $fp = fopen($f, 'c+');
  if (!$fp) return true;
  flock($fp, LOCK_EX);
  $datos = json_decode(stream_get_contents($fp) ?: '{}', true);
  if (!is_array($datos)) $datos = [];
  // limpieza: se guardan 60 días
  foreach ($datos as $k => $v) if (($v['t'] ?? 0) < time() - 60 * 86400) unset($datos[$k]);
  $nuevo = !isset($datos[$leadId]);
  if ($nuevo) $datos[$leadId] = ['t' => time(), 'wa' => 'pendiente'];
  ftruncate($fp, 0); rewind($fp);
  fwrite($fp, json_encode($datos));
  flock($fp, LOCK_UN); fclose($fp);
  return $nuevo;
}
function ml_apuntar($leadId, $estado) {
  $f = ml_ruta_registro();
  $fp = fopen($f, 'c+'); if (!$fp) return;
  flock($fp, LOCK_EX);
  $datos = json_decode(stream_get_contents($fp) ?: '{}', true);
  if (!is_array($datos)) $datos = [];
  if (isset($datos[$leadId])) $datos[$leadId]['wa'] = $estado;
  ftruncate($fp, 0); rewind($fp);
  fwrite($fp, json_encode($datos));
  flock($fp, LOCK_UN); fclose($fp);
}

function ml_pedir_lead($leadId) {
  list($token, $estado) = ml_token_pagina();
  if ($token === '') {
    cd_log('Lead ' . $leadId . ': sin token de página (' . $estado . ')');
    return [null, $estado];
  }
  list($codigo, $j) = ml_graph_get(rawurlencode($leadId) . '?fields=field_data,created_time,form_id', $token);
  if ($codigo < 200 || $codigo >= 300) {
    cd_log('Lead ' . $leadId . ': error al leerlo de Meta -> ' . $codigo . ' ' . substr((string)($j['error']['message'] ?? ''), 0, 300));
    return [null, 'error ' . $codigo];
  }
  $campos = [];
  foreach (($j['field_data'] ?? []) as $c) {
    $campos[(string)($c['name'] ?? '')] = (string)($c['values'][0] ?? '');
  }
  return [$campos, 'ok'];
}

// ---------- 3) Procesar los avisos ----------
$resultado = ['ok' => true, 'leads' => []];
foreach (($ev['entry'] ?? []) as $entrada) {
  foreach (($entrada['changes'] ?? []) as $cambio) {
    if (($cambio['field'] ?? '') !== 'leadgen') continue;
    // Solo los formularios de la página de Construye Digital: los avisos de las páginas
    // de los clientes (que el CRM reenvía aquí) se ignoran y nunca reciben este WhatsApp.
    if ((string)($cambio['value']['page_id'] ?? '') !== cd_conf('META_PAGE_ID')) continue;
    $leadId = (string)($cambio['value']['leadgen_id'] ?? '');
    if ($leadId === '' || !ml_marcar_nuevo($leadId)) continue;
    cd_log('Lead ' . $leadId . ': aviso recibido del formulario ' . (string)($cambio['value']['form_id'] ?? '?'));

    list($campos, $estado) = ml_pedir_lead($leadId);
    if ($campos === null) { ml_apuntar($leadId, $estado); $resultado['leads'][] = $estado; continue; }

    $nombre = trim($campos['full_name'] ?? ($campos['first_name'] ?? ''));
    $primer = $nombre === '' ? '' : preg_split('/\s+/u', $nombre)[0];
    $primer = mb_convert_case(mb_strtolower($primer, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
    $tel = cd_limpiar_tel($campos['phone_number'] ?? ($campos['phone'] ?? ''));
    if ($tel === '' || strlen($tel) < 10) {
      // Sin teléfono válido (p. ej. contacto de prueba con datos ficticios): se apuntan
      // solo los nombres de los campos recibidos, nunca sus valores.
      cd_log('Lead ' . $leadId . ': sin teléfono válido. Campos: ' . implode(', ', array_keys($campos)));
      ml_apuntar($leadId, 'sin teléfono');
      $resultado['leads'][] = 'sin teléfono';
      continue;
    }

    list($ok, $detalle) = cd_enviar_plantilla(
      $tel,
      cd_conf('WHATSAPP_PLANTILLA_FORMULARIO', 'bienvenida_formulario'),
      [$primer !== '' ? $primer : 'hola']
    );
    ml_apuntar($leadId, $detalle);
    $resultado['leads'][] = $detalle;
  }
}

// Meta solo necesita un 200 rápido; si no lo recibe, repite el aviso.
ml_responder(200, $resultado);
