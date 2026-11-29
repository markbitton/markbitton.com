(() => {
'use strict';

// ---------- Tiny helpers ----------
const $ = (s, el = document) => el.querySelector(s);
const $$ = (s, el = document) => Array.from(el.querySelectorAll(s));
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const pick = (a) => a[Math.floor(Math.random() * a.length)];
const clamp = (v, a, b) => Math.max(a, Math.min(b, v));
const app = $('#app');
const tabs = $('#tabs');

let S = null;          // everything the server sent for this person
let CATALOG = {};
let lastPassword = ''; // kept briefly so the first password change doesn't ask twice
const levelQueue = [];
let showingLevel = false;

// ---------- Words of encouragement ----------
const SAY = {
  yes: [
    "That's how legends are made.",
    'Boom. Another brick in the empire.',
    'Honor kept. Promise delivered.',
    'Your future self just high-fived you.',
    "Consistency is a superpower, and you've got it.",
    'The meter moves because you did.',
    'Fortune and glory. Mostly glory.',
    'Mission accomplished, agent.',
  ],
  now: [
    "That's the spirit. Go get it. I'll check back in 45 minutes.",
    "Action beats intention every time. Go! I'll check in soon.",
    "Love it. Phone down, get moving. I'll be back in 45.",
    "Right now is the best time there is. Go make the meter move.",
  ],
  later: [
    "Respect. Owning it is half the battle, and you're still in the fight.",
    "A promise to yourself is still a promise. I'll hold you to it.",
    "That's the attitude. The day isn't over and neither are you.",
    "Proud of you for not letting it slide. We'll make it happen.",
    "Heroes don't always win the morning. They win the day.",
  ],
  cant: [
    "Fair enough. Honest beats busy. I won't bug you about this again today.",
    'Life happens. Rest up and come back strong tomorrow.',
    "No guilt. Heroes recharge too. Tomorrow's a fresh page.",
  ],
};

const STARTERS = {
  Physical: [['Work out 30 minutes', 'daily'], ['10,000 steps', 'daily'], ['Lift weights', 'weekly', 3]],
  Mental: [['Read 20 pages', 'daily'], ['Learn something new', 'weekly', 2], ['No phone first hour', 'daily']],
  Emotional: [['Tell someone I appreciate them', 'daily'], ['Quality time with the kids', 'weekly', 3], ['Journal', 'daily']],
  Spiritual: [['Prayer and scripture', 'daily'], ['Church', 'weekly'], ['Gratitude list', 'daily']],
  Connection: [['Date night', 'weekly']],
  Romance: [['Date night', 'weekly'], ['Plan a surprise', 'monthly'], ['Love note or text', 'weekly', 2]],
  Sexuality: [['Intimate night together', 'weekly'], ['Plan a getaway', 'annual']],
  Communication: [['Phone-free evening together', 'weekly', 2], ['Ask about their day and really listen', 'daily']],
  Financial: [['Review the budget', 'weekly'], ['No impulse buys', 'daily'], ['Invest / save', 'monthly']],
};

const CADENCES = [['daily', 'Daily'], ['weekly', 'Weekly'], ['monthly', 'Monthly'], ['annual', 'Yearly'], ['days', 'Pick days']];
const PER = { daily: 'day', weekly: 'week', monthly: 'month', annual: 'year', days: 'day' };
const POINTS = { daily: 10, days: 15, weekly: 30, monthly: 80, annual: 300 };
const DAYS = ['S', 'M', 'T', 'W', 'T', 'F', 'S'];

// ---------- Server ----------
async function api(action, data = {}) {
  const res = await fetch('api.php', {
    method: 'POST',
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ action, ...data }),
  });
  let body = {};
  try { body = await res.json(); } catch (e) { /* not json */ }
  if (res.status === 401 && !['login', 'invite_accept', 'invite_info'].includes(action)) {
    S = null; render();
  }
  if (!res.ok) throw new Error(body.error || `Something went wrong (${res.status}).`);
  if (body.state) setState(body.state);
  return body;
}
async function loadState() {
  const res = await fetch('api.php?a=state', { credentials: 'same-origin' });
  if (res.status === 401) { S = null; return null; }
  const body = await res.json();
  if (!res.ok) throw new Error(body.error || 'Could not load.');
  if (body.catalog) CATALOG = body.catalog;
  setState(body);
  return S;
}
// Women get the Lara Croft app icon; everyone else the adventurer.
function applyIconSet(gender) {
  const f = gender === 'female';
  try { localStorage.setItem('gh-gender', f ? 'female' : 'male'); } catch (e) { /* ignore */ }
  const set = (id, href) => { const el = document.getElementById(id); if (el && el.getAttribute('href') !== href) el.setAttribute('href', href); };
  set('mf', f ? 'manifest.php?g=f' : 'manifest.php');
  set('ati', f ? 'icons/f/apple-touch-icon.png' : 'icons/apple-touch-icon.png');
  set('fav', f ? 'icons/f/icon-192.png' : 'icons/icon-192.png');
  $$('img.logo').forEach((i) => { i.src = f ? 'icons/f/icon-192.png' : 'icons/icon-192.png'; });
}
function setState(s) {
  S = s;
  applyIconSet(S.user && S.user.gender);
  if (s.catalog) CATALOG = s.catalog;
  const slipped = [];
  for (const h of S.heroes) {
    if (h.level > h.seen_level && !levelQueue.some((q) => q.id === h.id)) levelQueue.push(h);
    if (h.level < h.seen_level) {
      slipped.push(h);
      api('hero_seen', { id: h.id, level: h.level }).catch(() => {});
      h.seen_level = h.level;
    }
  }
  // Status slipped below a level: say so once, gently.
  if (slipped.length === 1) setTimeout(() => toast(`${slipped[0].meter || slipped[0].name} slipped to level ${slipped[0].level}. Hit your goals to climb back.`), 800);
  else if (slipped.length > 1) setTimeout(() => toast(`${slipped.length} heroes slipped a level. Hit your goals to climb back.`), 800);
  if (!$('.ci')) runLevelQueue();
}

// ---------- Lookups ----------
const cat = (id) => S.categories.find((c) => c.id === id) || { name: '?', emoji: '•', color: '#888' };
const activeCats = () => S.categories.filter((c) => !c.archived);
const goalById = (id) => S.goals.find((g) => g.id === id);
const topCats = () => activeCats().filter((c) => !c.parent_id);
const subsOf = (id) => activeCats().filter((c) => c.parent_id === id);
const familyIds = (c) => [c.id, ...subsOf(c.id).map((x) => x.id)];
const catPath = (c) => (c.parent_id ? `${cat(c.parent_id).name} › ${c.name}` : c.name);
function fmtTime(ts) {
  try { return new Date(ts * 1000).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit', timeZone: S.user.tz }); }
  catch (e) { return new Date(ts * 1000).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }); }
}
function localHour() { return parseInt((S.now || '').slice(11, 13), 10) || 12; }
function fmtSched(r) {
  if (!r || r.mode === 'off') return 'No check-ins';
  if (r.mode === 'times') return 'Check-ins at ' + r.times.map(fmtHM).join(', ');
  return `Every ${r.every} h, ${fmtHM(r.from)} to ${fmtHM(r.to)}`;
}
function fmtHM(hm) {
  const [h, m] = hm.split(':').map(Number);
  const ap = h >= 12 ? 'PM' : 'AM';
  return `${((h + 11) % 12) + 1}${m ? ':' + String(m).padStart(2, '0') : ''} ${ap}`;
}
function heroProgress(h) { return clamp(h.status || 0, 0, 1); }
const pct = (x) => Math.round((x || 0) * 100);
function trend(now, before) {
  const d = Math.round(((now || 0) - (before || 0)) * 100);
  return d > 0 ? `<span class="up">▲ ${d}%</span>` : d < 0 ? `<span class="down">▼ ${-d}%</span>` : '<span class="flat">steady</span>';
}
function heroVars(h) { return `--c1:${esc(h.color)};--c2:${esc(h.color2)}`; }


// ---------- Custom hero art (for heroes with no good emoji) ----------
const ART = {
  christus: `<svg viewBox="0 0 64 64" class="hi" aria-hidden="true"><defs>
    <radialGradient id="hgl" cx=".5" cy=".3" r=".55"><stop offset="0" stop-color="#fff6d6" stop-opacity=".9"/><stop offset="1" stop-color="#fff6d6" stop-opacity="0"/></radialGradient>
    <linearGradient id="hmb" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#ffffff"/><stop offset=".55" stop-color="#e9e6df"/><stop offset="1" stop-color="#b9b4aa"/></linearGradient></defs>
    <circle cx="32" cy="22" r="22" fill="url(#hgl)"/>
    <path d="M32 6.2c2.9 0 5 2.3 5 5.3 0 2.2-1.1 4-2.7 4.8l-.1 1.6h-4.4l-.1-1.6c-1.6-.8-2.7-2.6-2.7-4.8 0-3 2.1-5.3 5-5.3z" fill="url(#hmb)"/>
    <path d="M28.2 9.2c1-2.4 6.6-2.4 7.6 0 .3 1.9-.4 3.9-1 5.3l-.3-3.4c-1.4-.8-3.6-.8-5 0l-.3 3.4c-.6-1.4-1.3-3.4-1-5.3z" fill="#cfc9bd"/>
    <path d="M25.6 18.6c3.9-1.5 8.9-1.5 12.8 0l2.2 4.3 9.6 10.4c.6.6.3 1.7-.6 1.9l-1.8.4-9-7.1 1.6 21.3c-5.6 1.6-11.2 1.6-16.8 0L25.2 28.5l-9 7.1-1.8-.4c-.9-.2-1.2-1.3-.6-1.9l9.6-10.4z" fill="url(#hmb)"/>
    <path d="M27 21c3 4 7 8 12.5 9.5l-.4 6c-5-2-9.6-6.6-12.4-11.4z" fill="#d9d4ca"/>
    <path d="M29 36.5l.5 13M34.6 36l-.2 13.8M31.8 31l.1 18.6" stroke="#bdb7ab" stroke-width=".8" fill="none"/>
    <circle cx="14.7" cy="35.6" r="1.6" fill="#f3f0ea"/><circle cx="49.3" cy="35.6" r="1.6" fill="#f3f0ea"/>
    <path d="M22 50.6h20l1.6 4H20.4z" fill="#d6d1c6"/><path d="M18 54.6h28v5.4H18z" fill="#a8a296"/><path d="M18 54.6h28v1.4H18z" fill="#c7c1b5"/></svg>`,
  tux: `<svg viewBox="0 0 64 64" class="hi" aria-hidden="true"><defs><linearGradient id="htx" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#3a4150"/><stop offset="1" stop-color="#0d1016"/></linearGradient></defs>
    <path d="M6 60l3-30c.6-5 3.6-8 8.4-9.6L25 18h14l7.6 2.4C51.4 22 54.4 25 55 30l3 30z" fill="url(#htx)"/>
    <path d="M25 18h14l-7 30z" fill="#f4f6fa"/><path d="M32 30.5v18" stroke="#c9ced8" stroke-width=".6"/>
    <circle cx="32" cy="34" r=".9" fill="#1a1d24"/><circle cx="32" cy="39" r=".9" fill="#1a1d24"/><circle cx="32" cy="44" r=".9" fill="#1a1d24"/>
    <path d="M25 18l7 30-9.5-21 3-2.4-3-3.4z" fill="#232833"/><path d="M39 18l-7 30 9.5-21-3-2.4 3-3.4z" fill="#232833"/>
    <path d="M24.6 20.4l7.4 1.8 7.4-1.8v5.2L32 23.8l-7.4 1.8z" fill="#0b0d12"/><rect x="30.3" y="21.6" width="3.4" height="2.8" rx="1" fill="#1d212b"/>
    <path d="M44 31h6" stroke="#f4f6fa" stroke-width="1.6" stroke-linecap="round"/></svg>`,
  pistol: `<svg viewBox="0 0 64 64" class="hi" aria-hidden="true"><defs><linearGradient id="hps" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#e8edf4"/><stop offset=".5" stop-color="#9aa4b3"/><stop offset="1" stop-color="#5b6473"/></linearGradient></defs>
    <path d="M6 22.5c0-1.4 1.1-2.5 2.5-2.5H54c1.7 0 3 1.3 3 3v6.5H6z" fill="url(#hps)"/>
    <path d="M10 22.6h40M10 25h40" stroke="#5b6473" stroke-width=".5" opacity=".7"/>
    <path d="M3 23.4h3.4v4.6H3z" fill="#7b8494"/>
    <path d="M38 29.5h17l-2.2 4.2c-.3.6-.9.9-1.6.9h-2.6l-4.3 21.5c-.2 1-1.1 1.6-2.1 1.6h-7.8c-1.3 0-2.2-1.2-1.9-2.5L37 34z" fill="#1d1f24"/>
    <path d="M40.5 38l2.4-.4M40 41.5l2.4-.4M39.5 45l2.4-.4M39 48.5l2.4-.4" stroke="#3b3f48" stroke-width="1"/>
    <path d="M27 29.5h11l-1 5.2c-3.4 3.6-8.4 3.6-10.6.2z" fill="none" stroke="#9aa4b3" stroke-width="2"/>
    <path d="M32.2 30v4.2" stroke="#e8edf4" stroke-width="1.6" stroke-linecap="round"/></svg>`,
  car: `<svg viewBox="0 0 64 64" class="hi" aria-hidden="true"><defs><linearGradient id="hcr" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#eef1f5"/><stop offset=".5" stop-color="#a3acb7"/><stop offset="1" stop-color="#555d68"/></linearGradient></defs>
    <path d="M2 41.4c0-3.4 1.6-4.8 4.3-5.3l8.2-1.5 8-6.7c1.2-1 2.6-1.5 4.1-1.5h6.6c1.6 0 3 .7 4 1.9l4.6 5.4 14 2.1c2.6.4 4.2 2.3 4.2 4.7v2.2c0 .9-.7 1.6-1.6 1.6H3.6c-.9 0-1.6-.7-1.6-1.6z" fill="url(#hcr)"/>
    <path d="M17.2 34.3l6.2-5.3c.8-.7 1.8-1 2.8-1h4.3l.6 6.1z" fill="#1b2633"/><path d="M33.4 28h3.4c1.2 0 2.3.5 3 1.5l3.5 4.4-9.4.2z" fill="#1b2633"/>
    <path d="M4 39.2h56M44 36.2c4 .1 8 .5 12 1.1" stroke="#ffffff" stroke-width=".6" opacity=".55" fill="none"/>
    <path d="M58.6 37.6h2.4" stroke="#ffd66b" stroke-width="1.8" stroke-linecap="round"/><path d="M2.6 38.4h2" stroke="#ff4f4f" stroke-width="1.6" stroke-linecap="round"/>
    <circle cx="14.5" cy="44.2" r="6" fill="#111"/><circle cx="14.5" cy="44.2" r="3.4" fill="#c9ced6"/><circle cx="14.5" cy="44.2" r="1.1" fill="#555"/>
    <circle cx="50" cy="44.2" r="6" fill="#111"/><circle cx="50" cy="44.2" r="3.4" fill="#c9ced6"/><circle cx="50" cy="44.2" r="1.1" fill="#555"/></svg>`,
  folded: `<svg viewBox="0 0 64 64" class="hi" aria-hidden="true"><defs><linearGradient id="hfs" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#ffffff"/><stop offset="1" stop-color="#cfd6e2"/></linearGradient></defs>
    <circle cx="32" cy="13" r="8" fill="#f2c79a"/><path d="M24 11.5c0-5.5 3.6-8.5 8-8.5s8 3 8 8.5c-1.6-2.4-4.4-3.4-8-3.4s-6.4 1-8 3.4z" fill="#6b4a2f"/>
    <path d="M10 62l3.4-28c.8-6 4.8-9.6 10.6-10.6L28 22.5h8l4 .9c5.8 1 9.8 4.6 10.6 10.6L54 62z" fill="url(#hfs)"/>
    <path d="M28 22.5l4 4.2 4-4.2" fill="none" stroke="#b9c2d0" stroke-width="1"/><path d="M30.4 25.2h3.2l1.2 14h-5.6z" fill="#1f3a6e"/><path d="M30.6 25.2h2.8l.4 1.8h-3.6z" fill="#2c4f91"/>
    <path d="M12 44.5c0-2.4 1.7-4.4 4.1-4.7l30.6-3.9c3.3-.4 5.8 2.6 4.9 5.7-.5 1.9-2.1 3.2-4 3.5L18 48.8c-3.2.5-6-1.6-6-4.3z" fill="#f4f6fa" stroke="#c3cbd8" stroke-width=".8"/>
    <path d="M52 44.5c0-2.4-1.7-4.4-4.1-4.7l-30.6-3.9c-3.3-.4-5.8 2.6-4.9 5.7.5 1.9 2.1 3.2 4 3.5L46 48.8c3.2.5 6-1.6 6-4.3z" fill="#ffffff" stroke="#c3cbd8" stroke-width=".8"/>
    <ellipse cx="15.6" cy="40.6" rx="3.4" ry="2.8" fill="#f2c79a"/><ellipse cx="48.4" cy="40.6" rx="3.4" ry="2.8" fill="#f2c79a"/>
    <circle cx="27" cy="17" r=".9" fill="#5a3b25" opacity="0"/></svg>`,
  buddha: `<svg viewBox="0 0 64 64" class="hi" aria-hidden="true"><defs>
    <linearGradient id="hbd" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#ffe9a3"/><stop offset=".5" stop-color="#e2b04a"/><stop offset="1" stop-color="#a8741f"/></linearGradient>
    <radialGradient id="hbh" cx=".5" cy=".5" r=".5"><stop offset="0" stop-color="#ffd76a" stop-opacity=".55"/><stop offset="1" stop-color="#ffd76a" stop-opacity="0"/></radialGradient></defs>
    <circle cx="32" cy="22" r="19" fill="url(#hbh)"/>
    <path d="M10 56c4-4.6 9-5.4 13-3.4-2.6-3.8-1.4-7.4 2-9 1 3.6 3.8 5.4 7 6.4 3.2-1 6-2.8 7-6.4 3.4 1.6 4.6 5.2 2 9 4-2 9-1.2 13 3.4-6 3.6-14.4 4.6-22 4.6S16 59.6 10 56z" fill="#f28fb0"/>
    <path d="M14 56.4c5.4 2.2 11.4 3 18 3s12.6-.8 18-3" stroke="#d96b93" stroke-width="1" fill="none"/>
    <ellipse cx="32" cy="48.5" rx="19" ry="6.4" fill="url(#hbd)"/>
    <path d="M22 28c2.6-2.4 6-3.4 10-3.4s7.4 1 10 3.4l3.6 16.4c-3.6 2.4-8.4 3.6-13.6 3.6s-10-1.2-13.6-3.6z" fill="url(#hbd)"/>
    <path d="M24 30.5c3 6 3.8 10.4 2.6 14.6M41 30c-4 2.6-7.6 7-8.4 14" stroke="#a8741f" stroke-width=".9" fill="none" opacity=".7"/>
    <ellipse cx="32" cy="44.6" rx="6.4" ry="2.6" fill="#f0c86a" stroke="#a8741f" stroke-width=".7"/>
    <ellipse cx="24.6" cy="18.6" rx="1.8" ry="4.4" fill="#d9a441"/><ellipse cx="39.4" cy="18.6" rx="1.8" ry="4.4" fill="#d9a441"/>
    <circle cx="32" cy="17" r="7.4" fill="url(#hbd)"/><circle cx="32" cy="9.4" r="3.4" fill="#b88426"/>
    <path d="M25.2 13.6c1.4-3.4 4-5 6.8-5s5.4 1.6 6.8 5c-2-1-4.4-1.6-6.8-1.6s-4.8.6-6.8 1.6z" fill="#b88426"/>
    <path d="M28.4 17.6c.8.5 1.6.5 2.4 0M33.2 17.6c.8.5 1.6.5 2.4 0M30.4 21.4c1 .6 2.2.6 3.2 0" stroke="#8a5d17" stroke-width=".8" fill="none" stroke-linecap="round"/></svg>`,
  temple: `<svg viewBox="0 0 64 64" class="hi" aria-hidden="true"><defs>
    <linearGradient id="htw" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stop-color="#ffffff"/><stop offset=".6" stop-color="#eceae4"/><stop offset="1" stop-color="#c9c5bb"/></linearGradient>
    <linearGradient id="htg" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#fff1a8"/><stop offset="1" stop-color="#d9a21f"/></linearGradient></defs>
    <path d="M31.2 2.4h1.6v2.2l1.8.9-1.8.4V9h-1.6V5.9l-1.8-.4 1.8-.9z" fill="url(#htg)"/>
    <path d="M32 9l3.2 14h-6.4z" fill="url(#htw)"/><path d="M27.4 23h9.2v4h-9.2z" fill="url(#htw)"/><path d="M26 27h12v8H26z" fill="url(#htw)"/>
    <path d="M30.6 29.4h2.8v4h-2.8z" fill="#9fb4cc"/>
    <path d="M12 35h40v20H12z" fill="url(#htw)"/><path d="M10 34h44v2.4H10z" fill="#dcd8ce"/>
    <path d="M16 40c0-1.1.9-2 2-2s2 .9 2 2v9h-4zM24 40c0-1.1.9-2 2-2s2 .9 2 2v9h-4zM36 40c0-1.1.9-2 2-2s2 .9 2 2v9h-4zM44 40c0-1.1.9-2 2-2s2 .9 2 2v9h-4z" fill="#9fb4cc"/>
    <path d="M29 55V43.6c0-1.7 1.3-3 3-3s3 1.3 3 3V55z" fill="#7f8ea3"/>
    <path d="M6 55h52v3H6z" fill="#b8b3a8"/><path d="M4 58h56v3H4z" fill="#5f8f4e"/></svg>`,
  gladiator: `<svg viewBox="0 0 64 64" class="hi" aria-hidden="true"><defs>
    <linearGradient id="hgz" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#ffe3a0"/><stop offset=".5" stop-color="#c8913a"/><stop offset="1" stop-color="#7a4f1c"/></linearGradient>
    <linearGradient id="hgp" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#ff5a4f"/><stop offset="1" stop-color="#9c1a1a"/></linearGradient></defs>
    <path d="M12 25C14 10 24 3.5 32 3.5S50 10 52 25l-5 1.6C44.6 15 38.6 10.4 32 10.4S19.4 15 17 26.6z" fill="url(#hgp)"/>
    <path d="M18.4 13.4l2.6 3.4M23 8.8l1.8 3.8M28.6 6.2l.8 4M35.4 6.2l-.8 4M41 8.8l-1.8 3.8M45.6 13.4l-2.6 3.4" stroke="#6e1010" stroke-width="1.2"/>
    <path d="M16.6 30C17 20 23.6 14.6 32 14.6S47 20 47.4 30v8H16.6z" fill="url(#hgz)"/>
    <path d="M14.6 33.6h34.8v4.6H14.6z" fill="#e8b45a"/><path d="M14.6 37.6h34.8v1.2H14.6z" fill="#7a4f1c"/>
    <path d="M17 38.8h9l.8 13.6c.1 2.4-1.6 4.4-4 4.4h-.8c-1.8 0-3.3-1.3-3.6-3.1z" fill="url(#hgz)"/>
    <path d="M47 38.8h-9l-.8 13.6c-.1 2.4 1.6 4.4 4 4.4h.8c1.8 0 3.3-1.3 3.6-3.1z" fill="url(#hgz)"/>
    <path d="M26 38.8h12l-.7 11.4c-.3 3-2.6 5-5.3 5s-5-2-5.3-5z" fill="#1d1411"/>
    <circle cx="21.6" cy="47" r="1" fill="#7a4f1c"/><circle cx="42.4" cy="47" r="1" fill="#7a4f1c"/>
    <path d="M12.4 40.4l4.6-1.6v8.4l-5.6 4.2z M51.6 40.4L47 38.8v8.4l5.6 4.2z" fill="#a8722c"/>
    <path d="M30.4 15.2c1-.4 2.2-.4 3.2 0V33h-3.2z" fill="#ffe7ad" opacity=".55"/></svg>`,
  samaritan: `<svg viewBox="0 0 64 64" class="hi" aria-hidden="true">
    <path d="M2 57.6c10-1.6 50-1.6 60 0V62H2z" fill="#b99f74"/>
    <path d="M37 27c-4-3-7-5.6-7-8.6 0-2 1.6-3.4 3.4-3.4 1.4 0 2.8.8 3.6 2 .8-1.2 2.2-2 3.6-2 1.8 0 3.4 1.4 3.4 3.4 0 3-3 5.6-7 8.6z" fill="#ff5a6e"/>
    <circle cx="19" cy="14.6" r="5.6" fill="#e8b98c"/><path d="M13.4 13.6c.6-4 3.2-6 5.6-6s5 2 5.6 6c-1.8-1.6-3.6-2.2-5.6-2.2s-3.8.6-5.6 2.2z" fill="#4a3424"/>
    <path d="M11.4 58l1.6-28.2c.3-5 3.4-8.2 7.4-8.2 4.6 0 6.8 3.6 7 8.2L28.6 58z" fill="#c9783a"/>
    <path d="M14.2 34.4l14.4 3.2" stroke="#9a5420" stroke-width="1"/>
    <path d="M23.4 29.6L41.6 40.2" stroke="#c9783a" stroke-width="5.2" stroke-linecap="round"/>
    <circle cx="48.6" cy="35.6" r="5.2" fill="#e0b088"/><path d="M43.6 33.4c3-1.6 7.2-1.6 10 .4l-.4 2.2c-2.8-1.6-6.4-1.6-9.4-.2z" fill="#f4f4f4"/>
    <path d="M37.6 58c.4-8.6 4.4-15.6 11-15.6 5.6 0 8.8 5 9.6 10.4L60 58z" fill="#7d8796"/>
    <path d="M47.4 44.4l-4.6-3.6" stroke="#7d8796" stroke-width="4.4" stroke-linecap="round"/>
    <circle cx="42.4" cy="40.6" r="2.4" fill="#e8b98c"/></svg>`,
  raider: `<svg viewBox="0 0 64 64" class="hi" aria-hidden="true"><defs><linearGradient id="hrt" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#3fc1b4"/><stop offset="1" stop-color="#1d6f68"/></linearGradient></defs>
    <path d="M37 13c4 2 6 6 6.6 10.6.4 3 1.4 6 3 8.6" stroke="#4a2c1a" stroke-width="3.4" fill="none" stroke-linecap="round"/>
    <g fill="#5a3620"><ellipse cx="44" cy="25" rx="2.2" ry="2.8"/><ellipse cx="45.2" cy="29.6" rx="2" ry="2.6"/><ellipse cx="46.6" cy="34" rx="1.8" ry="2.4"/><ellipse cx="48" cy="38" rx="1.4" ry="2"/></g>
    <path d="M10 62l2.6-18c.8-6 4.6-10 10-11l4.4-.8h10l4.4.8c5.4 1 9.2 5 10 11L54 62z" fill="#d9a77e"/>
    <path d="M21 62l1.6-24.4c4-2.6 7.2-3.4 9.4-3.4s5.4.8 9.4 3.4L43 62z" fill="url(#hrt)"/>
    <path d="M28 27.6h8v5.6c-2.4 1.4-5.6 1.4-8 0z" fill="#d9a77e"/>
    <ellipse cx="32" cy="18.6" rx="7.2" ry="8.4" fill="#e3b28a"/>
    <path d="M24.6 17.6c.2-6.4 3.6-9.8 7.6-9.8 4.8 0 7.6 3.4 7.6 9-2-2.8-4.6-4.2-7.8-4.2-3 0-5.6 1.6-7.4 5z" fill="#4a2c1a"/>
    <path d="M18.6 36.6L42 58M45.4 36.6L22 58" stroke="#3a2415" stroke-width="2"/>
    <path d="M6 52.4l7.4-1.6 1 3.2-2.4.6.6 4.4-2.8.4-.8-4.2-2.4.4z" fill="#22262d"/>
    <path d="M58 52.4l-7.4-1.6-1 3.2 2.4.6-.6 4.4 2.8.4.8-4.2 2.4.4z" fill="#22262d"/></svg>`,
};
// An icon value of "svg:agent" cycles through the suit, the car and the pistol.
const ART_SETS = { christus: ['christus'], gladiator: ['gladiator'], samaritan: ['samaritan'], raider: ['raider'], folded: ['folded'], buddha: ['buddha'], temple: ['temple'], agent: ['tux', 'car', 'pistol'], tux: ['tux'], car: ['car'], pistol: ['pistol'] };
// A hero's picture for a level: evolving heroes get a new one at every level.
function heroIconKey(h, level = h.level) {
  if (!h.icons || !h.icons.length) return h.emoji;
  return h.icons[Math.min(Math.max(1, level), h.icons.length) - 1];
}
function heroIcon(h, level = h.level) { return h.art ? artImg(h.art) : icon(heroIconKey(h, level)); }
// AI-made art is shown as a picture, so nothing inside it can run.
function artImg(svg) { return `<img class="hero-art" alt="" src="data:image/svg+xml;charset=utf-8,${encodeURIComponent(svg)}">`; }
function heroLabel(h, level = h.level) {
  const c = h.preset && CATALOG[h.preset];
  if (!h.icons || !c || !c.labels) return '';
  return c.labels[Math.min(Math.max(1, level), c.labels.length) - 1] || '';
}
function isMaxed(h) { return !!(h.icons && h.icons.length && h.level >= h.icons.length); }
function icon(v) {
  const m = /^svg:([a-z]+)$/.exec(v || '');
  if (!m || !ART_SETS[m[1]]) return esc(v);
  const set = ART_SETS[m[1]];
  if (set.length === 1) return ART[set[0]];
  return `<span class="hi-cycle n${set.length}">${set.map((k, i) => `<span style="animation-delay:${i * 3}s">${ART[k]}</span>`).join('')}</span>`;
}

// ---------- Routing ----------
function route() {
  const p = (location.hash || '#/').slice(1).split('/').filter(Boolean);
  return { name: p[0] || 'today', arg: p[1] || null };
}
window.addEventListener('hashchange', () => render());

async function boot() {
  // Opening quote: shown on every launch; tap anywhere or wait to continue.
  const sp = document.getElementById('splash');
  if (sp) {
    let f = false;
    try { f = localStorage.getItem('gh-gender') === 'female'; } catch (e) { /* ignore */ }
    const img = document.getElementById('sp-img');
    // icon.php picks the picture from the signed-in account; the local guess is only for signed-out or offline.
    if (img) img.onerror = () => { img.onerror = null; img.src = f ? 'icons/f/icon-512.png' : 'icons/icon-512.png'; };
    let stage = 'pic';
    const toQuote = () => { if (stage !== 'pic') return; stage = 'quote'; sp.classList.add('quote'); setTimeout(go, 25000); };
    const go = () => { if (!sp.isConnected) return; sp.classList.add('out'); setTimeout(() => sp.remove(), 600); };
    sp.addEventListener('click', () => { if (stage === 'pic') toQuote(); else go(); });
    setTimeout(toQuote, 3000);
  }
  if ('serviceWorker' in navigator) {
    navigator.serviceWorker.register('sw.js').catch(() => {});
    navigator.serviceWorker.addEventListener('message', (e) => {
      if (e.data && e.data.type === 'open') {
        const h = new URL(e.data.url).hash || '#/';
        if (location.hash !== h) location.hash = h; else render();
      }
    });
  }
  if (navigator.clearAppBadge) navigator.clearAppBadge().catch(() => {});
  const r = route();
  if (r.name === 'join') return renderJoin(r.arg);
  try { await loadState(); } catch (e) { app.innerHTML = `<div class="auth"><div class="note bad">${esc(e.message)}</div><button class="btn block" style="margin-top:12px" onclick="location.reload()">Try again</button></div>`; return; }
  render();
  if (S) syncPush();
  document.addEventListener('visibilitychange', async () => {
    if (document.visibilityState === 'visible' && S) {
      if (navigator.clearAppBadge) navigator.clearAppBadge().catch(() => {});
      try { await loadState(); if (!$('.ci') && !$('.sheet-bg')) render(); } catch (e) { /* offline */ }
    }
  });
}

function render() {
  const r = route();
  closeSheet();
  if (r.name === 'join') return renderJoin(r.arg);
  if (r.name === 'team-join') {
    if (!S) return renderTeamSignup(r.arg || '');
    if (r.arg) return joinTeamFromLink(r.arg);
    location.hash = '#/team'; return;
  }
  if (!S) { tabs.hidden = true; return renderLogin(); }
  if (S.user.must_change) { tabs.hidden = true; return renderFirstPassword(); }
  if (!S.user.onboarded) { tabs.hidden = true; return renderWelcome(); }
  tabs.hidden = false;
  const tab = { today: 'today', checkin: 'today', heroes: 'heroes', hero: 'heroes', goals: 'goals', progress: 'progress', settings: 'settings', team: 'team', member: 'team' }[r.name] || 'today';
  $$('#tabs a').forEach((a) => a.classList.toggle('on', a.dataset.tab === tab));
  switch (r.name) {
    case 'heroes': renderHeroes(); break;
    case 'hero': renderHero(parseInt(r.arg, 10)); break;
    case 'goals': renderGoals(r.arg); break;
    case 'progress': renderProgress(); break;
    case 'settings': renderSettings(); break;
    case 'team': r.arg === 'sharing' ? renderSharing() : renderTeams(); break;
    case 'member': renderMember(parseInt(r.arg, 10)); break;
    case 'checkin': renderToday(); openCheckin(); break;
    default: renderToday();
  }
  window.scrollTo(0, 0);
}

// ---------- Hero meter pieces ----------
function ringSvg(h, uid) {
  const C = 2 * Math.PI * 52;
  const arc = C * 0.75;
  const p = heroProgress(h);
  const off = arc * (1 - p);
  const id = `g${uid}${h.id}`;
  return `<svg viewBox="0 0 120 120" aria-hidden="true">
    <defs><linearGradient id="${id}" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="${esc(h.color)}"/><stop offset=".7" stop-color="${esc(h.color)}"/><stop offset="1" stop-color="#fff"/></linearGradient></defs>
    <circle class="track" cx="60" cy="60" r="52" fill="none" stroke-width="9" stroke-linecap="round" stroke-dasharray="${arc} ${C}"/>
    <circle class="fill" cx="60" cy="60" r="52" fill="none" stroke="url(#${id})" stroke-width="9" stroke-linecap="round" stroke-dasharray="${arc} ${C}" stroke-dashoffset="${arc}" data-off="${off}" ${p < 0.02 ? 'stroke-opacity="0"' : ''}/>
  </svg>`;
}
function animateRings(root = document) {
  requestAnimationFrame(() => requestAnimationFrame(() => {
    $$('.ring .fill', root).forEach((c) => { c.style.strokeDashoffset = c.dataset.off; });
    $$('.bar > i[data-w]', root).forEach((b) => { b.style.width = b.dataset.w; });
  }));
}
function heroCard(h, view = null) {
  if (!view || !view.categories) view = null;
  const top = h.top_category ? (view ? view.categories.find((c) => c.id === h.top_category) : cat(h.top_category)) : null;
  const tag = view ? 'div' : 'a';
  return `<${tag} class="hero" ${view ? '' : `href="#/hero/${h.id}"`} style="${heroVars(h)}">
    <div class="ring">${ringSvg(h, 'c')}<div class="mid"><div class="emoji ${isMaxed(h) ? 'max' : ''}">${heroIcon(h)}</div><div class="lvl">LV <b>${h.level}</b></div></div></div>
    <div class="meter-name">${esc(h.meter || h.name)}</div>
    <div class="rank">${esc(h.rank.now)}</div>
    <div class="power"><div class="power-label"><span>Power</span><span>${Math.round(h.charge * 100)}%</span></div><div class="bar thin"><i style="width:0" data-w="${Math.round(h.charge * 100)}%"></i></div></div>
    <div class="fuel">Hero status <b>${pct(h.status)}%</b> · ${trend(h.status, h.status_week_ago)}</div>
  </${tag}>`;
}

// ---------- Goal menu: past days and "do it later" ----------
function recordGrid(g, days) {
  const L = ['S', 'M', 'T', 'W', 'T', 'F', 'S'];
  const lead = (days[0].dow + 6) % 7; // weeks start Monday
  const cells = [...Array(lead).fill('<i class="blank"></i>'), ...days.map((d) => {
    const full = d.count >= g.target;
    const cls = !d.on && !d.count ? 'off' : full ? 'on' : d.count ? 'part' : '';
    const label = g.target > 1 && d.count ? `${d.count}` : full ? '✓' : '';
    return `<button class="rec ${cls} ${d.day === S.today ? 'today' : ''}" data-act="rec-day" data-id="${g.id}" data-day="${d.day}" data-n="${d.count}" aria-label="${d.day}: ${d.count}"><span class="dn">${+d.day.slice(8)}</span><b>${label}</b></button>`;
  })];
  return `<div class="rec-head">${['M', 'T', 'W', 'T', 'F', 'S', 'S'].map((x) => `<span>${x}</span>`).join('')}</div><div class="rec-grid">${cells.join('')}</div>
    <p class="small muted" style="margin:8px 0 0">Tap a day to ${g.target > 1 ? 'add one (tap again past the target to clear)' : 'mark it done or not done'}. Last 4 weeks.</p>`;
}
function rerenderBehindSheet() {
  const keep = $('#sheet-root').innerHTML;
  const y = window.scrollY;
  const r = route();
  if (r.name === 'goals') renderGoals(r.arg); else if (r.name === 'today' || r.name === 'checkin') renderToday();
  $('#sheet-root').innerHTML = keep;
  const bg = $('.sheet-bg');
  if (bg) bg.addEventListener('click', (e) => { if (e.target === bg || e.target.closest('[data-close]')) closeSheet(); });
  window.scrollTo(0, y);
}
async function goalMenu(id) {
  const g = goalById(id);
  if (!g) return;
  const c = cat(g.category_id);
  const canLater = !['daily', 'days'].includes(g.cadence) || true;
  sheet(`<h2 style="margin-bottom:2px">${esc(g.title)}</h2><p class="small muted" style="margin-top:0">${esc(c.emoji)} ${esc(c.name)} · ${esc(g.label)}</p>
    <div class="section" style="margin-top:8px"><h2>Your record</h2></div>
    <div id="rec"><p class="small muted">Loading…</p></div>
    <div class="actions" style="flex-direction:column;gap:8px;margin-top:16px">
      ${canLater ? (g.later
        ? `<button class="btn block" data-act="goal-later" data-id="${g.id}" data-on="0">↩️ Bring it back now</button>`
        : `<button class="btn block" data-act="goal-later" data-id="${g.id}" data-on="1">⏳ Do it later (hide until Monday)</button>`) : ''}
      <button class="btn block" data-act="goal-edit-from-menu" data-id="${g.id}">✏️ Edit goal</button>
      <button class="btn ghost block" data-close>Done</button>
    </div>`);
  try { const r = await api('goal_history', { goal_id: id }); if ($('#rec')) $('#rec').innerHTML = recordGrid(g, r.days); } catch (e) { toast(e.message); }
}
// Hold a goal to open its menu.
let holdT = null; let held = false;
document.addEventListener('pointerdown', (e) => {
  const el = e.target.closest('[data-hold]');
  if (!el || e.target.closest('.check')) return;
  held = false;
  holdT = setTimeout(() => { held = true; if (navigator.vibrate) navigator.vibrate(15); goalMenu(+el.dataset.hold); }, 480);
});
['pointerup', 'pointercancel', 'pointerleave', 'scroll'].forEach((ev) => document.addEventListener(ev, () => clearTimeout(holdT), true));
document.addEventListener('pointermove', (e) => { if (Math.abs(e.movementX) + Math.abs(e.movementY) > 6) clearTimeout(holdT); });
document.addEventListener('click', (e) => { if (held) { held = false; e.stopPropagation(); e.preventDefault(); } }, true);
document.addEventListener('contextmenu', (e) => { if (e.target.closest('[data-hold]')) e.preventDefault(); });

// ---------- Team ----------
let TEAMS = null;
function shareSummary() {
  const tops = topCats();
  const on = tops.filter((c) => c.shared);
  const hiddenGoals = S.goals.filter((g) => g.hidden).length;
  return `Sharing ${on.length} of ${tops.length} categories${hiddenGoals ? ` · ${hiddenGoals} goal${hiddenGoals > 1 ? 's' : ''} hidden` : ''}`;
}
async function renderTeams() {
  app.innerHTML = `<div class="top"><div><h1>Team</h1><div class="sub">Cheer each other on and score together.</div></div></div>
    <div id="team-list">${TEAMS ? teamsHtml(TEAMS) : '<div class="card"><p class="muted small" style="margin:0">Loading…</p></div>'}</div>`;
  try {
    TEAMS = (await api('teams')).teams;
    if (route().name === 'team' && !route().arg) { $('#team-list').innerHTML = teamsHtml(TEAMS); animateRings(); }
  } catch (e) { toast(e.message); }
}
function teamsHtml(teams) {
  const sharing = `<a class="card share-card" href="#/team/sharing"><div class="grow"><b>👁️ What teammates can see</b><div class="small muted">${shareSummary()}</div></div><span class="chev">›</span></a>`;
  const buttons = `<div class="row" style="gap:10px;margin-top:12px"><button class="btn primary grow" data-act="team-new">+ Create a team</button><button class="btn grow" data-act="team-join">Join with a code</button></div>`;
  if (!teams.length) {
    return `<div class="card center" style="padding:26px 18px"><div style="font-size:44px">🤝</div><h2 style="margin:6px 0">No team yet</h2>
      <p class="muted small" style="margin:0 auto;max-width:300px">Make a team with your family or friends. You'll see each other's progress and earn a team score together. You choose what to share.</p></div>
      ${buttons}<div class="section"><h2>Your sharing</h2></div>${sharing}`;
  }
  return teams.map((t) => {
    const top = Math.max(1, ...t.members.map((m) => m.week_xp));
    const p = clamp((t.total_xp - t.floor) / Math.max(1, t.next - t.floor), 0, 1);
    const rows = t.members.map((m, i) => `<a class="mate" href="#/member/${m.id}"><span class="place">${i + 1}</span>
      <div class="grow"><div class="row between"><b>${esc(m.name)}${m.me ? ' <span class="small muted">(you)</span>' : ''}</b><span class="small"><b>${m.week_xp.toLocaleString()}</b> <span class="muted">XP</span></span></div>
      <div class="bar thin" style="margin-top:6px"><i style="width:0" data-w="${Math.round((m.week_xp / top) * 100)}%"></i></div></div><span class="chev">›</span></a>`).join('');
    return `<div class="card team-card">
      <div class="row" style="gap:12px"><div class="team-emoji">${esc(t.emoji)}</div><div class="grow"><h2 style="margin:0">${esc(t.name)}</h2><div class="small muted">${t.members.length} member${t.members.length > 1 ? 's' : ''} · Team level ${t.level}</div></div>
        <button class="icon-btn" data-act="team-menu" data-id="${t.id}" aria-label="Team options">⋯</button></div>
      <div class="team-score"><div><span class="small muted">TEAM SCORE · LAST 7 DAYS</span><b>${t.week_xp.toLocaleString()} XP</b></div><div class="lv">LV ${t.level}</div></div>
      <div class="bar"><i style="width:0" data-w="${Math.round(p * 100)}%"></i></div>
      <div class="small muted" style="margin-top:4px">${(t.next - t.total_xp).toLocaleString()} XP to team level ${t.level + 1} · ${t.total_xp.toLocaleString()} XP all time</div>
      <div class="tg-head"><b>Team goals</b><button class="btn sm" data-act="team-goal-new" data-team="${t.id}">+ Add</button></div>
      ${t.goals.length ? t.goals.map((g) => teamGoalRow(g, false)).join('') : '<p class="small muted" style="margin:4px 0 0">Set a goal everyone works on together, like family dinners or miles walked.</p>'}
      <div class="tg-head"><b>Members</b></div>
      <div class="mates">${rows}</div>
      <div class="invite-row"><span class="small muted">Invite code</span><b class="code">${esc(t.code)}</b><button class="btn sm" data-act="team-invite" data-id="${t.id}">Invite</button></div>
    </div>`;
  }).join('') + buttons + `<div class="section"><h2>Your sharing</h2></div>${sharing}`;
}
function teamById(id) { return (TEAMS || []).find((t) => t.id === id); }

function renderSharing() {
  const goalsOf = (c) => S.goals.filter((g) => g.category_id === c.id);
  const sw = (act, id, on, label) => `<button class="switch ${on ? 'on' : ''}" data-act="${act}" data-id="${id}" role="switch" aria-checked="${on}" aria-label="${esc(label)}"><i></i></button>`;
  const goalRows = (c, visible) => goalsOf(c).map((g) => `<div class="share-goal ${visible && !g.hidden ? '' : 'off'}"><span class="grow">${esc(g.title)}</span>
      ${visible ? `<button class="eye" data-act="share-goal" data-id="${g.id}" aria-label="${g.hidden ? 'Show' : 'Hide'} ${esc(g.title)}">${g.hidden ? '🙈 Hidden' : '👁️ Shown'}</button>` : '<span class="small muted">Private</span>'}</div>`).join('');
  const body = topCats().map((c) => {
    const subs = subsOf(c.id).map((x) => `<div class="share-sub"><div class="share-cat"><span>${esc(x.emoji)}</span><b class="grow">${esc(x.name)}</b>${c.shared ? sw('share-cat', x.id, !!x.shared, x.name) : '<span class="small muted">Private</span>'}</div>${goalRows(x, c.shared && x.shared)}</div>`).join('');
    return `<div class="card share-block ${c.shared ? '' : 'off'}"><div class="share-cat"><span style="font-size:22px">${esc(c.emoji)}</span><div class="grow"><b>${esc(c.name)}</b><div class="small muted">${c.shared ? 'Teammates can see this' : 'Only you can see this'}</div></div>${sw('share-cat', c.id, !!c.shared, c.name)}</div>
      ${goalRows(c, c.shared)}${subs}</div>`;
  }).join('');
  app.innerHTML = `<div class="top"><div><a class="back" href="#/team">‹ Team</a><h1>What you share</h1><div class="sub">Turn off any category or hide single goals. Teammates only see what's on here.</div></div></div>
    ${body}<a class="btn block" style="margin-top:14px" href="#/member/${S.user.id}">Preview what teammates see</a>`;
}

async function renderMember(id) {
  app.innerHTML = `<div class="top"><div><a class="back" href="#/team">‹ Team</a><h1>…</h1></div></div><div class="card"><p class="muted small" style="margin:0">Loading…</p></div>`;
  let v;
  try { v = (await api('team_member', { user_id: id })).view; } catch (e) { app.innerHTML = `<div class="top"><div><a class="back" href="#/team">‹ Team</a></div></div><div class="note bad">${esc(e.message)}</div>`; return; }
  if (route().name !== 'member') return;
  const me = id === S.user.id;
  const tops = v.categories.filter((c) => !c.parent_id);
  const catRows = tops.map((c) => {
    return `<div class="cat-meter" style="--c1:${esc(c.color)};--c2:${esc(c.color)}"><span class="e">${esc(c.emoji)}</span>
      <div><div class="row between"><b>${esc(c.name)}</b><span class="small muted">${trend(c.status, c.status_week_ago)}</span></div>
      <div class="bar" style="margin-top:6px"><i style="width:0" data-w="${pct(c.status)}%"></i></div></div><span class="lv">${pct(c.status)}%</span></div>`;
  }).join('');
  const catOf = (id2) => v.categories.find((c) => c.id === id2) || { emoji: '•', color: '#888' };
  const goals = v.goals.map((g) => {
    const c = catOf(g.category_id);
    const multi = g.target > 1;
    const meta = [esc(g.label)];
    if (multi) meta.push(`<b class="prog">${Math.min(g.count, g.target)} of ${g.target}</b> ${PERIOD_WORD[g.cadence] || ''}`);
    if (g.streak > 1) meta.push(`<span class="streak">🔥 ${g.streak}</span>`);
    return `<div class="goal ${g.done ? 'done' : ''}" style="--cc:${esc(c.color)}"><div class="grow"><div class="t">${esc(c.emoji)} ${esc(g.title)}</div><div class="meta">${meta.join('<span>·</span>')}</div>${progressBar(g)}</div>
      <span class="check static ${multi && !g.done ? 'multi' : ''}" style="--p:${multi ? Math.round((Math.min(g.count, g.target) / g.target) * 100) : 0}%">${g.done ? '✓' : multi ? `<span class="n">${g.count}/${g.target}</span>` : ''}</span></div>`;
  }).join('');
  app.innerHTML = `<div class="top"><div><a class="back" href="#/team">‹ Team</a><h1>${esc(v.user.name)}</h1><div class="sub">${me ? 'This is what your teammates see.' : 'Shared progress'}</div></div></div>
    <div class="stat-strip" style="margin-top:0">
      <div class="stat"><b>${v.week_xp.toLocaleString()}</b><span>XP · 7 days</span></div>
      <div class="stat"><b>${v.total_xp.toLocaleString()}</b><span>Shared XP</span></div>
      <div class="stat"><b>${Math.max(0, ...v.goals.map((g) => g.streak))}🔥</b><span>Best streak</span></div>
    </div>
    ${v.heroes.length ? `<div class="section"><h2>Heroes</h2></div><div class="hero-grid">${v.heroes.map((h) => heroCard(h, v)).join('')}</div>` : ''}
    ${tops.length ? `<div class="section"><h2>Categories</h2></div><div class="card">${catRows}</div>` : ''}
    ${v.goals.length ? `<div class="section"><h2>Goals</h2></div>${goals}` : ''}
    ${!tops.length ? `<div class="card"><p class="muted" style="margin:0">${me ? 'You' : esc(v.user.name)} ${me ? "aren't" : "isn't"} sharing anything yet.</p></div>` : ''}
    ${me ? '<a class="btn block" style="margin-top:14px" href="#/team/sharing">Change what I share</a>' : ''}`;
  animateRings();
}

// ---------- Today ----------
function renderToday() {
  const h = localHour();
  const hello = h < 5 ? 'Burning the midnight oil' : h < 12 ? 'Good morning' : h < 17 ? 'Good afternoon' : 'Good evening';
  const dateStr = new Date(S.today + 'T12:00:00').toLocaleDateString([], { weekday: 'long', month: 'long', day: 'numeric' });
  // Weekly/monthly/yearly goals drop off Today once finished (unless finished today).
  const todays = S.goals.filter((g) => g.today && !g.later && (['daily', 'days'].includes(g.cadence) || !g.done || g.done_today > 0));
  const laters = S.goals.filter((g) => g.later);
  const left = todays.filter((g) => !g.done && !g.snoozed).length;
  const doneToday = todays.filter((g) => g.done_today > 0).length;
  const bestStreak = Math.max(0, ...S.goals.map((g) => g.streak));
  const q = S.quote;

  let goalsHtml = '';
  if (!S.goals.length) {
    goalsHtml = `<div class="empty"><div style="font-size:40px">🎯</div><p>No goals yet. Your heroes are waiting for fuel.</p><a class="btn primary" href="#/goals">Add your first goals</a></div>`;
  } else {
    for (const c of topCats()) {
      const ids = familyIds(c);
      const gs = todays.filter((g) => ids.includes(g.category_id)).sort((a, b) => a.done - b.done);
      if (!gs.length) continue;
      goalsHtml += `<div class="cat-head"><i>${esc(c.emoji)}</i>${esc(c.name)}</div>` + gs.map(goalRow).join('');
    }
    if (laters.length) goalsHtml += `<div class="later-box"><div class="small muted" style="margin-bottom:6px">⏳ Set for later · back on Monday</div>${laters.map((g) => `<button class="chip" data-act="goal-menu" data-id="${g.id}">${esc(g.title)}</button>`).join(' ')}</div>`;
    goalsHtml += '<p class="small muted center" style="margin-top:10px">Tap or hold a goal to edit past days or do it later.</p>';
    if (!goalsHtml) goalsHtml = `<div class="empty">Nothing scheduled for today. Enjoy it.</div>`;
  }

  app.innerHTML = `
    <div class="top"><div><div class="sub">${esc(dateStr)}</div><h1>${esc(hello)},<br>${esc(S.user.name || 'Hero')}</h1></div>
      <a class="chip" href="#/progress" style="text-decoration:none">⚡ ${S.total_xp.toLocaleString()} XP</a></div>
    ${installBanner()}
    <button class="checkin-cta" data-act="checkin">
      <span class="ico">🔔</span>
      <span class="grow"><span class="big">Check in now</span><br><span class="small" style="font-weight:600">${S.pending ? `${S.pending} check-in${S.pending > 1 ? 's' : ''} waiting` : left ? `${left} goal${left > 1 ? 's' : ''} left today` : 'All caught up. Show off anyway.'}</span></span>
      ${S.pending ? `<span class="pill-badge">${S.pending}</span>` : '<span style="font-size:22px">›</span>'}
    </button>
    <div class="stat-strip">
      <div class="stat"><b>${doneToday}/${todays.length}</b><span>Today</span></div>
      <div class="stat"><b>${bestStreak}🔥</b><span>Best streak</span></div>
      <div class="stat"><b>${Math.max(...S.heroes.map((x) => x.level), 1)}</b><span>Top level</span></div>
    </div>
    <div class="section"><h2>Today's missions</h2><a class="small muted" href="#/goals">Edit goals ›</a></div>
    ${goalsHtml}
    ${(S.team_goals || []).length ? `<div class="section"><h2>Team goals</h2><a class="small muted" href="#/team">Team ›</a></div>${S.team_goals.map((g) => teamGoalRow(g, true)).join('')}` : ''}
    <div class="section"><h2>Hero meters</h2><a class="small muted" href="#/heroes">All heroes ›</a></div>
    <div class="hero-grid">${S.heroes.map(heroCard).join('') || '<div class="empty">No heroes yet.</div>'}</div>
    <div class="section"><h2>Word of the day</h2></div>
    <div class="card quote-card"><span class="chip theme">${esc(q.theme)}</span><div class="q" style="padding-right:70px">“${esc(q.text)}”</div><div class="who">— ${esc(q.who)}, <i>${esc(q.source)}</i></div></div>
  `;
  animateRings();
}

const PERIOD_WORD = { daily: 'today', days: 'today', weekly: 'this week', monthly: 'this month', annual: 'this year' };
function progressBar(g) {
  if (g.target <= 1) return '';
  const n = Math.min(g.count, g.target);
  const inner = g.target <= 12
    ? Array.from({ length: g.target }, (_, i) => `<i class="${i < n ? 'on' : ''}"></i>`).join('')
    : `<i class="on" style="flex:none;width:${(n / g.target) * 100}%"></i>`;
  return `<div class="pips ${g.target > 12 ? 'bar' : ''}">${inner}</div>`;
}

function weekPips(g) {
  if (!g.week) return '';
  const L = ['M', 'T', 'W', 'T', 'F', 'S', 'S'];
  return `<div class="wk">${g.week.days.map((s, i) => `<i class="${s === 1 ? 'on' : s === 0 ? 'miss' : s === null ? 'off' : ''}">${L[i]}</i>`).join('')}</div>`;
}
function goalRow(g) {
  const c = cat(g.category_id);
  const multi = g.target > 1;
  const meta = c.parent_id ? [`${esc(c.emoji)} ${esc(c.name)}`, esc(g.label)] : [esc(g.label)];
  if (g.week) meta.push(`<b class="prog">${g.week.hit} of ${g.week.slots}</b> this week`);
  if (multi && g.week) meta.push(`${Math.min(g.count, g.target)}/${g.target} today`);
  else if (multi) meta.push(`<b class="prog">${Math.min(g.count, g.target)} of ${g.target}</b> ${PERIOD_WORD[g.cadence] || ''}`);
  if (g.streak > 1) meta.push(`<span class="streak">🔥 ${g.streak}</span>`);
  if (g.snoozed && !g.done) meta.push('resting today');
  return `<div class="goal ${g.done ? 'done' : ''}" style="--cc:${esc(c.color)}" data-hold="${g.id}">
    <div class="grow" data-act="goal-menu" data-id="${g.id}"><div class="t">${esc(g.title)}</div><div class="meta">${meta.join('<span>·</span>')}</div>${g.week ? weekPips(g) : progressBar(g)}</div>
    <button class="check ${multi && !g.done ? 'multi' : ''}" style="--p:${multi ? Math.round((Math.min(g.count, g.target) / g.target) * 100) : 0}%" data-act="tick" data-id="${g.id}" aria-label="${g.done ? 'Done' : multi ? 'Log one more' : 'Mark done'}">${g.done ? '✓' : multi ? `<span class="n">${g.count}/${g.target}</span>` : ''}</button>
  </div>`;
}

// ---------- Team goals ----------
const TEAM_CAD = { daily: 'today', weekly: 'this week', monthly: 'this month', annual: 'this year' };
function teamGoalRow(g, showTeam) {
  const p = Math.round((Math.min(g.count, g.target) / g.target) * 100);
  const who = g.by.length ? g.by.map((b) => `${esc(b.me ? 'You' : b.name.split(' ')[0])} ${b.count}`).join(' · ') : 'No check-ins yet';
  const meta = [`<b class="prog">${g.count} of ${g.target}</b> ${TEAM_CAD[g.cadence]}`];
  if (showTeam) meta.unshift(`${esc(g.team_emoji)} ${esc(g.team)}`);
  return `<div class="goal team-goal ${g.done ? 'done' : ''}" style="--cc:#ffb02e">
    <div class="grow" data-act="team-goal-menu" data-id="${g.id}"><div class="t">${esc(g.emoji)} ${esc(g.title)}</div><div class="meta">${meta.join('<span>·</span>')}</div>
      <div class="bar thin" style="margin-top:7px;--c1:#ffc94d;--c2:#ff6a3c"><i style="width:${p}%"></i></div><div class="tg-who">${who}</div></div>
    <button class="check multi tg-plus" style="--p:${p}%" data-act="team-goal-log" data-id="${g.id}" aria-label="I did it, add one"><span class="n">${g.done ? '✓' : '+1'}</span></button>
  </div>`;
}
function teamGoalById(id) {
  for (const t of TEAMS || []) for (const g of t.goals || []) if (g.id === id) return g;
  return (S.team_goals || []).find((g) => g.id === id);
}
function teamGoalForm(g, teamId) {
  const cad = g ? g.cadence : 'weekly';
  return `<form data-form="team-goal" data-id="${g ? g.id : ''}" data-team="${teamId || ''}">
    <div class="row" style="gap:10px"><label class="field" style="width:74px"><span>Icon</span><input type="text" name="emoji" value="${esc(g ? g.emoji : '🎯')}" maxlength="4" style="text-align:center"></label>
    <label class="field grow"><span>Team goal</span><input type="text" name="title" required maxlength="80" value="${esc(g ? g.title : '')}" placeholder="e.g. Family dinner together"></label></div>
    <div class="row" style="gap:10px"><label class="field" style="width:90px"><span>Times</span><input type="number" name="target" min="1" max="1000" value="${g ? g.target : 3}" required inputmode="numeric"></label>
    <label class="field grow"><span>Per</span><select name="cadence">${Object.entries({ daily: 'Day', weekly: 'Week', monthly: 'Month', annual: 'Year' }).map(([k, v]) => `<option value="${k}" ${k === cad ? 'selected' : ''}>${v}</option>`).join('')}</select></label></div>
    <p class="small muted">Everyone on the team can tap +1 when they do it. All check-ins add up toward the target, and each one adds ${10} XP to the team score.</p>
    <p class="err"></p><div class="actions"><button type="button" class="btn" data-close>Cancel</button><button class="btn primary">${g ? 'Save' : 'Add team goal'}</button></div></form>`;
}
async function teamGoalCall(action, data, msg) {
  const r = await api(action, data);
  TEAMS = r.teams;
  setState(r.state);
  if (msg) toast(msg);
  rerender();
}

async function tick(id) {
  const g = goalById(id);
  if (!g) return;
  if (g.done) {
    return sheet(`<h2>Undo?</h2><p class="muted">Take back the last check on <b>${esc(g.title)}</b>? Its XP comes off your meters.</p>
      <div class="actions"><button class="btn" data-close>Keep it</button><button class="btn danger" data-act="undo" data-id="${id}">Undo</button></div>`);
  }
  try {
    const r = await api('complete', { goal_id: id });
    xpToast(r.result);
    if (navigator.vibrate) navigator.vibrate(30);
    rerender();
  } catch (e) { toast(e.message); }
}

function xpToast(r) {
  if (!r || !r.xp) return;
  toast(`+${r.xp} XP${r.bonus ? ` · 🔥 +${r.bonus}% streak` : ''}`, 'xp');
  burst(window.innerWidth / 2, 80, ['#ffd66b', '#ff9f1c', '#fff'], 40);
}

function rerender() {
  if ($('.ci')) return;
  const y = window.scrollY;
  render();
  window.scrollTo(0, y);
}

// ---------- Check-in flow ----------
let CI = null;
async function openCheckin() {
  if ($('.ci')) return;
  const el = document.createElement('div');
  el.className = 'ci';
  document.body.appendChild(el);
  document.body.style.overflow = 'hidden';
  el.innerHTML = `<div class="boot"><div class="boot-ring"></div></div>`;
  try {
    const { queue } = await api('checkin_queue');
    CI = { el, queue, i: 0, results: [] };
    ciStep('quote');
  } catch (e) {
    el.innerHTML = `<div class="ci-body"><div class="note bad">${esc(e.message)}</div><button class="btn" style="margin-top:14px" data-act="ci-close">Close</button></div>`;
  }
}
function closeCheckin() {
  const el = $('.ci');
  if (el) el.remove();
  document.body.style.overflow = '';
  CI = null;
  if (route().name === 'checkin') history.replaceState(null, '', '#/');
  render();
  runLevelQueue();
}
function ciFrame(inner) {
  const n = CI.queue.length;
  const dots = n > 1 ? `<div class="ci-dots">${CI.queue.map((_, k) => `<i class="${k <= CI.i ? 'on' : ''}"></i>`).join('')}</div>` : '<span></span>';
  CI.el.innerHTML = `<div class="ci-top">${dots}<button class="icon-btn" data-act="ci-close" aria-label="Close">✕</button></div><div class="ci-body">${inner}</div>`;
}
function ciStep(step, extra = {}) {
  if (!CI) return;
  if (!CI.queue.length) {
    const q = S.quote;
    return ciFrame(`<div class="center fade-in"><div class="big-emoji">🏆</div><div class="say">All clear. Nothing left to check in on today.</div>
      <p class="muted" style="margin-top:18px;font-family:var(--quote);font-style:italic;font-size:18px">“${esc(q.text)}”<br><span style="font-family:Inter;font-style:normal;font-size:13px">— ${esc(q.who)}</span></p>
      <button class="btn primary block" style="margin-top:26px" data-act="ci-close">Back to my heroes</button></div>`);
  }
  if (CI.i >= CI.queue.length) return ciSummary();
  const item = CI.queue[CI.i];
  const g = goalById(item.goal_id);
  if (!g) { CI.i++; return ciStep('quote'); }
  const c = cat(g.category_id);
  const q = item.quote;
  const question = g.target > 1
    ? `${g.count} of ${g.target} done ${g.cadence === 'weekly' ? 'this week' : g.cadence === 'monthly' ? 'this month' : g.cadence === 'annual' ? 'this year' : 'today'}. Did you do another one?`
    : g.cadence === 'daily' || g.cadence === 'days' ? 'Have you done it today?'
    : g.cadence === 'weekly' ? 'Have you done it this week?' : g.cadence === 'monthly' ? 'Have you done it this month?' : 'Have you done it this year?';
  const goalHead = `<div class="ask-goal"><span>${esc(c.emoji)}</span>${esc(catPath(c))}${item.kind === 'followup' ? ' · checking back in' : ''}</div><h2>${esc(g.title)}</h2>${g.why ? `<p class="muted" style="margin:6px 0 0">${esc(g.why)}</p>` : ''}`;

  if (step === 'quote') {
    ciFrame(`<div class="fade-in"><div class="theme-tag">${esc(q.theme.toUpperCase())}</div>
      <blockquote>${esc(q.text)}</blockquote>
      <div class="who">— <b>${esc(q.who)}</b>, <i>${esc(q.source)}</i></div></div>
      <div class="ask fade-in" style="animation-delay:.5s">${goalHead}
        <p style="margin:8px 0 0;font-weight:600">${item.kind === 'followup' ? 'You said you\'d get to it. Did you?' : esc(question)}</p>
        <div class="choices"><button class="btn good" data-act="ci-yes">✅ Yes, I did it</button><button class="btn" data-act="ci-no">Not yet</button></div></div>`);
  } else if (step === 'now') {
    ciFrame(`<div class="fade-in">${goalHead}<div class="say" style="margin-top:26px">Will you do something about it right now?</div>
      <div class="choices">
        <button class="btn primary" data-act="ci-answer" data-a="now">💪 Yes, right now</button>
        <button class="btn" data-act="ci-later">🕒 No, but I will today</button>
        <button class="btn ghost" data-act="ci-answer" data-a="cant">🙏 I'm not able to right now</button>
      </div></div>`);
  } else if (step === 'later') {
    ciFrame(`<div class="fade-in center"><div class="big-emoji">👊</div><div class="say">${esc(pick(SAY.later))}</div>
      <p class="muted" style="margin-top:22px">When should I check back in?</p>
      <div class="choices">
        <button class="btn" data-act="ci-answer" data-a="later" data-h="1">In 1 hour</button>
        <button class="btn" data-act="ci-answer" data-a="later" data-h="3">In 3 hours</button>
        <button class="btn" data-act="ci-answer" data-a="later" data-h="0">This evening</button>
      </div></div>`);
  } else if (step === 'after') {
    const r = extra.r;
    let inner = '';
    if (r.answer === 'yes') {
      const fed = S.heroes.filter((h) => h.mix.some((m) => m.category_id === g.category_id));
      inner = `<div class="center fade-in"><div class="xp-burst">+${r.xp} XP</div>
        ${r.bonus ? `<div class="chip" style="margin-top:10px">🔥 ${r.bonus}% streak bonus</div>` : ''}
        <div class="say" style="margin-top:18px">${esc(pick(SAY.yes))}</div>
        <div class="mini-meters">${fed.map((h) => `<div class="mini-meter" style="${heroVars(h)}"><div class="row between"><span>${heroIcon(h)} ${esc(h.meter || h.name)}</span><span class="muted">LV ${h.level}</span></div><div class="bar"><i style="width:0" data-w="${Math.round(heroProgress(h) * 100)}%"></i></div></div>`).join('')}</div></div>`;
    } else if (r.answer === 'now') {
      inner = `<div class="center fade-in"><div class="big-emoji">🚀</div><div class="say">${esc(pick(SAY.now))}</div>
        <button class="btn good block" style="margin-top:24px" data-act="ci-done-now">✅ Done! I did it</button></div>`;
    } else if (r.answer === 'later') {
      inner = `<div class="center fade-in"><div class="big-emoji">📅</div><div class="say">Deal. I'll check back around ${esc(fmtTime(r.followup_at))}.</div>
        <p class="muted">Keep that promise. Your heroes are counting on you.</p></div>`;
    } else {
      inner = `<div class="center fade-in"><div class="big-emoji">🌙</div><div class="say">${esc(pick(SAY.cant))}</div></div>`;
    }
    const last = CI.i >= CI.queue.length - 1;
    ciFrame(inner + `<button class="btn ${r.answer === 'now' ? '' : 'primary'} block" style="margin-top:14px" data-act="ci-next">${last ? 'Finish' : 'Next check-in ›'}</button>`);
    animateRings(CI.el);
    if (r.answer === 'yes') { burst(window.innerWidth / 2, window.innerHeight / 3, [c.color, '#ffd66b', '#fff'], 90); if (navigator.vibrate) navigator.vibrate([20, 40, 20]); }
  }
}
async function ciAnswer(answer, hours) {
  const item = CI.queue[CI.i];
  $$('button', CI.el).forEach((b) => { b.disabled = true; });
  try {
    const r = await api('answer', { goal_id: item.goal_id, checkin_id: item.checkin_id, quote_id: item.quote.id, answer, hours });
    CI.results.push({ goal_id: item.goal_id, answer });
    ciStep('after', { r: r.result });
  } catch (e) {
    toast(e.message);
    $$('button', CI.el).forEach((b) => { b.disabled = false; });
  }
}
function ciSummary() {
  const n = (a) => CI.results.filter((r) => r.answer === a).length;
  const yes = n('yes');
  const parts = [];
  if (yes) parts.push(`${yes} done`);
  if (n('now')) parts.push(`${n('now')} happening now`);
  if (n('later')) parts.push(`${n('later')} later today`);
  if (n('cant')) parts.push(`${n('cant')} resting`);
  ciFrame(`<div class="center fade-in"><div class="big-emoji">${yes ? '🏆' : '🛡️'}</div>
    <div class="xp-burst" style="font-size:44px">Check-in complete</div>
    <p class="say" style="font-size:18px;margin-top:12px">${esc(parts.join(' · ') || 'Thanks for checking in.')}</p>
    <div class="hero-grid" style="margin-top:22px">${S.heroes.slice(0, 6).map(heroCard).join('')}</div>
    <button class="btn primary block" style="margin-top:20px" data-act="ci-close">Back to Today</button></div>`);
  animateRings(CI.el);
}

// ---------- Level ups ----------
function runLevelQueue() {
  if (showingLevel || !levelQueue.length || $('.ci')) return;
  const h0 = levelQueue.shift();
  const h = S.heroes.find((x) => x.id === h0.id) || h0;
  if (h.level <= h.seen_level) return runLevelQueue();
  showingLevel = true;
  const rankBefore = rankFor(h.ranks, h.seen_level);
  const newRank = h.rank.now !== rankBefore;
  const el = document.createElement('div');
  el.className = 'levelup';
  el.style.cssText = heroVars(h);
  const oldKey = heroIconKey(h, h.seen_level);
  const newKey = heroIconKey(h, h.level);
  const evolved = oldKey !== newKey;
  el.innerHTML = `<div class="rays"></div><div class="inner">
    ${evolved ? `<div class="evolve"><span class="old">${icon(oldKey)}</span><span class="arrow">➜</span><span class="e">${icon(newKey)}</span></div>` : `<div class="e">${icon(newKey)}</div>`}
    <div class="lu">Level ${h.level}!</div>
    <div class="who">${esc(h.meter || h.name)} leveled up${evolved ? ' and evolved' : ''}</div>
    ${evolved && heroLabel(h) ? `<div class="small" style="margin-top:6px;color:var(--c1);font-weight:700">New look: ${esc(heroLabel(h))}</div>` : ''}
    ${newRank ? `<div class="newrank">New rank unlocked: ${esc(h.rank.now)}</div>` : `<div class="newrank">${esc(h.rank.now)}</div>`}
    <div class="tap">Tap to continue</div></div>`;
  document.body.appendChild(el);
  if (navigator.vibrate) navigator.vibrate([40, 60, 40, 60, 120]);
  const colors = [h.color, h.color2, '#ffffff', '#ffd66b'];
  burst(window.innerWidth / 2, window.innerHeight * 0.4, colors, 160);
  setTimeout(() => burst(window.innerWidth * 0.2, window.innerHeight * 0.3, colors, 70), 350);
  setTimeout(() => burst(window.innerWidth * 0.8, window.innerHeight * 0.3, colors, 70), 600);
  el.addEventListener('click', () => {
    el.remove();
    showingLevel = false;
    h.seen_level = h.level;
    api('hero_seen', { id: h.id, level: h.level }).catch(() => {});
    runLevelQueue();
  });
}
const MAX_LEVEL = 10;
function levelStatus(level) { return (level - 1) / (MAX_LEVEL - 1); }
function rankIndexAt(status, n) { return n > 1 ? Math.min(n - 1, Math.floor(status * (n - 1) + 1e-9)) : 0; }
function rankFor(ranks, level) { return ranks.length ? ranks[rankIndexAt(levelStatus(level), ranks.length)] : 'Hero'; }

// ---------- Confetti ----------
const cv = $('#confetti');
const ctx = cv.getContext('2d');
let parts = [];
let raf = 0;
function burst(x, y, colors, n = 80) {
  if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
  const dpr = window.devicePixelRatio || 1;
  cv.width = innerWidth * dpr; cv.height = innerHeight * dpr;
  ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
  for (let i = 0; i < n; i++) {
    const a = Math.random() * Math.PI * 2;
    const s = 3 + Math.random() * 9;
    parts.push({ x, y, vx: Math.cos(a) * s, vy: Math.sin(a) * s - 5, r: 3 + Math.random() * 5, c: pick(colors), rot: Math.random() * 6, vr: (Math.random() - 0.5) * 0.4, life: 90 + Math.random() * 60 });
  }
  if (!raf) raf = requestAnimationFrame(tickParts);
}
function tickParts() {
  ctx.clearRect(0, 0, innerWidth, innerHeight);
  parts = parts.filter((p) => p.life-- > 0 && p.y < innerHeight + 40);
  for (const p of parts) {
    p.vy += 0.25; p.vx *= 0.99; p.x += p.vx; p.y += p.vy; p.rot += p.vr;
    ctx.save(); ctx.translate(p.x, p.y); ctx.rotate(p.rot);
    ctx.globalAlpha = Math.min(1, p.life / 40);
    ctx.fillStyle = p.c; ctx.fillRect(-p.r, -p.r / 2, p.r * 2, p.r);
    ctx.restore();
  }
  raf = parts.length ? requestAnimationFrame(tickParts) : 0;
  if (!raf) ctx.clearRect(0, 0, innerWidth, innerHeight);
}

// ---------- Heroes ----------
function renderHeroes() {
  app.innerHTML = `
    <div class="top"><div><h1>Your heroes</h1><div class="sub">Every goal you finish powers the heroes it feeds.</div></div></div>
    <div class="hero-grid">${S.heroes.map(heroCard).join('')}
      <button class="hero" data-act="hero-add" style="--c1:#ffffff;--c2:#1a1d29;border-style:dashed"><div class="ring"><div class="mid"><div class="emoji">➕</div><div class="lvl">Add hero</div></div></div><div class="meter-name">New meter</div><div class="rank">Pick a hero or make one</div></button>
    </div>
    <p class="small muted" style="margin-top:18px">Hero status is how consistently you've hit each hero's goals over the last 3 months (about 90% counts as full marks). It rises and falls every day, so keep showing up. Power is how you're doing this week.</p>`;
  animateRings();
}

// Pick what powers a hero: whole categories and/or single goals (e.g. lifting, not cardio).
function mixer(h) {
  const row = (key, emoji, name, v, sub) => `<div class="mix-row ${sub ? 'sub' : ''} ${v ? '' : 'off'}"><label class="mix-pick"><input type="checkbox" data-mixon="${key}" ${v ? 'checked' : ''}><span>${emoji}</span></label>
      <div><div class="small" style="font-weight:700">${esc(name)}</div><input type="range" min="0" max="100" step="5" value="${v}" data-mix="${key}"></div>
      <span class="pct" data-pct="${key}">${v}%</span></div>`;
  const rows = topCats().map((c) => {
    const m = h.mix.find((x) => !x.goal_id && x.category_id === c.id);
    const ids = familyIds(c);
    const gs = (S ? S.goals : []).filter((g) => ids.includes(g.category_id));
    const picked = gs.filter((g) => h.mix.some((x) => x.goal_id === g.id)).length;
    const goalRows = gs.map((g) => { const gm = h.mix.find((x) => x.goal_id === g.id); return row('g' + g.id, '🎯', g.title, gm ? gm.pct : 0, true); }).join('');
    return row('c' + c.id, esc(c.emoji), c.name, m ? m.pct : 0, false)
      + (gs.length ? `<details class="mix-goals" ${picked ? 'open' : ''}><summary class="small">Or pick specific ${esc(c.name.toLowerCase())} goals${picked ? ` · ${picked} picked` : ''}</summary>${goalRows}</details>` : '');
  }).join('');
  return `<div class="mixer"><p class="small muted" style="margin-top:0">Tick what powers this hero: whole categories, or just the goals that fit (a Hulk might be all lifting, no cardio). Then set each share. The shares must add up to 100%.</p>${rows}
    <div class="mix-total"><div class="mix-bar"><i></i></div><b class="mix-sum">100%</b><button type="button" class="btn sm ghost" data-act="mix-even">Split evenly</button></div>
    <p class="small mix-hint"></p></div>`;
}
function mixUpdate(box) {
  if (!box) return false;
  let total = 0;
  $$('[data-mix]', box).forEach((i) => {
    const on = $(`[data-mixon="${i.dataset.mix}"]`, box).checked;
    if (!on) i.value = 0;
    i.disabled = !on;
    i.closest('.mix-row').classList.toggle('off', !on);
    $(`[data-pct="${i.dataset.mix}"]`, box).textContent = i.value + '%';
    total += +i.value;
  });
  const ok = total === 100;
  $('.mix-sum', box).textContent = total + '%';
  $('.mix-total', box).classList.toggle('ok', ok);
  $('.mix-bar i', box).style.width = Math.min(100, total) + '%';
  const hint = $('.mix-hint', box);
  hint.textContent = ok ? 'Adds up to 100%. Good to go.' : total > 100 ? `${total - 100}% too much. Lower a share to save.` : `${100 - total}% left to give out.`;
  hint.classList.toggle('bad', !ok);
  const scope = box.closest('form, details, .sheet') || document;
  $$('[data-mixsave]', scope).forEach((b) => { b.disabled = !ok; });
  return ok;
}
function mixRead(box) {
  return $$('[data-mix]', box).map((i) => { const k = i.dataset.mix; const id = +k.slice(1); return k[0] === 'g' ? { goal_id: id, pct: +i.value } : { category_id: id, pct: +i.value }; }).filter((m) => m.pct > 0);
}
function mixToggle(cb) {
  const box = cb.closest('.mixer');
  const r = $(`[data-mix="${cb.dataset.mixon}"]`, box);
  if (cb.checked) {
    const used = $$('[data-mix]', box).reduce((t, i) => t + (+i.value), 0);
    r.disabled = false;
    r.value = Math.max(5, 100 - used);
  }
  mixUpdate(box);
}

function renderHero(id) {
  const h = S.heroes.find((x) => x.id === id);
  if (!h) { location.hash = '#/heroes'; return; }
  const totalPct = h.mix.reduce((s, m) => s + m.pct, 0) || 1;
  const makeup = h.mix.slice().sort((a, b) => b.pct - a.pct).map((m) => {
    const c = cat(m.category_id);
    return `<div style="width:${(m.pct / totalPct) * 100}%;background:${esc(c.color)};height:100%;${m.goal_id ? 'opacity:.75' : ''}" title="${esc(m.goal_id ? m.title : c.name)}"></div>`;
  }).join('');
  const contrib = h.mix.slice().sort((a, b) => b.pct - a.pct).map((m) => {
    const c = cat(m.category_id);
    const st = m.status !== undefined ? m.status : c.status;
    const name = m.goal_id ? `${esc(m.title)} <span class="muted small">· ${esc(c.name)} goal</span>` : esc(c.name);
    return `<div class="list-item"><span style="font-size:20px">${m.goal_id ? '🎯' : esc(c.emoji)}</span><div class="grow"><b>${name}</b> <span class="muted small">· ${m.pct}% share</span>
      <div class="bar thin" style="margin-top:6px;--c1:${esc(c.color)};--c2:${esc(c.color)}"><i style="width:0" data-w="${pct(st)}%"></i></div></div><b>${pct(st)}%</b></div>`;
  }).join('');
  const n = h.ranks.length;
  const ladder = h.ranks.map((r, i) => {
    const at = n > 1 ? i / (n - 1) : 0;
    const got = h.status + 1e-9 >= at;
    const now = got && rankIndexAt(h.status, n) === i;
    return `<li class="${got ? 'got' : 'locked'} ${now ? 'now' : ''}"><span class="lv">${pct(at)}%</span><span class="name grow">${esc(r)}</span><span>${got ? (now ? '⭐' : '✓') : '🔒'}</span></li>`;
  }).join('');
  const nextAt = h.level < MAX_LEVEL ? levelStatus(h.level + 1) : null;
  app.innerHTML = `
    <div class="row between" style="margin-bottom:12px"><a class="btn sm ghost" href="#/heroes" style="text-decoration:none">‹ All heroes</a><button class="btn sm" data-act="hero-edit" data-id="${h.id}">✏️ Customize</button></div>
    <div class="hero hero-big" style="${heroVars(h)}">
      <div class="ring">${ringSvg(h, 'b')}<div class="mid"><div class="emoji ${isMaxed(h) ? 'max' : ''}">${heroIcon(h)}</div><div class="lvl">LEVEL <b>${h.level}</b></div></div></div>
      <div class="meter-name">${esc(h.meter || h.name)}</div>
      <div class="rank" style="font-size:15px">${esc(h.rank.now)}</div>
      ${h.tagline ? `<div class="tagline">“${esc(h.tagline)}”</div>` : ''}
      <div style="margin-top:16px;text-align:left">
        <div class="power-label"><span>Hero status</span><span>${pct(h.status)}% · ${trend(h.status, h.status_week_ago)}</span></div>
        <div class="bar status-bar">${nextAt !== null ? `<b class="tick" style="left:${pct(nextAt)}%"></b>` : ''}<i style="width:0" data-w="${pct(h.status)}%"></i></div>
        <p class="small muted" style="margin:6px 0 0">${nextAt !== null ? `Level ${h.level + 1} at ${pct(nextAt)}%` : 'Full hero status. Keep it up to keep it.'}${h.rank.next ? ` · <b style="color:var(--text)">${esc(h.rank.next)}</b> at ${pct(h.rank.next_status)}%` : ''}</p>
        <div class="power-label" style="margin-top:12px"><span>Power this week</span><span>${Math.round(h.charge * 100)}%</span></div>
        <div class="bar"><i style="width:0" data-w="${Math.round(h.charge * 100)}%"></i></div>
        <details class="how"><summary>How hero status works</summary><p class="small muted">Status is how consistently you've hit this hero's goals over the last 3 months. Hitting about 90% of them counts as full marks, so you don't need to be perfect. It rises every good day and slips every missed one: about 3 months of steady work takes you from zero to full hero, and about 3 months of nothing takes you back to zero.</p></details>
      </div>
    </div>
    ${h.icons && h.icons.length ? `<div class="section"><h2>Evolution</h2><span class="small muted">A new look every level</span></div>
    <div class="card evo" style="${heroVars(h)}">${h.icons.map((k, i) => {
      const lv = i + 1;
      const st = h.level > lv && lv < h.icons.length ? 'got' : h.level >= lv ? 'now' : 'locked';
      const lab = heroLabel(h, lv);
      return `<div class="evo-step ${st}" ${st !== 'locked' && lab ? `data-act="say" data-msg="LV ${lv}: ${esc(lab)}"` : st === 'locked' ? `data-act="say" data-msg="Reach level ${lv} to unlock"` : ''}><div class="evo-ic"><span>${icon(k)}</span></div><div class="evo-lv">LV ${lv}</div></div>`;
    }).join('')}${heroLabel(h) ? `<p class="small muted evo-cap">Current look: <b style="color:var(--text)">${esc(heroLabel(h))}</b> · tap any picture to see its name</p>` : ''}</div>` : ''}
    <div class="section"><h2>Rank ladder</h2></div>
    <div class="card" style="${heroVars(h)}"><ul class="ladder">${ladder}</ul></div>
    <div class="section"><h2>What powers it</h2><span class="small muted">Status of each part</span></div>
    <div class="card"><div style="display:flex;height:10px;border-radius:10px;overflow:hidden;margin-bottom:6px">${makeup}</div>${contrib || '<p class="muted">No categories yet.</p>'}</div>
    <details class="card tune"><summary><b>⚙️ Tune the mix</b><span class="small muted">Pick categories or specific goals</span></summary>
      ${mixer(h)}<p class="small muted">Sub-categories count toward their main category. Saving recalculates the status from your last 3 months.</p><button class="btn primary block" data-act="mix-save" data-mixsave data-id="${h.id}">Save mix</button></details>
    <button class="btn danger block" style="margin-top:22px" data-act="hero-remove" data-id="${h.id}">Retire this hero</button>`;
  mixUpdate($('.mixer', app));
  animateRings();
}

function gallerySheet(selectMode = false, selected = []) {
  const have = new Set(S ? S.heroes.map((h) => h.preset).filter(Boolean) : []);
  const items = Object.entries(CATALOG).map(([k, h]) => `<button class="gal ${have.has(k) && !selectMode ? 'have' : ''} ${selected.includes(k) ? 'on' : ''}" style="--c1:${esc(h.color)};--c2:${esc(h.color2)}" data-act="${selectMode ? 'gal-toggle' : 'gal-add'}" data-k="${k}" ${have.has(k) && !selectMode ? 'disabled' : ''}>
      <div class="e">${icon(h.emoji)}</div><div class="n">${esc(h.name)}</div><div class="m">${esc(h.meter)}</div></button>`).join('');
  return `<div class="gallery">${items}</div>`;
}

function heroEditSheet(h) {
  const isNew = !h;
  h = h || { name: '', meter: '', emoji: '⭐', color: '#38bdf8', color2: '#0b1640', tagline: '', ranks: ['Rookie', 'Contender', 'Challenger', 'Pro', 'All-Star', 'Champion', 'Hall of Famer', 'Legend'], mix: [] };
  const mix = mixer(h);
  sheet(`<h2>${isNew ? 'Create a hero' : 'Customize hero'}</h2>
    <form data-form="hero" data-id="${h.id || ''}">
      <div class="row"><label class="field" style="width:84px"><span>Icon</span><input type="text" name="emoji" value="${esc(h.emoji)}" maxlength="16" style="text-align:center;font-size:24px"></label>
      <label class="field grow"><span>Hero name</span><input type="text" name="name" value="${esc(h.name)}" required maxlength="40" placeholder="e.g. Rocky Balboa"></label></div>
      <div class="row wrap" style="gap:6px;margin:-4px 0 14px"><span class="small muted">Or use custom art:</span>${['svg:christus', 'svg:agent', 'svg:tux', 'svg:car', 'svg:pistol'].map((k) => `<button type="button" class="icon-btn art-pick" data-act="emoji" data-e="${k}">${icon(k)}</button>`).join('')}</div>
      <div class="ai-sugg"><button type="button" class="btn sm ghost" data-act="hero-suggest" data-kind="names">✨ Suggest hero ideas</button><div class="ai-chips"></div></div>
      <div class="ai-row"><div class="ai-prev ${h.art ? '' : 'empty'}">${h.art ? artImg(h.art) : '✨'}</div>
        <div class="grow"><button type="button" class="btn sm ai-btn" data-act="hero-ai">${h.art ? '✨ Make a new AI icon' : '✨ Have AI create my icon'}</button>
        <button type="button" class="btn sm ghost" data-act="hero-ai-clear" ${h.art ? '' : 'hidden'}>Use the icon above instead</button>
        <p class="small muted ai-note">AI draws an original emblem from your hero's name, tagline and colors.</p></div>
        <input type="hidden" name="art" value="${esc(h.art || '')}"></div>
      ${h.preset && CATALOG[h.preset] && CATALOG[h.preset].icons ? `<label class="row small" style="margin:-4px 0 14px;gap:8px"><input type="checkbox" name="evolve" ${h.icons ? 'checked' : ''} style="width:20px;height:20px;accent-color:var(--gold)"><span>New picture at every level (turn off to keep the icon above)</span></label>` : ''}
      <label class="field"><span>Meter name</span><input type="text" name="meter" value="${esc(h.meter)}" maxlength="40" placeholder="e.g. Eye of the Tiger Meter"></label>
      <label class="field"><span>Tagline</span><input type="text" name="tagline" value="${esc(h.tagline)}" maxlength="80" placeholder="e.g. Going the distance."></label>
      <div class="row"><label class="field"><span>Glow color</span><input type="color" name="color" value="${esc(h.color)}"></label><label class="field"><span>Dark color</span><input type="color" name="color2" value="${esc(h.color2)}"></label></div>
      <label class="field"><span class="row between">Ranks (one per line, a new one every 2 levels)<button type="button" class="btn sm ghost" data-act="hero-suggest" data-kind="ranks">✨ Suggest ranks</button></span><textarea name="ranks" rows="6">${esc(h.ranks.join('\n'))}</textarea></label>
      ${isNew ? `<div class="small muted" style="font-weight:700;margin-bottom:4px">WHAT POWERS IT</div>${mix}` : ''}
      <p class="err"></p>
      <div class="actions"><button type="button" class="btn" data-close>Cancel</button><button class="btn primary" ${isNew ? 'data-mixsave' : ''}>${isNew ? 'Create hero' : 'Save'}</button></div>
    </form>`);
  if (isNew) mixUpdate($('.sheet .mixer'));
}

// ---------- Goals & categories ----------
function renderGoals(tab) {
  const showCats = tab === 'categories';
  let body = '';
  const goalItem = (g, c) => `<div class="goal" style="--cc:${esc(c.color)}" data-hold="${g.id}"><div class="grow" data-act="goal-menu" data-id="${g.id}"><div class="t">${esc(g.title)}${g.later ? ' <span class="small muted">⏳ later</span>' : ''}</div>
    <div class="meta"><span>${esc(g.label)}</span>${g.target > 1 ? `<span>·</span><span><b class="prog">${Math.min(g.count, g.target)} of ${g.target}</b> ${PERIOD_WORD[g.cadence] || ''}</span>` : ''}<span>·</span><span>${g.points} XP</span><span>·</span><span>${esc(g.reminder ? fmtSched(g.reminder) : 'Category check-ins')}</span></div>${progressBar(g)}</div>
    <button class="icon-btn" data-act="goal-edit" data-id="${g.id}" aria-label="Edit">✏️</button></div>`;
  const starterChips = (c) => {
    const st = (STARTERS[c.name] || []).filter(([t]) => !S.goals.some((g) => g.title === t));
    if (!st.length || S.goals.some((g) => g.category_id === c.id)) return '';
    return `<div class="row wrap" style="margin-bottom:8px">${st.map(([t, cad, target, days]) => `<button class="chip" style="cursor:pointer" data-act="starter" data-cat="${c.id}" data-t="${esc(t)}" data-cad="${cad}" data-target="${target || 1}" data-days="${days || 127}">+ ${esc(t)}</button>`).join('')}</div>`;
  };
  if (!showCats) {
    for (const c of topCats()) {
      const subs = subsOf(c.id);
      body += `<div class="cat-head"><i>${esc(c.emoji)}</i>${esc(c.name)} <span class="grow"></span><button class="btn sm ghost" data-act="goal-new" data-cat="${c.id}">+ Add</button></div>`;
      body += S.goals.filter((g) => g.category_id === c.id).map((g) => goalItem(g, c)).join('');
      if (!subs.length) body += starterChips(c);
      for (const sc of subs) {
        body += `<div class="cat-head sub"><i>${esc(sc.emoji)}</i>${esc(sc.name)} <span class="grow"></span><button class="btn sm ghost" data-act="goal-new" data-cat="${sc.id}">+ Add</button></div>`;
        body += `<div class="sub-goals">${S.goals.filter((g) => g.category_id === sc.id).map((g) => goalItem(g, sc)).join('')}${starterChips(sc)}</div>`;
      }
    }
  } else {
    const catItem = (c, sub) => `<div class="goal ${sub ? 'sub-cat' : ''}" style="--cc:${esc(c.color)}"><span style="font-size:${sub ? 20 : 26}px">${esc(c.emoji)}</span><div class="grow"><div class="t">${esc(c.name)}</div>
      <div class="meta">${esc(sub && !c.reminder ? `Uses ${cat(c.parent_id).name}'s check-ins` : fmtSched(c.reminder))} · ${S.goals.filter((g) => g.category_id === c.id).length} goals</div></div>
      <button class="icon-btn" data-act="cat-edit" data-id="${c.id}" aria-label="Edit">✏️</button></div>`;
    body = topCats().map((c) => catItem(c, false) + subsOf(c.id).map((x) => catItem(x, true)).join('')
      + `<button class="btn sm ghost sub-add" data-act="cat-new" data-parent="${c.id}">+ Sub-category in ${esc(c.name)}</button>`).join('');
    body += `<button class="btn block" style="margin-top:12px" data-act="cat-new">+ New main category</button>`;
    const arch = S.categories.filter((c) => c.archived);
    if (arch.length) body += `<div class="cat-head">Archived</div>` + arch.map((c) => `<div class="goal"><span>${esc(c.emoji)}</span><div class="grow t">${esc(c.name)}</div><button class="btn sm" data-act="cat-restore" data-id="${c.id}">Restore</button></div>`).join('');
  }
  app.innerHTML = `<div class="top"><div><h1>Goals</h1><div class="sub">Set them, and pick when to get a check-in.</div></div>${showCats ? '' : '<button class="btn primary sm" data-act="goal-new">+ Goal</button>'}</div>
    <div class="seg" style="margin-bottom:8px"><button class="${showCats ? '' : 'on'}" data-act="nav" data-to="#/goals">Goals</button><button class="${showCats ? 'on' : ''}" data-act="nav" data-to="#/goals/categories">Categories &amp; check-ins</button></div>
    ${body}`;
}

function schedEditor(r, allowInherit) {
  const mode = r === null ? 'inherit' : (r.mode || 'off');
  const times = r && r.mode === 'times' ? r.times : ['19:00'];
  const every = r && r.mode === 'every' ? r : { every: 3, from: '09:00', to: '20:00' };
  const opts = (allowInherit ? [['inherit', typeof allowInherit === 'string' ? allowInherit : 'Category\'s']] : []).concat([['times', 'At set times'], ['every', 'Every few hours'], ['off', 'Off']]);
  return `<div class="sched" data-mode="${mode}">
    <div class="seg">${opts.map(([k, l]) => `<button type="button" class="${mode === k ? 'on' : ''}" data-act="sched-mode" data-m="${k}">${l}</button>`).join('')}</div>
    <div class="sched-times" ${mode === 'times' ? '' : 'hidden'} style="margin-top:10px">
      <div class="times">${times.map((t) => timeInput(t)).join('')}</div>
      <button type="button" class="btn sm" data-act="time-add" style="margin-top:6px">+ Add a time</button></div>
    <div class="sched-every" ${mode === 'every' ? '' : 'hidden'} style="margin-top:10px">
      <div class="row"><label class="field grow"><span>Every (hours)</span><input type="number" name="every" min="0.5" max="12" step="0.5" value="${every.every}"></label>
      <label class="field grow"><span>From</span><input type="time" name="from" value="${esc(every.from)}"></label>
      <label class="field grow"><span>Until</span><input type="time" name="to" value="${esc(every.to)}"></label></div></div>
    ${mode === 'inherit' ? '' : ''}</div>`;
}
function timeInput(t) { return `<div class="row" style="margin-bottom:6px"><input type="time" value="${esc(t)}" data-time><button type="button" class="icon-btn" data-act="time-del" aria-label="Remove">✕</button></div>`; }
function readSched(form) {
  const s = $('.sched', form);
  const mode = s.dataset.mode;
  if (mode === 'inherit') return null;
  if (mode === 'times') return { mode, times: $$('[data-time]', s).map((i) => i.value).filter(Boolean) };
  if (mode === 'every') return { mode, every: parseFloat($('[name=every]', s).value) || 3, from: $('[name=from]', s).value || '09:00', to: $('[name=to]', s).value || '20:00' };
  return { mode: 'off' };
}

function goalSheet(g, catId) {
  const isNew = !g;
  g = g || { title: '', why: '', category_id: catId || (activeCats()[0] || {}).id, cadence: 'daily', days: 127, target: 1, points: 10, reminder: null };
  sheet(`<h2>${isNew ? 'New goal' : 'Edit goal'}</h2>
    <form data-form="goal" data-id="${g.id || ''}">
      <label class="field"><span>Goal</span><input type="text" name="title" value="${esc(g.title)}" required maxlength="120" placeholder="e.g. Work out 30 minutes"></label>
      <label class="field"><span>Category</span><select name="category_id">${topCats().map((c) => [c, ...subsOf(c.id)].map((x) => `<option value="${x.id}" ${x.id === g.category_id ? 'selected' : ''}>${x.parent_id ? '\u00a0\u00a0\u00a0↳ ' : ''}${esc(x.emoji)} ${esc(x.name)}</option>`).join('')).join('')}</select></label>
      <label class="field"><span>How often</span></label>
      <div class="seg" data-cadence="${g.cadence}" style="margin-top:-8px">${CADENCES.map(([k, l]) => `<button type="button" class="${g.cadence === k ? 'on' : ''}" data-act="cadence" data-c="${k}">${l}</button>`).join('')}</div>
      <div class="days-row" ${g.cadence === 'days' ? '' : 'hidden'} style="margin-top:12px"><div class="daypick">${DAYS.map((d, i) => `<button type="button" class="${g.days & (1 << i) ? 'on' : ''}" data-act="day" data-i="${i}">${d}</button>`).join('')}</div></div>
      <div class="target-row times-row" ${PER[g.cadence] ? '' : 'hidden'}><input type="number" name="target" min="1" max="365" value="${g.target}" inputmode="numeric" aria-label="How many times"><span>times a <b class="per">${PER[g.cadence] || 'day'}</b><i class="any">${['weekly', 'monthly', 'annual'].includes(g.cadence) ? ', any days you like' : ''}</i></span></div>
      <div class="row" style="margin-top:12px"><label class="field grow"><span>XP each time</span><input type="number" name="points" min="1" max="5000" value="${g.points}"></label></div>
      <label class="field"><span>Why it matters (shown at check-in)</span><input type="text" name="why" value="${esc(g.why)}" maxlength="300" placeholder="Optional"></label>
      <label class="field"><span>Check-in notifications</span></label>
      <div style="margin-top:-8px">${schedEditor(g.reminder, true)}</div>
      <p class="small muted inherit-note">"Category's" uses the check-in times set on the category.</p>
      <p class="err"></p>
      <div class="actions">${isNew ? '<button type="button" class="btn" data-close>Cancel</button>' : `<button type="button" class="btn danger" data-act="goal-delete" data-id="${g.id}">Remove</button>`}<button class="btn primary">${isNew ? 'Add goal' : 'Save'}</button></div>
    </form>`);
}

const EMOJIS = ['💪', '🧠', '💛', '🙏', '🔥', '💰', '🏃', '📚', '🥗', '😴', '👨‍👩‍👧‍👦', '🎨', '🎸', '🏡', '🧘', '❤️', '🌱', '⭐'];
function catSheet(c, parentId = null) {
  const isNew = !c;
  if (!c && parentId) { const p = cat(parentId); c = { name: '', emoji: '⭐', color: p.color, parent_id: parentId, reminder: null }; }
  c = c || { name: '', emoji: '⭐', color: '#38bdf8', parent_id: null, reminder: { mode: 'times', times: ['19:00'] } };
  const hasSubs = !isNew && subsOf(c.id).length > 0;
  const parentSel = hasSubs ? '' : `<label class="field"><span>Part of</span><select name="parent_id"><option value="">Nothing, it's a main category</option>${topCats().filter((x) => x.id !== c.id).map((x) => `<option value="${x.id}" ${x.id === c.parent_id ? 'selected' : ''}>${esc(x.emoji)} ${esc(x.name)}</option>`).join('')}</select></label>`;
  const feeds = isNew ? '' : S.heroes.filter((h) => h.mix.some((m) => m.category_id === c.id)).map((h) => `${heroIcon(h)} ${h.mix.find((m) => m.category_id === c.id).pct}%`).join(' · ');
  sheet(`<h2>${isNew ? 'New category' : 'Edit category'}</h2>
    <form data-form="cat" data-id="${c.id || ''}">
      <div class="row"><label class="field" style="width:84px"><span>Icon</span><input type="text" name="emoji" value="${esc(c.emoji)}" maxlength="8" style="text-align:center;font-size:24px"></label>
      <label class="field grow"><span>Name</span><input type="text" name="name" value="${esc(c.name)}" required maxlength="40" placeholder="e.g. Family"></label>
      <label class="field"><span>Color</span><input type="color" name="color" value="${esc(c.color)}"></label></div>
      <div class="row wrap" style="gap:6px;margin:-4px 0 14px">${EMOJIS.map((e) => `<button type="button" class="icon-btn" data-act="emoji" data-e="${e}">${e}</button>`).join('')}</div>
      ${parentSel}
      ${c.parent_id ? '<p class="small muted" style="margin-top:-6px">Its XP counts toward the main category, so every hero that main category feeds grows too.</p>' : ''}
      <label class="field"><span>Check-in notifications for its goals</span></label>
      <div style="margin-top:-8px">${schedEditor(c.parent_id ? (c.reminder || null) : (c.reminder || { mode: 'off' }), c.parent_id ? 'Main category\'s' : false)}</div>
      <p class="small muted">Goals in this category use this unless you give a goal its own times. Several goals due at once come as one notification.</p>
      ${feeds ? `<p class="small muted">Feeds: ${feeds}. Change that on each hero's page.</p>` : isNew && !c.parent_id ? '<p class="small muted">After you add it, give it a share in your heroes (Heroes › a hero › Tune the mix).</p>' : ''}
      <p class="err"></p>
      <div class="actions">${isNew ? '<button type="button" class="btn" data-close>Cancel</button>' : `<button type="button" class="btn danger" data-act="cat-archive" data-id="${c.id}">Archive</button>`}<button class="btn primary">${isNew ? 'Add category' : 'Save'}</button></div>
    </form>`);
}

// ---------- Progress ----------
function renderProgress() {
  const weeks = 15;
  const end = new Date(S.today + 'T12:00:00');
  const start = new Date(end);
  start.setDate(start.getDate() - (weeks - 1) * 7 - end.getDay());
  let cells = '';
  let max = 1;
  for (const d of Object.values(S.history)) max = Math.max(max, Object.values(d).reduce((s, x) => s + x.n, 0));
  let weekXp = 0;
  for (let d = new Date(start); d <= end; d.setDate(d.getDate() + 1)) {
    const key = d.toISOString().slice(0, 10);
    const day = S.history[key] || {};
    const n = Object.values(day).reduce((s, x) => s + x.n, 0);
    const a = n ? 0.25 + 0.75 * (n / max) : 0;
    cells += `<i title="${key}: ${n}" style="${n ? `background:rgba(255,201,77,${a.toFixed(2)})` : ''}"></i>`;
  }
  for (const c of S.categories) if (!c.parent_id) weekXp += c.week_xp;
  const catRows = topCats().map((c) => {
    const feeds = S.heroes.filter((h) => h.mix.some((m) => m.category_id === c.id)).map((h) => heroIcon(h)).join(' ');
    return `<div class="cat-meter" style="--c1:${esc(c.color)};--c2:${esc(c.color)}"><span class="e">${esc(c.emoji)}</span>
      <div><div class="row between"><b>${esc(c.name)}</b><span class="small muted">${trend(c.status, c.status_week_ago)}</span></div>
      <div class="bar" style="margin-top:6px"><i style="width:0" data-w="${pct(c.status)}%"></i></div>
      <div class="small muted" style="margin-top:4px">${c.recent !== null ? `Hit ${pct(c.recent)}% of goals this week · ` : ''}+${c.week_xp} XP · feeds ${feeds || 'no heroes yet'}</div>
      ${subsOf(c.id).map((x) => `<div class="sub-meter"><span>${esc(x.emoji)} ${esc(x.name)}</span><div class="bar thin grow"><i style="width:0" data-w="${pct(x.status)}%"></i></div><span>${pct(x.status)}%</span></div>`).join('')}</div>
      <span class="lv">${pct(c.status)}%</span></div>`;
  }).join('');
  const streaks = S.goals.filter((g) => g.streak > 0).sort((a, b) => b.streak - a.streak).slice(0, 5);
  app.innerHTML = `<div class="top"><div><h1>Progress</h1><div class="sub">The long game, one check at a time.</div></div></div>
    <div class="stat-strip" style="margin-top:0">
      <div class="stat"><b>${S.total_xp.toLocaleString()}</b><span>Total XP</span></div>
      <div class="stat"><b>${weekXp.toLocaleString()}</b><span>XP · 7 days</span></div>
      <div class="stat"><b>${Math.max(0, ...S.goals.map((g) => g.streak))}🔥</b><span>Best streak</span></div>
    </div>
    <div class="section"><h2>Last ${weeks} weeks</h2></div>
    <div class="card"><div class="heat">${cells}</div></div>
    <div class="section"><h2>Category status</h2><span class="small muted">Last 3 months</span></div>
    <div class="card">${catRows}</div>
    ${streaks.length ? `<div class="section"><h2>Hot streaks</h2></div><div class="card">${streaks.map((g) => `<div class="list-item"><span>${esc(cat(g.category_id).emoji)}</span><div class="grow">${esc(g.title)}</div><b class="streak">🔥 ${g.streak}</b></div>`).join('')}</div>` : ''}`;
  animateRings();
}

// ---------- Settings ----------
function isIOS() { return /iphone|ipad|ipod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1); }
let installEvt = null;
window.addEventListener('beforeinstallprompt', (e) => { installEvt = e; }); // no preventDefault, so Chrome can show its own install banner too
window.addEventListener('appinstalled', () => { installEvt = null; toast('Goal Hero is on your home screen'); });
function installBanner() {
  if (isStandalone()) return '';
  try { if (localStorage.getItem('gh-install-hide') === S.today) return ''; } catch (e) { /* ignore */ }
  return `<div class="install-banner"><span style="font-size:26px">📲</span><div class="grow"><b>Get the Goal Hero app</b><div class="small muted">One tap from your home screen, with check-in alerts.</div></div><button class="btn sm primary" data-act="install">Install</button><button class="icon-btn" data-act="install-hide" aria-label="Not now">✕</button></div>`;
}
async function installApp() {
  if (installEvt) {
    installEvt.prompt();
    try { await installEvt.userChoice; } catch (e) { /* ignore */ }
    installEvt = null;
    return;
  }
  const ios = isIOS();
  const safari = ios && !/crios|fxios|edgios/i.test(navigator.userAgent);
  sheet(`<h2>📲 Install Goal Hero</h2>
    ${ios ? (safari ? `<ol class="steps">
        <li>Tap the <b>Share</b> button <span class="kbd">⎋</span> at the bottom of Safari.</li>
        <li>Scroll down and tap <b>Add to Home Screen</b>.</li>
        <li>Tap <b>Add</b>. Then open <b>Goal Hero</b> from your home screen.</li></ol>`
      : `<p>On iPhone, apps install from <b>Safari</b>. Open <b>${esc(location.host + location.pathname)}</b> in Safari, then tap Share › <b>Add to Home Screen</b>.</p>`)
    : `<ol class="steps">
        <li>In Chrome, tap the <b>⋮</b> menu at the top right.</li>
        <li>Tap <b>Install app</b> (or <b>Add to Home screen</b>).</li>
        <li>Open <b>Goal Hero</b> from your home screen or app drawer.</li></ol>
      <p class="small muted">On a computer, look for the install icon at the right end of the address bar.</p>`}
    <p class="small muted">It runs like any other app: its own icon, full screen, and check-in notifications. Your sign-in carries over.</p>
    <button class="btn primary block" data-close>Got it</button>`);
}

function isStandalone() { return window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true; }
function pushSupported() { return 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window; }

function tzOptions(cur) {
  let zones = [];
  try { zones = Intl.supportedValuesOf('timeZone'); } catch (e) { zones = ['America/New_York', 'America/Chicago', 'America/Denver', 'America/Phoenix', 'America/Los_Angeles', 'America/Anchorage', 'Pacific/Honolulu']; }
  if (!zones.includes(cur)) zones.unshift(cur);
  return zones.map((z) => `<option ${z === cur ? 'selected' : ''}>${esc(z)}</option>`).join('');
}

function renderSettings() {
  const u = S.user;
  let pushHtml;
  if (!pushSupported()) {
    pushHtml = isIOS() && !isStandalone()
      ? `<div class="note">On iPhone, notifications only work from the installed app. Tap <b>Share</b> <span style="font-size:17px">⎋</span> then <b>Add to Home Screen</b>, open Goal Hero from your home screen, and come back here.</div>`
      : `<div class="note bad">This browser can't receive push notifications.</div>`;
  } else {
    const perm = Notification.permission;
    pushHtml = `<p class="small muted" style="margin-top:0">${S.push.devices ? `Check-ins go to ${S.push.devices} device${S.push.devices > 1 ? 's' : ''}.` : 'No devices are getting check-ins yet.'} ${perm === 'denied' ? '<br><b style="color:#ff8da1">Notifications are blocked for this app in your phone settings.</b>' : ''}</p>
      <div class="row wrap"><button class="btn primary" data-act="push-on">🔔 ${perm === 'granted' ? 'Re-connect this device' : 'Turn on check-ins here'}</button><button class="btn" data-act="push-test">Send a test</button></div>`;
  }
  const lastRun = S.push.last_run ? Math.round((Date.now() / 1000 - S.push.last_run) / 60) : null;
  app.innerHTML = `<div class="top"><div><h1>Settings</h1><div class="sub">Signed in as <b>${esc(u.username)}</b></div></div></div>
    ${isStandalone() ? '' : `<div class="section"><h2>Put it on your phone</h2></div>
    <div class="card small"><p style="margin-top:0">Install Goal Hero as an app on your phone or computer. It gets its own icon and check-in alerts.</p><button class="btn primary block" data-act="install">📲 Install the app</button></div>`}
    <div class="section"><h2>Notifications</h2></div>
    <div class="card">${pushHtml}
      <p class="small muted" style="margin-bottom:0">Check-in times are set on each category or goal (Goals › Categories &amp; check-ins). ${lastRun !== null ? `Check-ins last ran ${lastRun < 1 ? 'just now' : `${lastRun} min ago`}.` : ''}</p></div>
    ${u.is_owner ? `<div class="section"><h2>Family</h2></div><div class="card" id="family"><p class="muted small" style="margin:0">Loading…</p></div>` : ''}
    <div class="section"><h2>Profile</h2></div>
    <form class="card" data-form="settings">
      <label class="field"><span>Your name</span><input type="text" name="name" value="${esc(u.name)}" maxlength="40"></label>
      <label class="field"><span>Username (to sign in)</span><input type="text" name="username" value="${esc(u.username)}" maxlength="32" autocapitalize="none" autocomplete="username"></label>
      <label class="field"><span>Time zone</span><select name="tz">${tzOptions(u.tz)}</select></label>
      <label class="field"><span>Hero versions</span><select name="gender"><option value="male"${u.gender!=='female'?' selected':''}>His (Indiana Jones, 007, Prince Charming)</option><option value="female"${u.gender==='female'?' selected':''}>Hers (Lara Croft, Black Widow, Cinderella)</option></select></label>
      <div class="row"><label class="field grow"><span>Quiet from</span><input type="time" name="quiet_from" value="${esc(u.quiet_from)}"></label><label class="field grow"><span>Quiet until</span><input type="time" name="quiet_to" value="${esc(u.quiet_to)}"></label></div>
      <p class="small muted" style="margin-top:-6px">No check-ins during quiet hours.</p>
      <p class="err"></p><button class="btn primary block">Save profile</button></form>
    <details class="card tune" style="margin-top:12px"><summary><b>🔑 Change password</b></summary>
    <form data-form="password" style="margin-top:12px">
      <input type="text" name="username" value="${esc(u.username)}" autocomplete="username" hidden>
      <label class="field"><span>Current password</span><input type="password" name="current" autocomplete="current-password" required></label>
      <label class="field"><span>New password (8+ characters)</span><input type="password" name="new" autocomplete="new-password" required minlength="8"></label>
      <p class="err"></p><button class="btn block">Change password</button></form></details>
    <button class="btn danger block" style="margin-top:22px" data-act="logout">Sign out</button>
    <p class="small muted center" style="margin-top:18px">Goal Hero · made for the Bitton family</p>`;
  if (u.is_owner) loadFamily();
}

async function loadFamily() {
  const box = $('#family');
  if (!box) return;
  try {
    const { members } = await api('members');
    box.innerHTML = members.map((m) => `<div class="list-item"><span style="font-size:22px">${m.is_owner ? '👑' : '🦸'}</span>
      <div class="grow"><b>${esc(m.name || m.username)}</b><div class="small muted">${m.joined ? `@${esc(m.username)} · ${m.level_xp.toLocaleString()} XP` : 'Invited, hasn\'t joined yet'}</div></div>
      ${m.is_owner ? '' : `<button class="btn sm" data-act="member-link" data-id="${m.id}">${m.joined ? 'Reset link' : 'Invite link'}</button><button class="icon-btn" data-act="member-remove" data-id="${m.id}" data-name="${esc(m.name)}" aria-label="Remove">✕</button>`}</div>`).join('')
      + `<p class="small muted">Everyone gets their own login, goals, categories and heroes. Nobody sees anyone else's.</p><button class="btn block" data-act="member-invite">+ Invite family</button>`;
  } catch (e) { box.innerHTML = `<p class="err">${esc(e.message)}</p>`; }
}

function shareLink(token, kind, name) {
  const url = new URL(`#/join/${token}`, location.href.split('#')[0]).href;
  const msg = kind === 'reset' ? `Here's a link to reset your Goal Hero password: ${url}` : `${name ? name + ', y' : 'Y'}ou're invited to Goal Hero! Pick your heroes and set your password here: ${url}`;
  sheet(`<h2>${kind === 'reset' ? 'Reset link' : 'Invite link'}</h2>
    <p class="muted">Send this to ${esc(name || 'them')}. It works once${kind === 'reset' ? ' and expires in 2 days' : ' and expires in 14 days'}.</p>
    <div class="copy-box"><input type="text" readonly value="${esc(url)}" id="share-url"><button class="btn sm" data-act="copy">Copy</button></div>
    <div class="actions">${navigator.share ? `<button class="btn primary" data-act="share" data-msg="${esc(msg)}">Share…</button>` : ''}<button class="btn" data-close>Done</button></div>`);
}

// ---------- Push ----------
function b64u(s) {
  const pad = '='.repeat((4 - (s.length % 4)) % 4);
  const raw = atob((s + pad).replace(/-/g, '+').replace(/_/g, '/'));
  return Uint8Array.from(raw, (c) => c.charCodeAt(0));
}
function deviceName() {
  const ua = navigator.userAgent;
  if (/iphone/i.test(ua)) return 'iPhone';
  if (/ipad/i.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1)) return 'iPad';
  if (/android/i.test(ua)) return 'Android';
  if (/mac/i.test(ua)) return 'Mac';
  if (/windows/i.test(ua)) return 'Windows';
  return 'Browser';
}
async function subscribe() {
  const reg = await navigator.serviceWorker.ready;
  const key = b64u(S.push.public_key);
  let sub = await reg.pushManager.getSubscription();
  if (sub) {
    // A subscription made with an older key can't be reused.
    const old = sub.options && sub.options.applicationServerKey ? new Uint8Array(sub.options.applicationServerKey) : null;
    if (old && (old.length !== key.length || old.some((b, i) => b !== key[i]))) { await sub.unsubscribe(); sub = null; }
  }
  if (!sub) sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key });
  const j = sub.toJSON();
  const r = await api('push_subscribe', { endpoint: j.endpoint, keys: j.keys, device: deviceName() });
  S.push.devices = r.devices;
}
async function enablePush() {
  if (!pushSupported()) return toast('Install the app to your home screen first.');
  const perm = await Notification.requestPermission();
  if (perm !== 'granted') return toast('Notifications are off. Allow them in your phone settings for Goal Hero.');
  try { await subscribe(); toast('🔔 Check-ins are on for this device'); renderSettings(); }
  catch (e) { toast('Could not turn on notifications: ' + e.message); }
}
async function syncPush() {
  if (!pushSupported() || Notification.permission !== 'granted') return;
  try { await subscribe(); } catch (e) { /* try again next time */ }
}

// ---------- Sign in, invites, first run ----------
function renderLogin() {
  app.innerHTML = `<div class="auth fade-in"><img class="logo" src="icons/icon-192.png" alt="">
    <h1>Goal Hero</h1><p class="tag">Level up the heroes in you.</p>
    <form class="card" data-form="login">
      <label class="field"><span>Username</span><input type="text" name="username" autocomplete="username" autocapitalize="none" required></label>
      <label class="field"><span>Password</span><input type="password" name="password" autocomplete="current-password" required></label>
      <p class="err"></p><button class="btn primary block">Sign in</button></form>
    <div class="card center" style="margin-top:14px"><b>New here?</b><p class="small muted" style="margin:4px 0 10px">If someone gave you a team code, you can sign up with it.</p><a class="btn block" href="#/team-join/">Sign up with a team code</a></div>
    ${isStandalone() ? '' : '<button class="btn ghost block" style="margin-top:6px" data-act="install">📲 Install the app</button>'}</div>`;
}

let joinPicks = [];
let joinInfo = null;
async function renderJoin(token) {
  tabs.hidden = true;
  app.innerHTML = `<div class="boot"><div class="boot-ring"></div></div>`;
  let info;
  try { info = await api('invite_info', { token }); }
  catch (e) {
    app.innerHTML = `<div class="auth"><h1>Goal Hero</h1><div class="note bad" style="margin-top:18px">${esc(e.message)}</div><a class="btn block" style="margin-top:12px" href="#/">Go to sign in</a></div>`;
    return;
  }
  CATALOG = info.catalog;
  joinInfo = info;
  if (info.kind === 'reset') {
    app.innerHTML = `<div class="auth fade-in"><img class="logo" src="icons/icon-192.png" alt=""><h1>New password</h1><p class="tag">For ${esc(info.name || info.username)} (@${esc(info.username)})</p>
      <form class="card" data-form="join" data-token="${esc(token)}" data-kind="reset">
        <input type="text" name="username" value="${esc(info.username)}" autocomplete="username" hidden>
        <label class="field"><span>New password (8+ characters)</span><input type="password" name="password" autocomplete="new-password" required minlength="8"></label>
        <p class="err"></p><button class="btn primary block">Save and sign in</button></form></div>`;
    return;
  }
  joinPicks = ['indy', 'bond', 'santa', 'jesus', 'connection', 'disney'].slice(0, 0);
  app.innerHTML = `<div class="auth fade-in" style="max-width:560px"><img class="logo" src="icons/icon-192.png" alt=""><h1>Welcome, ${esc(info.name)}!</h1>
    <p class="tag">You've been invited to Goal Hero. Pick the heroes you want to level up.</p>
    <form data-form="join" data-token="${esc(token)}" data-kind="invite">
      <div class="section" style="margin-top:0"><h2>1. Choose your heroes</h2><span class="small muted" id="pick-count">Pick up to 8</span></div>
      <div class="seg" style="margin-bottom:12px"><button type="button" class="on" data-act="join-gender" data-g="male">His versions</button><button type="button" data-act="join-gender" data-g="female">Her versions</button></div>
      <input type="hidden" name="gender" value="male">
      <div id="join-gallery">${gallerySheet(true, joinPicks)}</div>
      <div class="section"><h2>2. Your login</h2></div>
      <div class="card">
        <label class="field"><span>Your name</span><input type="text" name="name" value="${esc(info.name)}" maxlength="40"></label>
        <label class="field"><span>Username</span><input type="text" name="username" autocomplete="username" autocapitalize="none" required maxlength="32" placeholder="e.g. ${esc((info.name || 'hero').toLowerCase().replace(/[^a-z0-9]/g, ''))}"></label>
        <label class="field"><span>Password (8+ characters)</span><input type="password" name="password" autocomplete="new-password" required minlength="8"></label>
        <p class="err"></p><button class="btn primary block">Let's go</button></div>
    </form></div>`;
}

async function joinTeamFromLink(code) {
  try {
    const r = await api('team_join', { code });
    TEAMS = r.teams;
    toast(`You joined ${(teamById(r.id) || { name: 'the team' }).name}!`);
  } catch (e) { toast(e.message); }
  location.hash = '#/team';
}
async function renderTeamSignup(code) {
  tabs.hidden = true;
  app.innerHTML = `<div class="boot"><div class="boot-ring"></div></div>`;
  let info;
  try { info = await api('team_info', { code }); }
  catch (e) { info = null; var bad = e.message; }
  if (!info) { try { info = await api('team_info', { code: '' }); } catch (e) { app.innerHTML = `<div class="auth"><div class="note bad">${esc(e.message)}</div></div>`; return; } }
  CATALOG = info.catalog;
  joinInfo = info;
  joinPicks = [];
  const t = info.team;
  app.innerHTML = `<div class="auth fade-in" style="max-width:560px"><img class="logo" src="icons/icon-192.png" alt="">
    <h1>${t ? `Join ${esc(t.emoji)} ${esc(t.name)}` : 'Join a team'}</h1>
    <p class="tag">${t ? `Make your Goal Hero account and you'll be on the team.` : 'Enter the team code you were given, pick your heroes and make your login.'}</p>
    ${bad ? `<div class="note bad" style="margin-bottom:12px">${esc(bad)}</div>` : ''}
    <form data-form="join" data-kind="team">
      <div class="card"><label class="field" style="margin:0"><span>Team code</span><input type="text" name="code" required maxlength="12" value="${esc(t ? t.code : code)}" autocapitalize="characters" autocomplete="off" placeholder="ABC123" style="text-transform:uppercase;letter-spacing:.2em;font-weight:800"></label></div>
      <div class="section"><h2>1. Choose your heroes</h2><span class="small muted" id="pick-count">Pick up to 8</span></div>
      <div class="seg" style="margin-bottom:12px"><button type="button" class="on" data-act="join-gender" data-g="male">His versions</button><button type="button" data-act="join-gender" data-g="female">Her versions</button></div>
      <input type="hidden" name="gender" value="male">
      <div id="join-gallery">${gallerySheet(true, joinPicks)}</div>
      <div class="section"><h2>2. Your login</h2></div>
      <div class="card">
        <label class="field"><span>Your name</span><input type="text" name="name" maxlength="40" required></label>
        <label class="field"><span>Username</span><input type="text" name="username" autocomplete="username" autocapitalize="none" required maxlength="32"></label>
        <label class="field"><span>Password (8+ characters)</span><input type="password" name="password" autocomplete="new-password" required minlength="8"></label>
        <p class="err"></p><button class="btn primary block">Join the team</button></div>
    </form>
    <p class="small muted center" style="margin-top:14px">Already have an account? <a href="#/">Sign in</a>, then go to Team › Join with a code.</p></div>`;
}

function renderFirstPassword() {
  app.innerHTML = `<div class="auth fade-in"><img class="logo" src="icons/icon-192.png" alt=""><h1>Make it yours</h1>
    <p class="tag">First, swap the starting password for one only you know.</p>
    <form class="card" data-form="password" data-first="1">
      <input type="text" name="username" value="${esc(S.user.username)}" autocomplete="username" hidden>
      ${lastPassword ? '' : '<label class="field"><span>Starting password</span><input type="password" name="current" autocomplete="current-password" required></label>'}
      <label class="field"><span>New password (8+ characters)</span><input type="password" name="new" autocomplete="new-password" required minlength="8"></label>
      <p class="err"></p><button class="btn primary block">Save password</button></form></div>`;
}

function renderWelcome() {
  let tz = S.user.tz;
  try { tz = Intl.DateTimeFormat().resolvedOptions().timeZone || tz; } catch (e) { /* keep */ }
  app.innerHTML = `<div class="auth fade-in" style="max-width:560px"><h1>Assemble your heroes</h1>
    <p class="tag">Each goal you hit raises your heroes' status. Stay consistent for 3 months to reach full hero, but miss too much and they slip.</p>
    <div class="hero-grid">${S.heroes.map(heroCard).join('')}</div>
    <p class="small muted center" style="margin:12px 0 20px">You can swap heroes, tune their mix or create your own any time.</p>
    <form class="card" data-form="welcome">
      <label class="field"><span>What should we call you?</span><input type="text" name="name" value="${esc(S.user.name)}" maxlength="40"></label>
      <label class="field"><span>Time zone</span><select name="tz">${tzOptions(tz)}</select></label>
      <label class="field"><span>Hero versions</span><select name="gender"><option value="male"${S.user.gender!=='female'?' selected':''}>His (Indiana Jones, 007, Prince Charming)</option><option value="female"${S.user.gender==='female'?' selected':''}>Hers (Lara Croft, Black Widow, Cinderella)</option></select></label>
      <p class="err"></p><button class="btn primary block">Start my adventure</button></form></div>`;
  animateRings();
}

// ---------- Sheets & toasts ----------
function sheet(html) {
  closeSheet();
  const bg = document.createElement('div');
  bg.className = 'sheet-bg';
  bg.innerHTML = `<div class="sheet" role="dialog" aria-modal="true"><div class="grab"></div>${html}</div>`;
  bg.addEventListener('click', (e) => { if (e.target === bg || e.target.closest('[data-close]')) closeSheet(); });
  $('#sheet-root').appendChild(bg);
  const first = $('input:not([type=hidden]):not([hidden]), select', bg);
  if (first && !('ontouchstart' in window)) first.focus();
}
function closeSheet() { $('#sheet-root').innerHTML = ''; }
function toast(msg, kind = '') {
  const t = document.createElement('div');
  t.className = 'toast ' + kind;
  t.textContent = msg;
  $('#toast-root').appendChild(t);
  setTimeout(() => { t.style.transition = 'opacity .4s'; t.style.opacity = '0'; }, kind === 'xp' ? 1800 : 3200);
  setTimeout(() => t.remove(), kind === 'xp' ? 2300 : 3700);
}

// ---------- Clicks ----------
const ACTS = {
  nav: (el) => { location.hash = el.dataset.to; },
  say: (el) => toast(el.dataset.msg),
  checkin: () => { location.hash = '#/checkin'; },
  tick: (el) => tick(+el.dataset.id),
  undo: async (el) => { closeSheet(); try { await api('undo', { goal_id: +el.dataset.id }); rerender(); } catch (e) { toast(e.message); } },
  'ci-close': () => closeCheckin(),
  'ci-yes': () => ciAnswer('yes'),
  'ci-no': () => ciStep('now'),
  'ci-later': () => ciStep('later'),
  'ci-answer': (el) => ciAnswer(el.dataset.a, el.dataset.h !== undefined ? parseFloat(el.dataset.h) : undefined),
  'ci-next': () => { CI.i++; ciStep('quote'); },
  'ci-done-now': () => ciAnswer('yes'),
  'hero-add': () => sheet(`<h2>Add a hero</h2><p class="muted" style="margin-top:-6px">Each comes with its own ranks and a starting mix you can tune.</p>${gallerySheet()}<button class="btn block" style="margin-top:14px" data-act="hero-custom">✨ Create your own hero</button>`),
  'hero-custom': () => heroEditSheet(null),
  'hero-edit': (el) => heroEditSheet(S.heroes.find((h) => h.id === +el.dataset.id)),
  'gal-add': async (el) => {
    closeSheet();
    try { const r = await api('hero_add', { preset: el.dataset.k }); toast(`${CATALOG[el.dataset.k].name} joined your team`); location.hash = `#/hero/${r.id}`; } catch (e) { toast(e.message); }
  },
  'gal-toggle': (el) => {
    const k = el.dataset.k;
    if (joinPicks.includes(k)) joinPicks = joinPicks.filter((x) => x !== k);
    else if (joinPicks.length < 8) joinPicks.push(k);
    else return toast('Up to 8 heroes to start. You can add more later.');
    el.classList.toggle('on', joinPicks.includes(k));
    $('#pick-count').textContent = `${joinPicks.length} of 8 picked`;
  },
  'join-gender': (el) => {
    const g = el.dataset.g;
    CATALOG = g === 'female' && joinInfo.catalog_f ? joinInfo.catalog_f : joinInfo.catalog;
    el.parentElement.querySelectorAll('button').forEach((b) => b.classList.toggle('on', b === el));
    $('input[name=gender]', el.closest('form')).value = g;
    $('#join-gallery').innerHTML = gallerySheet(true, joinPicks);
    applyIconSet(g);
  },
  'hero-remove': (el) => sheet(`<h2>Retire this hero?</h2><p class="muted">Its meter goes away. Your XP stays in your categories, so you can bring the hero back later at the same level.</p>
    <div class="actions"><button class="btn" data-close>Keep</button><button class="btn danger" data-act="hero-remove-yes" data-id="${el.dataset.id}">Retire</button></div>`),
  'hero-remove-yes': async (el) => { closeSheet(); try { await api('hero_remove', { id: +el.dataset.id }); location.hash = '#/heroes'; } catch (e) { toast(e.message); } },
  'team-new': () => sheet(`<h2>Create a team</h2><form data-form="team-new">
      <div class="row" style="gap:10px"><label class="field" style="width:74px"><span>Icon</span><input type="text" name="emoji" value="🛡️" maxlength="4" style="text-align:center"></label>
      <label class="field grow"><span>Team name</span><input type="text" name="name" required maxlength="40" placeholder="e.g. The Bittons"></label></div>
      <p class="small muted">You'll get a code to share. Anyone with the app who enters it joins the team.</p>
      <p class="err"></p><div class="actions"><button type="button" class="btn" data-close>Cancel</button><button class="btn primary">Create team</button></div></form>`),
  'team-join': () => sheet(`<h2>Join a team</h2><form data-form="team-join">
      <label class="field"><span>Team code</span><input type="text" name="code" required maxlength="12" autocapitalize="characters" autocomplete="off" placeholder="ABC123" style="text-transform:uppercase;letter-spacing:.2em;font-weight:800"></label>
      <p class="small muted">Teammates will see the categories you share (${esc(shareSummary().toLowerCase())}). You can change that any time.</p>
      <p class="err"></p><div class="actions"><button type="button" class="btn" data-close>Cancel</button><button class="btn primary">Join</button></div></form>`),
  'team-invite': async (el) => {
    const t = teamById(+el.dataset.id);
    const url = location.origin + location.pathname;
    const text = `Join my team "${t.name}" on Goal Hero: ${url}#/team-join/${t.code} (team code ${t.code})`;
    if (navigator.share) { try { await navigator.share({ title: 'Join my Goal Hero team', text }); return; } catch (e) { if (e.name === 'AbortError') return; } }
    try { await navigator.clipboard.writeText(text); toast('Invite copied. Paste it in a text.'); } catch (e) { toast(`Team code: ${t.code}`); }
  },
  'team-menu': (el) => {
    const t = teamById(+el.dataset.id);
    sheet(`<h2>${esc(t.emoji)} ${esc(t.name)}</h2>
      ${t.mine ? `<form data-form="team-rename" data-id="${t.id}"><div class="row" style="gap:10px"><label class="field" style="width:74px"><span>Icon</span><input type="text" name="emoji" value="${esc(t.emoji)}" maxlength="4" style="text-align:center"></label>
      <label class="field grow"><span>Team name</span><input type="text" name="name" value="${esc(t.name)}" required maxlength="40"></label></div><p class="err"></p><button class="btn primary block">Save</button></form>` : ''}
      <button class="btn danger block" style="margin-top:12px" data-act="team-leave" data-id="${t.id}">Leave team</button>
      <p class="small muted center">${t.members.length === 1 ? "You're the last one, so leaving deletes the team." : 'You can rejoin later with the code.'}</p>`);
  },
  'team-goal-new': (el) => sheet(`<h2>New team goal</h2>${teamGoalForm(null, +el.dataset.team)}`),
  'team-goal-log': async (el) => {
    const g = teamGoalById(+el.dataset.id);
    try { await teamGoalCall('team_goal_log', { id: +el.dataset.id }, g && g.count + 1 === g.target ? `🎉 Team goal reached: ${g.title}` : '+1 for the team'); } catch (e) { toast(e.message); }
  },
  'team-goal-menu': (el) => {
    const g = teamGoalById(+el.dataset.id);
    if (!g) return;
    sheet(`<h2>${esc(g.emoji)} ${esc(g.title)}</h2>
      <p class="muted" style="margin-top:0">${g.count} of ${g.target} ${TEAM_CAD[g.cadence]}${g.by.length ? ': ' + g.by.map((b) => `${esc(b.me ? 'you' : b.name)} ${b.count}`).join(', ') : ''}.</p>
      ${g.mine_today ? `<button class="btn block" data-act="team-goal-undo" data-id="${g.id}">Undo my last +1 today</button>` : ''}
      <div class="section"><h2>Edit</h2></div>${teamGoalForm(g)}
      <button class="btn danger block" style="margin-top:12px" data-act="team-goal-remove" data-id="${g.id}">Remove team goal</button>`);
  },
  'team-goal-undo': async (el) => { closeSheet(); try { await teamGoalCall('team_goal_log', { id: +el.dataset.id, delta: -1 }, 'Took back your last +1'); } catch (e) { toast(e.message); } },
  'team-goal-remove': async (el) => { closeSheet(); try { await teamGoalCall('team_goal_remove', { id: +el.dataset.id }, 'Team goal removed'); } catch (e) { toast(e.message); } },
  'team-leave': async (el) => {
    closeSheet();
    try { TEAMS = (await api('team_leave', { id: +el.dataset.id })).teams; toast('You left the team'); renderTeams(); } catch (e) { toast(e.message); }
  },
  'share-cat': async (el) => {
    const c = cat(+el.dataset.id);
    try { setState((await api('share_category', { id: c.id, shared: !c.shared })).state); TEAMS = null; renderSharing(); } catch (e) { toast(e.message); }
  },
  'share-goal': async (el) => {
    const g = goalById(+el.dataset.id);
    try { setState((await api('share_goal', { id: g.id, hidden: !g.hidden })).state); TEAMS = null; renderSharing(); } catch (e) { toast(e.message); }
  },
  'goal-menu': (el) => goalMenu(+el.dataset.id),
  'rec-day': async (el) => {
    const g = goalById(+el.dataset.id);
    const cur = +el.dataset.n;
    const cap = g.week ? g.target : Math.max(1, g.target);
    const next = cur >= cap ? 0 : cur + 1;
    el.classList.add('busy');
    try {
      const r = await api('goal_day', { goal_id: g.id, day: el.dataset.day, count: next });
      S = r.state; // quiet update: no level-up overlay while editing history
      $('#rec').innerHTML = recordGrid(goalById(g.id), r.days);
      rerenderBehindSheet();
    } catch (e) { toast(e.message); el.classList.remove('busy'); }
  },
  'goal-later': async (el) => {
    try { setState((await api('goal_later', { goal_id: +el.dataset.id, later: el.dataset.on === '1' })).state); closeSheet(); toast(el.dataset.on === '1' ? 'Hidden until Monday. It will be waiting for you.' : 'Back on your list'); rerender(); } catch (e) { toast(e.message); }
  },
  'goal-edit-from-menu': (el) => { closeSheet(); goalSheet(goalById(+el.dataset.id)); },
  install: () => installApp(),
  'install-hide': (el) => { try { localStorage.setItem('gh-install-hide', S.today); } catch (e) { /* ignore */ } el.closest('.install-banner').remove(); },
  'mix-even': (el) => {
    const box = el.closest('.mixer');
    const on = $$('[data-mixon]', box).filter((c) => c.checked);
    if (!on.length) return toast('Tick at least one category first.');
    const base = Math.floor(100 / on.length / 5) * 5;
    let left = 100 - base * on.length;
    on.forEach((c) => { const add = left >= 5 ? 5 : 0; left -= add; $(`[data-mix="${c.dataset.mixon}"]`, box).value = base + add; });
    if (left > 0) { const i = $(`[data-mix="${on[0].dataset.mixon}"]`, box); i.value = +i.value + left; }
    mixUpdate(box);
  },
  'mix-save': async (el) => {
    const box = $('.mixer', app);
    if (!mixUpdate(box)) return toast('The shares need to add up to 100%.');
    const mix = mixRead(box);
    try { await api('hero_mix', { id: +el.dataset.id, mix }); toast('Mix saved'); rerender(); } catch (e) { toast(e.message); }
  },
  'goal-new': (el) => goalSheet(null, el.dataset.cat ? +el.dataset.cat : null),
  'goal-edit': (el) => goalSheet(goalById(+el.dataset.id)),
  'goal-delete': async (el) => { closeSheet(); try { await api('goal_delete', { id: +el.dataset.id }); toast('Goal removed. Its XP stays.'); rerender(); } catch (e) { toast(e.message); } },
  starter: async (el) => {
    const cad = el.dataset.cad;
    try {
      await api('goal_save', { title: el.dataset.t, category_id: +el.dataset.cat, cadence: cad, target: +el.dataset.target, days: +el.dataset.days, points: POINTS[cad], reminder: null });
      toast('Goal added'); rerender();
    } catch (e) { toast(e.message); }
  },
  cadence: (el) => {
    const f = el.closest('form');
    const seg = el.parentElement;
    seg.dataset.cadence = el.dataset.c;
    $$('button', seg).forEach((b) => b.classList.toggle('on', b === el));
    $('.days-row', f).hidden = el.dataset.c !== 'days';
    $('.target-row', f).hidden = !PER[el.dataset.c];
    if (PER[el.dataset.c]) $('.per', f).textContent = PER[el.dataset.c];
    $('.any', f).textContent = ['weekly', 'monthly', 'annual'].includes(el.dataset.c) ? ', any days you like' : '';
    if (!f.dataset.id) $('[name=points]', f).value = POINTS[el.dataset.c];
  },
  day: (el) => el.classList.toggle('on'),
  'sched-mode': (el) => {
    const s = el.closest('.sched');
    s.dataset.mode = el.dataset.m;
    $$('.seg button', s).forEach((b) => b.classList.toggle('on', b === el));
    $('.sched-times', s).hidden = el.dataset.m !== 'times';
    $('.sched-every', s).hidden = el.dataset.m !== 'every';
  },
  'time-add': (el) => { const box = $('.times', el.closest('.sched-times')); box.insertAdjacentHTML('beforeend', timeInput('12:00')); },
  'time-del': (el) => el.parentElement.remove(),
  'cat-new': (el) => catSheet(null, el.dataset.parent ? +el.dataset.parent : null),
  'cat-edit': (el) => catSheet(cat(+el.dataset.id)),
  'cat-archive': async (el) => { closeSheet(); try { await api('category_archive', { id: +el.dataset.id }); toast('Category archived'); rerender(); } catch (e) { toast(e.message); } },
  'cat-restore': async (el) => { try { await api('category_archive', { id: +el.dataset.id, restore: 1 }); rerender(); } catch (e) { toast(e.message); } },
  emoji: (el) => { const f = el.closest('form'); $('[name=emoji]', f).value = el.dataset.e; if (f.elements.art && f.elements.art.value) ACTS['hero-ai-clear'](el); },
  async 'hero-ai'(el) {
    const f = el.closest('form');
    const d = Object.fromEntries(new FormData(f));
    if (!d.name.trim()) { $('.err', f).textContent = 'Give the hero a name first, so the AI knows what to draw.'; f.elements.name.focus(); return; }
    $('.err', f).textContent = '';
    const prev = $('.ai-prev', f);
    const note = $('.ai-note', f);
    const mixer = $('.mixer', f);
    const hero = f.dataset.id ? S.heroes.find((x) => x.id === +f.dataset.id) : null;
    const mix = mixer ? mixRead(mixer) : (hero ? hero.mix : []);
    const powers = mix.map((m) => (m.goal_id ? (S.goals.find((g) => g.id === m.goal_id) || {}).title : (cat(m.category_id) || {}).name)).filter(Boolean);
    el.disabled = true;
    prev.classList.add('busy');
    note.textContent = 'Drawing your icon. This takes about 30 seconds.';
    try {
      const r = await api('hero_ai_icon', { name: d.name, meter: d.meter, tagline: d.tagline, color: d.color, color2: d.color2, powers, again: !!f.elements.art.value });
      f.elements.art.value = r.svg;
      prev.innerHTML = artImg(r.svg);
      prev.classList.remove('empty');
      el.textContent = '✨ Try another';
      $('[data-act=hero-ai-clear]', f).hidden = false;
      note.textContent = 'Like it? Tap Save. Or try another.';
    } catch (e) {
      note.textContent = e.message;
    } finally {
      el.disabled = false;
      prev.classList.remove('busy');
    }
  },
  async 'hero-suggest'(el) {
    const f = el.closest('form');
    const d = Object.fromEntries(new FormData(f));
    const kind = el.dataset.kind;
    const mixer = $('.mixer', f);
    const hero = f.dataset.id ? S.heroes.find((x) => x.id === +f.dataset.id) : null;
    const mix = mixer ? mixRead(mixer) : (hero ? hero.mix : []);
    const powers = mix.map((m) => (m.goal_id ? (S.goals.find((g) => g.id === m.goal_id) || {}).title : (cat(m.category_id) || {}).name)).filter(Boolean);
    const label = el.textContent;
    el.disabled = true;
    el.textContent = '✨ Thinking…';
    $('.err', f).textContent = '';
    try {
      const r = await api('hero_ai_suggest', { kind, name: d.name, meter: d.meter, tagline: d.tagline, powers });
      if (kind === 'ranks') {
        f.elements.ranks.value = r.ranks.join('\n');
        toast('Ranks filled in. Edit any you like.');
      } else {
        const box = $('.ai-chips', f);
        box.innerHTML = r.names.map((n, i) => `<button type="button" class="ai-chip" data-act="hero-suggest-pick" data-i="${i}"><b>${esc(n.name)}</b><span>${esc(n.tagline)}</span></button>`).join('');
        box.dataset.names = JSON.stringify(r.names);
      }
      el.textContent = kind === 'ranks' ? '✨ Suggest again' : '✨ More ideas';
    } catch (e) {
      $('.err', f).textContent = e.message;
      el.textContent = label;
    } finally {
      el.disabled = false;
    }
  },
  'hero-suggest-pick'(el) {
    const f = el.closest('form');
    const n = JSON.parse(el.closest('.ai-chips').dataset.names)[+el.dataset.i];
    f.elements.name.value = n.name;
    if (n.meter) f.elements.meter.value = n.meter;
    if (n.tagline) f.elements.tagline.value = n.tagline;
    $$('.ai-chip', f).forEach((b) => b.classList.toggle('on', b === el));
  },
  'hero-ai-clear'(el) {
    const f = el.closest('form');
    f.elements.art.value = '';
    const prev = $('.ai-prev', f);
    prev.innerHTML = '✨';
    prev.classList.add('empty');
    $('[data-act=hero-ai]', f).textContent = '✨ Have AI create my icon';
    $('[data-act=hero-ai-clear]', f).hidden = true;
    $('.ai-note', f).textContent = "AI draws an original emblem from your hero's name, tagline and colors.";
  },
  'push-on': () => enablePush(),
  'push-test': async () => {
    try { const r = await api('push_test'); toast(r.sent ? `Test sent to ${r.sent} device${r.sent > 1 ? 's' : ''}` : r.error); } catch (e) { toast(e.message); }
  },
  logout: async () => { try { await api('logout'); } catch (e) { /* fine */ } S = null; location.hash = '#/'; render(); },
  'member-invite': () => sheet(`<h2>Invite family</h2><form data-form="invite"><label class="field"><span>Their name</span><input type="text" name="name" required maxlength="40" placeholder="e.g. Sarah"></label><p class="err"></p>
    <div class="actions"><button type="button" class="btn" data-close>Cancel</button><button class="btn primary">Make invite link</button></div></form>`),
  'member-link': async (el) => { try { const r = await api('member_link', { id: +el.dataset.id }); shareLink(r.token, r.kind, el.closest('.list-item').querySelector('b').textContent); } catch (e) { toast(e.message); } },
  'member-remove': (el) => sheet(`<h2>Remove ${esc(el.dataset.name)}?</h2><p class="muted">This deletes their account, goals and heroes for good.</p>
    <div class="actions"><button class="btn" data-close>Cancel</button><button class="btn danger" data-act="member-remove-yes" data-id="${el.dataset.id}">Remove</button></div>`),
  'member-remove-yes': async (el) => { closeSheet(); try { await api('member_remove', { id: +el.dataset.id }); loadFamily(); } catch (e) { toast(e.message); } },
  copy: () => { const i = $('#share-url'); i.select(); (navigator.clipboard ? navigator.clipboard.writeText(i.value) : Promise.reject()).then(() => toast('Copied'), () => document.execCommand('copy')); },
  share: (el) => navigator.share({ text: el.dataset.msg }).catch(() => {}),
};
document.addEventListener('click', (e) => {
  const el = e.target.closest('[data-act]');
  if (!el || el.disabled) return;
  e.preventDefault();
  const fn = ACTS[el.dataset.act];
  if (fn) fn(el, e);
});
document.addEventListener('input', (e) => {
  const r = e.target.closest('[data-mix]');
  if (r) mixUpdate(r.closest('.mixer'));
});
document.addEventListener('change', (e) => {
  const cb = e.target.closest('[data-mixon]');
  if (cb) mixToggle(cb);
});

// ---------- Forms ----------
const FORMS = {
  async login(f, d) {
    await api('login', d);
    lastPassword = d.password;
    await loadState();
    location.hash = '#/';
    render();
    syncPush();
  },
  async join(f, d) {
    if (f.dataset.kind === 'team') {
      if (!joinPicks.length) throw new Error('Pick at least one hero.');
      let tz = 'America/Denver';
      try { tz = Intl.DateTimeFormat().resolvedOptions().timeZone || tz; } catch (e) { /* keep */ }
      const r = await api('team_signup', { code: d.code, username: d.username, password: d.password, name: d.name, heroes: joinPicks, tz, gender: d.gender });
      toast(`Welcome to ${r.team}!`);
    } else if (f.dataset.kind === 'invite') {
      if (!joinPicks.length) throw new Error('Pick at least one hero.');
      let tz = 'America/Denver';
      try { tz = Intl.DateTimeFormat().resolvedOptions().timeZone || tz; } catch (e) { /* keep */ }
      await api('invite_accept', { token: f.dataset.token, username: d.username, password: d.password, name: d.name, heroes: joinPicks, tz, gender: d.gender });
    } else {
      await api('invite_accept', { token: f.dataset.token, password: d.password });
    }
    await loadState();
    location.hash = '#/';
    render();
  },
  async password(f, d) {
    await api('password', { current: d.current || lastPassword, new: d.new });
    lastPassword = '';
    toast('Password saved');
    if (f.dataset.first) { await loadState(); render(); } else f.reset();
  },
  async welcome(f, d) {
    await api('settings_save', { name: d.name, tz: d.tz, gender: d.gender });
    await loadState();
    render();
    setTimeout(() => sheet(`<h2>Turn on check-ins?</h2><p class="muted">Goal Hero checks in with a quote and asks how your goals are going. ${isIOS() && !isStandalone() ? 'On iPhone, first add this app to your Home Screen (Share › Add to Home Screen) and open it from there.' : ''}</p>
      <div class="actions"><button class="btn" data-close>Later</button>${pushSupported() ? '<button class="btn primary" data-act="push-on" data-close>Turn on</button>' : ''}</div>`), 400);
  },
  async settings(f, d) {
    await api('settings_save', d);
    toast('Saved');
    await loadState();
    renderSettings();
  },
  async goal(f, d) {
    const cad = $('[data-cadence]', f).dataset.cadence;
    let days = 0;
    $$('.daypick button', f).forEach((b, i) => { if (b.classList.contains('on')) days |= 1 << i; });
    await api('goal_save', { id: f.dataset.id ? +f.dataset.id : null, title: d.title, why: d.why, category_id: +d.category_id, cadence: cad, days: cad === 'days' ? days : 127, target: +d.target || 1, points: +d.points, reminder: readSched(f) });
    closeSheet();
    toast(f.dataset.id ? 'Goal saved' : 'Goal added. Go get it.');
    rerender();
  },
  async cat(f, d) {
    await api('category_save', { id: f.dataset.id ? +f.dataset.id : null, parent_id: d.parent_id ? +d.parent_id : null, name: d.name, emoji: d.emoji, color: d.color, reminder: readSched(f) });
    closeSheet();
    rerender();
  },
  async hero(f, d) {
    const payload = { evolve: !!(f.elements.evolve && f.elements.evolve.checked), id: f.dataset.id ? +f.dataset.id : null, name: d.name, meter: d.meter, emoji: d.emoji, color: d.color, color2: d.color2, tagline: d.tagline, ranks: d.ranks.split('\n'), art: d.art || '' };
    if (f.dataset.id) payload.mix = S.heroes.find((h) => h.id === +f.dataset.id).mix;
    else { if (!mixUpdate($('.mixer', f))) throw new Error('The shares need to add up to 100%.'); payload.mix = mixRead($('.mixer', f)); }
    const r = await api('hero_save', payload);
    closeSheet();
    location.hash = `#/hero/${r.id}`;
    rerender();
  },
  async 'team-new'(f, d) {
    const r = await api('team_create', { name: d.name, emoji: d.emoji });
    TEAMS = r.teams;
    closeSheet();
    toast('Team created. Tap Invite to bring people in.');
    renderTeams();
  },
  async 'team-join'(f, d) {
    const r = await api('team_join', { code: d.code });
    TEAMS = r.teams;
    closeSheet();
    toast(`You joined ${teamById(r.id).name}!`);
    renderTeams();
  },
  async 'team-goal'(f, d) {
    const payload = { title: d.title, emoji: d.emoji, cadence: d.cadence, target: +d.target };
    if (f.dataset.id) payload.id = +f.dataset.id; else payload.team_id = +f.dataset.team;
    await teamGoalCall('team_goal_save', payload, f.dataset.id ? 'Saved' : 'Team goal added');
    closeSheet();
  },
  async 'team-rename'(f, d) {
    TEAMS = (await api('team_rename', { id: +f.dataset.id, name: d.name, emoji: d.emoji })).teams;
    closeSheet();
    renderTeams();
  },
  async invite(f, d) {
    const r = await api('member_invite', d);
    closeSheet();
    loadFamily();
    shareLink(r.token, 'invite', d.name);
  },
};
document.addEventListener('submit', async (e) => {
  const f = e.target.closest('form[data-form]');
  if (!f) return;
  e.preventDefault();
  const err = $('.err', f);
  if (err) err.textContent = '';
  const btn = $('button:not([type=button])', f);
  if (btn) btn.disabled = true;
  const d = Object.fromEntries(new FormData(f).entries());
  try { await FORMS[f.dataset.form](f, d); }
  catch (ex) { if (err) err.textContent = ex.message; else toast(ex.message); }
  finally { if (btn && btn.isConnected) btn.disabled = false; }
});

boot();
})();
