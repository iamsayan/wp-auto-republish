# Changelog

All notable changes to RevivePress are listed here, newest first. The same notes appear on [WordPress.org](https://wordpress.org/plugins/wp-auto-republish/#developers) and in the [documentation](https://wprevivepress.com/docs/help/changelog/).

## 2.1.0
Release Date: 12th December, 2026

RevivePress 2.1 is a large feature release. It adds an AI layer (Build with AI, Write with AI, Abilities and MCP), six new social networks, a Results dashboard that measures what each republish achieved, Google Search Console and IndexNow, AI Content Refresh Pro, a Content Calendar, WooCommerce mode and internal link suggestions. Every admin screen now shares one consistent design, and the plugin does far less work on ordinary page views.

### New in the free version

* Added: "Build with AI" on the Add Rule screen. Describe the rule in plain language, refine it with follow-up messages, then create it in one click or open it in the builder with the AI-filled fields highlighted. Nothing is saved until you confirm.
* Added: A Rule summary card in the rule builder, with one line per section that jumps to its card and the upcoming runs below. Schedules now read naturally, such as "Every day" instead of "Every 1 Days".
* Added: Rule templates (Daily evergreen boost, Monday throwback, Weekend revival, Popular posts, twice a week) that open pre-filled in the builder for review.
* Added: A new Add Rule start screen to choose between a blank rule, a template or Build with AI.
* Added: "Write with AI" in the post editor suggests fresh titles and "Updated on" notes, with an hourly per-user limit.
* Added: RevivePress → AI screen showing the AI provider status, feature switches and setup help.
* Added: Choose which connected AI provider (and optionally which model) RevivePress uses, on RevivePress → AI → AI provider. "Automatic" keeps WordPress' own choice, and a provider that gets disconnected falls back to Automatic instead of breaking the AI features.
* Added: When the AI provider rejects the key, runs out of credit, hits a usage limit or is down, RevivePress asks the next connected provider instead, and RevivePress → AI shows which provider stepped in. Turn it off with "Use another provider if this one fails".
* Added: RevivePress abilities (rules, schedules, republishes, diagnostics and writing) registered with the WordPress Abilities API. Each ability describes itself and checks the user's permissions.
* Added: An MCP endpoint so AI assistants can use RevivePress, with OAuth 2.1 sign-in (PKCE and dynamic client registration) or application passwords, plus a connection self-test.
* Added: A preview of the premium Results dashboard.
* Note: The AI features need a WordPress version that includes the AI client and an AI provider configured in WordPress; without them they stay hidden.

### New in Premium

* Added: Social sharing to Bluesky, Discord, Instagram, Mastodon, Telegram and Threads, alongside Facebook, X (Twitter), LinkedIn, Pinterest and Tumblr. Each network has a step-by-step setup guide with a Copy button for the redirect URI.
* Added: AI social captions per network ("Template", "AI caption" or "AI caption + template fallback"), with tone and hashtag count. Captions fit each network's own length rules, the link is always added by RevivePress, and one caption is reused for retries.
* Added: Generated image cards (title over the featured image or a brand colour, site name and icon) for networks set to use them. Cards are cached and drawn in the background, never during a visitor's page view.
* Added: Evergreen re-share queue that shares older posts on a schedule, with networks, interval, posts per run, minimum age, no-repeat window, post types, categories, order (oldest shared, random or most viewed), active hours and WooCommerce options, plus "Run now".
* Added: Share click tracking. Shared links get `utm_source=<network>&utm_medium=social&utm_campaign=revivepress` unless the network's own URL parameters set a source (on by default; can be turned off).
* Added: WooCommerce share tags `%product_price%`, `%product_sale%`, `%product_rating%` and `%product_stock%`.
* Added: Results dashboard (RevivePress → Results) comparing views 7 or 30 days before and after each republish, split by channel (search, each social network, direct, other), with a daily chart, top posts and posts with no lift.
* Added: A privacy-friendly view counter for the Results dashboard. It stores no cookies, IP addresses or user IDs, works behind page caches, ignores bots and logged-in editors, and keeps data for a configurable number of days (400 by default).
* Added: Weekly email report with posts republished, shares sent, views and the change from the previous week, and your top posts.
* Added: Search & SEO screen with a Google Search Console connection (using your own Google Cloud OAuth client), a daily sync of clicks, impressions, CTR and position, and search columns on the Results dashboard.
* Added: Search Console targeting for rules: pick posts whose search clicks dropped by a set percentage, or posts in "striking distance" (average position 8–20 with enough impressions), with an optional fallback to the rule's normal selection.
* Added: IndexNow submissions after a republish (batched, paused automatically on local and staging sites), and `lastmod` dates in WordPress core sitemaps.
* Added: AI Content Refresh Pro. "Refresh with AI" in the editor proposes rewrites for outdated facts, fixes for broken links, a new section or FAQ, and a meta description for Yoast SEO, Rank Math, SEOPress or All in One SEO. Each change is shown as a diff to approve or reject, and applies as a normal revision.
* Added: Review mode for AI refresh in rules. The post is republished without AI edits and the proposal waits in RevivePress → AI → Review Queue. Without review mode, fact updates and meta descriptions apply automatically and can be undone.
* Added: AI refresh on republish (new title, "Updated on" note and/or excerpt), backed up before the change so it can be undone.
* Added: AI evergreen selection that scores candidate posts and skips those that are no longer relevant, with a per-rule daily limit.
* Added: AI Assistant in the dashboard that plans changes and waits for your approval before doing anything.
* Added: Assistant chat history. Your last 20 chats are kept for 30 days, visible only to you, and can be reopened and continued or deleted.
* Added: Content Calendar (RevivePress → Calendar) with month, week and list views of upcoming republishes, scheduled posts and past activity. Drag a per-post run, or one occurrence of a rule, to another day; later occurrences keep their times.
* Added: WooCommerce mode for rules: only in-stock products, skip hidden products, only products on sale, and a minimum rating. Product caches are cleared after a republish, and duplicating a variable product is skipped with a logged reason.
* Added: Internal link suggestions after a republish. Related posts that don't link to the republished post yet are listed in the editor and the calendar, and "Add link" appends a "Related:" link to them.

### Improvements

* Improved: Long setting descriptions show three lines with a "More" link, so settings screens and the rule editor are shorter and easier to scan.
* Improved: Every settings screen now saves the same way: change what you need, then use the floating "unsaved changes" bar (Save Changes, Discard, or Ctrl/Cmd + S). Leaving a screen with unsaved changes asks first. This now applies to the AI, Results and Search & SEO screens too.
* Improved: All social networks now use the WordPress HTTP API (proxies, timeouts and filters work) instead of bundled SDKs, which makes the plugin smaller and removes PHP 8.4 deprecation notices.
* Improved: Rate-limited shares retry once in the background; rejected tokens mark the account as needing reconnection; Instagram and Threads wait for media processing before publishing.
* Improved: Share log entries are stored as one "Share" event with a network column, so the Event Logs can be filtered by network.
* Improved: Every admin screen uses the same page header, cards, setting rows, notices, empty states and save messages, and labels follow one capitalisation style.
* Improved: The Event Logs screen has the same page header as the other screens, readable level badges and log events that can be filtered.
* Improved: Accessibility: labels for every form control, keyboard-reachable chips and focus rings on every disclosure.
* Improved: Screens fit narrow mobile widths without horizontal scrolling.
* Improved: Performance. On an ordinary front-end page view the plugin now runs 2 database queries instead of 27 and loads about 30% fewer files. Admin-only and REST-only parts load only where they are used, settings are read in a single query, and styles for unused libraries are no longer loaded.
* Improved: A new database index makes the Results dashboard and log counts much faster on large sites; the posts list and Rules screen load schedule data in one query instead of one per row.
* Improved: Cache purging no longer resets the server's PHP opcode cache on every republish.

### Security

* Security: MCP bearer-token sign-in is accepted only on WordPress' own REST entry point.
* Security: Error messages in dialogs are shown as plain text, and rule import no longer allows HTML injection.
* Security: Social authorization checks a one-time state on every callback, and a cancelled authorization shows a clear message.

### Fixes

* Fixed: The AI Assistant failed with OpenAI-compatible providers such as DeepSeek ("only allows a single function response"). Providers that cannot call tools, such as the OpenRouter plugin, now get a clear message instead of "No models found".
* Fixed: Build with AI, AI refresh and the other AI features now work with providers that have no JSON Schema support (DeepSeek, OpenRouter): RevivePress falls back to JSON mode or plain text.
* Fixed: "The AI reply could not be read" with models that think before they answer, such as DeepSeek V4: a reply cut off by the length limit is now retried once with more room, and replies that wrap their JSON in a sentence or a code fence are read too.
* Fixed: the free version showed "include(): Failed to open stream" warnings for a missing LogStore.php file on some sites.
* Improved: AI buttons in the post editor (Suggest titles, Suggest update note, Write captions, Refresh with AI) show a spinner while the AI is working.
* Fixed: A rule's daily limit could be exceeded because posts picked earlier the same day were not counted.
* Fixed: A rule's run time drifted by an hour after a daylight saving time change, and a rule could run outside its time window on the night the clocks go forward.
* Fixed: Two requests at the same moment could both run the engine cycle or the one-time Global Republish migration.
* Fixed: Manual runs were counted against a rule.
* Fixed: Only the first post of a batch had its cache purged.
* Fixed: Rewrite & Republish lost comment meta and comment karma, and a pending copy was not released when its original was deleted.
* Fixed: Duplicated posts triggered a second "publish" event.
* Fixed: Actions on a rule deleted in another tab did nothing or showed a wrong message, and its edit link opened an empty builder that created a new rule.
* Fixed: Toggling a rule twice by reloading the page, and the Save button staying disabled for new rules opened from a template.
* Fixed: The earliest date allowed in the schedule date pickers used UTC instead of site time, and saved dates in the past became invalid.
* Fixed: Hard exclusions were not applied to force-included posts, and WooCommerce "on sale" and Search Console targeting ignored excluded posts.
* Fixed: Saving settings removed `%XX` sequences from share templates and URL parameters (for example `%cf_FIELD%` and `%20`).
* Fixed: `%post_content_N%` could make a share longer than the network allows, and Threads and Telegram texts were not trimmed to their limits.
* Fixed: Facebook temporary errors were treated as expired tokens.
* Fixed: LinkedIn and UTM link parameters were not URL-encoded correctly.
* Fixed: Delayed Instagram and Threads publishes now re-check the account and the post before publishing.
* Fixed: Drafts could be shared, and unsupported post statuses gave no clear reason.
* Fixed: Shares and notification emails could contain encoded apostrophes, and emails with no valid recipient were attempted.
* Fixed: Alternate titles lost backslashes, blank titles could be used, and the banner prefix lost its trailing space.
* Fixed: The re-share queue never ran when its scheduled time fell outside the active hours.
* Fixed: AI selection used up its daily limit when the AI budget was exhausted, and undoing a basic AI refresh overwrote the author's later edits.
* Fixed: Double-submitting "Build with AI" could create two rules, and an approval could run twice.
* Fixed: Gemini rejected structured AI replies with a 400 error.
* Fixed: Logging could not be turned off, bulk log deletion from the bottom selector did nothing, and migrating old logs could delete rows that failed to copy.
* Fixed: Multisite network deactivation and uninstall now run on every site.
* Fixed: "Republish translated posts" was turned off when saving settings without WPML or Polylang.
* Fixed: The rating notice and dashboard widget were shown to users who could not act on them.
* Fixed: Settings links with an unexpected `#hash` are ignored instead of being used as a page selector.
* Fixed: The weekly report time moved by an hour after a daylight saving time change.
* Fixed: A URL queued for IndexNow while a submission was running waited until the next republish.
* Fixed: Notification e-mails, the date banner prefix and social share templates use their defaults before Settings is first saved. Before, e-mails were not sent and shares had empty text until then.
* Fixed: "Reset All Plugin Settings" keeps connected social accounts and the Search Console connection. It now only resets settings.
* Fixed: "Ends" (after N runs, or on a date) now also applies to Custom dates schedules.
* Fixed: The rule builder no longer shows "When finished", which had no effect on rules. The post metabox keeps it.
* Fixed: Imported and AI-drafted rules are limited to 50 posts per run, like the rule builder.
* Improved: Write with AI and Refresh with AI now share one "RevivePress AI" box in the classic editor, with a tab for each, instead of two separate boxes. The box remembers the last tab you used. The block editor keeps both in its sidebar.
* Improved: RevivePress → AI → In the Editor: choose the post types (default Posts and Pages) and the user roles that see the AI tools, in both editors. If you used them on other post types, add those types here.
* Improved: RevivePress → AI: "AI requests per hour" moved to the AI Provider section (new "Usage limit" card), since it covers the Assistant too. The "AI refresh in republish rules" list is easier to scan.
* Improved: Settings → Social Sharing: the first card is now "Shared links", with "Shared link format" at the top. Per-network field names are in sentence case (for example "Facebook campaign parameters").
* Improved: Results: view counting and the weekly email report have their own cards; "Send to" and "Send on" show only while the report is on.
* Improved: Role pickers (Allowed user roles, Who can use it) say what an empty list means.
* Improved: Settings screen: a divider now separates each setting from the next and runs to the card's edges, as on the other screens.
* Improved: Settings → Social Sharing → Image cards: the colour pickers show the chosen colour across the whole control.
* Improved: RevivePress → AI → AI Apps (MCP): Connection health opens with a plain summary instead of a status code such as "warn".
* Improved: Write with AI and Refresh with AI in the classic editor now use the RevivePress cards, option tiles, fields and buttons. Refresh with AI on a never-saved post says to save first instead of hiding.
* Fixed: The "Standard UTM Preset" uses `utm_source=%provider%`, so clicks are still counted per network.
* Fixed: Event log: rule picks are labeled "Queued by Rule" (was "Global Scheduled Queue").
* Fixed: The quick action "Clone to Draft" is renamed "Duplicate (Instant)", because it publishes the copy.
* Fixed: Connect dialogs show the network name correctly ("X (Twitter)", "LinkedIn").
* Fixed: The Claude setup step on the AI Apps screen names the "Also allow changes" checkbox as it appears.
* Fixed: Readme: the date format filter is `revivepress/published_date_format`; removed the Rank Math Indexing API claim, which was not supported.

### Developer notes

* New filters: `revivepress/rule_templates`, `revivepress/insights/post_views`, `revivepress/insights/search_metrics`, `revivepress/social/share_image`, `revivepress/social/click_tracking`, `revivepress/social/queue_posts`, `revivepress/linkboost/stopwords` and more.
* New database tables: `{prefix}rvp_stats` (view counts) and `{prefix}rvp_search` (Search Console data). The `{prefix}rvp_logs` table gains an `(event, created_at)` index on upgrade.
* Removed the bundled Graph SDK and the Strauss-prefixed packages from `vendor/`.

## 2.0.1
Release Date: 3rd October, 2026

* Improved: Connected accounts on the Settings screen now list one per row, with the account name and status on the left and the Board/Section controls and actions on the right.
* Fixed: The plugin's rules and schedules database tables are now created on updates that never run the activation hook (automatic updates, WP-CLI and FTP updates), so rules save correctly and the migrated Global Republish rule is seeded on upgrade to 2.0.
* Fixed: A direct update from 1.x to 2.0 could be misread as a fresh install and skip the engine migration, leaving existing republish rules and per-post schedules behind. Upgrades now always run the migration and carry the legacy data over.
* Fixed: A fatal "Undefined constant WP_FS__API_TIMEOUT" that could appear once during a plugin update, when the Freemius SDK's API client was loaded from the newly-installed files while the previous SDK config was still in memory. The constant is now defined defensively in the SDK's WordPress API client.
* Fixed: Republish rules could stop running after their first execution. Re-arming a rule (or a recurring single-post schedule) from inside its own Action Scheduler callback was rejected by Action Scheduler as a duplicate while that action was still running, leaving the schedule with no next action. The re-arm now schedules the next occurrence.
* Fixed: The recurring engine tick (the reconciler that restores any lost schedule) was gated on the legacy `wpar_enable_plugin` option, which has no field on the Settings screen — so on fresh installs, or after a deactivation that removed the tick, it was never recreated. The dead gate has been removed; the tick is always scheduled.
* Fixed: Removed leftover writes of the `_wpar_last_pub_date`, `wpar_republish_meta_query` and `_wpar_repost_done` post metas, which were never read back.
* Fixed: The plugin no longer grants capabilities for the `republish_rule` and `republish_log` post types removed in 2.0, and now strips those stale capabilities from existing roles on activation, deactivation and upgrade — and during uninstall.
* Fixed: "Reset to Factory Defaults" no longer wipes the engine's internal state, which re-ran the 2.0 migration and re-created a deleted Global Republish rule (enabled) and previously deleted legacy rules.
* Fixed: Attachment pages returned a 404 when the permalink structure used the `%rvp_*%` date tags.
* Fixed: Site cache was never purged after a republish on the premium build with an expired licence.
* Fixed: The "Media" post type showed up in post type selectors on non-English sites.
* Fixed: Closing a confirmation dialog with its X left the Tools button disabled.

## 2.0.0
Release Date: 1st October, 2026

RevivePress 2.0 is a major release. The scheduling core has been rewritten as a rule-based engine, the admin interface has been rebuilt on a modern component system, and social sharing has been reworked. Connected social accounts can now be monitored before they break, and X (Twitter) posting has been updated for the current API.

* Added: New V2 republishing engine with a rule-based scheduler and a rebuilt Republish Rules screen to create, edit, duplicate, enable/disable and delete rules.
* Added: Event log with a dedicated Logs screen that records every republish run.
* Added: Rule import and export.
* Added: Per-rule social sharing — choose which connected accounts each rule shares to, with optional per-post overrides and a "Share on All" action.
* Added: Custom dates schedule type (your own ordered list of republish dates).
* Added: Recurring schedule constraints — a weekday allow-list and a daily time window.
* Added: "Create Duplicate" republish action that publishes a fresh copy and leaves the original untouched.
* Added: Alternate titles and per-post display/email overrides in the post metabox.
* Added: Separate "Disable" (single post off, rules stay active) and "Off" (post excluded entirely) modes.
* Added: "Off" option in the post metabox social panel, which excludes that post from sharing regardless of what the Rules select.
* Added: Daily connection health check for social accounts that renews short-lived tokens automatically and warns you while a connection still works, instead of only reporting it once a share has already failed.
* Added: "Expires soon" state on connected accounts, shown in Settings → Social and carried in the accounts REST response.
* Added: Dismissible admin notice listing the accounts that need reconnecting.
* Added: "Shared Link Format" setting to choose between the full permalink and the WordPress shortlink for the %post_url% tag.
* Added: Minimum PHP version 7.4.
* Improved: Full redesign of Settings, the Rule editor and the post metabox on a new Tailwind-based design system, replacing the legacy admin CSS.
* Improved: Settings reorganised into category tabs with hash routing; Social network settings moved from accordions to tabs.
* Improved: Post metabox schedule builder with mode cards, progressive disclosure and a live schedule preview.
* Improved: Schedule fields use native date and time pickers, block new dates in the past and treat recurrence end dates as end-of-day.
* Improved: Candidate titles are now an easy-to-manage tag field, and the schedule and behaviour rows are more compact and consistent.
* Improved: The same social brand icons are used in Settings, the Rule editor and the metabox, and the locked Premium preview is clearer.
* Improved: The metabox renders consistently in the classic and block editors; the unused Gutenberg sidebar was removed.
* Improved: Frontend query settings and the legacy FetchPosts class were removed in favour of per-rule configuration.
* Improved: Logging consolidated into a single logger; legacy jQuery UI assets removed.
* Improved: X (Twitter) media uploads use the current v2 media endpoint with a 5 MB size check, replacing the legacy v1.1 upload path.
* Improved: X (Twitter) now identifies the connected account through the v2 users/me endpoint, with a fallback to the legacy v1.1 endpoint for apps that still have access to it.
* Improved: Facebook account import uses a bounded Page query, skips Pages without an ID or token, and reports a clear message when no manageable Page is returned.
* Improved: Tumblr account import skips malformed blogs and reports a clear message when no blog is returned.
* Improved: LinkedIn commentary keeps URLs intact so links stay clickable; the reserved-character escape is applied to the surrounding text only.
* Improved: Pinterest account names prefer the human-readable business name, and board import no longer fails when a board has no sections.
* Improved: Pinterest pin titles are trimmed to Pinterest's own display limit.
* Improved: The post metabox social panel now reflects the saved "Off" state when it reopens.
* Improved: Template tags in the account template editor insert at the cursor instead of doing nothing.
* Fixed: PHP 8 type errors on malformed input.
* Fixed: Recurring schedule calculations, including nth-weekday handling and recurrence loops.
* Fixed: Post type validation and timestamp handling in global republish.
* Fixed: Post meta cleanup after republishing.
* Fixed: Tailwind's position utility no longer overrides WordPress' own ".fixed" class and breaks list tables.
* Fixed: Fatal error when starting the OAuth flow for any provider.
* Fixed: Social account credentials stored by an earlier build could not be read back, which made every provider fail with "application credentials are missing".
* Fixed: Facebook Page access tokens are now refreshed from the long-lived token when they expire; the recovery path was previously unreachable.
* Fixed: A missing or offloaded featured image no longer aborts an X (Twitter) post; the tweet is published without the image instead of not at all.
* Fixed: Repeated %post_content_LENGTH% tags in a single template are all substituted, and a bare %post_content_% is no longer silently blanked.
* Fixed: Shares that fail with an engine error are logged instead of escaping the share routine.
* Fixed: Account activation state and the Active/Inactive badge stayed out of sync after toggling.
* Fixed: Uninstall left the hidden `_rvp_` post metas, per-user state and several OAuth transients behind.
* Updated: Freemius SDK, Action Scheduler and Composer dependencies; package prefixing switched from Mozart to Strauss.
* Updated: Tumblr temporary-token transient renamed with the plugin prefix (the old name is still cleared on uninstall).

## 1.5.8
Release Date: 27th December, 2024

* Added: Better handling of post IDs storage and retrieval.
* Improved: Post scheduling logic and performance.
* Improved: Daily post limit tracking mechanism.
* Fixed: Issue with post type validation in global republish.
* Fixed: Incorrect timestamp handling in some cases.
* Fixed: Post meta cleanup after republishing.
* Updated: PHP Composer Libraries.
* Code Optimization & Performance Improvements.
* Security & Bug Fixes.

## 1.5.7
Release Date: 21st March, 2024

* Improved: WP Option Autoloading Performance.
* Updated: Action Schedular Library to v3.7.3.
* Security & Bug Fixes.
* Compatibility with WordPress v6.5.

## 1.5.6
Release Date: 14th January, 2024

* Updated: PHP Composer Libraries.
* Updated: Freemius SDK to v2.6.2.
* Updated: Action Schedular Library to v3.7.1.

## 1.5.5
Release Date: 10th November, 2023

* Updated: PHP Composer Libraries.
* Updated: Freemius SDK to v2.6.0.
* Updated: Action Schedular Library to v3.6.4.
* Compatibility with WordPress v6.4.

## 1.5.4
Release Date: 10th September, 2023

### Premium Version
* Fixed: Twitter social share issues.
* Fixed: Pinterest social share issues.
* Fixed: Linkedin social share issues.
* And all Free Version Improvements and Fixes.

### Free Version
* Updated: PHP Composer Libraries.
* Updated: Freemius SDK to v2.5.12.
* Updated: Action Schedular Library to v3.6.2.

## 1.5.3
Release Date: 16th July, 2023

* Fixed: Memory exhausted issue on post saving.

## 1.5.2
Release Date: 7th July, 2023

* Fixed: Global Republish was stopped on some cases.

## 1.5.1
Release Date: 5th July, 2023

### Premium Version
* Improved: URL support for Twitter OAuth.
* Improved: Applied RevivePress namespace to composer packages to avoid potential conflicts.
* Fixed: Twitter API v2 Issues.
* And all Free Version Improvements and Fixes.

### Free Version
* Updated: PHP Composer Libraries.
* Updated: Freemius SDK to v2.5.10.
* Updated: Action Schedular Library to v3.6.1.
* Improved: Added high priority to execute action events properly along with other plugins.
* Improved: Auto Regenerate republish events on deletion of the action scheduler events.
* Tweak: Reduced republish batch interval to 10 seconds from 15 seconds.
* Fixed: Action Schedular menu item link.
* Fixed: Some non-translated strings.
* Compatibility with WordPress v6.3.

## 1.5.0
Release Date: 20th April, 2023

### Premium Version
* Fixed: Various conditional logics.
* Fixed: `wp_transition_post_status` nor working on same cases.
* Fixed: Republish schedule can't be started from the current date.
* And all Free Version Improvements and Fixes.

### Free Version
* Added: Tab Based Categorization.
* Added: Option to set date time format of frontend info.
* Added: Code Optimizations.
* Updated: Freemius Library to v2.5.6.
* Fixed: Wrong textdomains.
* Fixed: PHP Fatal error on Activation.
* Compatibility with WordPress v6.2.

## 1.4.9.1
Release Date: 3rd March, 2023

* Added: `Exclude Posts Published Before` option for Republish Rules.
* Fixed: Post republish date include/exclude logic.
* Fixed: Pressing space seperatings Post Titles as individual titles.

## 1.4.9
Release Date: 9th February, 2023

= Premium Version =
* Added: `Republish Tags` Taxonomy to filter post republish conditions based on these tags.
* Tweak: Log History option is now the part of `Misc.` Section.
* And all Free Version Improvements and Fixes.

= Free Version =
* Improved: Conditional logic Optimizations.
* Fixed: Multiple Taxonomies were displaying in dropdown if a taxonomy is attached to more than one post type.

## 1.4.8
Release Date: 22nd January, 2023

= Premium Version =
* Added: Option to select post statuses which can be republished.
* Added: Taxonomies and Author filters to Custom Republish Rules.
* Added: Option to set Post Status after individual post republish.
* Tweak: Only published posts are eligible for Social Share and OneSignal Notification.
* Fixed: Republish on Queue is showing even after successful single republish.
* Fixed: Auto Log History removal not working properly.
* Fixed: Account Name was not showing on Pinterest Edit Template Popup.
* And all Free Version Improvements and Fixes.

= Free Version =
* Updated: Action Schedular Library to v3.5.4.
* Improved: Code Optimizations.
* Fixed: Dashboard CSS issue.
* Fixed: Typos.

## 1.4.7.1
Release Date: 17th January, 2023

* Fixed: Permission issue after deactivation.

## 1.4.7
Release Date: 10th January, 2023

* Fixed: Dashboard CSS styling.
* Fixed: Localizations.
* Tweak: Added check for minimum PHP and WordPress versions.
* Minimum required PHP Version is 7.3.

## 1.4.6
Release Date: 25th December, 2022

### Premium Version
* Added: Pinterest Sharing.
* Added: Link Shortner services.
* Added: Option under Tools to Re-generate missed schedules.
* Fixed: Shareing URL Parameters were not working.
* Improved: Social Account adding mechanism.
* Improved: Updated Facebook SDK.
* Improved: Updated Twitter SDK.
* Minimum required PHP Version is 7.4.
* And all Free Version Improvements and Fixes.

### Free Version
* Tweak: Remove all plugins data if the settings is on.
* Improved: Tools task handling.

## 1.4.5
Release Date: 19th December, 2022

### Premium Version
* Fixed: WPML Activation detection on latest version.
* And all Free Version Improvements and Fixes.

### Free Version
* Fixed: URLs can't be accessed which are not republished.

## 1.4.4
Release Date: 15th December, 2022

### Premium Version
* Added: Option to remove log history automatically.
* Fixed: Custom Post Types Permission issue.
* Fixed: Repost Method settings was not working.
* Tweak: Save republish rule data in post meta instead of database.
* Tweak: Instant social share will be now using Action Schedular.
* And all Free Version Improvements and Fixes.

### Free Version
* Fixed: URLs can be accessed from any permalinks.
* Updated: Freemius Library.

## 1.4.3
Release Date: 19th November, 2022

### Premium Version
* Added: Polylang Support.
* Added: Indexing API Plugin Support.
* Added: Support for Auto Republish Translated posts by WPML and Polylang.
* Added: Option to remove log history automatically.
* Fixed: Custom Post Types Permission issue.

### Free Version
* Minor bug fixes.

## 1.4.2
Release Date: 14th November, 2022

### Premium Version
* Added: Auto GUID Re-generation, can be disabled from settings.

### Free Version
* Tweak: Disabled caching of WP_Query.
* Updated: Action Schedular Library.
* Updated: Freemius Library.
* Compatibility with WordPress v6.1.

## 1.4.1
Release Date: 16th September, 2022

* Tweak: User List Fetching logic.
* Updated: Action Schedular Library.

## 1.4.0
Release Date: 2nd August, 2022

### Premium Version
* Added: Tumblr Share.
* Added: Option to sort posts by actual post published date on frontend.
* Added: Option to share on individual social providers.
* Fixed: Custom User Capabilities.

### Free Version
* Tweak: Load Post Taxonomies and Authors only on Search in Settings to avoid high memory usage.
* Updated: Freemius Library.

## 1.3.9
Release Date: 8th July, 2022

### Premium Version
* Fixed: PHP Fatal Errors in v7.2.
* Fixed: Cache was not clearing automatically.

### Free Version
* Updated: Action Scheduler Library.
* Tweak: Using `date()` instead of `gmdate()` in some places.
* Fixed: Typos.

## 1.3.8
Release Date: 10th June, 2022

### Premium Version
* Fixed: Dashboard Widget rendring issue.
* Fixed: Post Metabox conditional logic.
* Updated: Composer packages.

### Free Version
* Improved: Plugin will now auto-forward to the next available weekday if all weekdays are not selected. It can be disabled by using the filter: `wpar/enable_auto_forward`.
* Fixed: Admin Menu Logo Rendering.

## 1.3.7
Release Date: 9th June, 2022

* Fixed: Republish was not working in some cases.

## 1.3.6
Release Date: 31st May, 2022

* Updated: Action Schedular Library.

## 1.3.5
Release Date: 26th May, 2022

* Fixed: PHP Error if there is any old version of Extended Library is present.
* Fixed: Schedule Generation process.
* Fixed: PHP Error on Some installations.
* Added: Recommended PHP directive values under Tools Tab.

## 1.3.4
Release Date: 16th May, 2022

### Premium Version
* Added: New Logging System.
* Fixed: Action Schedular Error if WPML is active.
* Removed: Rules and Logs Toogle Options from Settings.
* And all Free Version Improvements and Fixes.

### Free Version
* Added: Option Under RevivePress > Dashboard > Misc to regenerate Action Schedular Tables if missing.
* Added: CSS Improvements.
* Improved: Conditional Logic.
* Improved: Republish Interval per Day is now seperated and can be customized.
* Fixed: Incrasing Gap between Two Scheduled Posts.
* Removed: jQuery Cookie Library.
* Compatibility with WordPress v6.0.

## 1.3.3
Release Date: 19th April, 2022

### Premium Version
* Added: RevivePress tags in Permalinks Tags List under Settings > Permalinks.
* Fixed: Action Schedular Error if WPML is active.
* And all Free Version Improvements and Fixes.

### Free Version
* Added: Option Under RevivePress > Dashboard > Misc to regenerate Action Schedular Tables if missing.
* Added: CSS Tweaks.
* Fixed: Conditional logic.
* Minimum Required PHP version is now v7.2

## 1.3.2
Release Date: 10th April, 2022

### Premium Version
* Added: WPML Compatibility.
* Added: Option to add Custom Republish Date & Time on post edit screen and Republush Rules.
* Added: Option to add UTM Parameters in Social Media Share.
* Added: Internal Capabilities to hide Republish Rules from non-admin users.
* Fixed: PHP Error on some installations.
* And all Free Version Improvements and Fixes.

### Free Version
* Added: A function to call the functions externally. See functions.php file for details.
* Added: Admin notice using WP Pointer.
* Added: Auto Fix Permalink mechanism to support the dates, months, years is permalink structure.
* Improvement: Optimized Post Query Memory usage.
* Improvement: Added new Logo.
* Fixed: PHP errors.
* Other various Improvements and fixes.

## 1.3.1
Release Date: 25th February, 2022

### Premium Version
* Added: Ability exclude Sticky Posts.
* Added: OneSignal Support.
* Added: Batch Processing for Social Media share and Notification.
* And all Free Version Improvements and Fixes.

### Free Version
* Improvement: Optimized Post Query Memory usage.
* Improvement: Ability to force include or exclude post ids at same time.
* Other Improvements and fixes.

## 1.3.0
Release Date: 22th March, 2022

#### Rebranded to RevivePress

### Premium Version
* Added: Ability to republish posts basted on Thumbnail.
* Added: Ability to republish posts basted on Authors.
* Added: Option to restrict the number of posts allowed to republish within a day.
* Improvement: Added String base interval support. It means you can use postfixes of Year, Month, Week, Day, Hour, Minutes like 1y, 2m, 3w, 4d, 5h, 6i respectively. 
* Improvemnet: Added a swtich under Misc. Options to enable/disable Republish Rules module.
* Improvement: We have added tab based navigation in per post metabox.
* Improvement: Instant Republish settings is not seperated from single republish settings. It has its own control settings.
* Improvement: Social Accounts credentials will be stored on your website so that you don't need to add that evertime when you authorizes your social accounts.
* Improvement: Social Accounts verification system.
* Improvement: Added an option to include the start date in post republish metabox if starts date is greater than today.
* Improvement: Added Order by name in post query setion.
* Removed: Month Specific republish due to some issues. Will be added in the future versions.
* Fixed: A bug where checkboxes in post metabox can't be saved.
* And all Free Version Improvements and Fixes.

### Free Version
* NEW: Redesigned UI.
* Improvement: Optimized republish process to handle Memory limit.
* Improvement: Added proper guide in every settings.
* Improvement: Modular Settings to handle code in efficient way.
* Improvement: Optimize Post Republish process by doing event segmentation.
* Improvement: Introduces an Updater class to handle upgradation more efficiently.
* Improvement: Added Public Roadmap link in menu item.
* Improvement: Changed default runner interval to 3 minutes from 1 minutes thought it can be modified by filter. We don't recommend to do so.
* Improvement: Optimize plugin to handle large scale republish events.
* Improvement: Added Escaping and WPCS checks.
* Updated: jQuery UI CSS Library annd Timepicker Library.
* Removed: Health Check system which sometimes causes overload.
* Removed: Unused Migration scripts.
* Fixed: Fix for Database Table will run if WooCommerce not active.
* Fixed: Fatal error caused by Action Schedular.
* Fixed: Several typos.
* Tested with WordPress 5.9 and minumum required WordPress version is 5.2.
* PHP 8.0 Compatibility.

## 1.2.6.1
Release Date: 25th December, 2021

* Fixed: Republish not working after last update.

## 1.2.6
Release Date: 23rd December, 2021

* Fixed: Activation issue.
* Updated Libraries.
* Bug Fixes.

## 1.2.5.1
Release Date: 24th March, 2021

### Premium Version =
* Fixed: Twitter invalid image path issue.
* Fixed: PHP Fatal error on some installations.

## 1.2.5
Release Date: 18th March, 2021

### Premium Version
* Added: Option to use Republish Rules.
* Added: Option to set per social account sharing template.
* Fixed: A bug where sometimes required post metas got deleted upon post save.

### Free Version
* Other improvements and fixes.

## 1.2.4
Release Date: 6th March, 2021

* Added: Improvements and fixes.

## 1.2.3
Release Date: 28th February, 2021

* Fixed: Database Table not found error.

## 1.2.2
Release Date: 23rd February, 2021

### Premium Version
* Added: Social Media Share Feature is added.
* Added: Compatibility with Jetpack auto social share.
* Fixed: PHP error in Dashboard Widget if this plugin is installed on Wordpress version < 5.3.0.
* Fixed: Wrong date showing if Weekly republish is set on post edit screen.
* Tweak: Added some CSS imporvements.
* Tweak: Moved Single Republish Settings to a new seperate tab.
* Other Free version & Misc improvements and fixes.

### Free Version
* Added: Action Schedular to Handle Post republishing more efficiently.
* Added: A Health Check mechanism to properly handle the missed schedule issue.
* Added: A Documentation and Faqs link as Plugin Tab.
* Properly handled the plugin uninstall actions to reduce the server load.
* Remove filter for 5 star rating from review link.
* Other improvements and fixes.
* Tested with WordPress v5.7.
* Freemius SDK update.

## 1.2.1
Release Date: 11th Novemober, 2020

* Fixed: Mising variable bug and date calculation.
* Freemius SDK update.

## 1.2.0 / 1.2.0.1
Release Date: 9th October, 2020

### Premium Version
* Added: Option to set custom republish interval.
* Added: Option to disable republish randomness interval.
* Added: Option to remove post age and to set custom post age.
* Fixed: Orderby query is not working if Random Selection was selected.
* Added: Ability to last hours to get most recent published posts.
* Fixed: Taxonomies were showing wrong in plugin dropdown settings.
* Added: Option to enable/disable post row action republish links.
* Added: Scheduled republishing feature. Please check tahp tab for more details.
* Added: Advanced republish log feature to track every event more efficiently.
* Added: An option to view pending republish posts from All Posts page.
* Fixed: Admin column was not showing proper republish infomation.
* Fixed: High memory usage and freeze issue if republish start date is very far than current date.
* Tweak: Single republishing with 1 to 4 minutes interval is removed by default. But it can be enabled by filter.
* Added: Option to clear post metas for debug purposes and to copy/paste plugin settings.
* Preparing for upcoming Features to handle Post Republish more efficiently. And Social Share is coming soon in the Premium Version :)

### Free Version
* Added: A guide to help users to configure the plugin easily.
* Tweak: It is now designed in a way to easily work with any server enviroment.
* Optimized codes to handle republish process more efficiently to avoid event missing issue.
* Remove filter for 5 star rating from review link.
* Other improvements and fixes.

## 1.1.10
Release Date: 6th August, 2020

* Fixed: Multiple Republish issues.

## 1.1.9
Release Date: 3rd August, 2020

* Fixed: An undefined variable error.
* Fixed: Minor JS issues.
* Tested with WordPress v5.5.

## 1.1.8
Release Date: 23rd July, 2020

### Premium Version
* Added: It is now possible to republish posts with a custom ordering plugin.
* Fixed: Custom Taxonimies attached to WP Core Post Types is not republishing. Please select taxonomies from plugin settings again. Otherwise plugin may not respect taxonomies.
* Preparing for upcoming Features to handle Post Republish more efficiently. And also something new is coming in Premium Version :)

### Free Version
* Tweak: Post republish will be forwarded to the next available dates (at random time) if there are not slots available on current day.
* Fixed: A bug some HTML Tags are removed automatically after republish from post content on some cases.
* Fixed: Unclosed HTML Tag issues.

## 1.1.7
Release Date: 30th June, 2020

### Premium Version
* Added: Option to Set Post Republish Action. It is now possible to clone old posts automatically.
* Added: Option to Set Post types on which you want to display origianl publication date.
* Added: Some checks to handle time restriction properly.
* Added: It is now possible to restrict users from accessing Single Republish Settings via plugin settings.
* Added: It is now possible to show single metabox on particular post types via plugin settings.
* Added: You can get Email Notification after republication is done.
* Added: Post Republication Logs in plugin settings.
* Added: Automatic Single Post Cache clear if Republish Trigger is disabled.
* Added: Hourly and Minutes option to Single Repeat Republishing option. By default, Minutes is disabled, but it can be enabled via filter.
* Added: Time Restriction from Single Republishing for Hourly and Minutes Interval on Post Meta Box also.
* Added: Global Republishing Scheduled will show on admin colums.
* Improved: Added some checks to fix the over memory usage issues.
* And all free versions features & Other many fixes and improvemnts.

### Free Version
* Added: Modular UI to enhance User Experience.
* Improved: Background Process Mechanism (currently using cron) to ensure that Post Republish Process runs without any multiple republication issues.
* Optmized: Some unused & duplicates codes.
* Tweak: Cron Schedules is displayed on plugin settings page.

## 1.1.6
Release Date: 24th May, 2020

= All Versions =
* Fixed: A bug where plugin causes multiple republish at a same time.
* Fixed: Plugin data can'tbe removed at the time of uninstallation.

## 1.1.5
Release Date: 8th May, 2020

= All Versions =
* Added: Republish event time in plugin settings page.
* Fixed: Fatal errors in less than PHP version 7.0.0. Please update your website's PHP version to 7.0.0 or higher. Support for less than PHP v7.0 will be removed in the upcoming versions.
* Fixed: A bug where global republishing is not working.

## 1.1.4
Release Date: 1st May, 2020

### Premium Version
* Improved: Next republish status will be hidden from columns if single republishing is disabled in plugin settings.
* All free versions fixes and improvemnts.

### Free Version
* Fixed: Wrong date in RSS feeds.
* Fixed: Republishing is not working if both Category and tags are selected.

## 1.1.3
Release Date: 26th April, 2020

### Premium Version
* Added: Option to disable publish event triggering.
* Tweak: Plugin will show notices on block editor if post type is Post.
* Fixed: Global republishing not working when Single republishing with taxonomies is enabled.
* Added: Order by fields to sort posts.
* And all free versions fixes and improvemnts.

## Free Version
* Other minor improvemnts.

## 1.1.2
Release Date: 20th April, 2020

### Premium Version

* Tweak: Plugin will show notices on block editor as well.
* Tweak: All metadatas related to Single Republishing can be removed from plugin settings directly.
* Tweak: This plugin will republish single posts at a time with a random interval for SEO purposes. By default it is 5 minutes. I can be changed via filter.
* Tweak: Meta boxes will be displayed if a post is actually published.
* Tweak: One click Republish will work as expected except auto-draft post status.
* Fixed: An issue with repeated single republishing.
* Tweak: Plugin will regerate post permalinks at the time of activation and deactivation.
* Fixed: A wrong argument input which causes unexpected issues in single republishing.
* Fixed: An error in nonce check in One Click Republish from post meta box.
* Fixed: Some untranslated strings.
* Removed: `wp_publish_post()` is replaced with custom function.
* Removed: Cache option from plugin settings as this plugin will triggers publish events automatically. So, all cache plugins will work as expected.
* WPML Compatibility.
* And all free versions fixes and improvemnts.

### Free Version

* Added: Second for time fields.
* Improved: Plugin settings saving process.
* Fixed: Duplicate query output.
* Fixed: Background process running mechanism.

## 1.1.1
Release Date: 18th April, 2020

### Premium Version

* NEW: Triggers `wp_publish_post()` at the time of republish.
* Fixed: Post Meta generation issue.
* Fixed: One Click Republish is not working right after post status is changed to publish from quick links.
* Fixed: Some untranslated strings.
* And all free versions fixes and improvemnts.

### Free Version

* Code Cleanup.

## 1.1.0
Release Date: 16th April, 2020

### Premium Version

* NEW: Unlimited Custom post types support.
* NEW: Custom taxonomies support.
* NEW: Individual post republishing. That means it is possible to republish any post/page/custom post on a repeated basis (can be daily, weekly, monthly and yearly) or on a particular date.
* NEW: Now it is possible to republish posts in a particular date range (post age between 10 years to 3 years etc.).
* NEW: This plugin will change the title of post at the time of republish automatically if specified. It will help some SEO aspects. Also post permalinks can be changed.
* NEW: Automatically fires the publish events at the time of each republish.
* NEW: It is now possible to clear all the caches of total site or only for a post at the time of republish of that post. No it supports most of the cache plugins and hosting platforms.
* NEW: Previously if you have date/month/year in post permalinks, then can you still use the original info in post permalinks.
* NEW: It is posssible to set any status for posts after repeated republishing.
* NEW: One click instant republish from quick links and from post edit page.
* NEW: Show all republished history in logs in post edit screen.
* NEW: Shows all single upcoming republication in a dashboard widget.
* NEW: Shows single republication info in a admin column.
* NEW: Can hide last original published info from frontend.
* NEW: Added more republish ages and republish intervals.
* And all free versions fixes and improvemnts.

### Free Version

* Tweak: Merged post category and post tag selection button into one in plugin settings.
* Tweak: Start time and End Time will be in seperate row from now.
* Fixed: Property of non-object PHP error.
* Fixed: A bug where sometimes plugin will republish two posts at a time.
* Removed: Random Selection of posts from this plugin.
* Minimum required WordPress version is 4.7 from now.

## 1.0.8
Release Date: 24th March, 2020

* Fixed: A serious bug where a missing syntax causes unexpected behaviour at the time of auto republish.
* Deprecation: `wpar_supported_post_types` filter will be deprecated in the upcoming version as this plugin now supports all custom post types.

## 1.0.7
Release Date: 20th March, 2020

* Added: Ability to select custom post types from plugin settings.
* Added: Ability to select/get posts by decending order.
* Added: Support for Swift Performance Lite Cache Purge.
* Fixed: Some broken links.
* Preparing this plugin for some upcoming major changes.
* Tested with WordPress v5.4.

## 1.0.6
Release Date: 14th January, 2019

* Added: Support for Breeze (Cloudways) Cache Purge.
* Fixed: A bug with godaddy cache purge.

## 1.0.5
Release Date: 5th January, 2019

* Updated: Chinese Translations.
* Fixed: Incorrectly translated strings.

## 1.0.4
Release Date: 3rd January, 2019

* Fixed: A bug where "Save Settings" button is not working if at least one categories and tag is not selected.
* Improved: Adapted ajax mechanism to save plugin settings
* Improved: Input Validation in plugin settings.
* Fixed: Incorrectly translated strings.

## 1.0.3
Release Date: 2nd January, 2019

* Added: Option to set date and time for republishing.
* Added: Chinese translation. Thanks to [@cmhello](https://profiles.wordpress.org/cmhello)
* Tweak: This plugin does not republish you old content if you have already scheduled a post within 1 hour. This interval can be modified by `wpar_scheduled_post_interval` filter.
* Fixed: Incorrectly translated strings.

## 1.0.2
Release Date: 24th December, 2018

* Added: A check to show a notice if permalinks structure contains date.
* Improved: Custom Post Types Support.
* Fixed: An plugin activation error notice.

## 1.0.1
Release Date: 24th December, 2018

* Added: Option to force include/exclude posts by their ID.
* Added: Option to select old post retrive method from database.

## 1.0.0
Release Date: 23rd December, 2018

* Initial release.