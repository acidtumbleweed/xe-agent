// The approval window: an app asked for something costly. The person picks the effort (the best level with room is
// chosen to start with) and approves or rejects it. Opened by xe-agent itself (index.php), never by the app.

const qs = (sel, root = document) => root.querySelector(sel);
const h = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const usd = (micros) => (micros < 10000 ? '$' + (micros / 1e6).toFixed(4) : '$' + (micros / 1e6).toFixed(2));
const root = qs('[data-approve]');
const id = Number(new URLSearchParams(location.search).get('id'));

async function answer(res) {
  let data = null;
  try { data = await res.json(); } catch { /* not JSON */ }
  if (!res.ok || data?.error) throw new Error((typeof data?.error === 'string' ? data.error : data?.error?.message) || `${res.status} ${res.statusText}`);
  return data;
}
const get = async (url) => answer(await fetch(url, { headers: { Accept: 'application/json' } }));
const post = async (url, body) => answer(await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Xe-Agent': '1' }, body: JSON.stringify(body) }));

function close() {
  if (window.phpxe) window.phpxe.window.close().catch(() => {});
}

function ended(p, text) {
  root.innerHTML = `<h1>${h(p?.app_name ?? 'xe-agent')}</h1><p>${h(text)}</p>
    <div class="buttons"><span class="grow"></span><button type="button" data-close>Close</button></div>`;
  qs('[data-close]').addEventListener('click', close);
}

const STATUS = { approved: 'You approved it.', rejected: 'You rejected it.', expired: 'Nobody answered in time, so it wasn\'t sent.' };

async function show() {
  let d;
  try { d = await get(`/api/approvals/${id}`); } catch (e) { ended(null, e.message); return; }
  const p = d.approval;
  if (p.status !== 'waiting') { ended(p, STATUS[p.status] ?? p.status); return; }
  const task = p.task_label || p.task;
  const asked = p.options.find((o) => o.level === p.asked_effort);
  const moved = p.best !== p.asked_effort;
  document.title = `Approve · ${p.app_name}`;
  root.innerHTML = `
    <h1>${h(p.app_name)} asks to use AI</h1>
    <div><b>${h(task)}</b>${p.task_description ? `<div class="small muted">${h(p.task_description)}</div>` : ''}</div>
    ${p.summary ? `<p class="ask">${h(p.summary)}</p>` : ''}
    ${p.pictures ? `<p class="small muted" style="margin:0">It sends ${p.pictures === 1 ? 'a picture' : p.pictures + ' pictures'} to the agent.</p>` : ''}
    ${p.searches ? `<p class="small muted" style="margin:0">It may search the web (${p.searches === 1 ? 'once' : `up to ${p.searches} times`}): the agent writes the searches from what the app sends.</p>` : ''}
    <fieldset class="levels"><legend class="small muted" style="margin-bottom:6px">Effort (the agent that would answer, and ${p.searches ? 'about ' : ''}the most it could cost)</legend>
      ${p.options.slice().reverse().map((o) => `<label class="level${o.available ? '' : ' off'}" title="${h(o.why)}">
        <input type="radio" name="effort" value="${o.level}" ${o.available ? '' : 'disabled'} ${o.level === p.best ? 'checked' : ''}>
        <b>${h(o.label)}</b>
        <span class="grow small ${o.available ? '' : 'muted'}">${o.available ? h(o.agent) : h(o.why)}${o.level === p.asked_effort ? ' · asked for' : ''}</span>
        ${o.available ? `<span class="small">up to ${usd(o.worst)}</span>` : ''}</label>`).join('')}
    </fieldset>
    ${moved ? `<p class="small warn-text" style="margin:0">${h(asked?.label ?? p.asked_effort)} was asked for, but ${h(asked?.why?.toLowerCase() || 'it can\'t take it now')} ${h(p.options.find((o) => o.level === p.best).label)} is the best level with room.</p>` : ''}
    <label class="small"><input type="checkbox" data-dont-ask> Don't ask again for “${h(task)}”</label>
    <div class="buttons"><span class="grow small muted" data-left></span>
      <button type="button" data-reject>Reject</button>
      <button type="button" class="primary" data-ok>Approve</button></div>`;

  // How long the app waits for an answer.
  const until = new Date(p.created_at.replace(' ', 'T') + 'Z').getTime() + d.wait * 1000;
  const left = qs('[data-left]');
  const tick = () => {
    const s = Math.max(0, Math.round((until - Date.now()) / 1000));
    left.textContent = s ? `It waits ${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')} more` : 'Too late: the app has given up.';
  };
  tick();
  const timer = setInterval(tick, 1000);

  const decide = async (approve) => {
    root.querySelectorAll('button, input').forEach((el) => { el.disabled = true; });
    const effort = qs('input[name=effort]:checked')?.value;
    try {
      const r = await post(`/api/approvals/${id}`, { approve, effort, dont_ask: qs('[data-dont-ask]').checked });
      clearInterval(timer);
      ended(r.approval, r.ok ? STATUS[r.approval.status] : r.note);
      setTimeout(close, 900);
    } catch (e) {
      root.querySelectorAll('button, input:not([data-off])').forEach((el) => { el.disabled = false; });
      p.options.forEach((o) => { if (!o.available) qs(`input[value="${o.level}"]`).disabled = true; });
      left.textContent = e.message;
    }
  };
  qs('[data-ok]').addEventListener('click', () => decide(true));
  qs('[data-reject]').addEventListener('click', () => decide(false));
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') decide(false);
  });
}

show();
