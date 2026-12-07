<?php
// =============================================================
// Funciones de WhatsApp (API de WhatsApp Cloud de Meta) y registro de reservas.
// Lo usan cal-webhook.php (confirmación) y recordatorios.php (recordatorio).
// Este archivo no se puede abrir desde el navegador (.htaccess).
//
// Claves necesarias en /homez.1566/btgdnzn/secretos-presupuestos.php:
//   WHATSAPP_TOKEN        Token de acceso permanente de la API de WhatsApp
//   WHATSAPP_PHONE_ID     Identificador del número de teléfono (Phone number ID)
// Opcionales:
//   WHATSAPP_PLANTILLA_CONFIRMACION  Por defecto: confirmacion_llamada
//   WHATSAPP_PLANTILLA_RECORDATORIO  Por defecto: recordatorio_llamada
//   WHATSAPP_IDIOMA                  Por defecto: es
//   WHATSAPP_EVENTO                  Por defecto: presupuestos (slug del evento de Cal.com)
//   WHATSAPP_MINUTOS_RECORDATORIO    Por defecto: 120 (se envía en las 2 h previas)
// =============================================================

if (!function_exists('cd_secretos')) {

function cd_secretos() {
  static $S = null;
  if ($S !== null) return $S;
  $S = [];
  foreach ([dirname(__DIR__, 2) . '/secretos-presupuestos.php', __DIR__ . '/secretos.php'] as $f) {
    if (is_file($f)) { $c = include $f; if (is_array($c)) { $S = $c; break; } }
  }
  return $S;
}

function cd_conf($k, $porDefecto = '') {
  $S = cd_secretos();
  return isset($S[$k]) && $S[$k] !== '' ? (string)$S[$k] : $porDefecto;
}

function cd_log($texto) {
  $f = dirname(__DIR__, 2) . '/whatsapp-presupuestos.log';
  @file_put_contents($f, date('c') . ' ' . $texto . "\n", FILE_APPEND | LOCK_EX);
}

// ---------- Teléfono ----------
function cd_limpiar_tel($t) {
  $d = preg_replace('/\D/', '', (string)$t);
  if ($d === '') return '';
  if (strpos($d, '00') === 0) $d = substr($d, 2);
  if (strlen($d) === 9) $d = '34' . $d; // número español sin prefijo
  return $d;
}

// ---------- Fechas en español (hora de España) ----------
function cd_fecha_es($iso) {
  $dias = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
  $meses = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto',
            'septiembre', 'octubre', 'noviembre', 'diciembre'];
  $d = new DateTime($iso);
  $d->setTimezone(new DateTimeZone('Europe/Madrid'));
  return $dias[(int)$d->format('w')] . ' ' . (int)$d->format('j') . ' de ' . $meses[(int)$d->format('n') - 1];
}

function cd_hora_es($iso) {
  $d = new DateTime($iso);
  $d->setTimezone(new DateTimeZone('Europe/Madrid'));
  return $d->format('H:i');
}

// WhatsApp no admite saltos de línea ni muchos espacios seguidos en las variables
function cd_param($texto) {
  $t = preg_replace('/\s+/u', ' ', trim((string)$texto));
  return $t === '' ? '-' : mb_substr($t, 0, 900, 'UTF-8');
}

// ---------- Envío de una plantilla aprobada ----------
// Devuelve [ok(bool), detalle(string)]
function cd_enviar_plantilla($tel, $plantilla, array $parametros) {
  $token = cd_conf('WHATSAPP_TOKEN');
  $phoneId = cd_conf('WHATSAPP_PHONE_ID');
  if ($token === '' || $phoneId === '') return [false, 'WhatsApp sin configurar'];
  if ($tel === '') return [false, 'sin teléfono'];

  $params = [];
  foreach ($parametros as $p) $params[] = ['type' => 'text', 'text' => cd_param($p)];

  $cuerpo = [
    'messaging_product' => 'whatsapp',
    'to' => $tel,
    'type' => 'template',
    'template' => [
      'name' => $plantilla,
      'language' => ['code' => cd_conf('WHATSAPP_IDIOMA', 'es')],
      'components' => [['type' => 'body', 'parameters' => $params]],
    ],
  ];

  $ch = curl_init('https://graph.facebook.com/v21.0/' . rawurlencode($phoneId) . '/messages');
  curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $token],
    CURLOPT_POSTFIELDS => json_encode($cuerpo, JSON_UNESCAPED_UNICODE),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 15,
  ]);
  $txt = curl_exec($ch);
  $codigo = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);

  $ok = $txt !== false && $codigo >= 200 && $codigo < 300;
  // En el registro no se guarda el número completo
  cd_log('WhatsApp ' . $plantilla . ' a ***' . substr($tel, -3) . ' -> ' . $codigo . ($ok ? '' : ' ' . substr((string)$txt, 0, 300)));
  return [$ok, $ok ? 'enviado' : ('error ' . $codigo)];
}

// ---------- Registro de reservas (fuera de la carpeta pública) ----------
function cd_ruta_reservas() {
  return dirname(__DIR__, 2) . '/reservas-presupuestos.json';
}

// Abre el registro con bloqueo, ejecuta $fn($reservas) y guarda lo que devuelva
function cd_con_reservas(callable $fn) {
  $fp = fopen(cd_ruta_reservas(), 'c+');
  if (!$fp) { cd_log('No se puede abrir el registro de reservas'); return $fn([]); }
  flock($fp, LOCK_EX);
  $txt = stream_get_contents($fp);
  $reservas = json_decode($txt ?: '{}', true);
  if (!is_array($reservas)) $reservas = [];

  $nuevas = $fn($reservas);

  // Limpieza: se olvidan las reservas de hace más de 7 días
  $limite = time() - 7 * 86400;
  foreach ($nuevas as $uid => $r) {
    if (isset($r['inicio']) && strtotime($r['inicio']) < $limite) unset($nuevas[$uid]);
  }
  ftruncate($fp, 0);
  rewind($fp);
  fwrite($fp, json_encode($nuevas, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
  fflush($fp);
  flock($fp, LOCK_UN);
  fclose($fp);
  return $nuevas;
}

// Texto del enlace de la videollamada
function cd_texto_enlace($enlace) {
  return $enlace !== '' ? $enlace : 'el enlace que te hemos enviado por email';
}

}
