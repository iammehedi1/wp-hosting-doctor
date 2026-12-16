// Renders the doctor reports embedded by site/build.php, and opens a local JSON report in the browser only.
(function () {
  'use strict';
  var data = JSON.parse(document.getElementById('hd-data').textContent);
  var SEV = ['critical', 'high', 'medium', 'low', 'unknown', 'none'];
  var STAT = ['fail', 'warn', 'unavailable', 'ok', 'skip'];
  var STATUS_LABEL = { fail: 'Fail', warn: 'Warn', unavailable: 'N/A', ok: 'OK', skip: 'Skip' };
  var state = { leg: data.legs[0].id, view: 'findings', hideOk: false, group: '', own: null };
  var tabs = document.getElementById('sheet-tabs');
  var panel = document.getElementById('panel');

  function el(tag, attrs, kids) {
    var n = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      if (k === 'text') n.textContent = attrs[k];
      else if (k === 'class') n.className = attrs[k];
      else if (k.slice(0, 2) === 'on') n.addEventListener(k.slice(2), attrs[k]);
      else n.setAttribute(k, attrs[k]);
    });
    (kids || []).forEach(function (c) { if (c != null) n.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
    return n;
  }
  // Backticked spans in summaries and next checks become <code>.
  function prose(s) {
    var p = el('p');
    String(s || '').split('`').forEach(function (part, i) { p.appendChild(i % 2 ? el('code', { text: part }) : document.createTextNode(part)); });
    return p;
  }
  function human(n) {
    var u = ['B', 'KiB', 'MiB', 'GiB', 'TiB'], i = 0;
    while (n >= 1024 && i < u.length - 1) { n /= 1024; i++; }
    return (i ? n.toFixed(1) : n) + ' ' + u[i];
  }
  function label(k) { return String(k).replace(/_/g, ' '); }
  function value(v, key) {
    if (v === null || v === undefined) return el('span', { class: 'na', text: 'n/a' });
    if (typeof v === 'boolean') return el('span', { class: 'mono', text: v ? 'yes' : 'no' });
    if (typeof v === 'number') {
      var s = v.toLocaleString('en-US');
      if (/bytes$/.test(key || '') && v >= 1024) s += ' (' + human(v) + ')';
      return el('span', { class: 'mono num', text: s });
    }
    if (Array.isArray(v)) {
      if (!v.length) return el('span', { class: 'na', text: 'none' });
      if (typeof v[0] === 'object' && v[0] !== null) {
        var cols = Object.keys(v[0]);
        return el('div', { class: 'scroll', tabindex: '0', role: 'region', 'aria-label': label(key) }, [el('table', { class: 'sub' }, [
          el('thead', {}, [el('tr', {}, cols.map(function (c) { return el('th', { scope: 'col', text: label(c) }); }))]),
          el('tbody', {}, v.map(function (r) { return el('tr', {}, cols.map(function (c) { return el('td', {}, [value(r[c], c)]); })); }))
        ])]);
      }
      return el('ul', { class: 'notes' }, v.map(function (x) { return el('li', {}, [typeof x === 'string' ? prose(x) : value(x)]); }));
    }
    if (typeof v === 'object') return measured(v);
    return el('span', { class: 'mono', text: String(v) });
  }
  function measured(obj) {
    return el('dl', { class: 'kv' }, Object.keys(obj).map(function (k) {
      return el('div', { class: 'kv-row' }, [el('dt', { text: label(k) }), el('dd', {}, [value(obj[k], k)])]);
    }));
  }
  function severity(f) {
    if (f.severity) return f.severity;
    return { fail: 'high', warn: 'low', unavailable: 'unknown' }[f.status] || 'none';
  }
  function ranked(findings) {
    return findings.map(function (f, i) { return [f, i]; }).sort(function (a, b) {
      return (SEV.indexOf(severity(a[0])) - SEV.indexOf(severity(b[0]))) ||
        (STAT.indexOf(a[0].status) - STAT.indexOf(b[0].status)) || (a[1] - b[1]);
    }).map(function (x) { return x[0]; });
  }
  function pill(status) { return el('span', { class: 'pill s-' + status, text: STATUS_LABEL[status] || status }); }

  function current() {
    if (state.leg === 'own') return state.own && { id: 'own', label: state.own.name, report: state.own.report, own: true };
    return data.legs.filter(function (l) { return l.id === state.leg; })[0];
  }

  function titleBlock(leg) {
    var set = function (id, node) { var d = document.getElementById(id); d.textContent = ''; d.appendChild(typeof node === 'string' ? document.createTextNode(node) : node); };
    if (!leg) { set('tb-sheet', 'Your report (not opened yet)'); return; }
    var r = leg.report;
    set('tb-sheet', leg.label);
    set('tb-overall', el('span', {}, [pill(r.overall_status || 'unknown'), ' exit ' + (r.exit_code != null ? r.exit_code : '?')]));
    set('tb-generated', (r.generated_at || 'unknown').replace('T', ' ').replace('Z', ' UTC'));
    set('tb-tool', (r.tool_version || '?') + ' · schema ' + (r.schema_version || '?'));
    set('tb-data', leg.own ? 'Your file, read in this tab only' : 'Synthetic CI fixture');
    set('tb-run', !leg.own && data.run_url ? el('a', { href: data.run_url, text: 'View CI run' }) : 'n/a');
    set('tb-proof', leg.own ? 'Not checked for your file' : 'Checksums of ' + leg.tables + ' tables identical before and after; ' + leg.passed + ' assertions passed');
  }

  function renderTabs() {
    tabs.textContent = '';
    var items = data.legs.map(function (l) { return { id: l.id, text: l.label }; }).concat([{ id: 'own', text: 'Open your report' }]);
    items.forEach(function (it) {
      var on = it.id === state.leg;
      tabs.appendChild(el('button', {
        role: 'tab', type: 'button', id: 'tab-' + it.id, 'aria-selected': String(on), 'aria-controls': 'panel',
        tabindex: on ? '0' : '-1', class: 'tab' + (it.id === 'own' ? ' tab-own' : ''), text: it.text,
        onclick: function () { select(it.id, false); }
      }));
    });
    panel.setAttribute('aria-labelledby', 'tab-' + state.leg);
  }
  tabs.addEventListener('keydown', function (e) {
    var list = Array.prototype.slice.call(tabs.querySelectorAll('[role=tab]'));
    var i = list.indexOf(document.activeElement);
    var to = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: list.length - 1 }[e.key];
    if (i < 0 || to === undefined) return;
    e.preventDefault();
    to = (to + list.length) % list.length;
    select(list[to].id.slice(4), true);
  });

  function select(id, focus) {
    state.leg = id; state.view = 'findings';
    if (history.replaceState) history.replaceState(null, '', '#' + id);
    render();
    if (focus) document.getElementById('tab-' + id).focus();
  }

  function viewSwitch(leg) {
    var views = leg.own ? [['findings', 'Findings'], ['json', 'JSON']] :
      [['findings', 'Findings'], ['txt', 'Terminal'], ['md', 'Markdown'], ['json', 'JSON']];
    return el('div', { class: 'views', role: 'group', 'aria-label': 'Report format' }, views.map(function (v) {
      return el('button', { type: 'button', class: 'seg', 'aria-pressed': String(state.view === v[0]), text: v[1],
        onclick: function () { state.view = v[0]; render(); } });
    }));
  }

  function summaryStrip(leg) {
    var r = leg.report, env = r.environment || {}, c = r.counts || {};
    var envBits = [['WordPress', env.wordpress], ['PHP CLI', env.php_cli], ['PHP web', env.php_web], ['Database', env.database], ['Action Scheduler', env.action_scheduler], ['WP-CLI', env.wp_cli]]
      .filter(function (x) { return x[1]; });
    return el('div', { class: 'strip' }, [
      el('dl', { class: 'env' }, envBits.map(function (x) { return el('div', {}, [el('dt', { text: x[0] }), el('dd', { class: 'mono', text: String(x[1]) })]); })),
      el('p', { class: 'counts' }, STAT.map(function (s) {
        return el('span', { class: 'count c-' + s }, [el('b', { class: 'num', text: String(c[s] || 0) }), ' ' + (STATUS_LABEL[s] || s).toLowerCase()]);
      }))
    ]);
  }

  function finding(f) {
    var sev = severity(f);
    var d = el('details', { class: 'finding s-' + f.status, id: 'f-' + f.id });
    d.appendChild(el('summary', {}, [
      el('span', { class: 'f-state' }, [pill(f.status), el('span', { class: 'sev sev-' + sev, text: sev })]),
      el('span', { class: 'f-name' }, [el('strong', { text: f.title || f.id }), el('span', { class: 'mono f-id', text: f.id + (f.group ? ' · ' + f.group : '') })]),
      el('span', { class: 'f-sum' }, [prose(f.summary)])
    ]));
    var tol = f.thresholds || {};
    d.appendChild(el('div', { class: 'f-body' }, [
      el('section', { class: 'callout' }, [el('h4', { class: 'dim', text: 'Measured' }), measured(f.evidence || {})]),
      el('section', { class: 'callout' }, [el('h4', { class: 'dim', text: 'Tolerance' }),
        Object.keys(tol).length ? el('dl', { class: 'tol' }, Object.keys(tol).map(function (k) {
          return el('div', { class: 'tol-row t-' + k }, [el('dt', { text: label(k) }), el('dd', {}, [prose(tol[k])])]);
        })) : el('p', { class: 'na', text: 'No thresholds: this check reports facts only.' }),
        el('h4', { class: 'dim', text: 'Next check' }), prose(f.next_check || 'Nothing to do.'),
        f.impact ? el('p', { class: 'impact', text: 'Impact if wrong: ' + f.impact }) : null])
    ]));
    return d;
  }

  function findingsView(leg) {
    var all = ranked(leg.report.findings || []);
    var groups = all.map(function (f) { return f.group; }).filter(function (g, i, a) { return g && a.indexOf(g) === i; });
    var shown = all.filter(function (f) {
      return (!state.hideOk || (f.status !== 'ok' && f.status !== 'skip')) && (!state.group || f.group === state.group);
    });
    var groupSel = el('select', { id: 'group', onchange: function (e) { state.group = e.target.value; render(); } },
      [el('option', { value: '', text: 'All groups' })].concat(groups.map(function (g) { return el('option', { value: g, text: label(g) }); })));
    groupSel.value = state.group;
    var hide = el('input', { type: 'checkbox', id: 'hide-ok', onchange: function (e) { state.hideOk = e.target.checked; render(); } });
    hide.checked = state.hideOk;
    var list = el('div', { class: 'findings' }, [el('div', { class: 'f-head', 'aria-hidden': 'true' }, [
      el('span', { text: 'Status · severity' }), el('span', { text: 'Check' }), el('span', { text: 'Summary' })])]);
    shown.forEach(function (f) { list.appendChild(finding(f)); });
    if (!shown.length) {
      list.appendChild(el('div', { class: 'empty' }, [el('p', { text: 'No findings match these filters.' }),
        el('button', { type: 'button', class: 'btn', text: 'Show every check', onclick: function () { state.hideOk = false; state.group = ''; render(); } })]));
    }
    return el('div', {}, [
      el('div', { class: 'filters' }, [
        el('label', { class: 'check' }, [hide, ' Hide passing checks']),
        el('label', { class: 'sel', for: 'group' }, ['Group ']), groupSel,
        el('span', { class: 'shown', 'aria-live': 'polite', text: shown.length + ' of ' + all.length + ' checks, worst first' })
      ]),
      list
    ]);
  }

  function rawView(leg) {
    var file = { txt: 'doctor.txt', md: 'doctor.md', json: 'doctor.json' }[state.view];
    var pre = el('pre', { class: 'raw', tabindex: '0', 'aria-label': file }, [el('span', { class: 'skeleton', text: 'Loading ' + file + '…' })]);
    var copy = el('button', { type: 'button', class: 'btn', text: 'Copy', disabled: 'disabled', onclick: function () {
      navigator.clipboard.writeText(pre.textContent).then(function () { copy.textContent = 'Copied'; }, function () { copy.textContent = 'Copy failed'; });
    } });
    var bar = el('div', { class: 'rawbar' }, [el('span', { class: 'mono', text: file }), copy]);
    var done = function (text) { pre.textContent = text; copy.removeAttribute('disabled'); };
    if (leg.own) done(JSON.stringify(leg.report, null, 2));
    else {
      bar.appendChild(el('a', { href: 'captures/' + leg.id + '/' + file, download: leg.id + '-' + file, text: 'Download' }));
      fetch('captures/' + leg.id + '/' + file).then(function (r) {
        if (!r.ok) throw new Error('HTTP ' + r.status);
        return r.text();
      }).then(done, function (err) {
        pre.textContent = 'Could not load ' + file + ' (' + err.message + '). The same file is in the CI run artifacts.';
        pre.classList.add('error');
      });
    }
    return el('div', {}, [bar, pre]);
  }

  function ownForm() {
    var msg = el('p', { class: 'own-msg', role: 'status', 'aria-live': 'polite' });
    function load(text, name) {
      msg.className = 'own-msg'; msg.textContent = 'Reading ' + name + '…';
      var r;
      try { r = JSON.parse(text); } catch (e) { return fail('This is not valid JSON (' + e.message + '). Run the doctor with --format=json and open that file.'); }
      if (!r || r.tool !== 'wp-hosting-doctor' || !Array.isArray(r.findings)) return fail('This JSON is not a wp-hosting-doctor report: it has no "tool": "wp-hosting-doctor" and findings list.');
      state.own = { name: name, report: r }; state.view = 'findings'; render();
    }
    function fail(t) { msg.className = 'own-msg error'; msg.textContent = t; }
    function readFile(file) {
      if (!file) return;
      if (file.size > 5 * 1024 * 1024) return fail(file.name + ' is larger than 5 MiB; a doctor report is usually under 100 KiB.');
      file.text().then(function (t) { load(t, file.name); }, function () { fail('The browser could not read ' + file.name + '.'); });
    }
    var input = el('input', { type: 'file', id: 'own-file', accept: '.json,application/json', onchange: function (e) { readFile(e.target.files[0]); } });
    var area = el('textarea', { id: 'own-paste', rows: '5', spellcheck: 'false', placeholder: '{"schema_version": "2.0.0", "tool": "wp-hosting-doctor", …}' });
    var zone = el('div', { class: 'drop' }, [
      el('h2', { text: 'Open your own report' }),
      el('p', { text: 'Run the doctor with JSON output and open the file here. It is read by this browser tab only: nothing is uploaded, stored or sent anywhere.' }),
      el('pre', { class: 'cmd' }, [el('code', { text: 'wp hosting doctor --format=json > report.json' })]),
      el('div', { class: 'own-actions' }, [el('label', { class: 'btn btn-primary', for: 'own-file', text: 'Choose report.json' }), input]),
      el('label', { for: 'own-paste', text: 'Or paste the JSON' }), area,
      el('button', { type: 'button', class: 'btn', text: 'Show pasted report', onclick: function () { load(area.value, 'pasted report'); } }),
      msg
    ]);
    zone.addEventListener('dragover', function (e) { e.preventDefault(); zone.classList.add('over'); });
    zone.addEventListener('dragleave', function () { zone.classList.remove('over'); });
    zone.addEventListener('drop', function (e) { e.preventDefault(); zone.classList.remove('over'); readFile(e.dataTransfer.files[0]); });
    return zone;
  }

  function render() {
    renderTabs();
    var leg = current();
    titleBlock(leg);
    panel.textContent = '';
    if (!leg) { panel.appendChild(ownForm()); return; }
    if (leg.own) panel.appendChild(el('p', { class: 'own-bar' }, ['Showing ' + leg.label + ', read locally. ',
      el('button', { type: 'button', class: 'btn', text: 'Open another file', onclick: function () { state.own = null; render(); } })]));
    panel.appendChild(summaryStrip(leg));
    panel.appendChild(viewSwitch(leg));
    panel.appendChild(state.view === 'findings' ? findingsView(leg) : rawView(leg));
  }

  var hash = location.hash.slice(1);
  if (hash === 'own' || data.legs.some(function (l) { return l.id === hash; })) state.leg = hash;
  render();
})();
