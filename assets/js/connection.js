// Adds the Generate button next to the secret field. Without JavaScript the field still works by hand.
( () => {
	const field = document.getElementById( 'perfheadless-secret' );
	if ( ! field || ! window.crypto ) {
		return;
	}
	const button = document.createElement( 'button' );
	button.type = 'button';
	button.className = 'button';
	button.textContent =
		( window.perfheadlessConnection &&
			window.perfheadlessConnection.generate ) ||
		'Generate';
	button.addEventListener( 'click', () => {
		const bytes = new Uint8Array( 32 );
		window.crypto.getRandomValues( bytes );
		field.value = Array.from( bytes, ( b ) =>
			b.toString( 16 ).padStart( 2, '0' )
		).join( '' );
		field.type = 'text';
	} );
	field.insertAdjacentElement( 'afterend', button );
} )();
