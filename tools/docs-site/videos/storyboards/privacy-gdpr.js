/* Privacy and the GDPR in Newsletter: consent, choice, rights, tracking, retention, ownership. */
boot({
  scenes: [
    { d: 4.8, draw(t) {
      titleCard(t, 'Privacy & GDPR', 'A list you can defend.', { sub: 'consent you can prove, rights in one click, data that stays home', ul: 'defend.', size: 74 });
    } },
    { d: 8.6, draw(t) {
      person(170, 250, 1.0, { p: P(t, .1, .6), hair: 'long', shirt: C.cyan, hairC: C.skin3, mood: 'happy' });
      browser(320, 130, 300, 220, { p: P(t, .5, 1.0), url: 'sign-up' });
      chip(470, 230, 'Subscribe', { p: P(t, .9, 1.3), align: 'center', size: 22, fill: C.lime });
      arrow(640, 240, 760, 240, { p: P(t, 1.5, 2.0), bend: -.2 });
      envelope(840, 240, .9, { p: P(t, 1.9, 2.4) });
      text('confirm?', 840, 320, { font: F.hand(32), align: 'center', p: P(t, 2.3, 2.9, E.lin) });
      check(1000, 240, 1.2, { p: P(t, 3.0, 3.4) });
      ledger(240, 420, [{ t: 'asked', s: '10:02 · from 93.4.x.x' }, { t: 'confirmed', s: '10:05 · from 93.4.x.x' }], { p: P(t, 3.6, 4.8, E.lin), bw: 330, bh: 96, gap: 60 });
      text('proof of consent, both steps', 1030, 470, { font: F.hand(32), align: 'center', c: C.ink2, p: P(t, 4.8, 5.6, E.lin) });
      caption('Double opt-in, with both steps kept as proof of consent.', t, 1.0, 8.6, { hl: 'proof of consent.', size: 31 });
    } },
    { d: 8.6, draw(t) {
      browser(80, 110, 460, 380, { p: P(t, .1, .6), url: 'preferences' });
      ['Technology', 'Leisure', 'Offers'].forEach((l, i) => { toggle(160, 210 + i * 70, i === 2 ? 1 - P(t, 2.0, 2.4) : 1, { p: P(t, .5 + i * .2, .9 + i * .2) }); text(l, 220, 220 + i * 70, { font: F.title(26, 700), p: P(t, .6 + i * .2, 1.0 + i * .2, E.lin) }); });
      chip(310, 440, 'take a break for a month', { p: P(t, 2.6, 3.0), align: 'center', size: 20, fill: C.amberSoft });
      chip(860, 170, 'one-click unsubscribe', { p: P(t, 3.2, 3.6), align: 'center', size: 26, fill: C.limeSoft, icon: 'check' });
      text('in every message (RFC 8058)', 860, 230, { font: F.hand(30), align: 'center', c: C.ink2, p: P(t, 3.6, 4.2, E.lin) });
      text('leave one category,', 860, 330, { font: F.hand(36), align: 'center', p: P(t, 4.4, 5.0, E.lin) });
      text('or everything, one button away', 860, 380, { font: F.hand(36), align: 'center', p: P(t, 4.8, 5.4, E.lin) });
      caption('A preference centre in their language: choose, pause, leave.', t, 1.0, 8.6, { hl: 'choose, pause, leave.', size: 31 });
    } },
    { d: 9.0, draw(t) {
      doc(100, 120, 260, 300, { p: P(t, .1, .6), title: 'anna.json', lines: 10 });
      text('Download everything', 230, 470, { font: F.hand(34), align: 'center', p: P(t, .6, 1.2, E.lin) });
      text('we hold', 230, 510, { font: F.hand(34), align: 'center', p: P(t, .8, 1.4, E.lin) });
      const er = P(t, 2.2, 3.2, E.lin);
      card(470, 140, 340, 260, { p: P(t, 1.6, 2.1), title: 'Anna Rossi', sub: 'anna@example.com', lines: 6 });
      if (t > 2.2) { ctx.save(); ctx.globalAlpha = .92; ctx.fillStyle = C.paper; ctx.fillRect(470, 140, 345 * er, 265); ctx.restore(); }
      text('Erase personal data', 640, 470, { font: F.hand(34), align: 'center', p: P(t, 2.0, 2.6, E.lin) });
      text('numbers stay, tied to nobody', 640, 510, { font: F.hand(30), align: 'center', c: C.ink2, p: P(t, 3.2, 3.9, E.lin) });
      safe(1060, 270, .9, { p: P(t, 3.8, 4.4), label: 'suppression list' });
      text('#a91f… a keyed hash, not an address', 1060, 470, { font: F.mono(16), align: 'center', c: C.muted, p: P(t, 4.6, 5.4, E.lin) });
      caption('Access, portability, erasure: a person’s rights in one click.', t, 1.0, 9.0, { hl: 'in one click.', size: 31 });
    } },
    { d: 8.4, draw(t) {
      text('Tracking', 260, 150, { font: F.title(44, 800), align: 'center', p: P(t, .1, .6) });
      const m = [['Full', 'who, when, which mail app'], ['Without details', 'no IP, no user agent'], ['Off', 'no pixel, no rewritten links']];
      const sel = t < 2.6 ? 0 : t < 4.2 ? 1 : 2;
      m.forEach(([l, s], i) => { card(80, 190 + i * 110, 380, 92, { p: P(t, .4 + i * .3, .8 + i * .3), title: l, sub: s, fill: i === sel ? C.limeSoft : C.card }); });
      clock(800, 260, 90, { p: P(t, 1.0, 1.5), angle: t * 4 });
      text('retention you choose,', 800, 420, { font: F.hand(36), align: 'center', p: P(t, 2.0, 2.6, E.lin) });
      text('then deleted every night', 800, 465, { font: F.hand(36), align: 'center', p: P(t, 2.4, 3.0, E.lin) });
      house(1120, 270, 1.1, { p: P(t, 4.6, 5.1), roof: C.lime }); brandMark(1120, 285, .5, { p: P(t, 5.0, 5.4) });
      text('your server', 1120, 400, { font: F.hand(32), align: 'center', p: P(t, 5.2, 5.8, E.lin) });
      caption('You decide what is tracked and how long it is kept.', t, 1.0, 8.4, { hl: 'You decide', size: 31 });
    } },
    { d: 6.0, draw(t) { endCard(t, 'Your list. Your server. Your rules.', 'the GDPR toolkit is built in, not bolted on', { size: 52, ul: 'Your rules.' }); } },
  ],
});
