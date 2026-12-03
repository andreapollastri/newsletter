// The anchors of the one-page site (newsletter.web.ap.it/#…), and the page each one lives on now. Built by build.php from legacy.json.
window.NEWSLETTER_LEGACY = {"pillars":"/docs/","tour":"/#tour","features":"/docs/","install":"/docs/installation/","docs":"/docs/","start":"/docs/installation/","inside":"/docs/","developers":"/docs/rest-api/","questions":"/#questions"};
(function () { var h = location.hash.slice(1), to = h && window.NEWSLETTER_LEGACY[decodeURIComponent(h)]; if (to) location.replace(to); })();
