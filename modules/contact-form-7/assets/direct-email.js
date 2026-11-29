/**
 * SpamShield, Contact Form 7: offer a mailto: link when SpamShield refused a message.
 *
 * CF7 fires wpcf7submit on the form after every submission, with its REST response as
 * detail.apiResponse. The module adds spamshieldDirectEmail (address, subject, label) to that
 * response only when SpamShield refused the message. The visitor's textareas are copied into the
 * email body, so they don't have to type the message again.
 *
 * @package SpamShield_WP
 * @since 0.4.0
 */

( function () {
	'use strict';

	const BUTTON_CLASS = 'spamshield-direct-email';
	const BODY_MAX_CHARS = 1500;

	const getForm = function ( eventTarget ) {
		let form = null;

		if ( eventTarget instanceof HTMLFormElement ) {
			form = eventTarget;
		} else if ( eventTarget instanceof Element ) {
			form = eventTarget.querySelector( 'form' );
		}

		return form;
	};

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

	document.addEventListener( 'wpcf7submit', function ( event ) {
		const form = getForm( event.target );
		const apiResponse = event.detail && event.detail.apiResponse ? event.detail.apiResponse : null;
		const directEmail = apiResponse && 'spam' === apiResponse.status ? apiResponse.spamshieldDirectEmail : null;

		if ( ! form ) {
			return;
		}

		// A later submission that wasn't refused takes the offer away again.
		for ( const oldButton of form.querySelectorAll( '.' + BUTTON_CLASS ) ) {
			oldButton.remove();
		}

		if ( directEmail && directEmail.address ) {
			const button = document.createElement( 'button' );
			const responseOutput = form.querySelector( '.wpcf7-response-output' );

			button.type = 'button';
			button.className = BUTTON_CLASS + ' button';
			button.textContent = directEmail.label;
			button.addEventListener( 'click', function () {
				window.location.href = buildMailtoUrl( directEmail, form );
			} );

			if ( responseOutput ) {
				responseOutput.after( button );
			} else {
				form.append( button );
			}
		}
	} );
}() );
