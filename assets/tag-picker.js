( function () {
	// Delegated, because menu items are added to the page after it loads.
	document.addEventListener( 'input', function ( event ) {
		var search = event.target;

		if ( ! search.classList || ! search.classList.contains( 'switchyard-tags-search' ) ) {
			return;
		}

		var box = search.closest( '.switchyard-tags' );
		var term = search.value.trim().toLocaleLowerCase();
		var shown = 0;

		box.querySelectorAll( 'li' ).forEach( function ( item ) {
			item.hidden = item.textContent.toLocaleLowerCase().indexOf( term ) === -1;
			shown += item.hidden ? 0 : 1;
		} );

		box.querySelector( '.switchyard-tags-none' ).hidden = shown > 0;
	} );

	document.addEventListener( 'keydown', function ( event ) {
		if ( 'Enter' === event.key && event.target.classList && event.target.classList.contains( 'switchyard-tags-search' ) ) {
			event.preventDefault();
		}
	} );
}() );
