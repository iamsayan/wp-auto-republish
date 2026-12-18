<p align="center">
  <img src=".github/banner.png" alt="RevivePress: keep your old content evergreen" />
</p>

<h1 align="center">RevivePress</h1>

<p align="center">
  Republish old WordPress posts on a schedule, so your best content reaches the front page, archives and RSS feeds again.
</p>

<p align="center">
  <a href="https://wordpress.org/plugins/wp-auto-republish/"><img src="https://img.shields.io/wordpress/plugin/v/wp-auto-republish?label=WordPress.org&logo=wordpress" alt="Version on WordPress.org" /></a>
  <a href="https://wordpress.org/plugins/wp-auto-republish/"><img src="https://img.shields.io/wordpress/plugin/installs/wp-auto-republish?logo=wordpress" alt="Active installs" /></a>
  <a href="https://wordpress.org/support/plugin/wp-auto-republish/reviews/"><img src="https://img.shields.io/wordpress/plugin/stars/wp-auto-republish?logo=wordpress" alt="Rating" /></a>
  <img src="https://img.shields.io/badge/WordPress-5.3%2B-21759b?logo=wordpress" alt="Requires WordPress 5.3 or later" />
  <img src="https://img.shields.io/badge/PHP-7.4%2B-777bb4?logo=php&logoColor=white" alt="Requires PHP 7.4 or later" />
  <a href="LICENSE"><img src="https://img.shields.io/badge/license-GPL--3.0-green" alt="License: GPL-3.0" /></a>
</p>

<p align="center">
  <a href="https://wordpress.org/plugins/wp-auto-republish/">Download</a> ·
  <a href="https://wprevivepress.com/docs/?utm_source=github&utm_medium=readme">Documentation</a> ·
  <a href="https://wprevivepress.com/features/?utm_source=github&utm_medium=readme">Features</a> ·
  <a href="https://wprevivepress.com/pricing/?utm_source=github&utm_medium=readme">Premium</a>
</p>

---

Most blogs have a long tail of good posts that nobody sees any more. RevivePress picks some of them on a schedule you set and gives them today's date, which moves them back to the top of your front page, your archives and your RSS feed. The URL, the comments and the content stay as they are.

![The RevivePress rule builder: schedule, post selection and the next runs](.wordpress-org/screenshot-1.png)

## Why republish old posts?

- **New readers find old content.** People who joined last month have never seen what you wrote two years ago.
- **Fresh dates get shared.** Readers and other sites prefer to link to content that looks current.
- **Your feed and front page stay active,** even in weeks when you don't publish anything new.
- **Search engines notice updated content,** especially when you refresh it, not just re-date it.

## Features

### In the free plugin

- **Republish Rules.** One rule that picks posts and republishes them on its own schedule: every few minutes, hours, days, weeks or months, only on chosen weekdays, and only inside a daily time window.
- **Templates and Build with AI.** Start from a blank rule or a ready-made template (Daily evergreen boost, Monday throwback, Weekend revival, Popular posts), or describe the rule in plain words and let AI draft it.
- **A live rule summary.** The builder lists the upcoming runs as you edit, so you see exactly what will happen before you save.
- **Precise post selection.** Post types, categories, tags and other terms to include or exclude, pick order, post age, and posts to always include or never touch.
- **Natural timing.** Put the republished post at the top of the list or just below your newest post, with an optional random delay.
- **"Originally posted on" note.** Show readers the original date above or below the post, in the format you choose.
- **Safe dates and links.** Time zones and daylight saving time are handled for you, and permalinks that contain dates keep working.
- **Cache clearing** for common caching plugins after each republish.
- **Write with AI.** Title ideas and an "Updated on" note in the post editor, using the AI provider your site already connects. Nothing changes until you pick a suggestion.
- **Abilities and MCP.** RevivePress registers its actions with the WordPress Abilities API and offers an MCP endpoint, so AI assistants such as Claude or ChatGPT can list and explain republishes with your permission.

### In RevivePress Premium

- **Unlimited rules**, several posts per run, daily limits, one-time and custom-date schedules, and filters by author, status, featured image or sticky posts.
- **Single posts:** schedule any post from the editor, or Republish, Duplicate and Rewrite & Republish it in one click.
- **Social sharing** to 11 networks: Facebook Pages, X (Twitter), LinkedIn, Instagram, Threads, Pinterest, Tumblr, Mastodon, Bluesky, Telegram and Discord, with AI captions, image cards and an evergreen re-share queue.
- **AI refresh:** fresh titles, excerpts and meta descriptions as posts republish, AI evergreen selection, AI Content Refresh Pro with a review queue, and the AI Assistant.
- **Results:** views before and after each republish, Google Search Console data and targeting, IndexNow, and a weekly email report.
- **Tools:** Content Calendar, Event Logs, email notifications, WPML and Polylang sync, WooCommerce filters and internal link suggestions.

Compare every option on the [Free vs Premium](https://wprevivepress.com/docs/getting-started/free-vs-premium/?utm_source=github&utm_medium=readme) page, and try Premium free for 7 days on the [pricing page](https://wprevivepress.com/pricing/?utm_source=github&utm_medium=readme).

## Screenshots

| Republish Rules | Post selection |
|---|---|
| ![Republish Rules list](.wordpress-org/screenshot-2.png) | ![Post selection card](.wordpress-org/screenshot-3.png) |
| **Republish action** | **"Originally posted on" note** |
| ![Republish action card](.wordpress-org/screenshot-4.png) | ![Display settings](.wordpress-org/screenshot-5.png) |
| **Write with AI** | **AI provider** |
| ![Write with AI settings](.wordpress-org/screenshot-6.png) | ![AI provider settings](.wordpress-org/screenshot-7.png) |

## Requirements

| | Minimum |
|---|---|
| WordPress | 5.3 (tested up to 7.2) |
| PHP | 7.4 |
| AI features | A WordPress version with the AI client and a connected AI provider. Without them, the AI features stay hidden and everything else works. |

## Installation

**From WordPress (recommended)**

1. Go to **Plugins → Add New Plugin** and search for "RevivePress".
2. Click **Install Now**, then **Activate**.
3. Open **RevivePress** in the admin menu. Your first rule, **Global Republish**, is already there to review.

**From GitHub**

Download the zip from the [latest release](https://github.com/iamsayan/wp-auto-republish/releases/latest), then upload it on **Plugins → Add New Plugin → Upload Plugin**.

New to RevivePress? The [Quick start](https://wprevivepress.com/docs/getting-started/quick-start/?utm_source=github&utm_medium=readme) walks you through your first rule in a few minutes.

## Frequently asked questions

<details>
<summary><strong>Are my posts duplicated?</strong></summary>

No. RevivePress updates the date of the original post. Its URL stays the same, and its comments stay with it. (Premium can also publish a fresh copy, if you choose that action.)
</details>

<details>
<summary><strong>What about permalinks that contain the date?</strong></summary>

RevivePress keeps them working. See [Do republished posts get a new URL?](https://wprevivepress.com/docs/help/faq/#do-republished-posts-get-a-new-url) in the docs.
</details>

<details>
<summary><strong>Will it work with my theme?</strong></summary>

Yes. RevivePress works independently of your theme.
</details>

<details>
<summary><strong>Do I need an AI subscription?</strong></summary>

No. Every AI feature is optional and uses the AI provider you connect in WordPress itself. Until one is connected, the AI buttons stay hidden.
</details>

<details>
<summary><strong>How do I change the format of the original date?</strong></summary>

Use the **Banner date & time format** setting, or this filter in your theme's `functions.php`:

```php
add_filter( 'revivepress/published_date_format', function () {
	return 'F jS, Y \a\t h:i a';
} );
```
</details>

More answers are in the [FAQ](https://wprevivepress.com/docs/help/faq/?utm_source=github&utm_medium=readme) and [Troubleshooting](https://wprevivepress.com/docs/help/troubleshooting/?utm_source=github&utm_medium=readme).

## Support

- **Free plugin:** ask in the [WordPress.org support forum](https://wordpress.org/support/plugin/wp-auto-republish/).
- **Premium:** [open a support ticket](https://help.wprevivepress.com/index.php?a=add).
- **Security issues:** please don't open a public issue. See [SECURITY.md](SECURITY.md).

## Contributing

Bug reports and pull requests are welcome. Please read [CONTRIBUTING.md](CONTRIBUTING.md) first: it explains how this repository is built and how to test a change.

Translations are managed on [translate.wordpress.org](https://translate.wordpress.org/projects/wp-plugins/wp-auto-republish/). Thanks to Changmeng Hu for the Simplified Chinese translation.

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## License

RevivePress is free software, released under the [GNU General Public License v3](LICENSE).

If RevivePress helps your site, a [5-star review](https://wordpress.org/support/plugin/wp-auto-republish/reviews/#new-post) helps other people find it. Thank you!
