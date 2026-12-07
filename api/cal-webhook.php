<?php
// =============================================================
// Webhook de Cal.com
// URL: https://presupuestos.construyedigital.es/api/cal-webhook
// Eventos que hay que marcar en Cal.com: Reserva creada, Reserva reprogramada
// y Reserva cancelada.
//
// Hace dos cosas:
//   1) WhatsApp: guarda la reserva y envía al cliente la confirmación por
//      WhatsApp (plantilla "confirmacion_llamada"). El recordatorio lo envía
//      recordatorios.php, que ejecuta cada hora una tarea programada de OVH.
//   2) API de conversiones de Meta: evento Schedule, solo si el visitante
//      aceptó las cookies (metadata.ads_consent = "1"). El event_id es el uid
//      de la reserva, igual que el eventID del píxel en /gracias.
//
// Las claves NO van en GitHub. Van en /homez.1566/btgdnzn/secretos-presupuestos.php
//   CAL_WEBHOOK_SECRET  Clave secreta del webhook (la misma en Cal.com)
//   META_CAPI_TOKEN     Token de la API de conversiones (opcional)
//   META_PIXEL_ID       Opcional. Por defecto 3520472938107320
//   META_TEST_CODE      Opcional. Código de prueba de Eventos de Meta
//   WHATSAPP_*          Ver api/whatsapp.php
// =============================================================

require __DIR__ . '/whatsapp.php';

header('Content-Type: application/json; charset=utf-8');

function responder($estado, $cuerpo) {
  http_response_code($estado);
  echo json_encode($cuerpo, JSON_UNESCAPED_UNICODE);
  exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') responder(405, ['error' => 'method']);
$bruto = file_get_contents('php://input');

// 1) Verificar la firma del webhook
$secreto = cd_conf('CAL_WEBHOOK_SECRET');
if ($secreto === '') responder(503, ['error' => 'CAL_WEBHOOK_SECRET sin configurar']);
$firma = $_SERVER['HTTP_X_CAL_SIGNATURE_256'] ?? '';
$esperada = hash_hmac('sha256', $bruto, $secreto);
if (!hash_equals($esperada, $firma)) responder(401, ['error' => 'firma']);

$ev = json_decode($bruto, true);
if (!is_array($ev)) responder(400, ['error' => 'json']);
$tipo = $ev['triggerEvent'] ?? '';
if ($tipo === 'PING') responder(200, ['ok' => true, 'ping' => true]);

$p = is_array($ev['payload'] ?? null) ? $ev['payload'] : [];
$meta = is_array($p['metadata'] ?? null) ? $p['metadata'] : [];
$r = is_array($p['responses'] ?? null) ? $p['responses'] : [];
$asist = (isset($p['attendees'][0]) && is_array($p['attendees'][0])) ? $p['attendees'][0] : [];

function valor($x) { return (is_array($x) && array_key_exists('value', $x)) ? $x['value'] : $x; }

$uid = (string)($p['uid'] ?? '');
$nombreOriginal = trim((string)(valor($r['name'] ?? null) ?: ($asist['name'] ?? '')));
$email = strtolower(trim((string)(valor($r['email'] ?? null) ?: ($asist['email'] ?? ''))));
$tel = cd_limpiar_tel(valor($r['attendeePhoneNumber'] ?? null) ?: (valor($r['telefono'] ?? null) ?: ($asist['phoneNumber'] ?? ($p['smsReminderNumber'] ?? ''))));
$inicio = (string)($p['startTime'] ?? '');
$enlace = (string)($meta['videoCallUrl'] ?? ($p['videoCallData']['url'] ?? ''));
if ($enlace === '' && preg_match('#^https?://#', (string)($p['location'] ?? ''))) $enlace = (string)$p['location'];
$slug = (string)($p['type'] ?? ($p['eventType']['slug'] ?? ''));

$resultado = ['ok' => true, 'evento' => $tipo];

// -------------------------------------------------------------
// 2) WhatsApp (solo para el evento de presupuestos)
// -------------------------------------------------------------
$eventoWhatsapp = cd_conf('WHATSAPP_EVENTO', 'presupuestos');
$esNuestroEvento = ($slug === '' || $slug === $eventoWhatsapp);

if ($esNuestroEvento && $uid !== '' && in_array($tipo, ['BOOKING_CREATED', 'BOOKING_RESCHEDULED', 'BOOKING_CANCELLED'], true)) {
  $viejo = (string)($p['rescheduleUid'] ?? ($p['fromReschedule'] ?? ''));
  $primerNombre = $nombreOriginal === '' ? '' : preg_split('/\s+/u', $nombreOriginal)[0];

  $enviarConfirmacion = false;
  cd_con_reservas(function ($reservas) use ($tipo, $uid, $viejo, $primerNombre, $tel, $inicio, $enlace, &$enviarConfirmacion) {
    if ($tipo === 'BOOKING_CANCELLED') {
      if (isset($reservas[$uid])) $reservas[$uid]['estado'] = 'cancelada';
      return $reservas;
    }
    if ($tipo === 'BOOKING_RESCHEDULED' && $viejo !== '' && isset($reservas[$viejo])) {
      $reservas[$viejo]['estado'] = 'reprogramada';
    }
    $yaEnviada = !empty($reservas[$uid]['confirmacion_enviada']);
    $reservas[$uid] = [
      'nombre' => $primerNombre,
      'tel' => $tel,
      'inicio' => $inicio,
      'enlace' => $enlace,
      'estado' => 'activa',
      'creada' => isset($reservas[$uid]['creada']) ? $reservas[$uid]['creada'] : time(),
      'confirmacion_enviada' => $yaEnviada,
      'recordatorio_enviado' => !empty($reservas[$uid]['recordatorio_enviado']),
    ];
    $enviarConfirmacion = !$yaEnviada && $tel !== '' && $inicio !== '';
    return $reservas;
  });

  if ($enviarConfirmacion) {
    list($ok, $detalle) = cd_enviar_plantilla(
      $tel,
      cd_conf('WHATSAPP_PLANTILLA_CONFIRMACION', 'confirmacion_llamada'),
      [$primerNombre !== '' ? $primerNombre : 'hola', cd_fecha_es($inicio), cd_hora_es($inicio), cd_texto_enlace($enlace)]
    );
    if ($ok) {
      cd_con_reservas(function ($reservas) use ($uid) {
        if (isset($reservas[$uid])) $reservas[$uid]['confirmacion_enviada'] = true;
        return $reservas;
      });
    }
    $resultado['whatsapp'] = $detalle;
  } elseif ($tel === '' && $tipo !== 'BOOKING_CANCELLED') {
    $resultado['whatsapp'] = 'sin teléfono';
  }
}

// -------------------------------------------------------------
// 3) API de conversiones de Meta (solo reservas nuevas con consentimiento)
// -------------------------------------------------------------
if ($tipo !== 'BOOKING_CREATED') responder(200, $resultado);
if ((string)($meta['ads_consent'] ?? '') !== '1') { $resultado['capi'] = 'sin consentimiento'; responder(200, $resultado); }

$token = cd_conf('META_CAPI_TOKEN');
if ($token === '') { $resultado['capi'] = 'desactivada (falta META_CAPI_TOKEN)'; responder(200, $resultado); }

function sha($v) { return hash('sha256', $v); }

$nombre = mb_strtolower($nombreOriginal, 'UTF-8');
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
    'event_id' => $uid,
    'action_source' => 'website',
    'event_source_url' => !empty($meta['url']) ? (string)$meta['url'] : 'https://presupuestos.construyedigital.es/',
    'user_data' => $user,
    'custom_data' => [
      'content_name' => 'Llamada gratuita presupuestos',
      'utm_content' => (string)($tracking['utm_content'] ?? ($meta['utm_content'] ?? ''))
    ]
  ]]
];
$codigoPrueba = cd_conf('META_TEST_CODE');
if ($codigoPrueba !== '') $cuerpo['test_event_code'] = $codigoPrueba;

$pixel = cd_conf('META_PIXEL_ID', '3520472938107320');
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
  $resultado['capi'] = 'error ' . $codigo;
  responder(200, $resultado); // 200 para que Cal.com no reintente y duplique el WhatsApp
}
$resultado['capi'] = 'enviado';
responder(200, $resultado);
