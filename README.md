# Safe Clone Kit

Copy a live WordPress site to staging or your laptop without emailing customers, charging cards, firing webhooks or exposing personal data.

On a copy it blocks email (or redirects it to a test inbox), pauses WP-Cron and Action Scheduler, blocks outbound API calls, switches WooCommerce to offline payments, stops webhooks and keeps search engines out. It also anonymises personal data and blanks stored API keys. See [readme.txt](readme.txt) for full details.

## Development

```bash
composer install
composer lint     # WordPress coding standards
composer fix      # auto-fix what can be fixed
```

## Releasing

1. Bump the version in three places: the `Version:` header and `SAFE_CLONE_KIT_VERSION` in `safe-clone-kit.php`, and `Stable tag:` in `readme.txt`. Add a changelog entry.
2. Merge to `main`.
3. Publish a GitHub release with the tag set to the version, for example `1.0.1`.

The `Deploy to WordPress.org` workflow checks the versions match, ships the release to WordPress.org and attaches the zip to the GitHub release. Changes to `readme.txt` or `.wordpress-org/` on `main` are pushed to WordPress.org without a release.

Repository secrets needed: `SVN_USERNAME` (WordPress.org username) and `SVN_PASSWORD` (the SVN password from your WordPress.org profile, under Account & Security).

## WordPress.org banners, icons and screenshots

Create a `.wordpress-org/` folder and add `banner-772x250.png`, `banner-1544x500.png`, `icon-128x128.png`, `icon-256x256.png` and `screenshot-1.png` to `screenshot-3.png` (Status, Settings and Anonymise tabs, matching the captions in `readme.txt`). They go to WordPress.org's `assets` folder and are left out of the plugin zip.

## License

GPL-2.0-or-later
