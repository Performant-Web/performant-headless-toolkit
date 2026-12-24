// Adds the Generate button next to the secret field, and a Copy button under each example file.
// Without JavaScript the field still works by hand, and the example text can be selected by hand.
( () => {
	const labels = window.perfheadlessConnection || {};
	const field = document.getElementById( 'perfheadless-secret' );
	if ( field && window.crypto ) {
		const button = document.createElement( 'button' );
		button.type = 'button';
		button.className = 'button';
		button.textContent = labels.generate || 'Generate';
		button.addEventListener( 'click', () => {
			const bytes = new Uint8Array( 32 );
			window.crypto.getRandomValues( bytes );
			field.value = Array.from( bytes, ( b ) =>
				b.toString( 16 ).padStart( 2, '0' )
			).join( '' );
			field.type = 'text';
		} );
		field.insertAdjacentElement( 'afterend', button );
	}

	// Copies the text area's text; when the clipboard is missing or refuses (plain http), selects it instead.
	const addCopyButton = ( area ) => {
		const button = document.createElement( 'button' );
		button.type = 'button';
		button.className = 'button button-secondary';
		button.textContent = labels.copy || 'Copy';
		const select = () => {
			area.focus();
			area.select();
		};
		button.addEventListener( 'click', () => {
			if ( ! navigator.clipboard ) {
				select();
				return;
			}
			navigator.clipboard.writeText( area.value ).then( () => {
				button.textContent = labels.copied || 'Copied';
				window.setTimeout( () => {
					button.textContent = labels.copy || 'Copy';
				}, 2000 );
			}, select );
		} );
		area.insertAdjacentElement( 'afterend', button );
	};
	document
		.querySelectorAll(
			'textarea[id^="perfheadless-example-"], #perfheadless-diagnostics'
		)
		.forEach( addCopyButton );
} )();
