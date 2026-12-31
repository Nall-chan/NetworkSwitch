/* Network Switch – Kachel des Switches: Frontpanel mit Link, Geschwindigkeit und PoE je Port.
   Übernommen aus der Omada-Library desselben Autors (libs/tile/switch.js), Aussehen und Bedienung sind gleich.
   Klick auf einen Port öffnet ein Fenster mit „Port aktivieren/deaktivieren“, „PoE ein/aus“ (nur mit Statusvariable, es wird
   deren Aktion ausgeführt) und „PoE neu starten“ (je mit Sicherheitsabfrage).
   Daten (GetTileData): status, cpu (Statusvariablen), fans (Statusvariablen der Lüfter, die nicht in Ordnung sind),
   poeUsed, poeTotal (W) und
   ports: [{port, name, link, speed (Mbit/s), duplex, phys (siehe ports.js), poe (W, nur mit Herstellerwerten), poeState (1 aus, 2 sucht,
            3 liefert, 4 Fehler, 5 Test, 6 anderer Fehler), poeClass (0 bis 4 oder null),
            poeEnable, enable ({ident, value, action}; ident leer ohne Variable, oder null), protected, recover, rx, tx, errors, discards}] */
(function () {
  'use strict';
  const NS = window.NS;
  // Ab hier passen nicht mehr alle Angaben ins Frontpanel (tile.css: .dense)
  const DENSE = 24;
  const W = v => NS.num(v, 1) + ' W';
  const M = v => NS.num(v, 2) + ' Mbit/s';

  // Schaltbar nur mit Statusvariable; ohne Variable liefert die Instanz nur den Zustand (ident leer)
  const switchable = v => !!(v && v.ident);
  const poeState = p => p.poeEnable ? !!p.poeEnable.value : null;
  // PoE-Neustart: nur mit Schreibzugang, bei eingeschaltetem PoE und nicht an geschützten Ports
  const canRecover = p => p.recover && !p.protected && poeState(p) === true;
  const hasActions = p => switchable(p.enable) || switchable(p.poeEnable) || canRecover(p);

  const portLabel = p => p.name || NS.F('Port %d', p.port);

  // Beschreibung für die gemeinsame Port-Anzeige (ports.js)
  const desc = p => ({
    port: p.port, phys: p.phys, link: !!p.link, speed: p.speed, duplex: p.duplex,
    enable: p.enable ? !!p.enable.value : null, off: !!p.enable && !p.enable.value
  });

  const delivering = p => p.poeState === 3 || p.poe > 0;
  const faulty = p => p.poeState === 4 || p.poeState === 6;
  // PoE als Text: Watt (Herstellerwerte), sonst Zustand und Klasse laut RFC 3621
  function poeText(p) {
    const parts = [];
    if (faulty(p)) parts.push(NS.T('Fault'));
    else if (typeof p.poe === 'number') parts.push(W(p.poe));
    else parts.push(({ 2: NS.T('Searching'), 3: NS.T('Delivering'), 5: NS.T('Test') })[p.poeState] || NS.T('On'));
    if (typeof p.poeClass === 'number') parts.push(NS.F('Class %d', p.poeClass));
    return parts.join(' · ');
  }
  // Kurzform im Frontpanel: Zahl bzw. Klasse, „sucht“ bleibt leer
  function poeShort(p, compact) {
    if (faulty(p)) return NS.T('Fault');
    if (typeof p.poe === 'number') return compact ? NS.num(p.poe, 1) : W(p.poe);
    if (!delivering(p)) return '';
    return typeof p.poeClass === 'number' ? NS.F(compact ? 'C%d' : 'Class %d', p.poeClass) : NS.T('On');
  }

  // Details für Port-Fenster und Tooltip
  function details(p) {
    const label = portLabel(p), d = desc(p), on = poeState(p);
    const rows = NS.ports.facts(d);
    if (on !== null) rows.push([on ? (faulty(p) ? 'error' : 'on') : '', NS.T('PoE'), on ? poeText(p) : NS.T('Off')]);
    if (d.link && !d.off) {
      if (typeof p.rx === 'number') rows.push(['neutral', NS.T('Receive'), M(p.rx)]);
      if (typeof p.tx === 'number') rows.push(['neutral', NS.T('Transmit'), M(p.tx)]);
    }
    if (p.errors > 0) rows.push(['neutral', NS.T('Faulty packets'), NS.num(p.errors, 0)]);
    if (p.discards > 0) rows.push(['neutral', NS.T('Discarded packets'), NS.num(p.discards, 0)]);
    return { head: NS.F('Port %d', p.port) + (p.name ? ' · ' + label : ''), rows: rows };
  }
  const findPort = port => (NS.data.ports || []).find(x => String(x.port) === port);
  NS.ports.tip = port => {
    const p = findPort(port);
    return p ? details(p) : null;
  };

  // Port-Fenster: Zustand und die Aktionen getrennt (Port / PoE)
  NS.handlers.port = el => {
    const p = findPort(el.dataset.port);
    if (!p) return;
    const label = portLabel(p);
    const active = p.enable ? !!p.enable.value : true;
    const poeOn = poeState(p);
    const info = details(p);
    const blockedPort = active && p.protected, blockedPoe = poeOn && p.protected;
    let html = '<div class="sheethead">' + NS.esc(info.head) + '</div>' + NS.ports.factsHtml(info.rows) + '<div class="acts">';
    // Schalter nur mit Statusvariable (ident); ausgeführt wird deren Aktion
    if (switchable(p.enable)) {
      html += '<button class="tool' + (active ? ' danger' : '') + '"' + ((p.enable.action && !blockedPort) ? '' : ' disabled') + NS.vact(p.enable, !active) +
        ' data-confirm="' + NS.esc(NS.F(active ? 'Disable port %d (%s)? Connected devices lose their connection.' : 'Enable port %d (%s)?', p.port, label)) + '">' +
        NS.icon('network-wired') + ' ' + NS.esc(NS.T(active ? 'Disable port' : 'Enable port')) + '</button>';
    }
    if (switchable(p.poeEnable)) {
      html += '<button class="tool"' + ((p.poeEnable.action && !blockedPoe) ? '' : ' disabled') + NS.vact(p.poeEnable, !poeOn) +
        ' data-confirm="' + NS.esc(NS.F(poeOn ? 'Switch PoE off at port %d (%s)?' : 'Switch PoE on at port %d (%s)?', p.port, label)) + '">' +
        NS.icon('bolt') + ' ' + NS.esc(NS.T(poeOn ? 'Switch PoE off' : 'Switch PoE on')) + '</button>';
    }
    if ((switchable(p.enable) && blockedPort) || (switchable(p.poeEnable) && blockedPoe)) {
      html += '<div class="muted hint">' + NS.icon('lock') + ' ' + NS.esc(NS.T('Protected: connection to Symcon or entered as protected port')) + '</div>';
    }
    if (canRecover(p)) {
      html += '<button class="tool" data-act="TilePoeRecovery" data-value="' + NS.esc(String(p.port)) +
        '" data-confirm="' + NS.esc(NS.F('Restart PoE at port %d (%s)? The connected device is switched off briefly.', p.port, label)) + '">' +
        NS.icon('rotate') + ' ' + NS.esc(NS.T('Restart PoE')) + '</button>';
    }
    NS.sheet(html + '</div>');
  };

  // withPoe: Das Panel hat PoE-Ports. Dann haben alle Ports zwei feste Zeilen (Geschwindigkeit, PoE), damit die Buchsen auf einer Höhe bleiben
  function portTile(p, compact, withPoe) {
    const on = poeState(p);
    const d = desc(p);
    const cls = [NS.ports.classes(d), (on === true && delivering(p)) ? 'poe' : '', on === false ? 'poeoff' : ''].filter(Boolean).join(' ');
    let first = NS.esc(d.link ? NS.speed(p.speed, true) : ''), second = '';
    if (on === false) {
      second = NS.icon('bolt') + NS.esc(compact ? NS.T('Off') : NS.T('PoE off'));
    } else if (on === true) {
      const text = poeShort(p, compact);
      second = text ? NS.icon('bolt') + NS.esc(text) : '';
    }
    if (d.off) {
      first = NS.icon('ban') + NS.esc(NS.T('Off'));
      second = '';
    }
    const inner = NS.ports.jack(d) + '<span class="num">' + p.port + '</span><span class="pname">' + NS.esc(portLabel(p)) + '</span><span class="pw">' + first + '</span>' +
      (withPoe ? '<span class="pw pwr">' + second + '</span>' : '');
    const tip = ' data-tip="' + p.port + '"';
    if (hasActions(p)) {
      return '<button class="' + cls + '"' + tip + ' data-on="port" data-port="' + p.port + '">' + inner + '</button>';
    }
    return '<div class="' + cls + '"' + tip + '>' + inner + '</div>';
  }

  // Zeile der Portliste (nur verbundene oder abgeschaltete Ports)
  function portRow(p) {
    const on = poeState(p);
    const d = desc(p);
    const side = [];
    if (d.link && !d.off) {
      if (typeof p.rx === 'number') side.push('↓ ' + NS.esc(M(p.rx)));
      if (typeof p.tx === 'number') side.push('↑ ' + NS.esc(M(p.tx)));
    }
    if (on === false) side.push(NS.icon('bolt') + NS.esc(NS.T('PoE off')));
    else if (on === true && !d.off && (delivering(p) || faulty(p))) side.push(NS.icon('bolt') + NS.esc(poeShort(p, false)));
    const l2 = [NS.F('Port %d', p.port)].concat(NS.ports.line(d));
    if (d.off) l2.push(NS.T('Port inactive'));
    const state = NS.ports.state(d);
    return '<li class="row' + (d.off ? ' off' : '') + (hasActions(p) ? ' click" data-on="port" data-port="' + p.port : '') + '">' + NS.ports.dot(state === 'inactive' ? '' : state) +
      '<div class="main"><span class="l1">' + NS.esc(portLabel(p)) + '</span><span class="l2">' + NS.esc(l2.join(' · ')) + '</span></div>' +
      '<div class="side">' + side.join('<span class="muted">·</span>') + '</div></li>';
  }

  NS.render = (d, size) => {
    const ports = Array.isArray(d.ports) ? d.ports : [];
    if (ports.length === 0) {
      return '<div class="empty">' + NS.esc(NS.T('No port data yet')) + '</div>';
    }
    const compact = size === 'compact', dense = ports.length > DENSE;
    const up = ports.filter(p => p.link).length;
    if (size === 'mini') {
      return '<div class="kpi"><div class="big">' + up + '/' + ports.length + '</div><div class="sub">' + NS.esc(NS.T('Ports')) + '</div></div>';
    }
    let head = '<div class="head">' + NS.badge(d.status) +
      '<span class="badge" title="' + NS.esc(NS.T('Ports up')) + '">' + up + '/' + ports.length + (compact ? '' : ' ' + NS.esc(NS.T('Ports up'))) + '</span>';
    if (typeof d.poeUsed === 'number') {
      head += '<span class="badge" title="' + NS.esc(NS.T('PoE')) + '">' + NS.icon('bolt') + NS.esc(NS.num(d.poeUsed, 0) + ' W') +
        ((typeof d.poeTotal === 'number' && !compact) ? ' / ' + NS.esc(NS.num(d.poeTotal, 0) + ' W') : '') + '</span>';
    }
    if (d.cpu && !compact) head += '<span class="badge">' + NS.esc(NS.T('CPU')) + ' ' + NS.esc(NS.vtext(d.cpu)) + '</span>';
    // Lüfter nur, wenn einer nicht in Ordnung ist
    (d.fans || []).forEach(f => {
      head += NS.badge(Object.assign({}, f, { text: f.name + ': ' + NS.vtext(f) }));
    });
    head += '</div>';
    // Abweichung vom Zwei-Spalten-Aufbau: Das Frontpanel braucht die volle Breite der Kachel,
    // Kennzahlen stehen deshalb als Kennzeichen in der Kopfzeile.
    const withPoe = ports.some(p => poeState(p) !== null);
    const listed = ports.filter(p => p.link || desc(p).off);
    // Zwei Reihen bei geringer Höhe (tile.css, gleiche Grenze): Dort ist nur Platz für die Kurzform
    const short = compact || (dense && window.innerHeight <= 760);
    let html = head + '<div class="panel' + (dense ? ' dense' : '') + '">' + ports.map(p => portTile(p, short, withPoe)).join('') + '</div>';
    if (!compact) {
      html += '<div class="group grow"><div class="ghead"><span>' + NS.esc(NS.T('Ports')) + '</span></div><ul class="list">' +
        (listed.length ? listed.map(portRow).join('') : '<li class="empty">' + NS.esc(NS.T('No link')) + '</li>') + '</ul></div>';
    }
    return html;
  };
})();
