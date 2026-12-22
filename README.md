# Pixelate User Check

A free, read-only WordPress plugin by We are Pixelate. It compares the accounts in a website's database with the ones the Users screen shows, so a hidden administrator stands out. In WordPress it appears as **User Check**, at **Users → User Check**.

![User Check showing an administrator account that is in the database but hidden from the Users screen](.wordpress-org/screenshot-1.png)

It has no settings, changes nothing, and sends nothing anywhere. It needs WordPress 6.2 or later and PHP 8.1 or later.

## Install it

1. Download this repository and zip the `user-check` folder (see [Making the zip](#making-the-zip)).
2. In WordPress, go to **Plugins → Add New Plugin → Upload Plugin** and choose the zip.
3. Activate it, then go to **Users → User Check**.

You can delete it once you've finished. It leaves nothing behind.

## What's here

| Path | What it is |
| --- | --- |
| `user-check/` | The plugin. This folder is what goes on wordpress.org. |
| `.wordpress-org/` | Screenshots for the listing. They go in the SVN `assets` folder, not in the zip. |
| `tests/` | Must-use plugins that hide a test account. **Throwaway websites only.** |

## How it works

- **Users screen side:** `get_users()` with every filter active, plus the `users_list_table_query_args` filter the Users screen applies. The page lives at `users.php`, and while the list is read WordPress is told the current screen is the Users screen, because hiding code often only runs there.
- **Database side:** reads the tables with direct SQL over WordPress's own connection (`$wpdb`), not through `WP_User_Query`. The `query` filter is set aside during each read and put back afterwards, so code that rewrites queries can't change the results.
- Accounts are compared by ID. Any that are only in the database are flagged.

## How to test it

Use a local or throwaway WordPress, never a live website.

1. Install the plugin and add an administrator with the username `hidden_admin`.
2. Open **Users → User Check**. Everything should match.
3. Copy `tests/hide-test-admin.php` into `wp-content/mu-plugins/`. The account disappears from **Users**, and User Check marks it "No" with a red summary.
4. Add `tests/hide-from-direct-queries.php` as well. User Check should still find the account.
5. Run the official Plugin Check plugin. It should report nothing.

Version 1.0.0 was tested on 22nd December 2026 with WordPress 7.2 on PHP 8.1 to 8.4, and WordPress 6.2 on PHP 8.1, with `WP_DEBUG` on.

## Limits

- It runs inside the same WordPress as any malware, and must-use plugins load first, so determined code could still tamper with the page. A clean result isn't proof.
- It uses WordPress's own database connection. A `db.php` file in `wp-content` can replace that connection entirely, so harmful code there could still hide an account.
- It can't copy every condition. Hiding code that checks the web address, for example, may not run on this page, so its account could be marked "Yes".
- An account given administrator-level permissions directly, without the Administrator role, isn't counted as an administrator. It shows as "extra permission" in the Role column.
- Single websites only. On multisite it shows a notice and stops.

## Making the zip

```
zip -r user-check.zip user-check -x "*.DS_Store"
```

## Licence

GPL-2.0-or-later. See [LICENSE](LICENSE).
