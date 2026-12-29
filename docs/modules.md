# Modules

Each module connects SpamShield to one plugin, or to one part of WordPress. They are on the
**SpamShield → Settings → Modules** tab. Every module is on by default except WooCommerce, and does
nothing until its plugin is installed.

If SpamShield can't check something, because the API is down or the day's quota is used up, it is let
through.

## Form plugins

| Plugin | What isn't checked |
|---|---|
| Contact Form 7 | |
| GenerateBlocks Forms (GenerateBlocks Pro) | |
| Fluent Forms | Payment forms |
| Ninja Forms | Payment forms |
| Kadence Blocks (the Advanced Form and Form blocks) | |

Messages are checked before any email is sent. Spam is refused and the visitor is told their message
wasn't sent. If SpamShield isn't sure, the message is delivered
[with a subject prefix](configuration.md#messages-spamshield-isnt-sure-about).

Each has the same settings, all off by default:

- **Also refuse messages SpamShield is unsure about.** Some genuine messages will be lost
- **Offer a direct email when a message is refused.** Shows a button that opens the visitor's own
  email program with their message filled in, so a real person caught by mistake can still reach
  you. Set the address and subject, or leave them empty to use the form's own address and a standard
  subject. A spammer whose software runs scripts can read the address

GenerateBlocks Forms can also add the sender's IP address, country and SpamShield's verdict to the
foot of the email you receive.

To keep one field out of the check, see
[Keeping a field out of the check](developers/hooks-and-filters.md#keeping-a-field-out-of-the-check).

## WordPress comments

Checks comments and WooCommerce product reviews from visitors who aren't logged in. Spam goes to
**Comments → Spam**. Comments SpamShield isn't sure about wait for your approval.

**Treat comments that fill in the website field as spam** is off by default. When it's on, a comment
with a website address goes straight to Spam and its sender is reported to SpamShield as a spammer.

## Asgaros Forum

Checks new topics, replies and edits before they are saved, so a refused post is never published and
sends no notifications. Moderators and administrators aren't checked. Posts SpamShield isn't sure
about are published and listed as Uncertain in Activity, unless you choose to refuse them.

You can also limit how many topics one member starts in a short time: 5 in 60 minutes when you switch
it on.

## Account registration

Checks the address of everyone who signs up through the WordPress registration form, multisite
sign-up or WooCommerce's My Account form. Only the address is sent to the API. Accounts created at the
WooCommerce checkout, or by a logged-in administrator, aren't checked.

Three switches, all off by default: refuse addresses that have sent spam recently, apply the country
rule from the Protection tab, and refuse sign-ups from data centres.

## WooCommerce checkout

Off until you tick **Protect the WooCommerce checkout**. It's aimed at card testing, where bots try
stolen cards on a real shop. Shop managers are never refused.

- **Failed orders.** Once the module is on, an address with 5 failed orders in 20 minutes is refused
  at the checkout. You can change both numbers, or set either to 0 to switch the limit off
- **Data centres.** Three separate switches, all off: the classic checkout and PayPal Payments, the
  block checkout, and saving a payment method. The module's description says which checkout your site
  uses. A real shopper on a VPN is asked to switch it off

Activity records the checkouts it refuses, not every order.
