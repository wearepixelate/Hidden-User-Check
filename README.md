# We are Pixelate Hidden User Check

A free, read-only WordPress plugin by We are Pixelate. It compares the accounts in a website's database with the ones the Users screen shows, so a hidden administrator stands out. In WordPress, go to **Users → Hidden User Check**.

![Hidden User Check showing an administrator account that is in the database but hidden from the Users screen](.wordpress-org/screenshot-1.png)

It has no settings, changes nothing, and sends nothing anywhere. It needs WordPress 6.2 or later and PHP 8.1 or later.

## Install it

1. Download this repository and zip the `we-are-pixelate-hidden-user-check` folder (see [Making the zip](#making-the-zip)).
2. In WordPress, go to **Plugins → Add New Plugin → Upload Plugin** and choose the zip.
3. Activate it, then go to **Users → Hidden User Check**.

You can delete it once you've finished. It leaves nothing behind.

## What's here

| Path | What it is |
| --- | --- |
| `we-are-pixelate-hidden-user-check/` | The plugin. This folder is what goes on wordpress.org. |
| `.github/` | Runs the automated tests after every push, and publishes to wordpress.org when asked. |
| `.wordpress-org/` | The icon, banner and screenshots for the listing. They go in the SVN `assets` folder, not in the zip. |
| `tests/` | Must-use plugins that hide a test account. **Throwaway websites only.** |

## How it works

1. **The database.** Reads the accounts with direct SQL over WordPress's own connection (`$wpdb`), not through `WP_User_Query`.
2. **What WordPress gives the Users screen.** Runs `get_users()` with the same arguments and filter as `WP_Users_List_Table::prepare_items()`. This is an approximation: it asks for every ID at once instead of one screenful of full accounts, and doesn't run the rest of the screen.
3. **The real Users screen.** `assets/admin.js` opens `users.php` in a hidden frame in the owner's own browser and checks which rows can really be seen, and which administrator count is shown. That catches accounts hidden only on that screen, or with CSS or scripts. With more than 100 accounts, only administrators get this check.

Accounts are compared by ID. Accounts that vanish from the database during the check aren't called hidden.

### Results

| Result | When |
| --- | --- |
| Hidden accounts found | An account is in the database but not on the Users screen. |
| Numbers don't match | Nobody is hidden, but WordPress's administrator count or the one on the Users screen is different from the database. |
| Not complete | Something couldn't be read or relied on, or the real screen couldn't be opened. The page says what. |
| No hidden accounts found | Every part of the check finished and agreed. |

### Roles and powers

An account counts as an administrator if WordPress would treat it as one. That includes an `administrator` role stored as `false`, because WordPress only looks at whether the role is there. Accounts with permissions such as `manage_options` or `edit_users`, but no Administrator role, are marked "Has administrator powers". Permissions denied on the account itself are respected, as WordPress does. Powers that a plugin adds while WordPress is running can't be seen.

## Notes for code reviewers

- **Direct SQL, uncached:** WordPress's user queries are part of what's being checked, so the comparison needs a separate source. Every query is a fixed, prepared `SELECT`.
- **The `query` filter** is set aside for each of those reads, because code can use it to rewrite the SQL. `pxuc_select()` puts it back exactly as it was in a `finally` block, even if the read fails. Nothing else on the page is affected.
- **`$GLOBALS['current_screen']`** is set to the Users screen while WordPress's list is read, because hiding code often checks it. It's put back in the same way.
- **`unserialize()`** is used with `allowed_classes => false`, a depth limit and a size limit. `maybe_unserialize()` would create objects from whatever is stored.
- **The hidden frame** only loads this website's own `users.php`, as the person already logged in. Nothing is sent anywhere.
- **Access** needs both `manage_options` and `list_users`, and is checked before anything is read.

## How to test it

Use a local or throwaway WordPress, never a live website.

### Automated

```
wp eval-file tests/regression.php
```

This covers the server side: 65 checks, from hidden accounts and damaged data to who can open the page. GitHub runs it after every push, on WordPress 6.2 and the latest version.

### By hand

1. Install the plugin and add an administrator with the username `hidden_admin`.
2. Open **Users → Hidden User Check**. It should find no hidden accounts.
3. Copy `tests/hide-test-admin.php` into `wp-content/mu-plugins/`. The account disappears from **Users**, and Hidden User Check marks it "No" with a red summary.
4. Add `tests/hide-from-direct-queries.php` as well. It should still find the account.
5. Remove both and add `tests/hide-on-real-screen.php` on its own. The account should still be marked "No", this time by the browser check.
6. Run the official Plugin Check plugin. It should report nothing.

Version 1.0.0 was tested on 22nd December 2026 with WordPress 7.2 on PHP 8.1 to 8.4, and WordPress 6.2 on PHP 8.1, with `WP_DEBUG` on. It was also tested with a Redis object cache and custom user tables.

### Big websites

On a test machine, the server side of the page took 0.3 seconds with 10,000 accounts, 1.1 seconds with 50,000 and 2.8 seconds with 100,000, using up to 60 MB of extra memory.

## Limits

- It runs inside the same WordPress as any malware, and must-use plugins load first, so determined code could still tamper with the page. A clean result isn't proof.
- It uses WordPress's own database connection. A `db.php` file in `wp-content` can replace that connection entirely, so harmful code there could still hide an account. The page lists `db.php` if there is one.
- The browser check needs JavaScript, and a host or security plugin can block it. The page says so when that happens.
- Malware written to get round this plugin could still show it a different Users screen from the one the owner sees.
- WordPress doesn't show counts on the Users screen above 10,000 accounts, so there's no shown count to compare.
- It's a comparison at one moment. The page shows when it ran.
- Single websites only. On multisite it shows a notice and stops.

## Making the zip

```
zip -r we-are-pixelate-hidden-user-check.zip we-are-pixelate-hidden-user-check -x "*.DS_Store"
```

Only that folder goes in. The tests and screenshots stay out.

## Publishing to wordpress.org

On GitHub, go to **Actions → Publish to wordpress.org → Run workflow**. "Preview" shows what would change and sends nothing. "Publish" makes it public. It needs the wordpress.org SVN password saved as a repository secret called `SVN_PASSWORD`.

For a new version, change the number in three places first: `Version` and `PXUC_VERSION` in the main plugin file, and `Stable tag` in `readme.txt`. Add a changelog entry too. Publishing stops if they don't match. If the version is already on wordpress.org, only the listing images (icon, banner and screenshots) are sent.

## Licence

GPL-2.0-or-later. See [LICENSE](LICENSE).
