# Revisions Digest

A WordPress plugin that builds digests of content changes from post revisions. It answers "what changed on this site recently, and who changed it?" without opening the revisions screen for every page - useful for documentation sites, handbooks and any site where several people edit published content.

<img src=".wordpress-org/screenshot-1.png" alt="The Recent Changes dashboard widget, with line counts, Revisions and Mark reviewed links, and the block diff of an edited page expanded." width="420">

## Contents

- [What a digest contains](#what-a-digest-contains)
- [Who can see what](#who-can-see-what)
- [Ways to read a digest](#ways-to-read-a-digest)
- [Settings](#settings)
- [AI summaries](#ai-summaries)
- [How a digest is built](#how-a-digest-is-built)
- [Block diffs](#block-diffs)
- [PHP API](#php-api)
- [Filters](#filters)
- [Requirements](#requirements)
- [Installation](#installation)
- [Development](#development)

## What a digest contains

For the chosen period (day, week or month) a digest lists:

- **Edited content** - published posts with revisions in the period, with a diff of the title, excerpt and content between the oldest and newest revision, and the authors of the revisions made in the period. The oldest revision is the "before" side of the diff, so its author is not credited, and an entry can have no named author.
  Changes to terms (categories, tags and other public taxonomies), the featured image and tracked custom fields are listed under "Terms, featured image and fields", eg. "Categories: added News; removed Uncategorized". See [Terms, featured image and custom fields](#terms-featured-image-and-custom-fields).
- **New content** - posts first published in the period, shown as "New content by" the post author.
- **Removed content** - published posts moved to the trash in the period, shown as "Removed content by" the post author.

Only pages are included by default. Other post types can be added in the settings.

Content made of blocks is compared block by block: the diff names the block that changed, shows only its text, and describes attribute changes in words. See [Block diffs](#block-diffs).

## Who can see what

The dashboard widget, Content Changes screen, email subscriptions, RSS feed and REST endpoint are limited to users who can edit one of the post types in the digest: `edit_pages` for pages, `edit_posts` for posts, and the matching capability for a custom post type. Each user then only sees changes to posts they are allowed to edit. The capabilities can be changed with the `revisions_digest_view_capability` filter, which receives the list and can return a single capability to require instead:

```php
add_filter( 'revisions_digest_view_capability', function () {
	return 'edit_others_posts';
} );
```

Whatever the channel, a digest never includes:

- Password protected posts.
- Autosaves, which hold edits that have not been saved to the post.
- Changes made before a post became public: before it was published, while it was private or while it had a password.
- Trashed posts that were not published when they were trashed.

Custom code that shows a digest to a user should pass it through `Digest::filter_for_user()` first, see the [PHP API](#php-api).

## Ways to read a digest

| Channel | Where | Who can use it |
| --- | --- | --- |
| Dashboard widget | **Dashboard → Recent Changes** | Users who can edit the digest's post types, for the posts they can edit |
| Content Changes screen | **Dashboard → Content Changes** | Users who can edit the digest's post types, for the posts they can edit |
| Email | Subscribe from the dashboard widget | Users who can edit the digest's post types, for the posts they can edit |
| RSS feed | `/feed/revisions-digest/` once enabled | Logged in users who can edit the digest's post types, for the posts they can edit, or a feed reader using a user's private feed URL |
| REST API | `GET /wp-json/revisions-digest/v1/digest` | Logged in users who can edit the digest's post types, for the posts they can edit |
| Abilities API | `revisions-digest/get-digest`, for AI agents and MCP clients (WordPress 6.9 or later) | Logged in users who can edit the digest's post types, for the posts they can edit |
| WP-CLI | `wp revisions-digest list` | Anyone with shell access |
| Webhooks | JSON `POST` to the URLs you configure | Slack or any service that accepts a webhook |
| Network dashboard widget | **Network Admin → Dashboard → Recent Changes Across the Network** (multisite) | Super admins, for the posts they can edit on each site |

### Dashboard widget

The **Recent Changes** widget lists each changed post with a link to view it and a link to edit it. Edited entries show how many lines were added and removed, eg. "3 lines added 1 line removed", so the size of a change is visible before you expand the entry to see the diff. A side with no lines is left out, and new or removed content shows no counts. The **Today**, **This Week** and **This Month** buttons switch the period without reloading the page. **View all changes** opens the Content Changes screen for the period the widget shows.

The **My content** checkbox below the period buttons limits the widget to changes other people made to posts you wrote, so you can see at a glance whether anyone touched your content. The choice is kept as a WordPress user setting, so the widget opens on the same view next time, and **View all changes** carries it over to the Content Changes screen. See [My content](#my-content) for what counts.

The widget shows the 20 most recent changes. When there are more, a note at the bottom says how many are not shown, eg. "Up to 12 more changes are not shown." Change the limit with the `revisions_digest_widget_limit` filter, up to 100 (`-1` also means 100). This limit only applies to the widget: emails, the RSS feed, the REST API, WP-CLI and webhooks are not cut to 20. Every channel is still subject to the per-query limit described in [How a digest is built](#how-a-digest-is-built).

#### Marking changes reviewed

Each entry has a **Mark reviewed** button. Reviewed entries are hidden, and a **Show N reviewed changes** checkbox brings them back, each with a **Mark not reviewed** button. The marks are per user and per site, so marking an entry reviewed does not hide it for anyone else.

A mark applies to the change as it was when you marked it. A later edit to the post brings the entry back, so a post edited again after you reviewed it is never hidden. Marks older than two months are removed the next time you mark something, since no digest period reaches back that far. Only the widget hides reviewed entries: email, RSS, WP-CLI and webhooks list every change, and the REST API flags them (see below). Hidden entries still count toward the widget's limit of 20.

#### My content

The widget checkbox, the Content Changes filter, the `mine` REST parameter and ability input, and the subscription option all apply the same rule, for the current user (or the subscription's owner):

- **Edited posts** are included when the user wrote the post and at least one of the people credited with the change is someone else. Edits only the user made are left out. A revision saved with no logged-in user, eg. by cron or WP-CLI without `--user`, counts as someone else.
- **Newly published posts** are included when someone else published them, eg. an editor publishing a post written for the user. Posts the user published, and scheduled posts published by cron, are left out. The plugin records the publisher in the `_revisions_digest_published_by` post meta.
- **Trashed posts** are included unless the user trashed them. The plugin records who trashed a post in the `_revisions_digest_trashed_by` post meta, and forgets it when the post is restored. A post trashed before 1.1.0 has no record and is included, because losing a post is worth hearing about.

"Wrote" means the post's author, found with WP_Query's `author` argument. Plugins that add co-authors usually extend that argument, so their co-authored posts count too. Use the `revisions_digest_my_content_query_args` filter to change what counts as a user's content, and `revisions_digest_my_content_change` to change which changes are included.

### Content Changes screen

**Dashboard → Content Changes** shows the whole digest on one page, with room for the diffs.

<img src=".wordpress-org/screenshot-3.png" alt="The Content Changes screen, with filters, a side-by-side diff of a page title and a block diff of its content." width="640">

- **Period**, **Content type**, **Author** and **My content** narrow the list. See [My content](#my-content). The author choices are everyone with a change in the period that you can see.
- **Group by** groups the changes by date, author or terms. Grouping by author files each change under its first named author, while the **Author** filter matches any of a change's authors, so a change filtered to one person can sit under another author's heading when several people edited it.
- **Side by side** shows the before and after text in two columns, like the revisions screen. Turn it off for a single column. It is on by default on screens wider than 782px; narrower screens start with a single column. A [block diff](#block-diffs) of the content stays in one column, since it describes blocks rather than lines; the title and excerpt are still split.
- Ten changes per page, with first, previous, next and last page buttons. Change the number with the `revisions_digest_screen_per_page` filter (1 to 100).
- The filters are kept in the URL (`period`, `content_type`, `changed_by`, `group_by`, `split`, `paged`), so a view can be bookmarked or shared, and the browser's back button steps back through them.
- The result count and page are announced to screen readers when the results load, and focus moves to the results heading when you change page.
- Each change has a **Mark reviewed** button, the same mark as in the widget (see [Marking changes reviewed](#marking-changes-reviewed)). The screen lists reviewed changes too; only the button's label shows the mark.

The screen uses the same capability check as the widget, and reads its data from the [REST API](#rest-api). It needs JavaScript.

### Email

The widget includes an **Email Subscriptions** form. Pick daily, weekly or monthly, and the digest is emailed on that schedule. Each subscription can be edited, deleted or sent immediately with **Send Test**.

- Digests go to your own account email address, and follow it if you change it. Administrators can subscribe any address, and can see and manage every subscription. They can change the frequency of another user's subscription, but not where it is sent.
- Each digest covers the changes made since the previous one, going back at most three days, weeks or months for a daily, weekly or monthly subscription. It only includes posts the subscription's owner can edit.
- Each subscription can be limited to some content. Open **Limit what this subscription includes** in the form (or when editing a subscription) and pick any of:
  - **Content types**: some of the post types the digest covers. A subscription can only narrow the site-wide list on Settings > Reading, and only offers types its owner can edit.
  - **Authors**: only changes made by these users. An edit counts when one of the users who saved it is picked; a new or trashed post counts by its author. The list offers users who can see the digest (up to 200).
  - **Watch post IDs** and **Watch term IDs**: only these posts and the posts in these terms. When the site also has a watch list, a post has to be on both. Watched posts must be ones the owner can edit, and watched terms must be in a public taxonomy whose terms the owner can assign.
  - **Only changes other people made to my content**: see [My content](#my-content). It always means the subscription owner's content, also when an administrator sets it up for someone else.

  Leave a part empty to use the site-wide setting, so a subscription with nothing picked gets the same digest as before 1.1.0. Each part narrows the digest further, and the email still only includes posts the owner can edit. If the site stops covering a picked content type, or the owner can no longer edit it, the subscription includes nothing rather than widening back to every type. Editing a subscription keeps any stored content type or author the form can no longer offer, and a watched post the owner can no longer edit stays on the list but no longer matches, so neither widens the subscription. Each list holds up to 50 items.
- Each user can have up to 5 subscriptions. Change the limit with the `revisions_digest_max_subscriptions_per_user` filter.
- **Send Test** is limited to one email per minute, per user and per subscription. Change the wait with the `revisions_digest_test_email_throttle` filter.
- Every email carries an unsubscribe link, which opens a page asking you to confirm. Scheduled digests also carry the headers mail clients use for one-click unsubscribe.
- A subscription is paused while its owner cannot see the digest, and removed when the owner is deleted or removed from the site.

Emails are sent by an hourly WP-Cron event, so delivery depends on WP-Cron running and on the site being able to send mail.

### RSS feed

Enable the feed under **Settings → Reading → Revisions Digest RSS Feed**. The feed URL is shown next to the setting once it is on. The feed covers the configured digest period, one item per changed post the reader can edit, and is only served to logged in users who can edit the digest's post types.

Feed readers usually can't log in, so each user can optionally make a private feed URL under **Users → Profile → Revisions Digest** while the feed feature is on. The URL has a `revisions_digest_user_key` parameter holding the user's ID and a random key, eg. `revisions_digest_user_key=5-<key>`, and serves the feed as that user without a login, with the same capability check and the same posts. The URL appears as soon as you tick the option, and is turned on when you update your profile. Only a hash of the key is stored, so the URL is not shown again after that. Making a new URL replaces the old one, and the profile screen can also turn it off. Anyone with the URL can read the feed, and it can end up in server logs, so treat it like a password.

### REST API

```
GET /wp-json/revisions-digest/v1/digest?period=week&group_by=post&page=1&per_page=10
GET /wp-json/revisions-digest/v1/digest?post_type=post&author=3&split_view=true
```

| Parameter | Values | Default |
| --- | --- | --- |
| `period` | `day`, `week`, `month` | `week` |
| `group_by` | `post`, `date`, `user`, `taxonomy` | `post` |
| `page` | 1 or higher | `1` |
| `per_page` | 1 to 100 | `10` |
| `post_type` | One or more of the digest's post types, as a list or comma-separated | all |
| `author` | One or more user IDs; a change matches when any of its authors is listed | all |
| `split_view` | `true` renders the diffs with before and after columns | `false` |
| `mine` | `true` to only include changes other people made to the current user's content (see [My content](#my-content)) | `false` |

The `post_type` and `author` filters apply before pagination, so `X-WP-Total` counts the matching changes. An unknown post type or a user ID below 1 is rejected with a `400` error.

The response holds `period`, `group_by`, `mine`, `split_view`, `count`, `total`, `omitted`, an `authors` array and a `changes` array. `count` is the number of changes in this page of results and `total` the number across all pages, after the `post_type` and `author` filters. `omitted` is an upper bound on the changes left out of the digest because a query reached the `revisions_digest_max_posts` limit (see [How a digest is built](#how-a-digest-is-built)); it is counted for the whole site, not just the posts the requester can edit. `authors` lists everyone with a change in the period that the current user can see, before the `post_type` and `author` filters apply, as `id` and `display_name`. Each change has `post_id`, `post_title`, `post_type`, `type` (`modified`, `added` or `removed`), `post_url`, `edit_url`, `revision_url`, `authors`, `time_ago`, `modified_gmt`, the rendered diffs (`rendered`, `title_rendered`, `excerpt_rendered`), `diff_format`, the line counts (`lines_added`, `lines_removed`), `meta_changes` and the review state (`review_key`, `reviewed`). `meta_changes` lists term, featured image and custom field changes, each with `kind` (`terms`, `featured_image` or `meta`), `key` (taxonomy slug, `_thumbnail_id` or meta key), `label` and a translated `description`, eg. "added News; removed Events". `diff_format` is `blocks` when `rendered` holds a [block diff](#block-diffs) and `lines` when it holds the line diff of the raw content. Each rendered diff is a set of `<tr>` rows for a `<table class="diff">`. With `split_view`, the title, excerpt and line-diff content rows have before and after cells; a block diff stays in one column. The line counts cover the content, title and excerpt diffs together, skip blank lines, and are `0` for new and removed content. When `diff_format` is `blocks` the content's lines are the text lines the block diff shows, not lines of the raw markup. When the results are grouped, each change also has `group`, the group key, and `group_label`, a readable name for it: a formatted date, an author's name, or the term names. `time_ago` is a translated relative time for the latest change, eg. "3 hours ago", computed for each response; it is an empty string when the date is unknown. `modified_gmt` is the date of that change in GMT, without a timezone offset (eg. `2026-11-29T15:04:05`), or `null` when unknown. `post_url` and `edit_url` are `null` when there is no URL to give: for a post in the trash, since core neither shows nor edits it, or for one that no longer exists. `revision_url` opens the revisions screen comparing the first and last revisions in the period; it is `null` for new and removed content and when the user cannot edit the post. `post_title` is the rendered title, like `title.rendered` in the core REST API: it may contain HTML entities and markup, so escape it before inserting it as HTML. When [AI summaries](#ai-summaries) are on, each change also has `ai_summary`: plain text, or `null` until one has been generated. Totals are in the `X-WP-Total` and `X-WP-TotalPages` headers. Requests must be authenticated as a user who can edit the digest's post types.

`reviewed` is `true` when the current user marked the change reviewed in its current state. To set or clear the mark, send the change's `review_key`:

```
POST /wp-json/revisions-digest/v1/reviewed
{ "post_id": 42, "key": "modified:118:1764430800", "reviewed": true }
```

`reviewed` defaults to `true`; send `false` to clear the mark. The user must be able to view the digest and edit the post. Cookie-authenticated requests need the `wp_rest` nonce, as for any core endpoint.


### Abilities API

On WordPress 6.9 or later the digest is registered with the [Abilities API](https://developer.wordpress.org/apis/abilities-api/) as `revisions-digest/get-digest`, in the `revisions-digest` category, so AI agents and MCP clients can discover it and ask a site what changed. On older versions nothing is registered.

| Input | Values | Default |
| --- | --- | --- |
| `period` | `day`, `week`, `month` | `week` |
| `group_by` | `post`, `date`, `user`, `taxonomy` | `post` |
| `mine` | `true` to only include changes other people made to the current user's content (see [My content](#my-content)) | `false` |

The output has the same `period`, `group_by`, `mine`, `count`, `total`, `omitted` and `changes` as the REST response, and each change has the same fields, built by the same code. The REST response's `split_view` and `authors`, which the Content Changes screen uses, are not part of it. There is no paging, so `total` always equals `count`. Each digest query is still limited by `revisions_digest_max_posts` (see [How a digest is built](#how-a-digest-is-built)), and `omitted` is the upper bound on the changes left out because of it, so a client can tell when the results were cut. The permission check is the same as the REST endpoint's, and changes are limited to posts the current user can edit.

The ability is marked read-only and public. With the [MCP adapter](https://github.com/WordPress/mcp-adapter) active, it is listed on the adapter's default MCP server, so MCP clients connected to the site can call it. It is also shown in the REST API:

```bash
# Describe the ability, with its input and output schemas
curl -u editor:application-password https://example.com/wp-json/wp-abilities/v1/abilities/revisions-digest/get-digest

# Run it
curl -u editor:application-password 'https://example.com/wp-json/wp-abilities/v1/abilities/revisions-digest/get-digest/run?input[period]=day'
```

From PHP:

```php
$digest = wp_get_ability( 'revisions-digest/get-digest' )->execute( [ 'period' => 'month' ] );
```

### WP-CLI

```bash
# List recent changes (defaults: --period=week --group-by=post --format=table)
wp revisions-digest list
wp revisions-digest list --period=month --group-by=user --format=json

# Clear all cached digests
wp revisions-digest flush-cache

# Multisite: list changes across the most recently updated sites
wp revisions-digest network --max-sites=50 --format=json
```

`--format` accepts `table`, `json`, `csv`, `yaml` and `count`.


### Webhooks

Add one or more http(s) URLs under **Settings → Reading → Revisions Digest Webhooks**, one per line. Once per digest period a JSON summary is POSTed to each URL:

```json
{
  "text": "Example Site — 3 content changes in the latest digest.",
  "changes": [
    { "post_id": 42, "title": "Getting Started", "link": "https://…", "authors": 2 }
  ]
}
```

`link` is the post's edit screen when the sender can edit it and its permalink otherwise; webhooks are sent from cron, with no user logged in, so that is normally the permalink. It is an empty string for a post in the trash. The top-level `text` field works directly with Slack incoming webhooks. When [AI summaries](#ai-summaries) are on, each change also has `ai_summary` (a string, or `null`). Change the body with the `revisions_digest_webhook_payload` filter. The filter must return an array; if it returns anything else, the unfiltered payload is sent and a `_doing_it_wrong()` notice is raised.

A delivery counts as sent only when the endpoint answers with a 2xx status. Redirects are not followed: a redirect is reported as a failure that names the new address, so you can update the URL. If every URL fails, the digest stays due: it is tried again on the next hourly runs, and once a day after three failed runs, until one delivery succeeds. The last failure for each URL is shown under the setting.

Webhook requests go through WordPress's safe HTTP API, so URLs that point to loopback, private or link-local addresses are refused, as are ports other than 80, 443 and 8080. Older WordPress versions do not refuse link-local addresses (169.254.0.0/16, used by cloud metadata services), so the plugin checks for those itself. That check is best effort: it resolves the host just before the request, and cannot catch a host whose DNS answer changes in between. To reach a service on your own network, allow it with the core filters:

```php
// Allow an internal host.
add_filter(
	'http_request_host_is_external',
	function ( $external, $host ) {
		return 'mattermost.internal' === $host ? true : $external;
	},
	10,
	2
);

// Allow an extra port.
add_filter(
	'http_allowed_safe_ports',
	function ( $ports ) {
		$ports[] = 8065;
		return $ports;
	}
);
```

### Multisite

Each site of a network keeps its own digest, widget, subscriptions and settings. When the plugin is network activated, the network admin dashboard also gets a **Recent Changes Across the Network** widget that lists each site's recent changes, grouped by site, with links to each post's edit screen and to the site's dashboard for the full digest.

A site's digest is never built from the network admin. `switch_to_blog()` does not load a site's own plugins and theme, so post types and `revisions_digest_*` filters they add would be missing and the digest would not match the site's own. Instead:

- Each site builds its digest itself, in a single WP-Cron event on that site (`revisions_digest_build_network_summary`), using its own period, post types, watch list and filters. It is the same cached digest the site's dashboard widget shows.
- The network widget only reads those cached digests. A site with no current cached digest shows "Building this site's digest..." with a link to its dashboard, the event is scheduled on the site, and the site's cron runner is started (`revisions_digest_network_spawn_cron`, off when `DISABLE_WP_CRON` is set). The widget checks back every few seconds for about a minute.
- Changes to post types that are only registered by the site's own plugins or theme are left out of the network view, because their edit permissions can't be checked from the network admin. They still appear on the site's own dashboard.

Networks can have thousands of sites, so the widget is built to stay cheap:

- It only looks at the 20 most recently updated active sites with an update in the last month (`revisions_digest_network_max_sites`). Archived, spam and deleted sites are skipped. Core moves a site's `last_updated` date whenever published content of a public post type is saved, published or unpublished.
- Reading a site's summary is two option reads and one transient read while switched to it. Nothing is diffed in the network admin.
- Entries are limited to posts the viewer can edit on each site, and up to 5 are listed per site (`revisions_digest_network_entries_per_site`).

The widget needs `manage_network` (`revisions_digest_network_capability`). Network email subscriptions are not supported yet.

## Settings

All settings live under **Settings → Reading**.

![The Revisions Digest settings on the Reading settings screen.](.wordpress-org/screenshot-2.png)

| Setting | What it does |
| --- | --- |
| Revisions Digest Period | How far back the dashboard widget, RSS feed and webhooks look: daily, weekly (default) or monthly. |
| Revisions Digest Webhooks | URLs that receive the JSON summary each period. |
| Revisions Digest Watch List | Post IDs and term IDs to watch. When set, the digest only includes those posts and any post in those terms. Leave both empty to include everything. |
| Revisions Digest Post Types | Which public post types are included. Pages only by default. |
| Revisions Digest RSS Feed | Turns the RSS feed on. |
| Revisions Digest AI Summaries | Adds an AI-generated one-sentence summary to each edited post. Off by default. See [AI summaries](#ai-summaries). |

## AI summaries

A diff shows exactly what changed, but it takes reading. With **Settings → Reading → Revisions Digest AI Summaries** turned on, each edited post in the digest also gets a one-line summary, eg. "Rewrote the pricing section and fixed two typos." It is shown in the widget, email and RSS feed with an "AI-generated summary:" label, and returned as `ai_summary` in the REST API and webhook payload.

The setting is off by default, and only administrators can change it. While it is off, or while no provider is available, the digest is exactly as before and nothing is sent anywhere.

**Where summaries come from.** The plugin does not ship a model or store API keys. A summary comes from, in order:

1. The `revisions_digest_ai_summary` filter. Return a string to use it, or `null` to fall through.
2. The WordPress AI client (`wp_ai_client_prompt()`, WordPress 7.0 and later), when `wp_supports_ai()` is true and a configured provider supports text generation. Whether one does is checked in the background and when the settings screen is opened, not while a digest is displayed. Until a provider is found, the setting shows a notice and the digest is unchanged.

```php
add_filter(
	'revisions_digest_ai_summary',
	function ( $summary, array $context ) {
		// $context: post_id, earliest_id, latest_id, title, diff, prompt, system_instruction.
		// Send system_instruction as the system prompt: it holds every instruction,
		// and prompt holds only the content.
		return my_model_complete( $context['prompt'] ) ?: null;
	},
	10,
	2
);
```

**What is sent.** For each edited post: its title (at most 200 characters), and the lines that changed between the two revisions the digest compares, as plain text (removed lines prefixed `-`, added lines prefixed `+`, tags and block comments stripped, unchanged lines left out). Title and changes together are capped at 6,000 characters by default. All instructions go in the system instruction; the prompt holds only the title between `<title>` tags and the changes between `<changes>` tags, with any angle brackets in the content replaced, so the content cannot close those tags. The system instruction tells the model to treat it as data, not instructions. A change to markup alone has no changed text and is not sent. Only posts the digest already includes are sent, which means published posts without a password. New and removed posts have no diff and get no summary. Nothing about the people who made the edits is sent.

**When summaries are generated.** Never while a page loads, and displaying a digest writes nothing. A background job runs a minute after a published post is saved, and with the plugin's hourly event. It queues every edited post in the digest for the configured period that has no summary, then requests up to 5 (`revisions_digest_ai_summaries_per_run`), running again a minute later while any remain. Before a queued change is sent, it is checked again: the post must still be published without a password, its post type still in the digest, and the change still end at the post's newest revision. Otherwise it is dropped.

Emails and webhooks are sent from cron, so they generate any missing summaries for their own changes straight away. One limit covers each cron request, so a request never makes more than 5 requests in total. Test emails sent from the dashboard are not sent from cron, so they only include summaries that already exist. The same goes for the widget's other periods: a day or month view shows a summary when its change matches one already generated.

The job relies on WP-Cron. With `DISABLE_WP_CRON` set, summaries are generated when your server's cron runs `wp-cron.php`. With no cron running at all, none are generated.

Each summary is generated once per pair of revisions and stored in post meta, so a later edit gets a new summary. If the provider fails or times out, the entry shows no summary and the pair is tried again after six hours. Readers never see an error.

**Who sees them.** A summary is shown wherever its change is shown, so the same rules apply: only to users who can edit the post. Summaries are model output: the plugin strips tags from them, and escapes them in the widget, email and feed. The REST API and webhook payload return plain text, so escape `ai_summary` before inserting it as HTML.

## How a digest is built

Every channel goes through the same `Digest` class, so they all report the same changes.

```mermaid
flowchart TD
    consumers["Widget, email, RSS, REST API,<br>WP-CLI or webhook asks for a digest"] --> cache{"Cached copy<br>for these settings?"}
    cache -- yes --> done["Return the digest"]
    cache -- no --> query["Find published posts modified in the period<br>(post types setting)"]
    query --> watch["Keep only watched posts and terms<br>(when a watch list is set)"]
    watch --> revisions["For each post, load the revisions made in the period<br>plus the last one before it"]
    revisions --> bounds["Take the oldest and newest of those revisions"]
    bounds --> diff["Diff title, excerpt and content<br>and collect the revision authors"]
    diff --> lifecycle["Add posts published or trashed in the period"]
    lifecycle --> group["Group by post, date, user or taxonomy"]
    group --> store["Cache for one hour"]
    store --> done
```

The revision from just before the period is the baseline, so the diff shows everything that changed during the period and nothing older. The baseline never reaches back past the revision that was current when the post became public, and autosaves are ignored. The plugin records that moment when a post is published or has its password removed. For a post with nothing recorded, such as one published before the plugin was activated, the publish date is used instead. A post needs at least two revisions in that window to appear as an edit. WordPress saves no revision when a post is created already published, as WP-CLI, the REST API and importers do, so before the first edit of such a post the plugin saves its published state as a revision, credited to the post's author. That gives the edit a baseline to diff against. Posts edited before this was in place (1.1.0) still have no baseline for their first edit.

A post published in the period and then edited is listed as an edit, not as new content, with a diff from the version that was published. That keeps edits made after publishing, and who made them, visible. A post published in the period and not edited since is listed as new content.

### Terms, featured image and custom fields

WordPress revisions only hold the title, content and excerpt. So that other changes can be shown, every revision of a post type in the digest gets a snapshot of the post's terms, featured image and tracked custom fields, stored in the revision's `_revisions_digest_snapshot` meta. The digest compares the snapshots on the oldest and newest revisions.

By default no extra revisions are written: snapshots ride along on the revisions WordPress saves for title, content and excerpt changes. A term, image or field change saved together with a content edit, or before one, is reported. A change saved on its own is reported once a later content edit in the period saves a revision, and not at all if none follows.

To report those changes on their own, have such saves write a revision:

```php
add_filter( 'revisions_digest_revision_on_meta_change', '__return_true' );
```

The trade-off: each of those revisions counts towards `WP_POST_REVISIONS`. On a site that keeps few revisions, a run of category changes pushes older content revisions out, so the digest's diff starts later and those versions can no longer be restored from the revisions screen. Leave it off when revisions are limited.

- **Taxonomies:** public taxonomies with an admin UI, eg. categories and tags. Change the list with `revisions_digest_tracked_taxonomies`.
- **Featured image:** shown by attachment title, or file name when it has none.
- **Custom fields:** none by default, except unprotected meta registered with `revisions_enabled` (WordPress 6.4+). Protected keys, starting with an underscore, are left out unless added with `revisions_digest_tracked_meta_keys`. Values are shown to everyone who can edit the post, so do not track keys that hold secrets.

```php
add_filter( 'revisions_digest_tracked_meta_keys', function ( array $keys, string $post_type ): array {
	if ( 'product' === $post_type ) {
		$keys[] = 'price';
	}
	return $keys;
}, 10, 2 );
```

Limits:

- Only revisions saved since 1.1.0 have a snapshot. When the oldest revision in a diff has none, no term, image or field changes are listed for that entry.
- Snapshots are taken when the revision is saved. A term or field changed without saving the post is picked up by the next revision.
- On WordPress 6.0 to 6.3, core saves the revision before the block editor's REST request stores terms and the featured image. A snapshot then holds the terms from before that save, so the change shows with the next revision instead, and with `revisions_digest_revision_on_meta_change` on, a term-only change from the block editor writes no revision at all. Saves through `wp_update_post()` (classic editor, quick edit, WP-CLI) are not affected.
- Adding or removing a taxonomy or meta key from what is tracked is not a change to any post: only taxonomies and keys in both snapshots are compared.
- Long values are cut to 200 characters in the widget, emails and REST descriptions.
- A renamed term or attachment is not a change to the post; names are shown as they were when each revision was saved.

Each of the three queries (edited, published and trashed posts) returns at most 100 posts, newest first. Posts past that limit are left out of every channel. The widget, emails and WP-CLI say "Up to N more changes are not shown." and the REST API returns the count as `omitted`; the RSS feed and webhook payload are cut off without a note. A post that is both published and edited in the period is counted once. The count is still an upper bound, because not every matching post has a change to show.

Raise or lower the limit with the `revisions_digest_max_posts` filter; `-1` means the ceiling. Each extra post costs a revisions query and a diff when the digest is built, so the limit is capped at 500 posts per query. Change the cap with the `revisions_digest_max_posts_ceiling` filter.

```php
add_filter( 'revisions_digest_max_posts', function () {
	return 250;
} );
```

Digests are cached in a transient for an hour. The cache is cleared whenever a post is saved or deleted, and `wp revisions-digest flush-cache` clears it by hand.

## Block diffs

A line diff of block content is mostly noise: changing an image's alignment shows the `<!-- wp:image {...} -->` comment and the wrapper markup on both sides. When either side of the diff has blocks, the content is compared block by block instead.

| Change | Shown as |
| --- | --- |
| Text edited | A "Paragraph changed" heading, then the old and new text with the changed words highlighted. No delimiters or wrapper markup. |
| Attribute changed | A heading, then one line per attribute, eg. `Alignment changed from "left" to "center".` Sources, links and alt text in the markup (eg. an image's `src`) count as attributes. |
| Markup changed, same text and attributes | `Formatting changed.` (eg. a word made bold) |
| Block added or removed | "Image added" or "Image removed", with the block's text, or its source, alt text and link when it has no text. A block added or removed with its parent is folded into the parent's entry. |
| Block moved | "Paragraph moved", with the first line of its text. |
| Nested block changed | The heading names the parents, eg. "Columns › Column › Paragraph changed". Blocks are compared at every depth. |
| Classic content or a Custom HTML block changed | The line diff of its markup, as before. |

How blocks are paired, since blocks have no stable ID:

1. Both revisions are parsed with `parse_blocks()` and flattened in document order.
2. Identical blocks at the start and end are set aside, then the longest run of identical blocks in order is paired as unchanged.
3. An identical block found out of order is a move.
4. Between the unchanged blocks, two blocks of the same type are one edited block when their words overlap by at least 30%, or when each side has only one block of that type there.
5. Blocks still left over are tried once more across the whole post, for a block that was edited and moved at once. Blocks with text need a 30% word overlap; blocks without text (eg. images) need to be the only leftover block of their type on each side. These show as "changed" with a "Moved." note.
6. Anything left is added or removed.

Attributes are compared after flattening and in key order, so `{"level":3}` and `{"level":"3"}`, or the same keys in another order, are not a change. Pairing is greedy, block by block in document order, so with several similar blocks a later block can lose a closer match to an earlier one.

The line diff of the raw content is still used when neither side has blocks, when more than 300 blocks per side are left to pair after step 2 (to keep long posts cheap), and when no block changed but the raw content did, eg. whitespace inside a block's markup.

The widget, email, RSS feed and REST API all show the same rendered diff, so they switch together. The `lines_added` and `lines_removed` counts follow the diff that is shown: with a block diff they count the text lines it shows, so an attribute change or a move adds nothing to them. The title and excerpt diffs are unchanged, and the "made small changes" style descriptions still count changed lines of the raw content.

To keep the line diff everywhere:

```php
add_filter( 'revisions_digest_block_diffs', '__return_false' );
```

Cached digests keep the diff they were built with until the cache refreshes (at most an hour), so run `wp revisions-digest flush-cache` after changing these filters.

## PHP API

The `RevisionsDigest\Digest` class is the entry point for custom integrations.

```php
use RevisionsDigest\Digest;

// Changes from the last week, one entry per post (the defaults).
$digest  = new Digest();
$changes = $digest->get_changes();

// A different period and grouping.
$digest  = new Digest( Digest::PERIOD_MONTH, Digest::GROUP_BY_USER );
$changes = $digest->get_changes();

// Everything since a custom timestamp.
$digest  = new Digest( Digest::PERIOD_WEEK, Digest::GROUP_BY_POST, strtotime( '-3 days' ) );
$changes = $digest->get_changes();
```

Periods: `Digest::PERIOD_DAY`, `Digest::PERIOD_WEEK`, `Digest::PERIOD_MONTH`.

Grouping: `Digest::GROUP_BY_POST`, `Digest::GROUP_BY_DATE`, `Digest::GROUP_BY_USER`, `Digest::GROUP_BY_TAXONOMY`.

`get_grouped_changes()` returns the same changes with a plain language `description` added, eg. "Sarah made major changes 3 days ago" or "3 authors made 12 changes in the last month".

A fourth argument narrows the digest. Each key is optional, and a missing key leaves that part at the site-wide setting:

```php
$digest = new Digest(
	Digest::PERIOD_WEEK,
	Digest::GROUP_BY_POST,
	null,
	[
		'post_types' => [ 'post' ],          // Only within the site-wide post types.
		'authors'    => [ 2, 5 ],            // Only changes by these users.
		'watch'      => [                    // Narrows the site-wide watch list.
			'post_ids' => [ 12 ],
			'term_ids' => [ 7 ],
		],
		'mine'       => 5,                   // Only others' changes to user 5's posts.
	]
);
```

`get_changes()` returns the digest for the whole site. `Digest::filter_for_user( $changes, $user_id )` narrows it to the posts a user can edit; the user defaults to the current one.

Function wrappers are available too:

```php
$changes = \RevisionsDigest\get_digest_changes();
$changes = \RevisionsDigest\get_digest_changes_for_period( Digest::PERIOD_DAY );
$changes = \RevisionsDigest\get_digest_with_descriptions( Digest::PERIOD_WEEK, Digest::GROUP_BY_USER );
```

## Filters

| Filter | Purpose |
| --- | --- |
| `revisions_digest_ai_summaries_per_run` | How many summaries one cron run may request. Default `5`. |
| `revisions_digest_ai_summary` | Supply the [AI summary](#ai-summaries) of a change from any model. Return a string, or `null` to use the WordPress AI client. |
| `revisions_digest_ai_summary_max_chars` | The most characters of title and changed text sent for one summary. Default `6000`. |
| `revisions_digest_block_diff_max_blocks` | Change how many blocks per side may be left to pair before the line diff is used instead. Default `300`. |
| `revisions_digest_block_diffs` | Return `false` to show the line diff of the raw content instead of the [block diff](#block-diffs). Receives the post ID. |
| `revisions_digest_cache_ttl` | Change how long a digest is cached, in seconds. Return `0` to turn caching off. |
| `revisions_digest_max_posts` | Change how many posts each digest query returns (edited, published and trashed are queried separately). Default `100`, at most the ceiling below. `-1` uses the ceiling. |
| `revisions_digest_max_posts_ceiling` | Change the most posts each digest query may return, whatever `revisions_digest_max_posts` says. Default `500`. |
| `revisions_digest_max_subscriptions_per_user` | Change how many email subscriptions each user may have. Receives the limit and the user ID. Default `5`. |
| `revisions_digest_my_content_change` | Change whether a change belongs in a user's [My content](#my-content) digest. Receives the decision, the change and the user ID. |
| `revisions_digest_my_content_query_args` | Change the WP_Query arguments that find a user's posts for [My content](#my-content). Receives `[ 'author' => $user_id ]` and the user ID. |
| `revisions_digest_network_capability` | Change the capability needed for the network widget. Default: `manage_network`. |
| `revisions_digest_network_enabled` | Turn the network digest on or off. Default: on when the plugin is network activated. |
| `revisions_digest_network_entries_per_site` | Change how many changes the network widget lists per site. Default: 5. |
| `revisions_digest_network_max_sites` | Change how many of the most recently updated sites the network digest covers. Default: 20. |
| `revisions_digest_network_site_query_args` | Change the `get_sites()` arguments that pick the sites in the network digest. |
| `revisions_digest_network_spawn_cron` | Whether to start a site's cron runner after asking it to build its digest for the network view. Default: true unless `DISABLE_WP_CRON` is set. |
| `revisions_digest_post_types` | Change the post types included in the digest. |
| `revisions_digest_pre_resolve_webhook_host` | Short-circuit the plugin's own DNS lookup when checking a webhook host. Core's URL validation still does its own lookup; if that fails for a host this filter resolved to a public address, the URL is kept as unresolved. Mostly useful in tests. |
| `revisions_digest_revision_on_meta_change` | Return `true` to write a revision when a save changes only terms, the featured image or tracked custom fields. Default `false`, because those revisions count towards `WP_POST_REVISIONS`. |
| `revisions_digest_screen_per_page` | Change the number of changes per page on the Content Changes screen. Default `10`, between 1 and 100. |
| `revisions_digest_subscription_scope` | Change the scope an email subscription's digest is built with (`post_types`, `authors`, `watch`, `mine`). Receives the scope and the subscription. It can only narrow the digest. |
| `revisions_digest_test_email_throttle` | Change how many seconds **Send Test** waits between emails, per user and per subscription. Receives the seconds, the subscription ID and the user ID. Default `60`. |
| `revisions_digest_tracked_meta_keys` | Change the custom fields whose changes are shown, per post type. Default: unprotected meta registered with `revisions_enabled`. |
| `revisions_digest_tracked_taxonomies` | Change the taxonomies whose term changes are shown, per post type. Default: public taxonomies with an admin UI. |
| `revisions_digest_view_capability` | Change the capabilities that allow seeing the widget, Content Changes screen, RSS feed and REST endpoint. Default: the `edit_posts` capability of each post type in the digest. |
| `revisions_digest_watch` | Change the watch list (`post_ids` and `term_ids`). |
| `revisions_digest_webhook_payload` | Change the JSON body sent to webhooks. |
| `revisions_digest_widget_limit` | Change how many changes the dashboard widget shows, from 1 to 100. Default `20`. Other channels are not affected. |

## Requirements

- WordPress 6.0 or later
- PHP 7.4 or later
- Revisions enabled for the post types you want to track

## Installation

1. Upload the `revisions-digest` folder to `/wp-content/plugins/`, or install the zip from **Plugins → Add New → Upload Plugin**.
2. Activate **Revisions Digest** on the **Plugins** screen.
3. Open the dashboard to see the **Recent Changes** widget, and visit **Settings → Reading** to adjust the settings.

## Development

Install the dependencies:

```bash
composer install
npm install
```

### Linting and static analysis

```bash
composer lint        # PHPCS, WordPress coding standards
composer lint:fix
composer phpstan     # PHPStan
npm run lint         # ESLint and Stylelint
npm run lint:fix
```

[husky](https://typicode.github.io/husky/) and [lint-staged](https://github.com/lint-staged/lint-staged) run the linters on staged files before each commit. The hook is installed by `npm install`.

### Tests

Set up the WordPress test suite once:

```bash
bin/install-wp-tests.sh <db-name> <db-user> <db-pass> [db-host] [wp-version]
```

Then run the tests:

```bash
./vendor/bin/phpunit
```

The network digest tests are in the `ms-required` group and are skipped unless the suite runs as multisite:

```bash
WP_MULTISITE=1 ./vendor/bin/phpunit
```

### Building the plugin zip

```bash
npm run plugin-zip
```

This writes `build/revisions-digest.zip`, leaving out everything listed in `.distignore`. The wordpress.org deploy workflow applies the same file, so the zip holds exactly what a release ships.

### Releasing

Publishing a GitHub release runs `.github/workflows/deploy-to-wordpress-org.yml`, which pushes the tagged code to the wordpress.org plugin repository along with the icon, banner and screenshots in `.wordpress-org`. Before tagging, update the version in `revisions-digest.php` (the header and the `VERSION` constant), `package.json` and the `Stable tag` in `readme.txt`.

## Credits

Created by [John Blackbourn](https://johnblackbourn.com/) and maintained by [Adam Silverstein](https://github.com/adamsilverstein).

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
