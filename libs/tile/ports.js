/* Network Switch – Anzeige der Ports (übernommen aus der Omada-Library desselben Autors): Zustand (Farbe), Anschlussart, Schild, Detail-Liste.
   switch.js übergibt je Port eine Beschreibung:
   {port, off (abgeschaltet), enable (true/false/null = nicht bekannt), link, speed (Mbit/s), duplex (1 halb, 2 voll),
    phys (0 RJ45, 1 SFP, 2 SFP+, 3 Combo, null unbekannt)}
   Farben nach Bedeutung: grün = Link, gelb = Link nur mit 10/100 Mbit/s oder Halbduplex,
   grau = kein Link bzw. abgeschaltet. Keine Farbe je Geschwindigkeit, der Wert steht als Text dabei. */
(function () {
  'use strict';
  const NS = window.NS;
  const P = NS.ports = {};

  // Langsame Verbindung: unter 1 Gbit/s oder Halbduplex. Unbekannte Geschwindigkeit gilt nicht als langsam.
  P.slow = p => !!p.link && ((typeof p.speed === 'number' && p.speed > 0 && p.speed < 1000) || p.duplex === 1);
  // Zustand als Rolle der CSS-Klassen: inactive, '' (kein Link), warning, ok
  P.state = p => p.off ? 'inactive' : (!p.link ? '' : (P.slow(p) ? 'warning' : 'ok'));
  P.dot = cls => '<span class="dot' + (cls ? ' ' + cls : '') + '"></span>';
  // Anschlussart, leer wenn der Switch sie nicht liefert
  P.conn = p => ['RJ45', 'SFP', 'SFP+', NS.T('Combo')][p.phys] || '';
  // Schild über der Buchse: Anschlussart, RJ45 ohne Schild
  P.tag = p => p.phys === 0 ? '' : P.conn(p);
  P.speed = p => p.link && !p.off ? NS.speed(p.speed) + (p.duplex === 1 ? ' ' + NS.T('half duplex') : '') : '';
  // Nebenzeile der Portliste: Anschlussart, Geschwindigkeit
  P.line = p => [P.conn(p), P.speed(p).trim()].filter(Boolean);

  // Frontpanel: Schild (nur wenn vorhanden) und Buchse; die Ports sind im Panel unten ausgerichtet
  P.jack = p => {
    const tag = P.tag(p);
    return (tag ? '<span class="kind">' + NS.esc(tag) + '</span>' : '') + '<span class="jack"></span>';
  };
  P.classes = p => ['port', (p.phys === 1 || p.phys === 2) ? 'sfp' : '', P.state(p)].filter(Boolean).join(' ');

  // Detail-Zeile für Port-Fenster und Tooltip: [Rolle des Punkts, Bezeichnung, Wert]
  P.facts = p => {
    const rows = [];
    if (typeof p.enable === 'boolean') rows.push([p.enable ? 'on' : '', NS.T('Port active'), p.enable ? NS.T('On') : NS.T('Off')]);
    if (!p.off) rows.push([p.link ? 'ok' : '', NS.T('Link'), p.link ? NS.T('Connected') : NS.T('No link')]);
    if (P.speed(p).trim()) rows.push([P.slow(p) ? 'warning' : 'ok', NS.T('Speed'), P.speed(p).trim()]);
    if (P.conn(p)) rows.push(['neutral', NS.T('Type'), P.conn(p)]);
    return rows;
  };
  P.factsHtml = rows => '<div class="pfacts">' + rows.map(([cls, label, value]) => P.dot(cls) + '<span class="muted">' + NS.esc(label) + '</span><span>' + NS.esc(value) + '</span>').join('') + '</div>';

  // Tooltip mit den Details des Ports. Das Skript des Moduls liefert über P.tip(Port) Überschrift und Zeilen: {head, rows}.
  // Eigenes Element statt title, weil title keine Farben kann; nur bei Zeigegeräten mit Hover (nicht auf Touch).
  P.tip = () => null;
  const tip = document.createElement('div');
  tip.className = 'tip';
  tip.hidden = true;
  document.body.appendChild(tip);
  let current = null;
  const canHover = !window.matchMedia || window.matchMedia('(hover: hover)').matches;
  const hide = () => { current = null; tip.hidden = true; };
  function show(el) {
    const info = P.tip(el.dataset.tip);
    if (!info) { hide(); return; }
    current = el.dataset.tip;
    tip.innerHTML = '<div class="sheethead">' + NS.esc(info.head) + '</div>' + P.factsHtml(info.rows);
    tip.hidden = false;
    // Unter dem Port, sonst darüber; passt beides nicht, in den sichtbaren Bereich geschoben
    const r = el.getBoundingClientRect(), w = tip.offsetWidth, h = tip.offsetHeight, gap = 6;
    let y = r.bottom + gap;
    if (y + h > window.innerHeight - 4 && r.top - gap - h >= 4) y = r.top - gap - h;
    tip.style.left = Math.max(4, Math.min(r.left + r.width / 2 - w / 2, window.innerWidth - w - 4)) + 'px';
    tip.style.top = Math.max(4, Math.min(y, window.innerHeight - h - 4)) + 'px';
  }
  if (canHover) {
    const app = document.getElementById('app');
    app.addEventListener('mouseover', e => {
      const el = e.target.closest('[data-tip]');
      if (!el || app.querySelector('.dialog')) { hide(); return; }
      if (current !== el.dataset.tip) show(el);
    });
    document.documentElement.addEventListener('mouseleave', hide);
    app.addEventListener('click', hide);
    app.addEventListener('scroll', hide, true);
    // Neue Daten: Tooltip des Ports unter dem Zeiger mit den neuen Werten zeigen
    NS.afterRender = root => {
      if (current === null) return;
      const el = root.querySelector('[data-tip="' + current + '"]');
      if (el) show(el); else hide();
    };
  }
})();
