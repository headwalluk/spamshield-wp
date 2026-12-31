# SpamShield

[![Version](https://img.shields.io/github/v/release/headwalluk/spamshield-wp?label=version&color=blue)](https://github.com/headwalluk/spamshield-wp/releases/latest)
[![PHP](https://img.shields.io/badge/PHP-8.2+-purple.svg)](https://www.php.net/supported-versions.php)
[![WordPress](https://img.shields.io/badge/WordPress-6.9+-21759B.svg)](https://wordpress.org/download/releases/)
[![License](https://img.shields.io/badge/license-GPL--2.0+-green.svg)](https://www.gnu.org/licenses/gpl-2.0.html)

SpamShield protects WordPress forms, comments and account sign-ups from spam. It sends each
submission to the [SpamShield](https://spamshield.cloud/) API for a verdict, then acts on it in
the way that suits the plugin the submission came from: refusing a contact-form message, sending
a comment to the Spam list, or turning a sign-up away. If the API can't be reached, submissions
go through rather than real visitors being blocked.

It is built from a core, which holds the API connection, the visitor's real IP address and the
site-wide rules, and modules, each connecting core to one plugin. A module can ship with
SpamShield or inside the plugin it protects. It is for site owners who want spam checking without
a CAPTCHA, and replaces the older **Spam Shield** plugin.

## Documentation

### Site owners

- [Getting started](docs/getting-started.md): requirements, installing, the API key, moving from the older plugin, and what is sent to the API
- [Configuration](docs/configuration.md): every setting, its default, and messages marked "Please check"
- [Modules](docs/modules.md): what is checked in each plugin, and each one's settings
- [AI agents](docs/ai-agents.md): letting an AI agent set SpamShield up and test it
- [Troubleshooting](docs/troubleshooting.md): genuine messages refused, spam getting through, and connection problems
- [Hosting providers](docs/hosting-providers.md): constants, WP-CLI, updates and multisite, for running many sites

### Developers

- [How it works](docs/developers/how-it-works.md): the check, the visitor's address, and what is stored
- [Hooks, filters and functions](docs/developers/hooks-and-filters.md): the public PHP API, fixed from 3.0.0
- [Abilities API](docs/developers/abilities.md): the abilities offered to AI agents, with their inputs and outputs
- [Writing a module](docs/developers/modules.md): connecting another plugin to SpamShield
- [Changelog](CHANGELOG.md): every release
- [Security policy](SECURITY.md): how to report a vulnerability

## Licence

GPL v2 or later. See [LICENSE](LICENSE).
