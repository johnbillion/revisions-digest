=== Revisions Digest ===
Contributors: johnbillion, adamsilverstein
Tags: revisions, digest, changes, email, notifications
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See what changed on your site and who changed it, with digests of content changes built from revisions.

== Description ==

Revisions Digest builds a digest of recent content changes from your post revisions. It answers "what changed on this site recently, and who changed it?" without opening the revisions screen for every page. It is a good fit for documentation sites, handbooks and any site where several people edit published content.

For the chosen period (day, week or month) a digest lists:

* **Edited content** - a diff of the title, excerpt and content between the oldest and newest revision in the period, and who made the changes. Block content is compared block by block, so you see which block changed and its text, not the block markup.
* **New content** - posts first published in the period.
* **Removed content** - published posts moved to the trash in the period.

= Ways to read a digest =

* **Dashboard widget** - a Recent Changes widget with expandable diffs, the number of lines added and removed for each edit, a Mark reviewed button that hides an entry until it is edited again, Today, This Week and This Month views, and a My content filter that shows only changes other people made to your posts, for users who can edit the content in the digest.
* **Content Changes screen** - the whole digest under Dashboard > Content Changes, with side-by-side diffs, filters for period, content type, author and My content, grouping by date, author or terms, and pagination.
* **Email** - subscribe to a daily, weekly or monthly email from the widget, for all tracked content, only some content types, authors, posts or terms, or only changes other people made to your content. Every email has an unsubscribe link.
* **RSS feed** - an optional feed for logged in users who can edit the content in the digest.
* **REST API** - `GET /wp-json/revisions-digest/v1/digest` for users who can edit the content in the digest.
* **Abilities API** - a `revisions-digest/get-digest` ability on WordPress 6.9 or later, so AI agents and MCP clients can ask what changed, for users who can edit the content in the digest.
* **WP-CLI** - `wp revisions-digest list` with table, JSON, CSV and YAML output.
* **Webhooks** - a JSON summary POSTed to the URLs you choose once per period. It works with Slack incoming webhooks as is.
* **Network dashboard** - on multisite, a widget on the network admin dashboard lists recent changes across the most recently updated sites.

= Settings =

Settings are under Settings > Reading:

* **Period** - how far back the widget, feed and webhooks look.
* **Post types** - which public post types are included. Pages only by default.
* **Watch list** - limit the digest to specific posts, or to posts in specific terms.
* **Webhooks** - the URLs that receive the summary.
* **RSS feed** - turn the feed on or off.
* **AI summaries** - add an AI-generated one-sentence summary to each edited post. Off by default.

= For developers =

The `RevisionsDigest\Digest` class returns the same data every channel uses, grouped by post, date, user or taxonomy. Filters are available for the post types, the watch list, the cache lifetime and the webhook payload. See the [GitHub repository](https://github.com/adamsilverstein/revisions-digest) for the full documentation, and to report bugs or contribute.

== Installation ==

1. Install the plugin from the Plugins screen, or upload the `revisions-digest` folder to `/wp-content/plugins/`.
2. Activate Revisions Digest on the Plugins screen.
3. Open the dashboard to see the Recent Changes widget.
4. Visit Settings > Reading to choose the period, the post types and the other options.

== Frequently Asked Questions ==

= Which content is included? =

Pages only, by default. Choose other post types under Settings > Reading > Revisions Digest Post Types. Revisions must be enabled for a post type for its edits to appear.

Changes to categories, tags and other public taxonomies and to the featured image are listed too, for edits saved since version 1.2.0. They are recorded with each content revision, so a change saved on its own shows once a later content edit is saved. Developers can make those saves write their own revision with the `revisions_digest_revision_on_meta_change` filter, but each one counts towards the `WP_POST_REVISIONS` limit and can push older content revisions out. Custom fields are only listed when registered with `revisions_enabled` or added with the `revisions_digest_tracked_meta_keys` filter; fields whose key starts with an underscore are never shown unless added that way.

= How are changes to blocks shown? =

Each changed block gets a heading such as "Paragraph changed" or "Image added", followed by the text that changed, with the changed words highlighted. Attribute changes are described in words, eg. "Alignment changed from "left" to "center"". Added, removed and moved blocks are listed as such. Classic content keeps the line diff. Developers can turn block diffs off with the `revisions_digest_block_diffs` filter.

= A page I edited is not in the digest. Why? =

Digests are cached for up to an hour and refreshed when content is saved, so check the selected period first. An edit also needs revisions to compare: if revisions are disabled, or limited to a single revision with `WP_POST_REVISIONS`, there is nothing to build a diff from. A page created with WP-CLI, the REST API or an importer and first edited before version 1.1.0 has no earlier revision for that edit either; later edits are shown.

= The widget says some changes are not shown. Where are they? =

The widget lists the 20 most recent changes, and each digest looks at up to 100 recently changed posts of each kind (edited, published, trashed). The rest are counted in the note. Emails, the RSS feed, the REST API, WP-CLI and webhooks are not limited to 20, but they all share the limit of 100 posts of each kind. The RSS feed and webhooks leave the extra posts out without a note. Developers can change both limits with the `revisions_digest_widget_limit` and `revisions_digest_max_posts` filters.

= Who can see the digest? =

The dashboard widget, email subscriptions, RSS feed and REST API need a user who can edit one of the post types in the digest, eg. pages when the digest covers pages. Each user then only sees changes to posts they are allowed to edit. Developers can change the required capabilities with the `revisions_digest_view_capability` filter.

Password protected posts, autosaves, changes made before a post became public and trashed posts that were never published are left out of every digest, including emails and webhooks.

= Who can receive the digest by email? =

Users who can see the digest can subscribe their own account email address, up to 5 subscriptions each, and the digest follows that address if they change it. An email only includes changes to posts the subscription's owner can edit. Administrators can subscribe any address, and can see and manage every subscription. They can change the frequency of another user's subscription, but not where it is sent. A subscription is paused while its owner cannot see the digest, and removed when the owner is deleted or removed from the site. The unsubscribe link in each email opens a page asking you to confirm.

= Emails are not arriving. What should I check? =

Emails are sent by an hourly WP-Cron event using `wp_mail()`. Make sure WP-Cron is running and that the site can send email. Use Send Test next to a subscription in the widget to check delivery. By default Send Test is limited to one email per minute, for each user and for each subscription.

= A webhook is not being delivered. What should I check? =

The last failed delivery for each URL is shown under the Webhooks setting on Settings > Reading. URLs that point to a local or private address, or use a port other than 80, 443 or 8080, are refused. Redirects are not followed; a redirect is reported with the address it points to. To send to a service on your own network, allow its host with the `http_request_host_is_external` filter and its port with the `http_allowed_safe_ports` filter. Both are WordPress core filters. On WordPress versions that do not block link-local addresses themselves, the plugin's own check for them is best effort.

= Can I hide changes I have already looked at? =

Yes. Use Mark reviewed on an entry in the dashboard widget and it is hidden for you, until the post is edited again. Check Show reviewed changes to see them. Other users, emails and feeds are not affected.

= Can I follow only some pages? =

Yes. Add post IDs or term IDs to the watch list under Settings > Reading and the digest only includes those posts and any post in those terms.

= Can I see only changes other people made to my posts? =

Yes. Tick My content in the dashboard widget, or tick "Only changes other people made to my content" on an email subscription. It includes edits to posts you wrote when someone else was involved, your posts that someone else published or trashed, and your posts trashed before 1.2.0 (when who trashed them was not recorded). Edits only you made, and posts you published or trashed yourself, are left out. The Content Changes screen has the same filter.

= Can an email subscription cover only some content? =

Yes. When adding or editing a subscription in the widget, open "Limit what this subscription includes" and pick content types, authors, or post and term IDs to watch. Parts left empty use the site-wide settings. A subscription can only narrow the content types set under Settings > Reading, and still only includes posts its owner can edit.

= Does it work on multisite? =

Yes. Each site has its own digest, settings and subscriptions. When the plugin is network activated, super admins also get a Recent Changes Across the Network widget on the network admin dashboard. It covers the 20 most recently updated sites and only reads the digest each site has cached for itself, so it stays fast on large networks. A site without a cached digest is asked to build one in the background and shows up once it is ready. Content types that only one site's plugins or theme register are shown on that site's dashboard, not in the network widget. `wp revisions-digest network` lists the same changes from the command line. Network email subscriptions are not available yet.

= Does the plugin send data anywhere? =

Only to the webhook URLs you add yourself, to the email addresses that subscribe, and, if an administrator turns on AI summaries, to the site's AI provider. Nothing is sent by default.

= How do AI summaries work? =

When an administrator turns on Settings > Reading > Revisions Digest AI Summaries, each edited post gets a one-sentence summary, labelled as AI-generated, in the widget, email, feed, REST API and webhooks. The plugin ships no model and stores no API keys: summaries come from the WordPress AI client (WordPress 7.0 and later) or from a plugin using the `revisions_digest_ai_summary` filter. Without either, nothing changes.

For each edited, published post without a password, the title and the changed lines (as plain text, capped at 6,000 characters together) are sent to that provider. Summaries are generated in the background by WP-Cron, a few at a time, once per change, and stored. With `DISABLE_WP_CRON` set they are generated when your server's cron runs. Test emails only include summaries that already exist. Summaries are only shown to people who can already see that change.

== Screenshots ==

1. The Recent Changes dashboard widget, with diffs for edited pages and the email subscription form.
2. The Revisions Digest settings on the Reading settings screen.
3. The Content Changes screen, filtered to the posts one author changed, with a side-by-side diff.

== Changelog ==

= 1.2.0 =

* Add a network-wide digest for multisite: a Recent Changes Across the Network widget on the network admin dashboard and a `wp revisions-digest network` command.
* New Content Changes screen under Dashboard, with side-by-side diffs, filters for period, content type and author, grouping and pagination. The dashboard widget links to it.
* REST API: new `post_type`, `author` and `split_view` parameters, and `post_type` and `group_label` fields on each change.
* Add optional AI summaries of each edited post, from the WordPress AI client or the `revisions_digest_ai_summary` filter. Off by default.
* Each email subscription can choose its own scope: content types, authors, and watched posts and terms. Subscriptions with no scope keep using the site-wide settings.
* Add a My content view: a widget toggle, an email subscription option and a `mine` REST API parameter that show only changes other people made to your content.
* Show block-aware diffs: changed text without block markup, attribute changes in words, and added, removed and moved blocks. Classic content keeps the line diff. Turn it off with the `revisions_digest_block_diffs` filter.
* Add `diff_format` to REST API changes.
* Register the digest with the Abilities API as `revisions-digest/get-digest` on WordPress 6.9 or later.
* Mark entries in the dashboard widget as reviewed to hide them, or mark them from the Content Changes screen. Marks are per user, and a later edit brings the entry back. The REST API flags reviewed changes and adds a route to set the mark.
* Show changes to categories, tags and other public taxonomies, the featured image and tracked custom fields, in the widget, emails and the REST API (`meta_changes`). Saves that change only these can write their own revision with the `revisions_digest_revision_on_meta_change` filter. Filters: `revisions_digest_tracked_taxonomies` and `revisions_digest_tracked_meta_keys`.

= 1.1.0 =

* Show the number of lines added and removed for each edited entry in the dashboard widget, and add `lines_added` and `lines_removed` to the REST API response.
* Digests are no longer cut off at the site's posts per page setting. Each query returns up to 100 posts, the newest first, and the widget and emails say when changes are not shown. Change the limit with the `revisions_digest_max_posts` filter, up to 500 by default.
* The dashboard widget shows the 20 most recent changes. Change it with the `revisions_digest_widget_limit` filter.
* The REST API response includes `total` and `omitted` counts.
* Fix: the first edit of a page created already published, eg. with WP-CLI, the REST API or an importer, now appears in the digest.
* Fix: newly published and trashed pages read "New content by" and "Removed content by" instead of "Changed by".
* REST API: each change includes its `type`.
* Stored data is checked when it is read: a cached digest entry without a post ID is left out, an email subscription without an email address or frequency is not sent or shown but stays stored, and a `revisions_digest_webhook_payload` filter that returns something other than an array is ignored in favor of the unfiltered payload.

= 1.0.0 =

* First release on WordPress.org.
* Dashboard widget with day, week and month views.
* Email subscriptions, RSS feed, REST API endpoint, WP-CLI command and webhooks.
* Watch list and post type settings.
* Requires WordPress 6.0 and PHP 7.4.
