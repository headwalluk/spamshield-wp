# AI agents

An AI agent that works on your site can set SpamShield up for you: check that it's working, choose
settings to suit the site, switch modules on and off, and test the result. It can also tell you how much
spam has arrived lately. It does this through the WordPress Abilities API, over the REST API or MCP.

## Connecting an agent

The agent connects as a WordPress user, usually with an
[Application Password](https://make.wordpress.org/core/2020/11/05/application-passwords-integration-guide/).
Only users who can manage options (administrators, on a standard site) can use SpamShield's
abilities, the same people who can open its settings.

For MCP, install the [WordPress MCP Adapter](https://github.com/WordPress/mcp-adapter) plugin. Its
default server offers SpamShield's abilities to a connected agent.

## What an agent can do

| Ask | Ability |
|---|---|
| Is SpamShield working? Which of my forms does it check? | `get-status` |
| How is it set up? What could be changed? | `get-settings` |
| Only accept messages from the UK and Ireland. Switch the comments module off | `update-settings` |
| Use this API key | `set-api-key` |
| Does the key work? How much of the quota is left? | `test-connection` |
| What would happen to a message like this? | `test-message` |
| How much spam was blocked today? Was there a spike this week? | `get-activity-summary` |

Every name starts with `spamshield/`. The full reference is
[Abilities API](developers/abilities.md).

`test-message` uses one call of your daily quota. It checks the wording, not your form: to test a
form, send a message through it.

`get-activity-summary` returns only how many messages were blocked, uncertain, allowed or refused for
flooding each day. With the counts come links to the Activity screen. The agent can pass these on, and
you sign in to WordPress to see the messages.

## What an agent can't do

These abilities never:

- **Show a message**, or anything else your visitors have sent, or who sent it. Those can be private.
  An agent gets only daily counts
- **Return the API key.** An agent sees only its first and last characters
- **Change the API server.** Everything your visitors send goes there, so only a person can change it
- **Change "Delete all SpamShield data when the plugin is deleted"**, or the switch below

This limits SpamShield's abilities, not the agent. An agent connected as an administrator may have
other tools that reach further.

## Before you give an agent the API key

A key you type into a conversation is seen by the company that runs the AI, and may be kept in its
history. To avoid that, add the key yourself, on the General tab or in `wp-config.php`. The agent can
do the rest without it.

## Switching it off

Untick **Let AI agents set up SpamShield**, under **SpamShield → Settings → Advanced**. The abilities
are then not registered at all.

To switch them off in code, whatever the setting says, add this to a must-use plugin:

```php
add_filter( 'spamshield_abilities_enabled', '__return_false' );
```
