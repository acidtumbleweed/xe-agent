// xe-agent's page: the overview, the agents in their effort lanes, each app (its limits and tasks), the activity and
// the settings. Everything comes from /api (see public/index.php).

const ABILITY = { vision: 'sees pictures', schema: 'set format', search: 'searches the web' };
const qs = (sel, root = document) => root.querySelector(sel);
const qsa = (sel, root = document) => [...root.querySelectorAll(sel)];
const h = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

async function post(url, body) {
  return answer(await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Xe-Agent': '1' }, body: JSON.stringify(body ?? {}) }));
}
async function get(url) {
  return answer(await fetch(url, { headers: { Accept: 'application/json' } }));
}
async function answer(res) {
  let data = null;
  try { data = await res.json(); } catch { /* not JSON */ }
  if (!res.ok || data?.error) throw new Error((typeof data?.error === 'string' ? data.error : data?.error?.message) || `${res.status} ${res.statusText}`);
  return data;
}

let toastTimer = 0;
function toast(text, bad = false) {
  const el = qs('[data-toast]');
  el.textContent = text;
  el.className = 'toast' + (bad ? ' bad' : '');
  el.hidden = false;
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { el.hidden = true; }, bad ? 7000 : 3000);
}

const usd = (micros) => {
  const v = micros / 1e6;
  return v === 0 ? '$0' : v < 0.01 ? '<$0.01' : '$' + v.toFixed(2);
};
const usdExact = (micros) => '$' + (micros / 1e6).toFixed(micros && micros < 10000 ? 4 : 2);
const plural = (n, one, many) => `${n} ${n === 1 ? one : many}`;
const tokens = (n) => (n >= 1e6 ? (n / 1e6).toFixed(1) + 'M' : n >= 1e3 ? (n / 1e3).toFixed(1) + 'k' : String(n));
function when(utc) {
  if (!utc) return '';
  const d = new Date(utc.replace(' ', 'T') + 'Z');
  const today = new Date().toDateString() === d.toDateString();
  return today ? d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : d.toLocaleDateString([], { month: 'short', day: 'numeric' }) + ' ' + d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
}
function untilReset(unix) {
  const s = Math.max(0, unix - Date.now() / 1000);
  const hours = Math.floor(s / 3600);
  return hours ? `${hours} h ${Math.floor((s % 3600) / 60)} min` : `${Math.ceil(s / 60)} min`;
}

/** A budget bar: spent, held by calls still out, the rest. */
function meter(spent, held, budget) {
  if (!budget) return '';
  const p = (v) => Math.min(100, (v / budget) * 100).toFixed(1);
  const full = spent + held >= budget * 0.98;
  return `<div class="meter${full ? ' full' : ''}" title="${h(usdExact(spent))} spent${held ? `, ${usdExact(held)} held by calls still out` : ''} of ${h(usd(budget))}">
    <span class="spent" style="width:${p(spent)}%"></span><span class="held" style="width:${p(held)}%"></span></div>`;
}

function chart(days, label = 'spent') {
  const max = Math.max(...days.map((d) => d.spent), 1);
  const bars = days.map((d) => `<span class="bar${d.spent ? '' : ' zero'}" style="height:${Math.max(2, (d.spent / max) * 100)}%" title="${h(d.day)}: ${h(usdExact(d.spent))}, ${h(plural(d.requests, 'request', 'requests'))}"></span>`).join('');
  return `<div class="chart" aria-label="${h(label)} per day">${bars}</div><div class="chart-axis"><span>${h(days[0]?.day ?? '')}</span><span>today</span></div>`;
}

const statusBadge = (s) => ({ pending: '<span class="badge warn">waiting</span>', allowed: '<span class="badge good">allowed</span>', blocked: '<span class="badge bad">blocked</span>' }[s] ?? '');
const reqStatus = (r) => ({ ok: r.stop === 'refusal' ? '<span class="badge warn">declined</span>' : r.stop === 'max_tokens' ? '<span class="badge warn">cut short</span>' : '<span class="badge good">done</span>',
  running: '<span class="badge accent">running</span>', error: '<span class="badge bad">failed</span>', refused: '<span class="badge">refused</span>' }[r.status] ?? h(r.status));

const state = { view: 'overview', app: null, overview: null, meta: null, profile: 1 };

// region the side

function drawSide() {
  const o = state.overview;
  qsa('.nav button').forEach((b) => b.classList.toggle('active', state.app === null && b.dataset.view === state.view));
  const list = qs('[data-apps]');
  if (!o.apps.length) {
    list.innerHTML = '<li class="muted small" style="padding: 4px 8px">No apps yet. They appear here when they first ask for something.</li>';
  } else {
    const item = (a) => `<li><button type="button" data-app="${a.id}" class="${state.app === a.id ? 'active' : ''}">
      <span class="row"><span class="name">${h(a.name)}</span>${a.status === 'allowed' ? '' : statusBadge(a.status)}</span>
      <span class="small muted">${a.requests ? `${usd(a.spent)} · ${plural(a.requests, 'request', 'requests')} today` : 'nothing today'}</span></button></li>`;
    const loose = o.apps.filter((a) => !a.group_id);
    list.innerHTML = o.groups.map((g) => {
      const mine = o.apps.filter((a) => a.group_id === g.id);
      return mine.length ? `<li class="side-group small muted">${h(g.name)}</li>${mine.map(item).join('')}` : '';
    }).join('') + (loose.length && o.groups.some((g) => o.apps.some((a) => a.group_id === g.id)) ? '<li class="side-group small muted">No group</li>' : '') + loose.map(item).join('');
  }
  qs('[data-reset]').textContent = `Budgets start again in ${untilReset(o.resets_at)} (midnight here).`;
}

async function refreshOverview() {
  state.overview = await get('/api/overview');
  state.meta = state.overview.meta;
  drawSide();
}

// endregion

// region views

const views = {
  async overview(main) {
    const o = state.overview;
    const t = o.totals;
    const waiting = o.apps.filter((a) => a.status === 'pending');
    main.innerHTML = `
      <div class="head"><div class="head-text"><h2>Today</h2>
        <p class="lead">Every AI request your apps make goes through here. Apps never see your keys or budgets: they ask, and xe-agent picks the agent or says no.</p></div></div>
      ${waiting.map((a) => `<div class="box waiting"><h3>An app is waiting</h3>
        <p><b>${h(a.name)}</b> <span class="muted mono">${h(a.slug)}</span> wants to use your agents.${a.description ? ' ' + h(a.description) : ''}</p>
        <div class="actions"><button class="primary" data-status="allowed" data-id="${a.id}">Allow</button><button data-status="blocked" data-id="${a.id}">Block</button>
        <button class="link" data-app="${a.id}">Its tasks and limits</button></div></div>`).join('')}
      ${o.approvals.map((p) => `<div class="box waiting"><h3>Waiting for your approval</h3>
        <p><b>${h(p.app_name)}</b>: ${h(p.task_label || p.task)}${p.summary ? ` · <span class="muted">${h(p.summary)}</span>` : ''}</p>
        <div class="actions"><button class="primary" data-approval="${p.id}">Approve or reject…</button></div></div>`).join('')}
      <div class="stats">
        <div class="stat"><b>${usd(t.spent)}</b><span>spent of ${usd(t.budget)} in budgets</span></div>
        <div class="stat"><b>${t.requests}</b><span>${t.requests === 1 ? 'request' : 'requests'} answered</span></div>
        <div class="stat"><b>${t.refused}</b><span>refused (limits or budgets)</span></div>
        <div class="stat"><b>${untilReset(o.resets_at)}</b><span>until budgets start again</span></div>
      </div>
      <div class="box"><h3>Agents by effort <button class="link" data-goto="agents">manage</button></h3>${lanes(o.agents, false)}</div>
      <div class="cols">
        <div class="box"><h3>The last 14 days</h3>${chart(o.days)}</div>
        <div class="box"><h3>Latest <button class="link" data-goto="activity">all activity</button></h3>${o.recent.length ? recentList(o.recent) : '<p class="muted">Nothing yet.</p>'}</div>
      </div>`;
  },

  async agents(main) {
    const o = state.overview;
    if (!o.profiles.some((p) => p.id === state.profile)) state.profile = 1;
    const profile = o.profiles.find((p) => p.id === state.profile);
    const mine = o.agents.filter((a) => a.profile_id === state.profile);
    main.innerHTML = `
      <div class="head"><div class="head-text"><h2>Agents</h2>
        <p class="lead">An agent is a model with an API key, an effort level and a daily budget. Each request asks for an effort level: it goes to the first agent in that lane with room in its budget, then the next one. When none has room, it steps a level down (unless the task must run at its level). Give tasks that don't need much thought cheaper lanes; keep the expensive ones for work that does.</p></div>
        <div class="actions"><button class="primary" data-new-agent>＋ Add an agent</button></div></div>
      <div class="box profiles"><h3>Profiles</h3>
        <p class="small muted">A profile is a set of agents, for example cheap Haiku agents for everyday apps and Opus for coding. Apps use the Default profile unless their group says another.</p>
        <div class="actions">${o.profiles.map((p) => `<button type="button" data-profile="${p.id}" class="${p.id === state.profile ? 'primary' : ''}">${h(p.name)} <span class="small">${p.agents}</span></button>`).join('')}
          <button type="button" data-new-profile>＋ Profile</button></div>
        ${profile.id !== 1 ? `<p class="small"><button type="button" class="link" data-rename-profile="${profile.id}">Rename</button> · <button type="button" class="link danger" data-delete-profile="${profile.id}">Delete</button>${profile.groups ? ` · used by ${plural(profile.groups, 'group', 'groups')}` : ''}</p>` : ''}</div>
      ${lanes(mine, true)}
      ${mine.length || state.profile !== 1 ? '' : '<div class="box" style="margin-top: 18px"><h3>Start here</h3><p>Add an agent with your Anthropic API key. A good start: <b>Opus 5.5 at medium effort</b> for most tasks, and a second one at <b>low</b> effort with a smaller budget for quick jobs.</p></div>'}`;
  },

  async groups(main) {
    const o = state.overview;
    const profileSelect = (sel) => `<select name="profile_id">${o.profiles.map((p) => `<option value="${p.id}" ${p.id === sel ? 'selected' : ''}>${h(p.name)}</option>`).join('')}</select>`;
    const form = (g) => `<form class="inline" data-group-form="${g?.id ?? ''}">
      <label class="field">Name <input name="name" maxlength="40" required value="${h(g?.name ?? '')}"></label>
      <label class="field">Profile ${profileSelect(g?.profile_id ?? 1)}</label>
      <label class="field">Daily spending, all its apps (US $, 0 = none) <input name="limit_usd" inputmode="decimal" value="${g ? g.limit_micros / 1e6 : 0}"></label>
      <label class="field">Requests (0 = none) <input name="limit_requests" inputmode="numeric" value="${g?.limit_requests ?? 0}"></label>
      <button type="submit" class="${g ? '' : 'primary'}">${g ? 'Save' : 'Add the group'}</button>
      ${g ? `<button type="button" class="danger" data-delete-group="${g.id}">Delete</button>` : ''}</form>`;
    main.innerHTML = `
      <div class="head"><div class="head-text"><h2>Groups</h2>
        <p class="lead">A group puts apps together: they use its profile's agents and share its daily limits, on top of each app's own. Pick an app's group on its page.</p></div></div>
      ${o.groups.map((g) => `<div class="box"><h3>${h(g.name)}${g.from_app ? ` <span class="small muted">suggested by <span class="mono">${h(g.from_app)}</span></span>` : ''}</h3>
        <p class="small muted">${plural(o.apps.filter((a) => a.group_id === g.id).length, 'app', 'apps')} · today ${usd(g.today.spent)}${g.limit_micros ? ' of ' + usd(g.limit_micros) : ''}, ${plural(g.today.requests, 'request', 'requests')}</p>
        ${form(g)}</div>`).join('')}
      <div class="box"><h3>New group</h3>${form(null)}</div>`;
    qsa('[data-group-form]', main).forEach((f) => f.addEventListener('submit', async (e) => {
      e.preventDefault();
      try {
        await post('/api/groups/save', { id: f.dataset.groupForm || null, name: f.name.value, profile_id: parseInt(f.profile_id.value, 10), limit_usd: f.limit_usd.value, limit_requests: parseInt(f.limit_requests.value || '0', 10) });
        toast('Saved.');
        show('groups');
      } catch (err) { toast(err.message, true); }
    }));
  },

  async activity(main) {
    main.innerHTML = '<div class="head"><div class="head-text"><h2>Activity</h2><p class="lead">Every request, newest first: who asked, which agent answered at what effort, and what it cost.</p></div></div><div class="box" data-activity><p class="muted">Reading…</p></div>';
    const box = qs('[data-activity]', main);
    const rows = [];
    const more = async () => {
      const before = rows.length ? `?before=${rows[rows.length - 1].id}` : '';
      const r = await get('/api/activity' + before);
      rows.push(...r.requests);
      box.innerHTML = rows.length ? activityTable(rows, true) + (r.requests.length === 60 ? '<p><button data-more>Older</button></p>' : '') : '<p class="muted">Nothing yet.</p>';
      qs('[data-more]', box)?.addEventListener('click', more);
    };
    await more();
  },

  async vault(main) {
    const d = await get('/api/vault');
    const pw = (name, label, extra = '') => `<label class="field">${label} <input type="password" name="${name}" autocomplete="off" ${extra}></label>`;
    const day = (t) => t.replace('T', ' ').replace(/:\d\dZ$/, ' UTC');
    const size = (n) => (n >= 1048576 ? (n / 1048576).toFixed(1) + ' MB' : n >= 1024 ? Math.ceil(n / 1024) + ' KB' : n + ' B');
    main.innerHTML = `<h2>Drive vault</h2>
      <p class="muted">One encrypted vault on a drive you plug in that every xe app can keep things in: settings to move to another computer, keys, anything. Each time an app saves or loads, xe-agent asks you for the vault's password in its own window; the app never sees it. An item can also have a password of its own. Names, dates and sizes can be read without a password; what's inside can't.</p>
      ${d.waiting.length ? `<div class="box"><h3>Waiting for you</h3><ul class="list">${d.waiting.map((r) => `<li><span class="grow"><b>${h(r.app_name)}</b> wants to ${r.kind === 'save' ? 'save' : 'load'} <span class="mono small">${h(r.name)}</span></span>
        <button type="button" class="primary" data-vault-req="${r.id}">Open</button></li>`).join('')}</ul></div>` : ''}
      ${d.drives.length ? d.drives.map((x, i) => `<div class="box vault-drive" data-drive="${i}"><h3>💾 ${h(x.name)}</h3><p class="small muted mono" style="margin:-6px 0 10px;overflow-wrap:anywhere">${h(x.path)}</p>
        ${x.problem ? `<p class="bad-text">${h(x.problem)}</p>` : ''}
        ${x.vault ? (x.items.length ? `<table class="all"><thead><tr><th>App</th><th>Item</th><th>Saved</th><th class="num">Size</th><th></th></tr></thead><tbody>
          ${x.items.map((it, j) => `<tr><td>${h(it.app_name)}</td><td>${h(it.label || it.name)} ${it.locked ? '<span title="It has a password of its own">🔒</span>' : ''}<div class="small muted mono">${h(it.name)}</div></td>
            <td class="small">${h(day(it.saved))}</td><td class="num small">${size(it.bytes)}</td>
            <td><details><summary class="small">Delete…</summary><form data-vault-delete="${i}:${j}">${pw('password', 'Vault password')}${it.locked ? pw('item_password', 'Its own password') : ''}
              <button type="submit" class="danger">Delete it</button></form></details></td></tr>`).join('')}</tbody></table>` : '<p class="muted">The vault is empty. Apps save into it from their own settings.</p>')
          + `<details><summary class="small">Change the vault's password</summary><form data-vault-password="${i}">${pw('old', 'Password now')}${pw('new', 'New password', `minlength="${d.min_password}"`)}${pw('new2', 'The same again')}
            <button type="submit">Change it</button></form></details>`
        : x.writable ? `<p class="muted">No vault on this drive yet.</p><form data-vault-create="${i}">${pw('password', 'A password for it', `minlength="${d.min_password}"`)}${pw('password2', 'The same again')}<button type="submit" class="primary">Make a vault here</button></form>
            <p class="small muted">At least ${d.min_password} characters. Nothing can open the vault without it, so keep it somewhere safe too.</p>`
          : '<p class="muted">This drive can\'t be written.</p>'}</div>`).join('')
        : '<div class="box"><p class="muted">No drive for a vault is here. Plug one in and look again (Linux: it shows up under /run/media or /media; Windows: any drive but the one Windows is on).</p><button type="button" data-view="vault">Look again</button></div>'}`;
    const drive = (i) => d.drives[parseInt(i, 10)];
    const done = async (text) => { toast(text); show('vault'); };
    main.querySelectorAll('[data-vault-create]').forEach((f) => f.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (f.password.value !== f.password2.value) { toast('The two passwords aren\'t the same.', true); return; }
      try { await post('/api/vault/create', { drive: drive(f.dataset.vaultCreate).path, password: f.password.value }); done('The vault is made.'); } catch (err) { toast(err.message, true); }
    }));
    main.querySelectorAll('[data-vault-password]').forEach((f) => f.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (f.new.value !== f.new2.value) { toast('The two new passwords aren\'t the same.', true); return; }
      try { await post('/api/vault/password', { drive: drive(f.dataset.vaultPassword).path, old: f.old.value, new: f.new.value }); done('The password is changed.'); } catch (err) { toast(err.message, true); }
    }));
    main.querySelectorAll('[data-vault-delete]').forEach((f) => f.addEventListener('submit', async (e) => {
      e.preventDefault();
      const [i, j] = f.dataset.vaultDelete.split(':');
      const x = drive(i);
      const it = x.items[parseInt(j, 10)];
      try { await post('/api/vault/delete', { drive: x.path, app: it.app, name: it.name, password: f.password.value, item_password: f.item_password?.value ?? '' }); done('Deleted.'); } catch (err) { toast(err.message, true); }
    }));
  },

  async settings(main) {
    const s = await get('/api/settings');
    main.innerHTML = `
      <div class="head"><div class="head-text"><h2>Settings</h2></div></div>
      <div class="box"><h3>Ask me first</h3>
        <form class="inline" data-confirm-over>
          <label class="field">Before a request that could cost more than (US $) <input name="confirm_over_usd" value="${s.confirm_over_usd ?? ''}" inputmode="decimal" placeholder="only costly tasks"></label>
          <button type="submit">Save</button></form>
        <p class="small muted">A small window asks you to approve it and pick its effort (the best level with room starts chosen). 0 = every request; empty = only tasks the app calls costly. Each task can say otherwise on its app's page.</p></div>
      <div class="box"><h3>New apps</h3>
        <form class="inline" data-default-limit>
          <label class="field">Daily limit for a new app (US $) <input name="default_limit_usd" value="${h(s.default_limit_usd)}" inputmode="decimal"></label>
          <button type="submit">Save</button></form>
        <p class="small muted">0 = no limit. Each app's own limit can be changed on its page.</p></div>
      ${s.autostart === null ? '' : `<div class="box"><h3>Running</h3>
        <label class="field check" style="padding-top: 0"><input type="checkbox" data-autostart ${s.autostart ? 'checked' : ''}> Start xe-agent when I log in</label>
        <p class="small muted">Your apps reach their agents only while xe-agent runs. Closing the window keeps it running in the tray; Quit from the tray stops it.</p></div>`}
      <div class="box"><h3>For app makers</h3>
        <p>Apps find xe-agent through phpxe-desktop's local API (only programs of your own user account can), say hello once, then ask:</p>
        <div class="code">use Phpxe\\Desktop\\LocalApi;

$agent = LocalApi::Find('com.acidtumbleweed.xeagent');
$hello = $agent->Post('/v1/hello', ['app' => 'com.example.notes', 'name' => 'Notes',
    'tasks' => [['name' => 'summarize', 'effort' => 'low']]]);   // keep $hello['key']
$answer = $agent->Request('POST', '/v1/chat', [...]);           // with X-Xe-Agent-Key</div>
        <p class="small muted">xe-agent's README has the whole API. Your data: <span class="mono">${h(s.data)}</span></p></div>`;
    qs('[data-default-limit]', main).addEventListener('submit', async (e) => {
      e.preventDefault();
      try { await post('/api/settings', { default_limit_usd: e.target.default_limit_usd.value }); toast('Saved.'); } catch (err) { toast(err.message, true); }
    });
    qs('[data-confirm-over]', main).addEventListener('submit', async (e) => {
      e.preventDefault();
      try { await post('/api/settings', { confirm_over_usd: e.target.confirm_over_usd.value.trim() }); toast('Saved.'); } catch (err) { toast(err.message, true); }
    });
    qs('[data-autostart]', main)?.addEventListener('change', async (e) => {
      try { await post('/api/settings', { autostart: e.target.checked }); toast(e.target.checked ? 'It starts when you log in.' : 'It won\'t start by itself.'); } catch (err) { toast(err.message, true); e.target.checked = !e.target.checked; }
    });
  },

  async app(main, id) {
    const d = await get(`/api/apps/${id}`);
    const a = d.app;
    const levels = state.meta.levels;
    const label = (l) => state.meta.labels[l] ?? l;
    const effortSelect = (t) => `<select data-task-effort="${t.id}" aria-label="Effort for ${h(t.name)}">
      <option value="">${h(label(t.app_effort))} (app's choice)</option>${levels.map((l) => `<option value="${l}" ${t.effort === l ? 'selected' : ''}>${h(label(l))}</option>`).join('')}</select>`;
    const strictSelect = (t) => `<select data-task-strict="${t.id}" aria-label="Step down for ${h(t.name)}">
      <option value="">${t.app_strict ? 'Refuse' : 'Step down'} (app's choice)</option><option value="0" ${t.strict === false ? 'selected' : ''}>Step down</option><option value="1" ${t.strict === true ? 'selected' : ''}>Refuse</option></select>`;
    const askSelect = (t) => `<select data-task-ask="${t.id}" aria-label="Ask first for ${h(t.name)}">
      <option value="">${t.app_costly ? 'Every time (costly)' : 'When it could cost more'}</option><option value="always" ${t.ask === 'always' ? 'selected' : ''}>Every time</option><option value="never" ${t.ask === 'never' ? 'selected' : ''}>Never</option></select>`;
    const agentSelect = (t) => `<select data-task-agent="${t.id}" aria-label="Agent for ${h(t.name)}">
      <option value="">By effort (any agent)</option>${d.agents.map((g) => `<option value="${g.id}" ${t.agent_id === g.id ? 'selected' : ''}>${h(g.name)}</option>`).join('')}</select>`;
    main.innerHTML = `
      <div class="head"><div class="head-text"><h2>${h(a.name)} ${statusBadge(a.status)}</h2>
        <p class="muted"><span class="mono">${h(a.slug)}</span>${a.description ? ' · ' + h(a.description) : ''} · first seen ${h(when(a.created_at))}${a.seen_at ? ', last ' + h(when(a.seen_at)) : ''}</p></div>
        <div class="actions">${a.status !== 'allowed' ? `<button class="primary" data-status="allowed" data-id="${a.id}">Allow</button>` : ''}
          ${a.status !== 'blocked' ? `<button data-status="blocked" data-id="${a.id}">Block</button>` : ''}
          <button class="danger" data-remove-app="${a.id}">Remove</button></div></div>
      ${d.suggestion ? `<div class="box waiting" data-suggestion><h3>${h(a.name)} suggests a group</h3>
        <p><b>${h(d.suggestion.name)}</b>${d.suggestion.description ? ': ' + h(d.suggestion.description) : ''}${d.suggestion.limit_usd ? ` · ${usd(d.suggestion.limit_usd * 1e6)} a day` : ''}</p>
        <ul class="small">${d.suggestion.agents.map((x) => `<li>${h(state.meta.models[x.model]?.label ?? x.model)}, ${h(label(x.effort))} effort, ${usd(x.budget_usd * 1e6)} a day</li>`).join('')}</ul>
        <p class="small muted">Accepting it makes a profile with these agents and a group for this app. Each app can suggest one. The agents need an API key:</p>
        <form class="inline" data-accept>
          <label class="field">Use the key of <select name="key_from"><option value="">a new key…</option>${d.agents.map((g) => `<option value="${g.id}">${h(g.name)}</option>`).join('')}</select></label>
          <label class="field" data-new-key>Anthropic API key <input name="key" type="password" autocomplete="off" spellcheck="false" placeholder="sk-ant-…"></label>
          <button type="submit" class="primary">Make the group</button><button type="button" data-dismiss>No thanks</button></form></div>` : ''}
      ${a.status === 'pending' ? '<div class="box waiting"><p style="margin: 0">This app is waiting for you. Until you allow it, it can say hello but its requests are refused.</p></div>' : ''}
      <div class="stats">
        <div class="stat"><b>${usd(a.spent)}</b><span>spent today${a.limit_micros ? ' of ' + usd(a.limit_micros) : ''}</span>${meter(a.spent, a.held, a.limit_micros)}</div>
        <div class="stat"><b>${a.requests}</b><span>requests today${a.limit_requests ? ' of ' + a.limit_requests : ''}</span></div>
      </div>
      <div class="box"><h3>Group</h3>
        <form class="inline"><label class="field">Group <select data-app-group><option value="">None (Default profile)</option>${d.groups.map((g) => `<option value="${g.id}" ${a.group_id === g.id ? 'selected' : ''}>${h(g.name)} · ${h(g.profile)}</option>`).join('')}</select></label></form>
        <p class="small muted">Its group decides which profile's agents answer it and adds the group's shared limits. <button type="button" class="link" data-goto="groups">Manage groups</button></p></div>
      <div class="box"><h3>Daily limits</h3>
        <form class="inline" data-limits>
          <label class="field">Spending (US $, 0 = none) <input name="limit_usd" inputmode="decimal" value="${a.limit_micros / 1e6}"></label>
          <label class="field">Requests (0 = none) <input name="limit_requests" inputmode="numeric" value="${a.limit_requests}"></label>
          <button type="submit">Save</button></form>
        <p class="small muted">A request that could take the app past its limit is refused before anything is sent (it counts the most a request can cost until its answer comes back).</p></div>
      <div class="box"><h3>Tasks</h3>
        ${d.tasks.length ? `<table class="all"><thead><tr><th>Task</th><th>Effort</th><th>If its level is full</th><th>Agent</th><th>Ask me first</th><th class="num">Today</th></tr></thead><tbody>
          ${d.tasks.map((t) => `<tr><td><b>${h(t.label || t.name)}</b>${t.label ? ` <span class="mono small muted">${h(t.name)}</span>` : ''}${t.description ? `<div class="small muted">${h(t.description)}</div>` : ''}
              ${t.needs.length || t.app_costly ? `<div>${t.needs.map((n) => `<span class="badge">${h(ABILITY[n] ?? n)}</span>`).join(' ')} ${t.app_costly ? '<span class="badge warn">costly</span>' : ''}</div>` : ''}</td>
            <td>${effortSelect(t)}</td><td>${strictSelect(t)}</td><td>${agentSelect(t)}</td><td>${askSelect(t)}</td>
            <td class="num">${t.requests ? usd(t.spent) + '<div class="small muted">' + plural(t.requests, 'request', 'requests') + '</div>' : '<span class="muted">—</span>'}</td></tr>`).join('')}
          </tbody></table>
          <p class="small muted">An app says how much effort each task needs; your choice here wins over the app's. "Step down" lets a lower level answer when no agent at its own level has room; "Refuse" says no instead. "Ask me first" opens a window for you to approve each request (and pick its effort): by default for tasks the app calls costly and requests that could cost more than your amount in Settings.</p>`
          : '<p class="muted">It hasn\'t said what it will ask for yet.</p>'}</div>
      <div class="box"><h3>The last 30 days</h3>${chart(d.days)}</div>
      <div class="box"><h3>Its latest requests</h3>${d.recent.length ? activityTable(d.recent, false) : '<p class="muted">None yet.</p>'}</div>`;
    qs('[data-limits]', main).addEventListener('submit', async (e) => {
      e.preventDefault();
      try {
        await post(`/api/apps/${id}/limits`, { limit_usd: e.target.limit_usd.value, limit_requests: parseInt(e.target.limit_requests.value || '0', 10) });
        toast('Limits saved.');
        await refreshOverview();
        show('app', id);
      } catch (err) { toast(err.message, true); }
    });
    const taskRow = (taskId) => {
      const row = { effort: qs(`[data-task-effort="${taskId}"]`, main).value, strict: qs(`[data-task-strict="${taskId}"]`, main).value, agent_id: qs(`[data-task-agent="${taskId}"]`, main).value };
      return { effort: row.effort || null, strict: row.strict === '' ? null : row.strict === '1', agent_id: row.agent_id || null };
    };
    const saveTask = async (taskId) => {
      try {
        await post(`/api/tasks/${taskId}`, taskRow(taskId));
        toast('Saved.');
      } catch (err) { toast(err.message, true); }
    };
    qsa('[data-task-effort], [data-task-strict], [data-task-agent]', main).forEach((s) => s.addEventListener('change', () => saveTask(s.dataset.taskEffort ?? s.dataset.taskStrict ?? s.dataset.taskAgent)));
    qsa('[data-task-ask]', main).forEach((s) => s.addEventListener('change', async () => {
      try { await post(`/api/tasks/${s.dataset.taskAsk}`, { ...taskRow(s.dataset.taskAsk), ask: s.value || null }); toast('Saved.'); } catch (err) { toast(err.message, true); }
    }));
    qs('[data-app-group]', main).addEventListener('change', async (e) => {
      try { await post(`/api/apps/${id}/group`, { group_id: e.target.value || null }); toast('Saved.'); await refreshOverview(); } catch (err) { toast(err.message, true); }
    });
    const accept = qs('[data-accept]', main);
    if (accept) {
      const keyBox = qs('[data-new-key]', accept);
      accept.key_from.addEventListener('change', () => { keyBox.hidden = accept.key_from.value !== ''; });
      accept.addEventListener('submit', async (e) => {
        e.preventDefault();
        const btn = qs('button[type=submit]', accept);
        btn.disabled = true;
        try {
          await post(`/api/apps/${id}/suggestion/accept`, accept.key_from.value ? { key_from: parseInt(accept.key_from.value, 10) } : { key: accept.key.value });
          toast('The group is made.');
          show('app', id);
        } catch (err) { toast(err.message, true); btn.disabled = false; }
      });
      qs('[data-dismiss]', accept).addEventListener('click', async () => {
        try { await post(`/api/apps/${id}/suggestion/dismiss`); show('app', id); } catch (err) { toast(err.message, true); }
      });
    }
    qs('[data-remove-app]', main).addEventListener('click', async () => {
      if (!confirm(`Remove ${a.name}? Its history goes too. If it asks again, it waits for you like a new app.`)) return;
      try { await post(`/api/apps/${id}/delete`); toast('Removed.'); await refreshOverview(); show('overview'); } catch (err) { toast(err.message, true); }
    });
  },
};

/** The agents in their effort lanes; with tools, the buttons to change them. */
function lanes(agents, tools) {
  const levels = state.meta.levels;
  return `<div class="lanes">${levels.map((level) => {
    const lane = agents.filter((a) => a.effort === level);
    const budget = lane.filter((a) => a.enabled).reduce((s, a) => s + a.budget_micros, 0);
    return `<div class="lane"><h4><span>${h(state.meta.labels[level])}</span><span>${budget ? usd(budget) : ''}</span></h4>
      ${lane.length ? lane.map((a, i) => `<div class="card${a.enabled ? '' : ' off'}">
        <div class="title"><span title="${h(a.name)}">${h(a.name)}</span>${lane.length > 1 ? `<span class="order">${i + 1}${['st', 'nd', 'rd'][i] ?? 'th'}</span>` : ''}</div>
        <div class="small muted">${h(a.model_label)}${a.enabled ? '' : ' · off'}</div>
        <div class="abilities">${a.abilities.map((x) => `<span class="badge" title="${h(state.meta.abilities[x] ?? x)}">${h(ABILITY[x] ?? x)}</span>`).join('')}</div>
        ${meter(a.spent, a.held, a.budget_micros)}
        <div class="small muted">${usd(a.spent)} of ${usd(a.budget_micros)}${a.requests ? ' · ' + plural(a.requests, 'request', 'requests') : ''}</div>
        ${a.last_error ? `<div class="err" title="${h(when(a.last_error_at))}">${h(a.last_error)}</div>` : ''}
        ${a.has_key ? '' : '<div class="err">No API key.</div>'}
        ${tools ? `<div class="tools"><button data-edit-agent="${a.id}">Edit</button>
          ${lane.length > 1 ? `<button data-move="${a.id}" data-by="-1" ${i === 0 ? 'disabled' : ''} aria-label="Earlier">↑</button><button data-move="${a.id}" data-by="1" ${i === lane.length - 1 ? 'disabled' : ''} aria-label="Later">↓</button>` : ''}
          <button data-enable="${a.id}" data-on="${a.enabled ? 0 : 1}">${a.enabled ? 'Pause' : 'Resume'}</button>
          <button data-check="${a.id}">Check key</button>
          <button class="danger" data-delete-agent="${a.id}">Delete</button></div>` : ''}
      </div>`).join('') : '<div class="empty">No agent at this level.</div>'}</div>`;
  }).join('')}</div>`;
}

function recentList(rows) {
  return `<ul class="list">${rows.map((r) => `<li><span class="small muted" style="width: 46px">${h(when(r.started_at))}</span>
    <span class="grow"><b>${h(r.app_name ?? '?')}</b> <span class="mono small">${h(r.task)}</span>
    <span class="small muted">${r.agent_name ? `→ ${h(r.agent_name)}` : h(r.reason)}</span></span>${reqStatus(r)}<span class="small">${r.cost_micros ? usd(r.cost_micros) : ''}</span></li>`).join('')}</ul>`;
}

function activityTable(rows, withApp) {
  return `<table class="all"><thead><tr><th>When</th>${withApp ? '<th>App</th>' : ''}<th>Task</th><th>Agent</th><th>Effort</th><th></th><th class="num">Tokens in / out</th><th class="num">Cost</th></tr></thead><tbody>
    ${rows.map((r) => `<tr class="${h(r.status)}"><td class="small">${h(when(r.started_at))}</td>${withApp ? `<td>${h(r.app_name ?? '?')}</td>` : ''}
      <td class="mono small">${h(r.task)}</td><td>${h(r.agent_name || '—')}</td>
      <td class="small">${r.effort && r.effort !== r.asked_effort ? `${h(r.asked_effort)} → <b>${h(r.effort)}</b>` : h(r.effort || r.asked_effort)}</td>
      <td>${reqStatus(r)}${r.reason ? `<div class="small muted">${h(r.reason)}</div>` : ''}</td>
      <td class="num small">${r.input_tokens || r.output_tokens ? `${tokens(r.input_tokens + r.cache_read + r.cache_write)} / ${tokens(r.output_tokens)}` : ''}${r.searches ? `<div class="muted">${r.searches} web ${r.searches === 1 ? 'search' : 'searches'}</div>` : ''}</td>
      <td class="num">${r.cost_micros ? usdExact(r.cost_micros) : ''}${r.ms ? `<div class="small muted">${(r.ms / 1000).toFixed(1)} s</div>` : ''}</td></tr>`).join('')}</tbody></table>`;
}

async function show(view, id = null) {
  state.view = view;
  state.app = view === 'app' ? id : null;
  const main = qs('[data-main]');
  try {
    await refreshOverview();
    await views[view](main, id);
  } catch (err) {
    main.innerHTML = `<div class="box"><p class="bad-text">${h(err.message)}</p></div>`;
  }
}

// endregion

// region the agent dialog

function agentDialog(agent = null) {
  const dlg = qs('[data-agent-dialog]');
  const form = qs('[data-agent-form]');
  const meta = state.meta;
  qs('[data-models]', form).innerHTML = Object.entries(meta.models).map(([id, m]) => `<option value="${h(id)}">${h(m.label)}</option>`).join('');
  qs('[data-levels]', form).innerHTML = meta.levels.map((l) => `<option value="${l}">${h(meta.labels[l])}</option>`).join('');
  form.reset();
  form.dataset.id = agent?.id ?? '';
  qs('[data-agent-title]').textContent = agent ? `Edit ${agent.name}` : 'New agent';
  form.name.value = agent?.name ?? '';
  form.model.value = agent?.model ?? meta.default_model;
  form.effort.value = agent?.effort ?? 'medium';
  form.budget_usd.value = agent ? (agent.budget_micros / 1e6).toFixed(2) : '';
  form.enabled.checked = agent?.enabled ?? true;
  qs('[data-profiles]', form).innerHTML = state.overview.profiles.map((p) => `<option value="${p.id}">${h(p.name)}</option>`).join('');
  form.profile_id.value = String(agent?.profile_id ?? state.profile);
  form.key.placeholder = agent?.has_key ? `Saved (…${agent.key_hint}): leave empty to keep it` : 'sk-ant-…';
  form.key.required = !agent?.has_key;
  qs('[data-agent-error]').textContent = '';
  const price = () => {
    const m = meta.models[form.model.value];
    qs('[data-price]').textContent = m ? `${m.label}: $${m.in} per million tokens in, $${m.out} out (thinking counts as out). Higher effort thinks more, so it costs more per request.` : '';
  };
  form.model.onchange = price;
  price();
  dlg.hidden = false;
  form.name.focus();
}

function wireDialog() {
  const dlg = qs('[data-agent-dialog]');
  const form = qs('[data-agent-form]');
  qsa('[data-close]', dlg).forEach((b) => b.addEventListener('click', () => { dlg.hidden = true; }));
  dlg.addEventListener('keydown', (e) => { if (e.key === 'Escape') dlg.hidden = true; });
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = qs('button[type=submit]', form);
    btn.disabled = true;
    qs('[data-agent-error]').textContent = form.key.value ? 'Checking the key with Anthropic…' : '';
    try {
      await post('/api/agents/save', {
        id: form.dataset.id || null, name: form.name.value, model: form.model.value, effort: form.effort.value,
        budget_usd: form.budget_usd.value, enabled: form.enabled.checked, key: form.key.value, profile_id: parseInt(form.profile_id.value, 10),
      });
      dlg.hidden = true;
      toast('Saved.');
      await refreshOverview();
      show(state.view === 'app' ? 'agents' : state.view);
    } catch (err) {
      qs('[data-agent-error]').textContent = err.message;
    } finally {
      btn.disabled = false;
    }
  });
}

// endregion

document.addEventListener('click', async (e) => {
  const t = e.target.closest('button');
  if (!t) return;
  const d = t.dataset;
  try {
    if (d.view) show(d.view);
    else if (d.goto) show(d.goto);
    else if (d.vaultReq) {
      if (window.phpxe) await window.phpxe.window.open(`/vault?id=${d.vaultReq}`, { label: `vault-${d.vaultReq}`, width: 500, height: 620 }).catch(() => window.phpxe.window.focus({ label: `vault-${d.vaultReq}` }));
      else window.open(`/vault?id=${d.vaultReq}`, '_blank', 'width=500,height=620');
    }
    else if (d.approval) {
      if (window.phpxe) await window.phpxe.window.open(`/approve?id=${d.approval}`, { label: `approve-${d.approval}`, width: 500, height: 600 }).catch(() => window.phpxe.window.focus({ label: `approve-${d.approval}` }));
      else window.open(`/approve?id=${d.approval}`, '_blank', 'width=500,height=600');
    }
    else if (d.app) show('app', parseInt(d.app, 10));
    else if (d.profile) { state.profile = parseInt(d.profile, 10); show('agents'); }
    else if (d.newProfile !== undefined || d.renameProfile) {
      const old = state.overview.profiles.find((p) => p.id === parseInt(d.renameProfile, 10));
      const name = prompt(old ? 'A new name for it:' : 'A name for the profile (e.g. Coding):', old?.name ?? '');
      if (!name) return;
      const r = await post('/api/profiles/save', { id: old?.id ?? null, name });
      state.profile = r.id;
      show('agents');
    } else if (d.deleteProfile) {
      if (!confirm('Delete this profile? Only an empty one, used by no group, can go.')) return;
      await post(`/api/profiles/${d.deleteProfile}/delete`);
      state.profile = 1;
      show('agents');
    } else if (d.deleteGroup) {
      if (!confirm('Delete this group? Its apps go back to the Default profile and their own limits.')) return;
      await post(`/api/groups/${d.deleteGroup}/delete`);
      toast('Deleted.');
      show('groups');
    }
    else if (d.status) {
      await post(`/api/apps/${d.id}/status`, { status: d.status });
      toast(d.status === 'allowed' ? 'Allowed.' : 'Blocked.');
      await refreshOverview();
      show(state.view, state.app);
    } else if (d.newAgent !== undefined) agentDialog();
    else if (d.editAgent) agentDialog(state.overview.agents.find((a) => a.id === parseInt(d.editAgent, 10)));
    else if (d.move) { await post(`/api/agents/${d.move}/move`, { by: parseInt(d.by, 10) }); await refreshOverview(); show('agents'); }
    else if (d.enable) { await post(`/api/agents/${d.enable}/enable`, { on: d.on === '1' }); await refreshOverview(); show('agents'); }
    else if (d.check) { t.disabled = true; await post(`/api/agents/${d.check}/check`); toast('Anthropic accepts its key.'); await refreshOverview(); show('agents'); }
    else if (d.deleteAgent) {
      const a = state.overview.agents.find((x) => x.id === parseInt(d.deleteAgent, 10));
      if (!confirm(`Delete ${a.name}? Its key is removed from this computer. Its past requests stay in the activity.`)) return;
      await post(`/api/agents/${d.deleteAgent}/delete`);
      toast('Deleted.');
      await refreshOverview();
      show('agents');
    }
  } catch (err) {
    toast(err.message, true);
    await refreshOverview().catch(() => {});
    if (state.view === 'agents') show('agents');
  }
});

wireDialog();
await refreshOverview();
show(state.overview.apps.some((a) => a.status === 'pending') ? 'overview' : 'overview');
// Keep the numbers current while the window is open (calls come in from other apps).
setInterval(async () => {
  if (document.hidden || !qs('[data-agent-dialog]').hidden) return;
  await refreshOverview().catch(() => {});
  if (state.view === 'overview') show('overview');
}, 15000);
