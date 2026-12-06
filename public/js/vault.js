// The drive vault's window: an app asked to save one of its items to the vault on a drive, or to load one. The person
// picks the drive, types the vault's password (or makes a new vault there) and, for an item with a password of its
// own, that one too. Opened by xe-agent itself (index.php), never by the app; the app never sees a password.

const qs = (sel, root = document) => root.querySelector(sel);
const h = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const size = (n) => (n >= 1048576 ? (n / 1048576).toFixed(1) + ' MB' : n >= 1024 ? Math.ceil(n / 1024) + ' KB' : n + ' bytes');
const root = qs('[data-vault]');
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

function ended(r, text) {
  root.innerHTML = `<h1>${h(r?.app_name ?? 'Drive vault')}</h1><p>${h(text)}</p>
    <div class="buttons"><span class="grow"></span><button type="button" data-close>Close</button></div>`;
  qs('[data-close]').addEventListener('click', close);
}

const STATUS = { ready: 'Done: the vault is open for it.', done: 'Done.', rejected: 'You said no.', expired: 'Nobody answered in time, so nothing was opened.' };

async function show() {
  let d;
  try { d = await get(`/api/vault/requests/${id}`); } catch (e) { ended(null, e.message); return; }
  const r = d.request;
  if (r.status !== 'waiting') { ended(r, STATUS[r.status] ?? r.status); return; }
  const saving = r.kind === 'save';
  // The drives it can use: one with a vault (for a load, one that has the item), or one to make a vault on when saving.
  const usable = d.drives.filter((x) => (r.drive === '' || x.path === r.drive) && (saving ? x.writable || x.vault : x.item));
  document.title = `Drive vault · ${r.app_name}`;
  if (!usable.length) {
    ended(r, saving ? 'No drive is plugged in. Plug one in, then try again from the app.' : 'No vault plugged in has it. Plug in the drive you saved it to, then try again from the app.');
    return;
  }
  const first = usable.find((x) => x.vault) ?? usable[0];
  const label = r.label || usable.find((x) => x.item?.label)?.item.label || r.name;
  root.innerHTML = `
    <h1>${h(r.app_name)} ${saving ? 'wants to save to' : 'wants to load from'} your drive vault</h1>
    <p class="ask"><b>${h(label)}</b>${label !== r.name ? ` <span class="mono small muted">${h(r.name)}</span>` : ''} · ${size(saving ? r.bytes : first.item?.bytes ?? 0)}</p>
    <fieldset class="levels"><legend class="small muted" style="margin-bottom:6px">Drive</legend>
      ${usable.map((x) => `<label class="level"><input type="radio" name="drive" value="${h(x.path)}" ${x === first ? 'checked' : ''}>
        <b>${h(x.name)}</b><span class="grow small muted">${x.vault ? (x.item ? `has it, saved ${h(x.item.saved.replace('T', ' ').replace('Z', ' UTC'))}${x.item.locked ? ' · 🔒 own password' : ''}` : 'vault') : 'no vault yet: one will be made'}</span></label>`).join('')}
    </fieldset>
    <div class="pw">
      <label class="field">Vault password <input type="password" name="password" autocomplete="off" data-pw></label>
      <label class="field" data-new hidden>The same again <input type="password" name="password2" autocomplete="off"></label>
      <p class="small muted" data-new hidden>A new vault: at least ${d.min_password} characters (a few words is good). Nothing can open it without this password, so keep it somewhere safe too. Every xe app uses this one vault.</p>
      ${saving ? `<label class="small"><input type="checkbox" data-protect ${r.protect ? 'checked' : ''}> Give it a password of its own too (opening it then needs both)</label>` : ''}
      <label class="field" data-item hidden><span data-item-label>Its own password</span> <input type="password" name="item_password" autocomplete="off"></label>
      <label class="field" data-item2 hidden>Its own password again <input type="password" name="item_password2" autocomplete="off"></label>
    </div>
    <p class="small bad-text" data-error></p>
    <div class="buttons"><span class="grow small muted" data-left></span>
      <button type="button" data-reject>No</button>
      <button type="button" class="primary" data-ok>${saving ? 'Save it' : 'Load it'}</button></div>`;

  const drive = () => usable.find((x) => x.path === qs('input[name=drive]:checked').value);
  const protect = qs('[data-protect]');
  const form = () => {
    const x = drive();
    const isNew = !x.vault;
    root.querySelectorAll('[data-new]').forEach((el) => { el.hidden = !isNew; });
    // An item already there with its own password: that password is needed (to replace it or to open it).
    const has = x.item?.locked;
    const own = saving ? protect.checked || has : has;
    qs('[data-item]').hidden = !own;
    qs('[data-item-label]').textContent = has ? 'Its own password' : 'Its own password (new)';
    qs('[data-item2]').hidden = !(saving && own && !has);
    if (has && protect) protect.checked = true;
  };
  root.addEventListener('change', form);
  form();
  qs('[data-pw]').focus();

  const until = new Date(r.created_at.replace(' ', 'T') + 'Z').getTime() + d.wait * 1000;
  const left = qs('[data-left]');
  const tick = () => {
    const s = Math.max(0, Math.round((until - Date.now()) / 1000));
    left.textContent = s ? `It waits ${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')} more` : 'Too late: the app has given up.';
  };
  tick();
  const timer = setInterval(tick, 1000);
  const err = qs('[data-error]');
  const val = (n) => qs(`[name=${n}]`).value;

  const decide = async (approve) => {
    err.textContent = '';
    const x = drive();
    const body = { approve, drive: x.path, password: val('password'), create: !x.vault, item_password: qs('[data-item]').hidden ? '' : val('item_password') };
    if (protect) body.protect = protect.checked;
    if (approve) {
      if (!x.vault && body.password !== val('password2')) { err.textContent = 'The two passwords aren\'t the same.'; return; }
      if (!qs('[data-item2]').hidden && body.item_password !== val('item_password2')) { err.textContent = 'The item\'s two passwords aren\'t the same.'; return; }
    }
    root.querySelectorAll('button, input').forEach((el) => { el.disabled = true; });
    if (approve) left.textContent = 'Opening… (a strong password takes a moment)';
    try {
      const res = await post(`/api/vault/requests/${id}`, body);
      clearInterval(timer);
      ended(res.request, res.ok ? STATUS[res.request.status] ?? 'Done.' : res.note);
      setTimeout(close, 900);
    } catch (e) {
      root.querySelectorAll('button, input').forEach((el) => { el.disabled = false; });
      err.textContent = e.message;
      tick();
    }
  };
  qs('[data-ok]').addEventListener('click', () => decide(true));
  qs('[data-reject]').addEventListener('click', () => decide(false));
  root.addEventListener('keydown', (e) => {
    if (e.key === 'Enter' && e.target.matches('input[type=password]')) decide(true);
  });
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') decide(false);
  });
}

show();
