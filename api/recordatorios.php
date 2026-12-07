<?php
// =============================================================
// Recordatorio por WhatsApp antes de la videollamada.
// Lo ejecuta cada hora una "tarea programada" (Cron) del alojamiento de OVH:
//   Comando: presupuestos/api/recordatorios.php   (lenguaje PHP)
// No se puede abrir desde el navegador.
//
// Envía la plantilla "recordatorio_llamada" a cada reserva activa que empiece
// en los próximos WHATSAPP_MINUTOS_RECORDATORIO minutos (120 por defecto).
// Como la tarea corre cada hora, el aviso llega entre 1 y 2 horas antes.
// Si la reserva se hizo con menos de 3 horas de margen, no se envía
// recordatorio (la confirmación acaba de llegar).
// =============================================================

if (PHP_SAPI !== 'cli') {
  http_response_code(403);
  exit('Prohibido');
}

require __DIR__ . '/whatsapp.php';

$ventana = (int)cd_conf('WHATSAPP_MINUTOS_RECORDATORIO', '120') * 60;
$ahora = time();
$pendientes = [];

cd_con_reservas(function ($reservas) use ($ahora, $ventana, &$pendientes) {
  foreach ($reservas as $uid => $r) {
    if (($r['estado'] ?? '') !== 'activa' || !empty($r['recordatorio_enviado'])) continue;
    if (empty($r['tel']) || empty($r['inicio'])) continue;
    $inicio = strtotime($r['inicio']);
    $falta = $inicio - $ahora;
    if ($falta <= 0 || $falta > $ventana) continue;
    if (!empty($r['creada']) && $inicio - (int)$r['creada'] < 3 * 3600) {
      $reservas[$uid]['recordatorio_enviado'] = true; // reserva de última hora: sin recordatorio
      continue;
    }
    $pendientes[$uid] = $r;
  }
  return $reservas;
});

$enviados = 0;
foreach ($pendientes as $uid => $r) {
  list($ok, $detalle) = cd_enviar_plantilla(
    $r['tel'],
    cd_conf('WHATSAPP_PLANTILLA_RECORDATORIO', 'recordatorio_llamada'),
    [$r['nombre'] !== '' ? $r['nombre'] : 'hola', cd_hora_es($r['inicio']), cd_texto_enlace($r['enlace'] ?? '')]
  );
  if ($ok) {
    $enviados++;
    cd_con_reservas(function ($reservas) use ($uid) {
      if (isset($reservas[$uid])) $reservas[$uid]['recordatorio_enviado'] = true;
      return $reservas;
    });
  }
}

echo 'Recordatorios enviados: ' . $enviados . "\n";
