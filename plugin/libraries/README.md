# Bundled libraries

## Action Scheduler
- Version: **4.2.0**, tag `4.2.0`, commit `9e2c6b02e89652bade4445ea2ca5fb12e0fa7242`
- Source: https://github.com/woocommerce/action-scheduler
- Licence: GPL-3.0-or-later (`action-scheduler/license.txt`); `lib/cron-expression` is MIT.

The files are unmodified. The upstream release archive also holds `README.md`, `AGENTS.md` and
`CLAUDE.md`, which are left out because nothing runs them.

Because Action Scheduler is GPL-3.0, the plugin ZIP as distributed is GPL-3.0, although our own files are
GPL-2.0-or-later (ADR-013).

To update: take the new tag with `git archive`, replace the folder, and update the version and checksum in
this file and in `tests/unit/BundledLibraryTest.php`.
