/* What is Newsletter? A coffee roaster, a growing list, and a bill that stops growing with it. */
const S = (n) => '/docs/img/shots/' + n + '.webp';
boot({
  scenes: [
    { d: 5.2, draw(t) {
      brandMark(640, 230, 2.2, { p: P(t, .2, 1.0, E.lin) });
      heading('Meet Newsletter.', 640, 420, t, .9, { size: 88 });
      text('newsletters, automations and reports — with the list on your own server', 640, 492, { font: F.hand(38), align: 'center', c: C.ink2, p: P(t, 1.8, 3.0, E.lin) });
    } },
    { d: 8.2, draw(t) {
      building(80, 170, 230, 300, { p: P(t, .1, .6), sign: 'Acme Coffee' });
      const n = Math.round(lerp(2000, 25000, P(t, 1.2, 4.6, E.lin)));
      counter(560, 260, 2000, 25000, P(t, 1.2, 4.6, E.lin), { size: 76, p: P(t, 1.0, 1.3) });
      text('subscribers', 560, 310, { font: F.hand(36), align: 'center', p: P(t, 1.2, 1.8, E.lin) });
      bars(400, 380, 320, 140, [.15, .22, .3, .42, .55, .7, .9], { p: P(t, 1.4, 4.4), colors: Array(7).fill(C.amber) });
      text('the monthly bill', 560, 560, { font: F.hand(30), align: 'center', c: C.ink2, p: P(t, 3.0, 3.6, E.lin) });
      cloud(1040, 230, 1.1, { p: P(t, 2.0, 2.5), label: 'a mailing SaaS', font: F.hand(30) });
      text('your list lives here', 1040, 350, { font: F.hand(32), align: 'center', p: P(t, 3.4, 4.0, E.lin) });
      text('priced per contact', 1040, 395, { font: F.hand(32), align: 'center', c: C.red, p: P(t, 3.9, 4.5, E.lin) });
      caption('The list grows. So does the bill — on someone else’s servers.', t, .9, 8.2, { hl: 'So does the bill', size: 31 });
    } },
    { d: 8.6, draw(t) {
      const map = screen(60, 70, 760, 490, { p: P(t, .1, .5), img: S('composer-blocks'), url: 'newsletter.acme.coffee/messages/…', focus: [.74, .45, 1.55], k: P(t, 1.0, 2.2) });
      if (t > 2.6) { const [x, y] = map(.7, .755); ring(x, y, 90, 30, { p: P(t, 2.6, 3.2), c: C.limeInk }); }
      note(870, 130, 350, 110, ['heading, text, picture,', 'button, two columns'], { p: P(t, 2.2, 2.7), rot: .03 });
      note(880, 290, 330, 110, ['the preview follows', 'as you type'], { p: P(t, 3.2, 3.7), rot: -.03, fill: C.limeSoft });
      note(870, 440, 350, 90, ['your brand kit, set once'], { p: P(t, 4.2, 4.7), rot: .02, fill: C.cyanSoft });
      caption('Write in blocks and see the email as it will arrive.', t, .9, 8.6, { hl: 'as it will arrive.' });
    } },
    { d: 8.4, draw(t) {
      const map = screen(60, 70, 760, 490, { p: P(t, .1, .5), img: S('segment'), url: 'newsletter.acme.coffee/segments/…', focus: [.55, .5, 1.35], k: P(t, .9, 2.0) });
      if (t > 2.3) { const [x, y] = map(.55, .675); ring(x, y, 210, 30, { p: P(t, 2.3, 3.0), c: C.limeInk }); }
      text('Pro customers', 1040, 180, { font: F.title(34, 800), align: 'center', p: P(t, 2.8, 3.3) });
      text('in Milan', 1040, 225, { font: F.title(34, 800), align: 'center', p: P(t, 3.0, 3.5) });
      counter(1040, 340, 0, 5, P(t, 3.4, 4.4), { size: 90, p: P(t, 3.3, 3.6) });
      text('matching right now', 1040, 390, { font: F.hand(32), align: 'center', c: C.ink2, p: P(t, 3.8, 4.5, E.lin) });
      caption('Describe who should get it: the segment follows the rules.', t, .9, 8.4, { hl: 'follows the rules.', size: 31 });
    } },
    { d: 8.4, draw(t) {
      const map = screen(60, 70, 760, 490, { p: P(t, .1, .5), img: S('automation'), url: 'newsletter.acme.coffee/automations/…', focus: [.4, .72, 1.4], k: P(t, .9, 2.0) });
      const steps = [['someone confirms', C.card], ['welcome email', C.limeSoft], ['wait 2 days', C.amberSoft], ['brewing tips', C.limeSoft]];
      steps.forEach(([l, f], i) => { chip(1040, 150 + i * 95, l, { p: P(t, 2.0 + i * .45, 2.4 + i * .45), align: 'center', size: 24, fill: f }); if (i) arrow(1040, 150 + (i - 1) * 95 + 25, 1040, 150 + i * 95 - 25, { p: P(t, 1.9 + i * .45, 2.3 + i * .45), bend: 0 }); });
      caption('A welcome series that runs on each person’s own clock.', t, .9, 8.4, { hl: 'each person’s own clock.', size: 31 });
    } },
    { d: 9.0, draw(t) {
      server(60, 170, 180, 210, { p: P(t, .1, .5), mood: 'happy' }); brandMark(150, 150, .5, { p: P(t, .4, .8) });
      ['Amazon SES', 'Postmark', 'any SMTP'].forEach((l, i) => chip(380, 180 + i * 70, l, { p: P(t, .6 + i * .2, 1.0 + i * .2), align: 'center', size: 21, fill: C.card }));
      for (let i = 0; i < 4; i++) { const k = ((t * .5 + i / 4) % 1); if (t > 1.4 && t < 4.4) envelope(480 + k * 120, 180 + i * 50 - k * 30, .32, { p: 1 }); }
      text('your mail provider,', 300, 450, { font: F.hand(32), align: 'center', p: P(t, 1.2, 1.9, E.lin) });
      text('at its own price', 300, 492, { font: F.hand(32), align: 'center', c: C.ink2, p: P(t, 1.6, 2.3, E.lin) });
      const map = screen(620, 70, 620, 420, { p: P(t, 2.0, 2.5), img: S('message-report'), url: 'reports', focus: [.62, .28, 1.6], k: P(t, 2.6, 3.6), bar: 30 });
      if (t > 4.0) { const [x, y] = map(.43, .3); ring(x, y, 90, 40, { p: P(t, 4.0, 4.6), c: C.limeInk }); }
      caption('Sent through your provider. Opens and clicks come back as reports.', t, .9, 9.0, { hl: 'come back as reports.', size: 30 });
    } },
    { d: 7.0, draw(t) {
      const cols = [['the list is yours', () => house(250, 260, 1.4, { p: P(t, .2, .7), roof: C.lime }), 'on your server, in your database'], ['GDPR built in', () => shield(640, 250, 1.0, { p: P(t, .6, 1.1) }), 'consent, unsubscribe, erasure'], ['no price per contact', () => priceTag(1030, 250, 'per contact', '€0', { p: P(t, 1.0, 1.5), w: 250 }), 'grow the list, not the bill']];
      cols.forEach(([h, draw, sub], i) => { draw(); text(h, 250 + i * 390, 420, { font: F.title(32, 800), align: 'center', p: P(t, .5 + i * .4, 1.0 + i * .4) }); text(sub, 250 + i * 390, 465, { font: F.hand(30), align: 'center', c: C.ink2, p: P(t, .9 + i * .4, 1.6 + i * .4, E.lin) }); });
      caption('Your list, the GDPR built in, and no price per contact.', t, .9, 7.0, { hl: 'no price per contact.' });
    } },
    { d: 5.6, draw(t) { endCard(t, 'Send newsletters. Keep the list.', 'free and open source · self-hosted · for Laravel', { size: 54, ul: 'Keep the list.' }); } },
  ],
}, [S('composer-blocks'), S('segment'), S('automation'), S('message-report')]);
