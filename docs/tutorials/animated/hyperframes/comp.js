// The staff-on-WhatsApp tutorial as ONE HyperFrames composition.
// Everything on screen is built from window.TIMELINE (assets/timeline.js, written by build.mjs from
// ../shared/timeline.json) and every beat is placed against a step's own voice, so the picture follows
// the narration. Nothing here is random and nothing is fetched: the renderer seeks the paused timeline.
(function () {
  const T = window.TIMELINE;
  const film = document.getElementById('film');
  const PORTRAIT = document.body.classList.contains('portrait');
  const W = PORTRAIT ? 1080 : 1920;
  // A social video (TikTok, Reels): captions of what is said take the place of the written steps.
  // An advert is a social video with louder pictures: full-screen words, a side-by-side, a board filling.
  const ADVERT = T.style === 'advert';
  const SOCIAL = T.style === 'social' || ADVERT;
  if (SOCIAL) document.body.classList.add('social');
  if (ADVERT) document.body.classList.add('advert');
  const FULL = ['kinetic', 'split', 'board', 'cards', 'ask', 'numbered'];
  const esc = (s) => String(s == null ? '' : s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
  const el = (html) => { const d = document.createElement('div'); d.innerHTML = html.trim(); return d.firstChild; };

  const steps = T.steps;
  const isCard = (s) => s.picture.type === 'title' || s.picture.type === 'end' || FULL.includes(s.picture.type);
  const shown = steps.filter((s) => !isCard(s));
  const end = (s) => s.start + s.hold;
  // A moment inside a step, as a share of its spoken line (0 = first word, 1 = last word).
  const at = (s, f) => s.voice_start + f * s.voice_seconds;

  // ---------- the stage ----------
  film.innerHTML =
    '<div class="left"><div class="brand">BLESSLUXE</div><div class="who">' + esc(T.who) + ' · ' + esc(T.channel) + '</div>' +
    '<div class="foot">' + esc(T.flow_title) + '</div></div>' +
    '<div class="right"></div>' +
    '<div class="note">' + esc(T.note || 'Illustration · the words are the ones the shop sends') + '</div>' +
    '<div class="bar-track"><div class="bar-fill"></div></div>' +
    '<svg class="cursor" viewBox="0 0 44 44"><path d="M4 3 L4 33 L12 26 L18 40 L24 37 L18 24 L29 24 Z" fill="#fff" stroke="#141414" stroke-width="2.5" stroke-linejoin="round"/></svg>' +
    '<div class="touch"><i></i></div>';
  const left = film.querySelector('.left');
  const right = film.querySelector('.right');
  const cursor = film.querySelector('.cursor');
  const touch = film.querySelector('.touch');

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

  // ---------- captions: what is said, a few words at a time, each word lighting as it is spoken ----------
  // Word timings are not known, so they are shared out by length across the spoken line.
  function captions(box, s) {
    const words = String(s.say || '').split(/\s+/).filter(Boolean);
    if (!words.length || !s.voice_seconds) return;
    const chunks = [];
    let cur = [];
    words.forEach((w) => { cur.push(w); if (cur.length >= 6 || /[.,?!—:;]$/.test(w)) { chunks.push(cur); cur = []; } });
    if (cur.length) chunks.push(cur);
    const chars = words.reduce((n, w) => n + w.length + 1, 0);
    let t = s.voice_start;
    chunks.forEach((c, i) => {
      const line = el('<div class="capline">' + c.map((w) => '<span>' + esc(w) + '</span>').join(' ') + '</div>');
      box.appendChild(line);
      const len = c.reduce((n, w) => n + w.length + 1, 0), dur = s.voice_seconds * len / chars;
      tl.set(line, { opacity: 0, y: 18 }, 0);
      tl.to(line, { opacity: 1, y: 0, duration: 0.16, ease: 'power2.out' }, t);
      let wt = t;
      Array.from(line.children).forEach((sp, k) => {
        tl.set(sp, { color: 'var(--dim)' }, 0).to(sp, { color: 'var(--lit)', duration: 0.08, ease: 'none' }, wt);
        wt += dur * (c[k].length + 1) / len;
      });
      t += dur;
      // gone before the next one comes, so two lines never sit on top of each other
      const until = i < chunks.length - 1 ? t - 0.09 : end(s) - 0.3;
      tl.to(line, { opacity: 0, duration: 0.08, ease: 'none' }, until);
    });
  }

  // ---------- the words on the left, one block a step ----------
  shown.forEach((s, n) => {
    if (SOCIAL) {
      const b = el('<div class="lt"><div class="kicker">' + (ADVERT ? '' : 'Step ' + (n + 1) + ' · ') + esc(s.title) + '</div><div class="cap"></div></div>');
      left.appendChild(b);
      const k = b.querySelector('.kicker');
      tl.set(k, { opacity: 0, y: 30 }, 0).to(k, { opacity: 1, y: 0, duration: 0.5 }, s.start + 0.1);
      if (s !== steps[steps.length - 1]) tl.to(k, { opacity: 0, y: -20, duration: 0.3, ease: 'power2.in' }, end(s) - 0.35);
      captions(b.querySelector('.cap'), s);
      return;
    }
    const b = el('<div class="lt"><div class="step">' + (n + 1) + '<small>of ' + shown.length + '</small></div><h1>' + esc(s.title) + '</h1>' +
      '<p class="do">' + esc(s.do || '') + '</p>' + (s.tip ? '<div class="tip">' + esc(s.tip) + '</div>' : '') + '</div>');
    left.appendChild(b);
    const kids = Array.from(b.children);
    tl.set(kids, { opacity: 0, y: 46 }, 0);
    kids.forEach((k, i) => tl.to(k, { opacity: 1, y: 0, duration: 0.6 }, s.start + 0.15 + i * 0.14));
    if (s !== steps[steps.length - 1]) tl.to(kids, { opacity: 0, y: -26, duration: 0.35, ease: 'power2.in', stagger: 0.04 }, end(s) - 0.45);
  });

  // ---------- the title card, and an end card ----------
  steps.filter(isCard).filter((s) => !FULL.includes(s.picture.type)).forEach((s) => {
    const isEnd = s.picture.type === 'end';
    const words = s.title.split(' ').map((w) => '<span>' + esc(w) + ' </span>').join('');
    const card = el('<div class="titlecard' + (isEnd ? ' endcard' : '') + '"><div class="brand">BLESSLUXE</div><div class="rule"></div><h1>' + words + '</h1><p>' + esc(s.do || '') + '</p>' +
      '<div class="chips">' + (s.picture.chips || []).map((c) => '<span>' + esc(c) + '</span>').join('') + '</div>' + (SOCIAL ? '<div class="cap tcap"></div>' : '') + '</div>');
    film.appendChild(card);
    const q = (x) => card.querySelectorAll(x), t0 = s.start;
    tl.set(card, { opacity: 0 }, 0).to(card, { opacity: 1, duration: t0 ? 0.45 : 0.01 }, t0);
    tl.fromTo(q('.brand'), { opacity: 0, y: -20 }, { opacity: 1, y: 0, duration: 0.7 }, t0 + 0.15);
    tl.fromTo(q('.rule'), { scaleX: 0 }, { scaleX: 1, duration: 0.7, ease: 'power2.inOut' }, t0 + 0.3);
    tl.fromTo(q('h1 span'), { opacity: 0, y: 44 }, { opacity: 1, y: 0, duration: 0.5, stagger: 0.06 }, t0 + 0.35);
    tl.fromTo(q('p'), { opacity: 0, y: 30 }, { opacity: 1, y: 0, duration: 0.6 }, t0 + (isEnd ? 0.9 : 1.4));
    tl.fromTo(q('.chips span'), { opacity: 0, scale: 0.7 }, { opacity: 1, scale: 1, duration: 0.45, ease: 'back.out(2)', stagger: 0.14 }, t0 + 1.8);
    if (SOCIAL) captions(card.querySelector('.tcap'), s);
    if (end(s) < T.total - 0.01) {
      tl.to(card, { opacity: 0, scale: 1.04, duration: 0.45, ease: 'power2.in' }, end(s) - 0.4);
      tl.set(card, { visibility: 'hidden' }, end(s) + 0.1);
    }
  });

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
  const posts = {};   // a channel's posts by name, so a later step can EDIT one in place
  function bubble(m) {
    const mine = m.from === 'me';
    const b = el('<div class="m ' + (mine ? 'me' : 'them') + '">' + (m.forwarded ? '<span class="fw">Forwarded</span>' : '') +
      (m.photos ? '<div class="ph' + (m.photos === 1 ? ' one' : '') + '">' + '<span></span>'.repeat(m.photos) + '</div>' : '') + esc(m.text || '') +
      (m.button ? '<span class="mbtn">' + esc(m.button) + '</span>' : '') + '</div>');
    phone.inner.appendChild(b);
    if (m.post) posts[m.post] = b;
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
    // An edit changes a post already on the phone (a channel keeps one post per series true).
    const edits = s.picture.messages.filter((m) => m.edit && posts[m.post]).map((m) => {
      const b = posts[m.post];
      const ed = el('<div class="ed">' + esc(m.text || '') + (m.button ? '<span class="mbtn">' + esc(m.button) + '</span>' : '') + '<small>edited</small></div>');
      b.appendChild(ed);
      // the photo stays; only the words under it change
      const ph = b.querySelector('.ph');
      if (ph) ed.style.top = (ph.offsetTop + ph.offsetHeight + 4) + 'px';
      return { b, ed };
    });
    const fresh = s.picture.messages.filter((m) => !m.edit).filter(isNew);
    said = said.concat(fresh);
    return { s, edits, fresh: fresh.map((m) => ({ m, b: bubble(m) })), typed: s.picture.typing ? fresh.find((m) => m.from === 'me' && m.text) : null };
  });

  chatPlan.forEach(({ s, edits, fresh, typed }, k) => {
    edits.forEach(({ b, ed }) => {
      const t = at(s, 0.3);
      tl.set(ed, { opacity: 0 }, 0).to(ed, { opacity: 1, duration: 0.45 }, t);
      outline(b, t + 0.4, end(s) - 0.25);
    });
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
      if (s.picture.sub !== 'channel' && tTheirs - dotsFrom > 0.5) typing(b, dotsFrom, tTheirs);   // a channel posts; it doesn't type
      pop(b, tTheirs);
      if (m.highlight) outline(b, tTheirs + 0.5, off);
    });
  });

  // ---------- the shop on a phone: a series page, the checkout, an order ----------
  // A finger taps what the step says to tap; what it changes happens after the tap.
  function tapAt(target, t) {
    const c = centre(target);
    tl.set(touch, { x: c.x - 36, y: c.y - 36, scale: 1.25, opacity: 0 }, t - 0.4);
    tl.to(touch, { opacity: 1, scale: 1, duration: 0.25 }, t - 0.35);
    tl.to(touch, { scale: 0.82, duration: 0.1, ease: 'power2.in' }, t).to(touch, { scale: 1, duration: 0.2 }, t + 0.1);
    tl.fromTo(touch.querySelector('i'), { opacity: 0.8, scale: 1 }, { opacity: 0, scale: 2.2, duration: 0.5, ease: 'power2.out' }, t + 0.02);
    tl.to(touch, { opacity: 0, duration: 0.25 }, t + 0.45);
  }
  const SIZE_WORD = { open: 'Open', held: 'Held', paid: 'Paid', chosen: 'Chosen', out: 'Sold out' };
  const sizeFace = (z, state, who, label) => '<b>' + esc(z.size) + '</b><i>' + esc(label || SIZE_WORD[state]) + (who && (state === 'held' || state === 'paid') ? ' · ' + esc(who) : '') + '</i>';

  const shopSteps = steps.filter((s) => s.picture.type === 'shop');
  let shop = null;
  if (shopSteps.length) {
    const slot = el('<div class="slot"><div class="phone shopphone"><div class="sbar"><span>BLESSLUXE</span></div><div class="spages"></div></div></div>');
    right.appendChild(slot);
    shop = { slot, body: slot.querySelector('.phone'), pages: slot.querySelector('.spages') };
  }
  shopSteps.forEach((s) => {
    const p = s.picture;
    let h = '';
    if (p.page) h += '<div class="ptitle">' + esc(p.page) + '</div>';
    if (p.product) h += '<div class="prod blk"><div class="photo"></div><div class="pinfo"><h3>' + esc(p.product.title) + '</h3><div class="price">' + esc(p.product.price || '') + '</div><div class="pnote">' + esc(p.product.note || '') + '</div></div></div>';
    if (p.upload) h += '<div class="upload blk"><div class="drop"><span>' + esc(p.upload.text) + '</span><div class="shot"></div></div>' + (p.upload.tick ? '<div class="tick"><u><i>✓</i></u>' + esc(p.upload.tick) + '</div>' : '') + '</div>';
    if (p.picks) h += '<div class="picks blk">' + p.picks.map((k, i) => '<div class="pick" data-i="' + i + '"><div class="pp pp' + (i % 3) + '"></div><span>' + esc(k.label) + '</span><em>✓</em></div>').join('') + '</div>';
    if (p.mirror) h += '<div class="mirror"><div class="glass"></div><div class="sweep"></div><span>' + esc(p.mirror.label || '') + '</span></div>';
    if (p.meter) h += '<div class="meter blk"><div class="mlabel"><span class="mnum"><b class="was">' + p.meter.taken + '</b>' + (p.meter.to != null ? '<b class="now">' + p.meter.to + '</b>' : '') + '</span> of ' + p.meter.of + ' sizes taken</div><div class="mtrack"><div class="mfill"></div></div></div>';
    if (p.sizes) h += '<div class="sizes blk">' + p.sizes.map((z, i) => '<div class="sz s-' + z.state + '" data-i="' + i + '">' + sizeFace(z, z.state, z.who, z.label) +
      (z.becomes ? '<div class="szb s-' + z.becomes + '">' + sizeFace(z, z.becomes, z.who, z.becomes_label) + '</div>' : '') + '</div>').join('') + '</div>';
    if (p.banner) h += '<div class="banner tone-' + (p.banner.tone || 'gold') + '">' + esc(p.banner.text) + '</div>';
    if (p.lines) h += '<div class="lines blk">' + p.lines.map((l) => '<div class="ln"><span>' + esc(l[0]) + '</span><span>' + esc(l[1]) + '</span></div>').join('') +
      (p.total ? '<div class="ln tot"><span>' + esc(p.total[0]) + '</span><span>' + esc(p.total[1]) + '</span></div>' : '') + '</div>';
    if (p.options) h += '<div class="opts blk">' + p.options.map((o, i) => '<div class="opt" data-i="' + i + '"><u class="radio"><i></i></u><div><b>' + esc(o.label) + '</b><small>' + esc(o.sub || '') + '</small></div></div>').join('') + '</div>';
    if (p.code) h += '<div class="scode"><small>' + esc(p.code.label) + '</small><b>' + esc(p.code.value) + '</b></div>';
    if (p.button) h += '<div class="sbwrap' + (p.button.at != null ? '' : ' blk') + '"><span class="glow"></span><div class="sbtn' + (p.button.gold ? ' gold' : '') + '">' + esc(p.button.label) + '</div></div>';
    if (p.sheet) h += '<div class="sheet"><h4>' + esc(p.sheet.title) + '</h4>' + p.sheet.fields.map((f) => '<div class="fld"><small>' + esc(f[0]) + '</small><div class="fv">' + Array.from(f[1]).map((c) => '<span>' + esc(c) + '</span>').join('') + '</div></div>').join('') +
      (p.sheet.tick ? '<div class="tick"><u><i>✓</i></u>' + esc(p.sheet.tick) + '</div>' : '') + '<div class="sbwrap"><span class="glow"></span><div class="sbtn gold">' + esc(p.sheet.button) + '</div></div></div>';
    if (p.toast) h += '<div class="toast">✓ ' + esc(p.toast) + '</div>';
    const page = el('<div class="spage">' + h + '</div>');
    shop.pages.appendChild(page);
    const q = (x) => page.querySelector(x), qa = (x) => Array.from(page.querySelectorAll(x));
    const last = s === steps[steps.length - 1];

    // the page comes in; its parts rise one after another
    tl.set(page, { opacity: 0 }, 0).to(page, { opacity: 1, duration: 0.35 }, s.start + 0.05);
    if (!last) tl.to(page, { opacity: 0, duration: 0.3, ease: 'power1.in' }, end(s) - 0.3);
    const blocks = [q('.ptitle'), ...qa('.blk')].filter(Boolean);
    tl.set(blocks, { opacity: 0, y: 30 }, 0);
    blocks.forEach((b, i) => tl.to(b, { opacity: 1, y: 0, duration: 0.45 }, s.start + 0.15 + i * 0.12));

    // the meter: how full it is, and filling further when a size is taken
    let meterAt = null;
    if (p.meter) {
      const fill = q('.mfill');
      tl.set(fill, { scaleX: p.meter.taken / p.meter.of, transformOrigin: '0 50%' }, 0);
      if (p.meter.to != null) tl.set(q('.mnum .now'), { opacity: 0 }, 0);
    }
    // the size board
    (p.sizes || []).forEach((z, i) => {
      const cell = q('.sz[data-i="' + i + '"]'), when = at(s, z.at != null ? z.at : 0.3);
      if (z.tap) tapAt(cell, when);
      if (z.becomes) {
        const b = cell.querySelector('.szb');
        tl.set(b, { opacity: 0, scale: 0.8 }, 0).to(b, { opacity: 1, scale: 1, duration: 0.35, ease: 'back.out(2.4)' }, when + (z.tap ? 0.12 : 0));
        if (meterAt == null) meterAt = when + 0.2;
      }
    });
    if (p.meter && p.meter.to != null) {
      const t = meterAt != null ? meterAt : at(s, 0.45);
      tl.to(q('.mfill'), { scaleX: p.meter.to / p.meter.of, duration: 0.6, ease: 'power2.out' }, t);
      tl.to(q('.mnum .was'), { opacity: 0, y: -12, duration: 0.2 }, t).fromTo(q('.mnum .now'), { opacity: 0, y: 12 }, { opacity: 1, y: 0, duration: 0.25 }, t + 0.15);
    }
    // choices: the one to tap is tapped and lights
    (p.options || []).forEach((o, i) => {
      if (!o.tap) return;
      const opt = q('.opt[data-i="' + i + '"]'), t = at(s, 0.3);
      tapAt(opt, t);
      tl.set(opt.querySelector('.radio i'), { scale: 0 }, 0).to(opt.querySelector('.radio i'), { scale: 1, duration: 0.25, ease: 'back.out(3)' }, t + 0.1);
      tl.to(opt, { borderColor: '#B8963E', backgroundColor: '#fffaf0', duration: 0.25 }, t + 0.1);
    });
    if (p.banner) {
      const b = q('.banner');
      tl.set(b, { opacity: 0, y: 20, scale: 0.97 }, 0).to(b, { opacity: 1, y: 0, scale: 1, duration: 0.45, ease: 'back.out(1.6)' }, at(s, p.banner.at != null ? p.banner.at : 0.6));
    }
    if (p.code) {
      const c = q('.scode'), t = at(s, p.code.at != null ? p.code.at : 0.4);
      tl.set(c, { opacity: 0, y: 24 }, 0).to(c, { opacity: 1, y: 0, duration: 0.45 }, t);
      tl.fromTo(c.querySelector('b'), { letterSpacing: '0.5em', opacity: 0 }, { letterSpacing: '0.12em', opacity: 1, duration: 0.7, ease: 'power3.out' }, t + 0.2);
    }
    // a photo is chosen, then the 18+ box ticked
    if (p.upload) {
      const drop = q('.drop'), shot = q('.shot'), t = at(s, 0.25);
      tapAt(drop, t);
      tl.set(shot, { opacity: 0, scale: 0.9 }, 0).to(shot, { opacity: 1, scale: 1, duration: 0.5, ease: 'power3.out' }, t + 0.2);
      const tk = page.querySelector('.upload .tick');
      if (tk) { const tt = at(s, 0.75); tapAt(tk.querySelector('u'), tt); tl.set(tk.querySelector('i'), { scale: 0 }, 0).to(tk.querySelector('i'), { scale: 1, duration: 0.25, ease: 'back.out(3)' }, tt + 0.1); }
    }
    // pieces picked one after another
    (p.picks || []).filter((k) => k.tap).forEach((k, n) => {
      const i = p.picks.indexOf(k), card = q('.pick[data-i="' + i + '"]'), t = at(s, 0.2 + n * 0.25);
      tapAt(card, t);
      tl.set(card.querySelector('em'), { scale: 0 }, 0).to(card.querySelector('em'), { scale: 1, duration: 0.25, ease: 'back.out(3)' }, t + 0.1);
      tl.to(card, { borderColor: '#B8963E', duration: 0.2 }, t + 0.1);
    });
    // the mirror: the fitting appears, light passing across it
    if (p.mirror) {
      const m = q('.mirror'), t = at(s, 0.15);
      tl.set(m, { opacity: 0, scale: 0.94 }, 0).to(m, { opacity: 1, scale: 1, duration: 0.7, ease: 'power3.out' }, t);
      tl.fromTo(m.querySelector('.sweep'), { xPercent: -120 }, { xPercent: 220, duration: 1.4, ease: 'power2.inOut' }, t + 0.4);
    }
    // the button: appears when its moment comes, and is pressed when the step says so
    let after = null;
    if (p.button) {
      const w = q('.sbwrap'), b = w.querySelector('.sbtn'), glow = w.querySelector('.glow');
      if (p.button.at != null) tl.set(w, { opacity: 0, y: 24 }, 0).to(w, { opacity: 1, y: 0, duration: 0.4 }, at(s, p.button.at));
      if (p.button.tap) {
        const t = at(s, p.button.tap_at != null ? p.button.tap_at : 0.72);
        tapAt(b, t);
        tl.to(b, { scale: 0.95, duration: 0.1, ease: 'power2.in' }, t).to(b, { scale: 1, duration: 0.3, ease: 'back.out(3)' }, t + 0.12);
        tl.set(glow, { opacity: 0 }, 0).to(glow, { opacity: 0.8, duration: 0.15 }, t + 0.05).to(glow, { opacity: 0, duration: 0.8 }, t + 0.3);
        after = t + 0.45;
      }
    }
    // the hold form slides up, fills itself in, is ticked and sent
    if (p.sheet) {
      const sh = q('.sheet'), chars = qa('.fv span'), btn = sh.querySelector('.sbtn');
      const up = at(s, 0.05), from = at(s, 0.18), to = at(s, 0.62), tick = at(s, 0.7), send = at(s, 0.82);
      tl.set(sh, { yPercent: 105 }, 0).to(sh, { yPercent: 0, duration: 0.5, ease: 'power3.out' }, up);
      tl.set(chars, { opacity: 0 }, 0);
      chars.forEach((c, i) => tl.set(c, { opacity: 1 }, from + (to - from) * i / chars.length));
      const tk = sh.querySelector('.tick');
      if (tk) { tapAt(tk.querySelector('u'), tick); tl.set(tk.querySelector('i'), { scale: 0 }, 0).to(tk.querySelector('i'), { scale: 1, duration: 0.25, ease: 'back.out(3)' }, tick + 0.1); }
      tapAt(btn, send);
      tl.to(btn, { scale: 0.95, duration: 0.1 }, send).to(btn, { scale: 1, duration: 0.25 }, send + 0.12);
      tl.to(sh, { yPercent: 105, duration: 0.4, ease: 'power2.in' }, send + 0.35);
      after = send + 0.6;
    }
    if (p.toast) {
      const t = q('.toast'), when = after != null ? after : at(s, 0.85);
      tl.set(t, { opacity: 0, y: -30 }, 0).to(t, { opacity: 1, y: 0, duration: 0.4, ease: 'back.out(1.8)' }, when);
    }
  });

  // ---------- an advert's full-screen pictures ----------
  // Each wipes up over whatever was there, does its one thing in time with the voice, and leaves.
  function full(s, cls, html) {
    const card = el('<div class="full ' + cls + '">' + html + '</div>');
    film.appendChild(card);
    const t0 = s.start;
    tl.set(card, { visibility: 'hidden' }, 0);
    tl.set(card, { visibility: 'visible', clipPath: 'inset(100% 0% 0% 0%)' }, t0);
    tl.to(card, { clipPath: 'inset(0% 0% 0% 0%)', duration: t0 ? 0.38 : 0.01, ease: 'power3.inOut' }, t0);
    if (end(s) < T.total - 0.01) tl.set(card, { visibility: 'hidden' }, end(s) + 0.4);
    return card;
  }
  // "*word*" is said with weight: gold on dark, white on gold.
  const words = (line) => line.split(/\s+/).filter(Boolean).map((w) => {
    const strong = w.startsWith('*');
    return '<span class="kw' + (strong ? ' em' : '') + '">' + esc(w.replace(/\*/g, '')) + '</span>';
  }).join(' ');

  steps.filter((s) => FULL.includes(s.picture.type)).forEach((s) => {
    const p = s.picture;
    if (p.type === 'kinetic') {
      // a sentence that is "*open*" carries on: emphasis may span words written "*women*, *men*"
      const lines = (p.lines || []).map((l) => l.replace(/\*([^*]+)\*/g, (m, x) => x.split(' ').map((w) => '*' + w + '*').join(' ')));
      const longest = Math.max(...lines.map((l) => l.replace(/\*/g, '').length), 4);
      const size = Math.max(84, Math.min(170, Math.round((PORTRAIT ? 900 : 1500) / (0.52 * longest))));
      const card = full(s, 'kinetic bg-' + (p.bg || 'ink'),
        '<div class="kbrand">BLESSLUXE</div><div class="kblock" style="font-size:' + size + 'px">' + lines.map((l) => '<div class="kl">' + words(l) + '</div>').join('') + '<i class="kbar"></i></div>');
      const ws = Array.from(card.querySelectorAll('.kw')), block = card.querySelector('.kblock');
      const span = Math.min(0.8, 0.25 + ws.length * 0.08);
      ws.forEach((w, i) => {
        const t = at(s, ws.length > 1 ? (i / (ws.length - 1)) * span : 0) - 0.05;
        const em = w.classList.contains('em');
        tl.set(w, { opacity: 0, y: em ? 0 : 70, scale: em ? 1.9 : 1, filter: 'blur(10px)' }, 0);
        tl.to(w, { opacity: 1, y: 0, scale: 1, filter: 'blur(0px)', duration: em ? 0.32 : 0.36, ease: em ? 'back.out(2.4)' : 'power3.out' }, t);
        if (em) tl.fromTo(block, { x: 0 }, { keyframes: [{ x: -7 }, { x: 6 }, { x: -3 }, { x: 0 }], duration: 0.22, ease: 'none' }, t + 0.18);
      });
      tl.fromTo(block, { scale: 1 }, { scale: 1.05, duration: s.hold, ease: 'none' }, s.start);
      tl.fromTo(card.querySelector('.kbar'), { scaleX: 0 }, { scaleX: 1, duration: 0.5, ease: 'power2.inOut' }, at(s, span) + 0.2);
      tl.fromTo(card.querySelector('.kbrand'), { opacity: 0, letterSpacing: '0.1em' }, { opacity: 1, letterSpacing: '0.34em', duration: 0.8 }, s.start + 0.1);
    }
    if (p.type === 'ask') {
      // The question, as someone would type it: a big bubble pops up, a "?" swings behind it.
      const card = full(s, 'askcard', '<div class="kbrand">BLESSLUXE</div><div class="qmark">?</div><div class="qb"><span class="qtxt">' + esc(p.text) + '</span><i class="qtail"></i></div><div class="qdots"><u></u><u></u><u></u></div>');
      const qb = card.querySelector('.qb'), qm = card.querySelector('.qmark'), dots = card.querySelectorAll('.qdots u');
      tl.set(qb, { opacity: 0, scale: 0.4, y: 120, transformOrigin: '15% 100%' }, 0).set(qm, { opacity: 0, rotation: -30, scale: 0.6 }, 0).set(dots, { opacity: 0 }, 0);
      tl.to(qm, { opacity: 0.16, rotation: 8, scale: 1, duration: 0.9, ease: 'elastic.out(1, 0.5)' }, s.start + 0.05);
      tl.to(qb, { opacity: 1, scale: 1, y: 0, duration: 0.55, ease: 'back.out(2.2)' }, s.start + 0.12);
      tl.to(qm, { rotation: -6, duration: s.hold, ease: 'sine.inOut' }, s.start + 0.9);
      tl.to(dots, { opacity: 1, duration: 0.2, stagger: 0.12 }, at(s, 0.75));
      dots.forEach((d, i) => tl.fromTo(d, { y: 0 }, { keyframes: [{ y: -14 }, { y: 0 }], duration: 0.45, repeat: 3, ease: 'sine.inOut' }, at(s, 0.75) + i * 0.12));
    }
    if (p.type === 'numbered') {
      // The answer as steps: each big gold number lands with the voice, its words slide in beside it.
      const items = p.items || [];
      const card = full(s, 'numcard', '<div class="kbrand">BLESSLUXE</div>' + (p.title ? '<div class="ntitle">' + esc(p.title) + '</div>' : '') + '<div class="nlist">' +
        items.map((x, i) => '<div class="ni"><b>' + (i + 1) + '</b><span>' + esc(x) + '</span></div>').join('') + '</div>');
      const rows = Array.from(card.querySelectorAll('.ni')), title = card.querySelector('.ntitle');
      if (title) tl.fromTo(title, { opacity: 0, y: 30 }, { opacity: 1, y: 0, duration: 0.45 }, s.start + 0.15);
      rows.forEach((r, i) => {
        const t = at(s, 0.02 + i * (0.86 / rows.length));
        const b = r.querySelector('b'), sp = r.querySelector('span');
        tl.set(b, { opacity: 0, scale: 2.4 }, 0).set(sp, { opacity: 0, x: 80 }, 0).set(r, { opacity: 0.0 }, 0);
        tl.set(r, { opacity: 1 }, t);
        tl.to(b, { opacity: 1, scale: 1, duration: 0.35, ease: 'back.out(2.6)' }, t);
        tl.to(sp, { opacity: 1, x: 0, duration: 0.45 }, t + 0.1);
        if (i) tl.to(rows[i - 1], { opacity: 0.55, duration: 0.3 }, t);
      });
      if (rows.length) tl.to(rows.slice(0, -1), { opacity: 1, duration: 0.3 }, end(s) - 1);
    }
    if (p.type === 'cards') {
      const subs = p.subs || [];
      const card = full(s, 'cardsfan', '<div class="kbrand">BLESSLUXE</div><div class="fan">' + (p.items || []).map((x, i) =>
        '<div class="fc fc' + i + '"><div class="fpic"></div><b>' + esc(x) + '</b><i>' + esc(subs[i] || '') + '</i></div>').join('') + '</div>');
      const cs = Array.from(card.querySelectorAll('.fc'));
      cs.forEach((c, i) => {
        const rot = (i - (cs.length - 1) / 2) * 7, t = at(s, 0.04 + i * (0.8 / cs.length));
        tl.set(c, { opacity: 0, y: 500, rotation: rot * 3, scale: 0.8 }, 0);
        tl.to(c, { opacity: 1, y: 0, rotation: rot, scale: 1, duration: 0.6, ease: 'back.out(1.6)' }, t);
      });
      tl.fromTo(card.querySelector('.fan'), { y: 0 }, { y: -30, duration: s.hold, ease: 'none' }, s.start);
    }
    if (p.type === 'split') {
      const side = (x, cls, mark) => '<div class="sp ' + cls + '"><h3>' + esc(x.title) + '</h3>' + x.items.map((it) => '<div class="si"><u>' + mark + '</u><span>' + esc(it) + '</span></div>').join('') + '</div>';
      const card = full(s, 'splitcard', side(p.left, 'them', '✕') + '<div class="vs">vs</div>' + side(p.right, 'us', '✓'));
      const L = Array.from(card.querySelectorAll('.them .si')), R = Array.from(card.querySelectorAll('.us .si'));
      const [hl, hr] = card.querySelectorAll('h3'), vs = card.querySelector('.vs'), them = card.querySelector('.them'), us = card.querySelector('.us');
      tl.set([hl, hr, ...L, ...R], { opacity: 0, x: -60 }, 0).set(vs, { opacity: 0, scale: 0.3 }, 0).set(us, { opacity: 0, y: 40 }, 0);
      tl.to(hl, { opacity: 1, x: 0, duration: 0.4 }, s.start + 0.2);
      L.forEach((r, i) => tl.to(r, { opacity: 1, x: 0, duration: 0.4 }, at(s, 0.04 + i * 0.13)));
      tl.to(vs, { opacity: 1, scale: 1, duration: 0.4, ease: 'back.out(3)' }, at(s, 0.43));
      tl.to(them, { opacity: 0.45, duration: 0.5 }, at(s, 0.47)).to(us, { opacity: 1, y: 0, duration: 0.45 }, at(s, 0.47));
      tl.to(hr, { opacity: 1, x: 0, duration: 0.4 }, at(s, 0.48));
      R.forEach((r, i) => {
        const t = at(s, 0.52 + i * 0.15);
        tl.to(r, { opacity: 1, x: 0, duration: 0.4 }, t);
        tl.fromTo(r.querySelector('u'), { scale: 0.2 }, { scale: 1, duration: 0.4, ease: 'back.out(3)' }, t + 0.1);
      });
    }
    if (p.type === 'board') {
      const sz = p.sizes || [];
      const card = full(s, 'boardcard', '<div class="kbrand">BLESSLUXE</div><div class="bcount"><b>0</b> of ' + sz.length + ' sizes taken</div><div class="bmeter"><i></i></div><div class="bgrid">' +
        sz.map(([z, who]) => '<div class="bt"><b>' + esc(z) + '</b><em>Open</em><span class="held"><b>' + esc(z) + '</b><em>Held · ' + esc(who) + '</em></span></div>').join('') +
        '</div><div class="stamp">' + esc(p.stamp || 'Full') + '</div>');
      const tiles = Array.from(card.querySelectorAll('.bt')), count = card.querySelector('.bcount b'), fill = card.querySelector('.bmeter i'), stamp = card.querySelector('.stamp');
      tl.set(fill, { scaleX: 0 }, 0).set(stamp, { opacity: 0, scale: 3, rotation: -14 }, 0);
      tiles.forEach((t, i) => {
        const h = t.querySelector('.held'), when = at(s, 0.04 + i * (0.72 / tiles.length));
        tl.set(t, { opacity: 0, y: 60 }, 0).to(t, { opacity: 1, y: 0, duration: 0.4 }, s.start + 0.15 + i * 0.07);
        tl.set(h, { opacity: 0, scale: 0.6 }, 0).to(h, { opacity: 1, scale: 1, duration: 0.35, ease: 'back.out(2.6)' }, when);
        tl.set(count, { textContent: String(i + 1) }, when);
        tl.to(fill, { scaleX: (i + 1) / tiles.length, duration: 0.35 }, when);
      });
      tl.to(stamp, { opacity: 1, scale: 1, duration: 0.3, ease: 'power4.in' }, at(s, 0.9));
      tl.fromTo(card.querySelector('.bgrid'), { x: 0 }, { keyframes: [{ x: -12 }, { x: 10 }, { x: -5 }, { x: 0 }], duration: 0.25, ease: 'none' }, at(s, 0.9) + 0.3);
    }
  });

  // ---------- who is on the stage when ----------
  const props = [];   // {from, to, node} in order — consecutive steps on the same thing are one appearance
  steps.forEach((s) => {
    const t = s.picture.type;
    let node = null, sc = null;
    if (t === 'screen') { sc = screen(s); node = sc.win; }
    if (t === 'chat') node = phone.body;
    if (t === 'shop') node = shop.body;
    if (!node) return;
    const prev = props[props.length - 1];
    if (prev && prev.node === node && !sc && Math.abs(prev.to - s.start) < 0.01) prev.to = end(s);
    else props.push({ from: s.start, to: end(s), node, s, sc });
  });
  props.forEach((p, i) => {
    const isPhone = p.node === phone?.body || p.node === shop?.body;
    tl.set(p.node, { opacity: 0, y: isPhone ? 140 : 60, scale: isPhone ? 0.96 : 0.98 }, 0);
    if (i) tl.set(p.node, { y: isPhone ? 140 : 60, scale: isPhone ? 0.96 : 0.98 }, p.from);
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
