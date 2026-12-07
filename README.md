# Share Preview

A WordPress plugin for sharing unpublished posts, pages and custom post types with people who don't have a login.

It replaces Public Post Preview, whose links expire on a timer that's shared by the whole site.

## What it does

- **One link per post.** Each link is a random token saved with the post, so it stays the same until you change it.
- **Expiry for each post.** 1, 3, 7, 14, 30 or 90 days, a date you pick, or never. A link lasts exactly as long as you set.
- **Turn off or replace.** "Turn off link" stops it straight away. "New link" makes a new one and the old one stops working.
- **Turns off on publish.** Once a post goes live, old preview links send people to the real page.
- **Any post type.** Choose which types get previews in **Settings → Share Preview**. Only types with public pages are listed.
- **See every link.** **Tools → Shared previews** lists every live link on the site, with a button to turn each one off.
- **Kept private.** Preview pages are marked noindex and sent with no-cache headers.

## Using it

1. Save a draft.
2. In the editor sidebar, find **Share preview**, pick an expiry and click **Create link**.
3. Click **Copy link** and send it.

## Moving from Public Post Preview

Old Public Post Preview links won't carry over. Deactivate that plugin, activate this one, and create new links for any drafts you're sharing right now.

## Notes

- If your host or CDN caches every page (for example Cloudflare "Cache Everything"), exclude URLs containing `sp=` from the cache.
- Uninstalling the plugin deletes its settings and every link.

## For developers

Filters:

- `share_preview_post_types` (array): post types that can be shared.
- `share_preview_link` (string, WP_Post): the shareable URL.

Action:

- `share_preview_show` (WP_Post): runs just before a shared preview is shown.

Requires WordPress 6.5 and PHP 8.0.
