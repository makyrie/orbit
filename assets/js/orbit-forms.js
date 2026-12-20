/**
 * Orbit form handler.
 *
 * Intercepts forms with [data-orbit-api] and submits them to the REST API.
 * Also handles response buttons on activity detail pages and subscriber
 * management actions (approve/deny/remove).
 *
 * @package Orbit
 */
( function () {
	'use strict';

	var apiBase = orbitForms.restUrl;
	var nonce   = orbitForms.nonce;

	/**
	 * Last phone number successfully submitted in step 1 of the verify-phone
	 * flow. Cached so the "Resend code" button can re-POST without requiring
	 * the user to re-type the number.
	 */
	var lastSentPhone = '';

	/**
	 * Default request timeout in milliseconds. Long enough to cover slow
	 * third-party round trips (Twilio), short enough that a hung request
	 * doesn't lock the UI for the user.
	 */
	var DEFAULT_TIMEOUT_MS = 30000;

	/**
	 * Send a request to the Orbit REST API.
	 *
	 * @param {string} endpoint  - Relative to orbit/v1/.
	 * @param {string} method    - HTTP method.
	 * @param {Object} data      - Request body (sent as JSON).
	 * @param {number} timeoutMs - Optional override for the request timeout.
	 * @return {Promise}
	 */
	function apiRequest( endpoint, method, data, timeoutMs ) {
		var controller = new AbortController();
		var timer = setTimeout( function () { controller.abort(); }, timeoutMs || DEFAULT_TIMEOUT_MS );

		var options = {
			method: method,
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': nonce
			},
			credentials: 'same-origin',
			signal: controller.signal
		};

		if ( data && method !== 'GET' ) {
			options.body = JSON.stringify( data );
		}

		return fetch( apiBase + endpoint, options ).then( function ( response ) {
			return response.json().then( function ( body ) {
				if ( ! response.ok ) {
					var msg = ( body && body.message ) ? body.message : 'An error occurred.';
					var err = new Error( msg );
					err.data = ( body && body.data ) ? body.data : null;
					throw err;
				}
				return body;
			} );
		} ).catch( function ( err ) {
			// Translate AbortError into a clearer timeout message.
			if ( err && err.name === 'AbortError' ) {
				throw new Error( orbitForms.strings.timeout );
			}
			throw err;
		} ).finally( function () {
			clearTimeout( timer );
		} );
	}

	/**
	 * Show a status message near an element.
	 *
	 * @param {HTMLElement} el      - Element to show message near.
	 * @param {string}      message - Message text.
	 * @param {string}      type    - 'success' or 'error'.
	 */
	function showMessage( el, message, type ) {
		// Remove any existing message.
		var existing = el.parentNode.querySelector( '.orbit-message' );
		if ( existing ) {
			existing.remove();
		}

		var div = document.createElement( 'div' );
		div.className = 'orbit-message orbit-message-' + type;
		div.textContent = message;
		el.parentNode.insertBefore( div, el.nextSibling );

		// Scroll the message into view so the user sees it.
		div.scrollIntoView( { behavior: 'smooth', block: 'nearest' } );

		if ( type === 'success' ) {
			setTimeout( function () {
				if ( div.parentNode ) {
					div.style.transition = 'opacity 0.3s ease';
					div.style.opacity = '0';
					setTimeout( function () {
						if ( div.parentNode ) {
							div.remove();
						}
					}, 300 );
				}
			}, 8000 );
		}
	}

	/**
	 * Show an error message followed by an inline link.
	 *
	 * Builds the DOM nodes safely (textContent + setAttribute) so that
	 * server-supplied strings cannot inject markup. The href is validated
	 * via the URL constructor; if it parses, the link is rendered, else
	 * the helper falls back to a plain message.
	 *
	 * @param {HTMLElement} el       - Element to show the message near.
	 * @param {string}      message  - Message text.
	 * @param {string}      href     - URL the inline link should target.
	 * @param {string}      linkText - Visible link text.
	 */
	function showMessageWithLink( el, message, href, linkText ) {
		// Validate the href so we don't inject something unparseable.
		try {
			// eslint-disable-next-line no-new
			new URL( href, window.location.origin );
		} catch ( e ) {
			showMessage( el, message, 'error' );
			return;
		}

		// Remove any existing message.
		var existing = el.parentNode.querySelector( '.orbit-message' );
		if ( existing ) {
			existing.remove();
		}

		var div = document.createElement( 'div' );
		div.className = 'orbit-message orbit-message-error';

		var text = document.createTextNode( message + ' ' );
		div.appendChild( text );

		var link = document.createElement( 'a' );
		link.setAttribute( 'href', href );
		link.textContent = linkText;
		div.appendChild( link );

		el.parentNode.insertBefore( div, el.nextSibling );
		div.scrollIntoView( { behavior: 'smooth', block: 'nearest' } );
	}

	/**
	 * Collect form data as a plain object.
	 *
	 * @param {HTMLFormElement} form
	 * @return {Object}
	 */
	function collectFormData( form ) {
		var data     = {};
		var elements = form.elements;

		for ( var i = 0; i < elements.length; i++ ) {
			var el = elements[ i ];

			if ( ! el.name || el.disabled ) {
				continue;
			}

			if ( el.type === 'checkbox' ) {
				data[ el.name ] = el.checked ? el.value : '0';
			} else if ( el.type !== 'submit' && el.type !== 'button' ) {
				data[ el.name ] = el.value;
			}
		}

		return data;
	}

	/**
	 * Handle form submissions for [data-orbit-api] forms.
	 */
	document.addEventListener( 'submit', function ( e ) {
		var form = e.target;

		if ( ! form.hasAttribute( 'data-orbit-api' ) ) {
			return;
		}

		e.preventDefault();

		// Per-form in-flight guard. Set synchronously so a second submit
		// event in the same task queue (rapid Enter-key autorepeat or fast
		// double-click) sees the flag before its handler proceeds, even
		// before submitBtn.disabled takes effect. Critical for verify-phone
		// where each request triggers a billed Twilio SMS.
		if ( form.dataset.orbitInFlight === '1' ) {
			return;
		}
		form.dataset.orbitInFlight = '1';

		var endpoint  = form.getAttribute( 'data-orbit-api' );
		var method    = form.getAttribute( 'data-method' ) || 'POST';
		var data      = collectFormData( form );
		var submitBtn = form.querySelector( '[type="submit"]' );

		// Add profile_id from data attribute if present.
		var profileId = form.getAttribute( 'data-profile-id' );
		if ( profileId ) {
			data.profile_id = profileId;
		}

		if ( submitBtn ) {
			submitBtn.disabled = true;
		}

		apiRequest( endpoint, method, data )
			.then( function ( result ) {
				// Phone verification two-step flow.
				if ( endpoint === 'verify-phone' ) {
					var step = form.getAttribute( 'data-orbit-step' );

					if ( step === 'phone' ) {
						// Step 1 succeeded — code was sent. Reveal the code form.
						var section  = form.closest( '.orbit-phone-verification' );
						var codeForm = section ? section.querySelector( '[data-orbit-step="code"]' ) : null;
						var target   = section ? section.querySelector( '.orbit-code-target' ) : null;

						if ( data.phone ) {
							lastSentPhone = data.phone;
						}

						if ( target && data.phone ) {
							target.textContent = data.phone;
						}

						form.hidden = true;

						if ( codeForm ) {
							codeForm.hidden = false;
							var codeInput = codeForm.querySelector( 'input[name="code"]' );
							if ( codeInput ) {
								codeInput.focus();
							}
						}
						return;
					}

					if ( step === 'code' ) {
						// Step 2 succeeded — phone is verified. Reload to show verified state.
						window.location.reload();
						return;
					}
				}

				// Determine whether this success path is about to
				// navigate the user away. When it is, skip the
				// success message so it doesn't flash in the DOM
				// for a microsecond before the redirect fires —
				// it was never actually readable.
				var willRedirect = ( endpoint === 'activities' && method === 'POST' )
					|| ( endpoint === 'signup' )
					// Subscribe only navigates away when the server hands back a
					// destination. A pending request comes back with an empty
					// redirect_url — the profile is private until approval — so
					// we keep the requester here and show the "request is in"
					// message instead of bouncing them.
					|| ( endpoint === 'subscribe' && !! ( result && result.redirect_url ) )
					|| ( endpoint === 'profiles/me' );

				if ( ! willRedirect ) {
					// Prefer the server-provided message when present —
					// it's already context-specific ("Your subscription
					// request has been sent for approval." vs. a generic
					// "Saved.").
					var successMessage = ( result && result.message ) || orbitForms.strings.success;
					showMessage( form, successMessage, 'success' );
				}

				// Redirect on certain actions.
				if ( endpoint === 'activities' && method === 'POST' ) {
					if ( result && result.id ) {
						window.location.href = orbitForms.homeUrl + '/activity/' + result.id;
					} else {
						window.location.href = orbitForms.manageUrl;
					}
				} else if ( endpoint === 'signup' || endpoint === 'subscribe' ) {
					// Both endpoints carry a `redirect_url` in the
					// success body — signup points to /edit-profile/,
					// subscribe points to /dashboard/ (new account) or
					// the profile permalink (returning logged-in user).
					// Reject cross-origin destinations defensively:
					// the server already sanitizes with esc_url_raw, but
					// a misconfigured filter could in principle let one
					// through and we don't want a same-origin form to
					// navigate off-site.
					var nextUrl = result && result.redirect_url;
					if ( nextUrl ) {
						try {
							var parsed = new URL( nextUrl, window.location.href );
							if ( parsed.origin === window.location.origin ) {
								window.location.href = nextUrl;
								return;
							}
						} catch ( e ) {
							// Fall through to reload on parse error.
						}
						// Cross-origin or unparseable: reload rather than
						// navigate off-site.
						window.location.reload();
						return;
					}
					// No destination — a pending subscribe request. The success
					// message ("request is in") was already shown in place; leave
					// the requester on it rather than reloading into a fresh form.
					if ( endpoint === 'subscribe' ) {
						form.reset();
						return;
					}
					window.location.reload();
				} else if ( endpoint === 'profiles/me' ) {
					// Creating a profile (POST /profiles/me) hands the new
					// poster off to their dashboard via a `redirect_url` in
					// the success body — same contract as signup/subscribe.
					// The PATCH edit path (profiles/<id>) returns no
					// redirect_url and falls through to the in-place reload.
					var meNextUrl = result && result.redirect_url;
					if ( meNextUrl ) {
						try {
							var meParsed = new URL( meNextUrl, window.location.href );
							if ( meParsed.origin === window.location.origin ) {
								window.location.href = meNextUrl;
								return;
							}
						} catch ( e ) {
							// Fall through to reload on parse error.
						}
					}
					window.location.reload();
				}
			} )
			.catch( function ( err ) {
				// When the signup endpoint hands back a `login_url`
				// (e.g. 409 — email already exists), surface it as
				// an inline "Log in" link so the user has a clear
				// next step right in the error message rather than
				// having to hunt for the footer link.
				if ( endpoint === 'signup' && err && err.data && err.data.login_url ) {
					showMessageWithLink( form, err.message, err.data.login_url, orbitForms.strings.logIn );
					return;
				}
				showMessage( form, err.message, 'error' );
			} )
			.finally( function () {
				delete form.dataset.orbitInFlight;
				if ( submitBtn ) {
					submitBtn.disabled = false;
				}
			} );
	} );

	/**
	 * Handle response buttons (going/maybe) on activity detail pages.
	 */
	document.addEventListener( 'click', function ( e ) {
		var button = e.target.closest( '.orbit-response-buttons .orbit-btn' );

		if ( ! button ) {
			return;
		}

		var response       = button.getAttribute( 'data-response' );
		var container      = button.closest( '.orbit-response-buttons' );
		var activityId     = container.getAttribute( 'data-activity-id' );
		var subscriptionId = container.getAttribute( 'data-subscription-id' );
		var tokenInput     = container.querySelector( '.orbit-act-token' );

		if ( ! response || ! activityId ) {
			return;
		}

		// Disable all response buttons.
		var buttons = container.querySelectorAll( '.orbit-btn' );
		buttons.forEach( function ( btn ) {
			btn.disabled = true;
		} );

		// Retract = DELETE, otherwise POST.
		var request;

		if ( response === 'retract' ) {
			request = apiRequest( 'respond', 'DELETE', {
				activity_id: activityId,
				subscription_id: subscriptionId
			} );
		} else {
			var data = {
				activity_id: activityId,
				response: response
			};
			if ( tokenInput ) {
				data.action_token = tokenInput.value;
			}
			request = apiRequest( 'respond', 'POST', data );
		}

		request
			.then( function () {
				if ( response === 'retract' ) {
					// Reload to remove retract button and reset state.
					window.location.reload();
				} else {
					// Update active state.
					buttons.forEach( function ( btn ) {
						btn.classList.remove( 'orbit-btn-active' );
						if ( btn.hasAttribute( 'aria-pressed' ) ) { btn.setAttribute( 'aria-pressed', 'false' ); }
					} );
					button.classList.add( 'orbit-btn-active' );
						button.setAttribute( 'aria-pressed', 'true' );

					// Keep the RSVP status line in sync with the new choice.
					var statusLine = container.parentNode
						&& container.parentNode.querySelector( '.orbit-my-response, .orbit-rsvp-prompt' );
					if ( statusLine ) {
						statusLine.className = 'orbit-my-response orbit-my-response--' + response;
						statusLine.textContent = response === 'going'
							? orbitForms.strings.statusGoing
							: orbitForms.strings.statusMaybe;
					}

					// Show retract button if not already present.
					if ( ! container.querySelector( '.orbit-btn-retract' ) ) {
						var retractBtn = document.createElement( 'button' );
						retractBtn.className = 'orbit-btn orbit-btn-sm orbit-btn-retract';
						retractBtn.setAttribute( 'data-response', 'retract' );
						retractBtn.textContent = orbitForms.strings.retract;
						container.appendChild( retractBtn );
					}

					showMessage( container, orbitForms.strings.responseSaved, 'success' );
				}
			} )
			.catch( function ( err ) {
				showMessage( container, err.message, 'error' );
			} )
			.finally( function () {
				buttons.forEach( function ( btn ) {
					btn.disabled = false;
				} );
			} );
	} );

	/**
	 * Handle subscriber management actions (approve/deny/remove).
	 */
	document.addEventListener( 'click', function ( e ) {
		var button = e.target.closest( '[data-orbit-subscriber-action]' );

		if ( ! button ) {
			return;
		}

		var action = button.getAttribute( 'data-orbit-subscriber-action' );
		var id     = button.getAttribute( 'data-id' );

		if ( ! action || ! id ) {
			return;
		}

		button.disabled = true;

		apiRequest( 'subscribers/' + id, 'PATCH', { action: action } )
			.then( function () {
				// Reload to reflect updated state.
				window.location.reload();
			} )
			.catch( function ( err ) {
				showMessage( button, err.message, 'error' );
				button.disabled = false;
			} );
	} );

	/**
	 * Handle cancel activity button.
	 */
	document.addEventListener( 'click', function ( e ) {
		var button = e.target.closest( '[data-orbit-cancel]' );

		if ( ! button ) {
			return;
		}

		var activityId = button.getAttribute( 'data-orbit-cancel' );

		if ( ! activityId ) {
			return;
		}

		if ( ! window.confirm( orbitForms.strings.confirmCancel ) ) {
			return;
		}

		button.disabled = true;

		apiRequest( 'activities/' + activityId, 'DELETE', {} )
			.then( function () {
				window.location.href = orbitForms.manageUrl;
			} )
			.catch( function ( err ) {
				showMessage( button, err.message, 'error' );
				button.disabled = false;
			} );
	} );

	/**
	 * Handle "New link" (reroll share code) button on the edit-profile page.
	 * Mints a fresh /hi/<code> invite link, retiring the old one, and swaps
	 * the value shown in the readonly share-link input in place.
	 */
	document.addEventListener( 'click', function ( e ) {
		var button = e.target.closest( '[data-orbit-reroll-share-code]' );

		if ( ! button ) {
			return;
		}

		var id = button.getAttribute( 'data-orbit-reroll-share-code' );

		if ( ! id ) {
			return;
		}

		var confirmMsg = button.getAttribute( 'data-orbit-reroll-confirm' );
		if ( confirmMsg && ! window.confirm( confirmMsg ) ) {
			return;
		}

		button.disabled = true;

		apiRequest( 'profiles/' + id + '/reroll-share-code', 'POST', {} )
			.then( function ( result ) {
				var input = document.getElementById( 'orbit-share-link' );
				if ( input && result && result.share_url ) {
					input.value = result.share_url;
				}
				showMessage( button, ( result && result.message ) || 'Your share link was refreshed.', 'success' );
			} )
			.catch( function ( err ) {
				showMessage( button, err.message, 'error' );
			} )
			.finally( function () {
				button.disabled = false;
			} );
	} );

	/**
	 * Handle "Change phone number" / "Use a different number" buttons in
	 * the phone verification block — reveal the phone entry form, hide
	 * the verified display and the code form.
	 */
	document.addEventListener( 'click', function ( e ) {
		var button = e.target.closest( '[data-orbit-phone-change]' );

		if ( ! button ) {
			return;
		}

		var section = button.closest( '.orbit-phone-verification' );
		if ( ! section ) {
			return;
		}

		var phoneForm = section.querySelector( '[data-orbit-step="phone"]' );
		var codeForm  = section.querySelector( '[data-orbit-step="code"]' );
		var verified  = section.querySelector( '.orbit-phone-verified' );

		// Defensively re-enable submit buttons on both forms so a previously
		// disabled state (e.g. left over from an aborted submission) doesn't
		// strand the revealed form.
		[ phoneForm, codeForm ].forEach( function ( f ) {
			if ( ! f ) {
				return;
			}
			var btn = f.querySelector( '[type="submit"]' );
			if ( btn ) {
				btn.disabled = false;
			}
		} );

		// Clear any stale code input when toggling back to phone entry.
		if ( codeForm ) {
			var codeIn = codeForm.querySelector( 'input[name="code"]' );
			if ( codeIn ) {
				codeIn.value = '';
			}
		}

		if ( verified ) {
			verified.hidden = true;
		}
		if ( codeForm ) {
			codeForm.hidden = true;
		}
		if ( phoneForm ) {
			phoneForm.hidden = false;
			var input = phoneForm.querySelector( 'input[name="phone"]' );
			if ( input ) {
				input.focus();
			}
		}
	} );

	/**
	 * Handle "Resend code" button in the code form — re-POSTs to verify-phone
	 * with the previously-entered phone (cached when step 1 succeeded), so the
	 * user doesn't have to leave the code-form view to retry.
	 *
	 * Reuses the in-flight guard on the phone form, so a rapid double-click
	 * (or simultaneous Verify submit) cannot trigger a duplicate billed SMS.
	 */
	document.addEventListener( 'click', function ( e ) {
		var button = e.target.closest( '[data-orbit-phone-resend]' );

		if ( ! button ) {
			return;
		}

		var section = button.closest( '.orbit-phone-verification' );
		if ( ! section ) {
			return;
		}

		var phoneForm = section.querySelector( '[data-orbit-step="phone"]' );
		if ( ! phoneForm || ! lastSentPhone ) {
			return;
		}

		// Reuse the phone form's in-flight guard so resend can't overlap with
		// an in-flight phone submit (or another resend click).
		if ( phoneForm.dataset.orbitInFlight === '1' ) {
			return;
		}
		phoneForm.dataset.orbitInFlight = '1';

		button.disabled = true;

		apiRequest( 'verify-phone', 'POST', { phone: lastSentPhone } )
			.then( function () {
				showMessage( button, orbitForms.strings.success, 'success' );
			} )
			.catch( function ( err ) {
				showMessage( button, err.message, 'error' );
			} )
			.finally( function () {
				delete phoneForm.dataset.orbitInFlight;
				button.disabled = false;
			} );
	} );

	/**
	 * Handle unsubscribe button on profile pages.
	 */
	document.addEventListener( 'click', function ( e ) {
		var button = e.target.closest( '[data-orbit-unsubscribe]' );

		if ( ! button ) {
			return;
		}

		var subscriptionId = button.getAttribute( 'data-orbit-unsubscribe' );

		if ( ! subscriptionId ) {
			return;
		}

		if ( ! window.confirm( orbitForms.strings.confirmUnsubscribe ) ) {
			return;
		}

		button.disabled = true;

		apiRequest( 'subscriptions/' + subscriptionId, 'DELETE', {} )
			.then( function () {
				window.location.reload();
			} )
			.catch( function ( err ) {
				showMessage( button, err.message, 'error' );
				button.disabled = false;
			} );
	} );

	/**
	 * Tier-description swap on the New Activity form. Each <option> in the
	 * tier select carries a `data-tier-description` with the explanatory
	 * help text for that commitment level. Updating the matching <p> next
	 * to the select keeps the description honest about what the user just
	 * chose without reloading the page.
	 */
	document.addEventListener( 'change', function ( e ) {
		var select = e.target.closest( '[data-orbit-tier-select]' );
		if ( ! select ) {
			return;
		}

		var form = select.closest( 'form' );
		if ( ! form ) {
			return;
		}

		var help = form.querySelector( '[data-orbit-tier-description]' );
		if ( ! help ) {
			return;
		}

		var option = select.options[ select.selectedIndex ];
		var description = option ? option.getAttribute( 'data-tier-description' ) : '';
		help.textContent = description || '';
	} );

	/**
	 * Dashboard onboarding banner — dismiss button. POSTs to the user's
	 * dismiss endpoint to set the orbit_dashboard_banner_dismissed
	 * user_meta. Uses optimistic visual acknowledgement (aria-busy +
	 * faded opacity) but defers DOM removal until the POST resolves so
	 * a failed request can be surfaced and the banner restored. On
	 * success, keyboard focus is moved to a stable fallback target
	 * before the banner is removed so screen readers and keyboard
	 * users don't land on <body>.
	 */
	document.addEventListener( 'click', function ( e ) {
		var dismissBtn = e.target.closest( '[data-orbit-onboarding-dismiss]' );
		if ( ! dismissBtn ) {
			return;
		}

		var banner = dismissBtn.closest( '[data-orbit-onboarding-banner]' );
		if ( ! banner ) {
			return;
		}

		// Optimistic acknowledgement: keep the banner in the DOM but
		// mark it as dismissing so users see immediate feedback. The
		// element stays available for rollback if the POST fails.
		banner.classList.add( 'orbit-onboarding-banner--dismissing' );
		banner.setAttribute( 'aria-busy', 'true' );
		banner.style.opacity = '0.5';
		dismissBtn.disabled = true;

		// Clear any previous inline error from an earlier failed attempt.
		var prevError = banner.querySelector( '.orbit-onboarding-banner__error' );
		if ( prevError && prevError.parentNode ) {
			prevError.parentNode.removeChild( prevError );
		}

		apiRequest( 'me/dismiss-onboarding-banner', 'POST', {} ).then( function () {
			// Move focus to a stable target before removing the banner
			// so keyboard / screen-reader users don't land on <body>.
			// Preference order: theme-provided hook, then main heading,
			// then <main>, then #main, then body.
			var focusTarget = document.querySelector( '[data-orbit-banner-after]' );
			if ( ! focusTarget ) {
				focusTarget = document.querySelector( 'main h1' );
			}
			if ( ! focusTarget ) {
				focusTarget = document.querySelector( 'main' );
			}
			if ( ! focusTarget ) {
				focusTarget = document.getElementById( 'main' );
			}
			if ( ! focusTarget ) {
				focusTarget = document.body;
			}

			if ( focusTarget ) {
				// Shim tabindex if the target isn't natively focusable
				// so .focus() actually lands somewhere meaningful.
				if ( ! focusTarget.hasAttribute( 'tabindex' ) ) {
					focusTarget.setAttribute( 'tabindex', '-1' );
				}
				// rAF lets the browser settle the DOM mutation that
				// follows; focusing before removal keeps focus stable.
				window.requestAnimationFrame( function () {
					focusTarget.focus();
					if ( banner.parentNode ) {
						banner.parentNode.removeChild( banner );
					}
				} );
			} else if ( banner.parentNode ) {
				banner.parentNode.removeChild( banner );
			}
		} ).catch( function ( err ) {
			// Rollback optimistic state so the banner reappears intact.
			banner.classList.remove( 'orbit-onboarding-banner--dismissing' );
			banner.removeAttribute( 'aria-busy' );
			banner.style.opacity = '';
			dismissBtn.disabled = false;

			// Surface an inline error so the user knows the dismiss
			// didn't persist. Falls back to a literal English string
			// because orbitForms.strings doesn't currently expose a
			// dedicated banner-dismiss error.
			// TODO: i18n — add an `orbit_banner_dismiss_failed` entry
			// to wp_localize_script in orbit.php and prefer it here.
			var message = ( err && err.message )
				? err.message
				: "We couldn't save your preference — please try again.";

			var errorEl = document.createElement( 'span' );
			errorEl.className = 'orbit-onboarding-banner__error';
			errorEl.setAttribute( 'role', 'alert' );
			errorEl.textContent = message;
			banner.appendChild( errorEl );

			// Restore focus to the dismiss button so keyboard users
			// can retry without hunting for it.
			dismissBtn.focus();
		} );
	} );

	/**
	 * Phone number formatting helper. When a phone field loses focus, normalize
	 * its value toward E.164: keep an optional leading "+", then digits only —
	 * dropping spaces, dashes, parentheses, and stray characters. Pasting a
	 * prettily formatted number like "+1 (555) 123-4567" lands as
	 * "+15551234567". The country code is left to the user (the field's help
	 * text asks for it), so no digits are ever invented.
	 */
	document.addEventListener( 'focusout', function ( e ) {
		var input = e.target;
		if ( ! input || ! input.matches || ! input.matches( 'input[type="tel"]' ) ) {
			return;
		}

		var raw = input.value.trim();
		if ( ! raw ) {
			return;
		}

		var hasPlus = raw.charAt( 0 ) === '+';
		var digits  = raw.replace( /[^0-9]/g, '' );
		var normalized = digits ? ( hasPlus ? '+' : '' ) + digits : '';

		if ( normalized !== input.value ) {
			input.value = normalized;
		}
	} );

	/**
	 * Phone-input → SMS-consent gate. The SMS opt-in checkbox is
	 * disabled by default and becomes enabled only when the phone field
	 * has non-empty content. Server-side, if `consent_sms=1` arrives
	 * without a phone the handler rejects with a validation error — the
	 * UX gate here is just so users don't see (and check) a checkbox
	 * they can't act on.
	 */
	document.addEventListener( 'input', function ( e ) {
		var phoneInput = e.target.closest( '[data-orbit-phone-input]' );
		if ( ! phoneInput ) {
			return;
		}

		var form = phoneInput.closest( 'form' );
		if ( ! form ) {
			return;
		}

		var smsConsent = form.querySelector( '[data-orbit-sms-consent]' );
		if ( ! smsConsent ) {
			return;
		}

		var hasPhone = phoneInput.value.trim().length > 0;
		smsConsent.disabled = ! hasPhone;
		if ( ! hasPhone ) {
			smsConsent.checked = false;
		}
	} );

	/**
	 * Copy-to-clipboard button. Reads the target input via
	 * `data-orbit-copy-target` (an ID selector, e.g. `#orbit-share-link`),
	 * copies its value to the clipboard, and briefly swaps the button label
	 * to the confirmation text from `data-orbit-copy-confirm` before
	 * restoring it.
	 *
	 * Selector is validated as ID-only as defense-in-depth: even if a
	 * future XSS pathway let an attacker influence `data-orbit-copy-target`,
	 * resolution is restricted to `getElementById` and never falls through
	 * to arbitrary `querySelector` syntax.
	 */
	document.addEventListener( 'click', function ( e ) {
		var button = e.target.closest( '[data-orbit-copy-target]' );
		if ( ! button ) {
			return;
		}

		var selector = button.getAttribute( 'data-orbit-copy-target' );
		var warn     = function ( message ) {
			if ( window.console && console.warn ) {
				console.warn( '[orbit-copy] ' + message );
			}
		};

		if ( ! selector ) {
			warn( 'data-orbit-copy-target is missing or empty' );
			return;
		}

		// ID-only: `#` followed by [A-Za-z0-9_-]+. Anything else (class,
		// attribute, descendant combinator, etc.) is rejected.
		if ( ! /^#[A-Za-z0-9_-]+$/.test( selector ) ) {
			warn( 'data-orbit-copy-target must be an ID selector, got: ' + selector );
			return;
		}

		var target = document.getElementById( selector.slice( 1 ) );
		if ( ! target ) {
			warn( 'data-orbit-copy-target did not resolve: ' + selector );
			return;
		}

		// Only suppress the click once we've confirmed we'll act on it —
		// otherwise a misconfigured button silently swallows the click.
		e.preventDefault();

		var isTextField  = target instanceof HTMLInputElement || target instanceof HTMLTextAreaElement;
		var value        = isTextField ? target.value : target.textContent;
		var confirmLabel = button.getAttribute( 'data-orbit-copy-confirm' ) || 'Copied!';

		// Cache the original label on first interaction so the confirmation
		// text ("Copied!") can never be re-captured as the "default" if the
		// user clicks again during the confirmation window.
		if ( ! button._orbitCopyDefaultLabel ) {
			button._orbitCopyDefaultLabel = button.getAttribute( 'data-orbit-copy-label' ) || button.textContent;
		}
		var defaultLabel = button._orbitCopyDefaultLabel;

		var done = function () {
			button.textContent = confirmLabel;

			// Clear any pending reset from a previous click so the
			// confirmation is shown for the full window after this click,
			// not truncated by the earlier timer.
			if ( button._orbitCopyTimer ) {
				clearTimeout( button._orbitCopyTimer );
			}
			button._orbitCopyTimer = window.setTimeout( function () {
				button.textContent = defaultLabel;
				button._orbitCopyTimer = null;
			}, 1500 );
		};

		var fallback = function () {
			// `select()` only exists on input/textarea — calling it on a
			// <span>/<p> throws TypeError. The current call sites are both
			// inputs, so non-text-field targets are out of scope for the
			// legacy `execCommand` path; warn and bail.
			if ( ! isTextField ) {
				warn( 'clipboard API unavailable and target is not a text input; copy aborted' );
				return;
			}

			try {
				target.focus();
				target.select();
				document.execCommand( 'copy' );
				done();
			} catch ( err ) {
				/* Best effort. Leave the value selected so the user can
				 * still hit Cmd/Ctrl+C themselves. */
			}
		};

		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( value ).then( done ).catch( fallback );
		} else {
			fallback();
		}
	} );
	/**
	 * Live-update the "your personal link" preview as the slug is edited on
	 * the create-profile form (#66). The preview is server-rendered once from
	 * the display-name-derived slug; without this it stays wrong the moment a
	 * user customizes their handle.
	 */
	document.addEventListener( 'input', function ( e ) {
		if ( ! e.target || e.target.id !== 'orbit-slug' ) {
			return;
		}
		var preview = document.getElementById( 'orbit-slug-preview' );
		if ( ! preview ) {
			return;
		}
		// Approximate WordPress sanitize_title(): lowercase, collapse any run
		// of non-alphanumerics to a single hyphen, and trim leading/trailing.
		preview.textContent = e.target.value
			.toLowerCase()
			.replace( /[^a-z0-9]+/g, '-' )
			.replace( /^-+|-+$/g, '' );
	} );

	/**
	 * Event link import on the New Activity form.
	 *
	 * Reads a pasted event page through the event-import endpoint and fills
	 * only the form fields that are still empty when the answer arrives. It
	 * never submits the form: the poster reviews, picks a tier, and posts.
	 * Status text is built only from fixed localized strings, never from
	 * anything the fetched page said.
	 */

	/**
	 * Client timeout for an import. Longer than the server's 8-second fetch
	 * budget so a slow page comes back as a reason code, not a timeout.
	 */
	var IMPORT_TIMEOUT_MS = 12000;

	/**
	 * Prefill keys mapped to the New Activity field each one fills. The street
	 * address is never imported; the poster adds it, and Link carries the rest.
	 */
	var IMPORT_FIELDS = {
		title: 'orbit-title',
		date_time: 'orbit-date-time',
		location_name: 'orbit-location-name',
		description: 'orbit-description',
		url: 'orbit-url'
	};

	/** Reason codes mapped to the localized lead sentence for that outcome. */
	var IMPORT_REASON_STRINGS = {
		no_event_data: 'noEventData',
		blocked: 'blocked',
		login_required: 'loginRequired',
		fetch_failed: 'fetchFailed'
	};

	/**
	 * Show an import status message in the region's persistent live region.
	 *
	 * @param {HTMLElement} status - The role="status" element.
	 * @param {string}      text   - Message text.
	 * @param {string}      type   - pending, success, notice, or error.
	 */
	function setImportStatus( status, text, type ) {
		status.textContent = text;
		status.className = 'orbit-import__status orbit-import__status--' + type;
	}

	/**
	 * Fill empty fields from an import result and describe what happened.
	 *
	 * @param {HTMLFormElement} form    - The New Activity form.
	 * @param {Object}          result  - Endpoint response body.
	 * @param {Object}          strings - orbitForms.strings.import.
	 * @return {string} Status message.
	 */
	function applyImport( form, result, strings ) {
		if ( ! result || result.reason === 'invalid_url' ) {
			return strings.invalidUrl;
		}

		var prefill     = result.prefill || {};
		var notes       = result.notes || [];
		var timeMissing = notes.indexOf( 'time_not_provided' ) !== -1;
		var filled      = [];
		var kept        = [];
		var byHand      = [];
		var linkFilled  = false;
		var dateEmpty   = false;

		Object.keys( IMPORT_FIELDS ).forEach( function ( key ) {
			var field = form.querySelector( '#' + IMPORT_FIELDS[ key ] );
			if ( ! field ) {
				return;
			}

			var label   = strings.fields[ key ];
			var value   = typeof prefill[ key ] === 'string' ? prefill[ key ] : '';
			var current = field.value.trim();

			if ( value ) {
				// Re-checked now, not when Import was pressed: never overwrite typing.
				if ( current === '' ) {
					field.value = value;
					// A datetime-local input rejects malformed values by emptying itself.
					( field.value !== '' ? filled : byHand ).push( label );
					linkFilled = linkFilled || ( key === 'url' && field.value !== '' );
				} else if ( current !== value.trim() ) {
					kept.push( label );
				}
			} else if ( key !== 'url' && current === '' && ! ( key === 'date_time' && timeMissing ) ) {
				byHand.push( label );
			}

			if ( key === 'date_time' ) {
				dateEmpty = field.value === '';
			}
		} );

		var list  = function ( template, labels ) {
			return template.replace( '%s', labels.join( ', ' ) );
		};
		var parts = [];

		if ( result.reason !== 'ok' ) {
			parts.push( strings[ IMPORT_REASON_STRINGS[ result.reason ] || 'fetchFailed' ] );
		}
		if ( filled.length ) {
			parts.push( list( strings.filled, filled ) );
		}
		if ( kept.length ) {
			parts.push( list( strings.kept, kept ) );
			if ( ! filled.length ) {
				parts.push( strings.nothingChanged );
			}
		}
		if ( linkFilled && notes.indexOf( 'link_query_removed' ) !== -1 ) {
			parts.push( strings.linkCleaned );
		}
		if ( timeMissing && dateEmpty ) {
			parts.push( strings.timeMissing );
		}
		if ( byHand.length ) {
			parts.push( list( strings.fillByHand, byHand ) );
		}
		if ( filled.length ) {
			parts.push( strings.review );
		}

		return parts.join( ' ' );
	}

	/**
	 * Run one import for an import region.
	 *
	 * @param {HTMLElement} region - The [data-orbit-import] element.
	 */
	function runImport( region ) {
		// Own in-flight guard, separate from the form's submit guard.
		if ( region.dataset.orbitInFlight === '1' ) {
			return;
		}

		var form    = region.closest( 'form' );
		var input   = region.querySelector( '#orbit-import-url' );
		var button  = region.querySelector( '[data-orbit-import-button]' );
		var status  = region.querySelector( '[data-orbit-import-status]' );
		var strings = orbitForms.strings.import;

		if ( ! form || ! input || ! button || ! status ) {
			return;
		}

		var url = input.value.trim();
		if ( url === '' ) {
			setImportStatus( status, strings.empty, 'error' );
			input.focus();
			return;
		}

		region.dataset.orbitInFlight = '1';
		button.disabled = true;
		setImportStatus( status, strings.reading, 'pending' );

		apiRequest( 'event-import', 'POST', { url: url }, IMPORT_TIMEOUT_MS )
			.then( function ( result ) {
				var type = 'notice';
				if ( result && result.reason === 'ok' ) {
					type = 'success';
				} else if ( ! result || result.reason === 'invalid_url' ) {
					type = 'error';
				}
				setImportStatus( status, applyImport( form, result, strings ), type );
			} )
			.catch( function ( err ) {
				var limited = err && err.data && err.data.status === 429;
				setImportStatus( status, limited ? strings.rateLimited : strings.failed, 'error' );
			} )
			.finally( function () {
				delete region.dataset.orbitInFlight;
				button.disabled = false;
			} );
	}

	/**
	 * Run the import for the region containing an element, in place of the
	 * event's default action.
	 *
	 * @param {Event}       e  - Click or keydown event.
	 * @param {HTMLElement} el - Element inside an import region.
	 */
	function importFrom( e, el ) {
		e.preventDefault();
		var region = el.closest( '[data-orbit-import]' );
		if ( region ) {
			runImport( region );
		}
	}

	document.addEventListener( 'click', function ( e ) {
		var button = e.target && e.target.closest ? e.target.closest( '[data-orbit-import-button]' ) : null;
		if ( button ) {
			importFrom( e, button );
		}
	} );

	// Enter (including a phone keyboard's Go key) in the import field imports
	// instead of submitting the New Activity form.
	document.addEventListener( 'keydown', function ( e ) {
		if ( e.key === 'Enter' && ! e.isComposing && e.target && e.target.id === 'orbit-import-url' ) {
			importFrom( e, e.target );
		}
	} );
} )();
