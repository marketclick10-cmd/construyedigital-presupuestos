/* =========================================================
   Landing: calendario de Cal.com embebido + UTMs + botón móvil
   ========================================================= */
(function () {
  var cfg = window.CD_CONFIG || {};
  var CLAVE_UTM = "cd_utm_v1";
  var CAMPOS_UTM = ["utm_source", "utm_medium", "utm_campaign", "utm_content", "utm_term", "fbclid"];

  /* 1) Guardar UTMs de la URL (se conservan si el visitante navega por la web) */
  function utms() {
    var q = new URLSearchParams(location.search), guardadas = {};
    try { guardadas = JSON.parse(sessionStorage.getItem(CLAVE_UTM)) || {}; } catch (e) {}
    var nuevas = {}, hay = false;
    CAMPOS_UTM.forEach(function (k) { var v = q.get(k); if (v) { nuevas[k] = v.slice(0, 120); hay = true; } });
    var res = hay ? nuevas : guardadas;
    try { sessionStorage.setItem(CLAVE_UTM, JSON.stringify(res)); } catch (e) {}
    return res;
  }
  var U = utms();

  function leerCookie(n) {
    var m = document.cookie.match(new RegExp("(?:^|; )" + n + "=([^;]*)"));
    return m ? decodeURIComponent(m[1]) : "";
  }

  /* 2) Calendario de Cal.com */
  function configCal() {
    var c = { layout: "month_view", theme: "light" };
    // UTMs: Cal.com las guarda en la reserva
    ["utm_source", "utm_medium", "utm_campaign", "utm_content", "utm_term"].forEach(function (k) { if (U[k]) c[k] = U[k]; });
    // Metadatos para la API de conversiones (solo si hay consentimiento)
    if (window.CD && window.CD.consentido()) {
      c["metadata[ads_consent]"] = "1";
      var fbp = leerCookie("_fbp"), fbc = leerCookie("_fbc");
      if (!fbc && U.fbclid) fbc = "fb.1." + Date.now() + "." + U.fbclid;
      if (fbp) c["metadata[fbp]"] = fbp;
      if (fbc) c["metadata[fbc]"] = fbc;
      c["metadata[url]"] = location.origin + location.pathname;
    }
    return c;
  }

  function irAGracias(datos) {
    var p = new URLSearchParams();
    if (datos && datos.uid) p.set("uid", datos.uid);
    if (datos && datos.startTime) p.set("inicio", datos.startTime);
    ["utm_source", "utm_medium", "utm_campaign", "utm_content"].forEach(function (k) { if (U[k]) p.set(k, U[k]); });
    location.href = (cfg.urlGracias || "/gracias") + (p.toString() ? "?" + p.toString() : "");
  }

  var calIniciado = false;
  function iniciarCal() {
    var caja = document.getElementById("cal-inline");
    if (!caja) return;
    if (!cfg.calLink) {
      caja.innerHTML = '<div class="cal-aviso"><strong>Calendario en preparación</strong>' +
        '<p>Muy pronto podrás reservar aquí tu llamada. Mientras tanto, escríbenos a ' +
        '<a href="mailto:correo@construyedigital.es">correo@construyedigital.es</a> o llama al ' +
        '<a href="tel:+34602849099">602&nbsp;849&nbsp;099</a>.</p></div>';
      return;
    }
    calIniciado = true;
    numCal += 1;
    var ns = "llamada" + numCal;
    caja.innerHTML = "";

    /* Código oficial de inserción de Cal.com */
    (function (C, A, L) { var p = function (a, ar) { a.q.push(ar); }; var d = C.document; C.Cal = C.Cal || function () { var cal = C.Cal; var ar = arguments; if (!cal.loaded) { cal.ns = {}; cal.q = cal.q || []; d.head.appendChild(d.createElement("script")).src = A; cal.loaded = true; } if (ar[0] === L) { var api = function () { p(api, arguments); }; var namespace = ar[1]; api.q = api.q || []; if (typeof namespace === "string") { cal.ns[namespace] = cal.ns[namespace] || api; p(cal.ns[namespace], ar); p(cal, ["initNamespace", namespace]); } else p(cal, ar); return; } p(cal, ar); }; })(window, "https://app.cal.com/embed/embed.js", "init");

    window.Cal("init", ns, { origin: "https://app.cal.com" });
    var api = window.Cal.ns[ns];
    api("inline", { elementOrSelector: "#cal-inline", calLink: cfg.calLink, config: configCal() });
    api("ui", {
      theme: "light", layout: "month_view",
      hideEventTypeDetails: window.matchMedia("(max-width: 760px)").matches,
      cssVarsPerTheme: { light: { "cal-brand": "#2060E0" } }
    });
    function exito(e) {
      if (hecho) return; hecho = true;
      var d = (e && e.detail && e.detail.data) || {};
      var b = d.booking || d;
      irAGracias({ uid: b.uid || d.uid, startTime: b.startTime || d.startTime });
    }
    api("on", { action: "bookingSuccessfulV2", callback: exito });
    api("on", { action: "bookingSuccessful", callback: exito });
    /* Si el visitante ya está eligiendo hora, no recargamos el calendario */
  }
  var numCal = 0, hecho = false, interactuado = false;
  /* Si el visitante hace clic dentro del calendario, ya no se recarga */
  window.addEventListener("blur", function () {
    setTimeout(function () {
      var a = document.activeElement;
      if (a && a.tagName === "IFRAME" && a.closest("#cal-inline")) interactuado = true;
    }, 0);
  });

  /* El calendario se carga en cuanto el visitante
     decide sobre las cookies (o a los 2,5 s si no decide). Si acepta después,
     se recarga para poder enviar la reserva a Meta con su consentimiento. */
  document.addEventListener("DOMContentLoaded", function () {
    var decidido = false; try { decidido = !!localStorage.getItem("cd_consent_v1"); } catch (e) {}
    if (decidido) iniciarCal(); else setTimeout(function () { if (!calIniciado) iniciarCal(); }, 2500);
    document.addEventListener("cd:consentimiento", function (e) {
      if (!calIniciado) iniciarCal();
      else if (e.detail === "aceptado" && !interactuado && !hecho) { calIniciado = false; iniciarCal(); }
    });

    /* Botones "Reservar": si el calendario aún no se ha cargado, se carga ya */
    document.querySelectorAll("[data-ir-calendario]").forEach(function (b) {
      b.addEventListener("click", function () { if (!calIniciado) iniciarCal(); });
    });

    /* Botón fijo en móvil: solo aparece cuando NO se ven ni el botón
       principal ni el calendario */
    var fijo = document.querySelector(".cta-movil"),
        zonas = [document.querySelector(".boton--hero"), document.getElementById("reservar")].filter(Boolean),
        visibles = {};
    if (fijo && zonas.length && "IntersectionObserver" in window) {
      var obs = new IntersectionObserver(function (ent) {
        ent.forEach(function (x) { visibles[zonas.indexOf(x.target)] = x.isIntersecting; });
        var alguna = Object.keys(visibles).some(function (k) { return visibles[k]; });
        fijo.classList.toggle("oculto", alguna);
      }, { threshold: 0.1 });
      zonas.forEach(function (z) { obs.observe(z); });
    }

    /* Vídeo principal: empieza en silencio; "Activar sonido" lo reinicia con audio */
    var v = document.getElementById("video-principal"), bs = document.getElementById("activar-sonido");
    if (v && bs) {
      /* Por si el navegador no arranca el vídeo solo */
      var arranca = v.play(); if (arranca && arranca.catch) arranca.catch(function () {});
      bs.addEventListener("click", function () {
        v.muted = false; v.loop = false; v.currentTime = 0; v.controls = true;
        bs.hidden = true;
        var pr = v.play();
        if (pr && pr.catch) pr.catch(function () {
          /* Si el navegador bloquea el sonido, sigue en silencio y se puede activar con los controles */
          v.muted = true; v.play().catch(function () {});
        });
      });
    }
    /* Al reproducir un vídeo con sonido, se pausan los demás */
    var vids = document.querySelectorAll("video");
    vids.forEach(function (x) {
      x.addEventListener("play", function () {
        if (x.muted) return;
        vids.forEach(function (o) { if (o !== x && !o.paused) o.pause(); });
      });
    });

  });
})();
