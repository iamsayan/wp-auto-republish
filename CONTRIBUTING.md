# Contributing to RevivePress

Thanks for taking the time to help! Bug reports, ideas and pull requests are all welcome.

## Before you start

- **Found a security problem?** Don't open an issue. Follow [SECURITY.md](SECURITY.md).
- **Need help using the plugin?** Ask in the [WordPress.org support forum](https://wordpress.org/support/plugin/wp-auto-republish/). Issues here are for bugs and improvements.
- **Check the [documentation](https://docs.wprevivepress.com/?utm_source=github&utm_medium=contributing)** and the existing issues first. Your question may already have an answer.

## How this repository works

This repository holds the **free plugin exactly as it is released on WordPress.org**. It is built from the main RevivePress code base, which also contains RevivePress Premium.

That has two effects:

- An accepted pull request is applied to the main code base by the maintainer, and reaches this repository with the next release. Your commit may therefore not be merged here directly, but you will be credited.
- The CSS and JavaScript in `assets/` are already built (`*.min.css`, `*.min.js`). This repository has no `package.json`; fix the readable source file next to the minified one and mention it in your pull request.

## Reporting a bug

[Open an issue](https://github.com/iamsayan/wp-auto-republish/issues/new) with:

- what you did, what you expected and what happened instead;
- your RevivePress, WordPress and PHP versions (**Tools → Site Health → Info** shows them);
- any error message, and whether the problem stays with other plugins turned off and a default theme active.

Please leave out passwords, API keys, e-mail addresses and other personal data. A rule export (**Export** on the rule card) is safe to share: it contains no credentials.

## Setting up for development

You need PHP 7.4 or later, [Composer](https://getcomposer.org/) and a local WordPress site.

```bash
git clone https://github.com/iamsayan/wp-auto-republish.git
cd wp-auto-republish
composer install
```

Link or copy the folder into your site's `wp-content/plugins/` as `wp-auto-republish`, then activate RevivePress.

After you change PHP classes or translatable strings, run:

```bash
composer build
```

This rebuilds the class autoloader and `languages/wp-auto-republish.pot`. The POT step uses WP-CLI from `bin/wp-cli.phar`; download it from [wp-cli.org](https://wp-cli.org/#installing) into `bin/` if it is missing. That file is not committed.

## Pull request checklist

- **Compatibility:** the code runs on PHP 7.4 and WordPress 5.3, and shows no notices with `WP_DEBUG` on.
- **Coding style:** follow the [WordPress Coding Standards](https://developer.wordpress.org/coding-standards/wordpress-coding-standards/php/). `phpcs.xml` holds the ruleset (`vendor/bin/phpcs` if you have it installed).
- **Syntax:** `php -l` passes on every file you changed.
- **Security:** check capabilities and nonces on every action, sanitize input, escape output, and never print or log secrets.
- **Translations:** every user-facing string uses the `wp-auto-republish` text domain, and strings with placeholders have a `/* translators: */` comment.
- **Testing:** describe how you tested the change, and add screenshots for anything visible.
- **Scope:** keep each pull request to one change. It makes reviewing and porting much faster.

## Translations

Translations are managed on [translate.wordpress.org](https://translate.wordpress.org/projects/wp-plugins/wp-auto-republish/), not in this repository. Anyone with a WordPress.org account can suggest translations there.

## License

By contributing, you agree that your contribution is licensed under the [GPL-3.0](LICENSE), the same license as RevivePress.
