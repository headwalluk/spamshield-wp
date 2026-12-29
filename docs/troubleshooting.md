# Troubleshooting

Start with **SpamShield → Activity**. It lists what was checked, the verdict and the reasons, and
filters by Blocked, Uncertain, Allowed and Flood. Problems with the connection show on
**SpamShield → Settings → General**, and as a notice across the admin.

## A genuine message was refused

Find it under **Activity → Blocked**. The entry holds the message and the reasons, and **Reply by
email** lets you answer the sender. Then look at what refused it:

- **A country, alphabet or data-centre rule:** that's one of your own settings, on the Protection tab
- **Flood:** the address sent too many messages in a short time. See
  [Flood limits](configuration.md#flood-limits)
- **Anything else** is the API's verdict

Switching on **Offer a direct email when a message is refused** gives the next person another way to
reach you.

## Genuine messages are marked "Please check"

SpamShield wasn't sure about them. The entry in Activity says why, and often it's just the wording.
See [Messages SpamShield isn't sure about](configuration.md#messages-spamshield-isnt-sure-about).

## Spam is getting through

1. Check that the entry is in Activity. If it isn't, the module for that form may be off, or the
   form's plugin may not be one SpamShield works with
2. If the entry says **Not checked**, open it to see why. An API key problem and a used-up quota are
   the likeliest reasons. A form with only choices, such as tick boxes, has no text to check
3. If it was checked and allowed, consider the country or alphabet rule on the Protection tab

## "SpamShield is paused"

> **SpamShield is paused.** The older Spam Shield plugin is still active, so SpamShield is not checking
> anything. This stops every submission being checked twice.

Deactivate the older plugin and SpamShield takes over.

## "SpamShield cannot reach the API"

> **SpamShield cannot reach the API, so submissions are not being checked.** *The reason.* Submissions
> are still delivered.

The reason is one of these. **Test connection** gives the same ones.

| Reason shown | What to do |
|---|---|
| No API key is configured | Add your key on the General tab |
| The API key is not in the right format, or was not recognised. Check it was copied in full | Copy it again. It is `ss_` and 40 letters and digits |
| The API key is an old-style key | Keys from the older plugin don't work here. Create a new one in your SpamShield account |
| The API key has been revoked | Create a new one in your SpamShield account |
| The API key cannot be used from this server's network | The key is limited to certain addresses. Add your web server's address to it, or ask whoever gave you the key |
| The SpamShield account is not active, on hold or blocked | Check your SpamShield account, or ask your hosting provider if they gave you the key |
| Today's SpamShield quota is used up | Checks resume when it resets. If it happens often, you need a bigger quota |
| The SpamShield API server could not be reached | Your web server may be blocking outgoing requests to `https://api.spamshield.cloud`. Ask your hosting provider |
| The SpamShield API server URL is not valid | Empty **API server** on the General tab, or correct `SPAMSHIELD_API_BASE_URL` in `wp-config.php`. It must be an `https` address with no path |

## "SpamShield cannot see visitors' real IP addresses"

The notice goes on to say what it found, usually that requests reach the site from a private address.

Your site is behind a proxy or load balancer that SpamShield doesn't know about, so every visitor
seems to share one address. Set **Proxy header** and **Proxy addresses** under
**SpamShield → Settings → Advanced**. Your hosting provider can tell you both.

## "The SpamShield … module failed to start"

> **The SpamShield contact-form-7 module failed to start, so it is not checking anything.**

The rest of SpamShield carries on. It usually follows an update of the plugin that module works with.
Update SpamShield, and if the notice stays,
[report it](https://github.com/headwalluk/spamshield-wp/issues) with the message shown.

## Updates aren't offered

Updates come from GitHub, so the server must be able to reach `api.github.com`. WordPress checks
twice a day; **Check again** on the Updates screen checks sooner. Failures are written to the PHP error log.

## Getting more detail

Add this to `wp-config.php` and SpamShield writes each step to the PHP error log. Remove it
afterwards.

```php
define( 'SPAMSHIELD_LOG_LEVEL', 'debug' );
```
