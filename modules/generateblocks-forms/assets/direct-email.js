/**
 * SpamShield, GenerateBlocks Forms: offer a mailto: link when SpamShield refused a message.
 *
 * GenerateBlocks' form script fires gb-form:error on the form, with the REST payload as
 * detail.response, and gb-form:success after a message is sent. The module adds
 * spamshieldDirectEmail (address, subject, label) to the payload only when SpamShield refused
 * the message. The visitor's textareas are copied into the email body.
 *
 * @package SpamShield_WP
 * @since 0.4.0
 */

( function () {
	'use strict';

	const BUTTON_CLASS = 'spamshield-direct-email';
	const BODY_MAX_CHARS = 1500;

	const buildMailtoUrl = function ( directEmail, form ) {
		const messageParts = Array.from( form.querySelectorAll( 'textarea' ) )
			.map( ( textarea ) => textarea.value.trim() )
			.filter( ( messagePart ) => '' !== messagePart );
		const messageBody = messageParts.join( '\n\n' ).slice( 0, BODY_MAX_CHARS );

		let mailtoUrl = 'mailto:' + encodeURIComponent( directEmail.address ) + '?subject=' + encodeURIComponent( directEmail.subject );

		if ( '' !== messageBody ) {
			mailtoUrl += '&body=' + encodeURIComponent( messageBody );
		}

		return mailtoUrl;
	};

	const removeButtons = function ( form ) {
		for ( const oldButton of form.querySelectorAll( '.' + BUTTON_CLASS ) ) {
			oldButton.remove();
		}
	};

	document.addEventListener( 'gb-form:success', function ( event ) {
		if ( event.target instanceof HTMLFormElement ) {
			removeButtons( event.target );
		}
	} );

	document.addEventListener( 'gb-form:error', function ( event ) {
		const form = event.target instanceof HTMLFormElement ? event.target : null;
		const response = event.detail && event.detail.response ? event.detail.response : null;
		const directEmail = response ? response.spamshieldDirectEmail : null;

		if ( ! form ) {
			return;
		}

		removeButtons( form );

		if ( directEmail && directEmail.address ) {
			const button = document.createElement( 'button' );
			const messageBox = form.querySelector( '.gb-form-message' );

			button.type = 'button';
			button.className = BUTTON_CLASS + ' button';
			button.textContent = directEmail.label;
			button.addEventListener( 'click', function () {
				window.location.href = buildMailtoUrl( directEmail, form );
			} );

			if ( messageBox ) {
				messageBox.after( button );
			} else {
				form.append( button );
			}
		}
	} );
}() );
