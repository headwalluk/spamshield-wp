/**
 * SpamShield settings page: hide each row whose controlling setting is off, and offer the
 * wp-config.php line for an API key while it is being entered.
 *
 * A checkbox is on when ticked; a radio group or select is on unless its value is "off". A
 * controller in a hidden row counts as off, so chains (module switch, then an option, then its
 * details) collapse together. Rows are synced in page order, controllers first.
 * Hidden rows are still submitted, so their values are kept.
 *
 * @package SpamShield_WP
 * @since 0.3.0
 */

( function () {
	'use strict';

	const dependentRows = Array.from( document.querySelectorAll( '[data-spamshield-depends-on]' ) );

	const getControllingInputs = function ( dependentRow ) {
		const controllingName = dependentRow.getAttribute( 'data-spamshield-depends-on' );

		return Array.from( document.querySelectorAll( '[name="' + CSS.escape( controllingName ) + '"]' ) );
	};

	const isControllerOn = function ( controllingInputs ) {
		let isOn = false;

		for ( const controllingInput of controllingInputs ) {
			const controllingRow = controllingInput.closest( 'tr' );

			if ( controllingRow && controllingRow.hidden ) {
				continue;
			}

			if ( 'checkbox' === controllingInput.type ) {
				isOn = isOn || controllingInput.checked;
			} else if ( 'radio' === controllingInput.type ) {
				isOn = isOn || ( controllingInput.checked && 'off' !== controllingInput.value );
			} else {
				isOn = isOn || 'off' !== controllingInput.value;
			}
		}

		return isOn;
	};

	const syncAllRows = function () {
		for ( const dependentRow of dependentRows ) {
			const controllingInputs = getControllingInputs( dependentRow );

			// A row whose controller isn't on this page stays visible.
			dependentRow.hidden = controllingInputs.length > 0 && ! isControllerOn( controllingInputs );
		}
	};

	for ( const dependentRow of dependentRows ) {
		for ( const controllingInput of getControllingInputs( dependentRow ) ) {
			controllingInput.addEventListener( 'change', syncAllRows );
		}
	}

	syncAllRows();
}() );

( function () {
	'use strict';

	const keyInput = document.querySelector( '[data-spamshield-api-key-pattern]' );
	const keyOffer = document.querySelector( '[data-spamshield-key-offer]' );

	if ( ! keyInput || ! keyOffer ) {
		return;
	}

	const keyPattern   = new RegExp( keyInput.getAttribute( 'data-spamshield-api-key-pattern' ) );
	const constantName = keyOffer.getAttribute( 'data-spamshield-key-offer' );
	const snippetCode  = keyOffer.querySelector( 'code' );
	const copyButton   = keyOffer.querySelector( '[data-spamshield-copy]' );
	const copyLabel    = copyButton.textContent;

	const syncKeyOffer = function () {
		const enteredKey = keyInput.value.trim();
		const isWholeKey = keyPattern.test( enteredKey );

		// The pattern allows only letters, digits and underscores, so the key needs no escaping.
		snippetCode.textContent = isWholeKey ? "define( '" + constantName + "', '" + enteredKey + "' );" : '';
		keyOffer.hidden         = ! isWholeKey;
		copyButton.textContent  = copyLabel;
	};

	const selectSnippet = function () {
		const snippetRange = document.createRange();

		snippetRange.selectNodeContents( snippetCode );
		window.getSelection().removeAllRanges();
		window.getSelection().addRange( snippetRange );
	};

	copyButton.addEventListener( 'click', function () {
		// The Clipboard API needs a secure context; without it, the line is selected for Ctrl+C.
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( snippetCode.textContent ).then(
				function () {
					copyButton.textContent = copyButton.getAttribute( 'data-spamshield-copied-label' );
				},
				function ( copyError ) {
					console.warn( 'SpamShield: copying to the clipboard failed; the line is selected instead.', copyError );
					selectSnippet();
				}
			);
		} else {
			selectSnippet();
		}
	} );

	keyInput.addEventListener( 'input', syncKeyOffer );
	syncKeyOffer();
}() );
