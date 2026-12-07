# Share Preview

A WordPress plugin for sharing unpublished posts, pages and custom post types with people who don't have a login.

It replaces Public Post Preview, whose links expire on a timer that's shared by the whole site.

## What it does

- **Readable links.** Links look like `yoursite.com/preview/acme-homepage-k3f9x2ab7qmd`: the post's slug, then a 12-character code that can't be guessed. Only the code matters, so the link keeps working if the slug changes. You can change the word `preview` in **Settings → Share Preview**.
- **One link per post.** The link stays the same until you change it.
- **Expiry for each post.** 1, 3, 7, 14, 30 or 90 days, a date you pick, or never. A link lasts exactly as long as you set.
- **Turn off or replace.** "Turn off link" stops it straight away. "New link" makes a new one and the old one stops working.
- **Turns off on publish.** Once a post goes live, old preview links send people to the real page.
- **Dies in the bin.** Trashing a post kills its link for good. Restoring it doesn't bring the link back.
- **Safe with duplicate-post plugins.** A copy of a post doesn't inherit the original's link.
- **Any post type.** Choose which types get previews in **Settings → Share Preview**. Only types with public pages are listed.
- **See every link.** **Tools → Shared previews** lists every live link on the site, with a button to turn each one off.
- **No canonical tag.** Previews don't claim an address, so nothing points search engines at a draft. Yoast, Rank Math, All in One SEO and SEOPress are told to leave the canonical and robots tags off too.
- **Kept out of search engines.** Preview pages send `noindex, nofollow, noarchive`, both in the page and as an `X-Robots-Tag` header, and tell caches not to store them.

## Using it

1. Save a draft.
2. In the editor sidebar, find **Share preview**, pick an expiry and click **Create link**.
3. Click **Copy link** and send it.

## Moving from Public Post Preview

Old Public Post Preview links won't carry over. Deactivate that plugin, activate this one, and create new links for any drafts you're sharing right now.

## Notes

- If your host or CDN caches every page (for example Cloudflare "Cache Everything"), exclude URLs starting with `/preview/` (or whatever word you chose) from the cache.
- Sites with plain permalinks get links like `?sp=acme-homepage-k3f9x2ab7qmd` instead.
- Uninstalling the plugin deletes its settings and every link.

## For developers

Filters:

- `share_preview_post_types` (array): post types that can be shared.
- `share_preview_link` (string, WP_Post): the shareable URL.

Action:

- `share_preview_show` (WP_Post): runs just before a shared preview is shown.

Requires WordPress 6.5 and PHP 8.0.
