# Modules

Each module connects SpamShield to one plugin, or to one part of WordPress. They are on the
**SpamShield → Settings → Modules** tab. Every module is on by default except WooCommerce, and does
nothing until its plugin is installed.

Each module has one switch, such as **Check Contact Form 7 submissions**, and its own settings below
it. Under each name is its state: **Checking submissions**, **Switched off**, or **Paused while the
older Spam Shield plugin is active**. Modules whose plugin isn't installed are listed as **Not
detected on this site**.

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
| WPForms (Lite and Pro) | Payment forms |
| Gravity Forms | Forms with product fields |
| Forminator | Payment forms, polls and quizzes, saved drafts |
| Elementor Pro (the Form widget, and version 4's new form element) | |
| Beaver Builder (its Contact Form module, and the one in Ultimate Addons for Beaver Builder) | |
| Spectra (the Form block) | |

Messages are checked before any email is sent. Spam is refused and the visitor is told their message
wasn't sent. If SpamShield isn't sure, the message is delivered
[with a subject prefix](configuration.md#messages-spamshield-isnt-sure-about).

A form with no text in it, only choices such as tick boxes, has nothing to check, so it is let
through.

Each has the same settings:

| Setting | Default | What it does |
|---|---|---|
| Also refuse messages SpamShield is unsure about | Off | Refuses them like spam, instead of delivering them with a subject prefix. Some genuine messages will be lost, so leave it off unless the marked messages are nearly all spam |
| Offer a direct email when a message is refused | Off | Shows a "Send your message by email instead" button, which opens the visitor's own email program with their message filled in. Worth switching on if a lost enquiry matters to you. A spammer whose software runs scripts can read the address |
| Direct email address | Empty | Where that email goes. Empty uses the address the form sends to |
| Direct email subject | Empty | The suggested subject. Empty uses "Website enquiry" and your site's address |

Some plugins limit what the visitor can be shown:

- **Spectra**, **Ultimate Addons for Beaver Builder** and **Elementor 4's new form element** show
  their own error message when a message is refused, not SpamShield's, and can't show the
  direct-email button. Spectra has no direct-email settings for that reason
- **Forminator** can store spam instead of refusing it. If a form is set to do that, SpamShield's
  refusals are stored as spam in Forminator, no email is sent, and the visitor sees the form's
  usual thank-you message

GenerateBlocks Forms has one more, off by default: **Add the sender's details to notification emails**
puts the sender's IP address, country and SpamShield's verdict at the foot of the email you receive.

To keep one field out of the check, see
[Keeping a field out of the check](developers/hooks-and-filters.md#keeping-a-field-out-of-the-check).

## WordPress comments

**Check comments from visitors** covers comments and WooCommerce product reviews from visitors who
aren't logged in. Spam goes to
**Comments → Spam**. Comments SpamShield isn't sure about wait for your approval.

**Treat comments that fill in the website field as spam** is off by default. When it's on, a comment
with a website address goes straight to Spam and its sender is reported to SpamShield as a spammer.

## Asgaros Forum

**Check new topics, replies and edits** checks them before they are saved, so a refused post is never
published and sends no notifications. Moderators and administrators aren't checked.

| Setting | Default | What it does |
|---|---|---|
| Also refuse posts SpamShield is unsure about | Off | When off, they are published and listed as Uncertain in Activity |
| Limit how many topics one member can start in a short time | Off | For a forum where one account floods the board. Uses none of your quota, and doesn't count replies |
| Most new topics per member | 5 | Used when the limit is on. 0 switches it off |
| Within (minutes) | 60 | Used when the limit is on. 0 switches it off |

## Account registration

**Check new account sign-ups** checks the address of everyone who signs up through the WordPress
registration form, multisite sign-up or WooCommerce's My Account form. Only the address is sent to the API. Accounts created at the
WooCommerce checkout, or by a logged-in administrator, aren't checked.

| Setting | Default | What it does |
|---|---|---|
| Also refuse sign-ups from addresses that have sent spam recently | Off | When off, only addresses SpamShield is sure about are refused. Some real people share an address with a spammer |
| Apply the country rule to new accounts | Off | Uses the country rule on the Protection tab |
| Refuse new accounts from data centres (VPNs, proxies and hosting providers) | Off | Worth trying if you get many fake accounts. Real people on a VPN are asked to switch it off |

## WooCommerce checkout

Off until you tick **Protect the WooCommerce checkout**. It's aimed at card testing, where bots try
stolen cards on a real shop. Shop managers are never refused.

| Setting | Default | What it does |
|---|---|---|
| Refuse checkout after this many failed orders from one address | 5 | 0 switches the limit off |
| Within (minutes) | 20 | How far back failed orders are counted. 0 switches the limit off |
| Message for a refused checkout | Empty | Shown when the failed-order limit refuses a checkout. Empty uses the standard message |
| Refuse the classic checkout and PayPal payments from data centres | Off | The classic (shortcode) checkout, and PayPal Payments |
| Refuse the block checkout (Store API) from data centres | Off | The Checkout block |
| Refuse saving payment methods from data centres | Off | My Account's **Add payment method** page, and the Stripe and PayPal requests that check a card while saving it |

The recommended numbers suit most shops. Switch the data-centre settings on if you're being
card-tested: a real shopper on a VPN is asked to switch it off. The module's description says which
checkout your site uses.

Activity records the checkouts it refuses, not every order.
