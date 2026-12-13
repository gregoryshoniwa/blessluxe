// The staff-on-WhatsApp tutorial as ONE HyperFrames composition.
// Everything on screen is built from window.TIMELINE (assets/timeline.js, written by build.mjs from
// ../shared/timeline.json) and every beat is placed against a step's own voice, so the picture follows
// the narration. Nothing here is random and nothing is fetched: the renderer seeks the paused timeline.
(function () {
  const T = window.TIMELINE;
  const film = document.getElementById('film');
  const PORTRAIT = document.body.classList.contains('portrait');
  const W = PORTRAIT ? 1080 : 1920;
  const esc = (s) => String(s == null ? '' : s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
  const el = (html) => { const d = document.createElement('div'); d.innerHTML = html.trim(); return d.firstChild; };

  const steps = T.steps;
  const shown = steps.filter((s) => s.picture.type !== 'title');
  const end = (s) => s.start + s.hold;
  // A moment inside a step, as a share of its spoken line (0 = first word, 1 = last word).
  const at = (s, f) => s.voice_start + f * s.voice_seconds;

  // ---------- the stage ----------
  film.innerHTML =
    '<div class="left"><div class="brand">BLESSLUXE</div><div class="who">' + esc(T.who) + ' · ' + esc(T.channel) + '</div>' +
    '<div class="foot">' + esc(T.flow_title) + '</div></div>' +
    '<div class="right"></div>' +
    '<div class="note">Illustration · the words are the ones the shop sends</div>' +
    '<div class="bar-track"><div class="bar-fill"></div></div>' +
    '<svg class="cursor" viewBox="0 0 44 44"><path d="M4 3 L4 33 L12 26 L18 40 L24 37 L18 24 L29 24 Z" fill="#fff" stroke="#141414" stroke-width="2.5" stroke-linejoin="round"/></svg>';
  const left = film.querySelector('.left');
  const right = film.querySelector('.right');
  const cursor = film.querySelector('.cursor');

  const tl = gsap.timeline({ paused: true, defaults: { ease: 'power3.out' } });

  // The gold outline draws itself round a thing: top, right, bottom, left.
  function outline(target, t, off) {
    const box = el('<div class="box"><i class="t"></i><i class="r"></i><i class="bt"></i><i class="l"></i></div>');
    target.appendChild(box);
    const [a, b, c, d] = box.children;
    tl.set([a, c], { scaleX: 0 }, 0).set([b, d], { scaleY: 0 }, 0);
    tl.to(a, { scaleX: 1, duration: 0.2, ease: 'none' }, t)
      .to(b, { scaleY: 1, duration: 0.2, ease: 'none' }, t + 0.2)
      .to(c, { scaleX: 1, duration: 0.2, ease: 'none' }, t + 0.4)
      .to(d, { scaleY: 1, duration: 0.2, ease: 'none' }, t + 0.6);
    if (off != null) tl.to(box, { opacity: 0, duration: 0.3, ease: 'power1.in' }, off);
    return box;
  }

  // Where something is, in the film's own pixels, whatever the page is scaled to.
  function centre(node, fx, fy) {
    const r = node.getBoundingClientRect(), f = film.getBoundingClientRect(), k = f.width / W;
    return { x: (r.left - f.left + r.width * (fx == null ? 0.5 : fx)) / k, y: (r.top - f.top + r.height * (fy == null ? 0.5 : fy)) / k };
  }

  // A button that can be pressed: it gives, glows gold and sends out a ring.
  function button(label, gold) {
    return '<span class="bwrap"><span class="glow"></span><span class="ring"></span><span class="b' + (gold ? ' gold' : '') + '">' + esc(label) + '</span></span>';
  }
  function press(wrap, t) {
    const b = wrap.querySelector('.b'), glow = wrap.querySelector('.glow'), ring = wrap.querySelector('.ring');
    tl.to(cursor, { scale: 0.82, duration: 0.1, ease: 'power2.in' }, t).to(cursor, { scale: 1, duration: 0.25 }, t + 0.12);
    tl.to(b, { scale: 0.93, duration: 0.1, ease: 'power2.in' }, t).to(b, { scale: 1, duration: 0.35, ease: 'back.out(3)' }, t + 0.12);
    tl.to(glow, { opacity: 0.85, duration: 0.15 }, t + 0.05).to(glow, { opacity: 0.25, duration: 0.9, ease: 'power1.out' }, t + 0.3);
    tl.fromTo(ring, { opacity: 0.9, scale: 1 }, { opacity: 0, scale: 1.7, duration: 0.6, ease: 'power2.out' }, t + 0.08);
  }
  function glide(to, t, dur) { tl.to(cursor, { x: to.x - 4, y: to.y - 3, duration: dur, ease: 'power2.inOut' }, t); }

  // ---------- the words on the left, one block a step ----------
  shown.forEach((s, n) => {
    const b = el('<div class="lt"><div class="step">' + (n + 1) + '<small>of ' + shown.length + '</small></div><h1>' + esc(s.title) + '</h1>' +
      '<p class="do">' + esc(s.do || '') + '</p>' + (s.tip ? '<div class="tip">' + esc(s.tip) + '</div>' : '') + '</div>');
    left.appendChild(b);
    const kids = Array.from(b.children);
    tl.set(kids, { opacity: 0, y: 46 }, 0);
    kids.forEach((k, i) => tl.to(k, { opacity: 1, y: 0, duration: 0.6 }, s.start + 0.15 + i * 0.14));
    if (s !== steps[steps.length - 1]) tl.to(kids, { opacity: 0, y: -26, duration: 0.35, ease: 'power2.in', stagger: 0.04 }, end(s) - 0.45);
  });

  // ---------- the title card ----------
  const first = steps[0];
  if (first.picture.type === 'title') {
    const words = first.title.split(' ').map((w) => '<span>' + esc(w) + ' </span>').join('');
    const card = el('<div class="titlecard"><div class="brand">BLESSLUXE</div><div class="rule"></div><h1>' + words + '</h1><p>' + esc(first.do || '') + '</p>' +
      '<div class="chips">' + (first.picture.chips || []).map((c) => '<span>' + esc(c) + '</span>').join('') + '</div></div>');
    film.appendChild(card);
    const q = (x) => card.querySelectorAll(x);
    tl.fromTo(q('.brand'), { opacity: 0, y: -20 }, { opacity: 1, y: 0, duration: 0.7 }, 0.15);
    tl.fromTo(q('.rule'), { scaleX: 0 }, { scaleX: 1, duration: 0.7, ease: 'power2.inOut' }, 0.4);
    tl.fromTo(q('h1 span'), { opacity: 0, y: 44 }, { opacity: 1, y: 0, duration: 0.55, stagger: 0.055 }, 0.6);
    tl.fromTo(q('p'), { opacity: 0, y: 30 }, { opacity: 1, y: 0, duration: 0.7 }, 1.9);
    tl.fromTo(q('.chips span'), { opacity: 0, scale: 0.7 }, { opacity: 1, scale: 1, duration: 0.45, ease: 'back.out(2)', stagger: 0.16 }, 2.9);
    tl.to(card, { opacity: 0, scale: 1.04, duration: 0.5, ease: 'power2.in' }, end(first) - 0.4);
    tl.set(card, { visibility: 'hidden' }, end(first) + 0.12);
  }

  // ---------- a screen of the site ----------
  function screen(s) {
    const p = s.picture;
    const tabs = (p.tabs || []).map((t) => t.replace(/^\*/, ''));
    const onAtEnd = (p.tabs || []).findIndex((t) => t.startsWith('*'));
    let rows = '';
    (p.rows || []).forEach((r) => {
      if (r.card) {
        rows += '<div class="card"><div class="pic"></div><div style="flex:1"><h3>' + esc(r.card) + '</h3><p>' + esc(r.text || '') + '</p>' +
          '<div class="pills"><span class="pill was">' + esc(r.pill || '') + '</span><span class="pill live">On sale</span></div></div>' + button(r.button, true) + '</div>';
      } else {
        rows += '<div class="row"><p><b>' + esc(r.bold || '') + '</b> <span class="after">' + esc(r.text || '') + '</span>' +
          (r.code ? '<span class="code after">' + esc(r.code) + '</span>' : '') + '</p>' + button(r.button, false) + '</div>';
      }
    });
    const slot = el('<div class="slot"><div class="screen"><div class="chrome"><u></u><u></u><u></u><span>' + esc(p.address || 'blessluxe.com') + '</span></div><div class="page">' +
      '<div class="crumb">' + esc(p.crumb || '') + '</div><h2>' + esc(p.heading || '') + '</h2>' +
      '<div class="tabs">' + tabs.map((t) => '<span class="tab">' + esc(t) + '<span class="on">' + esc(t) + '</span></span>').join('') + '</div>' + rows + '</div></div></div>');
    right.appendChild(slot);
    return { slot, win: slot.querySelector('.screen'), tabs: Array.from(slot.querySelectorAll('.tab')), onAtEnd };
  }

  // ---------- the phone: one conversation that carries on across its steps ----------
  const chatSteps = steps.filter((s) => s.picture.type === 'chat');
  let phone = null;
  if (chatSteps.length) {
    const p0 = chatSteps[0].picture;
    const slot = el('<div class="slot"><div class="phone ' + (p0.app === 'telegram' ? 'telegram' : 'whatsapp') + '"><div class="pbar"><div class="av">B</div><div><b>' + esc(p0.name || 'BLESSLUXE') + '</b><i>' + esc(p0.sub || 'online') + '</i></div></div>' +
      '<div class="msgs"><div class="inner"></div></div><div class="type"><span class="hint">Message</span><span class="typed"><i class="caret"></i></span></div></div></div>');
    right.appendChild(slot);
    phone = { slot, body: slot.querySelector('.phone'), area: slot.querySelector('.msgs'), inner: slot.querySelector('.inner'), field: slot.querySelector('.type') };
  }
  function bubble(m) {
    const mine = m.from === 'me';
    const b = el('<div class="m ' + (mine ? 'me' : 'them') + '">' + (m.forwarded ? '<span class="fw">Forwarded</span>' : '') +
      (m.photos ? '<div class="ph">' + '<span></span>'.repeat(m.photos) + '</div>' : '') + esc(m.text || '') +
      (m.button ? '<span class="mbtn">' + esc(m.button) + '</span>' : '') + '</div>');
    phone.inner.appendChild(b);
    return b;
  }
  function scrollTo(bottom, t) {
    const room = phone.area.clientHeight;
    tl.to(phone.inner, { y: Math.min(0, room - bottom - 26), duration: 0.5, ease: 'power2.out' }, t);
  }
  function pop(b, t) {
    const mine = b.classList.contains('me');
    tl.set(b, { opacity: 0, scale: 0.6, y: 26, transformOrigin: mine ? '100% 100%' : '0% 100%' }, 0);
    scrollTo(b.offsetTop + b.offsetHeight, t - 0.12);
    tl.to(b, { opacity: 1, scale: 1, y: 0, duration: 0.42, ease: 'back.out(1.6)' }, t);
  }
  // "typing…" — three dots that bob where the shop's answer is about to land.
  function typing(b, from, to) {
    const d = el('<div class="dots"><u></u><u></u><u></u></div>');
    phone.inner.appendChild(d);
    d.style.top = b.offsetTop + 'px';
    tl.set(d, { opacity: 0, scale: 0.6, transformOrigin: '0% 100%' }, 0);
    scrollTo(b.offsetTop + 60, from - 0.1);
    tl.to(d, { opacity: 1, scale: 1, duration: 0.25 }, from);
    Array.from(d.children).forEach((u, i) => {
      for (let t = from + 0.15 + i * 0.14; t < to - 0.3; t += 0.62) {
        tl.to(u, { y: -9, duration: 0.2, ease: 'sine.out' }, t).to(u, { y: 0, duration: 0.24, ease: 'sine.in' }, t + 0.2);
      }
    });
    tl.to(d, { opacity: 0, duration: 0.12, ease: 'none' }, to - 0.1);
  }
  // The words type themselves into the field, a letter at a time, then are sent.
  function typeIn(text, from, to, sent) {
    const typed = phone.field.querySelector('.typed'), caret = typed.querySelector('.caret'), hint = phone.field.querySelector('.hint');
    const chars = Array.from(text).map((c) => { const sp = document.createElement('span'); sp.textContent = c; typed.insertBefore(sp, caret); return sp; });
    tl.set(chars, { opacity: 0 }, 0).set(caret, { opacity: 0, x: 0 }, 0);
    tl.to(hint, { opacity: 0, duration: 0.15 }, from - 0.2).set(caret, { opacity: 1 }, from - 0.2);
    const each = (to - from) / chars.length;
    chars.forEach((sp, i) => {
      tl.set(sp, { opacity: 1 }, from + i * each).set(caret, { x: sp.offsetLeft + sp.offsetWidth + 1 }, from + i * each);
    });
    for (let t = to + 0.12; t < sent - 0.15; t += 0.5) tl.set(caret, { opacity: 0 }, t).set(caret, { opacity: 1 }, t + 0.25);
    tl.to(typed, { opacity: 0, y: -14, duration: 0.18, ease: 'power2.in' }, sent - 0.08).to(hint, { opacity: 1, duration: 0.2 }, sent + 0.15);
  }

  // What each chat step adds to the conversation (a later step's picture repeats earlier messages —
  // those are already on the phone, so only the new ones are added).
  let said = [];
  const isNew = (m) => !said.some((o) => (o.from || '') === (m.from || '') && (o.photos || 0) === (m.photos || 0) && (m.text || '').slice(0, 24) === (o.text || '').slice(0, 24));
  const chatPlan = chatSteps.map((s) => {
    const fresh = s.picture.messages.filter(isNew);
    said = said.concat(fresh);
    return { s, fresh: fresh.map((m) => ({ m, b: bubble(m) })), typed: s.picture.typing ? fresh.find((m) => m.from === 'me' && m.text) : null };
  });

  chatPlan.forEach(({ s, fresh, typed }, k) => {
    const mine = fresh.filter((x) => x.m.from === 'me'), theirs = fresh.filter((x) => x.m.from !== 'me');
    const off = end(s) - 0.25;
    let tMine = at(s, mine.length && theirs.length ? 0.2 : 0.5), tTheirs = at(s, 0.78);
    if (mine.length && mine[0].m.photos) { tMine = at(s, 0.5); tTheirs = Math.min(at(s, 1.12), end(s) - 1.4); }
    if (typed) {
      const text = typed.text.replace(/\n/g, ' ');
      typeIn(text, at(s, 0.12), at(s, 0.72), at(s, 0.86));
      tMine = at(s, 0.86);
    }
    if (!mine.length) tTheirs = at(s, 0.2);
    mine.forEach(({ m, b }) => {
      pop(b, tMine);
      if (m.photos) {
        const ph = b.querySelectorAll('.ph span');
        tl.set(ph, { opacity: 0, x: 150 }, 0);
        ph.forEach((sp, i) => tl.to(sp, { opacity: 1, x: 0, duration: 0.5, ease: 'power3.out' }, tMine + 0.2 + i * 0.22));
      }
      if (m.highlight) outline(b, tMine + (m.photos ? 1.0 : 0.45), off);
    });
    theirs.forEach(({ m, b }) => {
      const dotsFrom = Math.max(mine.length ? tMine + 0.7 : s.start + 0.3, tTheirs - 1.5);
      typing(b, dotsFrom, tTheirs);
      pop(b, tTheirs);
      if (m.highlight) outline(b, tTheirs + 0.5, off);
    });
  });

  // ---------- who is on the stage when ----------
  const props = [];   // {from, to, node} in order
  let phoneAdded = false;
  steps.forEach((s) => {
    if (s.picture.type === 'screen') { const sc = screen(s); props.push({ from: s.start, to: end(s), node: sc.win, s, sc }); }
    if (s.picture.type === 'chat') {
      if (!phoneAdded) { props.push({ from: s.start, to: end(s), node: phone.body, s }); phoneAdded = true; }
      else props.find((p) => p.node === phone.body).to = end(s);
    }
  });
  props.forEach((p, i) => {
    const isPhone = p.node === phone?.body;
    tl.set(p.node, { opacity: 0, y: isPhone ? 140 : 60, scale: isPhone ? 0.96 : 0.98 }, 0);
    tl.to(p.node, { opacity: 1, y: 0, scale: 1, duration: 0.7 }, p.from + (i === 0 ? 0.1 : 0.15));
    if (p.to < T.total - 0.01) tl.to(p.node, { opacity: 0, y: -50, scale: 0.98, duration: 0.4, ease: 'power2.in' }, p.to - 0.3);
  });

  // ---------- the screens' own action ----------
  props.filter((p) => p.sc).forEach(({ s, sc }) => {
    const p = s.picture, win = sc.win;
    const wraps = Array.from(win.querySelectorAll('.bwrap'));
    const rest = PORTRAIT ? { x: 860, y: 1560 } : { x: 1720, y: 930 };
    tl.set(cursor, { x: rest.x, y: rest.y }, s.start);
    sc.tabs.forEach((t, i) => tl.set(t.querySelector('.on'), { opacity: i === sc.onAtEnd ? 1 : 0 }, 0));

    const card = win.querySelector('.card');
    if (!card) {
      // A row with a button: the cursor comes, presses, and what the button gives appears.
      const after = win.querySelectorAll('.after'), code = win.querySelector('.code'), w = wraps[0];
      tl.set(after, { opacity: 0, y: 14 }, 0);
      tl.to(cursor, { opacity: 1, duration: 0.3 }, at(s, 0.26));
      glide(centre(w.querySelector('.b')), at(s, 0.3), s.voice_seconds * 0.27);
      press(w, at(s, 0.62));
      tl.to(after, { opacity: 1, y: 0, duration: 0.5, stagger: 0.25 }, at(s, 0.62) + 0.5);
      if (code) outline(code, at(s, 0.62) + 1.3, end(s) - 0.4);
      tl.to(cursor, { opacity: 0, duration: 0.3 }, at(s, 0.62) + 1.4);
    } else {
      // The drafts list: open the tab, the draft arrives, look it over, press Publish.
      const target = sc.tabs[sc.onAtEnd], other = sc.tabs.filter((t) => t !== target);
      const w = wraps[0], was = win.querySelector('.pill.was'), live = win.querySelector('.pill.live');
      const tTab = at(s, 0.24), tPress = at(s, 0.76);
      // it opens on the other tab
      tl.set(target.querySelector('.on'), { opacity: 0 }, 0);
      other.slice(0, 1).forEach((o) => { tl.set(o.querySelector('.on'), { opacity: 1 }, 0); tl.to(o.querySelector('.on'), { opacity: 0, duration: 0.2 }, tTab + 0.1); });
      tl.to(target.querySelector('.on'), { opacity: 1, duration: 0.2 }, tTab + 0.1);
      tl.set(card, { opacity: 0, y: 40 }, 0).set(live, { opacity: 0, scale: 0.7, transformOrigin: '0% 50%' }, 0);
      tl.to(cursor, { opacity: 1, duration: 0.3 }, at(s, 0.08));
      glide(centre(target), at(s, 0.1), s.voice_seconds * 0.12);
      tl.to(cursor, { scale: 0.82, duration: 0.1, ease: 'power2.in' }, tTab).to(cursor, { scale: 1, duration: 0.25 }, tTab + 0.12);
      tl.to(card, { opacity: 1, y: 0, duration: 0.6 }, tTab + 0.4);
      const box = outline(card, at(s, 0.4), tPress - 0.2);
      // "check the photos, the price and the sizes": the cursor passes over them
      glide(centre(card.querySelector('.pic')), at(s, 0.42), s.voice_seconds * 0.08);
      glide(centre(card.querySelector('p'), 0.35, 0.5), at(s, 0.52), s.voice_seconds * 0.08);
      glide(centre(w.querySelector('.b')), at(s, 0.64), s.voice_seconds * 0.09);
      press(w, tPress);
      tl.to(was, { opacity: 0, duration: 0.2 }, tPress + 0.35).to(live, { opacity: 1, scale: 1, duration: 0.45, ease: 'back.out(2.2)' }, tPress + 0.45);
      tl.to(cursor, { opacity: 0, duration: 0.3 }, tPress + 1.2);
    }
  });

  // ---------- the whole film's progress, along the bottom ----------
  tl.fromTo(film.querySelector('.bar-fill'), { scaleX: 0 }, { scaleX: 1, duration: T.total, ease: 'none' }, 0);

  window.__timelines = window.__timelines || {};
  window.__timelines['main'] = tl;
  tl.seek(0);
})();
