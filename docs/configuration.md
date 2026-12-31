# Configuration

Settings are under **SpamShield → Settings**, on four tabs: General, Protection, Modules and
Advanced. The defaults suit most sites. The one thing SpamShield can't work without is an API key.

Settings for a single plugin, on the **Modules** tab, are covered in [Modules](modules.md).

**Worth looking at:** the country and alphabet rules, if you only expect enquiries from certain
places, and the direct-email offer in your form plugin's module.

**Best left alone unless you have a reason:** API server, both proxy settings, **Block messages sent
from data centres**, and **Also refuse messages SpamShield is unsure about**. The last two stop some
genuine messages.

## General

| Setting | Default | What it does |
|---|---|---|
| API key | Empty | The `ss_` key from your SpamShield account. `SPAMSHIELD_API_KEY` in `wp-config.php` overrides it |
| API server | Empty | Leave empty to use the SpamShield service. A hosting provider running its own server gives you its address. `SPAMSHIELD_API_BASE_URL` in `wp-config.php` overrides it |
| Show the SpamShield summary on the Dashboard | On | A summary of recent activity, for everyone who can see these settings |

The tab also shows the connection's status: the server and key in use, the last successful call, the
last failure and why, and the API calls left when last checked. **Test connection** checks the key now.

## Protection

These apply to every module that checks messages, comments or forum posts. The country, alphabet and
data-centre rules are off until you choose them.

| Setting | Default | What it does |
|---|---|---|
| Country rule | No country rule | **Block messages from these countries**, or **Only accept messages from these countries**. For a business that only serves certain countries. If a visitor's country can't be found, the rule doesn't apply |
| Countries | Empty | Two-letter codes separated by commas, such as `GB, IE, FR`. With none listed, the rule is off |
| Alphabet rule | Accept any alphabet | **Refuse messages written mostly in other alphabets** (anything but Latin), or **Refuse messages written mostly in Cyrillic**. A message counts once a fifth of its letters are in another alphabet, so a foreign name is fine |
| Block messages sent from data centres | Off | Refuses messages from hosting providers, VPNs and proxies. Some real people use these, including anyone on Apple's iCloud Private Relay, so expect to lose some genuine messages |
| Subject prefix | `[Please check]` | Goes at the start of the email subject when SpamShield isn't sure about a message. See below |

Account sign-ups and the WooCommerce checkout have their own switches for the country and
data-centre rules, on the Modules tab.

### Messages SpamShield isn't sure about

SpamShield gives each message one of three verdicts: genuine, spam, or not sure. A contact-form
message in the last group is still delivered, with `[Please check]` at the start of its subject:

```
[Please check] Website enquiry
```

It may well be genuine. An ordinary enquiry can open with a phrase that is also common in spam. Read
it before you reply or click any links, and don't delete it unread. Its Activity entry says what
counted against it.

You can change the prefix, or empty it to mark nothing. It's only added to the email your site
receives, never to a confirmation sent to the visitor. If a form sends one email to you and the
visitor together, that email isn't marked: send the visitor a separate one if you want the prefix.

If you'd rather not receive these messages at all, a form plugin's module can refuse them, but you
will lose some genuine enquiries.

## Advanced

| Setting | Default | What it does |
|---|---|---|
| Proxy header | Empty | The header your proxy or load balancer puts the visitor's address in, usually `X-Forwarded-For`. Leave empty if there is no proxy. Cloudflare is recognised without it |
| Proxy addresses | Empty | The addresses your proxies connect from, one per line, as single addresses or ranges. The header is believed only from these |
| Keep activity for (days) | 30 (1 to 365) | How long Activity entries are kept. Only the newest 10,000 are kept, whatever their age |
| Let AI agents set up SpamShield | On | Lets an AI agent connected as an administrator read, change and test these settings, and count the messages blocked and allowed. It never sees the messages or the API key. See [AI agents](ai-agents.md) |
| Delete all SpamShield data when the plugin is deleted | Off | Settings and Activity are kept when you delete the plugin, unless this is ticked |

## Flood limits

SpamShield refuses repeated submissions from one address without using an API call. The limits have
no setting, but a developer can change them with the
[`spamshield_flood`](developers/hooks-and-filters.md#checks-and-verdicts) filter.

- Contact messages: 5 in 15 minutes
- Comments: 5 in 15 minutes
- Forum posts: 10 in 15 minutes
- Account sign-ups: 3 in an hour
