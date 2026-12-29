# Security policy

## Reporting a vulnerability

**Please don't report a vulnerability in a public GitHub issue.**

Use GitHub's private form: [Report a vulnerability](https://github.com/headwalluk/spamshield-wp/security/advisories/new).
If you can't use GitHub, email `webmaster@headwall-hosting.com`.

Please include:

- the version you tested, and the WordPress and PHP versions
- a small script or set of steps that reproduces the problem, and what happened when you ran it
- what an attacker could do with it, and what they'd need first (logged out, a customer, an editor)
- anything you haven't confirmed

Reports prepared with AI tools are welcome if you've run the reproduction yourself.

## What counts

SpamShield reads what strangers type into a site's forms, keeps a copy for the site's administrators
and holds an API key, so these are the reports we're most interested in:

- Reading Activity entries (names, email addresses, messages, IP addresses) or the API key without
  being an administrator
- Text sent by a visitor running as script, or as a database query, on an admin screen or in an email
- Forging the visitor address SpamShield uses, when the site's proxy settings and web server are
  set up correctly
- Changing SpamShield's settings, or deleting its Activity, without permission
- A logged-out request that stops genuine visitors from submitting forms or placing orders

Spam that gets through, a genuine message that is refused, and a message let through because the API
couldn't be reached aren't vulnerabilities. Please open an
[ordinary issue](https://github.com/headwalluk/spamshield-wp/issues) for those.

## What happens next

We'll try to reproduce the problem and tell you what we find. If it's confirmed, we'll release a
fix, then publish a GitHub security advisory. Please keep the details private until then. We'll
credit you in the advisory and the changelog unless you'd rather we didn't.

We decide case by case whether to request a CVE. There's no bug bounty.

## Supported versions

Fixes go into a new release of the latest version. Older versions aren't patched, so please check
that the problem is still there in the latest release.
