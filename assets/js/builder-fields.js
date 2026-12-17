/**
 * Righe del pannello dei tipi di campo di Logicoo Form Quiz & Survey Metrics nel builder (M7a: Net Promoter Score).
 *
 * Usa solo `LFB.Fields.registerTypeRows()`, API pubblica del builder: il core disegna le righe, salva i valori nelle
 * proprietà del campo e li porta in esportazione e importazione. Righe ed etichette (già tradotte) arrivano dal PHP in
 * `LogicooFormMetricsFieldsData`. Se l'API manca, il pannello resta quello comune del core: nessun errore.
 */
( function () {
	'use strict';

	var data = window.LogicooFormMetricsFieldsData;
	var builder = window.LogicooFormBuilder;

	if ( ! data || ! data.types || ! builder || ! builder.Fields || 'function' !== typeof builder.Fields.registerTypeRows ) {
		return;
	}

	Object.keys( data.types ).forEach( function ( type ) {
		if ( Array.isArray( data.types[ type ] ) ) {
			builder.Fields.registerTypeRows( type, data.types[ type ] );
		}
	} );
} )();
