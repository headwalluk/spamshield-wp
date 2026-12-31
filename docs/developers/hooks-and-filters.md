# Hooks, filters and functions

Everything here is a public contract from 3.0.0: it is added to, never changed or renamed
without a deprecation period. The module API, in [modules.md](modules.md), is fixed from 3.1.0.

## Public functions

Global functions, safe to call from a theme or another plugin once `plugins_loaded` has run.
Check `function_exists()` first if SpamShield might not be installed.

| Function | Returns |
|---|---|
| `spamshield_is_active(): bool` | Whether SpamShield is protecting the site: false before `plugins_loaded`, and while the older Spam Shield plugin is active |
| `spamshield_get_visitor_ip(): string` | The visitor's address as SpamShield resolves it, through Cloudflare and any trusted proxy set on the Advanced tab. Empty when no address can be trusted |
| `spamshield_get_ip_reputation( string $ip ): ?array` | An address's reputation, cached for up to five minutes: `ip`, `verdict` (`ham`, `neutral` or `spam`), `reasons`, `profile` (country, `isDataCenter` and the rest of the API's IP profile) and `checked_at`. Null means unknown: treat the address as allowed |
| `spamshield_check_submission( Submission $submission ): Verdict` | Checks something that doesn't come through a module, such as a theme's own form. See [modules.md](modules.md) for building the `Submission`. A `none` verdict means not checked: treat it as ham |
| `spamshield_is_registration_allowed( string $user_login = '', string $user_email = '', string $ip = '' ): bool` | Checks a sign-up from a custom registration form, before the account is created, with the Account registration module's settings. True when the module is off, the visitor is logged in, or the check couldn't run |
| `spam_shield_is_registration_allowed( string $ip_address = '' ): bool` | The older plugin's name for the registration check, kept for custom sign-up forms that call it. Declared only while the older plugin is inactive |

## Actions

| Action | When | Arguments |
|---|---|---|
| `spamshield_register_modules` | On `plugins_loaded`, so a plugin can register a module it carries. See [modules.md](modules.md) | `Module_Registry $registry` |

## Filters

### Checks and verdicts

| Filter | What it changes | Arguments |
|---|---|---|
| `spamshield_verdict` | The verdict on a submission, after every rule and before anything acts on it: the last word. Return `$verdict->with_verdict( 'spam' )` (or `ham`, `neutral`) to change it; any other return is ignored | `Verdict $verdict`, `Submission $submission` |
| `spamshield_flood` | The flood counter for a submission: return a new `SpamShield_WP\Flood( $bucket, $limit, $window_seconds )` to change the limit, or null to count nothing. Contact messages default to 5 per address per 15 minutes | `?Flood $flood`, `Submission $submission` |
| `spamshield_neutral_subject_prefix` | The subject prefix on messages delivered with a neutral verdict | `string $prefix` (empty for none) |
| `spamshield_registration_refusal_message` | The message on a refused sign-up form, plain text | `string $message`, `Verdict $verdict` (`get_site_rules()` names any site rule) |
| `spamshield_asgaros_forum_check_user` | Whether an Asgaros Forum user's topics, replies and edits are checked. Moderators and administrators arrive as false | `bool $is_checked`, `int $user_id` (0 for a guest) |

### WooCommerce

| Filter | What it changes | Arguments |
|---|---|---|
| `spamshield_woocommerce_is_data_centre` | Whether a WooCommerce request comes from a data centre, on a path whose switch is on. The default is the address profile's `isDataCenter`, unless the address is always allowed | `bool $is_data_centre`, `?string $visitor_ip`, `string $path` (`classic`, `store-api`, `paypal` or `payment-method`), `array $ip_profile` (empty when the lookup failed) |
| `spamshield_woocommerce_refusal_message` | The message a refused shopper sees, plain text | `string $message`, `string $path`, `string $rule` (`data-centre` or `failed-orders`) |
| `spamshield_woocommerce_payment_method_actions` | The gateway calls refused from a data centre while saving payment methods is guarded. Each name is hooked as a `wc-ajax` endpoint and as an `admin-ajax` action | `array $action_names` (Stripe's setup-intent calls and PayPal Payments' token calls) |

### Connection and addresses

| Filter | What it changes | Arguments |
|---|---|---|
| `spamshield_api_base_url` | The API server. Must be an `https` address with no path; anything else leaves the API unconfigured, so nothing is sent and every submission goes through unchecked | `mixed $url` (the constant if defined, else the setting, else `https://api.spamshield.cloud`) |
| `spamshield_cloudflare_ip_ranges` | The Cloudflare ranges trusted to send `CF-Connecting-IP`. Return an empty array on a site that is never behind Cloudflare | `array $ranges` (CIDR) |

### Admin

| Filter | What it changes | Arguments |
|---|---|---|
| `spamshield_dashboard_widget_enabled` | Whether the Dashboard widget is shown. Runs after the setting | `bool $is_enabled` |
| `spamshield_abilities_enabled` | Whether SpamShield's [abilities](abilities.md) are registered, from 3.2.0. Runs after the setting, so it can switch them off or on whatever the setting says. Add it before WordPress first loads its abilities: a plugin, must-use plugin or theme's `functions.php` is early enough | `bool $is_enabled` (the setting) |
| `spamshield_abilities_capability` | The capability a user needs to run SpamShield's [abilities](abilities.md), from 3.2.0. They can change settings, so don't give it to anyone who shouldn't | `string $capability` (`manage_options`) |
| `spamshield_updater_enabled` | Whether SpamShield checks GitHub for updates. Return false to manage updates another way; an update already offered is withdrawn | `bool $is_enabled` |

## Keeping a field out of the check

A field marked like this is left out of what is sent to the API, for fields such as a
reference number that would only confuse the check.

| Form plugin | Mark |
|---|---|
| Contact Form 7 | The `spamshield:nocheck` option on the form tag: `[text your-reference spamshield:nocheck]` |
| GenerateBlocks Forms | A `data-spamshield-nocheck` HTML attribute on the Form Field or its control (`"false"` switches it off) |
| Fluent Forms, Ninja Forms, Kadence Blocks, WPForms, Gravity Forms, Forminator, Elementor Pro's Form widget | The CSS class `spamshield-nocheck` on the field |

## Contact Form 7 mail tags

| Tag | Prints |
|---|---|
| `[_spamshield_verdict]` | `ham`, `neutral`, `spam`, or empty when not checked |
| `[_spamshield_score]` | The API's score, when it gives one |
| `[_spamshield_reasons]` | What counted against the message |
| `[_spamshield_classification_id]` | The API's id for the check |
| `[_spamshield_country_code]`, `[_spamshield_country]` | The sender's country, as a code and as a name |
| `[_remote_country_code]`, `[_remote_country]`, `[_remote_continent]` | The older plugin's tags, still answered |

## wp-config.php constants

`SPAMSHIELD_API_KEY`, `SPAMSHIELD_API_BASE_URL` and `SPAMSHIELD_LOG_LEVEL`: see
[Getting started](../getting-started.md#other-settings-in-wp-configphp).

## Updates and privacy

Updates come from the plugin's GitHub releases. The plugin's own requests (the latest release, its
header and the changelog) use the user agent `WordPress` and send nothing about the site, so GitHub
sees only the server's address. WordPress downloads the zip itself, with its default user agent,
which includes the site's URL.
