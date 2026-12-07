/* =========================================================
   Banner de cookies (RGPD/LSSI) + carga del píxel de Meta
   El píxel SOLO se carga si el visitante pulsa "Aceptar".
   ========================================================= */
(function () {
  var CLAVE = "cd_consent_v1";
  var cfg = window.CD_CONFIG || {};

  function leer() {
    try { var v = JSON.parse(localStorage.getItem(CLAVE)); return v && v.estado ? v : null; }
    catch (e) { return null; }
  }
  function guardar(estado) {
    try { localStorage.setItem(CLAVE, JSON.stringify({ estado: estado, fecha: new Date().toISOString() })); } catch (e) {}
  }
  function borrarCookiesMeta() {
    ["_fbp", "_fbc"].forEach(function (n) {
      var dom = location.hostname;
      document.cookie = n + "=; Max-Age=0; path=/";
      document.cookie = n + "=; Max-Age=0; path=/; domain=." + dom;
    });
  }

  var colaEventos = [];
  var pixelCargado = false;

  function cargarPixel() {
    if (pixelCargado || !cfg.pixelId) return;
    pixelCargado = true;
    /* Código base oficial del píxel de Meta */
    !function (f, b, e, v, n, t, s) {
      if (f.fbq) return; n = f.fbq = function () { n.callMethod ? n.callMethod.apply(n, arguments) : n.queue.push(arguments) };
      if (!f._fbq) f._fbq = n; n.push = n; n.loaded = !0; n.version = "2.0"; n.queue = []; t = b.createElement(e); t.async = !0;
      t.src = v; s = b.getElementsByTagName(e)[0]; s.parentNode.insertBefore(t, s)
    }(window, document, "script", "https://connect.facebook.net/en_US/fbevents.js");
    window.fbq("init", cfg.pixelId);
    window.fbq("track", "PageView");
    colaEventos.forEach(function (ev) { window.fbq.apply(null, ev); });
    colaEventos = [];
    document.dispatchEvent(new CustomEvent("cd:pixel-listo"));
  }

  /* API pública: CD.track("Schedule", {...}, {eventID: "..."}) */
  window.CD = window.CD || {};
  window.CD.consentido = function () { var c = leer(); return !!(c && c.estado === "aceptado"); };
  window.CD.track = function (nombre, datos, opciones) {
    var args = ["track", nombre, datos || {}, opciones || {}];
    if (!window.CD.consentido()) return false;
    if (pixelCargado && window.fbq) window.fbq.apply(null, args); else colaEventos.push(args);
    return true;
  };

  function mostrarBanner() { var b = document.getElementById("cookies"); if (b) { b.hidden = false; } }
  function ocultarBanner() { var b = document.getElementById("cookies"); if (b) b.hidden = true; }

  function decidir(estado) {
    guardar(estado);
    ocultarBanner();
    if (estado === "aceptado") cargarPixel();
    else borrarCookiesMeta();
    document.dispatchEvent(new CustomEvent("cd:consentimiento", { detail: estado }));
  }

  document.addEventListener("DOMContentLoaded", function () {
    var b = document.getElementById("cookies");
    if (b) {
      b.querySelector(".aceptar").addEventListener("click", function () { decidir("aceptado"); });
      b.querySelector(".rechazar").addEventListener("click", function () { decidir("rechazado"); });
    }
    document.querySelectorAll("[data-abrir-cookies]").forEach(function (el) {
      el.addEventListener("click", function (e) { e.preventDefault(); mostrarBanner(); });
    });
    var c = leer();
    if (!c) mostrarBanner();
    else if (c.estado === "aceptado") cargarPixel();
  });
})();
