=== UpkeepCheck Visits ===
Contributors: upkeepcheck
Tags: visitor counter, statistics, analytics, privacy, no cookies
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A simple visit counter that counts real visits only. No cookies, and the numbers stay on your site.

== Description ==

UpkeepCheck Visits answers three questions on your own site: how many people are here right now, how many came today, and how many came yesterday.

A visit counts once a real person has clicked, scrolled, moved the mouse or typed. Robots, headless browsers, logged-in users (so you) and feeds never count. Hits that do not come from a page of your own site are dropped.

* No cookies. No names or other details are stored, only one number for every 5 minutes. To limit repeat hits, a one way hash of the visitor's IP address is kept for 60 seconds. A cleanup that runs every hour then removes it.
* Days end at midnight in your site's time zone.
* A table of the last 14 days under Tools, Visits.
* Counts older than the days you choose are removed once a day. An Erase all counts button removes the rest.
* Adds a paragraph to your privacy policy suggestions.

= Optional: Upkeep Check =

Upkeep Check is a separate service that watches several sites from one screen. If you paste your connect key into the settings, Upkeep can read the three numbers above to show Live and Today next to your Google numbers. Without a key, nothing leaves your site.

== External services ==

The visit counting happens on your own site; nothing is sent anywhere by default.

Upkeep Check (https://upkeepcheck.com) is optional. Only if you paste a connect key into the settings, Upkeep Check can read three numbers from your site: visits in the last 30 minutes, visits today and visits yesterday. No addresses, IP addresses or other details about visitors are shared. You can remove the key at any time to stop it. Upkeep Check terms: https://upkeepcheck.com/terms/ and privacy policy: https://upkeepcheck.com/privacy/

== Installation ==

1. Upload the plugin and activate it.
2. Visit your site a few times, then open Tools, Visits.

== Frequently Asked Questions ==

= Does it use cookies? =

No. To tell a returning visit within 30 minutes from a new one, the visitor's browser keeps a small note in its own local storage. It is never sent to your site as a cookie.

= Why is my number lower than other tools show? =

It only counts people who act on the page, so it leaves out most robots that other tools count.

= Can I use it with a page cache? =

Yes. The script is the same for everyone and counts through a separate request that is never cached.

== Screenshots ==

1. Tools, Visits: now, today, yesterday and the last 14 days.

== Changelog ==

= 1.0.2 =
* The table is created with the layout dbDelta() expects, one field a line.
* The rate limit note uses the plugin's full prefix (upkeep_vis_rl_), runs out 60 seconds after the first hit and is removed from the database by an hourly cleanup, and on deactivation.

= 1.0.1 =
* Fix: Today's row in the 14 day table now shows today's visits.
* Fix: The hit limit uses the connecting address only, and each 5 minute count has a cap.
* The readme and privacy text say that a hashed IP address is kept for 60 seconds.
* Uninstall also removes those short lived rate limit notes.

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.0.0 =
First release.
