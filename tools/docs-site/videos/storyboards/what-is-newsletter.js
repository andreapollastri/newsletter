/* What is Newsletter? The main explainer (home page). */
boot({
  scenes: [
    { d: 5.4, draw(t) {
      brandMark(640, 240, 2.3, { p: P(t, .2, 1.1, E.lin) });
      heading('Meet Newsletter.', 640, 430, t, 1.0, { size: 88 });
      text('a complete newsletter system for Laravel, on your own server', 640, 500, { font: F.hand(40), align: 'center', c: C.ink2, p: P(t, 1.9, 3.0, E.lin) });
      sparkle(450, 190, 1, { p: P(t, 1.4, 1.8) }); sparkle(830, 300, .8, { p: P(t, 1.6, 2.0) });
    } },
    { d: 8.4, draw(t) {
      person(220, 260, 1.1, { p: P(t, .1, .6), laptop: true, hair: 'bun', shirt: C.lime, mood: t > 4 ? 'worried' : 'happy', hairC: C.skin3 });
      cloud(640, 200, 1.2, { p: P(t, .8, 1.3), label: 'a mailing SaaS', font: F.hand(32) });
      const n = Math.floor(lerp(2000, 25000, P(t, 2.0, 5.0, E.lin)));
      priceTag(640, 400, n.toLocaleString('en') + ' contacts', '$$$ / month', { p: P(t, 1.8, 2.3), w: 300 });
      for (let i = 0; i < 5; i++) dot(470 + i * 70, 560, 9, C.lime, P(t, 3.0 + i * .2, 3.3 + i * .2));
      text('your list, on their servers', 1000, 180, { font: F.hand(34), align: 'center', p: P(t, 3.0, 3.8, E.lin) });
      text('their price, per contact', 1000, 240, { font: F.hand(34), align: 'center', p: P(t, 3.6, 4.4, E.lin) });
      text('their rules on your data', 1000, 300, { font: F.hand(34), align: 'center', p: P(t, 4.2, 5.0, E.lin) });
      caption('Your subscribers live on someone else’s servers, at their price.', t, 1.0, 8.4, { hl: 'someone else’s servers', size: 30 });
    } },
    { d: 8.6, draw(t) {
      const blocks = [['Heading', C.limeSoft], ['Text', C.card], ['Picture', C.cyanSoft], ['Button', C.amberSoft], ['Columns', C.card]];
      blocks.forEach(([l, f], i) => chip(80, 150 + i * 70, l, { p: P(t, .2 + i * .2, .6 + i * .2), size: 22, fill: f }));
      const k = P(t, 1.6, 2.6, E.inOut);
      if (t > 1.6 && t < 2.8) chip(lerp(80, 470, k), lerp(360, 300, k), 'Button', { size: 22, fill: C.amberSoft });
      browser(400, 110, 420, 400, { p: P(t, .4, 1.0), url: 'preview' });
      shape(SH.rect(440, 170, 340, 40, 6, 3), { p: P(t, .9, 1.3), fill: C.limeSoft, w: 2.4, dx: 0, dy: 0 });
      for (let i = 0; i < 4; i++) stroke([[440, 240 + i * 22], [440 + 300 * (.6 + .4 * Math.abs(ihash(i, 2, 2))), 240 + i * 22]], { w: 2.4, c: C.muted, p: P(t, 1.0, 1.4) });
      shape(SH.rect(540, 360, 140, 44, 22, 3), { p: P(t, 2.7, 3.0), fill: C.lime, w: 2.4, dx: 0, dy: 0 });
      phone(1000, 300, 1.6, { p: P(t, 3.2, 3.7) });
      text('as it arrives, on a phone too', 1000, 470, { font: F.hand(32), align: 'center', c: C.ink2, p: P(t, 3.8, 4.6, E.lin) });
      text('+ an HTML/MJML editor for templates', 640, 560, { font: F.hand(32), align: 'center', p: P(t, 5.0, 5.8, E.lin) });
      caption('Write in blocks and see the email as you go.', t, 1.0, 8.6, { hl: 'Write in blocks' });
    } },
    { d: 9.0, draw(t) {
      card(70, 110, 420, 200, { p: P(t, .1, .6), title: 'Segment: Milan readers', lines: 0 });
      ['city is Milan', 'opened in last 90 days', 'tag: Technology'].forEach((r, i) => chip(90, 190 + i * 40, r, { p: P(t, .6 + i * .3, 1.0 + i * .3), size: 17, h: 30, fill: C.limeSoft }));
      text('the right people, described by rules', 280, 360, { font: F.hand(30), align: 'center', c: C.ink2, p: P(t, 1.8, 2.6, E.lin) });
      const steps = [['welcome email', envelope], ['wait 3 days', null], ['tips email', envelope], ['tag: onboarded', null]];
      steps.forEach(([l, ic], i) => {
        const x = 640 + (i % 2) * 300, y = 140 + Math.floor(i / 2) * 170;
        chip(x, y, l, { p: P(t, 2.4 + i * .5, 2.8 + i * .5), size: 22, fill: ic ? C.card : C.amberSoft });
        if (i) arrow(i === 2 ? 900 : x - 70, i === 2 ? 170 : y, i === 2 ? 700 : x - 10, i === 2 ? 290 : y, { p: P(t, 2.3 + i * .5, 2.7 + i * .5), bend: i === 2 ? .2 : -.2 });
      });
      text('A/B test the subject', 840, 470, { font: F.hand(34), align: 'center', p: P(t, 4.8, 5.4, E.lin) });
      chip(760, 530, 'A 31%', { p: P(t, 5.2, 5.6), align: 'center', size: 22, fill: C.paper2 }); chip(920, 530, 'B 44%', { p: P(t, 5.4, 5.8), align: 'center', size: 22, fill: C.lime });
      caption('Segments, automations on each person’s clock, A/B tests.', t, 1.0, 9.0, { hl: 'automations', size: 31 });
    } },
    { d: 8.4, draw(t) {
      server(120, 150, 200, 230, { p: P(t, .1, .6), mood: 'happy' }); brandMark(220, 130, .55, { p: P(t, .5, .9) });
      text('your queue, your mail driver', 220, 430, { font: F.hand(30), align: 'center', p: P(t, .8, 1.5, E.lin) });
      ['Amazon SES', 'Resend', 'Postmark', 'Mailgun', 'any SMTP'].forEach((l, i) => chip(520, 140 + i * 66, l, { p: P(t, 1.0 + i * .25, 1.4 + i * .25), align: 'center', size: 22, fill: C.card }));
      arrow(330, 260, 420, 260, { p: P(t, .9, 1.3), bend: 0 });
      for (let i = 0; i < 4; i++) { const k = ((t * .5 + i / 4) % 1); if (t > 2.4) envelope(640 + k * 200, 200 + i * 50 - k * 40, .35, { p: 1 }); }
      chart(880, 140, 320, 220, { p: P(t, 2.6, 4.2), pts: [.2, .35, .3, .6, .55, .8, .75, .9] });
      text('opens · clicks · bounces', 1040, 410, { font: F.hand(30), align: 'center', p: P(t, 3.8, 4.4, E.lin) });
      text('reports to download, share and schedule', 1040, 450, { font: F.hand(30), align: 'center', c: C.ink2, p: P(t, 4.2, 5.0, E.lin) });
      caption('Sent through any Laravel mail driver. Measured in your reports.', t, 1.0, 8.4, { hl: 'any Laravel mail driver', size: 30 });
    } },
    { d: 7.6, draw(t) {
      const it = [['double opt-in, proof of consent', 160], ['one-click unsubscribe', 230], ['export & erase on request', 300], ['six languages, every time zone', 370], ['roles, passkeys, single sign-on', 440], ['REST API & MCP for AI clients', 510]];
      it.forEach(([l, y], i) => { check(330, y - 8, .7, { p: P(t, .4 + i * .4, .7 + i * .4) }); text(l, 360, y, { font: F.hand(38), p: P(t, .5 + i * .4, 1.1 + i * .4, E.lin) }); });
      shield(1050, 320, 1.2, { p: P(t, .2, .8) });
      caption('Privacy, a team and integrations, built in.', t, 1.0, 7.6, { hl: 'built in.' });
    } },
    { d: 6.2, draw(t) { endCard(t, 'Send newsletters. Keep the list.', 'free and open source · self-hosted · for Laravel', { size: 54, ul: 'Keep the list.' }); } },
  ],
});
