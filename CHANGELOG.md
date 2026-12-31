# Changelog

All notable changes to SpamShield will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [3.3.0] - 2026-12-31

### Added

- **AI agents can summarise recent activity.** The new `spamshield/get-activity-summary` ability counts the messages blocked, uncertain, allowed and refused for flooding on each day, so an agent can tell you that spam rose three days ago. It returns only counts, never a message or who sent it, with links to the Activity screen for you to open and sign in to yourself. It is covered by the same setting, filters and capability as the other abilities

## [3.2.0] - 2026-12-31

### Added

- **AI agents can set SpamShield up**, through the WordPress Abilities API, over the REST API or MCP. An agent connected as an administrator can check that SpamShield is working, read and change its settings, set the API key, and test the connection and a sample message. It can't see Activity or read the API key, and can't change the API server. This is on by default: untick **Let AI agents set up SpamShield** on the Advanced tab to switch it off. See [AI agents](docs/ai-agents.md)
- `spamshield_abilities_enabled` filter: switches the abilities off or on in code, whatever the setting says
- `spamshield_abilities_capability` filter: the capability the abilities need, `manage_options` by default

## [3.1.0] - 2026-12-29

### Changed

- Messages SpamShield is not sure about now arrive with `[Please check]` at the start of the subject, not `[Possible spam]`. They may well be genuine, and the old wording invited people to skip them. A prefix saved on the General tab is kept. If you have a mail filter that looks for `[Possible spam]`, update it, or enter the old prefix on the General tab
- **The module API is fixed from 3.1.0.** It gains `register_clean_up_hooks()`, for erasing what a module has stored even while it is switched off
- A contact form with no text to check, only choices such as tick boxes, is let through without a check. It was sent to the API as an empty message, which counts against the sender
- "Visit plugin site" on the Plugins screen goes to the plugin's guide at spamshield.cloud
- Activity and the Dashboard widget use SpamShield's own colours: pink for blocked, yellow for uncertain, blue for allowed. Red is kept for faults

### Added

- **Modules for six more form plugins:** WPForms, Gravity Forms, Forminator, Elementor Pro, Beaver Builder (with Ultimate Addons for Beaver Builder) and Spectra. With these, every form plugin the older Spam Shield worked with is covered, except Multi Contact Bubble. Each is on by default, and starts checking as soon as you update if its plugin is active. Elementor 4's new form element is checked too, which the older plugin didn't do
- **Translations** into French, German, Spanish, Dutch, Italian, Polish and Greek, with British English. Machine-translated, then checked for mistranslated terms
- **View details** on the Plugins screen shows a description, a banner and the changelog, and the Updates screen shows an icon
- An update that needs a newer WordPress or PHP than the site has is no longer installed automatically
- Documentation for site owners: every setting, what each module checks, and troubleshooting. A security policy says how to report a vulnerability

### Fixed

- WordPress comments, Asgaros Forum posts and Kadence Advanced Form messages were checked and kept in Activity with a backslash before every quote mark (`I\'m`), because those plugins hand their text over still slashed. They are now sent and stored as written. Entries already in Activity keep their backslashes until they are pruned
- On multisite, checks on a site were missing from its Activity until someone opened that site's admin area
- WooCommerce's personal-data erasure left the visitor's address, kept by the checkout module, on an order if the module had since been switched off. It is now erased either way
- Submissions counted towards the flood limit while the API had their kind of check switched off, so visitors could be refused as a flood when it came back
- An IP lookup answer is matched to its address, not to its place in the list, so a short or reordered answer can't be given to the wrong visitor
- On sites with a persistent object cache, IP lookups made with an old API key were still used for a few minutes after the key changed
- The two warnings about a proxy hiding visitors' addresses pointed to the wrong menu. The trusted proxy is under SpamShield → Settings → Advanced

## [3.0.0] - 2026-11-29

The first public release. SpamShield replaces the older **Spam Shield** plugin (2.x), and works with the current SpamShield API (`/v3`), so its version numbers start at 3. The same code was published as 1.0.0 earlier the same day, which read as older than Spam Shield 2.19 on the Plugins screen; 3.0.0 replaces it.

### Added

- **Modules** for Contact Form 7, GenerateBlocks Forms, Fluent Forms, Ninja Forms, Kadence Blocks (the Advanced Form and Form blocks), Asgaros Forum, WordPress comments (WooCommerce product reviews included), account registration (the WordPress form, multisite sign-up and the WooCommerce My Account form) and the WooCommerce checkout. Each has its own switch and settings on the Modules tab, and stays idle until its plugin is installed
- **WooCommerce checkout protection**, off until switched on: a limit on failed orders from one address, and blocks on data centres for the classic checkout and PayPal Payments, the block checkout, and saving payment methods. Fails open, and never refuses a shop manager
- **The visitor's real address**, through Cloudflare (recognised without setup) or a trusted proxy set on the Advanced tab. Forwarding headers are never believed on their own, and a notice says when every request seems to come from a private address
- **Site-wide rules:** a country allow or block list, a script restriction, a data-centre rule, and flood limits, counted and checked in one locked step so a burst of simultaneous requests can't all get through
- **Activity:** every check, with what was sent and why it was refused, under SpamShield → Activity; Blocked, Uncertain, Allowed and Flood views, search, and "Reply by email" for a message blocked by mistake. Kept 30 days by default
- **A direct-email offer** on refused messages, so a real person caught by mistake can still get in touch
- **A Dashboard widget**, a privacy-policy suggestion, and the API key in `wp-config.php` (`SPAMSHIELD_API_KEY`) or on the General tab, with a connection test
- **Moving from the older plugin:** SpamShield stays paused while it is active, then copies the settings it shares, once, leaving the older plugin's own untouched so switching back works
- **Updates from GitHub releases**, with `spamshield_updater_enabled` to switch them off
- **On the Plugins screen**, a note under the older Spam Shield's row says SpamShield replaces it (and that SpamShield is paused while it is active), and SpamShield's own row says "Replaces Spam Shield 2.x"
- **Developer documentation** in `docs/developers/`: the public hooks, filters and functions (fixed from 3.0.0) and the module API (provisional until 3.1)

### Development releases

0.1.0 to 0.11.0 (2026-10-29 to 2026-11-29) were development builds, not distributed beyond a few test sites. Their changes are summarised in 3.0.0 above.
