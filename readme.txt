=== Lynbro Web Analytics ===
Contributors: lynbro
Tags: analytics, privacy, funnel, statistics, cookieless
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.3.7
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Free cookieless analytics in your own database: visits, campaigns, countries, funnels, journeys, right now. No cloud, no Pro tier.

== Description ==

Lynbro Web Analytics is privacy-first, self-hosted website analytics with client-journey
and funnel drop-off insight. The aggregate layer is cookieless and stays in your own
database. No statistics are sent to an analytics cloud.

It is built around a clear privacy split. The always-on aggregate layer measures your
audience anonymously — no cookies, no device identifiers, no IP stored, no per-visitor
profile. The richer per-session journey is strictly consent-gated: it only runs after a
visitor grants the "statistics" consent category through the WP Consent API (for example
via the Lynbro Cookie Consent plugin).

The tracker loads last (footer + defer), starts its work inside requestIdleCallback and
sends data with navigator.sendBeacon, so it never blocks rendering and has zero layout
impact. The script is small and dependency-free.

= Anonymous, always on (no cookie, no consent needed) =
* Visits, pageviews and sessions, with bots filtered out
* Referrers (host only), device class, OS family, browser language, screen-size buckets
* Scroll depth (per page, aggregated)
* Active time-on-page (Page Visibility API — active time only)
* Aggregate click counts
* Funnel step counts and drop-off rate per step
* Form-field abandonment as aggregate counts (which field — never the values)

= Consent-gated per-session journey (only after "statistics" consent) =
* Ordered client-journey timeline (pages, sections, clicks), shown on the Journeys screen:
  recent visits → one visit step by step, with time, page and the exit page
* Section attention via IntersectionObserver
* Exit point

= Dashboard =
* Visits over time, referrers, campaigns (UTM), countries, devices, OS, languages
* Views column in post and page lists, admin-bar count and a WordPress Dashboard widget
* Outbound links by host and file downloads by name
* Right now: the last 30 minutes
* Weekly e-mail summary (opt-in)
* Import your history from Koko Analytics
* Any period (today, 7/30/90 days, 12 months, all time, your own dates) with a comparison to the period before
* Download CSV of the shown period: days, pages, sources
* Top pages with average scroll depth and time-on-page
* Funnel drop-off with the biggest-drop step highlighted
* Form-field abandonment rates
* "Bots filtered" count and a "How we count" panel that explains every number
* All charts rendered locally with inline CSS/SVG — no external chart CDN

= Clean numbers =
* Crawlers, headless and automated browsers (navigator.webdriver) and HTTP libraries are
  filtered on the server and only counted as "Bots filtered"
* Built-in referrer-spam blocklist, plus your own "Ignore these referrers" list
* Choose which logged-in roles are not counted, and switch off counting for your own
  browser with one click (also when you are logged out)

Features (all included, no caps):
* Full aggregate analytics, cookieless and local
* Funnels, goals and drop-off rate
* Scroll depth, time-on-page, aggregate clicks
* Form-field abandonment (counts only)
* WP Consent API integration for the journey layer
* Journeys screen with every recorded visit, step by step
* Bot, crawler and referrer-spam filtering
* Suggested privacy-policy text under Settings → Privacy
* Configurable journey sampling and retention with nightly purge
* Translation-ready (translate.wordpress.org), Danish first

Everything is included and complete, with no caps and no "Pro" tier. Collection,
processing and storage of statistics stay in your own WordPress database; the only
outside request the plugin makes is the shared "Our plugins" screen, described under External Services.
The optional weekly e-mail (off by default) goes through your site's own mailer to the address you choose.

== Installation ==

1. Upload to `/wp-content/plugins/lynbro-web-analytics` or install via the Plugins screen.
2. Activate through the 'Plugins' menu in WordPress.
3. Open Analytics in the admin menu to view the dashboard.
4. Define funnels and adjust collection under Analytics → Settings.
5. (Optional) Install a WP Consent API compatible consent plugin to enable the
   consent-gated per-session journey layer, then open Analytics → Journeys.
6. (Optional) Copy the suggested text from Settings → Privacy → Policy Guide into your
   privacy policy.

== Frequently Asked Questions ==

= Is this plugin fully functional on its own? =
Yes. The aggregate analytics, funnels with drop-off, scroll/time, form abandonment, bot
filtering, the consent-gated per-session journey and the Journeys screen that shows it are
all included and complete, with no caps and no "Pro" tier.

= Does it use cookies? =
No cookies at all. The always-on aggregate layer stores nothing on the visitor's device: a
new visit is recognised by the referrer, not by a flag in the browser. Only when a visitor
allows "statistics" in your consent banner does the journey layer keep a random session
token in sessionStorage (this tab, until it is closed), so the pages of one visit form one
journey; it is removed when consent is withdrawn. On the server only a salted hash of it is
stored.

= How do you count visits and page views? =
* A page view is counted when a page opens in a browser that runs JavaScript.
* A visit starts with a page view that has no referrer (typed address, bookmark, app) or a
  referrer from another website. Moving between your own pages is not a new visit.
* Because nothing is stored on the device, a visitor who comes back later or uses two
  browsers is counted again; there is no "unique visitors" number.
* Bots, headless browsers and referrer spam are filtered and shown as "Bots filtered".
The same explanation is on the dashboard under "How we count".

= Why are my numbers different from Google Analytics? =
Google Analytics only counts visitors who accept its cookie and merges returning visitors
into one user; server logs count every request, bots included. Lynbro Web Analytics counts every
real browser without consent (it stores nothing on the device) and filters bots, so it
usually shows more than GA and much less than the server log.

= Are bots and spam counted? =
No. The server checks the user-agent against a list of crawlers, headless browsers (such as
HeadlessChrome, Puppeteer, Playwright, Selenium), speed tests, uptime monitors and HTTP
libraries (curl, python-requests, Go, Java …), and the tracker reports browsers driven by
automation (navigator.webdriver). Page views from known referrer-spam sites are dropped too.
None of these are counted; the dashboard shows how many were filtered. Add hosts of your own
under Settings → "Ignore these referrers".

= How do I stop counting my own visits? =
Logged-in users of the roles you tick under Settings → "Roles not counted" are never counted
(default: everyone who can edit posts). For the times you browse logged out, press "Don't
count this browser" on the Settings screen: it stores a small flag (lynbro_analytics_ignore)
in that browser's local storage, only because you asked for it, and the tracker then sends
nothing from that browser. Do it once on each device you use.

= Can I see which newsletter, ad or post brought visitors? =

Yes, free. Tag the links you share with UTM parameters, for example
`https://example.com/offer/?utm_source=newsletter&utm_medium=email&utm_campaign=december`
(`ref=partner` works too). The Campaigns table on the dashboard shows visits per source,
medium and campaign. Names of common channels (newsletter, google, facebook, email, cpc …) work
right away; write the names of your own campaigns under Settings → "Campaign names", one per
line, before you share the link. The text in the link is only compared with that list: a name
that is not in it is counted as "other" and is not stored, so a link that carries a person's name or
number leaves no trace of it. The rest of the query string is not stored either. Campaign counting
can be switched off under Settings; it needs no cookie.

= Where do I see the client journey? =
Analytics → Journeys lists recent visits of visitors who allowed statistics: start time,
entry and exit page, pages, steps and duration. Open one to see every step in order with its
time. Journeys are kept for the retention period you set (30 days by default).

= Do I need consent for the tracker? Does Complianz, Cookiebot or another CMP block it? =
The always-on counter stores and reads nothing on the device and keeps no personal data, so
in most EU countries it runs without consent as anonymous audience measurement; check what
your own data-protection authority says. The journey layer always waits for the WP Consent
API "statistics" category. If your consent tool blocks scripts automatically (Complianz,
Cookiebot, CookieYes and similar "auto-block" modes), it may hold back Lynbro Web Analytics'
tracker.js until consent, and you will then see far fewer visits. To keep the anonymous
counter running, mark the script as functional/necessary or add it to the tool's allow list
(the file is wp-content/plugins/lynbro-web-analytics/public/tracker.js); the journey stays
consent-gated either way.

= What do I write in my privacy policy? =
Go to Settings → Privacy → Policy Guide: the plugin adds a suggested text that describes the
anonymous counts, the consent-gated journey and its retention. Adjust it to your site.

= I used Koko Analytics. Can I keep my history? =

Yes. Leave Koko Analytics' data in place, open Lynbro Web Analytics → Settings → Import history
and click "Import from Koko Analytics" (or run `wp lynbro-analytics import koko`). Daily visitors
and page views, pages and referrers are copied for every day before this plugin's first own day,
so no day is counted twice. Koko's tables are only read. Running it again adds nothing.

= What happens to my statistics when I delete the plugin? =

They stay in your database, so reinstalling continues the history. To remove everything when the
plugin is deleted (tables, settings, the scheduled clean-up), tick Settings → "Delete statistics
with the plugin" first. The dashboard's "Download CSV" gives you a copy of days, pages and sources
for any period shown.

= Can I see countries without a GeoIP database? =

Yes, when the server already knows the visitor's country: Cloudflare (turn on "IP Geolocation"),
mod_geoip, Amazon CloudFront or a proxy that sends X-Country-Code. The plugin reads that header
for new visits and counts the two-letter code. It downloads no database, looks nothing up and
keeps no IP address. Without such a header the Countries panel stays empty.

= Do you store IP addresses? =
No. The raw IP is never stored and never logged. For abuse rate-limiting the plugin keeps a
counter for the current minute under a hash of the IP with a site salt and the date, so the
key changes every day and cannot be traced back to the IP. The counter lives in the object cache, or as a
transient that is deleted after about two minutes. It is never linked to the statistics.

= Does any data leave my site? =
The statistics stay in your WordPress database and the plugin calls no outside analytics
service. The only outside request it makes is the shared "Our plugins" screen (see External
Services). If you switch on the weekly e-mail, a summary of your numbers is e-mailed to the
address you choose, through your site's own mailer, like any other e-mail of your site.

= Will it slow down my site? =
The tracker loads last with `defer`, starts inside requestIdleCallback and uses sendBeacon.
It is designed for zero layout impact and minimal main-thread cost.

== Screenshots ==

1. Dashboard: visits, page views, scroll depth and time on page with a short explanation under each number, the lead funnel and call-to-action clicks by placement, visits over time.
2. Where visitors come from: referrers, devices, systems, languages and campaigns (UTM source, medium, campaign).
3. A funnel with the biggest drop highlighted, and the form fields where people give up.
4. One journey step by step (visitors who allowed statistics): pages, clicks, timing and the exit page.
5. Settings: what is collected, the consent-gated journey, which roles are not counted and referrers to ignore.

== Changelog ==

= 0.3.7 =
* Fix: average time on page and scroll depth were too low. A page that was hidden and shown again (switching tabs), and every page on closing, was counted as several readings. Now one page view is one reading. Expect both numbers to go up; days already recorded stay as they are.
* Fix: going back or forward to a page the browser kept in memory is counted as a page view (not as a new visit).
* Fix: a click on a download with a bare "%" in the file name caused a script error and was not counted.
* One more crawler is filtered (Dataprovider.com).

= 0.3.6 =
* Campaigns are counted only under names from a list: common channels (newsletter, google, facebook, email, cpc …) and the names you write in the new setting "Campaign names". Any other text in utm_source, utm_medium, utm_campaign or ref= is counted as "other" and never stored. This replaces the check for identifier-looking values from 0.3.5. Campaign totals counted before the update stay as they are.
* The dashboard says when visits came with an unlisted name and links to the setting.
* Page paths: an e-mail address, UUID or long access token in the path is stored as "_removed_"; from the query string only numeric WordPress IDs and an existing post type or tag are kept.

= 0.3.5 =
* Campaign tags: a utm_source, utm_medium, utm_campaign or ref= value that looks like a personal identifier (an e-mail address, a phone or customer number, a hash or click ID) is dropped before anything is stored. New setting "Count campaigns (UTM tags)" switches campaign counting off.
* Rate limit: the counter key is a hash of the IP with the site salt and the date, so it changes every day; the previous minute's counter is deleted when the next starts and expired counters are swept. The IP itself is still never stored.
* Readme and the suggested privacy-policy text now describe exactly what the weekly e-mail sends, the campaign tags and the rate-limit counter.

= 0.3.4 =
* Moving over from the old lynbro-analytics folder on sites with a persistent object cache (Redis, Memcached): the settings no longer look deleted after the old copy is removed. WordPress marks an option as deleted in the cache even when the deletion was skipped; the plugin now puts that right.
* Import history from Koko Analytics (1.x and 2.x): daily visitors and page views, pages and referrers, for the days before this plugin started counting. Settings → Import history, or `wp lynbro-analytics import koko`. Koko's tables are only read; importing again adds nothing twice.
* Weekly e-mail (off until you switch it on): every Monday morning a short summary of the last 7 days against the 7 before, leads, top pages, referrers and campaigns, sent by your site with wp_mail() to the address in Settings (default: the site admin e-mail).
* Right now: page views, visits and the pages being read in the last 30 minutes, at the top of the dashboard. Counted per minute in a small table that keeps one hour; no cookie, nothing about the visitor.
* Links to other websites (by host) and file downloads (PDF, Word, Excel, ZIP, audio, video… by file name) are counted and shown on the dashboard. Links to this site's own subdomains are not counted as outbound.
* Language subdomains and domains (en.example.dk, example.de with Polylang or WPML, or the filter `lynbro_analytics_own_hosts`) count as this site: moving between them is not a new visit and is not listed as a referrer.
* Views next to your content: a Views column (last 30 days) in the post and page lists, "Views: N" in the admin bar on the page you are looking at, and a Web Analytics widget on the WordPress Dashboard (visits today and this week, top pages). Administrators only; switch it off under Settings → "Views next to your content". One query per screen.
* Sites on plain permalinks (/?p=12, /?page_id=7): each post and page is now counted on its own. Before, the query was dropped and all of them were counted as the home page. Only those WordPress ids are kept from the address.

= 0.3.3 =
* Any period: 12 months, All time, or your own dates (from – to), next to Today / 7 / 30 / 90 days. Visits and page views show the change against the period of the same length just before. The CSV download follows the period shown.
* Countries, free and without a GeoIP database: when your host or proxy already tells the site the visitor's country (Cloudflare's IP geolocation, mod_geoip, CloudFront, an X-Country-Code header), new visits are counted per country. No IP address is used or kept. Filter `lynbro_analytics_country_headers` for other proxies.
* Download CSV from the dashboard for the period shown: days, pages, or sources (referrers, campaigns, countries, devices, systems, languages). Cells a spreadsheet could run as a formula are defused.
* Deleting the plugin keeps your statistics unless you tick the new setting "Delete statistics with the plugin". Before, deleting always dropped every table.
* Dashboard on phones: the lead funnel numbers no longer break over two lines; the referrer, device, system, language and country lists show the name and number above the bar, so long names fit in five columns.

= 0.3.2 =
* Busy sites: device, system, language, screen and referrer are now counted with one atomic database increment per visit, in a table with a row per value. Before, every new visit rewrote one JSON field of the day's row, so visits arriving at the same moment could overwrite each other (on the test stand 24 of 100 simultaneous visits were missing from the audience mix; now 0). The day's row is no longer locked for that rewrite.
* At most 500 different referrer hosts are kept per day, so a spam run of made-up hosts cannot grow the table; hosts already counted that day keep counting.
* Days recorded before this version are still read and shown as they were.
* Dashboard: the referrer, device, system and language lists show their bars again in four-column layouts (the long-name column squeezed them out), and the panel under them no longer touches them.
* Campaigns: visits that start on a link with UTM tags (utm_source, utm_medium, utm_campaign, or ref=) are counted per source, medium and campaign and shown on the dashboard and in `wp lynbro-analytics report`. Only the tags are kept, never the rest of the address, and nothing is stored in the browser.

= 0.3.1 =
* New name and folder: Lynbro Web Analytics, `lynbro-web-analytics/` (was `lynbro-analytics/`). Settings, statistics tables, the tracker endpoint, admin pages and the `wp lynbro-analytics` command keep their names, so nothing is lost.
* Moving over from the old folder: when both are active the old one is switched off on the next admin page, and deleting the old copy no longer drops the statistics tables or the settings while this plugin is active.

= 0.3.0 =
* New Journeys screen (Analytics → Journeys): recent visits of visitors who allowed statistics, with start time, entry and exit page, pages, steps and duration; open one to see every step in order with its time and the exit page. Paginated, cards on phones.
* The journey now spans the pages of one visit: after "statistics" consent the random session token is kept in sessionStorage for the tab (removed when consent is withdrawn). Before, each page was its own journey.
* Bots are no longer counted: crawler, headless-browser, speed-test, monitor and HTTP-library user-agents are filtered on the server, and the tracker reports browsers driven by automation (navigator.webdriver). The dashboard shows a daily "Bots filtered" count.
* Referrer spam: a built-in blocklist of known spam hosts (filtered as bots), and a new setting "Ignore these referrers" (one host per line, subdomains match) for hosts that should count as internal, such as a payment page that sends people back.
* Choose which logged-in roles are not counted (default unchanged: everyone who can edit posts), and a "Don't count this browser" switch for the site owner's own devices, set only on request as a localStorage flag the tracker reads.
* Dashboard: a short explanation under every number and a "How we count" panel (what a visit and a page view are, why the numbers differ from Google Analytics). Tabs Dashboard · Journeys · Settings.
* Suggested privacy-policy text under Settings → Privacy → Policy Guide.
* Readme: the FAQ no longer mentions the sessionStorage flag removed in 0.2.0; new FAQ on how we count, bots, own visits, journeys and consent tools that block scripts automatically.
* Database: the daily table gets a "bots" column (added by the normal schema upgrade, no data is rewritten).

= 0.2.4 =
* `booking_booked` is accepted from the browser too: Lynbro Booking Embed sends it once when the booking page reports a finished booking (whitelisted postMessage). The lead funnel shows it as "Bookings made". It is reported by the browser, so treat it as a count, not as proof.

= 0.2.3 =
* Other plugins on the page can count a goal: `window.lynbroAnalytics.goal( name, label )`. Lynbro Booking Embed uses it for `booking_open` and `booking_close` (outcome first in the label), so opening the booking window is counted, not only the click on the Book button. The server keeps only goal names it allows (cta, contact, form_start, booking_open, booking_close; add yours with the `lynbro_analytics_client_goals` filter); form submissions are still counted by the server only and cannot be sent from the browser. The lead funnel shows "Booking window opened" and an "Other goals" list.

= 0.2.2 =
* Page views from pages served out of a page cache are counted again after a day. The page carried a REST nonce, which WordPress accepts for only 12-24 hours, so once a cached page outlived it every beacon was refused (403 rest_cookie_invalid_nonce) and the visit was lost. A visitor who is not logged in now gets no nonce (none is needed), and a beacon from a page cached before this version that still carries an expired one is let through for this plugin's own route only. The rate limit and the event checks are unchanged.

= 0.2.1 =
* The collect endpoint's rate limit no longer rewrites its expiry on every beacon. Two beacons at the same moment could deadlock on that database row, and the window slid forward with each hit. The limit now counts in fixed one-minute windows: in the object cache when the site has a persistent one, otherwise with one value write per beacon, and a write lost under load is dropped silently.

= 0.2.0 =
* Lead funnel, always on and anonymous: visits → call-to-action clicks (any element with data-lynbro-cta="<placement>", optional data-lynbro-cta-to) → forms started → forms sent. Phone and e-mail link clicks are counted too. A submission is counted by the server when Lynbro Forms (0.7.3+) accepts it, so it needs no JavaScript and cannot be faked from the browser. New panel "Lead funnel" on the dashboard.
* The always-on layer stores nothing on the visitor's device any more: a new visit is now told by the referrer (none, or another site) instead of a sessionStorage flag. No cookie, no localStorage, no sessionStorage.
* Form-field statistics: Lynbro Forms are told apart (lynbro-<form id>) instead of all being "form", fields by their readable name (email, not lynbro_fieldsf2), and buttons are no longer counted as fields.
* Top referrers show the host with its dots (google.com, not googlecom).
* WP-CLI: wp lynbro-analytics report [--network] [--days=28] [--format=json] — visits, page views, referrers, top pages, the lead funnel, CTA placements and abandoned fields per site, and a network total.

= 0.1.5 =
* Multisite: the statistics tables are created on a site's first request when they are missing (a network-activated plugin runs no activation on subsites, so before this a subsite counted nothing until its admin was opened).

= 0.1.4 =
* Readme: External Services now names the one WordPress.org request the shared "Our plugins" screen makes — what is sent, when, and the WordPress.org terms and privacy policy.
* The plugin names and descriptions on "Our plugins" and in the suggestions are translatable.
* Links on Lynbro screens use the darker brand green, which meets WCAG AA contrast on the admin background.

= 0.1.3 =
* Fix: the REST rate limit counted every request twice (WordPress runs the permission check again while building the Allow header); now one verdict per request.
* Shared Lynbro admin 1.1.0: after two weeks of use and a first success (for example settings saved), this plugin's own screen asks once, politely and without stars, whether it is doing its job. Answers are per user: "Maybe later" or "Don't ask again", and only one Lynbro plugin asks in any 30 days. A counted visit now counts as that first success.
* A small "Suggested for this site" block under the plugin's main screen lists Lynbro plugins that fit what the site already uses (WooCommerce, forms, a Danish setup …), with the reason. It can be hidden; nothing installs on its own, and the block makes no request of its own.
* Tab labels on Lynbro screens meet WCAG AA contrast.
* Lynbro admin screens now read the plugin's bundled translations (languages/) when WordPress has no language pack for it, so a Danish admin sees Danish instead of English.

= 0.1.2 =
* Batches over the per-visitor rate limit are dropped quietly (204) instead of a 429 that showed as a console error.

= 0.1.1 =
* Fix: the scroll-depth markers could stretch the page by an empty strip below the footer; they are now placed from the content height and follow size changes.

= 0.1.0 =
* Initial release: cookieless aggregate analytics, funnels & drop-off, scroll depth,
  time-on-page, aggregate clicks, form-field abandonment, consent-gated per-session
  journey, self-hosted dashboard.

== Upgrade Notice ==

= 0.3.6 =
Campaigns are counted only under common channel names and the names you list in Settings → "Campaign names"; add yours, everything else is counted as "other".

= 0.3.5 =
Campaign tag values that look like personal identifiers are no longer stored; campaign counting can be switched off; the rate-limit key changes daily.

= 0.3.4 =
Right now (last 30 minutes), weekly e-mail (opt-in), import from Koko Analytics, views column in post lists, admin-bar count and a Dashboard widget; outbound links and downloads; language subdomains count as one site; plain-permalink sites count each page on its own.

= 0.3.3 =
Any period with a comparison to the one before, countries (from your proxy, no GeoIP), CSV download, and deleting the plugin now keeps your statistics unless you tick "Delete statistics with the plugin".

= 0.3.2 =
Campaigns (UTM) on the dashboard, and an accurate audience mix on busy sites (atomic counters). Adds one small table; older days stay as they are.

= 0.3.1 =
New folder name (lynbro-web-analytics). Your settings and statistics are kept; the old lynbro-analytics copy can be deleted afterwards.

= 0.3.0 =
Journeys screen, bot and referrer-spam filtering, role picker and "Don't count this browser". Default behaviour for logged-in users is unchanged.

= 0.1.0 =
Initial release.

== Privacy ==

Lynbro Web Analytics is fully self-hosted. All statistics are stored only in your WordPress
database; the plugin sends them to no analytics or other outside service. The one exception
you control: if you switch on the weekly e-mail (off by default), a summary of your numbers
(visits, top pages, referrers, campaigns, leads — no data about single visitors) is e-mailed
to the address you choose, through your site's own wp_mail().

Two clearly separated layers:

* Anonymous, always-on (no consent required): aggregated audience measurement only —
  counts and coarse distributions (device, OS, language, screen, referrer host), scroll
  depth, active time-on-page, aggregate clicks, funnel step counts, form-field
  focus/abandon counts and campaign tag counts. No cookies, no device identifiers, no IP
  stored, no per-visitor profile. This is aggregated first-party measurement.

* Campaign tags (utm_source, utm_medium, utm_campaign, ref=) are compared with a fixed list:
  names of common channels plus the campaign names the site owner wrote in Settings. What is
  counted is the name from that list, or the word "other"; the text from the link is never
  written to the database. Developers can add names with the filter
  `lynbro_analytics_campaign_names`. Settings → "Count campaigns (UTM tags)" switches it off.

* Page addresses are counted by path. From the query string only numeric WordPress IDs (?p=12),
  and a post type or tag that exists on the site, are kept. A path segment with an e-mail
  address, a UUID or a long access token is stored as "_removed_".

* Consent-gated per-session journey (requires consent): the ordered path of a single
  session, section attention and exit point. This layer only collects after the visitor
  grants the "statistics" consent category through the WP Consent API; only then a random
  session token is kept in the browser's sessionStorage for that tab. Do Not Track is
  honoured for this layer. Raw journey data is sampled and purged nightly per your
  retention setting.

* Bots: requests from crawlers and automated browsers are not recorded; only the number
  filtered per day is kept.

* "Don't count this browser": a localStorage flag (lynbro_analytics_ignore) that the site
  owner sets on their own device by pressing the switch in Settings. It is never set on a
  visitor's device.

The plugin registers a suggested privacy-policy text (Settings → Privacy → Policy Guide).

The IP address is never stored. Rate-limiting keeps a per-minute counter keyed by a hash
of the IP, a per-site salt and the date (a new key every day); it lives in the object cache
or as a transient deleted after about two minutes, and expired counters are swept. Form-field values are never collected (only the
fact that a field was focused or abandoned).

== External Services ==

Tracking, statistics and reports call no external service; collection, processing and storage
stay on your WordPress site. The optional weekly e-mail (off by default) contains a summary of
your statistics and is handed to WordPress's wp_mail(), so it travels the way every other e-mail
of your site does; the plugin itself contacts no mail service. The only outbound HTTP request
the plugin makes is the one described next.

**WordPress.org plugin directory (the shared Lynbro "Our plugins" screen).**
One request goes to WordPress.org, from every Lynbro plugin alike: when an administrator who may install plugins opens Lynbro → Our plugins,
the screen asks the WordPress.org Plugin Directory API
(https://api.wordpress.org/plugins/info/1.2/) which Lynbro plugins are listed,
through WordPress core's own `plugins_api()` — the same call the Plugins → Add New
screen makes.

* **What is sent:** the query (plugins by the author "lynbro"), plus what WordPress
  core adds to every request to WordPress.org: your WordPress version, the admin
  language and, in the User-Agent, your site address. Nothing about your visitors,
  users or content.
* **When:** only on that screen, at most once a day (the answer is cached for a day;
  after a failed request, an hour). No other screen and no visitor request triggers it.
* Installing a suggested plugin uses WordPress core's own installer, which downloads
  the plugin from downloads.wordpress.org — only when you click "Install now".
* WordPress.org [Terms of Service](https://wordpress.org/about/terms-of-service/) ·
  [Privacy Policy](https://wordpress.org/about/privacy/)

