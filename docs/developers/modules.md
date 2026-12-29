# Writing a module

> **Fixed from 3.1.0.** The module API described here is the `Module` base class, `Submission`,
> `Verdict` and the registration action. Anything a module written for 3.1 relies on keeps
> working; new methods come with a default. If a breaking change is ever needed it raises
> `MODULE_API_VERSION`, and core then ignores a module written against a version it no longer
> supports, with a warning in the PHP error log, rather than running it half-working.

A **module** connects one plugin (a form plugin, a forum, a shop) to SpamShield's core. The
module knows its plugin's hooks and data; core does everything else: the API, the visitor's
address, settings, flood limits and the Activity log.

SpamShield ships its own modules in `modules/<id>/`. A plugin can also carry a module for
itself, a **bundled** module, and register it with SpamShield when both are installed. The
contract is the same for both.

## Registering a bundled module

```php
add_action(
	'spamshield_register_modules',
	function ( $registry ) {
		require_once __DIR__ . '/spamshield/class-acme-forms-spamshield-module.php';
		$registry->register( new Acme_Forms_SpamShield_Module( __DIR__ . '/spamshield' ) );
	}
);
```

- Require the module class **inside** the callback: it extends `SpamShield_WP\Module`, which
  doesn't exist when SpamShield isn't installed. If the action never fires, your plugin never
  touches SpamShield's classes
- Load order doesn't matter: add the action while your plugin loads; core fires it later on
  `plugins_loaded`
- Construct the module with its **own directory**, so asset URLs and paths resolve from your
  plugin

The registry then checks the module, in this order, and calls `register_hooks()` only when it
passes them all:

| Check | When it fails |
|---|---|
| Its module API version is supported | Ignored, with a warning in the PHP error log |
| Its id is valid (`[a-z0-9-]+`) and not taken | Ignored, with a warning; the first module with an id keeps it |
| Its plugin is available (`is_host_available()`) | Listed as not detected; no hooks |
| It is switched on in SpamShield's settings | Only its switch is shown; no hooks |
| Every API kind it sends is served by the API server | Stands down with a notice; your plugin works unprotected, never blocked |
| SpamShield isn't paused for the older plugin | No hooks for any module |

`register_clean_up_hooks()` is the exception: it is called whenever the module's plugin is
available, even while the module is switched off or SpamShield is paused. See
[Cleaning up stored data](#cleaning-up-stored-data).

## The module class

```php
class Acme_Forms_SpamShield_Module extends \SpamShield_WP\Module {

	public function get_id(): string {
		return 'acme-forms';
	}

	public function get_label(): string {
		return 'Acme Forms';
	}

	public function get_description(): string {
		return __( 'Checks every Acme Forms message before it is sent.', 'acme-forms' );
	}

	public function get_api_version(): int {
		return 1;
	}

	public function is_host_available(): bool {
		return class_exists( 'Acme_Forms' );
	}

	public function get_object_types(): array {
		return array( 'contact-message' );
	}

	public function register_hooks(): void {
		add_filter( 'acme_forms_validate', array( $this, 'check_message' ), 20, 2 );
	}

	public function check_message( mixed $errors, mixed $entry ): mixed {
		$verdict = $this->check(
			new \SpamShield_WP\Submission(
				object_type: 'contact-message',
				reference: sprintf( 'acme-%d-%s', (int) $entry['form_id'], wp_generate_password( 8, false ) ),
				author: array(
					'name'  => (string) $entry['name'],
					'email' => (string) $entry['email'],
				),
				content: array(
					'subject' => (string) $entry['subject'],
					'body'    => (string) $entry['message'],
				)
			)
		);

		if ( $verdict->is_spam() ) {
			$this->log_block( $verdict, array( 'form' => (int) $entry['form_id'] ) );
			$errors[] = __( 'Sorry, our spam filter stopped your message.', 'acme-forms' );
		}

		return $errors;
	}
}
```

### What a module declares

| Method | Returns |
|---|---|
| `get_id()` | A stable id: lower-case and hyphenated. It is part of every option key the module stores, so it never changes |
| `get_label()`, `get_description()` | For the settings page; translated |
| `get_enabled_label()` | The switch's label. Default "Check <label> submissions" |
| `get_api_version()` | The module API version it was written against: `1` |
| `is_host_available()` | Whether the plugin it connects is loaded |
| `get_object_types()` | The API kinds it sends: `contact-message`, `comment`, `forum-post` or `ip` |
| `is_enabled_by_default()` | True for message checks; false for anything that can refuse a sale or a sign-up |
| `get_option_schema()` | Its settings, below |
| `get_flood( Submission )` | The flood counter for a submission, or null to count nothing. Default: the kind's limit |
| `register_hooks()` | Adds its plugin's hooks. Called only when every check above passes |
| `register_clean_up_hooks()` | Adds the hooks that erase what it has stored. Called even while the module is off. Default: none |

### What core gives a module

| Method | Does |
|---|---|
| `check( Submission ): Verdict` | Runs the check: flood limit, API call, site rules, the `spamshield_verdict` filter, the Activity entry |
| `get_option( string $name ): mixed` | Reads one of its settings, typed and defaulted from the schema |
| `get_option_key( string $name ): string` | The stored key: `spamshield_<id with underscores>_<name>` |
| `get_path()`, `get_url()` | Paths and URLs inside the module's directory |
| `log( $level, $message )` | A log line tagged with the module id |
| `log_block( Verdict, array $extra )` | The standard block log line, and marks the Activity entry blocked |

A module never reads its settings with `get_option()`, never calls the API and never works out
the visitor's address itself.

A contact message with no text in its body, subject or fields (a form of only choices, say) isn't
sent to the API: `check()` returns an unchecked verdict with the reason `no-text`, and the message
goes through.

### Cleaning up stored data

If a module stores anything about a visitor with its plugin's data, a request to erase that person's
data has to work whether or not the module is still switched on. Add those hooks in
`register_clean_up_hooks()`, and nothing else: it must not check, refuse or change a submission.

```php
public function register_clean_up_hooks(): void {
	add_action( 'acme_forms_erase_entry', array( $this, 'erase_stored_address' ) );
}
```

## Settings

Core renders, saves, sanitises and defaults a module's settings from its schema:

```php
public function get_option_schema(): array {
	return array(
		'reject_neutral' => array(
			'type'    => 'bool',
			'default' => false,
			'label'   => __( 'Also refuse messages SpamShield is unsure about', 'acme-forms' ),
		),
		'max_per_hour'   => array(
			'type'       => 'int',
			'default'    => 5,
			'min'        => 0,
			'max'        => 100,
			'label'      => __( 'Most messages per hour', 'acme-forms' ),
			'depends_on' => 'reject_neutral',
		),
	);
}
```

Types: `bool`, `int` (with `min` and `max`), `string` (with `max_length`), `email`, `url`,
`enum` (with `choices`) and `text`. `depends_on` hides a setting until a `bool` it names is on.
A value refused on save keeps the stored one, and the page says why.

## Submissions and verdicts

`Submission`'s parts are the API request's: `author`, `content`, `fields`, `context` and
`signals`, for the kind. Put name, email, subject, URL and title in `author` and `content`,
never also in `fields`. Leave out a signal you can't measure rather than guessing it. Set
`signals.forceSpam` only on evidence your plugin controls, such as its own honeypot: it records
a spam event against the visitor's address in the shared database. The address defaults to the
one core resolved; pass one only when your plugin recorded a better one.

A `Verdict` is `ham`, `neutral`, `spam` or `none`. `none` means not checked, or the check failed:
treat it as ham. `is_spam()`, `is_neutral()` and `is_checked()` are the usual tests, and
`get_classification_id()` is the API's id for the check, worth storing with your plugin's own
record.

**Fail open.** Refuse only a `spam` verdict (and `neutral`, if your settings say so). A check
that couldn't run must never stop a real visitor.
