(function () {
  'use strict';
  var root = document.getElementById('kpi-root');
  var view = document.body.getAttribute('data-view') || 'progress';
  var data = JSON.parse(document.getElementById('kpi-data').textContent);
  var COLORS = { rentduck: '#338ced', atlas: '#e76624', axiom: '#00a888', hbc: '#d28e05' };
  var SECTION_NAMES = { financial: 'Financial', marketing: 'Marketing', traffic: 'Site traffic' };
  var current = (location.hash || '').slice(1);

  // ---------- helpers ----------
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function compact(n) {
    var a = Math.abs(n);
    if (a >= 1e6) return (n / 1e6).toFixed(a >= 1e7 ? 1 : 2) + 'M';
    if (a >= 1e4) return (n / 1e3).toFixed(1) + 'K';
    return Math.round(n).toLocaleString('en-US');
  }
  function fmt(v, unit) {
    if (v == null) return '–';
    switch (unit) {
      case 'usd': if (v === 0) return '$0'; return (v < 0 ? '−$' : '$') + (Math.abs(v) < 100 ? Math.abs(v).toFixed(2) : compact(Math.abs(v)));
      case 'pct': return v.toFixed(1) + '%';
      case 'x': return v.toFixed(1) + '×';
      case 'min': return v.toFixed(1) + ' min';
      case 'days': return Math.round(v) + ' days';
      default: return compact(v);
    }
  }
  function delta(m) {
    if (m.prev == null || m.prev === 0) return { text: 'new', cls: 'flat', arrow: '' };
    var diff = m.value - m.prev;
    var good = m.better === 'down' ? diff < 0 : diff > 0;
    var text = m.unit === 'pct' ? (diff >= 0 ? '+' : '−') + Math.abs(diff).toFixed(1) + ' pts'
      : (diff >= 0 ? '+' : '−') + Math.abs(diff / m.prev * 100).toFixed(1) + '%';
    var flat = Math.abs(diff / m.prev) < 0.005;
    return { text: text, cls: flat ? 'flat' : (good ? 'good' : 'bad'), arrow: flat ? '→' : (diff > 0 ? '▲' : '▼') };
  }
  function pill(m) {
    var d = delta(m);
    var word = d.cls === 'good' ? 'better' : d.cls === 'bad' ? 'worse' : 'flat';
    return '<span class="pill pill--' + d.cls + '" title="' + word + ' than the 30 days before">' + d.arrow + ' ' + esc(d.text) + '</span>';
  }
  function ago(iso) {
    var mins = Math.max(0, Math.round((Date.now() - new Date(iso).getTime()) / 60000));
    if (mins < 1) return 'just now';
    if (mins < 60) return mins + ' min ago';
    var h = Math.round(mins / 60);
    if (h < 48) return h + ' hr ago';
    return Math.round(h / 24) + ' days ago';
  }
  function clock(iso) { return new Date(iso).toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' }); }
  function day(iso) { return new Date(iso).toLocaleDateString('en-US', { month: 'short', day: 'numeric' }); }
  function seriesDates(n) {
    var out = [], end = new Date(data.generated_at);
    for (var i = n - 1; i >= 0; i--) out.push(new Date(end.getTime() - i * 86400000));
    return out;
  }

  // ---------- marks ----------
  function spark(series, color, w, h) {
    w = w || 120; h = h || 32;
    var min = Math.min.apply(null, series), max = Math.max.apply(null, series), pad = 3;
    var span = max - min || 1;
    var pts = series.map(function (v, i) {
      return (pad + i * (w - 2 * pad) / (series.length - 1)).toFixed(1) + ',' + (h - pad - (v - min) / span * (h - 2 * pad)).toFixed(1);
    });
    var last = pts[pts.length - 1].split(',');
    return '<svg class="spark" viewBox="0 0 ' + w + ' ' + h + '" width="' + w + '" height="' + h + '" aria-hidden="true">'
      + '<polyline fill="none" stroke="' + color + '" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" points="' + pts.join(' ') + '"/>'
      + '<circle cx="' + last[0] + '" cy="' + last[1] + '" r="3" fill="' + color + '"/></svg>';
  }

  // Area chart with a hover crosshair + tooltip.
  function areaChart(m, color) {
    var id = 'c' + Math.random().toString(36).slice(2, 8);
    return '<div class="chart" data-chart="' + id + '" data-color="' + color + '"></div>'
      + '<script type="application/json" data-for="' + id + '">' + esc(JSON.stringify(m)) + '<\/script>';
  }
  function drawCharts() {
    root.querySelectorAll('[data-chart]').forEach(function (el) {
      var src = root.querySelector('[data-for="' + el.getAttribute('data-chart') + '"]');
      var m = JSON.parse(src.textContent.replace(/&quot;/g, '"').replace(/&#39;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&'));
      var color = el.getAttribute('data-color');
      var W = el.clientWidth || 520, H = 180, L = 52, R = 10, T = 10, B = 24;
      var s = m.series, n = s.length;
      var hi = Math.max.apply(null, s), lo = (m.agg === 'last' || m.unit === 'pct') ? Math.min.apply(null, s) : 0;
      // Round axis ends to tidy steps (1, 2, 2.5 or 5 x 10^n), 3 bands.
      var raw = (hi - lo) / 3 || 1, mag = Math.pow(10, Math.floor(Math.log10(raw))), step, min, max;
      var ladder = [1, 2, 2.5, 3, 4, 5, 10, 20, 25, 50].map(function (k) { return k * mag; });
      if (m.unit === 'int' || m.unit === 'days') ladder = ladder.map(function (v) { return Math.max(1, Math.ceil(v)); });
      ladder.some(function (st) {
        step = st; min = Math.floor(lo / st) * st; max = min + st * 3;
        return max >= hi;
      });
      var x = function (i) { return L + i * (W - L - R) / (n - 1); };
      var y = function (v) { return T + (1 - (v - min) / (max - min || 1)) * (H - T - B); };
      var dates = seriesDates(n);
      var line = s.map(function (v, i) { return (i ? 'L' : 'M') + x(i).toFixed(1) + ' ' + y(v).toFixed(1); }).join(' ');
      var area = line + ' L' + x(n - 1).toFixed(1) + ' ' + (H - B) + ' L' + L + ' ' + (H - B) + ' Z';
      var grid = '';
      for (var g = 0; g <= 3; g++) {
        var gv = min + (max - min) * g / 3, gy = y(gv);
        grid += '<line x1="' + L + '" x2="' + (W - R) + '" y1="' + gy + '" y2="' + gy + '" class="grid"/>'
          + '<text x="' + (L - 8) + '" y="' + (gy + 4) + '" class="axis" text-anchor="end">' + esc(fmt(gv, m.unit)) + '</text>';
      }
      [0, Math.floor(n / 2), n - 1].forEach(function (i) {
        grid += '<text x="' + x(i) + '" y="' + (H - 6) + '" class="axis" text-anchor="' + (i === 0 ? 'start' : i === n - 1 ? 'end' : 'middle') + '">' + esc(day(dates[i].toISOString())) + '</text>';
      });
      var gid = 'g' + el.getAttribute('data-chart');
      el.innerHTML = '<svg viewBox="0 0 ' + W + ' ' + H + '" width="100%" height="' + H + '" role="img" aria-label="' + esc(m.label) + ', last 30 days">'
        + '<defs><linearGradient id="' + gid + '" x1="0" x2="0" y1="0" y2="1"><stop offset="0" stop-color="' + color + '" stop-opacity=".28"/><stop offset="1" stop-color="' + color + '" stop-opacity="0"/></linearGradient></defs>'
        + grid + '<path d="' + area + '" fill="url(#' + gid + ')"/>'
        + '<path d="' + line + '" fill="none" stroke="' + color + '" stroke-width="2" stroke-linejoin="round"/>'
        + '<line class="xh" y1="' + T + '" y2="' + (H - B) + '" visibility="hidden"/>'
        + '<circle class="dot" r="4.5" fill="' + color + '" stroke="#111723" stroke-width="2" visibility="hidden"/>'
        + '<rect class="hit" x="' + L + '" y="0" width="' + (W - L - R) + '" height="' + H + '" fill="transparent"/></svg>'
        + '<div class="tip" hidden></div>';
      var svg = el.querySelector('svg'), tip = el.querySelector('.tip'), xh = svg.querySelector('.xh'), dot = svg.querySelector('.dot');
      function show(ev) {
        var r = svg.getBoundingClientRect();
        var px = (ev.clientX - r.left) * W / r.width;
        var i = Math.max(0, Math.min(n - 1, Math.round((px - L) / (W - L - R) * (n - 1))));
        xh.setAttribute('x1', x(i)); xh.setAttribute('x2', x(i)); xh.setAttribute('visibility', 'visible');
        dot.setAttribute('cx', x(i)); dot.setAttribute('cy', y(s[i])); dot.setAttribute('visibility', 'visible');
        tip.hidden = false;
        tip.innerHTML = '<span>' + esc(day(dates[i].toISOString())) + '</span><strong>' + esc(fmt(s[i], m.unit)) + '</strong>';
        var left = x(i) / W * r.width;
        tip.style.left = Math.min(r.width - 90, Math.max(0, left - 45)) + 'px';
      }
      svg.addEventListener('mousemove', show);
      svg.addEventListener('mouseleave', function () { tip.hidden = true; xh.setAttribute('visibility', 'hidden'); dot.setAttribute('visibility', 'hidden'); });
    });
  }

  function hbars(obj, color) {
    var keys = Object.keys(obj), max = Math.max.apply(null, keys.map(function (k) { return obj[k]; }));
    return '<div class="hbars">' + keys.map(function (k) {
      return '<div class="hbar" title="' + esc(k) + ': ' + obj[k] + '% of sessions"><span class="hbar__l">' + esc(k) + '</span>'
        + '<span class="hbar__t"><i data-s="width:' + (obj[k] / max * 100).toFixed(1) + '%;background:' + color + '"></i></span>'
        + '<span class="hbar__v">' + obj[k] + '%</span></div>';
    }).join('') + '</div>';
  }

  function target(m) {
    if (m.target == null) return '';
    var p = Math.min(100, m.value / m.target * 100);
    var hit = m.value >= m.target;
    return '<div class="target" title="Target ' + esc(fmt(m.target, m.unit)) + '"><span class="target__bar"><i class="' + (hit ? 'hit' : '') + '" data-s="width:' + p.toFixed(1) + '%"></i></span>'
      + '<span class="small muted">' + (hit ? '✓ Target met' : Math.floor(p) + '% of ' + esc(fmt(m.target, m.unit)) + ' target') + '</span></div>';
  }

  // ---------- shared pieces ----------
  function header() {
    var src = data.businesses.reduce(function (a, b) { return a + b.sources.length; }, 0);
    var ids = data.sample_ids || [], partial = data.sample && ids.length && ids.length < data.businesses.length;
    var names = data.businesses.filter(function (b) { return b.sample; }).map(function (b) { return b.name; });
    return (data.sample ? '<p class="flash flash--warn sample">' + (partial
        ? esc(names.length > 1 ? names.slice(0, -1).join(', ') + ' and ' + names[names.length - 1] : names[0]) + (names.length > 1 ? ' are' : ' is') + ' still showing made-up sample numbers until ' + (names.length > 1 ? 'they sync' : 'it syncs') + '. <a href="kpi-sync.php">Connections</a>'
        : 'Sample data. These numbers are made up to show the layout until each business syncs. <a href="kpi-sync.php">Connections</a>') + '</p>' : '')
      + '<div class="khead"><div><h1>All businesses</h1>'
      + '<p class="muted">Last 30 days compared with the 30 days before. Updated <strong data-ago="' + esc(data.generated_at) + '">' + ago(data.generated_at) + '</strong>'
      + (data.next_refresh ? ' · next refresh ' + clock(data.next_refresh) : '') + ' · ' + src + ' data sources · <a href="kpi-sync.php">Connections</a></p></div>'
      + '<button class="btn btn--sm btn--ghost" id="kpi-reload">Refresh now</button></div>';
  }
  function alerts() {
    if (!data.alerts || !data.alerts.length) return '';
    var icon = { warn: '⚠', info: 'ℹ', good: '✓' };
    return '<div class="alerts">' + data.alerts.map(function (a) {
      return '<div class="alert alert--' + esc(a.level) + '"><span class="alert__i" aria-hidden="true">' + (icon[a.level] || '•') + '</span>'
        + '<span class="dotc" data-s="background:' + (COLORS[a.biz] || '#888') + '"></span>' + esc(a.text) + '</div>';
    }).join('') + '</div>';
  }
  function bizName(b) {
    var tag = b.sample && data.sample_ids && data.sample_ids.length < data.businesses.length ? ' <span class="tag tag--sample">sample</span>' : '';
    return '<span class="bname"><span class="dotc" data-s="background:' + COLORS[b.id] + '"></span>' + esc(b.name) + tag + '</span>';
  }
  function sourcesLine(b) {
    return '<p class="sources small muted">' + b.sources.map(function (s) {
      return '<span class="src src--' + esc(s.status) + '" title="Last pulled ' + esc(ago(s.at)) + '">' + esc(s.name) + '</span>';
    }).join('') + '</p>';
  }
  function feed(compactList) {
    var icon = { distribution: '$', document: '▤', capital_call: '↗', report: '▦', message: '✉', valuation: '±' };
    return '<section class="card feed"><div class="feed__h"><h2>HBC Investor: Mark Bitton &amp; MBREC</h2>'
      + '<span class="small muted">Anything in the investor portal tied to Mark Bitton or MBREC</span></div>'
      + '<ul>' + data.feed.slice(0, compactList ? 5 : 20).map(function (f) {
        return '<li><span class="feed__i" aria-hidden="true">' + (icon[f.type] || '•') + '</span><div class="feed__b">'
          + '<strong>' + esc(f.title) + '</strong><span class="small muted">' + esc(f.detail) + '</span></div>'
          + '<div class="feed__r">' + (f.amount != null ? '<strong>' + esc(fmt(f.amount, 'usd')) + '</strong>' : '')
          + '<span class="tag">' + esc(f.who) + '</span><span class="small muted">' + esc(day(f.at)) + '</span></div></li>';
      }).join('') + '</ul></section>';
  }
  function keyMetrics(b) {
    var out = [];
    Object.keys(b.sections).forEach(function (s) { b.sections[s].forEach(function (m) { if (m.key) out.push(m); }); });
    return out;
  }

  // ---------- view: overview ----------
  function overview() {
    var hero = '<section class="hero">' + data.businesses.map(function (b) {
      var m = keyMetrics(b)[0];
      return '<a class="herotile" href="?view=business#' + b.id + '" data-s="--c:' + COLORS[b.id] + '">'
        + '<span class="herotile__n">' + bizName(b) + '</span><span class="small muted">' + esc(m.label) + '</span>'
        + '<strong>' + esc(fmt(m.value, m.unit)) + '</strong>' + pill(m) + spark(m.series, COLORS[b.id], 200, 38) + '</a>';
    }).join('') + '</section>';
    var cards = '<section class="bizgrid">' + data.businesses.map(function (b) {
      return '<article class="card biz" data-s="--c:' + COLORS[b.id] + '"><div class="biz__h"><h2>' + bizName(b) + '</h2>'
        + (b.url ? '<a class="small" href="' + esc(b.url) + '" target="_blank" rel="noopener">' + esc(b.url.replace(/^https?:\/\//, '')) + ' ↗</a>' : '<span class="small muted">' + esc(b.blurb) + '</span>') + '</div>'
        + Object.keys(b.sections).map(function (s) {
          return '<div class="sec"><h3 class="sec__h">' + SECTION_NAMES[s] + '</h3>' + b.sections[s].map(function (m) {
            return '<div class="row"><span class="row__l">' + esc(m.label) + '</span><span class="row__v">' + esc(fmt(m.value, m.unit)) + '</span>'
              + pill(m) + spark(m.series, COLORS[b.id], 84, 24) + '</div>';
          }).join('') + '</div>';
        }).join('') + sourcesLine(b) + '</article>';
    }).join('') + '</section>';
    return header() + alerts() + hero + '<div class="split">' + cards + '<aside>' + feed(false) + '</aside></div>';
  }

  // ---------- view: one business at a time ----------
  function business() {
    var b = data.businesses.filter(function (x) { return x.id === current; })[0] || data.businesses[0];
    var tabs = '<nav class="btabs">' + data.businesses.map(function (x) {
      return '<a href="#' + x.id + '" class="' + (x.id === b.id ? 'on' : '') + '" data-s="--c:' + COLORS[x.id] + '">' + bizName(x) + '</a>';
    }).join('') + '</nav>';
    var c = COLORS[b.id];
    var body = '<div class="bhead"><div><h2>' + esc(b.name) + '</h2><p class="muted">' + esc(b.blurb)
      + (b.url ? ' · <a href="' + esc(b.url) + '" target="_blank" rel="noopener">' + esc(b.url.replace(/^https?:\/\//, '')) + ' ↗</a>' : '') + '</p></div>' + sourcesLine(b) + '</div>';
    body += Object.keys(b.sections).map(function (s) {
      var ms = b.sections[s], lead = ms.filter(function (m) { return m.key; })[0] || ms[0];
      var tiles = ms.map(function (m) {
        return '<div class="tile' + (m === lead ? ' tile--on' : '') + '"><span>' + esc(m.label) + '</span><strong>' + esc(fmt(m.value, m.unit)) + '</strong>' + pill(m) + target(m) + '</div>';
      }).join('');
      return '<section class="card bsec"><h3 class="sec__h">' + SECTION_NAMES[s] + '</h3>'
        + '<div class="bsec__in"><div class="bsec__chart"><p class="charttitle">' + esc(lead.label.replace(/ \(30 days\)/, '')) + ' per day, last 30 days</p>' + areaChart(lead, c) + '</div>'
        + '<div class="tiles">' + tiles + '</div></div>'
        + (s === 'traffic' && b.channels ? '<div class="channels"><p class="charttitle">Where visitors come from (share of sessions)</p>' + hbars(b.channels, c) + '</div>' : '')
        + '</section>';
    }).join('');
    if (b.sites) {
      body += '<section class="card"><h3 class="sec__h">By site</h3><div class="tablewrap"><table class="sites"><thead><tr><th>Site</th><th class="r">Units</th><th>Occupancy</th><th class="r">Rent (30 days)</th><th class="r">Late rent</th><th class="r">Open work orders</th></tr></thead><tbody>'
        + b.sites.map(function (x) {
          var low = x.occ < 95;
          return '<tr><td><strong>' + esc(x.name) + '</strong></td><td class="r">' + x.units + '</td>'
            + '<td><span class="occ"><span class="occ__bar"><i data-s="width:' + x.occ + '%;background:' + c + '"></i><b data-s="left:95%"></b></span>'
            + '<span class="' + (low ? 'warn' : '') + '">' + (low ? '⚠ ' : '') + x.occ.toFixed(1) + '%</span></span></td>'
            + '<td class="r">' + fmt(x.rent, 'usd') + '</td><td class="r">' + (x.late ? fmt(x.late, 'usd') : '–') + '</td><td class="r">' + x.open_wo + '</td></tr>';
        }).join('') + '</tbody></table></div><p class="small muted">Tick on the occupancy bar marks the 95% target.</p></section>';
    }
    if (b.id === 'hbc') body += feed(false);
    return header() + tabs + body;
  }

  // ---------- view: scorecard ----------
  function scorecard() {
    var rows = '';
    data.businesses.forEach(function (b) {
      rows += '<tr class="grp"><th colspan="7">' + bizName(b) + ' <span class="small muted">' + esc(b.blurb) + '</span></th></tr>';
      Object.keys(b.sections).forEach(function (s) {
        b.sections[s].forEach(function (m, i) {
          rows += '<tr>' + (i === 0 ? '<td class="sc__s" rowspan="' + b.sections[s].length + '">' + SECTION_NAMES[s] + '</td>' : '')
            + '<td>' + esc(m.label) + (m.key ? ' <span class="star" title="Key metric">★</span>' : '') + '</td>'
            + '<td class="r"><strong>' + esc(fmt(m.value, m.unit)) + '</strong></td>'
            + '<td class="r muted hide-sm">' + esc(fmt(m.prev, m.unit)) + '</td>'
            + '<td class="r">' + pill(m) + '</td>'
            + '<td class="hide-sm">' + (m.target != null ? target(m) : '<span class="muted small">–</span>') + '</td>'
            + '<td class="hide-sm">' + spark(m.series, COLORS[b.id], 110, 26) + '</td></tr>';
        });
      });
    });
    var counts = { good: 0, bad: 0, flat: 0 };
    data.businesses.forEach(function (b) { Object.keys(b.sections).forEach(function (s) { b.sections[s].forEach(function (m) { counts[delta(m).cls]++; }); }); });
    var sum = '<section class="stats"><div><span>Metrics improving</span><strong class="good">▲ ' + counts.good + '</strong></div>'
      + '<div><span>Metrics slipping</span><strong class="bad">▼ ' + counts.bad + '</strong></div>'
      + '<div><span>Holding steady</span><strong>→ ' + counts.flat + '</strong></div>'
      + '<div><span>MBREC items this month</span><strong>' + data.feed.length + '</strong></div></section>';
    return header() + alerts() + sum
      + '<section class="card sc"><div class="tablewrap"><table class="scorecard"><thead><tr><th>Area</th><th>Metric</th><th class="r">Last 30 days</th><th class="r hide-sm">30 days before</th><th class="r">Change</th><th class="hide-sm">Target</th><th class="hide-sm">Trend</th></tr></thead><tbody>'
      + rows + '</tbody></table></div></section><div class="feedwide">' + feed(false) + '</div>';
  }

  // ---------- view: progress report ----------
  // Change as "progress": positive = moved the right way, whichever way that is.
  function gain(m) {
    if (!m.prev) return 0;
    var pct = m.unit === 'pct' ? (m.value - m.prev) : (m.value - m.prev) / m.prev * 100;
    return m.better === 'down' ? -pct : pct;
  }
  function phrase(m) {
    var diff = m.value - m.prev, up = diff > 0;
    var amt = m.unit === 'pct' ? Math.abs(diff).toFixed(1) + ' pts' : Math.abs(diff / m.prev * 100).toFixed(0) + '%';
    return m.label.replace(/ \(30 days\)/, '') + ' ' + (up ? 'up' : 'down') + ' ' + amt;
  }
  function allMetrics(b) {
    var out = [];
    Object.keys(b.sections).forEach(function (s) { b.sections[s].forEach(function (m) { out.push(m); }); });
    return out;
  }
  function divergingChart(ms) {
    var cap = 40;
    var max = Math.min(cap, Math.max(10, Math.max.apply(null, ms.map(function (m) { return Math.abs(gain(m)); }))));
    return '<div class="dv"><div class="dv__axis small muted"><span>◀ Lost ground</span><span>Made progress ▶</span></div>'
      + ms.map(function (m) {
        var g = gain(m), w = Math.min(Math.abs(g), max) / max * 50, flat = Math.abs(g) < 0.5;
        var cls = flat ? 'flat' : g > 0 ? 'good' : 'bad';
        var d = delta(m);
        return '<div class="dv__row" title="' + esc(m.label) + ': ' + esc(fmt(m.prev, m.unit)) + ' → ' + esc(fmt(m.value, m.unit)) + '">'
          + '<span class="dv__l">' + esc(m.label.replace(/ \(30 days\)/, '')) + '</span>'
          + '<span class="dv__t"><i class="dv__b dv__b--' + cls + '" data-s="' + (g >= 0 ? 'left:50%' : 'right:50%') + ';width:' + Math.max(flat ? 0 : 1, w).toFixed(1) + '%"></i></span>'
          + '<span class="dv__v dv__v--' + cls + '">' + d.arrow + ' ' + esc(d.text) + '</span></div>';
      }).join('') + '</div>';
  }
  function progress() {
    var tot = { good: 0, bad: 0, flat: 0 };
    var cards = data.businesses.map(function (b) {
      var ms = allMetrics(b), c = { good: 0, bad: 0, flat: 0 };
      ms.forEach(function (m) { c[delta(m).cls]++; tot[delta(m).cls]++; });
      var sorted = ms.slice().sort(function (a, z) { return gain(z) - gain(a); });
      var wins = sorted.filter(function (m) { return delta(m).cls === 'good'; }).slice(0, 2);
      var loss = sorted.filter(function (m) { return delta(m).cls === 'bad'; }).reverse().slice(0, 1);
      var verdict = c.good >= c.bad * 2 ? ['Moving forward', 'good'] : c.bad > c.good ? ['Losing ground', 'bad'] : ['Mixed', 'flat'];
      var line = (wins.length ? 'Best: ' + wins.map(phrase).join(', ') + '.' : '')
        + (loss.length ? ' Watch: ' + phrase(loss[0]) + '.' : ' Nothing slipping.');
      var lead = keyMetrics(b)[0];
      return '<article class="card prog" data-s="--c:' + COLORS[b.id] + '">'
        + '<div class="prog__h"><h2>' + bizName(b) + '</h2><span class="verdict verdict--' + verdict[1] + '">'
        + (verdict[1] === 'good' ? '▲ ' : verdict[1] === 'bad' ? '▼ ' : '→ ') + verdict[0] + '</span></div>'
        + '<p class="prog__line">' + esc(line) + '</p>'
        + '<p class="small muted">' + c.good + ' of ' + ms.length + ' measures improved, ' + c.bad + ' slipped.</p>'
        + '<div class="prog__lead"><div><span class="small muted">' + esc(lead.label) + '</span><strong>' + esc(fmt(lead.value, lead.unit)) + '</strong>' + pill(lead) + '</div>'
        + target(lead) + '</div>'
        + divergingChart(sorted)
        + '<a class="small" href="?view=business#' + b.id + '">Details →</a></article>';
    }).join('');
    var head = '<section class="stats"><div><span>Made progress</span><strong class="good">▲ ' + tot.good + ' measures</strong></div>'
      + '<div><span>Lost ground</span><strong class="bad">▼ ' + tot.bad + ' measures</strong></div>'
      + '<div><span>About the same</span><strong>→ ' + tot.flat + '</strong></div>'
      + '<div><span>New MBREC items</span><strong>' + data.feed.length + '</strong></div></section>';
    return header() + head + '<div class="proggrid">' + cards + '</div><div class="feedwide">' + feed(false) + '</div>';
  }

  function render() {
    root.innerHTML = view === 'business' ? business() : view === 'scorecard' ? scorecard() : view === 'overview' ? overview() : progress();
    // The page's security policy blocks style="" in markup; styles set from script are allowed.
    root.querySelectorAll('[data-s]').forEach(function (el) { el.style.cssText = el.getAttribute('data-s'); });
    drawCharts();
    var btn = document.getElementById('kpi-reload');
    if (btn) btn.addEventListener('click', reload);
  }

  // ---------- live refresh ----------
  function reload() {
    fetch('kpi.php?format=json', { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { if (r.redirected || !r.ok) throw new Error('signed out'); return r.json(); })
      .then(function (d) { data = d; render(); })
      .catch(function () { location.reload(); });
  }
  setInterval(reload, 10 * 60 * 1000);
  setInterval(function () {
    document.querySelectorAll('[data-ago]').forEach(function (el) { el.textContent = ago(el.getAttribute('data-ago')); });
  }, 60 * 1000);
  window.addEventListener('hashchange', function () { current = location.hash.slice(1); if (view === 'business') render(); });
  var rt; window.addEventListener('resize', function () { clearTimeout(rt); rt = setTimeout(drawCharts, 150); });

  render();
})();
