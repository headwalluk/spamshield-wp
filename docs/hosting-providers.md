# Hosting providers

For anyone running SpamShield on many sites. None of it is needed for a single site.

## Installing with WP-CLI

```bash
wp plugin install https://github.com/headwalluk/spamshield-wp/releases/latest/download/spamshield-wp.zip --activate
```

SpamShield adds no WP-CLI commands of its own. Its settings are ordinary options, so
`wp option update` works on them, for example:

```bash
wp option update spamshield_activity_retention_days 14
```

A value out of range is brought back into range, or replaced by the default, when it's read. A
module's options are named `spamshield_<module>_<setting>`, with underscores for hyphens:
`spamshield_contact_form_7_enabled` set to `0` switches the Contact Form 7 module off.

## Constants in wp-config.php

There are three. A constant always wins over the setting, even when it's wrong, so a mistake shows up
as a notice instead of being hidden by an old stored value.

| Constant | Overrides | What the site's administrator sees |
|---|---|---|
| `SPAMSHIELD_API_KEY` | **API key** on the General tab | The field is read-only and shows only the start and end of the key, with "Set by SPAMSHIELD_API_KEY in wp-config.php." If a key is also stored, they can delete the stored one |
| `SPAMSHIELD_API_BASE_URL` | **API server** on the General tab | The field is read-only and shows the address, with "Set by SPAMSHIELD_API_BASE_URL in wp-config.php." |
| `SPAMSHIELD_LOG_LEVEL` | Nothing: there is no setting for it | Nothing |

```php
define( 'SPAMSHIELD_API_KEY', 'ss_...' );
define( 'SPAMSHIELD_API_BASE_URL', 'https://spam.example.com' );
define( 'SPAMSHIELD_LOG_LEVEL', 'warning' );
```

- **`SPAMSHIELD_API_BASE_URL`** must be an `https` address with no path. Leave it out to use
  `https://api.spamshield.cloud`. If it isn't valid, nothing is sent anywhere
- **`SPAMSHIELD_LOG_LEVEL`** is `error`, `warning`, `info` or `debug`. The default is `warning`, or
  `debug` when `WP_DEBUG` is on

Every other setting stays with the site's administrator. Anyone with the `manage_options` capability
can change them, and can see the Activity log. SpamShield never shows them the whole key, but anyone
who can read `wp-config.php` can.

## Visitor addresses

Cloudflare needs no setup. If your sites sit behind another proxy or load balancer, set **Proxy
header** and **Proxy addresses** on each site, or with WP-CLI:

```bash
wp option update spamshield_trusted_proxy_header X-Forwarded-For
wp option update spamshield_trusted_proxy_ranges 10.0.0.0/8
```

If your web server already restores the visitor's address into `REMOTE_ADDR`, leave both empty. The
General tab shows the address SpamShield found for you, and where it found it.

## Updates

SpamShield checks its GitHub releases for updates, and offers them on the Updates screen like any
other plugin. Automatic updates and `wp plugin update spamshield-wp` work as usual. An automatic
update is held back when the release needs a newer WordPress or PHP than the site has.

To manage updates from somewhere central instead, switch the check off from a must-use plugin:

```php
add_filter( 'spamshield_updater_enabled', '__return_false' );
```

The site then makes no requests to GitHub, and an update already offered is withdrawn.

## Multisite

- SpamShield can be activated for the network, or site by site
- There is no network settings screen. Each site has its own settings and its own Activity log
- The constants apply to every site, so one key in `wp-config.php` covers the network
- When activated for the network, a site may not keep Activity until someone first opens its admin
  area. Its submissions are still checked before then, but may not be listed
- Deleting the plugin removes data only from the sites that ticked **Delete all SpamShield data when
  the plugin is deleted**

## Moving sites from the older Spam Shield

See [Moving from the older Spam Shield plugin](getting-started.md#moving-from-the-older-spam-shield-plugin).
Installing SpamShield beside the older plugin is safe: it stays paused until the older one is
deactivated. Set the new key first, because the older plugin's key isn't copied.
