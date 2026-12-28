=== We are Pixelate Hidden User Check ===
Contributors: wearepixelate
Tags: security, users, administrators, hacked, malware
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Spot hidden administrator accounts. Compares the accounts in your database with the ones your Users screen shows. Read-only.

== Description ==

When a WordPress website is hacked, the attacker often leaves an administrator account behind so they can get back in later. Harmful code can hide that account from your Users screen. It still exists and still works. You just can't see it.

Hidden User Check reads the list of accounts straight from your website's database and compares it with the list your Users screen shows. It also opens your real Users screen in the background, to see which accounts are actually visible there. Any account that's in the database but not on the Users screen is marked "No" and highlighted.

Go to **Users > Hidden User Check** to see:

* how many administrators the Users screen shows, and how many are in the database
* every account, with its username, display name, email, role and the date it was registered
* whether each account has an active session, how many application passwords it has and how many posts it has published
* any account that has administrator powers without being an Administrator
* whether WordPress's own count of administrators matches the database
* the must-use plugins and drop-ins WordPress loads by itself, where code that hides accounts often lives

= It only looks =

There are no edit, delete or "fix" buttons. The plugin has no settings, saves nothing, sends nothing anywhere and leaves nothing behind when you delete it. Only people who can both manage your website's settings and see its users (normally administrators) can open the page. It never shows passwords, application passwords, login tokens or IP addresses.

= A clean result isn't proof =

The plugin runs inside the same WordPress as any harmful code, and that code can load first. If it's determined enough, it could change what you see on the page. After a hack, ask your host to check the database directly as well.

Made by the small team at We are Pixelate, a web design and development agency in Warrington, UK.

== Installation ==

1. In WordPress, go to **Plugins > Add New Plugin** and search for "We are Pixelate Hidden User Check".
2. Choose **Install Now**, then **Activate**.
3. Go to **Users > Hidden User Check**.

You can delete the plugin once you've finished with it.

== Frequently Asked Questions ==

= It found an account that isn't on my Users screen. What should I do? =

Treat it as a possible break-in until someone has looked into it, and show the page to your web developer or host. Don't just delete the account. Note its details first, then find the code that hid it, or it may come back.

A few genuine plugins hide accounts on purpose, such as a support login, so ask before assuming the worst.

= It found no hidden accounts. Is my website safe? =

Not necessarily. This is one check, not a malware scan. Harmful code running on the same website could change what the page shows, so a clean result isn't proof. After a hack, ask your host to check the database directly too.

It's also worth reading the list of administrators yourself. An attacker's account doesn't have to be hidden. It might just have a name that looks like it belongs.

= What does "Has administrator powers" mean? =

The account isn't an Administrator, but it can do some of the same important things, such as adding users or installing plugins. Some websites set this up on purpose. If you don't know why an account has these powers, ask your developer.

= It says the number of administrators doesn't match. What does that mean? =

No account was found to be hidden, but WordPress's count of administrators, or the number shown on your Users screen, is different from the database. Harmful code sometimes changes that number to cover its tracks. A genuine plugin that saves an old count can cause it too. Ask your developer to find out which.

= It says the check isn't complete. Why? =

The page tells you the reason. For example, part of the database couldn't be read, or an account's stored role is damaged. It isn't a sign of a hack in itself, but it does mean the plugin can't give you a clear answer.

The most common reason is the one below.

= It says my Users screen couldn't be fully checked. Why? =

The plugin opens your Users screen in a hidden frame in your own browser. Some hosts and security plugins block that, and it also needs JavaScript. You can still use the result, but open the Users screen yourself and make sure every administrator listed is on it.

= Does it check every account? =

On a website with up to 100 accounts, yes. On bigger websites, every administrator is checked against your real Users screen. The other accounts are checked against the list WordPress gives that screen, because opening every page would take too long.

= Can it remove an account for me? =

No. The plugin never changes anything. That's deliberate, because deleting an account too early can destroy the evidence of how the attacker got in.

= Does it send my users' details anywhere? =

No. Everything stays on your website. The plugin makes no outside requests. The page has one ordinary link, to a guide on Sucuri's website, which only opens if you click it.

= I have a must-use plugin or drop-in I don't recognise. Is that bad? =

Not on its own. Many hosts and genuine plugins put files there. Ask your developer or host about any you don't recognise. The plugin shows names, sizes and dates, never what's inside the files.

= How does it read the database? =

It reads the user tables directly, over WordPress's own connection, instead of asking WordPress for a list. That's deliberate. WordPress's list is one of the things being checked, so using it for both sides would hide the problem. It only ever reads.

= Does it work on multisite? =

Not yet. Version 1 is for single websites. On a multisite network it shows a notice and doesn't run the check.

= What does "Active session?" mean? =

The account has a login session that hasn't run out yet. It doesn't mean somebody is using the website at this moment.

== Screenshots ==

1. An administrator account that's in the database but hidden from the Users screen.
2. The files WordPress loads by itself, where code that hides accounts often lives.
3. The result when no hidden accounts are found.

== Changelog ==

= 1.0.0 =
* First release.
