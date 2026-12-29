# Getting started

SpamShield checks what visitors submit to your site against the SpamShield API, and acts on the
verdict: a message is delivered or refused, a comment is approved, held or sent to spam, a
sign-up is allowed or turned away.

## Requirements

- WordPress 6.9 or later
- PHP 8.2 or later
- A SpamShield API key. Keys start with `ss_`, followed by 40 letters and digits

## What it checks

Each plugin SpamShield works with has a module, switched on and set up on the **Modules** tab of
its settings. A module stays idle until its plugin is installed.

- Contact Form 7
- GenerateBlocks Forms
- Fluent Forms
- Ninja Forms
- Kadence Blocks (the Advanced Form and Form blocks)
- WPForms (Lite and Pro)
- Gravity Forms
- Forminator
- Elementor Pro forms
- Beaver Builder's Contact Form, and the one in Ultimate Addons for Beaver Builder
- Spectra's Form block
- Asgaros Forum (topics, replies and edits)
- WordPress comments, including WooCommerce product reviews
- Account registration: the WordPress form, multisite sign-up and the WooCommerce My Account form
- WooCommerce checkout: a limit on failed orders from one address, and blocks on data centres (VPNs, proxies and hosting providers) for the classic checkout and PayPal, the block checkout, and saving payment methods. Off until switched on; nothing is refused if an address can't be checked

## Installing

Download `spamshield-wp.zip` from the
[latest release](https://github.com/headwalluk/spamshield-wp/releases/latest), upload it through
**Plugins → Add New → Upload Plugin** and activate it, or with WP-CLI:

```bash
wp plugin install https://github.com/headwalluk/spamshield-wp/releases/latest/download/spamshield-wp.zip --activate
```

Later versions arrive through the WordPress Updates screen, from the plugin's GitHub releases.
The check for a new version shows GitHub only your server's address. When WordPress downloads an
update, it also tells GitHub the site's address, as it does for any plugin download. To manage updates another way, return false from the
`spamshield_updater_enabled` filter.

## The API key

Either add it to `wp-config.php`:

```php
define( 'SPAMSHIELD_API_KEY', 'ss_...' );
```

or enter it under **SpamShield → Settings → General**. When the constant is defined it always
wins, so a mistyped constant is reported rather than quietly replaced by the stored key.
`wp-config.php` is the better place: a stored key travels with every copy of the database.

Then press **Test connection** on the General tab. When it works, it shows:

> **Connected.**
> - Account: *your account's name*
> - Quota: 12 of 1,000 used today, 988 left.
> - This site is recognised as example.com.

The quota line reads "Quota: no daily limit." on an account with no daily limit. The last line may say the
site "is not attributed to a site in the account. Checks still work." That only affects how the
account groups its checks, so there is nothing to fix.

If it fails, it says "The connection test failed." and why. See
[Troubleshooting](troubleshooting.md#spamshield-cannot-reach-the-api).

## Behind a proxy or Cloudflare

SpamShield needs each visitor's real IP address. Cloudflare is recognised without any setup.
For another proxy or load balancer, set its header and address ranges on the **Advanced** tab.
If every request seems to come from a private address, SpamShield shows a notice saying so,
because every visitor would otherwise share that address.

## Moving from the older Spam Shield plugin

While the older plugin is active, SpamShield stays paused and checks nothing, so no submission
is checked twice. Once the older plugin is deactivated, SpamShield copies across the settings it
shares with it, once, and leaves the older plugin's own settings untouched, so switching back
works.

The older plugin's API key is not copied: the current API doesn't accept old-style keys. Create a
new `ss_` key in your SpamShield account.

1. Install and activate SpamShield. A notice says "SpamShield is paused."
2. Add the new key, on the General tab or in `wp-config.php`, and press **Test connection**
3. Deactivate the older plugin. The next time you open the admin area, a notice says how many
   settings were copied. Settings you had already saved in SpamShield are left alone
4. Check the **Protection** and **Modules** tabs, then send yourself a message through your form. It
   appears under **SpamShield → Activity**
5. Delete the older plugin once you're sure you won't switch back

## Other settings in wp-config.php

| Constant | What it does |
|---|---|
| `SPAMSHIELD_API_KEY` | The API key |
| `SPAMSHIELD_API_BASE_URL` | Another SpamShield server, such as one your hosting provider runs. An `https` address with no path. When it is not set, the General tab's setting is used, then `https://api.spamshield.cloud`. If it isn't valid, nothing is sent anywhere and submissions go through unchecked, with a notice saying why |
| `SPAMSHIELD_LOG_LEVEL` | How much goes to the PHP error log: `error`, `warning`, `info` or `debug`. Defaults to `warning`, or `debug` when `WP_DEBUG` is on |

## What is sent to the API, and what is kept

For each check, SpamShield sends the submission to the configured API server
(`https://api.spamshield.cloud` unless you set another): the message and the fields that go with
it, the sender's name and email address where the form has them, the visitor's IP address, and
details of their browser. A registration check, and a WooCommerce checkout check, sends the IP address only.

A copy of each check is kept on your site, under **SpamShield → Activity**, so a message blocked
by mistake can be found and answered. Entries are deleted after 30 days by default; the
**Advanced** tab changes this. SpamShield suggests wording for your privacy policy under
**Settings → Privacy**.

Deleting the plugin removes its data only when **Delete all SpamShield data when the plugin is
deleted** is ticked on the Advanced tab.
