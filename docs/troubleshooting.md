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
   the likeliest reasons
3. If it was checked and allowed, consider the country or alphabet rule on the Protection tab

## "SpamShield is paused"

The older Spam Shield plugin is still active. Deactivate it and SpamShield takes over.

## "SpamShield cannot reach the API"

The notice gives the reason, and submissions are still delivered.

- **The key was not recognised, or is in the wrong format:** copy it again, in full. It starts with
  `ss_`
- **An old-style key:** keys from the older plugin don't work here. Create a new one in your
  SpamShield account
- **The quota is used up:** checks resume when it resets
- **The server could not be reached:** your web server may be blocking outgoing requests to
  `https://api.spamshield.cloud`. Ask your hosting provider

## "SpamShield cannot see visitors' real IP addresses"

Your site is behind a proxy or load balancer that SpamShield doesn't know about, so every visitor
seems to share one address. Set **Proxy header** and **Proxy addresses** under
**SpamShield → Settings → Advanced**. Your hosting provider can tell you both.

## Updates aren't offered

Updates come from GitHub, so the server must be able to reach `api.github.com`. WordPress checks
twice a day; **Check again** on the Updates screen checks sooner. Failures are written to the PHP error log.

## Getting more detail

Add this to `wp-config.php` and SpamShield writes each step to the PHP error log. Remove it
afterwards.

```php
define( 'SPAMSHIELD_LOG_LEVEL', 'debug' );
```
