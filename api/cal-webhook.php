<?php
// =============================================================
// Webhook de Cal.com -> API de conversiones de Meta (evento Schedule)
// Versión PHP para el alojamiento de OVHcloud.
// URL: https://presupuestos.construyedigital.es/api/cal-webhook
//
// Las claves NO van en GitHub. Van en un archivo del servidor FUERA de la web:
//   /homez.1566/btgdnzn/secretos-presupuestos.php   (carpeta personal del FTP)
// con este contenido (lo rellena Zakaria):
//   <?php return ['META_CAPI_TOKEN' => '...', 'CAL_WEBHOOK_SECRET' => '...'];
// Claves posibles:
//   META_CAPI_TOKEN     Token de acceso de la API de conversiones
//   CAL_WEBHOOK_SECRET  Clave secreta del webhook (la misma en Cal.com)
//   META_PIXEL_ID       Opcional. Por defecto 3520472938107320
//   META_TEST_CODE      Opcional. Código de prueba de Eventos de Meta
//
// Solo envía el evento si el visitante aceptó las cookies en la landing
// (metadata.ads_consent = "1"). El event_id es el uid de la reserva, igual
// que el eventID del píxel en /gracias, para que Meta no lo cuente dos veces.
// =============================================================

header('Content-Type: application/json; charset=utf-8');

function responder($estado, $cuerpo) {
  http_response_code($estado);
  echo json_encode($cuerpo, JSON_UNESCAPED_UNICODE);
  exit;
}

$S = [];
foreach ([dirname(__DIR__, 2) . '/secretos-presupuestos.php', __DIR__ . '/secretos.php'] as $f) {
  if (is_file($f)) { $c = include $f; if (is_array($c)) { $S = $c; break; } }
}
$conf = function ($k, $porDefecto = '') use ($S) {
  return isset($S[$k]) && $S[$k] !== '' ? (string)$S[$k] : $porDefecto;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') responder(405, ['error' => 'method']);
$bruto = file_get_contents('php://input');

// 1) Verificar la firma del webhook
$secreto = $conf('CAL_WEBHOOK_SECRET');
if ($secreto === '') responder(503, ['error' => 'CAL_WEBHOOK_SECRET sin configurar']);
$firma = $_SERVER['HTTP_X_CAL_SIGNATURE_256'] ?? '';
$esperada = hash_hmac('sha256', $bruto, $secreto);
if (!hash_equals($esperada, $firma)) responder(401, ['error' => 'firma']);

$ev = json_decode($bruto, true);
if (!is_array($ev)) responder(400, ['error' => 'json']);
$tipo = $ev['triggerEvent'] ?? '';
if ($tipo === 'PING') responder(200, ['ok' => true, 'ping' => true]);
if ($tipo !== 'BOOKING_CREATED') responder(200, ['ok' => true, 'ignorado' => $tipo]);

$p = is_array($ev['payload'] ?? null) ? $ev['payload'] : [];
$meta = is_array($p['metadata'] ?? null) ? $p['metadata'] : [];
if ((string)($meta['ads_consent'] ?? '') !== '1') responder(200, ['ok' => true, 'sin_consentimiento' => true]);

$token = $conf('META_CAPI_TOKEN');
if ($token === '') responder(200, ['ok' => true, 'capi' => 'desactivada (falta META_CAPI_TOKEN)']);

// 2) Datos del asistente (cifrados con SHA-256 como exige Meta)
function sha($v) { return hash('sha256', $v); }
function valor($x) { return (is_array($x) && array_key_exists('value', $x)) ? $x['value'] : $x; }
function limpiarTel($t) {
  $d = preg_replace('/\D/', '', (string)$t);
  if ($d === '') return '';
  if (strpos($d, '00') === 0) $d = substr($d, 2);
  if (strlen($d) === 9) $d = '34' . $d; // móvil/fijo español sin prefijo
  return $d;
}

$r = is_array($p['responses'] ?? null) ? $p['responses'] : [];
$asist = (isset($p['attendees'][0]) && is_array($p['attendees'][0])) ? $p['attendees'][0] : [];

$email = strtolower(trim((string)(valor($r['email'] ?? null) ?: ($asist['email'] ?? ''))));
$tel = limpiarTel(valor($r['telefono'] ?? null) ?: (valor($r['attendeePhoneNumber'] ?? null) ?: ($asist['phoneNumber'] ?? ($p['smsReminderNumber'] ?? ''))));
$nombre = mb_strtolower(trim((string)(valor($r['name'] ?? null) ?: ($asist['name'] ?? ''))), 'UTF-8');
$partes = $nombre === '' ? [] : preg_split('/\s+/u', $nombre);

$user = ['country' => [sha('es')]];
if ($email !== '') $user['em'] = [sha($email)];
if ($tel !== '') $user['ph'] = [sha($tel)];
if (!empty($partes)) $user['fn'] = [sha(array_shift($partes))];
if (!empty($partes)) $user['ln'] = [sha(implode(' ', $partes))];
if (!empty($meta['fbp'])) $user['fbp'] = (string)$meta['fbp'];
if (!empty($meta['fbc'])) $user['fbc'] = (string)$meta['fbc'];

$tracking = is_array($p['tracking'] ?? null) ? $p['tracking'] : [];
$cuerpo = [
  'data' => [[
    'event_name' => 'Schedule',
    'event_time' => time(),
    'event_id' => (string)($p['uid'] ?? ''),
    'action_source' => 'website',
    'event_source_url' => !empty($meta['url']) ? (string)$meta['url'] : 'https://presupuestos.construyedigital.es/',
    'user_data' => $user,
    'custom_data' => [
      'content_name' => 'Llamada gratuita presupuestos',
      'utm_content' => (string)($tracking['utm_content'] ?? ($meta['utm_content'] ?? ''))
    ]
  ]]
];
$codigoPrueba = $conf('META_TEST_CODE');
if ($codigoPrueba !== '') $cuerpo['test_event_code'] = $codigoPrueba;

$pixel = $conf('META_PIXEL_ID', '3520472938107320');
$url = 'https://graph.facebook.com/v21.0/' . rawurlencode($pixel) . '/events?access_token=' . rawurlencode($token);

$ch = curl_init($url);
curl_setopt_array($ch, [
  CURLOPT_POST => true,
  CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
  CURLOPT_POSTFIELDS => json_encode($cuerpo, JSON_UNESCAPED_UNICODE),
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_TIMEOUT => 15,
]);
$txt = curl_exec($ch);
$codigo = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($txt === false || $codigo < 200 || $codigo >= 300) {
  error_log('Meta CAPI ' . $codigo . ' ' . substr((string)$txt, 0, 500));
  responder(502, ['error' => 'meta', 'status' => $codigo]);
}
responder(200, ['ok' => true, 'meta' => json_decode($txt, true)]);
