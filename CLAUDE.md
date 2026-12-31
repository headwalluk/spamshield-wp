# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

Repository: public

Follows the **headwall-wp-plugin** skill, which holds the shared conventions: PHP style,
templates, logging, comments, public-contract rules, testing, release and the GitHub updater.
Load it before working on this plugin. This file holds only what is specific to SpamShield.

Public on github.com (`headwalluk/spamshield-wp`) from 3.0.0 (first published as 1.0.0), pushed from a clean tree with no
earlier history. `dev-notes/` and `code-analysis/` are untracked here; `dev-notes/` is its own
private repository. Releases are a `v*.*.*` tag push, which builds the zip and the GitHub
release (`.github/workflows/release.yml`); sites update through the in-plugin GitHub updater.
The module API (`docs/developers/modules.md`) is fixed from 3.1.0; the hooks and public
functions from 3.0.0. Versions follow the API generation: 2.x was the older
`spam-shield` plugin, so this one starts at 3.0.0 and reads as the newer on the Plugins screen.

## Project tracking

This repo is tracked in HISP Projects, project 58 ("SpamShield WordPress Plugin"; the API is a
separate project). Use the `hisp-projects` skill: read the bundle at the start of a session, keep
items ticked as work lands, and edit planning pages in HISP rather than in files. The pages
`01-architecture` and `02-module-contract` are the design: correct them when the code teaches
otherwise. `api-handoffs` is the contract with the API project. In `dev-notes/`, only `testing/`
is still maintained.

## Project overview

SpamShield is a modular WordPress client for the SpamShield API (`/v3/` routes). Core owns the
API connection, visitor-IP resolution, IP reputation, settings and the check pipeline. Modules
connect host plugins (Contact Form 7 first) to core. It replaces the legacy `spam-shield` plugin,
and stays passive while that plugin is active.

- **Namespace:** `SpamShield_WP` · **Text domain:** `spamshield-wp` · **Prefixes:** `spamshield_`
  (options, transients, hooks, public functions), `SPAMSHIELD_WP_` (plugin constants),
  `SPAMSHIELD_` (operator constants in `wp-config.php`)
- **PHP:** 8.2+ · **WordPress:** 6.9+
- **No build system, no Composer runtime dependencies, no autoloader**

## Differences from the skill

- **WordPress floor 6.9**, not the skill's current default. It is the floor 3.0.0 was released with,
  and raising it is a breaking change for sites below the new one
- **Modules add their own hooks** in `register_hooks()`, not in `Plugin::run()`. It is part of the
  module contract: a module can ship inside its host plugin, where core can't list its hooks
- **`write_log( level, message )`** with `SPAMSHIELD_LOG_LEVEL`, instead of `log()` and
  `log_error()`. Errors and warnings are logged without `WP_DEBUG`
- **Icon and banner use the SpamShield brand**, not the purple Headwall plugin style.
  `assets/icon.svg` is the brand kit's icon unchanged, and `assets/banner.svg` is drawn by hand
  from its lanes. Don't run `make-banner.py` here
- **`Plugin URI` is `https://spamshield.cloud/docs/wordpress/`**, not the plugin's
  headwall-hosting.com page. It is the "Visit plugin site" link and the updater's homepage
- **Translations hold hand corrections** in `languages/*.po` where DeepL misread a short string.
  wp-translate keeps them while the English is unchanged. It fills Polish's third plural form with
  English, so check `msgstr[2]` in `pl_PL` after adding a countable string

## Where things are

| File | Purpose |
|------|---------|
| `spamshield-wp.php` | Bootstrap: header, path constants, require list, (de)activation |
| `constants.php` | Every stored key, default, bound and magic value |
| `functions-private.php` | Config getters (the only reader of `wp-config.php` constants), IP address helpers, logging, detection |
| `functions-activity.php` | Links, labels and formatting for activity entries, shared by the admin screens and the modules |
| `functions.php` | Public PHP API, global `spamshield_` functions |
| `functions-legacy.php` | The legacy plugin's public functions, loaded by `Plugin::boot()` only when it is inactive |
| `includes/class-api-client.php` | The only code that makes HTTP calls to the API |
| `includes/class-visitor-ip.php` | Trusted-proxy-aware visitor IP resolution |
| `includes/class-ip-reputation.php` | `classify/ip` lookups and their cache |
| `includes/class-checker.php` | The check pipeline: `Submission` in, `Verdict` out |
| `includes/class-flood.php` | Per-address submission counter, checked before any API call |
| `includes/class-activity-log.php` | The activity table: every check, with what was sent |
| `includes/class-activity-page.php`, `class-activity-table.php` | The SpamShield menu and Activity screen |
| `includes/class-dashboard-widget.php` | The Dashboard summary |
| `includes/class-module.php`, `class-module-registry.php` | The module contract |
| `includes/class-contact-message-module.php` | Shared by the WPForms, Gravity Forms, Forminator, Elementor Pro, Beaver Builder and Spectra modules: settings, field mapping, refusal, subject prefix. Internal, not part of the contract |
| `includes/class-settings.php` | Typed, validated reads of every setting, and their sanitisers. Holds no translated text, since settings are read before `init` |
| `includes/class-settings-page.php` | The schema-driven settings page, which adds the labels |
| `includes/class-abilities.php` | The `spamshield/*` abilities for AI agents, over REST and MCP: status, settings, API key, tests and daily activity counts. Never an activity entry, the full key or a writable API server (`docs/developers/abilities.md`) |
| `includes/class-github-updater.php` | In-plugin updater, copied from Quick 2FA with only its `namespace` and `@package` lines changed. Fixes go into Quick 2FA first |
| `modules/<id>/` | Core modules, one directory each |

## High-impact code

- `Visitor_Ip`: every verdict, and every spam event written against an IP, depends on it.
  Changes run `dev-notes/testing/visitor-ip-harness.php` (pure PHP, no WordPress)
- `Checker::check()` and each module's verdict handling: a bug here blocks real messages
- `Abilities`: lets an agent change settings. A new core setting is writable by agents unless it is in
  `ABILITY_READ_ONLY_SETTINGS`, so decide that when adding one
- **Fail open.** Nothing blocks except an API `spam` verdict, a site rule the site turned on
  (data centres, flood), or a site's own `spamshield_verdict` filter

## Testing

Harnesses in `dev-notes/testing/`; its `README.md` lists each one's quota cost. The dev key's
quota is 100 calls a day, and no corpus or bulk run goes against `api.spamshield.cloud`.

## Public contracts

Hooks (`spamshield_register_modules`, `spamshield_verdict`, `spamshield_api_base_url`, …),
public functions, option keys, CF7 mail tags, ability names with their input and output fields, and
the module base class are contracts from their first release. Module option keys are
`spamshield_<module id, hyphens as underscores>_<name>`, built by `Module::get_option_key()`.

<!-- wp-translate:begin v=1.2.0 hash=4ab4c3c6e462af86ac31049c9c3618a69e3fd7166c92ef3f812a5bae1356788a -->
## Translating this plugin (wp-translate conventions)

This plugin's `.po`/`.mo` files are generated from source by
[wp-translate](https://github.com/headwalluk/wp-translate-tool), which
machine-translates strings with DeepL. Machine translation is only as good as
the strings you give it — follow these conventions when adding or editing
user-facing text.

### 1. Disambiguate short or ambiguous strings with `_x()`

DeepL handles full sentences well but guesses badly on short, context-free
labels. Give it context with `_x()` (or `esc_html_x()`, `_ex()`):

```php
// Ambiguous out of context — DeepL may read "Sent" as "late", "Folder" as "leaflet"
__( 'Sent', 'spamshield-wp' );

// Disambiguated — the context is passed to the translator and to DeepL
_x( 'Sent', 'email delivery status', 'spamshield-wp' );
_x( 'Folder', 'IMAP mailbox', 'spamshield-wp' );
_x( 'Open', 'verb; button label', 'spamshield-wp' );
```

The context (2nd argument) is never shown to users. Use it whenever a string is a
single word, a short label, or has more than one plausible meaning.

### 2. Use placeholders, never concatenation

Build dynamic text with `printf`/`sprintf` so the whole sentence translates as a
unit, and add a `translators:` comment to explain each placeholder:

```php
/* translators: %s is the user's display name */
printf( esc_html__( 'Welcome back, %s', 'spamshield-wp' ), $name );
```

Never split a sentence across multiple translation calls — word order differs
between languages.

### 3. Use `_n()` for anything that can be counted

Never build a count-dependent sentence by hand, and never settle for a single
form that reads correctly only for one number. Languages differ in how many
plural forms they have — English and German have two, French treats 0 as
singular, Polish and Russian have three, Japanese has one, Arabic has six — and
`_n()` is the only way to express that.

```php
// Wrong — "1 reviews", and untranslatable into languages with other forms
printf( esc_html__( '%d reviews', 'spamshield-wp' ), $count );

// Right — wp-translate fills every form the target locale needs
printf(
    esc_html( _n( '%d review', '%d reviews', $count, 'spamshield-wp' ) ),
    $count
);
```

Keep the placeholder in **both** forms, even when the singular reads fine
without it (`'%d review'`, not `'One review'`) — some locales use the singular
slot for other numbers too.

For a short or ambiguous countable noun, use `_nx()` — the plural equivalent of
`_x()` — so the context reaches DeepL:

```php
// "Review" alone is ambiguous: critique? opinion? inspection?
_nx( '%d review', '%d reviews', $count, 'customer feedback on a company', 'spamshield-wp' );
```

**Locales needing more than two forms will have their extra slots left empty for
a human translator.** DeepL supplies a singular and a plural; nobody can invent
Polish's third form from those, and wp-translate deliberately leaves it blank
rather than filling it with a plausible guess. Expect to see empty
`msgstr[2]` entries in `pl_PL` — that is correct behaviour, not a failure.

### 4. Acronyms and technical tokens

wp-translate keeps common acronyms (`TLS`, `API`, `SMTP`, `URL`, `ID`, `UTC`, …)
verbatim automatically. If you introduce an unusual acronym or product name that
must not be translated, keep it as its own standalone string so it is recognised,
or ask the maintainer to add it to the tool's acronym list.

### 5. Don't translate dates — let WordPress localise them

Never add month or day-of-week names (full or abbreviated) as translatable
strings. DeepL frequently mistranslates short forms like `Mon`, `Tue`, `Jan`,
`Feb` even with context hints. WordPress already ships locale-aware names — use
`$wp_locale`:

```php
global $wp_locale;
$wp_locale->get_month( $month_number );        // "January" (1-based)
$wp_locale->get_month_abbrev( $month_name );   // "Jan"
$wp_locale->get_weekday( $weekday_number );     // "Monday" (0 = Sunday)
$wp_locale->get_weekday_abbrev( $weekday_name ); // "Mon"
```

For formatted dates, prefer `wp_date()` / `date_i18n()`, which localise month and
day names automatically.

### 6. English source dialect

Write source strings in standard English. wp-translate handles English targets
locally (no DeepL): `en`/`en_US` use the source as-is, and `en_GB`/`en_AU`/… get
American spellings converted to British automatically (`color` → `colour`).

### Running wp-translate

After changing strings, regenerate translations:

```bash
wp-translate /path/to/this-plugin              # auto-detect locales from languages/
wp-translate /path/to/this-plugin en_GB,fr_FR  # explicit locales
wp-translate /path/to/this-plugin --dry-run    # preview; no API calls, no writes
```

Requires WP-CLI (`wp`) and a DeepL API key at `~/.config/deepl.env`. The tool
regenerates the `.pot` from source, translates new/changed strings for each
locale, and compiles the `.mo` files.
<!-- wp-translate:end -->
