/**
 * Comodità del report di Logicoo Form Quiz & Survey Metrics. La pagina funziona anche senza: le date dell'intervallo
 * restano visibili e la stampa passa dal browser.
 */
( function () {
	'use strict';

	var form = document.querySelector( '.lfqsm-controls' );
	if ( ! form ) {
		return;
	}

	var period = form.querySelector( '#lfqsm-period' );
	var custom = form.querySelector( '.lfqsm-custom' );
	var compare = form.querySelector( '#lfqsm-compare' );
	var print = form.querySelector( '.lfqsm-print' );

	// Date solo con "Custom range" (nascoste anche agli screen reader, campi disattivati: non finiscono nell'indirizzo).
	function sync() {
		var isCustom = 'custom' === period.value;
		custom.hidden = ! isCustom;
		custom.disabled = ! isCustom;
		compare.disabled = 'all' === period.value;
		if ( compare.disabled ) {
			compare.checked = false;
		}
	}

	if ( period && custom && compare ) {
		period.addEventListener( 'change', sync );
		sync();
	}

	if ( print ) {
		print.hidden = false;
		print.addEventListener( 'click', function () {
			window.print();
		} );
	}
}() );
