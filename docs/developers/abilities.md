# Abilities API

SpamShield registers seven abilities with the WordPress Abilities API, in the `spamshield` category,
while **Let AI agents set up SpamShield** is on (the default). The
[`spamshield_abilities_enabled`](hooks-and-filters.md#admin) filter runs after the setting and has the
last word. Site owners: see [AI agents](../ai-agents.md).

Ability names, input fields and output fields are public contracts from 3.2.0. A field is added, never
renamed. `get-activity-summary` was added in 3.3.0. Setting names follow the settings themselves, so a new setting or module adds to them.

## Calling them

The four that change nothing are annotated `readonly`, so over REST they are called with `GET`, with any
input in the query string. The others are called with `POST`, with the input under `input`:

```
GET  /wp-json/wp-abilities/v1/abilities/spamshield/get-status/run
GET  /wp-json/wp-abilities/v1/abilities/spamshield/get-activity-summary/run?input[days]=7
POST /wp-json/wp-abilities/v1/abilities/spamshield/update-settings/run
     {"input": {"settings": {"country_rule_mode": "allow-list", "country_rule_codes": "GB, IE"}}}
```

From PHP:

```php
$ability = wp_get_ability( 'spamshield/get-status' );
$status  = $ability instanceof WP_Ability ? $ability->execute() : null;
```

Dates are ISO 8601 in UTC. Labels and explanations are in the user's language.

## Permission

The caller needs `manage_options`, or the capability returned by
[`spamshield_abilities_capability`](hooks-and-filters.md#admin). Over REST, a refusal is
`spamshield_ability_forbidden` with a 401 or 403.

## `spamshield/get-status`

**Input:** none. **Output:**

| Field | Meaning |
|---|---|
| `plugin_version` | |
| `is_active` | False while SpamShield is paused for the older Spam Shield plugin |
| `problems` | What needs fixing, as sentences. Empty when nothing does |
| `api` | `server`, `has_valid_key` (the format only), `key_hint`, `is_key_fixed` (set in `wp-config.php`), `is_failing`, `last_success_at`, `last_failure_at`, `calls_remaining` |
| `modules` | `id`, `label` and `status` of every module: `active`, `disabled`, `host-missing`, `passive`, `kind-unavailable` or `failed` |
| `request_ip` | `ip`, `source` and `remote_addr`: how SpamShield found the address of this very request. Use it to check the proxy settings |

## `spamshield/get-settings`

**Input:** none. **Output:** `settings`, the site-wide ones, and `modules`, each with its `id`, `label`,
`description`, `status` and `settings`. Only modules whose plugin is active are listed.

Each setting has `name`, `label`, `help`, `type` (`boolean`, `integer` or `string`), `value`, `default`,
`is_read_only`, and `choices` when only certain values are allowed. The API key is left out.

## `spamshield/update-settings`

**Input:** `settings`, keyed by name, and `modules`, keyed by module id and then name. Both are optional,
and anything left out is unchanged. The input schema lists every setting that may be changed.

```json
{
  "settings": { "neutral_subject_prefix": "[Check]" },
  "modules": { "contact-form-7": { "direct_email": true, "direct_email_address": "hello@example.com" } }
}
```

**Output:** `changes`, each with `module` (empty for a site-wide setting), `name`, `previous` and `value`.
A setting already at the value given isn't listed. Send the `previous` values back to undo a change.

- Every value goes through the settings page's own checks before any is stored. If one is refused,
  nothing changes, and `spamshield_ability_invalid_settings` names each one
- A value of the wrong type, or an unknown or read-only setting, fails WordPress's input validation
  (`ability_invalid_input`)
- A module switched on or off starts or stops with the next request

## `spamshield/set-api-key`

**Input:** `api_key`. **Output:** `api_key_hint`. Refused with `spamshield_ability_key_fixed` when
`SPAMSHIELD_API_KEY` is defined. The new key is used from the next request, so call `test-connection`
separately afterwards.

## `spamshield/test-connection`

**Input:** none. **Output:** `is_connected`, `explanation` (why it failed), `account`, `daily_quota` and
`calls_remaining` (null with no daily limit), and `is_site_recognised`. Uses no quota.

## `spamshield/test-message`

**Input:** `message` (up to 5,000 characters), and optionally `subject`, `name` and `email`. **Output:**
`is_checked`, `verdict` (`ham`, `neutral`, `spam` or `none`), `outcome` (what a form would do with it),
`score` and `reasons`.

The message goes to the API as a contact message, with the site's country and alphabet rules, and uses
one call of the quota. It isn't counted towards the flood limit, kept in Activity, or passed to the
`spamshield_verdict` and `spamshield_flood` filters.

It is sent from `198.51.100.23`, an address reserved for documentation, so a spam verdict never counts
against a real one. That address has no country and isn't a data centre, so this can't show the effect of
those two rules.

## `spamshield/get-activity-summary`

**Input:** `days`, optional: how many days to count, today included, from 1 to 365 (default 14).
**Output:**

| Field | Meaning |
|---|---|
| `timezone` | The site's time zone, which decides where each day starts and ends |
| `oldest_entry_at` | The oldest entry still kept, or null. Entries are deleted after **Keep activity for (days)**, and only the newest 10,000 are kept, so a zero for a day before this means no record, not no spam |
| `totals` | `blocked`, `uncertain`, `allowed` and `flood`, over all the days |
| `days` | The same counts for each `date` (`YYYY-MM-DD`), oldest first, with today last |
| `links` | The Activity screen's URL for `all`, `blocked`, `uncertain`, `allowed` and `flood` |

- The counts are the ones in the Dashboard widget. `allowed` includes messages that were let through
  without a check, such as while the API was unreachable. `blocked` leaves out `flood`
- The links hold no token or key: whoever opens one signs in to WordPress, and needs `manage_options`.
  The screen filters by today, 7 days, 30 days or any time, so a link uses the shortest of those that
  covers the days counted, and may list more
- If the counts can't be read, the answer is `spamshield_ability_activity_unreadable`, not zeros

## Why some things are left out

- **Activity entries** hold what visitors sent, which can be private, so only counts are returned
- **The API server** receives every submission, along with the API key. An agent tricked into changing it
  would send both to somebody else
- **The delete-data and AI agent settings** decide what happens to the site's data and who may change
  it, so they stay with a person
