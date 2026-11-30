/* Quiz library, WordPress version: keeps any number of quizzes on this WordPress site (the Dave Knottleys Quiz
   plugin), private to whoever saved them. Same interface (window.QuizLib) as the stand-alone Supabase version,
   so the pages don't need to know which one they're using.

   How it fits with the rest of the pages:
   - Every page still works on "the current quiz" kept in this browser (localStorage), exactly as before,
     so a quiz night keeps running even if the internet drops.
   - The library is where quizzes are kept between nights. Opening one copies it in as the current quiz;
     saving copies the current quiz out. The library quiz the current quiz came from is remembered
     (quizLibraryLink), and changes are saved back to it automatically every few seconds.
   - If the same quiz was changed elsewhere (another laptop, or the WordPress admin screens) since it was opened
     here, autosave stops instead of overwriting those changes, and the Start page says so.

   The pages are only served to signed-in users, and each is given window.DKQ (the API address, a security
   token and who's signed in) by the plugin. */
(function () {
  'use strict';
  const SKEY = 'quizScoringState', QKEY = 'quizQuestions', NKEY = 'quizStartNotes', CKEY = 'quizCartwall';
  const LINK = 'quizLibraryLink';
  const AUTOSAVE_MS = 4000;
  const DKQ = window.DKQ || null;
  const configured = !!(DKQ && DKQ.rest);

  const get = k => { try { return localStorage.getItem(k); } catch { return null; } };
  const set = (k, v) => { try { if (v === null || v === undefined) localStorage.removeItem(k); else localStorage.setItem(k, v); } catch {} };
  const parse = s => { try { return JSON.parse(s); } catch { return null; } };

  /* ---------- Talking to the site ---------- */
  let nonce = DKQ ? DKQ.nonce : '';
  class ApiError extends Error { constructor(msg, status, code, data) { super(msg); this.status = status; this.code = code; this.data = data; } }
  async function refreshNonce() {
    // The security token runs out after a day or so; WordPress hands out a new one to a signed-in browser
    const r = await fetch(DKQ.ajax + '?action=rest-nonce', { credentials: 'same-origin' });
    const t = (await r.text()).trim();
    if (!r.ok || !t || t === '0' || t === '-1') throw new ApiError('You’ve been signed out. Reload this page to sign in again.', 401, 'signed_out');
    nonce = t;
  }
  async function api(method, path, body, retried) {
    if (!configured) throw new Error('The quiz library isn’t available on this page.');
    let r;
    try {
      r = await fetch(DKQ.rest + path, {
        method, credentials: 'same-origin',
        headers: { 'X-WP-Nonce': nonce, ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}) },
        body: body !== undefined ? JSON.stringify(body) : undefined
      });
    } catch (e) { throw new ApiError("Couldn't reach the quiz library. Check the internet connection.", 0, 'offline'); }
    let j = null; try { j = await r.json(); } catch {}
    if (r.ok) return j;
    const code = j && j.code;
    if (!retried && (code === 'rest_cookie_invalid_nonce' || (r.status === 403 && code === 'rest_forbidden'))) { await refreshNonce(); return api(method, path, body, true); }
    if (r.status === 401 || code === 'rest_not_logged_in') throw new ApiError('You’ve been signed out. Reload this page to sign in again.', 401, 'signed_out');
    throw new ApiError((j && j.message) || ('The quiz library answered with an error (' + r.status + ').'), r.status, code, j && j.data);
  }

  /* ---------- The quiz as data (the same shape as a Save quiz .json file) ---------- */
  function snapshot() {
    const s = parse(get(SKEY));
    return {
      app: 'dk-quiz', version: 1, savedAt: new Date().toISOString(),
      scoring: s && Array.isArray(s.rounds) ? s : { title: '', live: false, rounds: [1, 2, 3, 4, 5, 6].map(i => ({ name: 'R' + i, bonus: false })), teams: [], lastRanks: null, useJoker: true },
      questions: parse(get(QKEY)) || {},
      notes: get(NKEY) || '',
      cartwall: parse(get(CKEY)) || null   // the quiz's carts: which sound file is where (the audio itself stays on each laptop)
    };
  }
  const isQuiz = d => !!d && d.app === 'dk-quiz' && !!d.scoring && Array.isArray(d.scoring.rounds) && Array.isArray(d.scoring.teams);
  const titleOf = d => ((d && d.scoring && d.scoring.title) || '').trim() || 'Untitled quiz';
  /* Replaces the current quiz with d, the same way Load quiz does */
  function applySnapshot(d) {
    localStorage.setItem(QKEY, JSON.stringify(d.questions || {}));
    localStorage.setItem(SKEY, JSON.stringify(d.scoring));
    ['quizRoundNames', 'quizRoundBonus', 'quizRoundAudio'].forEach(k => localStorage.removeItem(k));
    if (d.notes) localStorage.setItem(NKEY, d.notes); else localStorage.removeItem(NKEY);
    if (d.cartwall) localStorage.setItem(CKEY, JSON.stringify(d.cartwall)); else localStorage.removeItem(CKEY);
  }

  /* A fingerprint of the quiz contents, to tell whether anything changed since the last save.
     Keys are sorted first because the database hands JSON back with its keys in a different order. */
  function stable(v) {
    if (Array.isArray(v)) return '[' + v.map(stable).join(',') + ']';
    if (v && typeof v === 'object') return '{' + Object.keys(v).sort().filter(k => v[k] !== undefined).map(k => JSON.stringify(k) + ':' + stable(v[k])).join(',') + '}';
    return JSON.stringify(v === undefined ? null : v);
  }
  function fingerprint(d) {
    const parts = [d.scoring, d.questions || {}, d.notes || ''];
    if (d.cartwall) parts.push(d.cartwall);   // only when there is one, so quizzes saved before carts were kept still match
    const s = stable(parts);
    let h = 0x811c9dc5;
    for (let i = 0; i < s.length; i++) { h ^= s.charCodeAt(i); h = Math.imul(h, 0x01000193); }
    return (h >>> 0).toString(36) + '.' + s.length.toString(36);
  }

  /* ---------- Which library quiz the current quiz belongs to ---------- */
  const link = () => { const l = parse(get(LINK)); return l && l.id ? l : null; };
  const setLink = l => set(LINK, l ? JSON.stringify(l) : null);
  /* kind: 'off' (no library), 'unlinked' (current quiz isn't in the library), 'saved', 'unsaved',
     'conflict' (changed on another laptop) or 'gone' (deleted from the library) */
  function status() {
    if (!configured) return { kind: 'off' };
    const l = link();
    if (!l) return { kind: 'unlinked' };
    if (l.problem) return { kind: l.problem, link: l };
    return { kind: fingerprint(snapshot()) === l.hash ? 'saved' : 'unsaved', link: l, error: lastError };
  }

  let lastError = null;

  /* ---------- Signing in: done by WordPress (the pages are only shown to signed-in users) ---------- */
  const me = DKQ && DKQ.user ? { id: DKQ.user.id, email: DKQ.user.email || DKQ.user.name, name: DKQ.user.name } : null;
  async function user() { return me; }
  async function onAuth() {}
  const notHere = async () => { throw new Error('Sign-in and passwords are handled by WordPress on this site.'); };
  async function signOut() { location.href = DKQ.logout; }   // the quiz open here stays linked, ready for next time

  /* ---------- Library rows ---------- */
  async function list() { return api('GET', 'quizzes'); }
  async function fetchQuiz(id) { return api('GET', 'quizzes/' + encodeURIComponent(id)); }
  /* Open a library quiz as the current quiz */
  async function open(id) {
    const row = await fetchQuiz(id);
    if (!isQuiz(row.data)) throw new Error("That library entry isn't a quiz this app can open.");
    applySnapshot(row.data);
    setLink({ id: row.id, title: row.title, revision: row.revision, hash: fingerprint(row.data), savedAt: Date.now() });
    return row;
  }
  /* Save the current quiz: back to its library quiz, or as a new one (asNew, or when it isn't in the library yet).
     An explicit save always wins, even over changes made elsewhere. */
  async function saveCurrent(asNew) {
    const d = snapshot(), title = titleOf(d), l = link();
    if (l && !asNew) {
      try {
        const r = await api('PUT', 'quizzes/' + encodeURIComponent(l.id), { data: d });
        setLink({ id: l.id, title, revision: r.revision, hash: fingerprint(d), savedAt: Date.now() });
        return l.id;
      } catch (e) { if (e.status !== 404 && e.status !== 403) throw e; }   // gone (or someone else's): keep it as a new one
    }
    const row = await api('POST', 'quizzes', { data: d });
    setLink({ id: row.id, title, revision: row.revision, hash: fingerprint(d), savedAt: Date.now() });
    return row.id;
  }
  async function rename(id, title) {
    const l = link();
    if (l && l.id === id) {   // the quiz open here: rename it here too, so autosave doesn't put the old name back
      const s = parse(get(SKEY));
      if (s) { s.title = title; set(SKEY, JSON.stringify(s)); }
    }
    const r = await api('POST', 'quizzes/' + encodeURIComponent(id) + '/rename', { title });
    if (l && l.id === id) setLink({ ...l, title, revision: r.revision, hash: fingerprint(snapshot()), problem: undefined });
  }
  async function duplicate(id) { return (await api('POST', 'quizzes/' + encodeURIComponent(id) + '/duplicate')).id; }
  async function remove(id) {
    await api('DELETE', 'quizzes/' + encodeURIComponent(id));
    const l = link(); if (l && l.id === id) setLink(null);
  }

  /* ---------- Getting the latest version ----------
     If the quiz open here was saved from somewhere else since this browser last had it, and nothing has been
     changed here since, swap in the newer version. Returns true when it did. If both changed, it's a conflict. */
  async function refreshLatest() {
    const l = link();
    if (!configured || !l || l.problem) return false;
    let found;
    try { found = await api('GET', 'quizzes/' + encodeURIComponent(l.id) + '?only=revision'); }
    catch (e) { if (e.status === 404 || e.status === 403) setLink({ ...l, problem: 'gone' }); return false; }
    if (found.revision === l.revision) return false;
    if (fingerprint(snapshot()) !== l.hash) { setLink({ ...l, problem: 'conflict' }); return false; }
    await open(l.id);
    return true;
  }

  /* ---------- Autosave ----------
     Runs on every page that calls QuizLib.autosave(). Only one tab saves at a time (Web Locks), and a save
     only goes through if the library quiz hasn't been changed elsewhere since this browser last saw it. */
  async function tick() {
    const l0 = link();
    if (!configured || !l0 || l0.problem) return;
    if (fingerprint(snapshot()) === l0.hash) return;
    const run = async () => {
      const l = link();                         // read again: another tab may have saved meanwhile
      if (!l || l.problem) return;
      const d = snapshot(), h = fingerprint(d);
      if (h === l.hash) return;
      try {
        const title = titleOf(d);
        try {
          const r = await api('PUT', 'quizzes/' + encodeURIComponent(l.id), { data: d, revision: l.revision });
          const now = link(); if (!now || now.id !== l.id) return;
          setLink({ ...now, title, revision: r.revision, hash: h, savedAt: Date.now() }); lastError = null; return;
        } catch (e) {
          const now = link(); if (!now || now.id !== l.id) return;
          if (e.status === 404 || e.status === 403) { setLink({ ...now, problem: 'gone' }); lastError = null; return; }
          if (e.status !== 409) throw e;
          // Changed elsewhere since: find out whether it's the same as here (another tab saved it)
          const found = await fetchQuiz(l.id);
          if (fingerprint(found.data) === h) setLink({ ...now, revision: found.revision, hash: h, savedAt: Date.now() });
          else setLink({ ...now, problem: 'conflict' });
          lastError = null;
        }
      } catch (e) { lastError = e; }
    };
    if (navigator.locks && navigator.locks.request) await navigator.locks.request('quiz-library-autosave', run);
    else await run();
  }
  let timer = null;
  function autosave(onTick) {
    if (!configured || timer) return;
    let busy = false;
    timer = setInterval(async () => {
      if (busy) return; busy = true;
      try { await tick(); } finally { busy = false; if (onTick) onTick(status()); }
    }, AUTOSAVE_MS);
  }

  window.QuizLib = {
    configured, snapshot, applySnapshot, isQuiz, titleOf, fingerprint, status, link, setLink,
    user, signIn: notHere, signUp: notHere, resetPassword: notHere, setPassword: notHere, refreshLatest, signOut, onAuth,
    list, fetchQuiz, open, saveCurrent, rename, duplicate, remove, autosave,
    wordpress: true, profileUrl: DKQ && DKQ.profile, adminUrl: DKQ && DKQ.admin, homeUrl: DKQ && DKQ.home,
    LINK_KEY: LINK
  };
})();
