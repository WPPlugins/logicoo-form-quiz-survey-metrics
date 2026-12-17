/**
 * Riquadro "Quiz & survey metrics" nella modifica del form (Logicoo Form Quiz & Survey Metrics, M5a).
 *
 * Regola di lead (D9) con l'editor delle condizioni del core (`LogicooFormConditionsEditor`, QC-026), consegnata al core
 * con `LFB.Features.setConfig()` (QC-022) e salvata con il form; il server la ripulisce (`LeadRule::sanitize_config()`).
 * Bersagli: campi della struttura attuale (`LFB.getStructure()`, QC-023, anche non ancora salvati) e risultati degli
 * addon dei bersagli predefiniti dell'editor. Proposta guidata "Email is not empty" col primo campo Email.
 */
( function ( LFB, Conditions, data ) {
	'use strict';

	// Il builder del core carica la struttura a `DOMContentLoaded` (prima è vuota) da uno script che può arrivare dopo
	// questo: il riquadro parte dopo tutti i gestori di quell'evento.
	function later() {
		window.setTimeout( start, 0 );
	}
	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', later );
	} else {
		later();
	}

	function start() {
		var root = document.querySelector( '[data-lfqsm-panel]' );
		if ( ! root || ! data ) {
			return;
		}

		var i18n = data.i18n || {};
		var slug = data.feature;

		if ( ! LFB || ! LFB.Features ) {
			root.innerHTML = '<p>' + esc( i18n.noScript ) + '</p>';
			return;
		}

		function esc( text ) {
			var div = document.createElement( 'div' );
			div.textContent = null === text || undefined === text ? '' : String( text );
			return div.innerHTML;
		}

		function format( text, value ) {
			return String( text || '' ).replace( '%s', value );
		}

		// Campi della struttura attuale (figli dei gruppi esclusi: le condizioni del core valgono sui campi di primo livello).
		var SKIP = [ 'html', 'section' ];

		function structureFields() {
			var structure = 'function' === typeof LFB.getStructure ? LFB.getStructure() : null;
			var list = [];

			( structure && Array.isArray( structure.pages ) ? structure.pages : [] ).forEach( function ( page ) {
				( Array.isArray( page.fields ) ? page.fields : [] ).forEach( function ( field ) {
					if ( field && field.id && -1 === SKIP.indexOf( field.type ) ) {
						list.push( { id: String( field.id ), label: String( field.label || field.id ), type: String( field.type || '' ) } );
					}
				} );
			} );

			return list;
		}

		// Bersagli: campi della struttura, poi i risultati degli addon dei bersagli predefiniti dell'editor.
		function targets( fields ) {
			var base = ( window.LogicooFormConditionsEditorData && window.LogicooFormConditionsEditorData.targets ) || [];
			var list = fields.map( function ( field ) {
				return { id: field.id, label: field.label };
			} );

			base.forEach( function ( target ) {
				if ( target && 0 === String( target.id ).indexOf( 'addon:' ) ) {
					list.push( target );
				}
			} );

			return list;
		}

		function config() {
			var saved = LFB.Features.getConfig( slug );
			return saved && 'object' === typeof saved ? saved : {};
		}

		function currentRule() {
			var lead = config().lead;
			return lead && Array.isArray( lead.conditions ) ? lead : ( data.lead || { logic: 'and', conditions: [] } );
		}

		function save( rule ) {
			var next = Object.assign( {}, config(), { lead: rule, questions: currentSettings() } );
			LFB.Features.setConfig( slug, next );
			paintSuggestion();
			paintLimit( rule );
		}

		root.innerHTML =
			'<p class="lfqsm-panel__off" data-role="off">' + esc( i18n.off ) + '</p>' +
			'<div data-role="editor" hidden>' +
				'<h3 class="lfqsm-panel__title">' + esc( i18n.leadTitle ) + '</h3>' +
				'<p class="description">' + esc( i18n.leadIntro ) + '</p>' +
				'<p class="description">' + esc( i18n.leadRecalc ) + '</p>' +
				'<p data-role="suggest-row" hidden><button type="button" class="button" data-role="suggest"></button></p>' +
				'<div class="lfqsm-panel__conditions" data-role="conditions"></div>' +
				'<p class="description" data-role="limit" hidden>' + esc( i18n.limit ) + '</p>' +
				'<div data-role="questions"></div>' +
				( data.reportUrl ? '<p><a href="' + esc( data.reportUrl ) + '">' + esc( i18n.report ) + '</a></p>' : '' ) +
			'</div>';

		var fields = structureFields();
		var box = root.querySelector( '[data-role="conditions"]' );
		var editor = null;

		if ( Conditions && 'function' === typeof Conditions.mount ) {
			editor = Conditions.mount( box, currentRule(), {
				name: 'lfqsm-lead-logic',
				targets: targets( fields ),
				i18n: { conditionsTitle: i18n.conditionsTitle, noConditions: i18n.noConditions },
				onChange: save
			} );
		} else {
			box.innerHTML = '<div class="notice notice-error inline"><p>' + esc( i18n.noEditor ) + '</p></div>';
		}

		function emailField() {
			for ( var i = 0; i < fields.length; i++ ) {
				if ( 'email' === fields[ i ].type ) {
					return fields[ i ];
				}
			}
			return null;
		}

		// Proposta solo con la regola vuota e un campo Email nel form.
		function paintSuggestion() {
			var row = root.querySelector( '[data-role="suggest-row"]' );
			var email = emailField();
			var empty = ! editor || 0 === editor.get().conditions.length;

			row.hidden = ! ( editor && empty && email );
			if ( ! row.hidden ) {
				row.querySelector( '[data-role="suggest"]' ).textContent = format( i18n.suggest, email.label );
			}
		}

		function paintLimit( rule ) {
			root.querySelector( '[data-role="limit"]' ).hidden = ! rule || rule.conditions.length < data.max;
		}

		root.querySelector( '[data-role="suggest"]' ).addEventListener( 'click', function () {
			var email = emailField();
			if ( ! editor || ! email ) {
				return;
			}

			var rule = { logic: 'and', conditions: [ { target: email.id, type: 'any', val: '' } ] };
			editor.set( rule );
			save( rule );

			// Il pulsante sparisce: il fuoco va al primo controllo della regola appena creata.
			var first = box.querySelector( 'select, input, button' );
			if ( first ) {
				first.focus();
			}
		} );

		// Domande del report (M9a, QM-017, D6): "Hide from report" per ogni domanda, "Count every row" per i figli a
		// scelta dei gruppi ripetibili. Elenco dal form salvato (`BuilderPanel::questions()`); le impostazioni vanno nella
		// configurazione della funzione accanto alla regola, il server le ripulisce (`QuestionSettings::sanitize()`).
		function currentSettings() {
			var saved = config().questions;
			if ( saved && 'object' === typeof saved && ! Array.isArray( saved ) ) {
				return saved;
			}
			// Impostazioni vuote arrivano da `wp_localize_script()` come elenco vuoto.
			return data.settings && 'object' === typeof data.settings && ! Array.isArray( data.settings ) ? data.settings : {};
		}

		function setSetting( id, key, on ) {
			var settings = Object.assign( {}, currentSettings() );
			var item = Object.assign( {}, settings[ id ] || {} );

			if ( on ) {
				item[ key ] = true;
			} else {
				delete item[ key ];
			}

			if ( Object.keys( item ).length ) {
				settings[ id ] = item;
			} else {
				delete settings[ id ];
			}

			LFB.Features.setConfig( slug, Object.assign( {}, config(), { lead: currentRule(), questions: settings } ) );
		}

		function paintQuestions() {
			var box = root.querySelector( '[data-role="questions"]' );
			var list = Array.isArray( data.questions ) ? data.questions : [];
			var settings = currentSettings();
			var anyRows = list.some( function ( question ) {
				return question.rows;
			} );
			var html = '<h3 class="lfqsm-panel__title" id="lfqsm-questions-title">' + esc( i18n.questionsTitle ) + '</h3>';

			if ( ! list.length ) {
				box.innerHTML = html + '<p class="description">' + esc( i18n.noQuestions ) + ' ' + esc( i18n.questionsNew ) + '</p>';
				return;
			}

			html += '<p class="description">' + esc( i18n.questionsIntro ) + '</p>';
			if ( anyRows ) {
				html += '<p class="description">' + esc( i18n.rowsIntro ) + '</p>';
			}
			html += '<table class="widefat striped lfqsm-panel__questions" aria-labelledby="lfqsm-questions-title"><thead><tr>' +
				'<th scope="col">' + esc( i18n.colQuestion ) + '</th>' +
				'<th scope="col" id="lfqsm-col-hide">' + esc( i18n.colHide ) + '</th>' +
				( anyRows ? '<th scope="col" id="lfqsm-col-rows">' + esc( i18n.colRows ) + '</th>' : '' ) +
				'</tr></thead><tbody>';

			list.forEach( function ( question, index ) {
				var item = settings[ question.id ] || {};
				var rowId = 'lfqsm-q-' + index;

				html += '<tr><th scope="row" id="' + rowId + '">' + esc( question.label ) +
					( question.removed ? ' <span class="description">' + esc( i18n.removed ) + '</span>' : '' ) + '</th>' +
					'<td><input type="checkbox" data-id="' + esc( question.id ) + '" data-key="exclude" aria-labelledby="lfqsm-col-hide ' + rowId + '"' + ( item.exclude ? ' checked' : '' ) + '></td>' +
					( anyRows ? '<td>' + ( question.rows ? '<input type="checkbox" data-id="' + esc( question.id ) + '" data-key="rows" aria-labelledby="lfqsm-col-rows ' + rowId + '"' + ( item.rows ? ' checked' : '' ) + '>' : '' ) + '</td>' : '' ) +
					'</tr>';
			} );

			box.innerHTML = html + '</tbody></table><p class="description">' + esc( i18n.questionsNew ) + '</p>';
		}

		root.querySelector( '[data-role="questions"]' ).addEventListener( 'change', function ( event ) {
			var input = event.target;
			if ( input && input.matches( 'input[type="checkbox"][data-id]' ) ) {
				setSetting( input.getAttribute( 'data-id' ), input.getAttribute( 'data-key' ), input.checked );
			}
		} );

		function applyFeature() {
			var on = LFB.Features.isEnabled( slug );

			root.querySelector( '[data-role="off"]' ).hidden = on;
			root.querySelector( '[data-role="editor"]' ).hidden = ! on;
		}

		document.addEventListener( 'logicoo-form-builder:feature-changed', function ( event ) {
			if ( event.detail && event.detail.id === slug ) {
				applyFeature();
			}
		} );

		// QC-023: l'evento parte a ogni tasto nel builder; si rilegge la struttura dopo una pausa.
		var timer = 0;
		document.addEventListener( 'logicoo-form-builder:structure-changed', function () {
			window.clearTimeout( timer );
			timer = window.setTimeout( function () {
				fields = structureFields();
				if ( editor ) {
					editor.setTargets( targets( fields ) );
				}
				paintSuggestion();
			}, 400 );
		} );

		applyFeature();
		paintSuggestion();
		paintLimit( currentRule() );
		paintQuestions();
	}
}( window.LogicooFormBuilder, window.LogicooFormConditionsEditor, window.LogicooFormMetricsBuilderData ) );
