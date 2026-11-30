/* Quiz library: keeps any number of quizzes online in Supabase, one row per quiz, private to whoever saved it.

   How it fits with the rest of the pages:
   - Every page still works on "the current quiz" kept in this browser (localStorage), exactly as before,
     so a quiz night keeps running even if the internet drops.
   - The library is where quizzes are kept between nights. Opening one copies it in as the current quiz;
     saving copies the current quiz out. The library row the current quiz came from is remembered
     (quizLibraryLink), and changes are saved back to it automatically every few seconds while signed in.
   - If the same quiz was changed on another laptop since it was opened here, autosave stops instead of
     overwriting those changes, and the Start page says so.

   Needs config.js loaded first. If the Supabase settings there are blank, the library is simply off. */
(function () {
  'use strict';
  const CDN = 'https://cdn.jsdelivr.net/npm/@supabase/supabase-js@2.45.4/+esm';
  const SKEY = 'quizScoringState', QKEY = 'quizQuestions', NKEY = 'quizStartNotes', CKEY = 'quizCartwall';
  const LINK = 'quizLibraryLink';
  const AUTOSAVE_MS = 4000;
  // The site's top folder, worked out from where this file lives (quiz_files/library.js), so it's right on any page
  const ROOT = new URL('../', (document.currentScript && document.currentScript.src) || location.href).href;

  const cfg = { ...(window.QUIZ_CONFIG || {}) };
  // Accept the project address with or without https:// (and without a trailing slash)
  cfg.supabaseUrl = (cfg.supabaseUrl || '').trim().replace(/\/+$/, '');
  if (cfg.supabaseUrl && !/^https?:\/\//i.test(cfg.supabaseUrl)) cfg.supabaseUrl = 'https://' + cfg.supabaseUrl;
  const configured = /^https:\/\/\S+\.\S+/.test(cfg.supabaseUrl) && !!(cfg.supabaseAnonKey || '').trim();

  const get = k => { try { return localStorage.getItem(k); } catch { return null; } };
  const set = (k, v) => { try { if (v === null || v === undefined) localStorage.removeItem(k); else localStorage.setItem(k, v); } catch {} };
  const parse = s => { try { return JSON.parse(s); } catch { return null; } };

  let clientP = null;
  function client() {
    if (!configured) return Promise.reject(new Error('The online library is not set up (quiz_files/config.js).'));
    if (!clientP) {
      clientP = import(CDN)
        .then(m => m.createClient(cfg.supabaseUrl.trim(), cfg.supabaseAnonKey.trim(), {
          auth: { persistSession: true, autoRefreshToken: true, detectSessionInUrl: true, flowType: 'implicit' }
        }))
        .catch(e => { clientP = null; throw new Error("Couldn't reach the online library. Check the internet connection."); });
    }
    return clientP;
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
  let lastError = null;
  /* kind: 'off' (no library), 'unlinked' (current quiz isn't in the library), 'saved', 'unsaved',
     'conflict' (changed on another laptop) or 'gone' (deleted from the library) */
  function status() {
    if (!configured) return { kind: 'off' };
    const l = link();
    if (!l) return { kind: 'unlinked' };
    if (l.problem) return { kind: l.problem, link: l };
    return { kind: fingerprint(snapshot()) === l.hash ? 'saved' : 'unsaved', link: l, error: lastError };
  }

  /* ---------- Signing in ---------- */
  async function user() { const c = await client(); const { data } = await c.auth.getSession(); return (data.session && data.session.user) || null; }
  /* Email and password. New accounts are made with signUp; if the Supabase project asks people to confirm
     their email (Authentication → Sign In / Providers → Email → "Confirm email"), signUp sends that email and
     returns no session until it's clicked. */
  const friendly = e => {
    const m = (e && e.message) || String(e);
    if (/invalid login credentials/i.test(m)) return new Error('That email address and password don’t match. Check them, or use Forgot password.');
    if (/email not confirmed/i.test(m)) return new Error('This email address hasn’t been confirmed yet. Click the link in the email we sent when the account was made.');
    if (/already registered|already been registered/i.test(m)) return new Error('There’s already an account for that email address. Sign in instead, or use Forgot password.');
    if (/signups? not allowed|signup is disabled/i.test(m)) return new Error('New accounts can’t be made here. Ask the quiz owner to add you.');
    if (/password should be at least|weak password/i.test(m)) return new Error('Choose a longer password: at least 8 characters.');
    // Supabase's built-in email service sends at most 2 emails an hour for the whole project (sign-up confirmations
    // and password resets together). Turning off "Confirm email", or setting up your own email sender, avoids it.
    if ((e && e.code === 'over_email_send_rate_limit') || /email rate limit/i.test(m))
      return new Error('The library can’t send any more emails this hour (its email service only sends 2 an hour). Try again in an hour, or ask the quiz owner to add your account.');
    if (/rate limit|too many/i.test(m)) return new Error('Too many tries. Wait a few minutes and try again.');
    return e instanceof Error ? e : new Error(m);
  };
  async function signIn(email, password) {
    const c = await client();
    const { data, error } = await c.auth.signInWithPassword({ email, password });
    if (error) throw friendly(error);
    return data.user;
  }
  /* returns 'signedIn', or 'confirm' when the account needs its email confirming first */
  async function signUp(email, password) {
    const c = await client();
    const { data, error } = await c.auth.signUp({ email, password, options: { emailRedirectTo: ROOT + 'start.html' } });
    if (error) throw friendly(error);
    // Supabase answers an already-registered address with a user that has no identities, rather than an error
    if (data.user && Array.isArray(data.user.identities) && !data.user.identities.length) throw friendly(new Error('already registered'));
    return data.session ? 'signedIn' : 'confirm';
  }
  async function resetPassword(email) {
    const c = await client();
    const { error } = await c.auth.resetPasswordForEmail(email, { redirectTo: ROOT + 'start.html' });
    if (error) throw friendly(error);
  }
  async function setPassword(password) {
    const c = await client();
    const { error } = await c.auth.updateUser({ password });
    if (error) throw friendly(error);
  }
  async function signOut() { const c = await client(); setLink(null); await c.auth.signOut(); }
  async function onAuth(cb) { const c = await client(); c.auth.onAuthStateChange((ev, session) => cb((session && session.user) || null, ev)); }

  /* ---------- Library rows ---------- */
  const check = r => { if (r.error) throw r.error; return r.data; };
  async function list() {
    const c = await client();
    return check(await c.from('quizzes').select('id,title,updated_at,created_at').order('updated_at', { ascending: false }));
  }
  async function fetchQuiz(id) {
    const c = await client();
    return check(await c.from('quizzes').select('id,title,data,revision,updated_at').eq('id', id).single());
  }
  /* Open a library quiz as the current quiz */
  async function open(id) {
    const row = await fetchQuiz(id);
    if (!isQuiz(row.data)) throw new Error("That library entry isn't a quiz this app can open.");
    applySnapshot(row.data);
    setLink({ id: row.id, title: row.title, revision: row.revision, hash: fingerprint(row.data), savedAt: Date.now() });
    return row;
  }
  /* Save the current quiz: back to its library row, or as a new row (asNew, or when it isn't in the library yet).
     An explicit save always wins, even over changes made on another laptop. */
  async function saveCurrent(asNew) {
    const c = await client(), d = snapshot(), title = titleOf(d), l = link();
    if (l && !asNew) {
      const rows = check(await c.from('quizzes').update({ title, data: d }).eq('id', l.id).select('id,revision'));
      if (rows.length) { setLink({ id: l.id, title, revision: rows[0].revision, hash: fingerprint(d), savedAt: Date.now() }); return l.id; }
      // the row is gone (deleted, or saved by someone else signed in on this laptop): keep it as a new one
    }
    const row = check(await c.from('quizzes').insert({ title, data: d }).select('id,revision').single());
    setLink({ id: row.id, title, revision: row.revision, hash: fingerprint(d), savedAt: Date.now() });
    return row.id;
  }
  async function rename(id, title) {
    const c = await client(), row = await fetchQuiz(id);
    row.data.scoring.title = title;
    const l = link();
    if (l && l.id === id) {   // the quiz open here: rename it here too, so autosave doesn't put the old name back
      const s = parse(get(SKEY));
      if (s) { s.title = title; set(SKEY, JSON.stringify(s)); }
    }
    const up = check(await c.from('quizzes').update({ title, data: row.data }).eq('id', id).select('revision'));
    if (l && l.id === id && up.length) setLink({ ...l, title, revision: up[0].revision, hash: fingerprint(snapshot()), problem: undefined });
  }
  async function duplicate(id) {
    const c = await client(), row = await fetchQuiz(id);
    const title = row.title + ' (copy)';
    row.data.scoring.title = title;
    return check(await c.from('quizzes').insert({ title, data: row.data }).select('id').single()).id;
  }
  async function remove(id) {
    const c = await client();
    check(await c.from('quizzes').delete().eq('id', id));
    const l = link(); if (l && l.id === id) setLink(null);
  }

  /* ---------- Getting the latest version ----------
     If the quiz open here was saved from another device since this one last had it, and nothing has been
     changed here since, swap in the newer version. Returns true when it did. If both changed, it's a
     conflict, which autosave reports as usual. */
  async function refreshLatest() {
    const l = link();
    if (!configured || !l || l.problem) return false;
    const c = await client();
    const { data: sess } = await c.auth.getSession();
    if (!sess.session) return false;
    const found = check(await c.from('quizzes').select('revision').eq('id', l.id));
    if (!found.length) { setLink({ ...l, problem: 'gone' }); return false; }
    if (found[0].revision === l.revision) return false;
    if (fingerprint(snapshot()) !== l.hash) { setLink({ ...l, problem: 'conflict' }); return false; }
    await open(l.id);
    return true;
  }

  /* ---------- Autosave ----------
     Runs on every page that calls QuizLib.autosave(). Only one tab saves at a time (Web Locks), and a save
     only goes through if the library row hasn't been changed elsewhere since this laptop last saw it. */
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
        const c = await client();
        const { data: sess } = await c.auth.getSession();
        if (!sess.session) return;              // signed out: nothing to save to
        const title = titleOf(d);
        const rows = check(await c.from('quizzes').update({ title, data: d }).eq('id', l.id).eq('revision', l.revision).select('revision'));
        const now = link(); if (!now || now.id !== l.id) return;
        if (rows.length) { setLink({ ...now, title, revision: rows[0].revision, hash: h, savedAt: Date.now() }); lastError = null; return; }
        // Nothing updated: find out why
        const found = check(await c.from('quizzes').select('revision,data').eq('id', l.id));
        if (!found.length) setLink({ ...now, problem: 'gone' });
        else if (fingerprint(found[0].data) === h) setLink({ ...now, revision: found[0].revision, hash: h, savedAt: Date.now() });   // another tab saved the same thing
        else setLink({ ...now, problem: 'conflict' });
        lastError = null;
      } catch (e) { lastError = e; }
    };
    if (navigator.locks && navigator.locks.request) await navigator.locks.request('quiz-library-autosave', run);
    else await run();
  }
  let timer = null;
  function autosave(onTick) {
    if (!configured || timer) return;
    client().catch(() => {});                  // load the library code early, so the first save is quick
    let busy = false;
    timer = setInterval(async () => {
      if (busy) return; busy = true;
      try { await tick(); } finally { busy = false; if (onTick) onTick(status()); }
    }, AUTOSAVE_MS);
  }

  window.QuizLib = {
    configured, client, snapshot, applySnapshot, isQuiz, titleOf, fingerprint, status, link, setLink,
    user, signIn, signUp, resetPassword, setPassword, refreshLatest, signOut, onAuth, list, fetchQuiz, open, saveCurrent, rename, duplicate, remove, autosave,
    LINK_KEY: LINK
  };
})();
