# How it works

## Core and modules

Core holds everything shared: the API connection, the visitor's real address, the address
reputation cache, the site-wide rules, flood limits, settings and the Activity log. Each
**module** connects one plugin (Contact Form 7, WordPress comments, WooCommerce and the rest) to
core. See [modules.md](modules.md).

While the older Spam Shield plugin is active, SpamShield is **paused**: no module adds a hook, so
nothing is checked twice.

## The check

A module turns what the visitor submitted into a `Submission` and asks core to check it. Core
runs, in order, stopping at the first that decides:

1. **Paused** for the older plugin: not checked
2. **The API kind isn't served** by the API server (from its cached capabilities): not checked
3. **The flood limit.** The attempt is counted and checked against the limit in one locked step
   (a database lock per site and address), so a burst of simultaneous requests can't all get
   through. Over the limit: refused, without an API call
4. **Nothing to read.** A contact message with no text at all, such as a form of only choices:
   not checked
5. **The API.** The submission goes to `POST /v3/classify/<kind>` with the site's rules attached
   (country, script). No answer, or an error: not checked
6. **The data-centre rule**, when the site has it on: an address from a data centre is spam
7. **The `spamshield_verdict` filter**: the last word
8. **Recorded:** one Activity entry, and the address's profile cached for later checks

The module then acts on the verdict in the way that suits its plugin: refuse the message, send
the comment to Spam, turn the sign-up away.

**Fail open.** Nothing is refused except an API `spam` verdict, a site rule the site switched
on (data centres, the flood limit, a country rule) or a site's own filter. A check that couldn't
run lets the visitor through. Every address-only check (registration, the WooCommerce checkout)
behaves the same way.

## The visitor's address

Every verdict, and every spam event recorded against an address, depends on finding the
visitor's real address, which a visitor can try to forge.

1. Start from `REMOTE_ADDR`
2. When `REMOTE_ADDR` is one of Cloudflare's published ranges (shipped with the plugin,
   filterable), use `CF-Connecting-IP`
3. Otherwise, when the site has set a trusted proxy (a header and its address ranges, on the
   Advanced tab) and `REMOTE_ADDR` is inside it, read that header and take the **rightmost**
   address that isn't one of the proxy's own, never the leftmost, which the client wrote
4. Anything that doesn't validate as an address gives **no address** rather than a proxy's; the
   check then goes without one

`X-Forwarded-For`, `X-Real-IP` and similar headers are never believed on their own.

**One limit PHP can't see past:** a web server that rewrites `REMOTE_ADDR` from a forwarding
header itself, for everyone (Apache `mod_remoteip` with `RemoteIPHeader` but no trusted proxy,
or nginx `set_real_ip_from 0.0.0.0/0`), hands PHP an address the visitor chose. Check the web
server's configuration before relying on any address-based rule.

## What is stored

- **Settings:** options named `spamshield_*`
- **Activity:** one table, `<prefix>spamshield_activity`, one row per check (or, for WooCommerce,
  per refusal), with what was sent. Kept 30 days by default and capped in size; pruned daily
- **Caches:** transients named `spamshield_*`: the API's capabilities, address reputations (five
  minutes), flood counters
- **Comment meta:** the classification id and Activity entry on a checked comment
- **Order meta:** `_spamshield_ip`, the address SpamShield resolved, on WooCommerce checkout
  orders. WooCommerce's own record of the customer's address believes forwarding headers, so
  the failed-order limit counts this instead. Erased with the order's personal data, even while the
  WooCommerce module is off
- **Form entries:** the verdict on a Ninja Forms submission (`spamshield_check`), and on a Gravity
  Forms entry SpamShield wasn't sure about (`spamshield_verdict`)

Deleting the plugin removes all of it, on every site of a network that asked for it, only when
**Delete all SpamShield data** is ticked on the Advanced tab.
