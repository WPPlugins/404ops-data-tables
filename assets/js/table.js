/* global window, document, fetch, FormData, Blob, URL */
( function () {
	'use strict';

	var SORT_DEPTH = 3;

	function text( el ) {
		return ( el.textContent || '' ).trim();
	}

	/**
	 * Must case-fold non-numeric values the SAME WAY
	 * Frontend\Renderer::same_ignoring_case() (PHP, mb_strtolower( $x, 'UTF-8' ))
	 * decided whether to emit data-v at all. `data-v` is present only when a
	 * cell's sort key differs from its display text AFTER folding case -- for
	 * a plain text/email column, sort_key() IS the lower-cased display text,
	 * so the two are identical case-insensitively and data-v is ALWAYS
	 * omitted for them (see Renderer's own class docblock). That means this
	 * function's `text( cell ).toLowerCase()` fallback is not a convenience,
	 * it is THE ONLY sort key those cells ever get on the client: if this
	 * ever stopped lower-casing the fallback, every capitalised text column
	 * would sort by raw Unicode code point (all-uppercase words ordering
	 * before any lowercase one) instead of alphabetically, and no data-v
	 * attribute would exist to fall back on -- see
	 * e2e/table-interaction.spec.ts's case-fold-agreement test, which fails
	 * against exactly that mutation.
	 */
	function sortValue( cell, numeric ) {
		var raw = cell.hasAttribute( 'data-v' ) ? cell.getAttribute( 'data-v' ) : text( cell );
		return numeric ? parseFloat( raw ) || 0 : raw.toLowerCase();
	}

	/**
	 * Delays `fn` until `wait`ms after the LAST call. search() above already
	 * inlines this exact pattern with its own `_searchTimer` field; this is
	 * factored out (not a rewrite of that one) because filterControl() below
	 * needs it twice -- text and range -- and range's two inputs (min, max)
	 * must share ONE timer, not one each, or typing in one while the other
	 * still has a pending call would fire two overlapping refresh() calls.
	 */
	function debounce( fn, wait ) {
		var timer = null;
		return function () {
			var args = arguments;
			window.clearTimeout( timer );
			timer = window.setTimeout( function () {
				fn.apply( null, args );
			}, wait );
		};
	}

	/**
	 * Currencies with no minor unit (ISO 4217 exponent 0). Mirrors
	 * Support\Money::ZERO_DECIMAL byte-for-byte -- keep the two lists in
	 * step, the same convention this file already applies to neutralize()
	 * below (see that function's own docblock: "Keep in step with
	 * src/Export/CsvWriter.php::neutralize(). If that rule changes, change
	 * it here in the same commit."). Support\Money is this codebase's sole
	 * source of truth for what a currency's minor unit is; this object
	 * exists only because a range filter's <input type="number"> has no
	 * server round-trip to ask PHP directly.
	 */
	var CURRENCY_ZERO_DECIMAL = {
		BIF: true, CLP: true, DJF: true, GNF: true, JPY: true, KMF: true,
		KRW: true, MGA: true, PYG: true, RWF: true, UGX: true, VND: true,
		VUV: true, XAF: true, XOF: true, XPF: true
	};

	function currencyMinorUnits( currency ) {
		return Object.prototype.hasOwnProperty.call( CURRENCY_ZERO_DECIMAL, String( currency ).toUpperCase() ) ? 0 : 2;
	}

	/**
	 * Converts a human-typed decimal amount -- an <input type="number">'s
	 * `.value`, always a plain "123.45"-shaped string per the HTML spec (no
	 * thousands separators, at most one '.') -- into the same INTEGER
	 * MINOR-UNITS string `TypeCaster::sort_key()`'s CURRENCY case
	 * (`Support\Money::to_cents()`) produced server-side for that column, so
	 * a range filter's min/max ends up compared against
	 * `entry.values[col.key]` in the SAME units. See filterControl()'s own
	 * docblock for the defect this closes.
	 *
	 * Deliberately NOT a full port of `Money::to_cents()` -- this skips its
	 * comma-vs-dot disambiguation (`split_decimal()`'s own docblock), which
	 * exists only because an imported CSV/pasted cell can be ambiguously
	 * formatted ("1.234,50" vs "1,234.50"). A native number input's value
	 * is never ambiguous like that, so the one piece of Money's decision
	 * that still applies here is carried over exactly: a currency with NO
	 * minor units (JPY, ...) never reads '.' as introducing a fraction at
	 * all, so its digits fold into the whole amount instead of being
	 * truncated away -- `currencyRangeValue( '1500.5', 'JPY' )` is 15005,
	 * not 1500, matching `Money::to_cents( '1500.5', 'JPY' )` exactly.
	 * Truncates rather than rounds a longer fraction ("15.999" -> 1599, not
	 * 1600) for the same reason Money's own docblock gives: rounding a
	 * value is a presentation decision this function has not been asked to
	 * make.
	 */
	function currencyRangeValue( raw, currency ) {
		if ( '' === raw ) {
			return '';
		}

		var negative = '-' === raw.charAt( 0 );
		var clean = raw.replace( '-', '' );
		var units = currencyMinorUnits( currency );
		var dot = clean.indexOf( '.' );

		if ( 0 === units ) {
			return ( negative ? '-' : '' ) + ( parseInt( clean.replace( '.', '' ) || '0', 10 ) || 0 );
		}

		var whole = -1 === dot ? clean : clean.slice( 0, dot );
		var fraction = -1 === dot ? '' : clean.slice( dot + 1 );

		whole = whole || '0';
		fraction = ( fraction + '0000' ).slice( 0, units );

		return ( negative ? '-' : '' ) + ( parseInt( whole + fraction, 10 ) || 0 );
	}

	/**
	 * A native <input type="date">'s `.value` is '' or exactly the
	 * zero-padded 'YYYY-MM-DD' shape -- guaranteed by the HTML spec
	 * regardless of the visitor's locale or WordPress's own date_format
	 * option -- so this is the client-side mirror of
	 * `TypeCaster::sort_key()`'s DATE case, which is exactly
	 * `str_replace( '-', '', $ymd )` on that same shape.
	 */
	function dateRangeValue( raw ) {
		return raw.replace( /-/g, '' );
	}

	/**
	 * A native <input type="time">'s `.value` is '' or 'HH:MM' (24-hour,
	 * regardless of the visitor's locale or WordPress's own time_format
	 * option -- the browser's OWN picker UI may show 12-hour with am/pm,
	 * but the value string never carries a suffix, unlike the free-text
	 * `TypeCaster::parse_time()` also has to accept from an imported CSV
	 * cell). ':SS' is handled defensively even though nothing here sets a
	 * sub-minute `step` to request it. Mirrors parse_time()'s
	 * seconds-since-midnight formula exactly.
	 */
	function timeRangeValue( raw ) {
		if ( '' === raw ) {
			return '';
		}

		var parts = raw.split( ':' );
		var hours = parseInt( parts[ 0 ], 10 ) || 0;
		var minutes = parseInt( parts[ 1 ], 10 ) || 0;
		var seconds = parts[ 2 ] ? ( parseInt( parts[ 2 ], 10 ) || 0 ) : 0;

		return String( ( hours * 3600 ) + ( minutes * 60 ) + seconds );
	}

	/**
	 * Dispatches a range filter bound to the conversion its column's type
	 * needs, so it ends up in the SAME units as `entry.values[col.key]`
	 * (buildIndex()/sortValue() above) before matches() ever sees it. A
	 * plain Number column's displayed value already IS its sort key
	 * (`TypeCaster::sort_key()`'s NUMBER case), so it passes through
	 * unconverted -- and so does anything else, e.g. a 'range' filter style
	 * explicitly forced onto a non-numeric column from the table editor's
	 * Filter style dropdown (nothing stops an admin choosing that); raw
	 * comparison was already this file's behaviour for that case before
	 * this fix, and changing it is not this fix's job.
	 */
	function rangeInputValue( col, raw ) {
		if ( '' === raw ) {
			return '';
		}
		if ( 'currency' === col.type ) {
			return currencyRangeValue( raw, col.currency );
		}
		if ( 'date' === col.type ) {
			return dateRangeValue( raw );
		}
		if ( 'time' === col.type ) {
			return timeRangeValue( raw );
		}
		return raw;
	}

	/* ------------------------------------------------------------------ *
	 * Fuzzy search fallback + combined-conditions builder (issue dt#7).  *
	 * Both features are gated per-table by the server (data-fuzzy /      *
	 * data-filter-builder wrapper attributes from the fuzzy_search and   *
	 * filter_builder settings); everything below is injected by THIS     *
	 * script, never server-rendered.                                     *
	 * ------------------------------------------------------------------ */

	/**
	 * The largest run of skipped characters allowed between two consecutive
	 * matched characters of a fuzzy subsequence. Bounds the false-positive
	 * rate of the fallback: without it, "cat" would subsequence-match any
	 * row containing a 'c', an 'a' and a 't' in that order ANYWHERE in a
	 * multi-cell search string. Small and fixed so the behaviour is
	 * explainable ("up to 3 wrong or extra letters between two right ones")
	 * and deterministic.
	 */
	var FUZZY_MAX_GAP = 3;

	/**
	 * Typo-tolerant fallback scorer for ONE whitespace-separated token
	 * against a row's joined search text. Greedy left-to-right: each token
	 * character must be found within FUZZY_MAX_GAP characters of the last
	 * match. Returns 0 when the token does not match at all.
	 *
	 * A token that matches ALWAYS consumes every one of its characters (a
	 * subsequence match is all-or-nothing), so per-row score differences
	 * come only from HOW CONSECUTIVE the matched characters were: the score
	 * is the longest consecutive run. A token sitting verbatim inside the
	 * row scores its full length; the same characters scattered by gaps
	 * score less. That is the "consecutive-run bonus" the ranking in
	 * refresh() orders fuzzy rows by. Plain indexOf/charAt throughout --
	 * no RegExp is ever built from visitor input.
	 *
	 * Greedy (not backtracking) deliberately: with a bounded gap the first
	 * admissible position for each character is a deterministic choice, and
	 * determinism -- same term, same row, same score, every time -- matters
	 * more here than squeezing a marginally longer run out of an exotic
	 * input.
	 */
	function fuzzyTokenScore( token, text ) {
		var pos = -1;
		var run = 0;
		var best = 0;

		for ( var i = 0; i < token.length; i++ ) {
			var ch = token.charAt( i );
			var found = -1;

			for ( var j = pos + 1; j <= pos + 1 + FUZZY_MAX_GAP; j++ ) {
				if ( j >= text.length ) {
					break;
				}
				if ( text.charAt( j ) === ch ) {
					found = j;
					break;
				}
			}

			if ( -1 === found ) {
				return 0;
			}

			run = found === pos + 1 ? run + 1 : 1;
			if ( run > best ) {
				best = run;
			}
			pos = found;
		}

		return best;
	}

	/**
	 * A query's tokens must ALL subsequence-match the row (the same AND
	 * semantics an exact multi-word search has: every word must be found).
	 * Score is the sum of the per-token run scores, so a row matching two
	 * tokens well outranks one matching one well and one barely. Returns 0
	 * when any token fails.
	 */
	function fuzzyScore( query, text ) {
		var tokens = query.split( ' ' );
		var total = 0;

		for ( var i = 0; i < tokens.length; i++ ) {
			if ( '' === tokens[ i ] ) {
				continue;
			}
			var score = fuzzyTokenScore( tokens[ i ], text );
			if ( 0 === score ) {
				return 0;
			}
			total += score;
		}

		return total;
	}

	/**
	 * Client mirror of `Table\ColumnType::is_numeric()` (PHP): the four
	 * types whose SORT KEY is a number -- number (the value itself),
	 * currency (integer minor units), date (YYYYMMDD digits) and time
	 * (seconds since midnight). The builder gives exactly these columns the
	 * comparison operators and converts the typed operand through
	 * rangeInputValue() above, the SAME seam the per-column range filter
	 * uses, so "price > 20" compares cents against cents without a second
	 * copy of any conversion rule.
	 */
	function isNumericType( type ) {
		return 'number' === type || 'currency' === type || 'date' === type || 'time' === type;
	}

	/**
	 * The table.js localization seam. `Frontend\Assets::register_assets()`
	 * prints `window.ops404DataTables.strings` (translated, text domain
	 * '404ops-data-tables') beside ajaxUrl; every string THIS script adds to the DOM
	 * for the two dt#7 features comes from there, so this file carries no
	 * English UI copy of its own. Empty string when the object is somehow
	 * absent -- the script only ever loads through Assets::enqueue_table(),
	 * which registers the localization first, so that is a degrade-not-die
	 * path (an unnamed control still works; it does not break the table).
	 */
	function dtString( key ) {
		return ( window.ops404DataTables && window.ops404DataTables.strings && window.ops404DataTables.strings[ key ] ) || '';
	}

	/**
	 * Builder operator menus. Order is the display order; the `value` is the
	 * op collectConditions() whitelists and conditionMatches() dispatches
	 * on. Text columns get the string operators, numeric-family columns
	 * (see isNumericType()) get the comparisons plus both emptiness ops.
	 */
	var BUILDER_TEXT_OPS = [
		[ 'contains', 'opContains' ],
		[ 'notContains', 'opNotContains' ],
		[ 'equals', 'opEquals' ],
		[ 'startsWith', 'opStartsWith' ],
		[ 'empty', 'opEmpty' ],
		[ 'notEmpty', 'opNotEmpty' ]
	];

	var BUILDER_NUMERIC_OPS = [
		[ 'eq', 'opEq' ],
		[ 'gt', 'opGt' ],
		[ 'gte', 'opGte' ],
		[ 'lt', 'opLt' ],
		[ 'lte', 'opLte' ],
		[ 'empty', 'opEmpty' ],
		[ 'notEmpty', 'opNotEmpty' ]
	];

	/** Every op value either menu can emit -- the collect whitelist. */
	var BUILDER_ALL_OPS = BUILDER_TEXT_OPS.concat( BUILDER_NUMERIC_OPS ).map( function ( pair ) {
		return pair[ 0 ];
	} );

	/* ------------------------------------------------------------------ *
	 * Server mode (dt#7 completion). When the wrapper carries             *
	 * data-mode="server" AND data-page-url, the SERVER owns filtering:    *
	 * search, the builder's conditions and sorting all travel to          *
	 * Frontend\PageController's typed query, which answers whole pages    *
	 * the server has already filtered -- the client never re-filters a    *
	 * fetched page. The menus below are the OPERATOR INTERSECTION the     *
	 * server can answer exactly (see src/Frontend/FilterGrammar.php):     *
	 * the client-only emptiness / does-not-contain ops have no typed      *
	 * comparison server-side, so they are simply not offered here.        *
	 * ------------------------------------------------------------------ */
	var SERVER_TEXT_OPS = [
		[ 'contains', 'opContains' ],
		[ 'equals', 'opEquals' ],
		[ 'startsWith', 'opStartsWith' ]
	];

	var SERVER_NUMERIC_OPS = [
		[ 'eq', 'opEq' ],
		[ 'gt', 'opGt' ],
		[ 'gte', 'opGte' ],
		[ 'lt', 'opLt' ],
		[ 'lte', 'opLte' ]
	];

	/** The most conditions one request may carry -- FilterGrammar::MAX_CONDITIONS. */
	var SERVER_MAX_CONDITIONS = 8;

	/** Every op value the server-mode menus can emit, as a flat whitelist. */
	var SERVER_OP_VALUES = SERVER_TEXT_OPS.concat( SERVER_NUMERIC_OPS ).map( function ( pair ) {
		return pair[ 0 ];
	} );

	/** Hard bound on the serialized URL state this script will parse. */
	var URL_STATE_MAX_CHARS = 2000;

	/** The most rows one page-route request may ask for -- QueryService::MAX_PAGE. */
	var SERVER_MAX_PAGE = 100;

	/**
	 * The visitor rows-per-page menu (dt#3), read from the wrapper's
	 * data-page-lengths: the CLOSED list Table\PageLength derived server-side
	 * ("10,25,50,100,0", 0 = every row). Re-checked here defensively, the
	 * same stance parseViews() takes: only plain whole numbers survive,
	 * duplicates drop, and a server-mode table never keeps 0 or anything
	 * above the page route's cap -- a choice the route would refuse is not
	 * a choice. Anything malformed reads as "no menu".
	 *
	 * @param {string|null} raw    The attribute value.
	 * @param {boolean}     server Whether the table pages through the route.
	 * @return {number[]} The choices, in the server's order.
	 */
	function parsePageLengths( raw, server ) {
		var out = [];
		if ( 'string' !== typeof raw || '' === raw || raw.length > 64 ) {
			return out;
		}
		raw.split( ',' ).forEach( function ( part ) {
			if ( ! /^\d{1,4}$/.test( part ) ) {
				return;
			}
			var n = parseInt( part, 10 );
			if ( server && ( 0 === n || n > SERVER_MAX_PAGE ) ) {
				return;
			}
			if ( -1 === out.indexOf( n ) ) {
				out.push( n );
			}
		} );
		return out;
	}

	/**
	 * The visitor's remembered rows-per-page choice (dt#29), per table, in
	 * the visitor's own browser (localStorage -- it outlives the session on
	 * purpose: a reader who wants 100 rows wants them next week too). Read
	 * and written ONLY through these two guards: the storage API throws in
	 * some private modes, and a stored value is DATA the visitor's browser
	 * holds, never trusted -- restorePageLength() answers it only when it is
	 * a plain whole number that the table's CURRENT closed menu still
	 * offers (an admin may have narrowed the menu since), else null. It is
	 * never written to the shareable URL: that carries the view (search,
	 * conditions, sort), not one reader's preferred density.
	 */
	var PAGE_LENGTH_KEY = 'o4dt-page-length-';

	function restorePageLength( tableId, allowed ) {
		var raw;
		try {
			raw = window.localStorage.getItem( PAGE_LENGTH_KEY + tableId );
		} catch ( e ) {
			return null;
		}
		if ( 'string' !== typeof raw || ! /^\d{1,4}$/.test( raw ) ) {
			return null;
		}
		var n = parseInt( raw, 10 );
		return -1 === allowed.indexOf( n ) ? null : n;
	}

	function rememberPageLength( tableId, n ) {
		try {
			window.localStorage.setItem( PAGE_LENGTH_KEY + tableId, String( n ) );
		} catch ( e ) {
			/* Private mode or storage off: the choice lives for this page only. */
		}
	}

	/* ------------------------------------------------------------------ *
	 * Export scope (dt#20 remainder). The visitor's "all matching rows"  *
	 * vs "this page" choice for the CSV and Copy buttons. It lives in    *
	 * sessionStorage -- per browsing session, never in a URL -- and is   *
	 * read/written ONLY through these two guards, because the storage    *
	 * API throws (rather than degrades) in some private modes and a      *
	 * missing choice must simply mean today's default.                   *
	 * ------------------------------------------------------------------ */
	var EXPORT_SCOPE_KEY = 'o4dt-export-scope';

	/** The whitelisted scopes; anything else reads as the 'all' default. */
	function normalizeExportScope( value ) {
		return 'page' === value ? 'page' : 'all';
	}

	function restoreExportScope() {
		try {
			return normalizeExportScope( window.sessionStorage.getItem( EXPORT_SCOPE_KEY ) );
		} catch ( e ) {
			return 'all';
		}
	}

	function rememberExportScope( value ) {
		try {
			window.sessionStorage.setItem( EXPORT_SCOPE_KEY, normalizeExportScope( value ) );
		} catch ( e ) {
			/* Private mode: the choice lives in the select for this page only. */
		}
	}

	/** Array.some callback (bound to the Instance): is this visible row a
	    fuzzy-tier (fallback) match rather than an exact substring one? */
	function isFuzzyTier( entry ) {
		var rank = this.searchRank( entry );
		return !! rank && 1 === rank.tier;
	}

	/**
	 * The deterministic fuzzy result order: exact-substring tier first, then
	 * consecutive-run score descending, then ORIGINAL row index ascending.
	 * Array.prototype.sort stability is guaranteed since ES2019 and the
	 * explicit idx tie-break removes any residual doubt -- same query, same
	 * rows, same order, every time.
	 */
	function fuzzyOrder( a, b ) {
		var ta = this.searchRank( a );
		var tb = this.searchRank( b );

		if ( ta.tier !== tb.tier ) {
			return tb.tier - ta.tier;
		}
		if ( ta.score !== tb.score ) {
			return tb.score - ta.score;
		}
		return a.idx - b.idx;
	}

	function Instance( root ) {
		this.root = root;
		this.table = root.querySelector( '.o4dt-table' );
		this.tbody = this.table.querySelector( 'tbody' );
		this.id = root.getAttribute( 'data-table-id' );
		// The client half of the documented Pro render-mode seam (see
		// `Frontend\Renderer::mode()` and `RendererProSeamTest`). Nothing in
		// THIS script branches on it any more -- the one branch that did
		// called a paging endpoint that never existed -- so in the free build
		// it is read and not used. Kept deliberately, not by oversight: the
		// attribute is the seam's public surface, and a Pro script that adds
		// real server-side paging reads it from here rather than re-deriving
		// it. Remove both halves together if the seam is ever dropped.
		this.mode = root.getAttribute( 'data-mode' ) || 'client';
		this.pageSize = parseInt( root.getAttribute( 'data-page-size' ), 10 ) || 0;
		// The visitor rows-per-page menu (dt#3): the server-derived closed
		// list, emitted ONLY when the admin switched the chooser on. Parsed
		// in renderPageLength(), once the mode is known.
		this.pageLengthsRaw = root.getAttribute( 'data-page-lengths' );
		this.pageLengths = [];
		this.pageLengthSelect = null;
		// Set when renderPageLength() restored a remembered size the first
		// (server-rendered) page was not drawn at (dt#29).
		this.restoredPageSize = false;
		this.responsive = root.getAttribute( 'data-responsive' ) || 'priority';
		// The fixed header / fixed columns layout (dt#21 / P10): inert
		// numbers the server normalized (Table\FixedLayout). The enhancer
		// only wraps the table in its scroll box and MEASURES the pinned
		// widths -- the stylesheet does the sticking, on the one real thead.
		this.fixedHeader = '1' === root.getAttribute( 'data-fixed-header' );
		this.fixedCols = Math.max( 0, Math.min( 3, parseInt( root.getAttribute( 'data-fixed-cols' ), 10 ) || 0 ) );
		this.maxHeight = parseInt( root.getAttribute( 'data-max-height' ), 10 ) || 480;
		this.layoutObserver = null;
		// dt#29, the same inert server-normalized data: the page-level
		// header, the end-edge pins, the pinned footer row, and the extra
		// offset the page-level ones keep clear for a theme's sticky header.
		this.pageHeader = '1' === root.getAttribute( 'data-page-header' );
		this.fixedEnd = Math.max( 0, Math.min( 3, parseInt( root.getAttribute( 'data-fixed-end' ), 10 ) || 0 ) );
		this.fixedFoot = '1' === root.getAttribute( 'data-fixed-foot' );
		this.pageOffset = Math.max( 0, Math.min( 400, parseInt( root.getAttribute( 'data-page-offset' ), 10 ) || 0 ) );
		this.pageStick = null;
		this.groupBy = root.getAttribute( 'data-group-by' ) || '';
		// SCOPED TO THE USAGE-BEACON ACTION, and now the ONLY nonce this
		// script reads. There used to be a second one -- `data-nonce`, minted
		// for a server-pagination action -- read into `this.nonce` and posted
		// by a `fetchPage()` that no PHP handler ever answered and that
		// nothing could reach: its one call site sat behind `'server' ===
		// this.mode`, and `Frontend\Renderer::mode()` always returns
		// 'client'. Field, request and attribute were all removed rather than
		// kept as forward-compatible plumbing, so the front end no longer
		// mints a nonce on cacheable pages for an endpoint that does not
		// exist. `Renderer` no longer emits `data-nonce` at all.
		this.usageNonce = root.getAttribute( 'data-usage-nonce' ) || '';
		// The two dt#7 per-table switches, both default OFF server-side
		// (Settings::table_defaults()). data-fuzzy gates the typo-tolerant
		// fallback on the search box; data-filter-builder gates the
		// combined-conditions panel. Read ONCE here, exactly like data-search
		// in renderControls() -- the server renders no controls for either
		// feature, only these flags.
		this.fuzzy = '1' === root.getAttribute( 'data-fuzzy' );
		this.filterBuilder = '1' === root.getAttribute( 'data-filter-builder' );
		// The parent-child link flag (dt#8): the server resolved the table's
		// child_link setting against live data and only then emitted this
		// attribute -- a missing or broken link renders the pre-feature
		// markup with no flag at all, so the client never guesses whether an
		// expansion can carry a child section.
		this.childLink = '1' === root.getAttribute( 'data-children' );
		// The TEMPLATE-ONLY flag (dt#8 remainder / P08): a detail body
		// template and NO live child link. The server emits it instead of
		// data-children (never both), and it earns the SAME disclosure --
		// one free control per row, the modal and server-mode transports --
		// with the drawer holding the rendered template rather than a child
		// section. Absent on every table without a template.
		this.detailTemplate = ! this.childLink && '1' === root.getAttribute( 'data-detail-template' );
		// The detail destination + trigger controls (dt#8 remainder / P08),
		// each emitted ONLY when it differs from the shipped default (see
		// Renderer::wrapper_attributes()): data-detail-destination moves the
		// disclosure into an accessible dialog ('modal') or adds the
		// server-rendered full-view link under 'both' (which needs no client
		// work at all); data-detail-trigger-label renames the disclosure's
		// accessible label; data-detail-trigger-when=has_children pairs with
		// the page response's child_presence map, which decides which
		// FETCHED rows may carry a toggle. Absent attributes read as the
		// defaults: inline destination, translated default label, every row.
		this.detailDestination = root.getAttribute( 'data-detail-destination' ) || 'inline';
		this.detailTriggerLabel = root.getAttribute( 'data-detail-trigger-label' ) || '';
		this.detailTriggerWhen = root.getAttribute( 'data-detail-trigger-when' ) || 'always';
		// The child-presence map from the CURRENT fetched page (server mode
		// + has_children only): { "<rowId>": 0|1 }. Replaced on every page
		// fetch, never merged -- a map is only ever about its own page.
		this.childPresence = null;
		// The modal dialog (destination 'modal'), built lazily on first open
		// -- one per table instance, appended to <body>, created with
		// createElement/textContent only.
		this.modal = null;
		// Child editing scopes (dt#8's named deferral, this slice): one per
		// bound child section, each carrying the CHILD table's own
		// server-computed config (Frontend\ChildTables::child_edit_config()
		// -- actor kind, writable columns, the pre-filled create pair).
		// A row or cell inside a child section resolves its editing scope
		// through its section element, so a child edit speaks the CHILD
		// table's routes and rules while riding this instance's one session
		// state machine. Entries die with their section (pruned on bind).
		this.childScopes = [];
		this.builderConditions = [];
		this.builderCombine = 'all';
		// Server mode (dt#7 completion): the page route URL the server
		// emitted ONLY for a data-mode="server" table. Absent in client
		// mode, so every server branch below is inert on a classic table.
		this.pageUrl = root.getAttribute( 'data-page-url' ) || '';
		// The pre-filter row count the server-rendered first page belongs
		// to (data-total, also server-mode-only). Lets the pager tell the
		// truth before the first fetch has happened.
		this.serverTotal = parseInt( root.getAttribute( 'data-total' ), 10 );
		this.serverGeneration = '';
		// Saved filter sets ride as raw JSON; parsing/validating waits for
		// renderPresets(), when this.columns exists to validate against.
		this.presetRaw = root.getAttribute( 'data-filter-presets' );
		this.presets = [];
		// Saved views (dt#19's boundary) ride the same way: inert JSON the
		// server validated and re-validated against the CURRENT columns at
		// render -- parseViews() re-checks defensively at init. activeView is
		// the select's current answer, viewColumns the applied view's
		// shown-column subset (null = no narrowing), and hiddenCells the
		// elements THIS feature hid, so an unapply restores exactly its own.
		this.viewsRaw = root.getAttribute( 'data-saved-views' );
		this.views = [];
		this.activeView = -1;
		this.viewColumns = null;
		this.hiddenCells = [];
		this.viewSelect = null;
		// Per-user private views (dt#29): on only when the SERVER flagged the
		// table (data-private-views, the same for every visitor, so the
		// markup stays cacheable) AND this request is a logged-in one. The
		// views themselves are fetched from the my-views route -- never
		// rendered into the page.
		this.myViewsOn = '1' === root.getAttribute( 'data-private-views' ) && !! ( window.ops404DataTables && true === window.ops404DataTables.loggedIn );
		this.myViews = [];
		this.activeMyView = -1;
		// P01 inline editing: the SERVER-COMPUTED permission config from
		// the wrapper's data-edit attribute (Frontend\EditSurface -- see
		// parseEditConfig()'s own docblock). Present ONLY when the server
		// already established, through EditPolicy, that THIS visitor may
		// write this table; null for everyone else, and everything the
		// editing UI does is gated on it -- permissions are never inferred
		// client-side from data.
		this.edit = parseEditConfig( root.getAttribute( 'data-edit' ) );
		// Kick the editing nonce fetch NOW in SERVER mode only (cached; a
		// real microtask away), so the first page change already carries it
		// (dt#17). Client mode keeps the lazy-until-write contract.
		if ( this.edit && 'server' === this.mode ) {
			this.editNonce();
		}
		this.editSession = null;
		this.editConflictRow = null;
		// The spreadsheet grid (dt#17): inactive until the visitor toggles it,
		// and structurally impossible for every actor the toggle is not
		// rendered to (canSpreadsheet() is the one gate; see its docblock).
		// gridCells is the grid's cell census -- one record per editable cell
		// {tr,rowId,key,col,cell,input,stash,seed,savedRaw}; gridUndo is the
		// uncommitted-edit stack (client-side only -- a saved edit is server
		// truth and leaves the stack); gridConflicts holds one conflict panel
		// per 409'd row, keyed by row id.
		this.gridActive = false;
		this.gridSaving = false;
		this.gridCells = [];
		this.gridUndo = [];
		this.gridConflicts = {};
		this.gridToggle = null;
		this.gridBar = null;
		// The controls the page-scoped grid (dt#29) disabled, to restore.
		this.pageGridDisabled = [];
		// Stable id for the builder panel so the toggle's aria-controls (and
		// nothing else) can name it. Renderer::wrapper_attributes() always
		// emits a unique wrapper id; the fallback keeps aria well-formed in
		// the defensive case of a wrapper without one.
		this.builderPanelId = ( root.getAttribute( 'id' ) || 'o4dt-' + this.id ) + '-builder';
		this.sorts = [];
		this.filters = {};
		this.query = '';
		this.current = 1;
		this.total = 0;
		// The export scope (dt#20 remainder): 'all matching rows' (today's
		// behaviour, the default) or 'this page' (exactly the rows on the
		// visitor's current page). Restored from sessionStorage through the
		// guarded helper above, so a private-mode failure reads as the
		// default rather than breaking the whole instance.
		this.exportScope = restoreExportScope();
		// The entries refresh() drew on the current page (client mode). The
		// page-scoped export reads THIS, not a recomputed slice, so what
		// lands in the file is exactly what was on screen.
		this.pageEntries = [];

		// The thead's own th's, not a 'thead th' scan from the table root:
		// a parent-child linked table (data-children, dt#8) renders its
		// child section INSIDE this tbody -- a nested table with ITS OWN
		// thead -- and a root-level descendant scan would fold the child
		// table's headers into the column model. Scoping to the first thead
		// (the only one the free Renderer emits) is exact in both worlds.
		// The scan then SKIPS the structure rows (the merged-cells slice):
		// the group row (.o4dt-head-groups) and the second header line
		// (.o4dt-head-sub) are labels above and below the master headers,
		// never columns of their own -- the master row is the model. The
		// skip is a filter over the row's class, not a :not() chain, so the
		// selector stays in the shared subset every harness understands.
		this.columns = [].map.call( this.table.querySelector( 'thead' ).querySelectorAll( 'th' ), function ( th ) {
			var row = th.parentNode;
			if ( row && row.classList && ( row.classList.contains( 'o4dt-head-groups' ) || row.classList.contains( 'o4dt-head-sub' ) ) ) {
				return null;
			}
			return th;
		} ).filter( Boolean ).map( function ( th ) {
			return {
				key: th.getAttribute( 'data-c' ),
				label: text( th ),
				sortable: th.hasAttribute( 'data-sortable' ),
				numeric: th.hasAttribute( 'data-sortable-numeric' ),
				filter: th.getAttribute( 'data-filter' ) || '',
				// The ColumnType constant ('text', 'currency', 'date', ...) --
				// see Frontend\Renderer::head()'s own comment on data-type.
				// filterControl() below reads this to decide a 'range'
				// filter's conversion and native input type; currency is the
				// ISO code, present only on currency columns (data-currency
				// is absent, so this reads '', everywhere else).
				type: th.getAttribute( 'data-type' ) || '',
				currency: th.getAttribute( 'data-currency' ) || '',
				th: th
			};
		} );

		this.buildIndex();
		// Server mode: the DOM holds only the server-rendered FIRST page, so
		// the pager's "of N" must come from the wrapper's pre-filter count,
		// not from counting the rows in the page.
		if ( this.serverActive() && this.serverTotal > 0 ) {
			this.total = this.serverTotal;
		}
		this.renderControls();
		// The editing state machine's delegated senses bind UNCONDITIONALLY
		// (dt#8's named deferral, this slice): they are inert without a
		// config -- beginEdit() refuses every cell neither this instance's
		// own data-edit nor a bound child section permits -- and a visitor
		// holding no PARENT-table rights may still hold the CHILD table's
		// own, which setupChildSections() below binds.
		this.bindEditEvents();
		// P01: the editing affordances inject once the controls bar exists
		// (the Add-row button lives in it). buildIndex() above has already
		// run and only reads [data-c] cells, so the actions column this
		// adds -- which never carries data-c -- is invisible to the index
		// by construction. No-op without a config.
		this.setupEditing();
		this.setupChildSections();
		this.renderFilters();
		this.renderBuilder();
		this.renderPresets();
		this.renderViews();
		this.setupMyViews();
		this.renderEmptyNotice();
		this.bind();
		this.applyResponsive();
		this.applyUrlState();
		// Server mode: the DOM already holds the correct first page, so the
		// initial pass only draws the furniture -- unless the URL restored
		// state the first page cannot show, which needs the server's answer.
		if ( this.serverActive() ) {
			this.renderServerPage();
			if ( this.hasVisitorState() ) {
				this.scheduleServerFetch();
			}
		} else {
			this.refresh();
		}
	}

	/**
	 * The DATA rows this enhancer owns: the tbody's DIRECT tr children,
	 * detail rows excluded. Direct children is the load-bearing part -- a
	 * linked child table (data-children, dt#8) renders ITS rows inside a
	 * detail drawer's nested <table>, and a descendant scan would fold
	 * another table's rows into this table's index, pager and search.
	 */
	Instance.prototype.dataRows = function () {
		var rows = [];
		[].forEach.call( this.tbody.children, function ( node ) {
			if ( node && 'TR' === node.tagName && ! node.classList.contains( 'o4dt-detail' ) ) {
				rows.push( node );
			}
		} );
		return rows;
	};

	/* Read every cell's sort key ONCE. There is no second copy of the dataset
	   in the page -- the DOM is the store.

	   Merge spans (the merged-cells slice) are resolved HERE, once, in the
	   same walk: a row COVERED by an earlier row's rowspan has no cell of
	   its own for the spanned column, so it inherits the open span's sort
	   key and search text -- spanned rows stay first-class (search, sort and
	   filter work per-row; a spanned cell's value belongs to its first row).
	   The resolved cell element is also recorded per entry, so exports and
	   the print view can read the covered row's value without a second
	   walk. */
	Instance.prototype.buildIndex = function () {
		var cols = this.columns;
		var open = {};
		var spans = false;

		/* dataRows() -- DIRECT tr children only. A linked child table's rows
		   live inside a detail drawer's <td> (a nested <table> below this
		   tbody); they are another table's data, not this index's, and a
		   plain descendant scan would sort, filter, page and COUNT them as
		   parent rows. */
		this.index = [].map.call( this.dataRows(), function ( tr, idx ) {
			var values = {};
			var search = [];
			var cells = {};

			cols.forEach( function ( col ) {
				var cell = tr.querySelector( '[data-c="' + col.key + '"]' );
				if ( ! cell ) {
					var span = open[ col.key ];
					if ( span && span.left > 0 ) {
						--span.left;
						cells[ col.key ] = span.cell;
						values[ col.key ] = span.value;
						search.push( span.text );
					}
					return;
				}
				var rows = parseInt( cell.getAttribute( 'rowspan' ) || '1', 10 );
				if ( rows > 1 ) {
					spans = true;
					open[ col.key ] = { cell: cell, left: rows - 1, value: sortValue( cell, col.numeric ), text: text( cell ).toLowerCase() };
				} else if ( open[ col.key ] ) {
					delete open[ col.key ];
				}
				cells[ col.key ] = cell;
				values[ col.key ] = sortValue( cell, col.numeric );
				search.push( text( cell ).toLowerCase() );

				// task-9-brief.md's pinned body had an if/else here with two
				// BYTE-IDENTICAL arms (both branches called
				// cell.setAttribute( 'data-label', col.label ), regardless of
				// data-responsive). Dead logic wearing the costume of a
				// branch -- removed rather than implemented, because the
				// single unconditional call is also the CORRECT behaviour,
				// not just the simpler one: buildIndex() runs exactly ONCE,
				// at init, but setResponsive() (below) can switch to
				// 'collapse' at ANY later time. Setting data-label only when
				// the wrapper's mode was ALREADY 'collapse' at init would
				// leave every cell unlabelled if a caller enables collapse
				// mode afterwards -- assets/css/table.css's own
				// data-responsive="collapse" rule depends on data-label
				// being present unconditionally (see that file's comment:
				// "table.js copies each <th> text into data-label on the
				// matching <td> before switching mode").
				cell.setAttribute( 'data-label', col.label );
			} );

		// idx is the row's ORIGINAL DOM position -- the deterministic
		// tie-breaker fuzzy relevance ranking orders equal-scoring rows
		// by (see refresh()), and nothing else.
		return { tr: tr, idx: idx, values: values, search: search.join( ' ' ), cells: cells, detail: tr.nextElementSibling && tr.nextElementSibling.classList.contains( 'o4dt-detail' ) ? tr.nextElementSibling : null };
		} );

		this.spans = spans;
		this.total = this.index.length;
	};

	/**
	 * Whether the NEXT client-side pass would break the server-baked merge
	 * spans: any sort, search term, per-column filter, builder condition,
	 * client row-grouping, or a page slice that drops rows (a rowspan has
	 * no concept of a page boundary -- covered rows landing on the next
	 * page would lose the cell their value lives in). When one of these is
	 * active, the spans are FLATTENED back into per-row cells first: the
	 * merge is the resting view's presentation, and interaction always
	 * falls back to the flat, per-row grid where sort/filter/page are
	 * exact. Server mode never flattens on state changes -- the server
	 * recomputes spans per fetched page against the filtered, sorted set.
	 */
	Instance.prototype.spanReshape = function () {
		if ( this.sorts.length || this.query || this.groupBy || this.builderConditions.length || Object.keys( this.filters ).length ) {
			return true;
		}
		return 0 !== this.pageSize && this.index.length > this.pageSize;
	};

	/**
	 * Rewrites the tbody's merge spans into per-row cells: each covered row
	 * gets its own copy of the spanning cell (rowspan attribute dropped),
	 * inserted at the covered row's correct column position, so every row
	 * carries its own value again. Idempotent -- after one pass no
	 * rowspan remains in a data cell -- and always followed by buildIndex()
	 * at the call sites, since the walk changes the DOM the index reads.
	 */
	Instance.prototype.flattenSpans = function () {
		if ( ! this.spans ) {
			return;
		}

		var cols = this.columns;
		var order = {};
		cols.forEach( function ( col, i ) {
			order[ col.key ] = i;
		} );
		var open = {};

		[].forEach.call( this.dataRows(), function ( tr ) {
			cols.forEach( function ( col ) {
				var cell = tr.querySelector( '[data-c="' + col.key + '"]' );
				if ( ! cell ) {
					var span = open[ col.key ];
					if ( span && span.left > 0 ) {
						--span.left;
						var restored = span.cell.cloneNode( true );
						restored.removeAttribute( 'rowspan' );
						restored.setAttribute( 'data-label', col.label );
						// Insert at the covered row's own column position:
						// before the first cell whose column comes later
						// in the model, else at the row's end.
						var before = null;
						[].some.call( tr.children, function ( existing ) {
							var key = existing.getAttribute && existing.getAttribute( 'data-c' );
							if ( key && undefined !== order[ key ] && order[ key ] > order[ col.key ] ) {
								before = existing;
								return true;
							}
							return false;
						} );
						if ( before ) {
							tr.insertBefore( restored, before );
						} else {
							tr.appendChild( restored );
						}
					}
					return;
				}
				var rows = parseInt( cell.getAttribute( 'rowspan' ) || '1', 10 );
				if ( rows > 1 ) {
					// Capture the run BEFORE dropping the attribute: the
					// covered rows ahead still need the lead's cell.
					open[ col.key ] = { cell: cell, left: rows - 1 };
					cell.removeAttribute( 'rowspan' );
				} else {
					delete open[ col.key ];
				}
			} );
		} );

		this.spans = false;
		this.buildIndex();
	};

	Instance.prototype.sort = function ( key, dir ) {
		if ( this.refusePageGrid() ) {
			return;
		}
		var existing = this.sorts.filter( function ( s ) {
			return s.key === key;
		} )[ 0 ];

		if ( existing ) {
			existing.dir = dir;
		} else {
			this.sorts.push( { key: key, dir: dir } );
		}

		while ( this.sorts.length > SORT_DEPTH ) {
			this.sorts.shift();
		}

		this.applySortIndicators();

		this.current = 1;
		this.refresh();
		this.syncUrl();
	};

	/** The th aria-sort pass sort() runs -- shared with URL-state restore. */
	Instance.prototype.applySortIndicators = function () {
		this.columns.forEach( function ( col ) {
			if ( ! col.sortable ) {
				return;
			}
			var s = this.sorts.filter( function ( x ) {
				return x.key === col.key;
			} )[ 0 ];
			col.th.setAttribute( 'aria-sort', s ? ( 'asc' === s.dir ? 'ascending' : 'descending' ) : 'none' );
		}, this );
	};

	Instance.prototype.compare = function ( a, b ) {
		for ( var i = 0; i < this.sorts.length; i++ ) {
			var s = this.sorts[ i ];
			var av = a.values[ s.key ];
			var bv = b.values[ s.key ];
			if ( av === bv ) {
				continue;
			}
			var result = av > bv ? 1 : -1;
			return 'asc' === s.dir ? result : -result;
		}
		return 0;
	};

	Instance.prototype.filter = function ( key, spec ) {
		if ( this.refusePageGrid() ) {
			return;
		}
		if ( ! spec || ( 'text' === spec.type && '' === spec.value ) ) {
			delete this.filters[ key ];
		} else {
			this.filters[ key ] = spec;
		}
		this.current = 1;
		this.refresh();
		this.beacon( 'interaction' );
	};

	Instance.prototype.search = function ( term ) {
		var self = this;
		window.clearTimeout( this._searchTimer );
		this._searchTimer = window.setTimeout( function () {
			if ( self.refusePageGrid() ) {
				return;
			}
			self.query = ( term || '' ).toLowerCase().trim();
			self.current = 1;
			self.refresh();
			self.syncUrl();
			self.beacon( 'interaction' );
		}, 300 );
	};

	Instance.prototype.page = function ( n ) {
		if ( this.refusePageGrid() ) {
			return;
		}
		this.current = Math.max( 1, n );
		this.refresh();
		this.beacon( 'interaction' );
	};

	Instance.prototype.setPageSize = function ( n ) {
		if ( this.refusePageGrid() ) {
			return;
		}
		this.pageSize = Math.max( 0, n );
		this.current = 1;
		this.refresh();
	};

	Instance.prototype.setResponsive = function ( mode ) {
		this.responsive = mode;
		this.root.setAttribute( 'data-responsive', mode );
		this.applyResponsive();
	};

	Instance.prototype.applyResponsive = function () {
		var scroller = this.root.querySelector( '.o4dt-scroller' );
		// A fixed header or pinned columns need the scroll box in EVERY
		// responsive mode: sticky positioning is relative to the nearest
		// scrolling ancestor, so the box is what the header sticks to.
		var wanted = 'scroll' === this.responsive || this.fixedHeader || this.fixedCols > 0 || this.fixedEnd > 0;

		if ( wanted && ! scroller ) {
			scroller = document.createElement( 'div' );
			scroller.className = 'o4dt-scroller';
			this.table.parentNode.insertBefore( scroller, this.table );
			scroller.appendChild( this.table );
		}

		if ( ! wanted && scroller ) {
			scroller.parentNode.insertBefore( this.table, scroller );
			scroller.parentNode.removeChild( scroller );
			scroller = null;
		}

		this.applyFixedLayout( scroller );
	};

	/**
	 * The scroll box's measured half (dt#21 / P10). Everything that can be
	 * decided without layout is already in the stylesheet and the server's
	 * `data-fix` marks; what only the browser knows is how tall each header
	 * row is (a second header line stacks under the first) and how wide
	 * each pinned column is -- those become CSS custom properties on the
	 * box, and the stylesheet turns them into `top` / `left` offsets.
	 *
	 * Accessibility, all of it here because it needs the box: a box a
	 * keyboard user cannot reach is a WCAG 2.1.1 failure, so the box is a
	 * labelled `region` and takes `tabindex="0"` exactly while it actually
	 * scrolls (an always-on tab stop on a table that fits would be noise);
	 * `scroll-padding` reserves the pinned header and columns so a cell
	 * scrolled into view by focus is never hidden behind them (WCAG 2.4.11).
	 * Nothing is cloned: the one thead, its one set of sort buttons.
	 *
	 * Re-run on resize and whenever the table's own size changes (paging,
	 * filtering, a server page landing), through ResizeObserver where the
	 * browser has one and the window resize event where it does not.
	 */
	Instance.prototype.applyFixedLayout = function ( scroller ) {
		var self = this;

		// The page-level header / footer (dt#29) need no box: they stick to
		// the viewport, with or without one around the table.
		if ( this.pageHeader || ( this.fixedFoot && ! this.fixedHeader ) ) {
			this.applyPageStick();
		}

		if ( ! scroller ) {
			if ( this.layoutObserver ) {
				this.layoutObserver.disconnect();
				this.layoutObserver = null;
			}
			return;
		}

		if ( ! this.layoutObserver && ( 'scroll' === this.responsive || this.fixedHeader || this.fixedCols > 0 || this.fixedEnd > 0 ) ) {
			if ( 'function' === typeof window.ResizeObserver ) {
				this.layoutObserver = new window.ResizeObserver( function () {
					self.measureFixedLayout( self.root.querySelector( '.o4dt-scroller' ) );
				} );
				this.layoutObserver.observe( this.table );
				this.layoutObserver.observe( scroller );
			} else if ( window.addEventListener ) {
				this.layoutObserver = { disconnect: function () {} };
				window.addEventListener( 'resize', function () {
					self.measureFixedLayout( self.root.querySelector( '.o4dt-scroller' ) );
				} );
			}
		}

		this.measureFixedLayout( scroller );
	};

	Instance.prototype.measureFixedLayout = function ( scroller ) {
		if ( ! scroller || ! scroller.style ) {
			return;
		}

		var fixed = this.fixedHeader || this.fixedCols > 0 || this.fixedEnd > 0;
		var head = this.table.tHead;
		var n;

		if ( this.fixedHeader ) {
			scroller.style.setProperty( '--o4dt-max-h', this.maxHeight + 'px' );
		}

		if ( fixed && head ) {
			// Each header row sticks below the rows above it.
			var top = 0;
			[].forEach.call( head.rows, function ( row ) {
				row.style.setProperty( '--o4dt-head-top', top + 'px' );
				top += row.offsetHeight;
			} );
			scroller.style.setProperty( '--o4dt-head-h', ( this.fixedHeader || this.pageHeader ? top : 0 ) + 'px' );

			// Pinned columns: left offset N = the widths of pinned columns
			// 1..N-1 as actually laid out (a priority-hidden column is 0 wide).
			var left = 0;
			for ( n = 1; n <= this.fixedCols; n++ ) {
				var cell = head.querySelector( 'th[data-fix="' + n + '"]' );
				scroller.style.setProperty( '--o4dt-fix-left-' + n, left + 'px' );
				left += cell ? cell.offsetWidth : 0;
			}
			scroller.style.setProperty( '--o4dt-fix-w', left + 'px' );

			// End pins (dt#29), the mirror image: offset N = the widths of
			// end pins 1..N-1, counted from the end edge.
			var end = 0;
			for ( n = 1; n <= this.fixedEnd; n++ ) {
				var endCell = head.querySelector( 'th[data-fix-end="' + n + '"]' );
				scroller.style.setProperty( '--o4dt-fix-end-' + n, end + 'px' );
				end += endCell ? endCell.offsetWidth : 0;
			}
			scroller.style.setProperty( '--o4dt-fix-end-w', end + 'px' );

			// The box footer's height, reserved as scroll padding.
			var foot = this.table.tFoot;
			scroller.style.setProperty( '--o4dt-foot-h', ( this.fixedFoot && foot ? foot.offsetHeight : 0 ) + 'px' );
		}

		// The page's own background, so a pinned cell can be opaque and
		// cover what scrolls beneath it whatever theme the table sits in.
		if ( fixed && window.getComputedStyle ) {
			var node = scroller;
			var bg = '';
			while ( node && node.nodeType === 1 ) {
				var color = window.getComputedStyle( node ).backgroundColor;
				if ( color && 'transparent' !== color && 'rgba(0, 0, 0, 0)' !== color ) {
					bg = color;
					break;
				}
				node = node.parentNode;
			}
			scroller.style.setProperty( '--o4dt-page-bg', bg || '#fff' );
		}

		// Reachable by keyboard exactly while it scrolls.
		var scrolls = scroller.scrollHeight > scroller.clientHeight + 1 || scroller.scrollWidth > scroller.clientWidth + 1;
		if ( scrolls ) {
			scroller.setAttribute( 'tabindex', '0' );
			scroller.setAttribute( 'role', 'region' );
			var caption = this.table.querySelector( 'caption' );
			var name = caption ? text( caption ) : '';
			if ( name ) {
				scroller.setAttribute( 'aria-label', name );
			}
		} else {
			scroller.removeAttribute( 'tabindex' );
			scroller.removeAttribute( 'role' );
			scroller.removeAttribute( 'aria-label' );
		}
	};

	/**
	 * The PAGE-level header and footer (dt#29). Where the table sits in no
	 * scroll box the stylesheet does it all with CSS sticky against the
	 * viewport; this only measures what CSS cannot know (each header row's
	 * offset, the header and footer heights for the focus margins, the
	 * page's background for the opaque fill). Where a horizontal scroll box
	 * exists -- a scrolling ancestor, which CSS sticky would stick to instead
	 * of the page -- it also moves the SAME header and footer cells by the
	 * distance `pageShift()` computes, on scroll and resize (one
	 * requestAnimationFrame per frame at most). Nothing is cloned and
	 * nothing is focusable that was not: the header a screen reader reads
	 * is the header that moves.
	 */
	Instance.prototype.applyPageStick = function () {
		var self = this;

		if ( this.pageStick ) {
			this.pageStick();
			return;
		}

		if ( this.pageOffset > 0 && this.root.style ) {
			this.root.style.setProperty( '--o4dt-page-offset', this.pageOffset + 'px' );
		}

		var queued = false;
		var frame = window.requestAnimationFrame || function ( fn ) {
			return window.setTimeout( fn, 16 );
		};
		this.pageStick = function () {
			if ( queued ) {
				return;
			}
			queued = true;
			frame( function () {
				queued = false;
				self.updatePageStick();
			} );
		};

		if ( window.addEventListener ) {
			window.addEventListener( 'scroll', this.pageStick, { passive: true } );
			window.addEventListener( 'resize', this.pageStick );
		}
		if ( 'function' === typeof window.ResizeObserver ) {
			new window.ResizeObserver( this.pageStick ).observe( this.table );
		}

		this.pageStick();
	};

	Instance.prototype.updatePageStick = function () {
		var table = this.table;
		var root = this.root;
		var head = table.tHead;
		var foot = this.fixedFoot && ! this.fixedHeader ? table.tFoot : null;
		var headH = 0;

		if ( ! root.style || ! table.style ) {
			return;
		}

		if ( head ) {
			[].forEach.call( head.rows, function ( row ) {
				row.style.setProperty( '--o4dt-head-top', headH + 'px' );
				headH += row.offsetHeight;
			} );
		}
		headH = this.pageHeader ? headH : 0;
		var footH = foot ? foot.offsetHeight : 0;
		root.style.setProperty( '--o4dt-head-h', headH + 'px' );
		root.style.setProperty( '--o4dt-foot-h', footH + 'px' );

		if ( window.getComputedStyle ) {
			var node = root;
			var bg = '';
			while ( node && node.nodeType === 1 ) {
				var color = window.getComputedStyle( node ).backgroundColor;
				if ( color && 'transparent' !== color && 'rgba(0, 0, 0, 0)' !== color ) {
					bg = color;
					break;
				}
				node = node.parentNode;
			}
			root.style.setProperty( '--o4dt-page-bg', bg || '#fff' );
		}

		// Only a table inside the box needs moving; CSS sticky does the rest.
		var boxed = table.parentNode && table.parentNode !== root && /(^|\s)o4dt-scroller(\s|$)/.test( table.parentNode.className || '' );
		var shift = { head: 0, foot: 0 };
		if ( boxed && table.getBoundingClientRect ) {
			var rect = table.getBoundingClientRect();
			var stickTop = window.getComputedStyle ? parseFloat( window.getComputedStyle( root ).scrollMarginTop ) || 0 : 0;
			shift = pageShift( {
				top: rect.top,
				bottom: rect.bottom,
				headH: headH,
				footH: footH,
				stickTop: stickTop,
				viewH: window.innerHeight || ( document.documentElement ? document.documentElement.clientHeight : 0 ) || 0
			} );
		}
		table.style.setProperty( '--o4dt-page-shift', shift.head + 'px' );
		table.style.setProperty( '--o4dt-foot-shift', shift.foot + 'px' );
	};

	Instance.prototype.group = function ( key ) {
		this.groupBy = key || '';
		this.refresh();
	};

	/**
	 * Where a row stands against the active search term:
	 *   tier 2 -- exact substring of entry.search (today's only behaviour;
	 *             still the ONLY tier when data-fuzzy is off, because the
	 *             fallback below is gated on this.fuzzy);
	 *   tier 1 -- fuzzy fallback: every token of the term subsequence-matches
	 *             entry.search with bounded gaps, scored by consecutive runs;
	 *   null   -- no match at either tier.
	 *
	 * Pure function of (this.query, this.fuzzy, entry.search): called from
	 * matches() AND again from refresh()'s ranking without caching, because
	 * recomputing a bounded-gap scan over a short joined string is cheaper
	 * than keeping a per-query score cache correct across debounce, filter
	 * and sort changes.
	 */
	Instance.prototype.searchRank = function ( entry ) {
		if ( ! this.query ) {
			return { tier: 2, score: 0 };
		}

		if ( entry.search.indexOf( this.query ) !== -1 ) {
			return { tier: 2, score: 0 };
		}

		if ( ! this.fuzzy ) {
			return null;
		}

		var score = fuzzyScore( this.query, entry.search );
		return score > 0 ? { tier: 1, score: score } : null;
	};

	Instance.prototype.matches = function ( entry ) {
		if ( this.query && null === this.searchRank( entry ) ) {
			return false;
		}

		var keys = Object.keys( this.filters );

		for ( var i = 0; i < keys.length; i++ ) {
			var key = keys[ i ];
			var spec = this.filters[ key ];
			var value = entry.values[ key ];

			if ( 'text' === spec.type && String( value ).indexOf( spec.value.toLowerCase() ) === -1 ) {
				return false;
			}
			if ( 'range' === spec.type ) {
				var n = parseFloat( value );
				if ( '' !== spec.min && n < parseFloat( spec.min ) ) {
					return false;
				}
				if ( '' !== spec.max && n > parseFloat( spec.max ) ) {
					return false;
				}
			}
			if ( 'select' === spec.type && spec.values.length && spec.values.indexOf( String( value ) ) === -1 ) {
				return false;
			}
		}

		// The combined-conditions builder group ANDs with everything above:
		// (search) AND (per-column filters) AND (ALL/ANY of the builder's
		// own conditions). An empty condition list imposes nothing -- the
		// freshly opened panel's one blank "contains" row matches every row.
		// A plain loop rather than some()/every() so ANY can short-circuit
		// on the first hit and ALL on the first miss, exactly like the
		// per-column loop above.
		if ( this.builderConditions.length ) {
			// ALL starts satisfied and is falsified by the first miss; ANY
			// starts unsatisfied and is proven by the first hit.
			var satisfied = 'all' === this.builderCombine;

			for ( var c = 0; c < this.builderConditions.length; c++ ) {
				var hit = this.conditionMatches( entry, this.builderConditions[ c ] );
				if ( 'any' === this.builderCombine && hit ) {
					satisfied = true;
					break;
				}
				if ( 'all' === this.builderCombine && ! hit ) {
					satisfied = false;
					break;
				}
			}

			if ( ! satisfied ) {
				return false;
			}
		}

		return true;
	};

	/**
	 * One builder condition against one row. Text-family columns compare
	 * against the row's SORT KEY string (entry.values -- the exact value the
	 * existing per-column text filter compares against in matches(), so
	 * "contains" means the same thing in both places). Numeric-family
	 * columns compare TYPED numbers: the row side is entry.values (cents
	 * for currency, YYYYMMDD for date, seconds for time -- buildIndex()'s
	 * data-v path) and the visitor's typed operand goes through
	 * rangeInputValue(), the SAME conversion seam filterControl()'s range
	 * inputs use, never a second copy of the rule. Empty / not empty look
	 * at the CELL'S VISIBLE TEXT, not the sort key: a numeric cell's sort
	 * key cannot represent "blank" (sortValue() folds an empty numeric cell
	 * to 0), while the text the visitor sees can, and does, say nothing.
	 *
	 * cond.op arrives only from collectConditions()'s whitelist, so the
	 * final branches are exhaustive, not speculative.
	 */
	Instance.prototype.conditionMatches = function ( entry, cond ) {
		var col = this.columns.filter( function ( c ) {
			return c.key === cond.column;
		} )[ 0 ];

		// A column key that is not one of this table's visible columns can
		// only come from a forged/stale control; it matches nothing.
		if ( ! col ) {
			return false;
		}

		if ( 'empty' === cond.op || 'notEmpty' === cond.op ) {
			var cell = entry.tr.querySelector( '[data-c="' + cond.column + '"]' );
			var isEmpty = cell ? '' === text( cell ) : true;
			return 'empty' === cond.op ? isEmpty : ! isEmpty;
		}

		if ( isNumericType( col.type ) ) {
			var typed = parseFloat( entry.values[ cond.column ] );
			var operand = parseFloat( rangeInputValue( col, cond.value ) );

			// A BLANK operand makes the comparison inert (matches every row):
			// the same no-op rule a blank "contains" already follows, and what
			// keeps the freshly added -- or just re-columned -- condition row
			// from blanking the table before the visitor types. The native
			// number/date/time inputs keep unparseable non-empty values out
			// of the happy path, so NaN here means blank. A row whose own
			// typed value is unparseable, on the other hand, cannot satisfy a
			// comparison and matches nothing.
			if ( isNaN( operand ) ) {
				return true;
			}
			if ( isNaN( typed ) ) {
				return false;
			}
			if ( 'eq' === cond.op ) {
				return typed === operand;
			}
			if ( 'gt' === cond.op ) {
				return typed > operand;
			}
			if ( 'gte' === cond.op ) {
				return typed >= operand;
			}
			if ( 'lt' === cond.op ) {
				return typed < operand;
			}
			return typed <= operand;
		}

		var hay = String( entry.values[ cond.column ] || '' );
		var needle = String( cond.value || '' ).toLowerCase();

		if ( 'contains' === cond.op ) {
			return hay.indexOf( needle ) !== -1;
		}
		if ( 'notContains' === cond.op ) {
			return hay.indexOf( needle ) === -1;
		}
		if ( 'equals' === cond.op ) {
			return hay === needle;
		}
		// startsWith via indexOf -- never a RegExp built from the term.
		return hay.indexOf( needle ) === 0;
	};

	Instance.prototype.refresh = function () {
		/* Server mode: every state change funnels into ONE debounced page
		   fetch -- the server owns filtering, sorting and pagination, and
		   applyServerResponse() redraws the furniture when the page lands.
		   The local matching engine below never runs for a fetched table. */
		if ( this.serverActive() ) {
			this.scheduleServerFetch();
			return;
		}

		/* Merge spans (the merged-cells slice): the resting view keeps the
		   server-baked rowspans; the first state change that would reorder,
		   hide or slice rows flattens them into per-row cells first, so
		   sort/filter/page run on the flat grid where they are exact. */
		if ( this.spans && this.spanReshape() ) {
			this.flattenSpans();
		}

		var visible = this.index.filter( this.matches, this );

		/* Fuzzy relevance ranking (data-fuzzy only): when the fallback put
		   ANY tier-1 row into the visible set, order the page exact-substring
		   rows first, then fuzzy rows by consecutive-run score, then by
		   original row index -- the full deterministic order the feature
		   promises. Deliberately skipped when a visitor sort is active: an
		   explicit sort is an instruction about order and wins over implicit
		   relevance ranking (the fuzzy tiers still gate WHICH rows are
		   visible; only their ordering is left to the sort). `visible` is
		   already a fresh array from filter(), so this in-place sort cannot
		   disturb this.index. */
		if ( this.query && this.fuzzy && ! this.sorts.length && visible.some( isFuzzyTier, this ) ) {
			visible.sort( fuzzyOrder.bind( this ) );
		}

		if ( this.sorts.length ) {
			visible = visible.slice().sort( this.compare.bind( this ) );
		}

		this.total = visible.length;

		var start = 0 === this.pageSize ? 0 : ( this.current - 1 ) * this.pageSize;
		var end = 0 === this.pageSize ? visible.length : start + this.pageSize;
		var page = visible.slice( start, end );

		/* The page-scoped export (dt#20 remainder) prints/exports exactly
		   THESE entries -- whatever refresh() just drew -- so the file can
		   never disagree with the screen about what "this page" was. */
		this.pageEntries = page;

		/* Rows are DETACHED and re-appended, never destroyed -- the enhancer
		   can always restore what it hid. */
		var frag = document.createDocumentFragment();
		var lastGroup = null;
		var self = this;

		page.forEach( function ( entry ) {
			if ( self.groupBy ) {
				var g = entry.values[ self.groupBy ];
				if ( g !== lastGroup ) {
					lastGroup = g;
					frag.appendChild( self.groupHeader( g, visible ) );
				}
			}
			frag.appendChild( entry.tr );
			if ( entry.detail ) {
				frag.appendChild( entry.detail );
			}
		} );

		this.tbody.innerHTML = '';
		this.tbody.appendChild( frag );
		this.renderPager();
		this.renderLiveCounts();
	};

	Instance.prototype.groupHeader = function ( value, all ) {
		var count = all.filter( function ( e ) {
			return e.values[ this.groupBy ] === value;
		}, this ).length;

		var tr = document.createElement( 'tr' );
		tr.className = 'o4dt-group-header';
		var td = document.createElement( 'td' );
		// P01: when the editing UI injected its actions column, group
		// headers span it too or the group's label lands one cell short.
		td.setAttribute( 'colspan', String( this.columns.length + ( this.editColumn ? 1 : 0 ) ) );

		/* A real <button>, not a click handler on plain text -- the SAME fix
		   .o4dt-sort above already establishes for the sortable header. A
		   button is natively keyboard-operable (focusable by Tab, activates
		   on Enter/Space, and the browser turns that activation into a
		   normal 'click' event), so the delegated listener in bind() below
		   needs no separate keydown handling; it already reacts to 'click'.
		   Before this, a group header toggled on mouse click only -- there
		   was no way to focus it at all from the keyboard. */
		var button = document.createElement( 'button' );
		button.type = 'button';
		button.className = 'o4dt-group-toggle';
		button.setAttribute( 'aria-expanded', 'true' );
		button.textContent = value + ' (' + count + ')';

		td.appendChild( button );
		tr.appendChild( td );

		return tr;
	};

	Instance.prototype.renderControls = function () {
		var bar = document.createElement( 'div' );
		bar.className = 'o4dt-controls';
		var self = this;

		if ( '1' === this.root.getAttribute( 'data-search' ) ) {
			var label = document.createElement( 'label' );
			label.className = 'o4dt-search';
			label.textContent = '';
			var input = document.createElement( 'input' );
			input.type = 'search';
			input.className = 'o4dt-search-input';
			input.setAttribute( 'aria-label', 'Search this table' );
			input.placeholder = 'Search…';
			input.addEventListener( 'input', function () {
				self.search( this.value );
			} );
			label.appendChild( input );
			bar.appendChild( label );
		}

		this.renderPageLength( bar );

		/* The builder's toggle lives HERE, beside search and exports, but the
		   panel it opens is built by renderBuilder() below -- the toggle is
		   stored so that method can wire the click handler once its target
		   exists. Created only when the server flagged the table
		   data-filter-builder="1"; a control with no consumer does not ship. */
		if ( this.filterBuilder ) {
			this.builderToggle = document.createElement( 'button' );
			this.builderToggle.type = 'button';
			this.builderToggle.className = 'o4dt-builder-toggle';
			this.builderToggle.setAttribute( 'aria-expanded', 'false' );
			this.builderToggle.setAttribute( 'aria-controls', this.builderPanelId );
			this.builderToggle.textContent = dtString( 'filters' );
			bar.appendChild( this.builderToggle );
		}

		/* Export buttons render ONLY when the per-table setting says so -- a
		   control with no consumer does not ship. */
		var exportKinds = ( this.root.getAttribute( 'data-exports' ) || '' )
			.split( ',' )
			.filter( Boolean );
		exportKinds.forEach( function ( kind ) {
			var button = document.createElement( 'button' );
			button.type = 'button';
			button.className = 'o4dt-export';
			/* The print button names the honest PDF story (dt#20 remainder):
			   the browser's own Save-as-PDF IS the PDF path; there is no
			   server-side PDF generation to promise. */
			button.textContent = { csv: 'CSV', copy: 'Copy', print: 'Print / PDF' }[ kind ] || kind;
			button.addEventListener( 'click', function () {
				if ( 'csv' === kind ) {
					self.exportCsv();
				} else if ( 'copy' === kind ) {
					self.copy();
				} else {
					self.print();
				}
			} );
			bar.appendChild( button );
		} );

		/* The export scope select (dt#20 remainder), rendered ONLY when both
		   of its options can actually be honoured, by the same "a control
		   with no consumer does not ship" rule the buttons above follow:
		   - A server-mode embed holds ONE fetched page by design -- "all
		     matching rows" is the managed public-tables surface's job, not
		     this embed's -- and its export already IS "this page". Offering
		     a second scope there would be a control that changes nothing,
		     so server-mode embeds do not get the select at all.
		   - With only print enabled there is no file/copy scope to choose;
		   - print itself is deliberately NOT scope-driven: it renders the
		     CURRENT view (what the visitor sees), which is the only honest
		     answer for a printout. */
		if ( ! this.serverActive() && ( -1 !== exportKinds.indexOf( 'csv' ) || -1 !== exportKinds.indexOf( 'copy' ) ) ) {
			this.scopeSelect = document.createElement( 'select' );
			this.scopeSelect.className = 'o4dt-export-scope';
			this.scopeSelect.setAttribute( 'aria-label', dtString( 'exportScopeLabel' ) );
			[ [ 'all', 'exportScopeAll' ], [ 'page', 'exportScopePage' ] ].forEach( function ( pair ) {
				var option = document.createElement( 'option' );
				option.value = pair[ 0 ];
				option.textContent = dtString( pair[ 1 ] );
				self.scopeSelect.appendChild( option );
			} );
			this.scopeSelect.value = this.exportScope;
			this.scopeSelect.addEventListener( 'change', function () {
				self.exportScope = normalizeExportScope( this.value );
				rememberExportScope( self.exportScope );
			} );
			bar.appendChild( this.scopeSelect );
		}

		this.root.insertBefore( bar, this.root.firstChild );

		this.pager = document.createElement( 'nav' );
		this.pager.className = 'o4dt-pager';
		this.pager.setAttribute( 'aria-label', 'Table pagination' );
		this.root.appendChild( this.pager );
	};

	/**
	 * The visitor rows-per-page chooser (dt#3): a visibly labelled native
	 * <select> in the controls bar, built here and nowhere else -- the
	 * server emits only the closed list (data-page-lengths), so a no-JS
	 * visitor never meets a control that cannot work.
	 *
	 * Drawn only when it can change something, by the same "a control with
	 * no consumer does not ship" rule the export buttons follow:
	 * - the list must parse and must contain the size the table opened
	 *   with (perPageFor() in server mode -- what the route was really
	 *   asked for), or the select would misreport the page on screen;
	 * - the WHOLE table must hold more rows than the smallest choice (the
	 *   pre-filter count, so filtering never makes the menu jump in and out
	 *   of the bar); with fewer, every choice shows the same rows.
	 *
	 * A change re-pages from page 1 through setPageSize(), which keeps the
	 * search term, filters, builder conditions and sorts exactly as they
	 * were. In server mode that refresh is the ordinary debounced page
	 * fetch with the new per_page, which the parse above already bounded to
	 * the route's limit. The choice is not written to the URL view state:
	 * that state carries no paging (not even the page number), so adding
	 * the size alone would restore a size onto page 1 of a different view.
	 *
	 * It IS remembered in the visitor's own browser (dt#29,
	 * rememberPageLength()), and restored here before the first draw when
	 * the table's current menu still offers it. A server-mode table then
	 * owes one fetch (its first page was rendered at the admin's size), so
	 * the restore raises restoredPageSize, which hasVisitorState() reads.
	 *
	 * @param {HTMLElement} bar The controls bar.
	 */
	Instance.prototype.renderPageLength = function ( bar ) {
		var server = this.serverActive();
		var lengths = parsePageLengths( this.pageLengthsRaw, server );
		var current = server ? this.perPageFor() : this.pageSize;
		if ( lengths.length < 2 || -1 === lengths.indexOf( current ) ) {
			return;
		}

		var smallest = 0;
		lengths.forEach( function ( n ) {
			if ( n > 0 && ( 0 === smallest || n < smallest ) ) {
				smallest = n;
			}
		} );
		var whole = this.index.length;
		if ( server && this.serverTotal > 0 ) {
			whole = this.serverTotal;
		}
		if ( 0 === smallest || whole <= smallest ) {
			return;
		}

		var self = this;
		this.pageLengths = lengths;

		var remembered = restorePageLength( this.id, lengths );
		if ( null !== remembered && remembered !== current ) {
			this.pageSize = remembered;
			current = server ? this.perPageFor() : this.pageSize;
			this.restoredPageSize = true;
		}

		var label = document.createElement( 'label' );
		label.className = 'o4dt-page-length';
		var caption = document.createElement( 'span' );
		caption.textContent = dtString( 'pageLengthLabel' );
		label.appendChild( caption );

		var select = document.createElement( 'select' );
		select.className = 'o4dt-page-length-select';
		lengths.forEach( function ( n ) {
			var option = document.createElement( 'option' );
			option.value = String( n );
			option.textContent = 0 === n ? dtString( 'pageLengthAll' ) : String( n );
			select.appendChild( option );
		} );
		select.value = String( current );
		select.addEventListener( 'change', function () {
			var n = parseInt( this.value, 10 );
			if ( -1 === self.pageLengths.indexOf( n ) ) {
				this.value = String( server ? self.perPageFor() : self.pageSize );
				return;
			}
			rememberPageLength( self.id, n );
			self.setPageSize( n );
			self.beacon( 'interaction' );
		} );

		label.appendChild( select );
		bar.appendChild( label );
		this.pageLengthSelect = select;
	};

	/**
	 * One bar of per-column filter controls, immediately above the table.
	 * Only a column the server marked filterable gets a control at all --
	 * `col.filter` is '' unless the <th> carried `data-filter` (constructor,
	 * above), so a column with no `data-filter` renders nothing here, the
	 * same "a control with no consumer does not ship" rule renderControls()
	 * already applies to the export buttons. Every control calls the
	 * EXISTING filter()/matches() contract; nothing here changes how a
	 * filter is evaluated, only how one gets set -- and refresh() already
	 * runs matches() (search + filters) before compare() (sort) before
	 * slicing the page, so a filter set from here automatically composes
	 * with whatever search term and sort are already active, and the pager
	 * (renderPager(), called at the end of refresh()) already paginates
	 * `this.total`, which refresh() sets from the FILTERED array -- not the
	 * original this.index.length.
	 */
	Instance.prototype.renderFilters = function () {
		/* The per-column controls evaluate LOCALLY (filter()/matches()), so a
		   server-mode table -- whose rows the server chooses -- cannot honor
		   them; they are not rendered rather than rendered and silently
		   inert. The builder panel and the search box ARE offered: both
		   travel to the server query. */
		if ( this.serverActive() ) {
			return;
		}

		var filterable = this.columns.filter( function ( col ) {
			return '' !== col.filter;
		} );

		if ( ! filterable.length ) {
			return;
		}

		var bar = document.createElement( 'div' );
		bar.className = 'o4dt-filters';

		filterable.forEach( function ( col ) {
			bar.appendChild( this.filterControl( col ) );
		}, this );

		this.root.insertBefore( bar, this.table );
	};

	/**
	 * Builds one labelled control for `col`, wired straight to filter().
	 * `col.filter` can only ever be 'text', 'range' or 'select' -- the three
	 * shapes `ColumnDef::filter_style()` (PHP) is constrained to, and the
	 * only three `matches()` above knows how to compare -- so the final
	 * branch here is a plain text-box fallback for defensive symmetry with
	 * the rest of this file (e.g. `Ops404DataTables.init`'s own try/catch
	 * around a whole instance), not a style this build can actually emit.
	 *
	 * Each control's accessible name NAMES THE COLUMN (`aria-label`), the
	 * same pattern already used for the search box above
	 * (`aria-label="Search this table"`). Every string that reaches the DOM
	 * here goes through `textContent`, `setAttribute()`, or an IDL property
	 * (`.placeholder`, `.value`) -- never `innerHTML` -- so a column label
	 * containing `<` or `&` lands as literal text, not markup. Text and
	 * range fire debounced (300ms, same as search()); a keystroke in either
	 * would otherwise re-run matches() over the whole index on every
	 * character. A select is one discrete change, not a keystroke stream, so
	 * it fires immediately.
	 *
	 * CLOSED, was an open limitation left by the task that first built this
	 * control (see this task's own follow-up report): matches() compares a
	 * 'range' spec's min/max against `entry.values[col.key]` -- the
	 * column's SORT KEY (buildIndex()/sortValue() above), not its display
	 * text, and those two are NOT the same value for Currency (integer
	 * CENTS -- TypeCaster::sort_key()'s CURRENCY case, `Money::to_cents()`)
	 * or Date/Time (YYYYMMDD digits / seconds-since-midnight). A plain
	 * Number column's sort key IS its displayed value, so typing "15"
	 * always behaved exactly as expected there -- that case is unchanged.
	 *
	 * `col.type` (read from the `data-type` attribute the constructor
	 * above already parses -- `Frontend\Renderer::head()`'s own comment)
	 * now tells this function which conversion applies, and
	 * `rangeInputValue()` performs it BEFORE the spec ever reaches
	 * filter()/matches() -- neither of which changed, so text/select
	 * filters and every other column are unaffected. Date and Time also
	 * switch from free-text number inputs to native `<input type="date">` /
	 * `<input type="time">`, which both improves accessibility (a real
	 * picker, not asking a visitor to know an internal encoding) and
	 * guarantees an unambiguous value format to convert from -- see
	 * rangeInputValue()'s own docblock.
	 */
	Instance.prototype.filterControl = function ( col ) {
		var self = this;

		if ( 'range' === col.filter ) {
			var rangeWrap = document.createElement( 'span' );
			rangeWrap.className = 'o4dt-filter o4dt-filter-range';

			/* Date and Time get a real native picker -- both a better input
			   for a visitor (no need to know an internal encoding) and an
			   unambiguous value format for rangeInputValue() to convert from
			   (see that function's own docblock). Currency stays a number
			   input: a dollar amount is still a number to type, it just needs
			   converting to minor units before it reaches filter(). */
			var inputType = { date: 'date', time: 'time' }[ col.type ] || 'number';

			var min = document.createElement( 'input' );
			min.type = inputType;
			min.className = 'o4dt-filter-input o4dt-filter-min';
			min.setAttribute( 'aria-label', 'Minimum ' + col.label );

			var max = document.createElement( 'input' );
			max.type = inputType;
			max.className = 'o4dt-filter-input o4dt-filter-max';
			max.setAttribute( 'aria-label', 'Maximum ' + col.label );

			if ( 'number' === inputType ) {
				min.step = 'any';
				min.placeholder = 'Min';
				max.step = 'any';
				max.placeholder = 'Max';
			}

			/* One shared debounced emitter for BOTH inputs -- see debounce()'s
			   own docblock for why min and max must not each get their own
			   timer. Blank/blank clears the filter entirely (filter()
			   accepts a falsy spec for exactly this) rather than leaving a
			   no-op {min:'',max:''} spec sitting in this.filters forever.
			   rangeInputValue() converts each bound into the column's
			   SORT-KEY units right here, once per debounced emit -- not
			   inside matches(), which runs once per row and would otherwise
			   redo the same conversion on every entry in the table for every
			   keystroke. */
			var emitRange = debounce( function () {
				var spec = ( '' === min.value && '' === max.value )
					? null
					: { type: 'range', min: rangeInputValue( col, min.value ), max: rangeInputValue( col, max.value ) };
				self.filter( col.key, spec );
			}, 300 );
			min.addEventListener( 'input', emitRange );
			max.addEventListener( 'input', emitRange );

			rangeWrap.appendChild( min );
			rangeWrap.appendChild( max );
			return rangeWrap;
		}

		if ( 'select' === col.filter ) {
			var selectWrap = document.createElement( 'label' );
			selectWrap.className = 'o4dt-filter o4dt-filter-select';

			var select = document.createElement( 'select' );
			select.className = 'o4dt-filter-input';
			select.setAttribute( 'aria-label', 'Filter ' + col.label );

			var allOption = document.createElement( 'option' );
			allOption.value = '';
			allOption.textContent = 'All';
			select.appendChild( allOption );

			this.distinctValues( col ).forEach( function ( entry ) {
				var option = document.createElement( 'option' );
				option.value = entry.value;
				option.textContent = entry.label;
				select.appendChild( option );
			} );

			/* A single-value dropdown, not a multi-select: matches()'s
			   'select' spec is a VALUES ARRAY ({type:'select',values:[]}) so
			   the engine already supports picking several, but a native
			   <select multiple> needs ctrl/cmd-click to choose more than
			   one -- poor default UX and no clearer to a keyboard user than
			   a single choice. Driving that same array-shaped spec with a
			   zero- or one-element array is a UI choice, not a matches()
			   change: '' selected sends null (clears), anything else sends
			   exactly one value. */
			select.addEventListener( 'change', function () {
				self.filter( col.key, '' === select.value ? null : { type: 'select', values: [ select.value ] } );
			} );

			selectWrap.appendChild( select );
			return selectWrap;
		}

		var textWrap = document.createElement( 'label' );
		textWrap.className = 'o4dt-filter o4dt-filter-text';

		var input = document.createElement( 'input' );
		input.type = 'search';
		input.className = 'o4dt-filter-input';
		input.setAttribute( 'aria-label', 'Filter ' + col.label );
		input.placeholder = col.label;

		var emitText = debounce( function () {
			self.filter( col.key, { type: 'text', value: input.value } );
		}, 300 );
		input.addEventListener( 'input', emitText );

		textWrap.appendChild( input );
		return textWrap;
	};

	/**
	 * Distinct values for a 'select' filter, read from the SAME `this.index`
	 * buildIndex() already built -- not a second pass over the DOM's
	 * data-v/text contract. `col.numeric` is the exact flag buildIndex()
	 * used (via sortValue()) to decide whether `entry.values[col.key]` is a
	 * parsed float or a lower-cased string, so sorting and stringifying it
	 * here with that SAME flag stays self-consistent with what matches()
	 * compares a selected option's value against later (its own 'select'
	 * branch: `spec.values.indexOf( String( value ) )`).
	 */
	Instance.prototype.distinctValues = function ( col ) {
		var seen = {};
		var out = [];

		this.index.forEach( function ( entry ) {
			var value = entry.values[ col.key ];
			var key = String( value );

			if ( Object.prototype.hasOwnProperty.call( seen, key ) ) {
				return;
			}
			seen[ key ] = true;

			var cell = entry.tr.querySelector( '[data-c="' + col.key + '"]' );
			out.push( { value: key, label: cell ? text( cell ) : key } );
		} );

		out.sort( function ( a, b ) {
			return col.numeric ? parseFloat( a.value ) - parseFloat( b.value ) : a.label.localeCompare( b.label );
		} );

		return out;
	};

	/* ------------------------------------------------------------------ *
	 * Combined-conditions filter builder (issue dt#7). Entirely           *
	 * client-side: the panel, its rows and the toggle button are built    *
	 * here and only when the wrapper carries data-filter-builder="1".     *
	 * A no-JS visitor gets the plain server markup plus that flag and     *
	 * nothing else.                                                       *
	 * ------------------------------------------------------------------ */

	/**
	 * The panel: an ALL/ANY combine select, an add-condition button, the
	 * condition rows and the live "N of M rows" count. Starts HIDDEN behind
	 * the toggle button renderControls() placed in the controls bar; hiding
	 * is visibility only -- active conditions keep applying while collapsed,
	 * and the count paragraph inside the panel keeps telling the truth
	 * about them the moment it is reopened.
	 *
	 * Opens with ONE blank condition row so the panel is never a wall of
	 * labels with nothing to act on; a blank "contains" condition matches
	 * every row (matches()'s empty-list no-op rule), so opening the panel
	 * never changes what the visitor sees until they type.
	 */
	Instance.prototype.renderBuilder = function () {
		if ( ! this.filterBuilder ) {
			return;
		}

		var self = this;

		var panel = document.createElement( 'div' );
		panel.className = 'o4dt-builder';
		panel.id = this.builderPanelId;
		panel.hidden = true;

		var combine = document.createElement( 'select' );
		combine.className = 'o4dt-builder-combine';
		combine.setAttribute( 'aria-label', dtString( 'combineLabel' ) );

		[ [ 'all', 'combineAll' ], [ 'any', 'combineAny' ] ].forEach( function ( pair ) {
			var option = document.createElement( 'option' );
			option.value = pair[ 0 ];
			option.textContent = dtString( pair[ 1 ] );
			combine.appendChild( option );
		} );

		combine.addEventListener( 'change', function () {
			self.builderCombine = 'any' === combine.value ? 'any' : 'all';
			self.builderChanged();
		} );

		var add = document.createElement( 'button' );
		add.type = 'button';
		add.className = 'o4dt-builder-add';
		add.textContent = dtString( 'addCondition' );
		add.addEventListener( 'click', function () {
			self.addCondition();
		} );

		var head = document.createElement( 'div' );
		head.className = 'o4dt-builder-head';
		head.appendChild( combine );
		head.appendChild( add );
		panel.appendChild( head );

		this.builderRows = document.createElement( 'div' );
		this.builderRows.className = 'o4dt-builder-conditions';
		panel.appendChild( this.builderRows );

		this.builderCount = document.createElement( 'p' );
		this.builderCount.className = 'o4dt-builder-count';
		this.builderCount.setAttribute( 'aria-live', 'polite' );
		panel.appendChild( this.builderCount );

		this.root.insertBefore( panel, this.table );

		if ( this.builderToggle ) {
			this.builderToggle.addEventListener( 'click', function () {
				var opening = panel.hidden;
				panel.hidden = ! opening;
				self.builderToggle.setAttribute( 'aria-expanded', opening ? 'true' : 'false' );
			} );
		}

		this.addCondition();
	};

	/**
	 * One condition row: column select (every VISIBLE column -- the builder
	 * is not limited to columns with a per-column filter control), operator
	 * select (per the column's type family), value input and a remove
	 * button. Selects fire immediately (a discrete choice, the same rule
	 * filterControl() gives its select); the value input is debounced 300ms
	 * exactly like the per-column text filter. Everything is built with
	 * createElement/textContent/setAttribute -- column labels and typed
	 * values land as inert text, never markup.
	 *
	 * The optional `seed` ({column, op, value}) pre-populates the row --
	 * used by saved-preset chips and URL-restored state, which program the
	 * panel exactly as a visitor's clicks would.
	 */
	Instance.prototype.addCondition = function ( seed ) {
		if ( ! this.filterBuilder ) {
			return;
		}

		var self = this;
		var row = document.createElement( 'div' );
		row.className = 'o4dt-builder-row';

		var column = document.createElement( 'select' );
		column.className = 'o4dt-builder-column';
		column.setAttribute( 'aria-label', dtString( 'columnLabel' ) );
		this.columns.forEach( function ( col ) {
			var option = document.createElement( 'option' );
			option.value = col.key;
			option.textContent = col.label;
			column.appendChild( option );
		} );
		if ( seed && this.columns.some( function ( col ) { return col.key === seed.column; } ) ) {
			column.value = seed.column;
		}

		var operator = document.createElement( 'select' );
		operator.className = 'o4dt-builder-operator';
		operator.setAttribute( 'aria-label', dtString( 'operatorLabel' ) );

		var value = document.createElement( 'input' );
		value.className = 'o4dt-builder-value';
		value.setAttribute( 'aria-label', dtString( 'valueLabel' ) );

		var remove = document.createElement( 'button' );
		remove.type = 'button';
		remove.className = 'o4dt-builder-remove';
		remove.setAttribute( 'aria-label', dtString( 'removeCondition' ) );
		// A glyph, not a word -- the translatable meaning is the aria-label.
		remove.textContent = '\u00d7';

		/* Rebuild the operator menu and value input shape for whatever
		   column is selected, the same type-aware shape filterControl()
		   already derives: numeric-family columns compare through
		   rangeInputValue(), so the value input is the native picker that
		   conversion expects (date/time pickers, number otherwise); every
		   other column gets free text. Emptiness operators take no operand,
		   so the input is disabled while one is selected rather than left
		   as a dead-looking editable field. In SERVER mode the menus are
		   the server-answerable subset (SERVER_*_OPS above): an operator
		   the typed index cannot answer exactly is not offered there. */
		var syncRow = function () {
			var col = self.columns.filter( function ( c ) {
				return c.key === column.value;
			} )[ 0 ];
			var numeric = !! col && isNumericType( col.type );
			var ops = self.serverActive()
				? ( numeric ? SERVER_NUMERIC_OPS : SERVER_TEXT_OPS )
				: ( numeric ? BUILDER_NUMERIC_OPS : BUILDER_TEXT_OPS );

			while ( operator.firstChild ) {
				operator.removeChild( operator.firstChild );
			}

			ops.forEach( function ( pair ) {
				var option = document.createElement( 'option' );
				option.value = pair[ 0 ];
				option.textContent = dtString( pair[ 1 ] );
				operator.appendChild( option );
			} );

			if ( seed && -1 !== ops.map( function ( pair ) { return pair[ 0 ]; } ).indexOf( seed.op ) ) {
				operator.value = seed.op;
			}

			if ( 'number' === value.getAttribute( 'type' ) || 'date' === value.getAttribute( 'type' ) || 'time' === value.getAttribute( 'type' ) ) {
				value.value = '';
			}
			value.type = numeric ? ( { date: 'date', time: 'time' }[ col.type ] || 'number' ) : 'search';
			if ( 'number' === value.type ) {
				value.step = 'any';
			}
			if ( seed && 'string' === typeof seed.value ) {
				value.value = seed.value;
			}
			value.disabled = 'empty' === operator.value || 'notEmpty' === operator.value;
		};

		column.addEventListener( 'change', function () {
			syncRow();
			self.builderChanged();
		} );
		operator.addEventListener( 'change', function () {
			value.disabled = 'empty' === operator.value || 'notEmpty' === operator.value;
			self.builderChanged();
		} );

		var emitValue = debounce( function () {
			self.builderChanged();
		}, 300 );
		value.addEventListener( 'input', emitValue );

		remove.addEventListener( 'click', function () {
			if ( row.parentNode ) {
				row.parentNode.removeChild( row );
			}
			self.builderChanged();
		} );

		row.appendChild( column );
		row.appendChild( operator );
		row.appendChild( value );
		row.appendChild( remove );
		this.builderRows.appendChild( row );

		syncRow();
	};

	/**
	 * Reads the condition rows back out of the DOM -- the DOM is the single
	 * source of truth, the same stance the per-column controls take (their
	 * specs are rebuilt from their inputs on every emit). Anything malformed
	 * (a row missing its selects, an operator outside the two menus) is
	 * skipped, so a stale or forged value can never reach the matching
	 * engine.
	 *
	 * @return Array<{column:string, op:string, value:string}>
	 */
	Instance.prototype.collectConditions = function () {
		var conditions = [];

		if ( ! this.builderRows ) {
			return conditions;
		}

		[].forEach.call( this.builderRows.children, function ( row ) {
			var columnSelect = row.querySelector( '.o4dt-builder-column' );
			var operatorSelect = row.querySelector( '.o4dt-builder-operator' );
			var valueInput = row.querySelector( '.o4dt-builder-value' );

			if ( ! columnSelect || ! operatorSelect ) {
				return;
			}
			if ( -1 === BUILDER_ALL_OPS.indexOf( operatorSelect.value ) ) {
				return;
			}

			conditions.push( {
				column: columnSelect.value,
				op: operatorSelect.value,
				value: valueInput ? valueInput.value : ''
			} );
		} );

		return conditions;
	};

	/**
	 * The builder's single emit path, the exact contract filter()/search()
	 * already established: recompute state, reset to page 1, refresh, and
	 * count one interaction on the usage beacon.
	 */
	Instance.prototype.builderChanged = function () {
		if ( this.refusePageGrid() ) {
			return;
		}
		this.builderConditions = this.collectConditions();
		this.current = 1;
		this.refresh();
		this.syncUrl();
		this.updatePresetChips();
		this.beacon( 'interaction' );
	};

	/* ------------------------------------------------------------------ *
	 * Server mode (dt#7 completion). refresh() funnels every visitor      *
	 * action -- search, conditions, sorts, paging -- into ONE debounced   *
	 * fetch of the page route the wrapper named; the SERVER filters,      *
	 * sorts and paginates, and the response replaces the tbody. The       *
	 * client-side matching engine above stays authoritative for           *
	 * client-mode tables and untouched by this path.                      *
	 * ------------------------------------------------------------------ */

	/** True only for a data-mode="server" table that named a page route. */
	Instance.prototype.serverActive = function () {
		return 'server' === this.mode && '' !== this.pageUrl;
	};

	/** Anything a visitor restored from the URL that the first page cannot show. */
	Instance.prototype.hasVisitorState = function () {
		return !!( this.query || this.sorts.length || ( this.filterBuilder && this.builderConditions.length ) || this.restoredPageSize );
	};

	Instance.prototype.perPageFor = function () {
		return 0 === this.pageSize ? SERVER_MAX_PAGE : Math.min( this.pageSize, SERVER_MAX_PAGE );
	};

	/**
	 * The request the client sends. Conditions travel in the SAME shape the
	 * client evaluates locally -- {column, op, value} -- with the value the
	 * visitor TYPED, never pre-converted: the server runs the numeric-family
	 * conversion (QueryValue::normalize, the PHP twin of rangeInputValue()),
	 * so a currency operand is turned into cents exactly once and the two
	 * evaluation paths cannot disagree about units. Blank-valued and
	 * off-menu conditions are dropped rather than sent -- the server would
	 * reject them, and locally they are inert no-ops anyway.
	 */
	Instance.prototype.serverQueryArgs = function () {
		var self = this;
		var conditions = [];
		this.builderConditions.forEach( function ( cond ) {
			if ( conditions.length >= SERVER_MAX_CONDITIONS ) {
				return;
			}
			if ( '' === cond.value || -1 === SERVER_OP_VALUES.indexOf( cond.op ) ) {
				return;
			}
			if ( ! self.columns.some( function ( col ) { return col.key === cond.column; } ) ) {
				return;
			}
			conditions.push( { column: cond.column, op: cond.op, value: cond.value } );
		} );

		var args = {
			page: this.current,
			per_page: this.perPageFor(),
			search: this.query || '',
			combine: 'any' === this.builderCombine ? 'any' : 'all',
			conditions: conditions,
			sorts: this.sorts.map( function ( s ) {
				return { column: s.key, direction: 'desc' === s.dir ? 'desc' : 'asc' };
			} )
		};
		if ( this.serverGeneration ) {
			args.generation = this.serverGeneration;
		}
		return args;
	};

	Instance.prototype.scheduleServerFetch = function () {
		if ( ! this._serverFetch ) {
			this._serverFetch = debounce( this.fetchServerPage.bind( this ), 250 );
		}
		this._serverFetch();
	};

	/**
	 * One page fetch. A 409 means the index is rebuilding; exactly one
	 * deferred retry, then the visitor keeps the page already in the DOM
	 * (degrade-not-die, the same stance the enhancer's own boot takes). All
	 * failures are silent-beyond-a-warning: the server-rendered table is
	 * complete and correct on its own.
	 */
	Instance.prototype.fetchServerPage = function () {
		if ( ! this.pageUrl ) {
			return;
		}
		// The page-scoped grid (dt#29) owns the tbody: a fetch now would
		// replace the rows under the visitor's inputs. Leaving the grid
		// fetches the page fresh (exitGrid -> afterWrite).
		if ( this.gridActive ) {
			return;
		}
		var self = this;
		var sequence = this._serverSequence = ( this._serverSequence || 0 ) + 1;
		// The editing config rides the SAME fetch: when this visitor may
		// write, the page route answers the per-row identity map only for a
		// cookie-authenticated REST call -- and cookie auth on a REST route
		// requires the wp_rest nonce. The nonce is fetched EAGERLY at boot
		// (kickEditingNonce) and cached; by the first page change it has
		// long resolved, so the fetch awaits a cached value. An anonymous
		// visitor has no edit object and fetches exactly as before.
		var send = function ( nonceHeader ) {
			var headers = { 'Content-Type': 'application/json' };
			if ( nonceHeader ) {
				headers['X-WP-Nonce'] = nonceHeader;
			}
			return fetch( self.pageUrl, {
				method: 'POST',
				credentials: 'same-origin',
				cache: 'no-store',
				headers: headers,
				body: JSON.stringify( self.serverQueryArgs() )
			} );
		};
		var head = ( this.edit && 'string' === typeof window.ops404DataTables.ajaxUrl )
			? this.editNonce()
			: null;
		var request = head ? head.then( function ( nonce ) { return send( nonce ); } ) : send( null );
		request.then( function ( response ) {
			if ( 409 === response.status && ! self._serverRetried ) {
				self._serverRetried = true;
				window.setTimeout( function () {
					self.fetchServerPage();
				}, 700 );
				return null;
			}
			self._serverRetried = false;
			if ( ! response.ok ) {
				throw new Error( 'paged table request failed' );
			}
			return response.json();
		} ).then( function ( data ) {
			if ( ! data || self.gridActive || sequence !== self._serverSequence || ! Array.isArray( data.rows ) || 'number' !== typeof data.total ) {
				return;
			}
			self.applyServerResponse( data );
		} ).catch( function () {
			if ( window.console && window.console.warn ) {
				window.console.warn( '404ops Data Tables: the paged table could not be refreshed; showing the last page loaded.' );
			}
		} );
	};

	/**
	 * Adopts a fetched page: the server's row markup (built by the SAME
	 * Renderer::row() that rendered the first page) replaces the tbody, the
	 * index is rebuilt from it, and the fuzzy ranking pass re-orders the
	 * page locally. The server already applied search, conditions and
	 * sorts -- nothing here re-filters.
	 */
	Instance.prototype.applyServerResponse = function ( data ) {
		var self = this;
		this.serverGeneration = 'string' === typeof data.generation ? data.generation : '';
		this.current = 'number' === typeof data.page ? data.page : this.current;
		this.total = data.total;
		// The has_children trigger mode's per-page presence map (dt#8
		// remainder): which rows may carry a child disclosure. Replaced --
		// never merged -- on every fetch; a response without the key reads
		// as "every row may expand", the pre-feature behaviour. Read BEFORE
		// attachChildToggles() below consumes it.
		this.childPresence = data.child_presence && 'object' === typeof data.child_presence && ! Array.isArray( data.child_presence )
			? data.child_presence
			: null;

		// A page change orphans whatever editor the PREVIOUS tbody hosted:
		// close it before the swap (cancelEdit refuses mid-flight, so a
		// 'saving' write keeps owning its cell until its response lands --
		// and that response's afterWrite() schedules another fetch, whose
		// binding pass hands the row its fresh revision).
		this.cancelEdit();

		this.tbody.innerHTML = '';
		var adopted = [];
		data.rows.forEach( function ( row ) {
			var tr = self.parseRowHtml( row && row.html );
			if ( tr ) {
				self.tbody.appendChild( tr );
				adopted.push( tr );
			}
		} );
		this.bindServerEdits( data, adopted );
		this.buildIndex();
		this.orderServerRows();
		// A fetched page's rows are new elements: their child toggles go on
		// AFTER the index rebuild, so the button's glyph never lands in the
		// search text (the same ordering detail.js relies on at init).
		this.attachChildToggles();
		// A view's shown-column subset survives the swap: the new rows carry
		// every visible column, so the active narrowing is re-applied here
		// (no-op when no view narrowed the table).
		this.applyViewColumns();
		this.renderServerPage();

		// The server-mode footer (the merged-cells slice): recomputed sums
		// over the CURRENT filtered set ride every response as ONE additive
		// key ({column key => display string}) and land in the tfoot cells
		// the first render emitted. textContent only -- a sum is data, and
		// no fetched string ever becomes markup here.
		var sums = data && data.footer && 'object' === typeof data.footer && ! Array.isArray( data.footer )
			&& data.footer.sums && 'object' === typeof data.footer.sums && ! Array.isArray( data.footer.sums )
			? data.footer.sums
			: null;
		if ( sums ) {
			var tfoot = this.table.querySelector( 'tfoot' );
			if ( tfoot ) {
				Object.keys( sums ).forEach( function ( key ) {
					var cell = tfoot.querySelector( '[data-c="' + key + '"]' );
					if ( cell ) {
						cell.textContent = String( sums[ key ] );
					}
				} );
			}
		}
	};

	/**
	 * The server's rows arrive as escaped markup from this plugin's own
	 * renderer, parsed through an inert <template> so nothing executes on
	 * the way in. The element is returned detached for the caller to adopt.
	 */
	Instance.prototype.parseRowHtml = function ( html ) {
		if ( 'string' !== typeof html || '' === html ) {
			return null;
		}
		try {
			var template = document.createElement( 'template' );
			template.innerHTML = html;
			return ( template.content || template ).querySelector( 'tr' );
		} catch ( e ) {
			return null;
		}
	};

	/**
	 * Binds the editing affordances to a FETCHED page (server mode + a
	 * config). The fetched markup is byte-identical for every actor -- no
	 * data-rev / data-own-row is ever baked into it -- so the per-row
	 * identity rides the response's ADDITIVE `edit_rows` map instead:
	 * { "<rowId>": { rev: <edit_revision>, own: <bool> } }, computed
	 * SERVER-side through EditSurface::row_identity(), the same EditPolicy
	 * path that bakes the markers into a client-mode (or first-page)
	 * render. One policy, two transports.
	 *
	 * Each adopted row gets its CAS token (and, for an own-row actor the
	 * server named, the own-row marker) plus its actions cell; rows the
	 * map does not name stay inert but keep the (empty) cell so the grid
	 * stays rectangular -- the exact shape rule addEditColumn() follows.
	 *
	 * Defence is the same stance parseEditConfig() takes against stale or
	 * forged markup: any surprise (no map, a non-object map, a malformed
	 * entry) degrades that row to inert, never to an error -- a fetched
	 * page without identity is a plain page, which is always safe to show.
	 *
	 * @param {Object} data The parsed page-route response.
	 * @param {HTMLElement[]} adopted The <tr>s applyServerResponse() just adopted, in page order.
	 */
	Instance.prototype.bindServerEdits = function ( data, adopted ) {
		if ( ! this.edit || ! adopted.length ) {
			return;
		}

		var self = this;
		var edits = data && data.edit_rows && 'object' === typeof data.edit_rows && ! Array.isArray( data.edit_rows ) ? data.edit_rows : null;

		adopted.forEach( function ( tr ) {
			var id = tr.getAttribute( 'data-row' );
			var entry = edits && id && edits[ id ] && 'object' === typeof edits[ id ] && ! Array.isArray( edits[ id ] ) ? edits[ id ] : null;
			if ( entry && /^\d+$/.test( String( entry.rev ) ) && ( 'editor' === self.edit.actor || true === entry.own ) ) {
				tr.setAttribute( 'data-rev', String( parseInt( entry.rev, 10 ) ) );
				if ( 'owner' === self.edit.actor ) {
					tr.setAttribute( 'data-own-row', '1' );
				}
			}
			self.appendActionsCell( tr );
		} );
	};

	/**
	 * Fuzzy relevance ranking of the FETCHED page only (data-fuzzy, no
	 * active sort): within the page the server already chose, exact-tier
	 * rows come first and fuzzy rows order by consecutive-run score. The
	 * tier gate itself happened server-side via the search term.
	 */
	Instance.prototype.orderServerRows = function () {
		if ( ! ( this.query && this.fuzzy && ! this.sorts.length && this.index.some( isFuzzyTier, this ) ) ) {
			return;
		}
		// The fetched page's spans are computed for the server's order; a
		// fuzzy re-rank would scramble them, so they flatten first (the
		// merged-cells slice's honest degradation -- same rule as client
		// mode's spanReshape()).
		this.flattenSpans();
		var ordered = this.index.slice().sort( fuzzyOrder.bind( this ) );
		var self = this;
		var frag = document.createDocumentFragment();
		ordered.forEach( function ( entry ) {
			frag.appendChild( entry.tr );
			if ( entry.detail ) {
				frag.appendChild( entry.detail );
			}
		} );
		this.tbody.innerHTML = '';
		this.tbody.appendChild( frag );
	};

	/**
	 * Server mode's local pass: the DOM already holds the right page (the
	 * server-rendered first page, or a fetched one), so only the furniture
	 * is drawn. Grouping and client-side slicing stay off -- the server
	 * already paginated, and grouping one page of a grouped table would lie
	 * about the groups above and below the fold.
	 */
	Instance.prototype.renderServerPage = function () {
		this.renderPager();
		this.renderLiveCounts();
	};

	/* ------------------------------------------------------------------ *
	 * Linked child tables (dt#8 / P08). The server emitted data-children   *
	 * only after resolving the table's child_link setting against live     *
	 * data, so everything here is affordance, not authorization: in client *
	 * mode the child sections are already in the page (inside each row's   *
	 * detail drawer) and only need their disclosure; in server mode the    *
	 * drawer is fetched fresh from the children route on EVERY expansion,  *
	 * so an edit or delete to a child row is reflected the next time its   *
	 * parent opens. The markup itself is always the server's -- this half  *
	 * only reveals, replaces or reports it.                                *
	 * ------------------------------------------------------------------ */

	/**
	 * Client mode: the detail drawers that carry a child section -- or, on a
	 * template-only table (data-detail-template), EVERY drawer: with no link
	 * the drawer's whole content is the server-rendered template (Pro's
	 * hidden-fields list stands down for a template), so each one is a
	 * detail this control opens.
	 */
	Instance.prototype.bakedChildDrawers = function () {
		var drawers = [];
		var every = this.detailTemplate;
		[].forEach.call( this.tbody.children, function ( node ) {
			if ( node && 'TR' === node.tagName && node.classList.contains( 'o4dt-detail' ) && ( every || node.querySelector( '.o4dt-child-section' ) ) ) {
				drawers.push( node );
			}
		} );
		return drawers;
	};

	/** Whether this table carries a free detail disclosure at all. */
	Instance.prototype.hasDetailDisclosure = function () {
		return this.childLink || this.detailTemplate;
	};

	/**
	 * The disclosure's default strings: "linked rows" for a linked table,
	 * "details" for a template-only one (its drawer holds no linked rows).
	 */
	Instance.prototype.detailString = function ( linked, standalone ) {
		return dtString( this.childLink ? linked : standalone );
	};

	Instance.prototype.setupChildSections = function () {
		if ( ! this.hasDetailDisclosure() ) {
			return;
		}
		if ( this.serverActive() ) {
			this.attachChildToggles();
			return;
		}
		// Client mode: one static toggle per baked drawer; the drawer rides
		// its master row through every sort, filter and page change (see
		// buildIndex's detail entry), so the button never needs re-attaching.
		// Under the 'modal' destination the drawer still rides (its markup is
		// the drawer's), but the toggle never reveals it inline: opening
		// BORROWS the drawer's content into the dialog, and closing puts it
		// back -- one server-rendered truth, two homes.
		var self = this;
		this.bakedChildDrawers().forEach( function ( drawer ) {
			self.attachChildToggle( drawer.previousElementSibling, function ( button, opening ) {
				if ( 'modal' === self.detailDestination ) {
					if ( ! opening ) {
						self.closeModal();
						return;
					}
					var td = drawer.querySelector( 'td' );
					if ( ! td ) {
						return;
					}
					self.openModal( button, [].slice.call( td.childNodes ), { td: td } );
					return;
				}
				drawer.hidden = ! opening;
			} );
		} );
		// Client mode: every baked section carries its own editing config
		// for the actors the CHILD table permits (null for everyone else --
		// those sections bind nothing and keep their exact pre-feature
		// affordances). The affordances are injected once here and ride the
		// drawer wherever it travels -- including into the dialog, which
		// borrows the drawer's own nodes.
		this.bindChildEditing( this.root, null );
	};

	/**
	 * Server mode: every data row can expand, so every data row gets a
	 * toggle -- EXCEPT under the `has_children` trigger mode, where the page
	 * response's child_presence map names the rows that actually have a
	 * child section. The map is the server's answer (ChildTables::
	 * presence_map()), never a client-side guess; a response without the key
	 * leaves every row expandable, exactly the pre-feature behaviour.
	 */
	Instance.prototype.attachChildToggles = function () {
		if ( ! this.hasDetailDisclosure() || ! this.serverActive() ) {
			return;
		}
		var self = this;
		// The presence map is a CHILD-set fact: a template-only table has no
		// child set, so every one of its rows opens (the server never emits
		// the has_children attribute for it either).
		var presence = this.childLink && 'has_children' === this.detailTriggerWhen && this.childPresence && 'object' === typeof this.childPresence && ! Array.isArray( this.childPresence )
			? this.childPresence
			: null;
		this.dataRows().forEach( function ( tr ) {
			if ( presence ) {
				var id = tr.getAttribute( 'data-row' );
				if ( ! id || 1 !== presence[ id ] ) {
					return;
				}
			}
			if ( tr.querySelector( '.o4dt-child-toggle' ) ) {
				return;
			}
			self.attachChildToggle( tr, function ( button, opening ) {
				self.toggleServerChildSection( tr, button, opening );
			} );
		} );
	};

	/**
	 * One disclosure control on the master row's first cell. `reveal` does
	 * the mode-specific work; the button only carries state (text glyph,
	 * aria-expanded, translated label) so the two modes stay readable as
	 * one control. A custom label (data-detail-trigger-label, dt#8
	 * remainder) replaces BOTH default labels -- the glyph and aria-expanded
	 * carry the state, so one sentence serves both.
	 */
	Instance.prototype.attachChildToggle = function ( master, reveal ) {
		var cell = master ? master.querySelector( 'td' ) : null;
		if ( ! cell || cell.querySelector( '.o4dt-child-toggle' ) ) {
			return;
		}

		var button = document.createElement( 'button' );
		button.type = 'button';
		button.className = 'o4dt-child-toggle';
		if ( 'modal' === this.detailDestination ) {
			button.setAttribute( 'aria-haspopup', 'dialog' );
		}

		function paint( open ) {
			button.textContent = open ? '−' : '+';
			button.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
			button.setAttribute( 'aria-label', instance.detailTriggerLabel || ( open ? instance.detailString( 'hideLinkedRows', 'hideDetails' ) : instance.detailString( 'showLinkedRows', 'showDetails' ) ) );
		}

		var instance = this;
		paint( false );
		button.addEventListener( 'click', function () {
			var opening = 'true' !== button.getAttribute( 'aria-expanded' );
			paint( opening );
			reveal( button, opening );
		} );

		cell.insertBefore( button, cell.firstChild );
	};

	/** The row's child drawer, created on first expansion (server mode). */
	Instance.prototype.ensureChildDrawer = function ( master ) {
		var next = master.nextElementSibling;
		if ( next && next.classList.contains( 'o4dt-detail' ) ) {
			// A re-expansion: the previous content stays visible while the
			// fresh fetch replaces it -- stable pixels, then new truth.
			next.hidden = false;
			return next;
		}

		var tr = document.createElement( 'tr' );
		tr.className = 'o4dt-detail';
		// Hidden until its content has arrived: an empty drawer is never
		// shown, even for the request's round trip.
		tr.hidden = true;
		var td = document.createElement( 'td' );
		td.setAttribute( 'colspan', String( this.columns.length ) );
		tr.appendChild( td );
		if ( master.parentNode ) {
			master.parentNode.insertBefore( tr, master.nextSibling );
		}
		// The index must know the drawer belongs to this row, or the next
		// page draw (and the fuzzy reorder) would leave it behind. Surgical,
		// NOT buildIndex(): a re-scan would re-read every cell and clobber
		// the server total the pager is mid-way through showing.
		this.index.some( function ( entry ) {
			if ( entry.tr === master ) {
				entry.detail = tr;
				return true;
			}
			return false;
		} );
		return tr;
	};

	Instance.prototype.toggleServerChildSection = function ( master, button, opening ) {
		// The 'modal' destination routes the SAME fetch into the dialog
		// instead of a drawer -- one content path, two homes, matching the
		// client-mode split above.
		if ( 'modal' === this.detailDestination ) {
			if ( ! opening ) {
				this.closeModal();
				return;
			}
			this.fetchChildSection( master, button );
			return;
		}
		if ( ! opening ) {
			var drawer = master.nextElementSibling;
			if ( drawer && drawer.classList.contains( 'o4dt-detail' ) ) {
				drawer.hidden = true;
			}
			return;
		}
		// Every expansion fetches fresh -- the previous expansion's markup is
		// the previous request's truth, never a cache this script keeps.
		this.fetchChildSection( master, null );
	};

	/**
	 * The server-mode expansion fetch. `modalButton` (dt#8 remainder) is
	 * null for the inline drawer transport and the toggle button for the
	 * modal transport: the same response either fills a drawer under the
	 * row or opens the dialog over the page.
	 */
	Instance.prototype.fetchChildSection = function ( master, modalButton ) {
		var rowId = parseInt( master.getAttribute( 'data-row' ) || '', 10 );
		if ( ! isFinite( rowId ) || rowId < 1 ) {
			return;
		}
		var drawer = modalButton ? null : this.ensureChildDrawer( master );
		var self = this;

		// The child editing identity rides the SAME fetch (dt#8's named
		// deferral): when the CHILD table's own EditSurface has an answer
		// for this visitor, the children route answers it only for a
		// cookie-authenticated REST call -- and cookie auth on a REST route
		// requires the wp_rest nonce (the exact reason fetchServerPage()
		// carries one). The nonce is fetched on FIRST expansion and cached;
		// an anonymous visitor's lookup resolves to no header, and the
		// request is byte-identical to the pre-editing one.
		this.editNonce().then( function ( nonce ) {
			var headers = { 'Content-Type': 'application/json' };
			if ( nonce ) {
				headers['X-WP-Nonce'] = nonce;
			}
			return fetch( window.ops404DataTables.restRoot + 'tables/' + self.id + '/children', {
				method: 'POST',
				credentials: 'same-origin',
				cache: 'no-store',
				headers: headers,
				body: JSON.stringify( { row: rowId } )
			} );
		} ).then( function ( response ) {
			if ( ! response.ok ) {
				throw new Error( 'linked rows request failed' );
			}
			return response.json();
		} ).then( function ( data ) {
			if ( ! data || 'string' !== typeof data.html ) {
				throw new Error( 'linked rows response malformed' );
			}
			if ( modalButton ) {
				self.openModalFromHtml( modalButton, data.html );
				// The fetched markup is marker-free for every actor; the
				// editing config and per-row identity ride the response's
				// child_edit/edit_rows keys, bound here into the dialog.
				if ( self.modal ) {
					self.bindChildEditing( self.modal.body, data );
				}
				return;
			}
			drawer.hidden = false;
			self.adoptChildSection( drawer, data.html );
			// Fresh markup, fresh binding: every expansion re-fetches, and
			// the identity map is the response's own truth.
			self.bindChildEditing( drawer, data );
		} ).catch( function () {
			// Degrade-not-die, the fetchServerPage stance: the drawer says so
			// instead of holding silent stale content. Text reaches the DOM
			// through textContent only.
			if ( modalButton ) {
				self.openModalError( modalButton );
				return;
			}
			drawer.hidden = false;
			var td = drawer.querySelector( 'td' );
			if ( ! td ) {
				return;
			}
			while ( td.firstChild ) {
				td.removeChild( td.firstChild );
			}
			var section = document.createElement( 'div' );
			section.className = 'o4dt-child-section';
			var line = document.createElement( 'p' );
			line.className = 'o4dt-child-empty';
			line.textContent = self.detailString( 'linkedRowsError', 'detailsError' );
			section.appendChild( line );
			td.appendChild( section );
		} );
	};

	/**
	 * Swaps a drawer's content for server markup -- the WHOLE drawer the
	 * children route composed (heading, detail body template, the child
	 * section where there is one, the `both` full-view link), i.e. the same
	 * bytes a client-mode render bakes and the modal transport already shows.
	 * (Before the template-only slice only the `.o4dt-child-section` node was
	 * kept, which dropped the heading and template from server-mode inline
	 * drawers -- and would leave a template-only drawer empty.) Parsed
	 * through an inert <template> exactly like parseRowHtml() above, so
	 * nothing executes on the way in.
	 */
	Instance.prototype.adoptChildSection = function ( drawer, html ) {
		var td = drawer.querySelector( 'td' );
		if ( ! td ) {
			return;
		}
		while ( td.firstChild ) {
			td.removeChild( td.firstChild );
		}
		var parsed = null;
		try {
			var template = document.createElement( 'template' );
			template.innerHTML = html;
			parsed = template.content || null;
		} catch ( e ) {
			parsed = null;
		}
		while ( parsed && parsed.firstChild ) {
			td.appendChild( parsed.firstChild );
		}
	};

	/* ------------------------------------------------------------------ *
	 * Child-row editing inside the detail (dt#8's named deferral, this     *
	 * slice). The server decides everything: a section carries the CHILD   *
	 * table's own editing config -- as the data-child-edit attribute when  *
	 * baked, as the children route response's child_edit key when fetched  *
	 * -- and only rows the child's own policy permits carry identity       *
	 * (data-rev baked, or the response's edit_rows map). This half only    *
	 * INJECTS the affordances from that data and speaks the CHILD table's  *
	 * rows routes on commit; it never infers a permission from data. The   *
	 * SPREADSHEET grid never joins the drawer: the grid's whole-batch      *
	 * model presumes every visible row of ONE table is in the DOM and      *
	 * writable, which a disclosure that renders another table's filtered   *
	 * slice never promises -- child editing is inline-cell + create +      *
	 * delete only.                                                        *
	 * ------------------------------------------------------------------ */

	/**
	 * Binds the editing affordances of every child section under $root.
	 *
	 * Two transports, one binding: client mode passes resp = null -- each
	 * baked section carries its own data-child-edit attribute and its rows
	 * carry their baked markers. Server mode passes the children route's
	 * response -- its markup is byte-identical for every actor, so the
	 * config rides resp.child_edit and the per-row identity resp.edit_rows,
	 * read here exactly the way bindServerEdits() reads the page route's
	 * map (a malformed or missing entry degrades that row to inert, never
	 * to an error).
	 *
	 * The empty line binds nothing: a disclosure with no mini-table has no
	 * rows to edit and no affordance to carry.
	 *
	 * @param {HTMLElement}  root The element whose child sections to bind (the root, a drawer, or the dialog body).
	 * @param {Object|null}  resp The children route response, when the markup came from a fetch.
	 */
	Instance.prototype.bindChildEditing = function ( root, resp ) {
		if ( ! root || ! root.querySelectorAll ) {
			return;
		}
		var sections = root.querySelectorAll( '.o4dt-child-section' );
		if ( ! sections.length ) {
			return;
		}

		var self = this;
		var bound = false;

		[].forEach.call( sections, function ( section ) {
			// Only a rendered mini-table binds; the honest empty line is
			// not an editing surface.
			var table = section.querySelector( '.o4dt-child-table' );
			if ( ! table ) {
				return;
			}
			// Already bound (a client-mode modal re-borrow, a re-visited
			// root): the scope lives with its section element.
			var alreadyBound = false;
			self.childScopes.forEach( function ( scope ) {
				if ( scope.el === section ) {
					alreadyBound = true;
				}
			} );
			if ( alreadyBound ) {
				return;
			}

			var config = parseChildEditConfig( resp ? ( resp.child_edit || null ) : section.getAttribute( 'data-child-edit' ) );
			if ( ! config ) {
				// No config (or a refused/malformed one): plain rows, the
				// pinned degradation contract.
				return;
			}

			var id = parseInt( section.getAttribute( 'data-child-table' ) || '', 10 );
			if ( ! isFinite( id ) || id < 1 ) {
				return;
			}

			// Dead sections (a re-fetch replaced them) leave before a new
			// scope registers; a scope only ever answers for a live node.
			self.childScopes = self.childScopes.filter( function ( scope ) {
				return scope.el.isConnected;
			} );

			var scope = {
				el: section,
				id: id,
				actor: config.actor,
				columns: config.columns,
				create: config.create
			};
			self.childScopes.push( scope );
			bound = true;

			// Server mode: the fetched markup is marker-free -- the identity
			// map IS the authorization to bind, row by row, the same reading
			// bindServerEdits() applies to a fetched page.
			var edits = resp && resp.edit_rows && 'object' === typeof resp.edit_rows && ! Array.isArray( resp.edit_rows )
				? resp.edit_rows
				: null;
			if ( edits ) {
				[].forEach.call( table.querySelectorAll( 'tbody tr[data-row]' ), function ( tr ) {
					var rowId = tr.getAttribute( 'data-row' );
					var entry = rowId && edits[ rowId ] && 'object' === typeof edits[ rowId ] && ! Array.isArray( edits[ rowId ] ) ? edits[ rowId ] : null;
					if ( entry && /^\d+$/.test( String( entry.rev ) ) && ( 'editor' === scope.actor || true === entry.own ) ) {
						tr.setAttribute( 'data-rev', String( parseInt( entry.rev, 10 ) ) );
						if ( 'owner' === scope.actor ) {
							tr.setAttribute( 'data-own-row', '1' );
						}
					}
				} );
			}

			// The actions column: one header on the child table's single
			// header row, one cell per row -- empty on rows the child's own
			// policy does not hand this actor, so the mini-table stays
			// rectangular (the same shape rule addEditColumn() follows).
			var headRow = table.querySelector( 'thead tr' );
			if ( headRow ) {
				var th = document.createElement( 'th' );
				th.setAttribute( 'scope', 'col' );
				th.className = 'o4dt-edit-actions-head';
				th.textContent = dtString( 'rowActionsLabel' );
				headRow.appendChild( th );
			}
			[].forEach.call( table.querySelectorAll( 'tbody tr[data-row]' ), function ( tr ) {
				self.appendActionsCell( tr );
			} );

			self.addChildAddButton( section, scope );
		} );

		if ( bound ) {
			this.ensureEditStatus();
		}
	};

	/**
	 * The section's create affordance: a pre-filled add-row control. The
	 * payload stamps the match column with the parent's key VALUE the
	 * server embedded in the config -- the linkage stamps itself, and the
	 * visitor never picks a foreign key. The create lands through the
	 * CHILD table's own create route, whose boundary stamps ownership per
	 * the child's own policy (the actor's identity for own-row actors, ''
	 * for editors) exactly as it does on the child table's own surface.
	 */
	Instance.prototype.addChildAddButton = function ( section, scope ) {
		if ( ! scope.create ) {
			// The match column is not this actor's to write (or not the
			// child's to show): no create affordance at all, not a dead one.
			return;
		}
		var self = this;
		var bar = document.createElement( 'p' );
		bar.className = 'o4dt-child-actions';

		var add = document.createElement( 'button' );
		add.type = 'button';
		add.className = 'o4dt-child-add';
		add.textContent = dtString( 'addChildRow' );
		add.addEventListener( 'click', function () {
			self.addChildRow( scope );
		} );

		bar.appendChild( add );
		section.appendChild( bar );
	};

	/**
	 * Creates a linked child row. Every writable column travels as ''
	 * (the create path type-checks the empty string everywhere -- the same
	 * blank-row rule addRow() follows) EXCEPT the match column, which
	 * travels as the server-provided link value.
	 */
	Instance.prototype.addChildRow = function ( scope ) {
		var self = this;
		if ( ! scope.create ) {
			return;
		}
		var cells = {};
		scope.columns.forEach( function ( col ) {
			if ( col.writable ) {
				cells[ col.key ] = '';
			}
		} );
		cells[ scope.create.column ] = scope.create.value;

		this.sendEdit( 'POST', '', { cells: cells }, scope )
			.then( function ( response ) {
				if ( ! response.ok ) {
					self.setEditStatus( dtString( 'saveFailed' ) );
					return;
				}
				return response.json().then( function ( row ) {
					if ( ! row || 'number' !== typeof row.edit_revision ) {
						self.setEditStatus( dtString( 'saveFailed' ) );
						return;
					}
					var tbody = scope.el.querySelector( '.o4dt-child-table tbody' );
					if ( tbody ) {
						// Attach BEFORE the actions cell: the affordances
						// resolve the row's scope through its section
						// ancestry, which only exists once it is in the
						// mini-table.
						var tr = self.buildChildRow( row, scope );
						tbody.appendChild( tr );
						self.appendActionsCell( tr );
					}
					self.clearEditStatus();
				} );
			} )
			.catch( function () {
				self.setEditStatus( dtString( 'saveFailed' ) );
			} );
	};

	/**
	 * The <tr> a created child row adopts -- buildRow()'s child-scoped
	 * twin: the child table's visible columns in render order, content
	 * through the one editCellContent() path, and the markers a permitted
	 * row carries (data-rev always; data-own-row for an own-row actor --
	 * the child's own create just stamped it theirs). The ACTIONS cell is
	 * the CALLER's step, after the row joins the mini-table: it resolves
	 * the row's scope through its section ancestry.
	 */
	Instance.prototype.buildChildRow = function ( row, scope ) {
		var tr = document.createElement( 'tr' );
		tr.setAttribute( 'data-row', String( row.id ) );
		tr.setAttribute( 'data-rev', String( row.edit_revision ) );
		if ( 'owner' === scope.actor ) {
			tr.setAttribute( 'data-own-row', '1' );
		}

		scope.columns.forEach( function ( col ) {
			var td = document.createElement( 'td' );
			td.setAttribute( 'data-c', col.key );
			var raw = row.data && 'undefined' !== typeof row.data[ col.key ] ? row.data[ col.key ] : '';
			td.appendChild( editCellContent( col, raw ) );
			if ( col.writable ) {
				td.setAttribute( 'tabindex', '0' );
			}
			tr.appendChild( td );
		} );
		return tr;
	};

	/* ------------------------------------------------------------------ *
	 * The detail modal (dt#8 remainder / P08). The dialog SHELL is built   *
	 * here with createElement/textContent only -- no markup parsing, no    *
	 * innerHTML -- so its labels and furniture are inert translated TEXT.  *
	 * The CONTENT is always server markup that reached the page through    *
	 * one of the two audited transports (the client-mode bake or the       *
	 * children fetch), parsed through an inert <template> exactly like     *
	 * adoptChildSection(); the dialog never composes content of its own.   *
	 * Accessibility contract: role="dialog" + aria-modal, labelled by the  *
	 * template heading (or the child table's caption / the default label   *
	 * when no heading exists), focus trapped inside on Tab, Escape and the *
	 * close button dismiss, backdrop click dismisses, and focus returns   *
	 * to the control that opened it.                                       *
	 * ------------------------------------------------------------------ */

	/** The dialog title's stable unique id -- one counter per script load. */
	var modalTitleSeq = 0;

	Instance.prototype.ensureModal = function () {
		if ( this.modal ) {
			return this.modal;
		}

		var overlay = document.createElement( 'div' );
		overlay.className = 'o4dt-modal';
		overlay.hidden = true;

		var dialog = document.createElement( 'div' );
		dialog.className = 'o4dt-modal-dialog';
		dialog.setAttribute( 'role', 'dialog' );
		dialog.setAttribute( 'aria-modal', 'true' );
		dialog.setAttribute( 'tabindex', '-1' );

		var head = document.createElement( 'div' );
		head.className = 'o4dt-modal-head';

		var title = document.createElement( 'h2' );
		title.className = 'o4dt-modal-title';
		title.id = 'o4dt-modal-title-' + this.id + '-' + String( ++modalTitleSeq );
		dialog.setAttribute( 'aria-labelledby', title.id );

		var close = document.createElement( 'button' );
		close.type = 'button';
		close.className = 'o4dt-modal-close';
		close.setAttribute( 'aria-label', dtString( 'modalClose' ) );
		close.textContent = '×';

		var body = document.createElement( 'div' );
		body.className = 'o4dt-modal-body';

		head.appendChild( title );
		head.appendChild( close );
		dialog.appendChild( head );
		dialog.appendChild( body );
		overlay.appendChild( dialog );
		document.body.appendChild( overlay );

		var modal = { overlay: overlay, dialog: dialog, body: body, title: title, opener: null, borrow: null, onKeydown: null };
		var self = this;

		close.addEventListener( 'click', function () {
			self.closeModal();
		} );
		overlay.addEventListener( 'mousedown', function ( event ) {
			if ( event.target === overlay ) {
				self.closeModal();
			}
		} );

		// The dialog body gets the same delegated editing senses as the
		// tbody: it hosts borrowed drawer content -- a child section with
		// its editing affordances -- and a cell edited in the dialog rides
		// the one session state machine like any other.
		this.bindEditSenses( body );

		this.modal = modal;
		return modal;
	};

	/**
	 * Opens the dialog with ALREADY-DOM nodes (the client-mode drawer's
	 * borrowed children). `borrow` is the drawer <td> the nodes came from;
	 * closing puts them back, so the drawer keeps riding its master row
	 * with its content intact.
	 */
	Instance.prototype.openModal = function ( opener, nodes, borrow ) {
		var modal = this.ensureModal();
		this.fillModal( modal, function ( body ) {
			nodes.forEach( function ( node ) {
				body.appendChild( node );
			} );
		} );
		modal.borrow = borrow || null;
		this.showModal( modal, opener );
	};

	/** Opens the dialog from a server response's drawer markup (modal transport). */
	Instance.prototype.openModalFromHtml = function ( opener, html ) {
		var modal = this.ensureModal();
		var parsed = null;
		try {
			var template = document.createElement( 'template' );
			template.innerHTML = html;
			parsed = template.content ? template.content : null;
		} catch ( e ) {
			parsed = null;
		}
		if ( ! parsed ) {
			this.openModalError( opener );
			return;
		}
		var fragment = document.createDocumentFragment();
		while ( parsed.firstChild ) {
			fragment.appendChild( parsed.firstChild );
		}
		this.fillModal( modal, function ( body ) {
			body.appendChild( fragment );
		} );
		modal.borrow = null;
		this.showModal( modal, opener );
	};

	/** The modal transport's degrade-not-die answer: the failure line, in the dialog. */
	Instance.prototype.openModalError = function ( opener ) {
		var self = this;
		var modal = this.ensureModal();
		this.fillModal( modal, function ( body ) {
			var section = document.createElement( 'div' );
			section.className = 'o4dt-child-section';
			var line = document.createElement( 'p' );
			line.className = 'o4dt-child-empty';
			line.textContent = self.detailString( 'linkedRowsError', 'detailsError' );
			section.appendChild( line );
			body.appendChild( section );
		} );
		modal.borrow = null;
		this.showModal( modal, opener );
	};

	/** Fills the body and the accessible name; markup arrives only as nodes. */
	Instance.prototype.fillModal = function ( modal, fill ) {
		while ( modal.body.firstChild ) {
			modal.body.removeChild( modal.body.firstChild );
		}
		fill( modal.body );
		var heading = modal.body.querySelector( '.o4dt-child-title' );
		var caption = modal.body.querySelector( '.o4dt-child-section caption' );
		modal.title.textContent = heading
			? heading.textContent
			: ( caption ? caption.textContent : this.detailString( 'showLinkedRows', 'showDetails' ) );
	};

	Instance.prototype.showModal = function ( modal, opener ) {
		var self = this;
		modal.opener = opener || null;
		modal.overlay.hidden = false;

		modal.onKeydown = function ( event ) {
			// Escape dismisses -- before any other key handling, always.
			if ( 'Escape' === event.key || 'Esc' === event.key ) {
				event.preventDefault();
				self.closeModal();
				return;
			}
			if ( 'Tab' !== event.key ) {
				return;
			}
			// The focus trap: Tab and Shift+Tab cycle inside the dialog.
			var focusables = modal.dialog.querySelectorAll( 'button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])' );
			if ( ! focusables.length ) {
				event.preventDefault();
				modal.dialog.focus();
				return;
			}
			var first = focusables[ 0 ];
			var last = focusables[ focusables.length - 1 ];
			var active = document.activeElement;
			if ( event.shiftKey && ( active === first || ! modal.dialog.contains( active ) ) ) {
				event.preventDefault();
				last.focus();
			} else if ( ! event.shiftKey && ( active === last || ! modal.dialog.contains( active ) ) ) {
				event.preventDefault();
				first.focus();
			}
		};
		document.addEventListener( 'keydown', modal.onKeydown, true );

		var focusTarget = modal.dialog.querySelector( 'button, [href], input, select, textarea' );
		if ( focusTarget ) {
			focusTarget.focus();
		} else {
			modal.dialog.focus();
		}
	};

	Instance.prototype.closeModal = function () {
		var modal = this.modal;
		if ( ! modal || modal.overlay.hidden ) {
			return;
		}
		if ( modal.onKeydown ) {
			document.removeEventListener( 'keydown', modal.onKeydown, true );
			modal.onKeydown = null;
		}

		// Borrowed drawer content goes home before the dialog empties: the
		// drawer keeps riding its master row with its markup intact, so the
		// next open -- and every sort, filter and page change -- still has
		// the server's truth to show.
		var borrowed = modal.body.childNodes;
		if ( modal.borrow && modal.borrow.td ) {
			[].slice.call( borrowed ).forEach( function ( node ) {
				modal.borrow.td.appendChild( node );
			} );
		} else {
			while ( modal.body.firstChild ) {
				modal.body.removeChild( modal.body.firstChild );
			}
		}
		modal.borrow = null;

		modal.overlay.hidden = true;
		modal.title.textContent = '';

		var opener = modal.opener;
		modal.opener = null;
		if ( opener ) {
			// The disclosure button's state tracks the dialog it opened.
			if ( opener.classList && opener.classList.contains( 'o4dt-child-toggle' ) ) {
				opener.textContent = '+';
				opener.setAttribute( 'aria-expanded', 'false' );
			}
			if ( typeof opener.focus === 'function' ) {
				opener.focus();
			}
		}
	};

	/* ------------------------------------------------------------------ *
	 * Saved filter sets (dt#7 completion). The admin's presets ride the    *
	 * wrapper as inert JSON data; the chips and their behaviour are       *
	 * injected here, the same "no server-rendered controls" rule the      *
	 * builder panel follows.                                              *
	 * ------------------------------------------------------------------ */

	/**
	 * Parses and defensively validates data-filter-presets against THIS
	 * table's columns and the server-answerable operator set (the same
	 * grammar the editor saved them under -- anything else is stale
	 * markup, and a stale chip must never reach the request builder).
	 */
	Instance.prototype.parsePresets = function ( raw ) {
		var presets = [];
		var parsed;

		try {
			parsed = JSON.parse( raw || '' );
		} catch ( e ) {
			return presets;
		}
		if ( ! Array.isArray( parsed ) || parsed.length > 8 ) {
			return presets;
		}

		var keys = {};
		this.columns.forEach( function ( col ) {
			keys[ col.key ] = true;
		} );

		parsed.forEach( function ( entry ) {
			if ( presets.length >= 8 || ! entry || 'string' !== typeof entry.name || '' === entry.name || entry.name.length > 64 ) {
				return;
			}
			if ( ! Array.isArray( entry.conditions ) || ! entry.conditions.length || entry.conditions.length > SERVER_MAX_CONDITIONS ) {
				return;
			}
			var conditions = [];
			entry.conditions.forEach( function ( cond ) {
				if ( ! cond || ! keys[ cond.column ] || 'string' !== typeof cond.value || '' === cond.value || cond.value.length > 191 || -1 === SERVER_OP_VALUES.indexOf( cond.op ) ) {
					return;
				}
				conditions.push( { column: cond.column, op: cond.op, value: cond.value } );
			} );
			if ( ! conditions.length ) {
				return;
			}
			presets.push( {
				name: entry.name,
				combine: 'any' === entry.combine ? 'any' : 'all',
				conditions: conditions
			} );
		} );

		return presets;
	};

	Instance.prototype.renderPresets = function () {
		if ( ! this.filterBuilder ) {
			return;
		}
		this.presets = this.parsePresets( this.presetRaw );
		this.activePreset = -1;
		if ( ! this.presets.length ) {
			return;
		}

		var self = this;
		var bar = document.createElement( 'div' );
		bar.className = 'o4dt-presets';
		bar.setAttribute( 'role', 'group' );
		bar.setAttribute( 'aria-label', dtString( 'presetsLabel' ) );

		this.presets.forEach( function ( preset, index ) {
			var chip = document.createElement( 'button' );
			chip.type = 'button';
			chip.className = 'o4dt-preset-chip';
			chip.textContent = preset.name;
			chip.setAttribute( 'aria-pressed', 'false' );
			// The chip's visible text is the admin-chosen name; the clear
			// action is named for screen readers only, via the pressed
			// state's announcement plus this label on the ACTIVE chip.
			chip.addEventListener( 'click', function () {
				self.applyPreset( index );
			} );
			bar.appendChild( chip );
		} );

		this.root.insertBefore( bar, this.table );
		this.presetBar = bar;
	};

	Instance.prototype.updatePresetChips = function () {
		if ( ! this.presetBar ) {
			return;
		}
		var active = this.matchingPreset();
		[].forEach.call( this.presetBar.children, function ( chip, index ) {
			chip.setAttribute( 'aria-pressed', index === active ? 'true' : 'false' );
			if ( index === active ) {
				chip.setAttribute( 'aria-label', dtString( 'clearPreset' ) );
			} else {
				chip.removeAttribute( 'aria-label' );
			}
		} );
	};

	/** The preset whose conditions the builder currently holds, if any. */
	Instance.prototype.matchingPreset = function () {
		var self = this;
		var current = this.builderConditions.map( function ( cond ) {
			return cond.column + '\u0000' + cond.op + '\u0000' + cond.value;
		} ).join( '\u0001' );

		for ( var i = 0; i < this.presets.length; i++ ) {
			var preset = this.presets[ i ];
			if ( preset.combine !== this.builderCombine ) {
				continue;
			}
			var shape = preset.conditions.map( function ( cond ) {
				return cond.column + '\u0000' + cond.op + '\u0000' + cond.value;
			} ).join( '\u0001' );
			if ( shape === current ) {
				return i;
			}
		}
		return -1;
	};

	/**
	 * One click: load the preset's conditions into the builder (the same
	 * panel, the same semantics -- a chip is only a shortcut to conditions
	 * the visitor could have built by hand), or clear them when the chip was
	 * already active. Either way the state lands in the URL like any
	 * hand-built filter would.
	 */
	Instance.prototype.applyPreset = function ( index ) {
		var preset = this.presets[ index ];
		if ( ! preset ) {
			return;
		}

		if ( this.matchingPreset() === index ) {
			this.builderCombine = 'all';
			this.clearBuilder();
			this.addCondition();
		} else {
			this.builderCombine = preset.combine;
			this.clearBuilder();
			var self = this;
			preset.conditions.forEach( function ( cond ) {
				self.addCondition( cond );
			} );
			// Never a wall of nothing: an empty panel re-seeds one blank row.
			if ( ! this.builderRows.children.length ) {
				this.addCondition();
			}
		}
		this.builderConditions = this.collectConditions();
		this.current = 1;
		this.refresh();
		this.syncUrl();
		this.updatePresetChips();
		this.beacon( 'interaction' );
	};

	/** Empties the panel's condition rows entirely. */
	Instance.prototype.clearBuilder = function () {
		if ( this.builderRows ) {
			this.builderRows.innerHTML = '';
		}
		this.builderConditions = [];
	};

	/* ------------------------------------------------------------------ *
	 * Saved views (dt#19's boundary). The admin's named query views ride  *
	 * the wrapper as inert JSON data -- the SAME inert-data rule the      *
	 * preset chips follow -- and the selector is injected here. A view    *
	 * carries a validated condition set, a sort and a shown-column        *
	 * subset; applying one PROGRAMS the builder/sort state a visitor      *
	 * could have built by hand and lets the existing paths answer it:     *
	 * locally in client mode, through the page route in server mode,      *
	 * where the server re-validates every request. The server holds the   *
	 * truth (it emitted only views that still resolve against the         *
	 * current columns); nothing here trusts a stale attribute.            *
	 * ------------------------------------------------------------------ */

	/**
	 * Parses and defensively validates data-saved-views against THIS table's
	 * columns, the server-answerable operator set and the sort rules the
	 * page route enforces (the same grammar the editor saved them under --
	 * anything else is stale markup, and a stale entry must never reach the
	 * state machine).
	 */
	Instance.prototype.parseViews = function ( raw ) {
		var views = [];
		var parsed;

		try {
			parsed = JSON.parse( raw || '' );
		} catch ( e ) {
			return views;
		}
		if ( ! Array.isArray( parsed ) || parsed.length > 20 ) {
			return views;
		}

		var keys = {};
		var sortable = {};
		this.columns.forEach( function ( col ) {
			keys[ col.key ] = true;
			if ( col.sortable ) {
				sortable[ col.key ] = true;
			}
		} );

		parsed.forEach( function ( entry ) {
			if ( views.length >= 20 || ! entry || 'string' !== typeof entry.name || '' === entry.name || entry.name.length > 64 ) {
				return;
			}
			if ( ! Array.isArray( entry.conditions ) || entry.conditions.length > SERVER_MAX_CONDITIONS ) {
				return;
			}
			var conditions = [];
			entry.conditions.forEach( function ( cond ) {
				if ( ! cond || ! keys[ cond.column ] || 'string' !== typeof cond.value || '' === cond.value || cond.value.length > 191 || -1 === SERVER_OP_VALUES.indexOf( cond.op ) ) {
					return;
				}
				conditions.push( { column: cond.column, op: cond.op, value: cond.value } );
			} );

			var sorts = [];
			if ( Array.isArray( entry.sorts ) ) {
				entry.sorts.forEach( function ( sort ) {
					if ( sorts.length >= 3 || ! sort || ! sortable[ sort.column ] || 'asc' !== sort.direction && 'desc' !== sort.direction ) {
						return;
					}
					if ( sorts.some( function ( s ) { return s.column === sort.column; } ) ) {
						return;
					}
					sorts.push( { column: sort.column, direction: sort.direction } );
				} );
			}

			var columns = null;
			if ( Array.isArray( entry.columns ) && entry.columns.length ) {
				var subset = [];
				entry.columns.forEach( function ( key ) {
					if ( keys[ key ] && -1 === subset.indexOf( key ) ) {
						subset.push( key );
					}
				} );
				if ( subset.length ) {
					columns = subset;
				}
			}

			// A view must do something: filter, sort, or narrow the columns.
			if ( ! conditions.length && ! sorts.length && ! columns ) {
				return;
			}
			views.push( {
				name: entry.name,
				combine: 'any' === entry.combine ? 'any' : 'all',
				conditions: conditions,
				sorts: sorts,
				columns: columns
			} );
		} );

		return views;
	};

	Instance.prototype.renderViews = function () {
		this.views = this.parseViews( this.viewsRaw );
		this.activeView = -1;
		if ( ! this.views.length ) {
			return;
		}
		this.buildViewBar();
	};

	/**
	 * The selector itself: the blank "table default" answer and one option
	 * per shared view. Built by renderViews() when the admin saved views,
	 * or by setupMyViews() (dt#29) for a table with none but a visitor who
	 * keeps their own.
	 */
	Instance.prototype.buildViewBar = function () {
		var self = this;
		var bar = document.createElement( 'div' );
		bar.className = 'o4dt-views';
		bar.setAttribute( 'role', 'group' );
		bar.setAttribute( 'aria-label', dtString( 'viewsLabel' ) );

		var label = document.createElement( 'label' );
		label.className = 'o4dt-views-label';
		label.textContent = dtString( 'viewsLabel' );

		var select = document.createElement( 'select' );
		select.className = 'o4dt-view-select';

		// The blank answer is the table as configured: choosing it clears
		// what a view applied. One control, both directions, no hidden state.
		var blank = document.createElement( 'option' );
		blank.value = '';
		blank.textContent = dtString( 'viewsNone' );
		select.appendChild( blank );

		this.views.forEach( function ( view, index ) {
			var option = document.createElement( 'option' );
			option.value = String( index + 1 );
			option.textContent = view.name;
			select.appendChild( option );
		} );

		select.addEventListener( 'change', function () {
			self.applyView( select.value );
		} );

		label.appendChild( select );
		bar.appendChild( label );

		this.root.insertBefore( bar, this.table );
		this.viewSelect = select;
		this.viewBar = bar;
	};

	/**
	 * One choice: program the view's condition set, sort and shown columns
	 * into the SAME state the visitor's own controls drive -- the builder
	 * panel when it is rendered (a view's filters stay visible and editable
	 * there, exactly like a chip's), the same arrays either way -- then let
	 * refresh() answer it: one debounced page fetch in server mode, the local
	 * engine in client mode. The blank answer clears everything a view
	 * applied.
	 */
	Instance.prototype.applyView = function ( value ) {
		if ( 'string' === typeof value && 'm' === value.charAt( 0 ) ) {
			this.applyMyView( value );
			return;
		}
		var index = '' === value ? -1 : parseInt( value, 10 ) - 1;
		if ( index >= 0 && ! this.views[ index ] ) {
			return;
		}
		// A private view may have set the search term (dt#29); choosing any
		// other answer clears what IT applied, exactly as for a shared view.
		if ( this.activeMyView >= 0 ) {
			this.setSearchTerm( '' );
		}
		this.activeMyView = -1;
		this.updateMyViewControls();

		if ( -1 === index ) {
			this.activeView = -1;
			this.viewColumns = null;
			this.applyViewColumns();
			this.builderCombine = 'all';
			if ( this.filterBuilder ) {
				this.clearBuilder();
				this.addCondition();
				this.builderConditions = this.collectConditions();
			} else {
				this.builderConditions = [];
			}
			this.sorts = [];
			this.applySortIndicators();
			this.current = 1;
			this.refresh();
			this.syncUrl();
			this.updatePresetChips();
			return;
		}

		this.activeView = index;
		this.programView( this.views[ index ] );
	};

	/**
	 * Programs one view (shared or private) into the builder/sort/column
	 * state and lets refresh() answer it -- see applyView().
	 */
	Instance.prototype.programView = function ( view ) {
		var self = this;
		this.viewColumns = view.columns;
		this.applyViewColumns();

		this.builderCombine = view.combine;
		if ( this.filterBuilder ) {
			this.clearBuilder();
			view.conditions.forEach( function ( cond ) {
				self.addCondition( cond );
			} );
			// Never a wall of nothing: an empty panel re-seeds one blank row.
			if ( ! this.builderRows.children.length ) {
				this.addCondition();
			}
			this.builderConditions = this.collectConditions();
		} else {
			// The panel is not rendered: the view's conditions land in the
			// same array the panel would have collected. matches() and
			// serverQueryArgs() read the array, never the panel.
			this.builderConditions = view.conditions.map( function ( cond ) {
				return { column: cond.column, op: cond.op, value: cond.value };
			} );
		}

		this.sorts = view.sorts.map( function ( sort ) {
			return { key: sort.column, dir: sort.direction };
		} );
		this.applySortIndicators();
		this.current = 1;
		this.refresh();
		this.syncUrl();
		this.updatePresetChips();
		this.beacon( 'interaction' );
	};

	/**
	 * The applied view's shown-column subset, as inline display rules on the
	 * th and every td[data-c] -- restored first, always, so consecutive
	 * views (and a fetched page's brand-new rows, re-applied from
	 * applyServerResponse) can never stack stale hiding. Only elements THIS
	 * feature hid are ever restored.
	 */
	Instance.prototype.applyViewColumns = function () {
		this.hiddenCells.forEach( function ( cell ) {
			cell.style.removeProperty( 'display' );
		} );
		this.hiddenCells = [];

		if ( ! this.viewColumns ) {
			return;
		}

		var show = {};
		this.viewColumns.forEach( function ( key ) {
			show[ key ] = true;
		} );

		var hidden = this.hiddenCells;
		this.columns.forEach( function ( col ) {
			if ( show[ col.key ] || ! col.th ) {
				return;
			}
			col.th.style.display = 'none';
			hidden.push( col.th );
		} );
		[].forEach.call( this.tbody.querySelectorAll( 'td[data-c]' ), function ( cell ) {
			var key = cell.getAttribute( 'data-c' );
			if ( ! key || show[ key ] ) {
				return;
			}
			cell.style.display = 'none';
			hidden.push( cell );
		} );
	};

	/* ------------------------------------------------------------------ *
	 * Per-user private views (dt#29). A logged-in visitor's OWN named     *
	 * views of a table: an optgroup in the same selector, "Save this     *
	 * view" for the state on screen, and "Delete my view" for the one    *
	 * applied. Nothing private is ever in the page: the views come from  *
	 * the cookie-authenticated my-views route (core's wp_rest nonce,     *
	 * fetched lazily like the editing UI's), and the server validates    *
	 * every saved view with the SAME grammar as the admin's shared views *
	 * -- this script re-checks what comes back exactly as parseViews()   *
	 * checks the shared ones, and applying one only programs state the   *
	 * visitor could have set by hand.                                    *
	 * ------------------------------------------------------------------ */

	Instance.prototype.myViewsUrl = function () {
		var root = window.ops404DataTables && window.ops404DataTables.restRoot;
		return ( root || '/?rest_route=ops404-data-tables/v1/' ) + 'tables/' + this.id + '/my-views';
	};

	/**
	 * @param {string} method GET, POST or DELETE.
	 * @param {Object|null} body The closed JSON body, or null.
	 * @return {Promise} Resolves {ok: boolean, data: Object|null}.
	 */
	Instance.prototype.sendMyViews = function ( method, body ) {
		var self = this;
		return this.editNonce().then( function ( nonce ) {
			var headers = { 'Content-Type': 'application/json' };
			if ( nonce ) {
				headers['X-WP-Nonce'] = nonce;
			}
			var init = { method: method, credentials: 'same-origin', cache: 'no-store', headers: headers };
			if ( body ) {
				init.body = JSON.stringify( body );
			}
			return fetch( self.myViewsUrl(), init );
		} ).then( function ( response ) {
			return response.json().then( function ( data ) {
				return { ok: response.ok, data: data };
			}, function () {
				return { ok: false, data: null };
			} );
		} );
	};

	/**
	 * The route's view list, validated like data-saved-views (parseViews()),
	 * plus the private views' own field: an optional search term. A view
	 * that only searches is a view here; one that does nothing is not.
	 */
	Instance.prototype.parseMyViews = function ( list ) {
		var self = this;
		var out = [];
		if ( ! Array.isArray( list ) ) {
			return out;
		}
		list.forEach( function ( entry ) {
			if ( out.length >= 10 || ! entry || 'object' !== typeof entry ) {
				return;
			}
			var search = 'string' === typeof entry.search && entry.search.length <= 191 ? entry.search : '';
			var one = self.parseViews( JSON.stringify( [ entry ] ) )[ 0 ];
			if ( ! one && '' !== search && 'string' === typeof entry.name && '' !== entry.name && entry.name.length <= 64 ) {
				one = { name: entry.name, combine: 'all', conditions: [], sorts: [], columns: null };
			}
			if ( one ) {
				one.search = search;
				out.push( one );
			}
		} );
		return out;
	};

	Instance.prototype.setupMyViews = function () {
		if ( ! this.myViewsOn || ! this.table ) {
			return;
		}
		if ( ! this.viewSelect ) {
			this.buildViewBar();
		}
		var self = this;
		var bar = this.viewBar;

		var save = document.createElement( 'button' );
		save.type = 'button';
		save.className = 'o4dt-myview-save';
		save.textContent = dtString( 'saveView' );

		var form = document.createElement( 'span' );
		form.className = 'o4dt-myview-form';
		form.hidden = true;
		var name = document.createElement( 'input' );
		name.type = 'text';
		name.className = 'o4dt-myview-name';
		name.setAttribute( 'maxlength', '64' );
		name.setAttribute( 'aria-label', dtString( 'saveViewName' ) );
		var go = document.createElement( 'button' );
		go.type = 'button';
		go.className = 'o4dt-myview-go';
		go.textContent = dtString( 'saveViewGo' );
		var cancel = document.createElement( 'button' );
		cancel.type = 'button';
		cancel.className = 'o4dt-myview-cancel';
		cancel.textContent = dtString( 'saveViewCancel' );
		form.appendChild( name );
		form.appendChild( go );
		form.appendChild( cancel );

		var remove = document.createElement( 'button' );
		remove.type = 'button';
		remove.className = 'o4dt-myview-delete';
		remove.textContent = dtString( 'deleteMyView' );
		remove.hidden = true;

		var status = document.createElement( 'span' );
		status.className = 'o4dt-myview-status';
		status.setAttribute( 'role', 'status' );
		status.setAttribute( 'aria-live', 'polite' );

		save.addEventListener( 'click', function () {
			form.hidden = false;
			save.hidden = true;
			name.value = self.activeMyView >= 0 && self.myViews[ self.activeMyView ] ? self.myViews[ self.activeMyView ].name : '';
			name.focus();
		} );
		cancel.addEventListener( 'click', function () {
			form.hidden = true;
			save.hidden = false;
			save.focus();
		} );
		go.addEventListener( 'click', function () {
			self.saveMyView( name.value );
		} );
		name.addEventListener( 'keydown', function ( event ) {
			if ( 'Enter' === event.key ) {
				event.preventDefault();
				self.saveMyView( name.value );
			} else if ( 'Escape' === event.key ) {
				cancel.click();
			}
		} );
		remove.addEventListener( 'click', function () {
			self.deleteMyView();
		} );

		bar.appendChild( save );
		bar.appendChild( form );
		bar.appendChild( remove );
		bar.appendChild( status );
		this.myViewUi = { save: save, form: form, name: name, remove: remove, status: status };

		this.sendMyViews( 'GET', null ).then( function ( result ) {
			if ( result.ok && result.data ) {
				self.myViews = self.parseMyViews( result.data.views );
				self.renderMyViewOptions();
			}
		} ).catch( function () {
			// Degrade, never die: the shared views and the table still work.
		} );
	};

	/** The "My views" optgroup, rebuilt from this.myViews. */
	Instance.prototype.renderMyViewOptions = function () {
		if ( ! this.viewSelect ) {
			return;
		}
		if ( this.myViewGroup && this.myViewGroup.parentNode ) {
			this.myViewGroup.parentNode.removeChild( this.myViewGroup );
		}
		this.myViewGroup = null;
		if ( ! this.myViews.length ) {
			return;
		}
		var group = document.createElement( 'optgroup' );
		group.setAttribute( 'label', dtString( 'myViewsLabel' ) );
		this.myViews.forEach( function ( view, index ) {
			var option = document.createElement( 'option' );
			option.value = 'm' + String( index + 1 );
			option.textContent = view.name;
			group.appendChild( option );
		} );
		this.viewSelect.appendChild( group );
		this.myViewGroup = group;
		if ( this.activeMyView >= 0 ) {
			this.viewSelect.value = 'm' + String( this.activeMyView + 1 );
		}
	};

	Instance.prototype.updateMyViewControls = function () {
		if ( this.myViewUi ) {
			this.myViewUi.remove.hidden = this.activeMyView < 0;
		}
	};

	Instance.prototype.setSearchTerm = function ( term ) {
		this.query = ( term || '' ).toLowerCase().trim();
		var box = this.root.querySelector( '.o4dt-search-input' );
		if ( box ) {
			box.value = term || '';
		}
	};

	Instance.prototype.applyMyView = function ( value ) {
		var index = parseInt( value.slice( 1 ), 10 ) - 1;
		var view = this.myViews[ index ];
		if ( ! view ) {
			return;
		}
		this.activeView = -1;
		this.activeMyView = index;
		this.updateMyViewControls();
		this.setSearchTerm( view.search || '' );
		this.programView( view );
	};

	/**
	 * Saves the state on screen under $name: the builder's conditions and
	 * combine, the sort, the shown-column subset a view applied, and the
	 * search term. The server decides whether it is a valid view.
	 */
	Instance.prototype.saveMyView = function ( name ) {
		var self = this;
		var ui = this.myViewUi;
		name = ( name || '' ).trim();
		if ( ! ui || '' === name ) {
			return;
		}
		var box = this.root.querySelector( '.o4dt-search-input' );
		var body = {
			name: name,
			combine: 'any' === this.builderCombine ? 'any' : 'all',
			conditions: this.builderConditions.map( function ( cond ) {
				return { column: cond.column, op: cond.op, value: cond.value };
			} ),
			sorts: this.sorts.map( function ( sort ) {
				return { column: sort.key, direction: sort.dir };
			} ),
			columns: this.viewColumns ? this.viewColumns.slice() : [],
			search: box ? box.value : this.query
		};
		this.sendMyViews( 'POST', body ).then( function ( result ) {
			if ( ! result.ok || ! result.data || ! Array.isArray( result.data.views ) ) {
				ui.status.textContent = ( result.data && 'string' === typeof result.data.message ) ? result.data.message : dtString( 'myViewFailed' );
				return;
			}
			self.myViews = self.parseMyViews( result.data.views );
			self.activeView = -1;
			self.activeMyView = -1;
			self.myViews.forEach( function ( view, index ) {
				if ( view.name.toLowerCase() === name.toLowerCase() ) {
					self.activeMyView = index;
				}
			} );
			self.renderMyViewOptions();
			self.updateMyViewControls();
			ui.form.hidden = true;
			ui.save.hidden = false;
			ui.status.textContent = dtString( 'myViewSaved' );
		} ).catch( function () {
			ui.status.textContent = dtString( 'myViewFailed' );
		} );
	};

	Instance.prototype.deleteMyView = function () {
		var self = this;
		var ui = this.myViewUi;
		var view = this.myViews[ this.activeMyView ];
		if ( ! ui || ! view ) {
			return;
		}
		this.sendMyViews( 'DELETE', { name: view.name } ).then( function ( result ) {
			if ( ! result.ok || ! result.data || ! Array.isArray( result.data.views ) ) {
				ui.status.textContent = ( result.data && 'string' === typeof result.data.message ) ? result.data.message : dtString( 'myViewFailed' );
				return;
			}
			self.myViews = self.parseMyViews( result.data.views );
			self.viewSelect.value = '';
			self.applyView( '' );
			self.renderMyViewOptions();
			ui.status.textContent = dtString( 'myViewDeleted' );
		} ).catch( function () {
			ui.status.textContent = dtString( 'myViewFailed' );
		} );
	};

	/* ------------------------------------------------------------------ *
	 * Inline cell editing (P01). Everything here is injected by THIS      *
	 * script and gated on the wrapper's data-edit config, which the       *
	 * SERVER computed through Edit\EditPolicy (Frontend\EditSurface):     *
	 * {enabled:true, actorKind:'editor'|'owner', writableColumns:[...]}.  *
	 * The config is the permission set -- the client never decides who    *
	 * may write from the data it sees. Per row, the same render carries   *
	 * data-rev (the row's edit_revision, the CAS token every update and   *
	 * delete must name back) and, for own-row actors, data-own-row on     *
	 * exactly the rows the server said they own.                          *
	 *                                                                     *
	 * One edit session per instance, a four-state machine:                *
	 *   editing -> saving -> (stored -> idle | 409 -> conflict)           *
	 *   conflict -> retry-on-fresh -> saving | cancel -> editing          *
	 * The visitor's typed value is NEVER discarded by anything the        *
	 * script does on its own -- Esc is the only cancel, and a 409 keeps   *
	 * the input (still holding the typed value) on screen until the       *
	 * visitor picks Retry or Cancel.                                      *
	 *                                                                     *
	 * The one SERVER-MODE exception, and why: a fetched page replaces     *
	 * the tbody wholesale, and the row an open editor was opened on no    *
	 * longer exists on the page. applyServerResponse() closes such a      *
	 * session before the swap -- the alternative, leaving it open,        *
	 * orphans the input on a detached subtree where it is invisible yet   *
	 * still blocks every new beginEdit() until reload. The swap is the    *
	 * answer to the visitor's OWN page change, not the script discarding  *
	 * work on its own behalf; on a client-mode table refresh() re-appends *
	 * the same row nodes, so the inline editor keeps the never-discard    *
	 * contract in full there.                                             *
	 * ------------------------------------------------------------------ */

	/**
	 * Parses and shape-checks the wrapper's data-edit JSON. The server only
	 * ever emits the one shape EditSurface builds; every check here is
	 * defence against stale or forged markup, and any surprise answer is
	 * null -- degrade to the plain table, exactly what a visitor without
	 * the attribute sees. Bounded like the surfaces it mirrors: at most 64
	 * writable columns (EditPolicy::MAX_CELLS), duplicate keys collapse.
	 */
	function parseEditConfig( raw ) {
		var parsed;
		try {
			parsed = JSON.parse( raw || '' );
		} catch ( e ) {
			return null;
		}
		if ( ! parsed || 'object' !== typeof parsed || Array.isArray( parsed ) ) {
			return null;
		}
		if ( true !== parsed.enabled ) {
			return null;
		}
		if ( 'editor' !== parsed.actorKind && 'owner' !== parsed.actorKind ) {
			return null;
		}
		if ( ! Array.isArray( parsed.writableColumns ) || ! parsed.writableColumns.length || parsed.writableColumns.length > 64 ) {
			return null;
		}

		var columns = {};
		var keys = [];
		parsed.writableColumns.forEach( function ( key ) {
			if ( 'string' !== typeof key || '' === key || columns[ key ] ) {
				return;
			}
			columns[ key ] = true;
			keys.push( key );
		} );
		return keys.length ? { actor: parsed.actorKind, columns: columns } : null;
	}

	/**
	 * A CHILD section's editing config (dt#8's named deferral, this
	 * slice) -- the same defence stance parseEditConfig() takes against
	 * stale or forged data, applied to the section's richer shape. The
	 * server computes it through the CHILD table's own EditSurface
	 * (Frontend\ChildTables::child_edit_config()); anything surprising in
	 * a client-side copy refuses the WHOLE config, degrading that section
	 * to plain rows -- which is always safe to show.
	 *
	 * Accepts the raw JSON attribute (the client-mode bake) or the already-
	 * parsed object (the children route's child_edit key). `columns` is
	 * the child table's VISIBLE columns with display metadata -- the model
	 * the client builds editors, created rows and conflict panels from --
	 * each carrying `writable` from the child's own EditPolicy whitelist.
	 * `create`, when present, names the match column and the parent key
	 * VALUE pre-filled into it: the visitor never chooses a foreign key,
	 * and the server's own boundary re-validates the payload regardless.
	 *
	 * @param {string|Object} raw The data-child-edit attribute or the response's child_edit value.
	 */
	function parseChildEditConfig( raw ) {
		var parsed = raw;
		if ( 'string' === typeof raw ) {
			try {
				parsed = JSON.parse( raw );
			} catch ( e ) {
				return null;
			}
		}
		if ( ! parsed || 'object' !== typeof parsed || Array.isArray( parsed ) ) {
			return null;
		}
		if ( true !== parsed.enabled ) {
			return null;
		}
		if ( 'editor' !== parsed.actorKind && 'owner' !== parsed.actorKind ) {
			return null;
		}
		if ( ! Array.isArray( parsed.columns ) || ! parsed.columns.length || parsed.columns.length > 64 ) {
			return null;
		}

		var columns = [];
		var seen = {};
		for ( var i = 0; i < parsed.columns.length; i++ ) {
			var col = parsed.columns[ i ];
			if ( ! col || 'object' !== typeof col || Array.isArray( col ) ) {
				return null;
			}
			if ( 'string' !== typeof col.key || '' === col.key || seen[ col.key ] ) {
				return null;
			}
			if ( 'string' !== typeof col.label ) {
				return null;
			}
			seen[ col.key ] = true;
			columns.push( {
				key: col.key,
				label: col.label,
				type: 'string' === typeof col.type ? col.type : 'text',
				currency: 'string' === typeof col.currency ? col.currency : '',
				writable: true === col.writable
			} );
		}

		var create = null;
		if ( parsed.create && 'object' === typeof parsed.create && ! Array.isArray( parsed.create ) ) {
			if (
				'string' === typeof parsed.create.column && seen[ parsed.create.column ] &&
				'string' === typeof parsed.create.value
			) {
				// Defence in depth on a stale or forged copy: a create pair
				// naming a column the config itself marks read-only is
				// refused whole -- the server whitelist would refuse the
				// payload anyway, and an affordance that cannot land is
				// never drawn.
				for ( var j = 0; j < columns.length; j++ ) {
					if ( columns[ j ].key === parsed.create.column && columns[ j ].writable ) {
						create = { column: parsed.create.column, value: parsed.create.value };
					}
				}
			}
		}

		return { actor: parsed.actorKind, columns: columns, create: create };
	}

	/**
	 * The native input type an editor for a column of this TYPE uses -- the
	 * SAME type-to-native-input mapping filterControl() already established
	 * (its {date,time} pickers, number otherwise), extended with the string
	 * types that carry their own native validation (email/url) and plain
	 * text for everything else. Never a second conversion rule: what the
	 * visitor types here is the exact string the server's TypeCaster
	 * validates.
	 */
	function editInputType( col ) {
		if ( 'number' === col.type || 'currency' === col.type ) {
			return 'number';
		}
		if ( 'date' === col.type || 'time' === col.type ) {
			return col.type;
		}
		if ( 'email' === col.type ) {
			return 'email';
		}
		if ( 'url' === col.type ) {
			return 'url';
		}
		return 'text';
	}

	/**
	 * The VALUE text of a cell, ignoring any control another enhancer
	 * nested into it (the Pro add-on's master-detail "+" sits in the first
	 * cell ahead of the value). Text nodes concatenate; a link cell's one
	 * anchor IS the value (url/email columns render their raw value as the
	 * link text); anything else contributes nothing.
	 */
	function cellValueText( cell ) {
		var out = '';
		[].forEach.call( cell.childNodes, function ( node ) {
			if ( 1 === node.nodeType && 'a' === node.tagName.toLowerCase() ) {
				out += node.textContent;
			} else if ( 3 === node.nodeType || '#text' === node.tagName ) {
				out += node.textContent;
			}
		} );
		return out.trim();
	}

	/**
	 * Whether a pre-edit child node is a FOREIGN element another enhancer
	 * placed in the cell, which a commit keeps, rather than the server's own
	 * rendering of the value, which a commit replaces. Every enhancer that
	 * adds a control to a cell adds a <button> (this file's child-link "+",
	 * Pro's detail.js toggle and public-tables.js "Show details"); the
	 * value renderings are links (url/email), images and the star-rating
	 * span. Keeping those would leave a stale copy beside the new value --
	 * a url cell used to show two links after an edit.
	 */
	function isForeignElement( node ) {
		return 1 === node.nodeType && 'button' === node.tagName.toLowerCase();
	}

	/**
	 * The value an editor input OPENS with. Text-family columns open on
	 * the cell's value text. The numeric family cannot (a currency cell
	 * shows "$15.00"; a number input would reject it) -- but its data-v
	 * sort key IS the typed encoding (TypeCaster::sort_key(): integer
	 * cents, YYYYMMDD digits, seconds since midnight, the number itself),
	 * so the input opens on the INVERSE of the same rangeInputValue()
	 * conversion the range filter applies. The two can never disagree
	 * about units: both derive from the one attribute.
	 */
	function editSeedValue( col, cell ) {
		var key = cell.hasAttribute( 'data-v' ) ? cell.getAttribute( 'data-v' ) : null;
		var textValue = cellValueText( cell );

		if ( null === key ) {
			return textValue;
		}
		if ( 'date' === col.type && /^\d{8}$/.test( key ) ) {
			return key.slice( 0, 4 ) + '-' + key.slice( 4, 6 ) + '-' + key.slice( 6, 8 );
		}
		if ( 'time' === col.type && /^\d+$/.test( key ) ) {
			var seconds = parseInt( key, 10 );
			var hours = Math.floor( seconds / 3600 );
			var minutes = Math.floor( ( seconds % 3600 ) / 60 );
			return ( hours < 10 ? '0' : '' ) + hours + ':' + ( minutes < 10 ? '0' : '' ) + minutes;
		}
		if ( 'currency' === col.type && /^-?\d+$/.test( key ) ) {
			return centsToDecimal( key, currencyMinorUnits( col.currency ) );
		}
		if ( 'number' === col.type ) {
			return key;
		}
		return textValue;
	}

	/**
	 * Integer minor units -> the plain decimal string a native number
	 * input carries (editSeedValue()'s currency case). String arithmetic
	 * only -- the same no-float discipline Support\Money::format()
	 * follows, because parseFloat( cents )/100 is exactly the drift that
	 * turns 12345 cents into 123.45000000000001.
	 */
	function centsToDecimal( cents, units ) {
		var negative = '-' === cents.charAt( 0 );
		var digits = negative ? cents.slice( 1 ) : cents;
		var out;

		if ( 0 === units ) {
			out = digits;
		} else {
			while ( digits.length <= units ) {
				digits = '0' + digits;
			}
			out = digits.slice( 0, digits.length - units ) + '.' + digits.slice( digits.length - units );
		}
		return ( negative ? '-' : '' ) + out;
	}

	/**
	 * The cell content a stored RAW value renders as -- the client mirror
	 * of the shapes TypeCaster::html() emits (anchor for url/email, image
	 * for image, plain text otherwise), built with createElement/
	 * textContent/property assignment only, never innerHTML with data.
	 * FORMATTED display (Money::format, the site's date_format) stays a
	 * server concern: a cell this rebuilt shows the raw value until the
	 * next full render, which for text -- the common writable column --
	 * is byte-identical anyway.
	 */
	function editCellContent( col, raw ) {
		var value = String( raw );

		if ( 'url' === col.type || 'email' === col.type ) {
			var link = document.createElement( 'a' );
			if ( 'url' === col.type ) {
				link.href = value;
				link.rel = 'nofollow noopener';
			} else {
				link.href = 'mailto:' + value;
			}
			link.textContent = value;
			return link;
		}
		if ( 'image' === col.type ) {
			var img = document.createElement( 'img' );
			img.src = value;
			img.alt = col.label;
			img.loading = 'lazy';
			img.decoding = 'async';
			return img;
		}

		var node = document.createTextNode( value );
		return node;
	}

	/**
	 * The editing state machine's DELEGATED senses, bound once per instance
	 * whether or not THIS table's own data-edit config exists: a visitor
	 * the parent table refuses may still hold the CHILD table's own surface
	 * (dt#8's named deferral, this slice), and a child section's cells are
	 * descendants of this tbody -- the same bubbles carry both. Every
	 * handler gates on mayEditCell()/mayEditRow(), which resolve the cell's
	 * scope (child section config, or the parent's own), so on a table with
	 * no config at all these listeners are provably inert.
	 */
	Instance.prototype.bindEditEvents = function () {
		var self = this;

		// The same senses cover the detail dialog when it exists (its
		// content is borrowed drawer markup -- a child section with its
		// affordances must stay editable there).
		this.bindEditSenses( this.tbody );

		// The grid's delegated senses, bound ONCE here (not per toggle) so
		// enter/exit cycles never stack listeners. Each one is inert unless
		// gridActive is true.
		this.tbody.addEventListener( 'input', function ( event ) {
			self.onGridInput( event );
		} );
		this.tbody.addEventListener( 'paste', function ( event ) {
			self.onGridPaste( event );
		} );
	};

	/**
	 * The per-cell editing senses on ONE container: open on dblclick and
	 * on Enter over a focused writable cell, commit on Enter/Tab/focus
	 * leaving the open input, cancel on Escape. The tbody binds them at
	 * init; ensureModal() binds the dialog body when it is first built.
	 */
	Instance.prototype.bindEditSenses = function ( el ) {
		var self = this;

		el.addEventListener( 'dblclick', function ( event ) {
			var cell = event.target.closest ? event.target.closest( 'td[data-c]' ) : null;
			if ( cell ) {
				self.beginEdit( cell );
			}
		} );

		el.addEventListener( 'keydown', function ( event ) {
			self.onEditKeydown( event );
		} );

		// focusout (not blur) because it bubbles: the delegated listener
		// here catches the input no matter which cell hosts it.
		el.addEventListener( 'focusout', function ( event ) {
			if ( self.editSession && event.target === self.editSession.input && 'editing' === self.editSession.state ) {
				self.commitEdit( null );
			}
		} );
	};

	/** The editing UI's boot: inject affordances, bind the delegated events. */
	Instance.prototype.setupEditing = function () {
		// No permission config, no affordances. A server-mode table DOES get
		// them now (dt#17's server-mode slice): the config is the same
		// EditSurface answer a client-mode render carries, the first page's
		// rows are marker-baked server-side, and every FETCHED page carries
		// its identity in the response's edit_rows map (bindServerEdits).
		if ( ! this.edit ) {
			return;
		}

		var self = this;

		this.addEditColumn();
		this.ensureEditStatus();

		var bar = this.root.querySelector( '.o4dt-controls' );
		if ( bar ) {
			var add = document.createElement( 'button' );
			add.type = 'button';
			add.className = 'o4dt-add-row';
			add.textContent = dtString( 'addRow' );
			add.addEventListener( 'click', function () {
				self.addRow();
			} );
			bar.appendChild( add );

			// The spreadsheet toggle (dt#17). Only an actor the config names
			// as able to write ANY row gets it: an editor (and any future
			// full-permission kind the config may grow -- the gate is the
			// actor kind, never a client-side guess from the data). An
			// own-row actor keeps the per-cell editor and never sees this,
			// so the grid's "every visible row" premise stays true.
			//
			// SERVER MODE gets the PAGE-SCOPED grid (dt#29): the rows the
			// current fetch put in the DOM, each with the CAS token the
			// server bound to it, and nothing else -- the view freezes while
			// it is open (lockPageGrid()). canSpreadsheet() answers the
			// same; both gates must move together or not at all.
			if ( 'editor' === this.edit.actor ) {
				this.gridToggle = document.createElement( 'button' );
				this.gridToggle.type = 'button';
				this.gridToggle.className = 'o4dt-grid-toggle';
				this.gridToggle.setAttribute( 'aria-pressed', 'false' );
				this.gridToggle.textContent = dtString( 'spreadsheetView' );
				this.gridToggle.addEventListener( 'click', function () {
					self.toggleGrid();
				} );
				bar.appendChild( this.gridToggle );
			}
		}
	};

	/**
	 * The shared status line, created on FIRST use -- by the parent's own
	 * affordances or by a child section's binding, whichever this visitor
	 * meets first. A table with neither keeps the exact pre-editing DOM.
	 */
	Instance.prototype.ensureEditStatus = function () {
		if ( this.editStatus ) {
			return;
		}
		this.editStatus = document.createElement( 'p' );
		this.editStatus.className = 'o4dt-edit-status';
		this.editStatus.setAttribute( 'role', 'status' );
		this.editStatus.setAttribute( 'aria-live', 'polite' );
		this.editStatus.hidden = true;
		this.root.insertBefore( this.editStatus, this.pager );
	};

	/**
	 * The editing scope a row answers to: its child section's bound scope
	 * (dt#8's named deferral, this slice), or null for a row of THIS
	 * table -- whose rules this.edit carries. `closest()` walks ancestors,
	 * so a master row and its drawer never resolve to a scope (the section
	 * is their DESCENDANT); only rows inside the nested child table do.
	 */
	Instance.prototype.childScopeFor = function ( tr ) {
		var section = tr && tr.closest ? tr.closest( '.o4dt-child-section' ) : null;
		if ( ! section ) {
			return null;
		}
		for ( var i = 0; i < this.childScopes.length; i++ ) {
			if ( this.childScopes[ i ].el === section ) {
				return this.childScopes[ i ];
			}
		}
		return null;
	};

	/**
	 * Whether THIS row may carry editing affordances at all: every marked
	 * row has data-rev (the CAS token); an own-row actor additionally
	 * needs the server's data-own-row marker. Editors mark every row the
	 * render carried a revision for. Inside a child section the same
	 * reading applies against the CHILD's own config -- the parent context
	 * adds nothing.
	 */
	Instance.prototype.mayEditRow = function ( tr ) {
		var scope = this.childScopeFor( tr );
		if ( scope ) {
			return !! ( tr.getAttribute( 'data-rev' ) && ( 'editor' === scope.actor || tr.hasAttribute( 'data-own-row' ) ) );
		}
		if ( ! this.edit || ! tr.getAttribute( 'data-rev' ) ) {
			return false;
		}
		return 'editor' === this.edit.actor || tr.hasAttribute( 'data-own-row' );
	};

	/** Whether THIS cell may open an editor: a writable column of an editable row. */
	Instance.prototype.mayEditCell = function ( cell ) {
		var tr = cell.closest ? cell.closest( 'tr' ) : null;
		if ( ! tr || ! this.mayEditRow( tr ) ) {
			return false;
		}
		var key = cell.getAttribute( 'data-c' );
		if ( ! key ) {
			return false;
		}
		var scope = this.childScopeFor( tr );
		if ( scope ) {
			// The child config's own writable set is the whole gate: every
			// entry in it is by construction a real visible column of the
			// child table, which is the check the parent path's
			// this.columns.some() mirrors.
			return scope.columns.some( function ( col ) {
				return col.key === key && col.writable;
			} );
		}
		if ( ! this.edit ) {
			return false;
		}
		return !! ( this.edit.columns[ key ] && this.columns.some( function ( col ) {
			return col.key === key;
		} ) );
	};

	/**
	 * The column model a row's session reads: the scope's child columns
	 * (server-provided key/label/type/currency, render order) or this
	 * table's own header-derived model.
	 */
	Instance.prototype.rowColumns = function ( tr ) {
		var scope = this.childScopeFor( tr );
		return scope ? scope.columns : this.columns;
	};

	/**
	 * The one extra column the editing UI owns: a per-row actions cell
	 * (Delete). Injected, never server-rendered -- the actions <th> and
	 * every <td> appear only when a config exists, so the degrade paths
	 * keep the exact pre-P01 shape. Rows the actor may not edit still get
	 * the (empty) cell so the grid stays rectangular.
	 */
	Instance.prototype.addEditColumn = function () {
		var th = document.createElement( 'th' );
		th.setAttribute( 'scope', 'col' );
		th.className = 'o4dt-edit-actions-head';
		th.textContent = dtString( 'rowActionsLabel' );
		// The MASTER header row, never the structure rows (the merged-cells
		// slice): the actions column aligns with data cells, so its header
		// belongs on the row the column model is built from.
		var masterRow = null;
		[].some.call( this.table.querySelector( 'thead' ).querySelectorAll( 'tr' ), function ( row ) {
			if ( ! row.classList.contains( 'o4dt-head-groups' ) && ! row.classList.contains( 'o4dt-head-sub' ) ) {
				masterRow = row;
				return true;
			}
			return false;
		} );
		if ( masterRow ) {
			masterRow.appendChild( th );
		}
		this.editColumn = true;

		// Direct children only -- a linked child table's rows inside a
		// detail drawer are never given the (empty) actions cell.
		this.dataRows().forEach( function ( tr ) {
			this.appendActionsCell( tr );
		}, this );
	};

	/**
	 * One row's actions cell (and the keyboard affordance: writable cells
	 * of editable rows become tab stops, so Enter-on-focused-cell opens
	 * the editor without a mouse).
	 */
	Instance.prototype.appendActionsCell = function ( tr ) {
		var self = this;
		var scope = this.childScopeFor( tr );
		var td = document.createElement( 'td' );
		td.className = 'o4dt-edit-actions';

		if ( this.mayEditRow( tr ) ) {
			var button = document.createElement( 'button' );
			button.type = 'button';
			button.className = 'o4dt-row-delete';
			button.setAttribute( 'aria-label', dtString( 'deleteRowLabel' ) );
			// A glyph, not a word -- the translatable meaning is the
			// aria-label, the same rule the builder's remove button set.
			button.textContent = '\u00d7';
			button.addEventListener( 'click', function () {
				self.requestRowDelete( tr, button );
			} );
			// Leaving the armed button (Tab or a click elsewhere blurs it)
			// disarms it: an unconfirmed delete never outlives attention.
			button.addEventListener( 'focusout', function () {
				self.disarmRowDelete( button );
			} );
			button.addEventListener( 'keydown', function ( event ) {
				if ( 'Escape' === event.key || 'Tab' === event.key ) {
					self.disarmRowDelete( button );
				}
			} );
			td.appendChild( button );

			this.rowColumns( tr ).forEach( function ( col ) {
				if ( scope ? ! col.writable : ! self.edit.columns[ col.key ] ) {
					return;
				}
				var cell = tr.querySelector( '[data-c="' + col.key + '"]' );
				if ( cell ) {
					cell.setAttribute( 'tabindex', '0' );
				}
			} );
		}

		tr.appendChild( td );
	};

	/**
	 * The delete confirmation -- a REAL control, never a native confirm()
	 * (this repo's own pinned rule, for the reasons
	 * tests/Unit/NoNativeDialogsTest.php documents at length: a browser
	 * dialog cannot be translated, cannot be styled, and once the tab has
	 * suppressed dialogs it answers "cancel" silently). The first click
	 * ARMS the button into its explicit "Confirm delete" state; the second
	 * click on the armed control deletes. Moving focus away disarms.
	 */
	Instance.prototype.requestRowDelete = function ( tr, button ) {
		if ( ! this.mayEditRow( tr ) ) {
			return;
		}
		if ( ! button.hasAttribute( 'data-armed' ) ) {
			this.disarmAllRowDeletes();
			button.setAttribute( 'data-armed', '1' );
			button.textContent = dtString( 'deleteConfirmLabel' );
			return;
		}
		this.disarmAllRowDeletes();
		this.deleteRow( tr );
	};

	Instance.prototype.disarmAllRowDeletes = function () {
		// The open dialog hosts borrowed drawer content -- a child section's
		// armed button disarms with the rest, or an unconfirmed delete would
		// outlive the attention it belonged to.
		var roots = [ this.tbody ];
		if ( this.modal && ! this.modal.overlay.hidden ) {
			roots.push( this.modal.body );
		}
		roots.forEach( function ( root ) {
			[].forEach.call( root.querySelectorAll( '.o4dt-row-delete[data-armed]' ), function ( button ) {
				this.disarmRowDelete( button );
			}, this );
		}, this );
	};

	Instance.prototype.disarmRowDelete = function ( button ) {
		if ( ! button.hasAttribute( 'data-armed' ) ) {
			return;
		}
		button.removeAttribute( 'data-armed' );
		button.textContent = '\u00d7';
	};

	Instance.prototype.onEditKeydown = function ( event ) {
		// Grid mode owns the keyboard while it is open: Enter/arrows/Tab are
		// NAVIGATION there, not open/commit, so the per-cell machine below
		// never sees the event.
		if ( this.gridActive ) {
			this.onGridKeydown( event );
			return;
		}

		var session = this.editSession;

		if ( ! session || event.target !== session.input ) {
			// The opening affordance: Enter on a focused writable cell.
			if ( 'Enter' === event.key && event.target && event.target.closest ) {
				var cell = event.target.closest( 'td[data-c]' );
				if ( cell && this.mayEditCell( cell ) ) {
					event.preventDefault();
					this.beginEdit( cell );
				}
			}
			return;
		}

		if ( 'Escape' === event.key ) {
			event.preventDefault();
			this.cancelEdit();
			return;
		}
		if ( 'Enter' === event.key ) {
			event.preventDefault();
			this.commitEdit( null );
			return;
		}
		if ( 'Tab' === event.key ) {
			// Tab commits and MOVES to the next writable cell of the row.
			event.preventDefault();
			this.commitEdit( this.nextEditableCell( session ) );
		}
	};

	/** The next writable cell after this session's, in column order. */
	Instance.prototype.nextEditableCell = function ( session ) {
		var self = this;
		var scope = session.scope;
		var after = false;
		var found = null;

		this.rowColumns( session.tr ).some( function ( col ) {
			if ( col.key === session.col.key ) {
				after = true;
				return false;
			}
			if ( ! after || ( scope ? ! col.writable : ! self.edit.columns[ col.key ] ) ) {
				return false;
			}
			var cell = session.tr.querySelector( '[data-c="' + col.key + '"]' );
			if ( cell ) {
				found = cell;
				return true;
			}
			return false;
		} );
		return found;
	};

	Instance.prototype.beginEdit = function ( cell ) {
		// Grid mode: the writable cells already ARE inputs -- an inline
		// editor opening inside one would nest an editor in an editor.
		if ( this.editSession || this.gridActive || ! this.mayEditCell( cell ) ) {
			return;
		}

		this.dismissConflict();

		var tr = cell.closest( 'tr' );
		var scope = this.childScopeFor( tr );
		var key = cell.getAttribute( 'data-c' );
		var col = this.rowColumns( tr ).filter( function ( c ) {
			return c.key === key;
		} )[ 0 ];
		var seed = editSeedValue( col, cell );

		var input = document.createElement( 'input' );
		input.type = editInputType( col );
		input.className = 'o4dt-edit-input';
		input.setAttribute( 'aria-label', ( dtString( 'editColumnLabel' ) || 'Edit %s' ).replace( '%s', col.label ) );
		if ( 'number' === input.type ) {
			input.step = 'any';
		}
		input.value = seed;

		var previous = [].slice.call( cell.childNodes );
		while ( cell.firstChild ) {
			cell.removeChild( cell.firstChild );
		}
		cell.appendChild( input );

		this.editSession = {
			tr: tr,
			cell: cell,
			col: col,
			// The row's answering config: a bound child scope (the CHILD
			// table's routes and rules), or null for a row of THIS table.
			// sendEdit(), afterWrite() and the conflict panel all read it.
			scope: scope,
			input: input,
			previous: previous,
			original: seed,
			rowId: tr.getAttribute( 'data-row' ),
			revision: parseInt( tr.getAttribute( 'data-rev' ), 10 ) || 0,
			pending: null,
			incoming: null,
			state: 'editing'
		};

		input.focus();
		if ( input.select ) {
			input.select();
		}
	};

	/** Restores the cell's pre-edit children without ever re-parsing markup. */
	Instance.prototype.restoreCell = function ( session ) {
		var cell = session.cell;
		while ( cell.firstChild ) {
			cell.removeChild( cell.firstChild );
		}
		session.previous.forEach( function ( node ) {
			cell.appendChild( node );
		} );
	};

	Instance.prototype.cancelEdit = function () {
		var session = this.editSession;
		// Never mid-flight: a save in progress owns the cell until its
		// response lands (Esc during 'saving' is ignored, not a cancel).
		if ( ! session || 'saving' === session.state ) {
			return;
		}
		this.editSession = null;
		this.dismissConflict();
		this.restoreCell( session );
		this.clearEditStatus();
	};

	/**
	 * Commits the session: an unchanged value is just a cancel; otherwise
	 * POST the typed cell with the row's CURRENT revision (the CAS token
	 * the server's render carried). $next, when given, is the cell Tab
	 * should move to once the commit settles.
	 */
	Instance.prototype.commitEdit = function ( next ) {
		var session = this.editSession;
		if ( ! session || 'editing' !== session.state ) {
			return;
		}

		var value = session.input.value;
		if ( value === session.original ) {
			this.cancelEdit();
			if ( next ) {
				this.beginEdit( next );
			}
			return;
		}

		var cells = {};
		cells[ session.col.key ] = value;
		session.pending = cells;
		session.state = 'saving';
		session.next = next || null;

		// The scope picks the route: a child session speaks the CHILD
		// table's rows route, a row of this table its own.
		this.sendEdit( 'POST', '/' + session.rowId, { revision: session.revision, cells: cells }, session.scope )
			.then( this.handleEditResponse.bind( this ) )
			.catch( this.editFailed.bind( this ) );
	};

	/**
	 * The one response interpreter for cell commits and deletes (a delete
	 * session is the same object with pending === null): stored -> adopt
	 * (a cell rebuild for commits, a row removal for deletes); 409
	 * edit_row_stale -> the conflict panel (the response carries the
	 * CURRENT row -- the whole point of the refusal); 404 -> the row is
	 * gone, show that and drop it from the DOM; anything else failed
	 * without landing.
	 */
	Instance.prototype.handleEditResponse = function ( response ) {
		var session = this.editSession;
		var self = this;

		if ( response.ok ) {
			return response.json().then( function ( row ) {
				if ( session.pending ) {
					self.applyEditStored( row );
					return;
				}
				self.editSession = null;
				self.dismissConflict();
				self.purgeGridRow( session.tr );
				self.removeRowDom( session.tr );
				self.clearEditStatus();
				self.afterWrite( session.scope );
			} );
		}

		if ( 409 === response.status ) {
			return response.json().then( function ( payload ) {
				var incoming = payload && payload.data && payload.data.row ? payload.data.row : null;
				if ( ! incoming || 'number' !== typeof incoming.edit_revision ) {
					self.editFailed();
					return;
				}
				session.incoming = incoming;
				session.state = 'conflict';
				self.showConflict( session );
			} );
		}

		if ( 404 === response.status ) {
			this.editSession = null;
			this.dismissConflict();
			this.purgeGridRow( session.tr );
			this.removeRowDom( session.tr );
			this.setEditStatus( dtString( 'rowMissing' ) );
			this.afterWrite( session.scope );
			return;
		}

		this.editFailed();
	};

	Instance.prototype.editFailed = function () {
		var session = this.editSession;
		this.setEditStatus( dtString( 'saveFailed' ) );
		if ( session && session.input ) {
			// The typed value is NOT discarded: back to 'editing', input
			// and all, so Enter retries with what the visitor still sees.
			session.state = 'editing';
		} else {
			// A failed delete has nothing to keep -- release the row.
			this.editSession = null;
			this.dismissConflict();
		}
	};

	/**
	 * Adopts a stored write: the response row carries the row's NEXT
	 * revision (the new CAS token) and the raw stored values. The edited
	 * cell is rebuilt from the value the visitor typed (what the server
	 * now stores), its sort key updated through the same
	 * rangeInputValue() conversion the seed came in by, and the index is
	 * rebuilt so search/sort immediately see the new truth.
	 */
	Instance.prototype.applyEditStored = function ( row ) {
		var session = this.editSession;
		if ( ! session || ! row || 'number' !== typeof row.edit_revision ) {
			this.editFailed();
			return;
		}

		var value = session.pending ? session.pending[ session.col.key ] : '';
		session.tr.setAttribute( 'data-rev', String( row.edit_revision ) );
		this.setCellValue( session.cell, session.col, value, session.previous );

		var scope = session.scope;
		this.editSession = null;
		this.dismissConflict();
		this.clearEditStatus();
		this.afterWrite( scope );

		if ( session.next ) {
			this.beginEdit( session.next );
		}
	};

	/**
	 * Writes a stored raw value into a cell: content via
	 * editCellContent() (createElement/textContent only), and the sort key
	 * through the ONE conversion seam this file already owns -- a numeric
	 * family column gets rangeInputValue() of the typed value as data-v
	 * (the exact encoding TypeCaster::sort_key() produced server-side for
	 * values of this shape); a text-family column carries no data-v to
	 * speak of (its sort key is the folded display text), and a url/image
	 * column's stripped key is dropped rather than guessed at -- the
	 * fallback sortValue() path holds until the next full render.
	 *
	 * $previous is the cell's PRE-EDIT child list: any ELEMENT in it that
	 * another enhancer placed there (the Pro add-on's master-detail
	 * toggle) is re-attached ahead of the new value -- only the VALUE text
	 * is this feature's to replace, and destroying a sibling feature's
	 * control to update a cell is not ours to do. The editor's own input
	 * is never in that list, so it never survives a commit.
	 *
	 * @param {Node[]} previous The session's captured pre-edit children.
	 */
	Instance.prototype.setCellValue = function ( cell, col, value, previous ) {
		var keep = ( previous || [] ).filter( isForeignElement );
		while ( cell.firstChild ) {
			cell.removeChild( cell.firstChild );
		}
		keep.forEach( function ( node ) {
			cell.appendChild( node );
		} );
		cell.appendChild( editCellContent( col, value ) );

		if ( isNumericType( col.type ) ) {
			var key = rangeInputValue( col, value );
			if ( '' !== key ) {
				cell.setAttribute( 'data-v', key );
			}
		} else if ( cell.hasAttribute( 'data-v' ) ) {
			cell.removeAttribute( 'data-v' );
		}
	};

	/**
	 * Post-write re-sync. Scoped: a CHILD-row write needs nothing here --
	 * the response row was adopted in place inside its section, and the
	 * child table's rows are not part of THIS instance's index (dataRows()
	 * reads direct tbody children only). A write to one of this table's
	 * rows re-syncs the index -- after a server-mode fetch, which is the
	 * DOM the store keeps there.
	 *
	 * @param {Object|null} scope The session's editing scope; null for this table's own rows.
	 */
	Instance.prototype.afterWrite = function ( scope ) {
		if ( scope ) {
			return;
		}
		if ( this.serverActive() ) {
			// The page-scoped grid (dt#29): its saves adopted each row's
			// stored revision in place; the page is re-fetched -- server
			// truth, server order -- when the visitor leaves the grid.
			if ( this.gridActive ) {
				return;
			}
			this.scheduleServerFetch();
			return;
		}
		// A write may have changed a value inside a merge run (the merged-
		// cells slice): flatten first so the covered rows' copies of the old
		// value cannot survive the write as stale text.
		this.flattenSpans();
		this.buildIndex();
		this.refresh();
	};

	Instance.prototype.setEditStatus = function ( message ) {
		if ( ! this.editStatus ) {
			return;
		}
		this.editStatus.textContent = message;
		this.editStatus.hidden = ! message;
	};

	Instance.prototype.clearEditStatus = function () {
		this.setEditStatus( '' );
	};

	Instance.prototype.removeRowDom = function ( tr ) {
		// A Pro master-detail row's hidden detail sibling belongs to THIS
		// row; leaving it behind would orphan a hidden <tr> in the tbody.
		var detail = tr.nextElementSibling;
		if ( detail && detail.classList.contains( 'o4dt-detail' ) ) {
			if ( detail.parentNode ) {
				detail.parentNode.removeChild( detail );
			}
		}
		if ( tr.parentNode ) {
			tr.parentNode.removeChild( tr );
		}
	};

	/* ------------------------------------------------------------------ *
	 * The 409 contract, made visible. The incoming row the refusal       *
	 * carries is shown INLINE, per changed cell, as yours-vs-theirs;     *
	 * the visitor's typed value stays in the editor input the whole      *
	 * time, and nothing is overwritten until they explicitly choose      *
	 * retry-on-fresh (which rebases onto the incoming revision and       *
	 * re-sends).                                                          *
	 * ------------------------------------------------------------------ */

	/**
	 * The yours-vs-theirs paragraphs one 409 panel lists, one per CHANGED
	 * cell (an agreeing cell is not a conflict and is not listed). Shared by
	 * the inline editor's panel (showConflict) and the grid's per-row panels
	 * (showGridConflict) -- one reading of "what actually differs", never
	 * two. Text only: the values land through createTextNode, never markup.
	 *
	 * @param {HTMLElement} td The panel cell to append into.
	 * @param {Object} cells Column key => the visitor's typed value.
	 * @param {Object} incoming The CURRENT row the 409 carried.
	 */
	function appendConflictCells( td, columns, cells, incoming ) {
		Object.keys( cells ).forEach( function ( key ) {
			var theirs = incoming.data && 'undefined' !== typeof incoming.data[ key ] ? String( incoming.data[ key ] ) : '';
			var yours = String( cells[ key ] );
			if ( theirs === yours ) {
				return;
			}
			var col = columns.filter( function ( c ) {
				return c.key === key;
			} )[ 0 ];

			var row = document.createElement( 'p' );
			row.className = 'o4dt-conflict-cell';
			row.appendChild( document.createTextNode( ( col ? col.label : key ) + ' — ' ) );

			var yoursLabel = document.createElement( 'strong' );
			yoursLabel.textContent = dtString( 'conflictYours' ) + ': ';
			row.appendChild( yoursLabel );
			row.appendChild( document.createTextNode( yours + ' · ' ) );

			var theirsLabel = document.createElement( 'strong' );
			theirsLabel.textContent = dtString( 'conflictTheirs' ) + ': ';
			row.appendChild( theirsLabel );
			row.appendChild( document.createTextNode( theirs ) );
			td.appendChild( row );
		} );
	}

	Instance.prototype.showConflict = function ( session ) {
		this.dismissConflict();

		var self = this;
		var incoming = session.incoming;
		var cells = session.pending || {};
		// The panel is scoped to the contested row's own table: a child
		// session's panel spans the CHILD table's columns (its config's
		// visible set plus the actions column this feature injects), a row
		// of this table the parent grid's.
		var scope = session.scope;
		var columns = scope ? scope.columns : this.columns;
		var span = scope
			? scope.columns.length + 1
			: this.columns.length + ( this.editColumn ? 1 : 0 );

		var tr = document.createElement( 'tr' );
		tr.className = 'o4dt-conflict';

		var td = document.createElement( 'td' );
		td.setAttribute( 'colspan', String( span ) );

		var title = document.createElement( 'p' );
		title.className = 'o4dt-conflict-title';
		title.textContent = dtString( 'conflictTitle' );
		td.appendChild( title );

		appendConflictCells( td, columns, cells, incoming );

		var actions = document.createElement( 'div' );
		actions.className = 'o4dt-conflict-actions';

		var retry = document.createElement( 'button' );
		retry.type = 'button';
		retry.className = 'o4dt-conflict-retry';
		retry.textContent = dtString( 'conflictRetry' );
		retry.addEventListener( 'click', function () {
			self.retryOnFresh( session );
		} );
		actions.appendChild( retry );

		var cancel = document.createElement( 'button' );
		cancel.type = 'button';
		cancel.className = 'o4dt-conflict-cancel';
		cancel.textContent = dtString( 'conflictCancel' );
		cancel.addEventListener( 'click', function () {
			// A cell edit keeps its session and typed value (back to
			// 'editing'); a delete conflict has nothing to keep.
			self.dismissConflict();
			if ( session.input ) {
				session.state = 'editing';
				session.input.focus();
			} else {
				self.editSession = null;
			}
		} );
		actions.appendChild( cancel );

		td.appendChild( actions );
		tr.appendChild( td );
		session.tr.parentNode.insertBefore( tr, session.tr.nextSibling );
		this.editConflictRow = tr;
	};

	Instance.prototype.dismissConflict = function () {
		if ( this.editConflictRow ) {
			this.removeRowDom( this.editConflictRow );
			this.editConflictRow = null;
		}
	};

	/**
	 * Retry-on-fresh: rebase the session onto the revision the 409 carried
	 * and re-send. A cell edit re-reads the input's CURRENT value -- the
	 * visitor may have kept typing while the panel was open, and the
	 * overwrite they are about to make is exactly what they just chose on
	 * screen. The delete flavour re-issues the DELETE on the fresh token.
	 */
	Instance.prototype.retryOnFresh = function ( session ) {
		if ( ! session || null === session.incoming ) {
			return;
		}
		session.revision = session.incoming.edit_revision;
		session.state = 'saving';

		if ( session.input && session.col ) {
			var cells = {};
			cells[ session.col.key ] = session.input.value;
			session.pending = cells;
			this.sendEdit( 'POST', '/' + session.rowId, { revision: session.revision, cells: cells }, session.scope )
				.then( this.handleEditResponse.bind( this ) )
				.catch( this.editFailed.bind( this ) );
			return;
		}

		this.sendEdit( 'DELETE', '/' + session.rowId, { revision: session.revision }, session.scope )
			.then( this.handleEditResponse.bind( this ) )
			.catch( this.editFailed.bind( this ) );
	};

	/* ------------------------------------------------------------------ *
	 * Row create / delete.                                                *
	 * ------------------------------------------------------------------ */

	/**
	 * Creates a row through the create endpoint. The payload names every
	 * writable column as '' -- the create path type-checks the empty
	 * string as valid everywhere, so the row lands as a blank the visitor
	 * then edits cell by cell. The ownership stamp is the SERVER's to
	 * apply (the actor's own identity for own-row actors, '' for editors)
	 * and never appears in the payload, exactly as EditPolicy draws it.
	 */
	Instance.prototype.addRow = function () {
		if ( this.refusePageGrid() ) {
			return;
		}
		var self = this;
		var cells = {};
		this.columns.forEach( function ( col ) {
			if ( self.edit.columns[ col.key ] ) {
				cells[ col.key ] = '';
			}
		} );

		this.sendEdit( 'POST', '', { cells: cells } )
			.then( function ( response ) {
				if ( ! response.ok ) {
					self.setEditStatus( dtString( 'saveFailed' ) );
					return;
				}
				return response.json().then( function ( row ) {
					if ( ! row || 'number' !== typeof row.edit_revision ) {
						self.setEditStatus( dtString( 'saveFailed' ) );
						return;
					}
					var tr = self.buildRow( row );
					self.tbody.appendChild( tr );
					// Grid mode: the created row joins the grid as inputs
					// immediately, so the batch save sees it like any other.
					if ( self.gridActive ) {
						self.gridifyRow( tr );
						self.updateGridBar();
					}
						self.clearEditStatus();
						self.afterWrite( null );
					} );
				} )
				.catch( function () {
					self.setEditStatus( dtString( 'saveFailed' ) );
				} );
	};

	/**
	 * The <tr> a created row adopts: visible columns in render order,
	 * content through editCellContent(), the markers a permitted row
	 * carries (data-rev always; data-own-row for an own-row actor -- the
	 * row is theirs by construction), and the actions cell.
	 */
	Instance.prototype.buildRow = function ( row ) {
		var tr = document.createElement( 'tr' );
		tr.setAttribute( 'data-row', String( row.id ) );
		tr.setAttribute( 'data-rev', String( row.edit_revision ) );
		if ( 'owner' === this.edit.actor ) {
			tr.setAttribute( 'data-own-row', '1' );
		}

		var self = this;
		this.columns.forEach( function ( col ) {
			var td = document.createElement( 'td' );
			td.setAttribute( 'data-c', col.key );
			var raw = row.data && 'undefined' !== typeof row.data[ col.key ] ? row.data[ col.key ] : '';
			td.appendChild( editCellContent( col, raw ) );
			if ( self.edit.columns[ col.key ] ) {
				td.setAttribute( 'tabindex', '0' );
			}
			tr.appendChild( td );
		} );
		this.appendActionsCell( tr );
		return tr;
	};

	/**
	 * Deletes a row: already confirmed (requestRowDelete's armed state),
	 * revision-named, and the 409 contract is the SAME one a cell commit
	 * meets -- the incoming row is offered inline with a retry-on-fresh,
	 * never silently clobbered.
	 */
	Instance.prototype.deleteRow = function ( tr ) {
		// gridSaving: a batch save in flight owns the rows' revisions; a
		// delete landing mid-batch would race exactly the CAS tokens it is
		// spending. The delete is still one click away once it settles.
		if ( this.editSession || this.gridSaving || ! this.mayEditRow( tr ) ) {
			return;
		}
		if ( this.refusePageGrid() ) {
			return;
		}

		var self = this;
		var rowId = tr.getAttribute( 'data-row' );
		var revision = parseInt( tr.getAttribute( 'data-rev' ), 10 ) || 0;
		var scope = this.childScopeFor( tr );

		// A lightweight session: retryOnFresh()'s delete flavour reads
		// rowId/pending/incoming off exactly these fields.
		this.editSession = {
			tr: tr,
			cell: null,
			col: null,
			scope: scope,
			input: null,
			previous: null,
			original: '',
			rowId: rowId,
			revision: revision,
			pending: null,
			incoming: null,
			state: 'saving'
		};

		this.sendEdit( 'DELETE', '/' + rowId, { revision: revision }, scope )
			.then( this.handleEditResponse.bind( this ) )
			.catch( this.editFailed.bind( this ) );
	};

	/* ------------------------------------------------------------------ *
	 * The write transport. One URL builder, one lazy core REST nonce,    *
	 * one sender. No credential is baked into the page: the nonce is    *
	 * fetched from core's rest-nonce endpoint on FIRST write attempt    *
	 * and cached for the page session -- exactly the credential shape   *
	 * cookie-authenticated REST writes need, minted only for visitors   *
	 * an EditSurface already marked as writers.                         *
	 * ------------------------------------------------------------------ */

	Instance.prototype.editRowsUrl = function () {
		var root = window.ops404DataTables && window.ops404DataTables.restRoot;
		return ( root || '/?rest_route=ops404-data-tables/v1/' ) + 'tables/' + this.id + '/rows';
	};

	Instance.prototype.editNonce = function () {
		if ( ! this._editNoncePromise ) {
			this._editNoncePromise = fetch(
				( window.ops404DataTables && window.ops404DataTables.ajaxUrl ? window.ops404DataTables.ajaxUrl : '/wp-admin/admin-ajax.php' ) + '?action=rest-nonce',
				{ credentials: 'same-origin', cache: 'no-store' }
			).then( function ( response ) {
				return response.ok ? response.text() : '';
			} ).then( function ( body ) {
				body = ( body || '' ).trim();
				return /^[a-f0-9]{10,}$/.test( body ) ? body : '';
			} );
		}
		return this._editNoncePromise;
	};

	/**
	 * @param {string} method POST (create/update) or DELETE.
	 * @param {string} path '' | '/<rowId>'.
	 * @param {Object} body The JSON body EditController parses.
	 * @param {Object|null} scope The session's editing scope: a bound child
	 *   section speaks the CHILD table's rows route (its own boundary --
	 *   identity, whitelist and CAS are the child's alone); null speaks
	 *   this table's own.
	 * @return {Promise} Resolves the fetch Response for handleEditResponse().
	 */
	Instance.prototype.sendEdit = function ( method, path, body, scope ) {
		var self = this;
		var base = scope
			? ( window.ops404DataTables && window.ops404DataTables.restRoot || '/?rest_route=ops404-data-tables/v1/' ) + 'tables/' + scope.id + '/rows'
			: this.editRowsUrl();
		return this.editNonce().then( function ( nonce ) {
			var headers = { 'Content-Type': 'application/json' };
			if ( nonce ) {
				headers['X-WP-Nonce'] = nonce;
			}
			return fetch( base + path, {
				method: method,
				credentials: 'same-origin',
				cache: 'no-store',
				headers: headers,
				body: JSON.stringify( body )
			} );
		} );
	};

	/* ------------------------------------------------------------------ *
	 * Spreadsheet editing mode (dt#17). One toggle, only for an actor      *
	 * whose EditSurface config names it a writer of ANY row -- 'editor'    *
	 * (an own-row actor never sees the toggle, so the grid's premise that  *
	 * every visible row is editable is the SERVER's statement, not a       *
	 * client guess; the config matrix itself is pinned server-side in      *
	 * EditSurfaceTest). Toggling swaps the writable cells of every         *
	 * editable row into typed inputs -- the SAME type-to-input mapping     *
	 * the inline editor uses (editInputType/editSeedValue: one conversion  *
	 * rule, never a second) -- and batches the visitor's edits per ROW:    *
	 *                                                                     *
	 *   Save changes  -> dirty rows only, saved SEQUENTIALLY through      *
	 *                    EditController's update route, each carrying its *
	 *                    read-time edit_revision (the CAS token). A 409   *
	 *                    marks THAT row with the inline conflict panel    *
	 *                    (yours-vs-theirs, the row the refusal carries)   *
	 *                    and the batch CONTINUES; the summary states      *
	 *                    saved / conflicted / failed counts honestly.     *
	 *   Undo          -> an in-memory stack of the grid's UNCOMMITTED     *
	 *                    edits only. A stored write leaves the stack:     *
	 *                    what the server accepted is server truth, the    *
	 *                    same boundary the inline editor draws.           *
	 *   Discard       -> every input returns to its read-time seed (the   *
	 *                    current row values the render carried), the      *
	 *                    stack empties, nothing is sent.                  *
	 *   Paste         -> TSV/CSV text maps cells->cells from the pasted-  *
	 *                    into input, clipped to the grid: rows beyond the *
	 *                    editable rows and columns beyond the writable    *
	 *                    ones are DISCARDED, never wrapped or shifted.    *
	 *                    Every pasted cell lands through the same input-  *
	 *                    and-dirty path as typing and saves through the   *
	 *                    same per-row CAS route -- paste is an input      *
	 *                    convenience, not a bypass.                       *
	 *                                                                     *
	 * All of it rides EditController unchanged: no new endpoint, no new   *
	 * payload shape, no second write path. A visitor who never toggles    *
	 * sees the exact P01 inline-editing table; a page without the config  *
	 * sees the exact pre-P01 table.                                       *
	 * ------------------------------------------------------------------ */

	/**
	 * A pasted cell may never carry more characters than the boundary
	 * accepts for a stored value -- EditPolicy::MAX_CELL_CHARS's number,
	 * mirrored here so an oversized paste is SKIPPED (counted, reported)
	 * rather than sent to be refused one row at a time. Keep in step with
	 * src/Edit/EditPolicy.php; if that constant moves, move this in the
	 * same commit.
	 */
	var GRID_MAX_CELL_CHARS = 8192;

	/** Hard bound on pasted rows parsed -- grid clipping shrinks it anyway. */
	var PASTE_MAX_LINES = 1000;

	/** Whether THIS instance may offer the spreadsheet grid at all. */
	Instance.prototype.canSpreadsheet = function () {
		return !! ( this.edit && 'editor' === this.edit.actor );
	};

	/* ------------------------------------------------------------------ *
	 * The PAGE-SCOPED grid (dt#29) -- spreadsheet mode on a server-mode   *
	 * table. The whole-grid model presumes every visible row is in the    *
	 * DOM; a paged table only ever holds ONE fetched page. So the grid is  *
	 * scoped to exactly that page, and honest about it:                   *
	 *                                                                     *
	 *  - the rows are the page's rows, each carrying the CAS token the    *
	 *    server bound (first page: baked markers; a fetched page: the     *
	 *    response's edit_rows map) -- the SAME per-row update route and   *
	 *    revision as client mode, no new endpoint;                        *
	 *  - the VIEW FREEZES while the grid is open: paging, search, sort,   *
	 *    filter conditions and the rows-per-page menu are disabled and   *
	 *    refused (a page fetch would replace the rows under the inputs),  *
	 *    and so are the STRUCTURAL operations -- add row (a created row   *
	 *    has no place in the server's ordering of this page) and delete   *
	 *    row (it would re-page the table under the grid);                 *
	 *  - paste is clipped to this page's rows, exactly as client mode     *
	 *    clips to the editable rows;                                      *
	 *  - a save adopts each stored row in place; LEAVING the grid         *
	 *    re-fetches the page (server truth, server order), and the view  *
	 *    controls come back.                                              *
	 * ------------------------------------------------------------------ */

	/** True while the page-scoped grid owns a server-mode table's page. */
	Instance.prototype.pageGridLocked = function () {
		return !! ( this.gridActive && this.serverActive() );
	};

	/**
	 * The guard every view-changing entry point asks first: while the
	 * page-scoped grid is open the change is refused (and said), so the
	 * view state can never drift from the page on screen.
	 */
	Instance.prototype.refusePageGrid = function () {
		if ( ! this.pageGridLocked() ) {
			return false;
		}
		this.setEditStatus( dtString( 'gridPageLocked' ) );
		return true;
	};

	/**
	 * Disables (on) or restores (off) every control that would change the
	 * page under the grid: the controls bar, the builder panel, the pager
	 * and the per-row delete buttons. Only controls this pass disabled are
	 * re-enabled -- one that was already disabled stays as it was.
	 */
	Instance.prototype.lockPageGrid = function ( on ) {
		if ( ! on ) {
			( this.pageGridDisabled || [] ).forEach( function ( control ) {
				control.disabled = false;
			} );
			this.pageGridDisabled = [];
			return;
		}
		var self = this;
		var keep = [ this.gridToggle ];
		var locked = [];
		[ 'input', 'select', 'button' ].forEach( function ( tag ) {
			[].forEach.call( self.root.querySelectorAll( tag ), function ( control ) {
				if ( control.disabled || -1 !== keep.indexOf( control ) ) {
					return;
				}
				// Inside the rows only the structural control (delete) is
				// locked; the grid's inputs, conflict panels and detail
				// toggles stay live. The grid's own bar stays live too.
				var inBody = false;
				var inBar = false;
				for ( var node = control.parentNode; node && node !== self.root; node = node.parentNode ) {
					if ( node === self.tbody ) {
						inBody = true;
					}
					if ( node === self.gridBar ) {
						inBar = true;
					}
				}
				if ( inBar || ( inBody && ! ( control.classList && control.classList.contains( 'o4dt-row-delete' ) ) ) ) {
					return;
				}
				control.disabled = true;
				locked.push( control );
			} );
		} );
		this.pageGridDisabled = locked;
	};

	Instance.prototype.toggleGrid = function () {
		if ( this.gridSaving ) {
			return;
		}
		if ( this.gridActive ) {
			this.exitGrid();
		} else {
			this.enterGrid();
		}
	};

	/**
	 * Turns the grid on: every writable cell of every row the actor may
	 * edit becomes a typed input seeded from the cell (the inline editor's
	 * exact seeding), and the cell's original children are stashed so
	 * exit can restore them byte-for-byte. An open inline editor is
	 * cancelled first -- one writer surface at a time.
	 */
	Instance.prototype.enterGrid = function () {
		if ( ! this.canSpreadsheet() || this.gridActive ) {
			return;
		}
		this.cancelEdit();
		this.dismissConflict();

		var self = this;
		this.gridCells = [];
		this.gridUndo = [];
		this.gridRows().forEach( function ( tr ) {
			self.gridifyRow( tr );
		} );

		this.gridActive = true;
		this.root.setAttribute( 'data-grid', '1' );
		this.renderGridBar();
		if ( this.gridToggle ) {
			this.gridToggle.setAttribute( 'aria-pressed', 'true' );
		}
		if ( this.serverActive() ) {
			// The page-scoped grid: an in-flight page fetch is now stale
			// (its answer would replace the rows under the inputs), and the
			// view freezes until the visitor leaves.
			this._serverSequence = ( this._serverSequence || 0 ) + 1;
			this.root.setAttribute( 'data-grid-page', '1' );
			this.lockPageGrid( true );
			this.setEditStatus( dtString( 'gridPageNote' ) );
		}
		this.updateGridBar();
	};

	/**
	 * One row's writable cells join the grid. Used by enterGrid() for the
	 * whole body and by addRow() for a row created while the grid is open,
	 * so a created row is immediately grid-shaped.
	 */
	Instance.prototype.gridifyRow = function ( tr ) {
		var self = this;
		this.columns.forEach( function ( col ) {
			if ( ! self.edit.columns[ col.key ] ) {
				return;
			}
			var cell = tr.querySelector( '[data-c="' + col.key + '"]' );
			if ( cell ) {
				self.gridCells.push( self.makeGridCell( tr, col, cell ) );
			}
		} );
	};

	/**
	 * Swaps one cell's content for its grid input. The pre-edit children
	 * (the value text, any foreign element another enhancer placed) are
	 * stashed on the record -- the grid never destroys what it does not
	 * own, the same rule the inline editor's commit already follows.
	 */
	Instance.prototype.makeGridCell = function ( tr, col, cell ) {
		var stash = [].slice.call( cell.childNodes );
		var seed = editSeedValue( col, cell );

		var input = document.createElement( 'input' );
		input.type = editInputType( col );
		input.className = 'o4dt-grid-input';
		input.setAttribute( 'aria-label', ( dtString( 'editColumnLabel' ) || 'Edit %s' ).replace( '%s', col.label ) );
		if ( 'number' === input.type ) {
			input.step = 'any';
		}
		input.value = seed;

		while ( cell.firstChild ) {
			cell.removeChild( cell.firstChild );
		}
		cell.appendChild( input );

		return {
			tr: tr,
			rowId: tr.getAttribute( 'data-row' ),
			key: col.key,
			col: col,
			cell: cell,
			input: input,
			stash: stash,
			seed: seed,
			// The value this cell last showed to the input-event path. An
			// 'input' event fires AFTER the input's value changed, so the
			// value it replaced can only come from this field -- it is what
			// makes undo coalescing (and an accurate `previous`) possible.
			shown: seed,
			savedRaw: null
		};
	};

	/** The toolbar: Save / Discard / Undo and the honest change count. */
	Instance.prototype.renderGridBar = function () {
		if ( this.gridBar && this.gridBar.parentNode ) {
			this.gridBar.parentNode.removeChild( this.gridBar );
		}

		var self = this;
		var bar = document.createElement( 'div' );
		bar.className = 'o4dt-grid-bar';

		this.gridSave = document.createElement( 'button' );
		this.gridSave.type = 'button';
		this.gridSave.className = 'o4dt-grid-save';
		this.gridSave.textContent = dtString( 'gridSave' );
		this.gridSave.addEventListener( 'click', function () {
			self.saveGrid();
		} );
		bar.appendChild( this.gridSave );

		this.gridDiscard = document.createElement( 'button' );
		this.gridDiscard.type = 'button';
		this.gridDiscard.className = 'o4dt-grid-discard';
		this.gridDiscard.textContent = dtString( 'gridDiscard' );
		this.gridDiscard.addEventListener( 'click', function () {
			self.discardGrid();
		} );
		bar.appendChild( this.gridDiscard );

		this.gridUndoButton = document.createElement( 'button' );
		this.gridUndoButton.type = 'button';
		this.gridUndoButton.className = 'o4dt-grid-undo';
		this.gridUndoButton.textContent = dtString( 'gridUndo' );
		this.gridUndoButton.addEventListener( 'click', function () {
			self.undoGridEdit();
		} );
		bar.appendChild( this.gridUndoButton );

		this.gridCount = document.createElement( 'p' );
		this.gridCount.className = 'o4dt-grid-count';
		this.gridCount.setAttribute( 'aria-live', 'polite' );
		bar.appendChild( this.gridCount );

		this.gridBar = bar;
		this.root.insertBefore( bar, this.table );
	};

	/** The editable rows, in current DOM order (the pager may hide some). */
	Instance.prototype.gridRows = function () {
		var self = this;
		return this.dataRows().filter( function ( tr ) {
			if ( tr.classList.contains( 'o4dt-conflict' ) || tr.classList.contains( 'o4dt-grid-conflict' ) ) {
				return false;
			}
			return self.mayEditRow( tr );
		} );
	};

	Instance.prototype.gridCellFor = function ( input ) {
		var found = null;
		this.gridCells.some( function ( record ) {
			if ( record.input === input ) {
				found = record;
				return true;
			}
			return false;
		} );
		return found;
	};

	Instance.prototype.gridRecordFor = function ( rowId, key ) {
		var found = null;
		this.gridCells.some( function ( record ) {
			if ( record.rowId === rowId && record.key === key ) {
				found = record;
				return true;
			}
			return false;
		} );
		return found;
	};

	/**
	 * Dirty tracking is DERIVED, never stored: a cell is dirty exactly
	 * while its input differs from the seed it opened with (the read-time
	 * value, updated to the stored value whenever a save lands). There is
	 * no second bookkeeping to fall out of step with the inputs.
	 *
	 * @return Array<{rowId:string, tr:Element, cells:Array<{key:string, record:Object, value:string}>}> In grid order, dirty rows only.
	 */
	Instance.prototype.gridDirtyRows = function () {
		var rows = [];
		var byRow = {};
		this.gridCells.forEach( function ( record ) {
			if ( record.input.value === record.seed ) {
				return;
			}
			var row = byRow[ record.rowId ];
			if ( ! row ) {
				row = byRow[ record.rowId ] = { rowId: record.rowId, tr: record.tr, cells: [] };
				rows.push( row );
			}
			row.cells.push( { key: record.key, record: record, value: record.input.value } );
		} );
		return rows;
	};

	/** One row's dirty cells, or null when the row is clean (or unknown). */
	Instance.prototype.gridDirtyRow = function ( rowId ) {
		var found = null;
		this.gridDirtyRows().some( function ( row ) {
			if ( row.rowId === rowId ) {
				found = row;
				return true;
			}
			return false;
		} );
		return found;
	};

	/**
	 * The one input-event path (delegated on the tbody, so it catches every
	 * grid input no matter which cell hosts it): record the edit on the
	 * undo stack, then re-read the derived state into the toolbar.
	 */
	Instance.prototype.onGridInput = function ( event ) {
		if ( ! this.gridActive ) {
			return;
		}
		var record = this.gridCellFor( event.target );
		if ( ! record ) {
			return;
		}
		var previous = record.shown;
		record.shown = record.input.value;
		if ( record.input.value === previous ) {
			return;
		}
		this.gridCommitValue( record, record.input.value, previous );
		this.updateGridBar();
	};

	/**
	 * One undo entry per edit, with consecutive edits to the SAME cell
	 * coalesced into one step (typing "abc" is one edit, not three): a
	 * run continues exactly while the stack's top entry still names the
	 * value this cell showed immediately before the new one. $previous is
	 * the value being replaced; every mutator the grid owns funnels here,
	 * so the stack is one honest history whether the edit was typed or
	 * pasted.
	 */
	Instance.prototype.gridCommitValue = function ( record, value, previous ) {
		var top = this.gridUndo[ this.gridUndo.length - 1 ];
		if ( top && top.rowId === record.rowId && top.key === record.key && top.value === previous ) {
			top.value = value;
			return;
		}
		this.gridUndo.push( { rowId: record.rowId, key: record.key, previous: previous, value: value } );
	};

	/**
	 * Pops the most recent uncommitted edit and restores its input to the
	 * value that preceded it. An input that no longer exists (its row was
	 * deleted) just drops the entry. Undo never re-dirties the stack: it
	 * is a restore, not an edit. Committed edits are removed from the
	 * stack by adoptGridRow(), so this can only ever rewind UNSAVED work.
	 */
	Instance.prototype.undoGridEdit = function () {
		var entry = this.gridUndo.pop();
		if ( ! entry ) {
			return;
		}
		var record = this.gridRecordFor( entry.rowId, entry.key );
		if ( record ) {
			record.input.value = entry.previous;
			record.shown = entry.previous;
		}
		this.updateGridBar();
	};

	/** Discard: every input back to its seed, stack emptied, nothing sent. */
	Instance.prototype.discardGrid = function () {
		if ( this.gridSaving || ! this.gridActive ) {
			return;
		}
		this.dismissGridConflicts();
		this.gridCells.forEach( function ( record ) {
			record.input.value = record.seed;
			record.shown = record.seed;
			record.cell.removeAttribute( 'data-dirty' );
		} );
		this.gridUndo = [];
		this.updateGridBar();
	};

	/** Turns the grid off, restoring every cell it took over. */
	Instance.prototype.exitGrid = function () {
		if ( ! this.gridActive || this.gridSaving ) {
			return;
		}
		this.dismissGridConflicts();

		this.gridCells.forEach( function ( record ) {
			var cell = record.cell;
			while ( cell.firstChild ) {
				cell.removeChild( cell.firstChild );
			}
			if ( null !== record.savedRaw ) {
				// A stored write owns this cell's value now: rebuild through
				// the same editCellContent() mirror the inline editor adopts
				// with, keeping any foreign element the read-time stash held.
				record.stash.forEach( function ( node ) {
					if ( isForeignElement( node ) ) {
						cell.appendChild( node );
					}
				} );
				cell.appendChild( editCellContent( record.col, record.savedRaw ) );
			} else {
				record.stash.forEach( function ( node ) {
					cell.appendChild( node );
				} );
			}
			record.cell.removeAttribute( 'data-dirty' );
		} );
		this.gridCells = [];
		this.gridUndo = [];
		this.gridActive = false;
		this.root.removeAttribute( 'data-grid' );
		if ( this.root.hasAttribute( 'data-grid-page' ) ) {
			this.root.removeAttribute( 'data-grid-page' );
			this.lockPageGrid( false );
			this.clearEditStatus();
		}
		if ( this.gridBar && this.gridBar.parentNode ) {
			this.gridBar.parentNode.removeChild( this.gridBar );
		}
		this.gridBar = null;
		if ( this.gridToggle ) {
			this.gridToggle.setAttribute( 'aria-pressed', 'false' );
		}
		// Rebuild the index so search and sort see whatever the grid adopted.
		this.afterWrite();
	};

	/** Grid-mode keyboard: Tab across, Enter/Up/Down along the column, Ctrl/Cmd+Z undo. */
	Instance.prototype.onGridKeydown = function ( event ) {
		var undoKeys = ( 'z' === event.key || 'Z' === event.key ) && ( event.ctrlKey || event.metaKey );
		if ( undoKeys ) {
			event.preventDefault();
			this.undoGridEdit();
			return;
		}

		var input = event.target;
		if ( ! input || ! input.classList || ! input.classList.contains( 'o4dt-grid-input' ) ) {
			return;
		}

		if ( 'Tab' === event.key ) {
			event.preventDefault();
			this.moveGridFocus( input, event.shiftKey ? -1 : 1 );
			return;
		}
		if ( 'Enter' === event.key || 'ArrowDown' === event.key ) {
			event.preventDefault();
			this.moveGridRow( input, 1 );
			return;
		}
		if ( 'ArrowUp' === event.key ) {
			event.preventDefault();
			this.moveGridRow( input, -1 );
		}
	};

	/** Next/previous grid input in DOM order (Tab's row-agnostic walk). */
	Instance.prototype.moveGridFocus = function ( input, step ) {
		var inputs = this.tbody.querySelectorAll( '.o4dt-grid-input' );
		var index = [].indexOf.call( inputs, input );
		var next = index === -1 ? null : inputs[ index + step ];
		if ( next ) {
			next.focus();
		}
	};

	/** Same writable column, one editable row up or down (Enter/Up/Down). */
	Instance.prototype.moveGridRow = function ( input, step ) {
		var record = this.gridCellFor( input );
		if ( ! record ) {
			return;
		}
		var rows = this.gridRows();
		var index = [].indexOf.call( rows, record.tr );
		var target = index === -1 ? null : rows[ index + step ];
		if ( ! target ) {
			return;
		}
		var next = target.querySelector( '[data-c="' + record.key + '"] .o4dt-grid-input' );
		if ( next ) {
			next.focus();
		}
	};

	/**
	 * The one Save. Dirty rows only, each saved SEQUENTIALLY with its own
	 * CURRENT revision read off the row at send time -- never one batch
	 * payload, because the CAS token is per row and a refusal must be able
	 * to answer per row. A 409 marks that row and the batch continues; the
	 * summary at the end states exactly what landed, what is contested and
	 * what failed -- nothing rounded up, nothing hidden.
	 */
	Instance.prototype.saveGrid = function () {
		if ( this.gridSaving || ! this.gridActive ) {
			return;
		}
		var rows = this.gridDirtyRows();
		if ( ! rows.length ) {
			this.setEditStatus( dtString( 'gridNothingDirty' ) );
			return;
		}

		var self = this;
		var saved = 0;
		var conflicted = 0;
		var failed = 0;
		var index = 0;

		this.gridSaving = true;
		this.dismissGridConflicts();
		this.updateGridBar();

		var settle = function () {
			self.gridSaving = false;
			self.updateGridBar();
			self.setEditStatus( dtString( 'gridSummary' )
				.replace( '%1$d', String( saved ) )
				.replace( '%2$d', String( conflicted ) )
				.replace( '%3$d', String( failed ) ) );
			self.afterWrite();
		};

		var saveNext = function () {
			if ( index >= rows.length ) {
				settle();
				return;
			}
			var row = rows[ index++ ];
			var cells = {};
			row.cells.forEach( function ( entry ) {
				cells[ entry.key ] = entry.value;
			} );
			var revision = parseInt( row.tr.getAttribute( 'data-rev' ), 10 ) || 0;

			self.sendEdit( 'POST', '/' + row.rowId, { revision: revision, cells: cells } )
				.then( function ( response ) {
					if ( response.ok ) {
						return response.json().then( function ( stored ) {
							if ( self.adoptGridRow( row, stored ) ) {
								saved++;
							} else {
								failed++;
							}
						} );
					}
					if ( 409 === response.status ) {
						return response.json().then( function ( payload ) {
							var incoming = payload && payload.data && payload.data.row ? payload.data.row : null;
							if ( ! incoming || 'number' !== typeof incoming.edit_revision ) {
								failed++;
								return;
							}
							conflicted++;
							self.showGridConflict( row, cells, incoming );
						} );
					}
					if ( 404 === response.status ) {
						// The row is gone; a ghost input has nothing to save
						// into. Out of the grid, counted, batch continues.
						self.purgeGridRow( row.tr );
						self.removeRowDom( row.tr );
						failed++;
						return;
					}
					failed++;
				} )
				.catch( function () {
					failed++;
				} )
				.then( saveNext );
		};

		saveNext();
	};

	/**
	 * Adopts a stored row write: the row takes the response's revision as
	 * its new CAS token, each saved cell records the STORED raw (rebuilt
	 * into the cell when the grid exits -- server truth, not the typed
	 * echo), the seed moves to the saved value so the row reads clean, and
	 * the row's uncommitted-edit entries leave the undo stack: what the
	 * server accepted is no longer undoable.
	 */
	Instance.prototype.adoptGridRow = function ( row, stored ) {
		if ( ! stored || 'number' !== typeof stored.edit_revision ) {
			return false;
		}
		row.tr.setAttribute( 'data-rev', String( stored.edit_revision ) );
		row.cells.forEach( function ( entry ) {
			var raw = stored.data && 'undefined' !== typeof stored.data[ entry.key ] ? String( stored.data[ entry.key ] ) : entry.value;
			entry.record.savedRaw = raw;
			entry.record.seed = entry.value;
			entry.record.shown = entry.record.input.value;
		} );
		this.gridUndo = this.gridUndo.filter( function ( entry ) {
			return entry.rowId !== row.rowId;
		} );
		return true;
	};

	/**
	 * One row's 409, made visible exactly like the inline editor's: an
	 * inline panel under the contested row listing each CHANGED cell as
	 * yours-vs-theirs, with the explicit retry-on-fresh choice. The grid's
	 * typed values stay in their inputs the whole time -- nothing is
	 * overwritten until the visitor picks. One panel per contested row;
	 * the batch's other rows were already saved around it.
	 */
	Instance.prototype.showGridConflict = function ( row, cells, incoming ) {
		this.dismissGridConflict( row.rowId );

		var self = this;
		var tr = document.createElement( 'tr' );
		tr.className = 'o4dt-grid-conflict o4dt-conflict';

		var td = document.createElement( 'td' );
		td.setAttribute( 'colspan', String( this.columns.length + ( this.editColumn ? 1 : 0 ) ) );

		var title = document.createElement( 'p' );
		title.className = 'o4dt-conflict-title';
		title.textContent = dtString( 'conflictTitle' );
		td.appendChild( title );

		appendConflictCells( td, this.columns, cells, incoming );

		var actions = document.createElement( 'div' );
		actions.className = 'o4dt-conflict-actions';

		var retry = document.createElement( 'button' );
		retry.type = 'button';
		retry.className = 'o4dt-conflict-retry';
		retry.textContent = dtString( 'conflictRetry' );
		retry.addEventListener( 'click', function () {
			self.retryGridConflict( row.rowId );
		} );
		actions.appendChild( retry );

		var cancel = document.createElement( 'button' );
		cancel.type = 'button';
		cancel.className = 'o4dt-conflict-cancel';
		cancel.textContent = dtString( 'conflictCancel' );
		cancel.addEventListener( 'click', function () {
			// The row's edits stay in the grid (still dirty, still
			// undoable); only the panel goes.
			self.dismissGridConflict( row.rowId );
		} );
		actions.appendChild( cancel );

		td.appendChild( actions );
		tr.appendChild( td );

		this.gridConflicts[ row.rowId ] = { panel: tr, tr: row.tr, revision: incoming.edit_revision };
		if ( row.tr.parentNode ) {
			row.tr.parentNode.insertBefore( tr, row.tr.nextSibling );
		}
	};

	/**
	 * Retry-on-fresh for one grid row: rebase onto the revision the 409
	 * carried and re-send the row's CURRENT dirty cells (the visitor may
	 * have kept editing while the panel was open -- what they keep is
	 * exactly what they see). A second 409 re-shows the panel on the newer
	 * row; a landing write adopts, dismisses and reports like a batch save.
	 */
	Instance.prototype.retryGridConflict = function ( rowId ) {
		var conflict = this.gridConflicts[ rowId ];
		if ( ! conflict || this.gridSaving ) {
			return;
		}
		var row = this.gridDirtyRow( rowId );
		if ( ! row ) {
			this.dismissGridConflict( rowId );
			this.updateGridBar();
			return;
		}

		var self = this;
		var cells = {};
		row.cells.forEach( function ( entry ) {
			cells[ entry.key ] = entry.value;
		} );

		this.gridSaving = true;
		this.updateGridBar();

		this.sendEdit( 'POST', '/' + rowId, { revision: conflict.revision, cells: cells } )
			.then( function ( response ) {
				self.gridSaving = false;
				if ( response.ok ) {
					return response.json().then( function ( stored ) {
						if ( self.adoptGridRow( row, stored ) ) {
							self.dismissGridConflict( rowId );
							self.updateGridBar();
							self.setEditStatus( dtString( 'gridSummary' )
								.replace( '%1$d', '1' )
								.replace( '%2$d', '0' )
								.replace( '%3$d', '0' ) );
							self.afterWrite();
						} else {
							self.setEditStatus( dtString( 'saveFailed' ) );
						}
					} );
				}
				if ( 409 === response.status ) {
					return response.json().then( function ( payload ) {
						var incoming = payload && payload.data && payload.data.row ? payload.data.row : null;
						if ( ! incoming || 'number' !== typeof incoming.edit_revision ) {
							self.setEditStatus( dtString( 'saveFailed' ) );
							return;
						}
						self.showGridConflict( row, cells, incoming );
					} );
				}
				self.setEditStatus( dtString( 'saveFailed' ) );
			} )
			.catch( function () {
				self.gridSaving = false;
				self.updateGridBar();
				self.setEditStatus( dtString( 'saveFailed' ) );
			} );
	};

	Instance.prototype.dismissGridConflict = function ( rowId ) {
		var conflict = this.gridConflicts[ rowId ];
		if ( ! conflict ) {
			return;
		}
		delete this.gridConflicts[ rowId ];
		this.removeRowDom( conflict.panel );
	};

	Instance.prototype.dismissGridConflicts = function () {
		var self = this;
		Object.keys( this.gridConflicts ).forEach( function ( rowId ) {
			self.dismissGridConflict( rowId );
		} );
	};

	/**
	 * Drops one row out of grid state (its cells, its undo entries, its
	 * conflict panel) without touching the DOM row itself -- used when the
	 * row is deleted or answered 404, so a ghost input can neither be
	 * saved nor undone.
	 */
	Instance.prototype.purgeGridRow = function ( tr ) {
		var rowId = tr.getAttribute( 'data-row' );
		this.gridCells = this.gridCells.filter( function ( record ) {
			return record.tr !== tr;
		} );
		this.gridUndo = this.gridUndo.filter( function ( entry ) {
			return entry.rowId !== rowId;
		} );
		this.dismissGridConflict( rowId );
		if ( this.gridActive ) {
			this.updateGridBar();
		}
	};

	/** The toolbar's honest state: counts, button availability, cell markers. */
	Instance.prototype.updateGridBar = function () {
		if ( ! this.gridBar ) {
			return;
		}
		var rows = this.gridDirtyRows();
		var seen = {};
		this.gridCells.forEach( function ( record ) {
			seen[ record.rowId ] = true;
		} );
		if ( this.gridCount ) {
			this.gridCount.textContent = dtString( 'gridRowsChanged' )
				.replace( '%1$d', String( rows.length ) )
				.replace( '%2$d', String( Object.keys( seen ).length ) );
		}
		this.gridSave.disabled = this.gridSaving || 0 === rows.length;
		this.gridDiscard.disabled = this.gridSaving || ( 0 === rows.length && 0 === this.gridUndo.length );
		this.gridUndoButton.disabled = this.gridSaving || 0 === this.gridUndo.length;
		this.gridCells.forEach( function ( record ) {
			if ( record.input.value === record.seed ) {
				record.cell.removeAttribute( 'data-dirty' );
			} else {
				record.cell.setAttribute( 'data-dirty', '1' );
			}
		} );
	};

	/**
	 * The value a PASTED cell may put into a grid input, or null when the
	 * column's type refuses it. This is the paste path's WHOLE validation,
	 * deliberately the same shape the typed inputs already enforce: the
	 * numeric family accepts only what a native number/date/time input
	 * would hold (a pasted "abc" into a currency cell is SKIPPED -- never
	 * silently cleared into an empty overwrite), text-family columns take
	 * any string up to the boundary's own cell cap. The server's TypeCaster
	 * remains the authority either way; this only keeps paste from writing
	 * something the visitor never saw.
	 *
	 * @return string|null
	 */
	function pasteValueFor( col, raw ) {
		var value = String( raw ).trim();

		if ( value.length > GRID_MAX_CELL_CHARS ) {
			return null;
		}
		if ( 'number' === col.type || 'currency' === col.type ) {
			return /^-?\d+(\.\d+)?$/.test( value ) ? value : null;
		}
		if ( 'date' === col.type ) {
			return /^\d{4}-\d{2}-\d{2}$/.test( value ) ? value : null;
		}
		if ( 'time' === col.type ) {
			return /^\d{1,2}:\d{2}(:\d{2})?$/.test( value ) ? value : null;
		}
		return value;
	}

	/**
	 * Clipboard text -> a rectangular matrix. TSV when the text carries
	 * tabs (what a spreadsheet copy produces), CSV otherwise (quoted
	 * fields, doubled quotes), trailing blank rows dropped. Bounded: a
	 * paste naming more rows than PASTE_MAX_LINES is truncated -- grid
	 * clipping would shrink it anyway; the bound is for the parse itself.
	 */
	function parsePasteGrid( raw ) {
		var normalized = String( raw ).replace( /\r\n?/g, '\n' );
		var lines = normalized.split( '\n' );
		while ( lines.length && '' === lines[ lines.length - 1 ] ) {
			lines.pop();
		}
		if ( ! lines.length ) {
			return [];
		}
		if ( lines.length > PASTE_MAX_LINES ) {
			lines = lines.slice( 0, PASTE_MAX_LINES );
		}

		var splitRow;
		if ( -1 !== normalized.indexOf( '\t' ) ) {
			splitRow = function ( line ) {
				return line.split( '\t' );
			};
		} else {
			splitRow = parseCsvLine;
		}
		return lines.map( splitRow );
	}

	/**
	 * One CSV line -> fields. A minimal, quote-aware split: a field may be
	 * double-quoted and contain commas or doubled quotes; a quote not at a
	 * field start is literal. No RegExp is ever built from the text.
	 */
	function parseCsvLine( line ) {
		var out = [];
		var field = '';
		var quoted = false;

		for ( var i = 0; i < line.length; i++ ) {
			var ch = line.charAt( i );
			if ( quoted ) {
				if ( '"' === ch ) {
					if ( '"' === line.charAt( i + 1 ) ) {
						field += '"';
						i++;
					} else {
						quoted = false;
					}
				} else {
					field += ch;
				}
			} else if ( '"' === ch && '' === field ) {
				quoted = true;
			} else if ( ',' === ch ) {
				out.push( field );
				field = '';
			} else {
				field += ch;
			}
		}
		out.push( field );
		return out;
	}

	/**
	 * The delegated paste handler: clipboard text maps cells->cells from
	 * the pasted-into input, top-left anchored. CLIPPING, in both
	 * directions, is discard-not-shift: a pasted row with no editable row
	 * beneath it is dropped; a pasted column landing on a column that is
	 * not writable (or past the table's edge) is dropped for that row.
	 * Every applied cell goes through pasteValueFor() and then the same
	 * input path as typing -- undo entry, dirty marker, toolbar recount --
	 * so the batch save cannot tell a pasted edit from a typed one.
	 */
	Instance.prototype.onGridPaste = function ( event ) {
		if ( ! this.gridActive ) {
			return;
		}
		var clipboard = event.clipboardData;
		var text = clipboard && 'function' === typeof clipboard.getData ? clipboard.getData( 'text/plain' ) : '';
		if ( 'string' !== typeof text || '' === text ) {
			return;
		}
		var anchor = this.gridCellFor( event.target );
		if ( ! anchor ) {
			return;
		}

		var matrix = parsePasteGrid( text );
		if ( ! matrix.length ) {
			return;
		}

		var rows = this.gridRows();
		var anchorRow = [].indexOf.call( rows, anchor.tr );
		var anchorCol = 0;
		this.columns.some( function ( col, i ) {
			anchorCol = i;
			return col.key === anchor.key;
		} );

		var self = this;
		var applied = 0;
		var skipped = 0;
		var rowIndex = anchorRow;

		matrix.forEach( function ( pastedRow ) {
			var tr = rows[ rowIndex ];
			rowIndex++;
			if ( ! tr ) {
				// Clipped: no editable row beneath the anchor. Counted, not
				// applied -- the summary says exactly how much of the paste
				// had nowhere to land.
				skipped += pastedRow.length;
				return;
			}
			var rowId = tr.getAttribute( 'data-row' );
			pastedRow.forEach( function ( raw, j ) {
				var col = self.columns[ anchorCol + j ];
				var record = col ? self.gridRecordFor( rowId, col.key ) : null;
				if ( ! col || ! record || ! self.edit.columns[ col.key ] ) {
					skipped++;
					return;
				}
				var value = pasteValueFor( col, raw );
				if ( null === value ) {
					skipped++;
					return;
				}
				self.gridCommitValue( record, value, record.input.value );
				record.input.value = value;
				record.shown = value;
				applied++;
			} );
		} );

		if ( applied || skipped ) {
			event.preventDefault();
			this.updateGridBar();
			this.setEditStatus( dtString( 'gridPasteSummary' )
				.replace( '%1$d', String( applied ) )
				.replace( '%2$d', String( skipped ) ) );
		}
	};

	/* ------------------------------------------------------------------ *
	 * URL-shareable visitor state (dt#7 completion). The builder's        *
	 * conditions, the search term and the sort order serialize into one   *
	 * query-string parameter per table, are applied on load, and are      *
	 * kept current through history.replaceState -- sharing the URL shares *
	 * the view. Parsing is URLSearchParams + JSON with hard shape checks  *
	 * and a length cap; nothing from the URL is ever treated as markup or *
	 * turned into a RegExp.                                               *
	 * ------------------------------------------------------------------ */

	Instance.prototype.urlParam = function () {
		return 'o4dt' + this.id;
	};

	Instance.prototype.syncUrl = function () {
		if ( ! this.fuzzy && ! this.filterBuilder ) {
			return;
		}
		if ( ! ( window.history && window.history.replaceState && window.location && 'function' === typeof URL ) ) {
			return;
		}

		var state = {};
		if ( this.query ) {
			state.q = this.query;
		}
		if ( this.filterBuilder ) {
			if ( 'any' === this.builderCombine ) {
				state.c = 'any';
			}
			if ( this.builderConditions.length ) {
				state.f = this.builderConditions.map( function ( cond ) {
					return [ cond.column, cond.op, cond.value ];
				} );
			}
		}
		if ( this.sorts.length ) {
			state.s = this.sorts.map( function ( s ) {
				return [ s.key, s.dir ];
			} );
		}

		var url = new URL( window.location.href );
		if ( Object.keys( state ).length ) {
			url.searchParams.set( this.urlParam(), JSON.stringify( state ) );
		} else {
			url.searchParams.delete( this.urlParam() );
		}
		window.history.replaceState( null, '', url.pathname + url.search + url.hash );
	};

	Instance.prototype.applyUrlState = function () {
		if ( ! this.fuzzy && ! this.filterBuilder ) {
			return;
		}
		if ( ! ( window.location && 'function' === typeof URLSearchParams ) ) {
			return;
		}

		var raw = new URLSearchParams( window.location.search ).get( this.urlParam() );
		if ( ! raw || raw.length > URL_STATE_MAX_CHARS ) {
			return;
		}
		var state;
		try {
			state = JSON.parse( raw );
		} catch ( e ) {
			return;
		}
		if ( ! state || 'object' !== typeof state || Array.isArray( state ) ) {
			return;
		}

		var keys = {};
		this.columns.forEach( function ( col ) {
			keys[ col.key ] = true;
		} );

		if ( 'string' === typeof state.q && state.q.length <= 191 ) {
			this.query = state.q.toLowerCase().trim();
			var box = this.root.querySelector( '.o4dt-search-input' );
			if ( box ) {
				box.value = state.q;
			}
		}

		if ( this.filterBuilder ) {
			if ( 'any' === state.c ) {
				this.builderCombine = 'any';
			}
			if ( Array.isArray( state.f ) && state.f.length <= SERVER_MAX_CONDITIONS ) {
				var self = this;
				this.clearBuilder();
				state.f.forEach( function ( cond ) {
					if ( ! Array.isArray( cond ) || 3 !== cond.length || ! keys[ cond[ 0 ] ] ) {
						return;
					}
					if ( 'string' !== typeof cond[ 2 ] || '' === cond[ 2 ] || cond[ 2 ].length > 191 || -1 === BUILDER_ALL_OPS.indexOf( cond[ 1 ] ) ) {
						return;
					}
					self.addCondition( { column: cond[ 0 ], op: cond[ 1 ], value: cond[ 2 ] } );
				} );
				if ( ! this.builderRows.children.length ) {
					this.addCondition();
				}
				this.builderConditions = this.collectConditions();
				this.updatePresetChips();
			}
		}

		if ( Array.isArray( state.s ) && state.s.length <= SORT_DEPTH ) {
			var sorts = [];
			state.s.forEach( function ( sort ) {
				if ( ! Array.isArray( sort ) || 2 !== sort.length || ! keys[ sort[ 0 ] ] || 'asc' !== sort[ 1 ] && 'desc' !== sort[ 1 ] ) {
					return;
				}
				if ( ! sorts.some( function ( s ) { return s.key === sort[ 0 ]; } ) ) {
					sorts.push( { key: sort[ 0 ], dir: sort[ 1 ] } );
				}
			} );
			this.sorts = sorts;
			this.applySortIndicators();
		}
	};

	/**
	 * The honest empty state for the two dt#7 features: with fuzzy search or
	 * the builder enabled, a search that matches NOTHING now has a visible
	 * explanation instead of a silently empty tbody. Injected only when at
	 * least one of the two settings is on, so a table with both off sees
	 * zero DOM change from init (the pre-feature behaviour is the complete
	 * baseline). Placed between the table and the pager, hidden until a
	 * refresh produces 0 visible rows.
	 */
	Instance.prototype.renderEmptyNotice = function () {
		if ( ! this.fuzzy && ! this.filterBuilder ) {
			return;
		}

		this.emptyNotice = document.createElement( 'p' );
		this.emptyNotice.className = 'o4dt-empty';
		this.emptyNotice.setAttribute( 'role', 'status' );
		this.emptyNotice.textContent = dtString( 'noMatches' );
		this.emptyNotice.hidden = true;
		this.root.insertBefore( this.emptyNotice, this.table.nextSibling );
	};

	/**
	 * The two live numbers refresh() owes the dt#7 UI: the builder's
	 * "N of M rows" count and the empty notice. The count is HONEST by
	 * construction: N is this.total -- what refresh() actually made visible
	 * under search, per-column filters AND builder conditions together --
	 * and M is the whole table, so the panel can never claim its conditions
	 * alone produced a narrowing the search box did not also cause.
	 * "%1$d"/"%2$d" are replaced literally (numbered placeholders, so a
	 * translator may reorder them without breaking the fill).
	 */
	Instance.prototype.renderLiveCounts = function () {
		if ( this.builderCount ) {
			// Server mode counts against the SERVER's total for the current
			// filters -- this.total is its answer -- while still using the
			// whole pre-filter count (data-total) as the "of M" denominator,
			// exactly the two numbers the client-mode line below computes
			// from its local index.
			var whole = this.index.length;
			if ( this.serverActive() ) {
				whole = this.serverTotal > 0 ? this.serverTotal : this.index.length;
			}
			this.builderCount.textContent = dtString( 'rowsCount' )
				.replace( '%1$d', String( this.total ) )
				.replace( '%2$d', String( whole ) );
		}
		if ( this.emptyNotice ) {
			this.emptyNotice.hidden = 0 !== this.total;
		}
	};

	Instance.prototype.renderPager = function () {
		if ( 0 === this.pageSize ) {
			this.pager.innerHTML = '';
			return;
		}

		var pages = Math.max( 1, Math.ceil( this.total / this.pageSize ) );
		var self = this;
		this.pager.innerHTML = '';

		for ( var i = 1; i <= pages; i++ ) {
			( function ( n ) {
				var button = document.createElement( 'button' );
				button.type = 'button';
				button.textContent = String( n );
				if ( n === self.current ) {
					button.setAttribute( 'aria-current', 'true' );
				}
				button.addEventListener( 'click', function () {
					self.page( n );
				} );
				self.pager.appendChild( button );
			}( i ) );
		}
	};

	Instance.prototype.bind = function () {
		var self = this;

		this.table.querySelector( 'thead' ).addEventListener( 'click', function ( event ) {
			var th = event.target.closest( 'th[data-sortable]' );
			if ( ! th ) {
				return;
			}
			if ( ! event.shiftKey ) {
				self.sorts = [];
			}
			var key = th.getAttribute( 'data-c' );
			var dir = 'ascending' === th.getAttribute( 'aria-sort' ) ? 'desc' : 'asc';
			self.sort( key, dir );
			self.beacon( 'interaction' );
		} );

		this.tbody.addEventListener( 'click', function ( event ) {
			var header = event.target.closest( '.o4dt-group-header' );
			if ( ! header ) {
				return;
			}

			var next = header.nextElementSibling;
			var hidden = false;

			while ( next && ! next.classList.contains( 'o4dt-group-header' ) ) {
				next.hidden = ! next.hidden;
				hidden = next.hidden;
				next = next.nextElementSibling;
			}

			var toggle = header.querySelector( '.o4dt-group-toggle' );
			if ( toggle ) {
				toggle.setAttribute( 'aria-expanded', hidden ? 'false' : 'true' );
			}
		} );

		this.beacon( 'render' );
	};

	Instance.prototype.beacon = function ( kind ) {
		// this.usageNonce is scoped to the ops404_dt_usage action that
		// UsageTracker::handle() verifies with check_ajax_referer(). It is the
		// only nonce this script carries -- see its own comment in the
		// constructor for the second one that used to sit beside it.
		if ( ! this.usageNonce || ! window.ops404DataTables ) {
			return;
		}
		var body = new FormData();
		body.append( 'action', 'ops404_dt_usage' );
		body.append( '_wpnonce', this.usageNonce );
		body.append( 'table_id', this.id );
		body.append( 'kind', kind );
		fetch( window.ops404DataTables.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } ).catch( function () {} );
	};

	/**
	 * The rows the current export scope covers (dt#20 remainder).
	 *
	 * - 'page'  -- exactly the entries refresh() drew on the visitor's
	 *   current page (client mode; the select is not rendered in server
	 *   mode, so this branch never fires for a fetched table).
	 * - default -- today's behaviour: server mode exports the LOADED page
	 *   (the server already filtered it, and re-running the local matcher
	 *   over a page the server chose would be a second opinion, not a
	 *   filter); client mode exports every matching row.
	 */
	Instance.prototype.rowsForExport = function () {
		var rows = [ this.columns.map( function ( c ) {
			return c.label;
		} ) ];

		var source;
		if ( 'page' === this.exportScope && ! this.serverActive() ) {
			source = this.pageEntries;
		} else if ( this.serverActive() ) {
			source = this.index;
		} else {
			source = this.index.filter( this.matches, this );
		}

		source.forEach( function ( entry ) {
			rows.push( this.columns.map( function ( col ) {
				// The index's resolved cell map (the merged-cells slice):
				// a row covered by a merge rowspan has no cell of its own,
				// and its value lives in the spanning cell -- buildIndex()
				// recorded that cell per entry, so the export stays the
				// FLAT table with every row's value, display-only spans
				// notwithstanding.
				var cell = entry.cells && entry.cells[ col.key ] ? entry.cells[ col.key ] : entry.tr.querySelector( '[data-c="' + col.key + '"]' );
				return cell ? text( cell ) : '';
			} ) );
		}, this );

		return rows;
	};

	/**
	 * Mirrors PHP's CsvWriter::neutralize() exactly. A cell starting =, + or @
	 * is a formula when the download is opened in Excel or Sheets; a leading -
	 * is exempt ONLY when the whole value is numeric, so a real negative number
	 * stays a number. The server side has done this since Task 5 -- this client
	 * export and copy() are two more paths out of the same data, and a cell can
	 * carry a formula because CSV import accepts one verbatim.
	 *
	 * Keep in step with src/Export/CsvWriter.php::neutralize(). If that rule
	 * changes, change it here in the same commit.
	 */
	function neutralize( value ) {
		var v = String( value );
		var first = v.charAt( 0 );

		if ( '-' === first && '' !== v && isFinite( v ) ) {
			return v;
		}

		return ( '=' === first || '+' === first || '@' === first || '-' === first ) ? "'" + v : v;
	}

	Instance.prototype.exportCsv = function () {
		var csv = this.rowsForExport().map( function ( row ) {
			return row.map( function ( v ) {
				return '"' + neutralize( v ).replace( /"/g, '""' ) + '"';
			} ).join( ',' );
		} ).join( '\n' );

		var url = URL.createObjectURL( new Blob( [ '\ufeff' + csv ], { type: 'text/csv;charset=utf-8' } ) );
		var a = document.createElement( 'a' );
		a.href = url;
		a.download = 'table-' + this.id + '.csv';
		a.click();
		URL.revokeObjectURL( url );
	};

	Instance.prototype.copy = function () {
		var text = this.rowsForExport().map( function ( row ) {
			// Neutralized like exportCsv(): a paste into a spreadsheet
			// evaluates a leading = just as a downloaded file does.
			return row.map( neutralize ).join( '\t' );
		} ).join( '\n' );

		if ( window.navigator.clipboard ) {
			window.navigator.clipboard.writeText( text );
		}
	};

	/**
	 * The print / Save-as-PDF path (dt#20 remainder) -- the honest PDF
	 * story: there is NO server-side PDF generation, no headless browser
	 * and no new PDF-writing code. The browser's own print dialog (whose
	 * "Save as PDF" destination is the PDF path) renders a print-optimized
	 * copy of the CURRENT table view that this method assembles first:
	 *
	 * - a header line naming the applied search, filters and sorts (plain
	 *   text -- every string reaches the DOM through textContent, never
	 *   innerHTML, so a cell or label containing `<` stays literal text);
	 * - a line stating the row window, so the printout says what slice of
	 *   the result it is;
	 * - the table rebuilt from the CURRENT view: the columns the server
	 *   rendered, the rows currently on screen (this page), group headers
	 *   included and the interactive detail disclosures excluded (they are
	 *   controls, not part of the grid the visitor sees).
	 *
	 * The view mounts as a direct child of <body> with body.o4dt-printing
	 * set, which assets/css/table.css's @media print rules use to hide
	 * everything else, keep thead repeating across pages and avoid breaking
	 * a row mid-page. afterprint removes the copy again; a print run that
	 * never fires afterprint (some automation harnesses stub window.print)
	 * merely leaves an inert display:none node behind -- the NEXT print
	 * removes any stale copy before mounting its own.
	 */
	Instance.prototype.print = function () {
		/* Degrade-not-die: without a document body to mount on, the plain
		   browser print of the page is still available. */
		if ( ! document.body ) {
			window.print();
			return;
		}

		var stale = document.body.querySelector( '.o4dt-print-view' );
		if ( stale && stale.parentNode ) {
			stale.parentNode.removeChild( stale );
		}

		var view = this.buildPrintView();
		document.body.appendChild( view );
		document.body.classList.add( 'o4dt-printing' );

		var cleanup = function () {
			window.removeEventListener( 'afterprint', cleanup );
			document.body.classList.remove( 'o4dt-printing' );
			if ( view.parentNode ) {
				view.parentNode.removeChild( view );
			}
		};
		window.addEventListener( 'afterprint', cleanup );
		window.print();
	};

	/**
	 * Assembles the print view WITHOUT mounting it: one .o4dt-print-view
	 * element holding the two header lines and the rebuilt table. Pure
	 * enough to assert on -- the JS unit harness drives exactly this method
	 * against its fake DOM -- and XSS-safe by construction: createElement
	 * and textContent are the only ways anything reaches the tree.
	 */
	Instance.prototype.buildPrintView = function () {
		var view = document.createElement( 'div' );
		view.className = 'o4dt-print-view';

		var parts = this.printFilterParts();
		var filtersLine = document.createElement( 'p' );
		filtersLine.className = 'o4dt-print-filters';
		filtersLine.textContent = parts.length
			? dtString( 'printFiltersLabel' ).replace( '%1$s', parts.join( '; ' ) )
			: dtString( 'printNoFilters' );
		view.appendChild( filtersLine );

		var rowsLine = document.createElement( 'p' );
		rowsLine.className = 'o4dt-print-rows';
		var count = this.printRowCount();
		if ( 0 === count ) {
			rowsLine.textContent = dtString( 'noMatches' );
		} else {
			// Same page arithmetic refresh() slices by, so the printed
			// "rows X-Y of Z" line agrees with the pager and the rows below
			// it. Page size 0 means the whole matching result is one page.
			var start = 0 === this.pageSize ? 1 : ( this.current - 1 ) * this.pageSize + 1;
			rowsLine.textContent = dtString( 'printRowsLine' )
				.replace( '%1$d', String( start ) )
				.replace( '%2$d', String( start + count - 1 ) )
				.replace( '%3$d', String( this.total ) );
		}
		view.appendChild( rowsLine );

		var table = document.createElement( 'table' );
		table.className = 'o4dt-table';
		var captionText = this.table ? text( this.table.querySelector( 'caption' ) ) : '';
		if ( captionText ) {
			var caption = document.createElement( 'caption' );
			caption.className = 'o4dt-print-caption';
			caption.textContent = captionText;
			table.appendChild( caption );
		}

		var head = document.createElement( 'thead' );
		var headRow = document.createElement( 'tr' );
		this.columns.forEach( function ( col ) {
			var th = document.createElement( 'th' );
			th.setAttribute( 'scope', 'col' );
			th.textContent = col.label;
			headRow.appendChild( th );
		} );
		head.appendChild( headRow );
		table.appendChild( head );

		var body = document.createElement( 'tbody' );
		var self = this;
		var open = {};
		/* Walk the LIVE tbody's current children -- the visitor's actual
		   view: data rows become plain text rows, group headers become a
		   full-width text row, hidden detail disclosures are skipped. */
		[].forEach.call( this.tbody.children, function ( tr ) {
			if ( tr.classList.contains( 'o4dt-detail' ) ) {
				return;
			}
			var row = document.createElement( 'tr' );
			if ( tr.classList.contains( 'o4dt-group-header' ) ) {
				var cell = document.createElement( 'td' );
				cell.setAttribute( 'colspan', String( self.columns.length ) );
				cell.textContent = text( tr );
				row.appendChild( cell );
				body.appendChild( row );
				return;
			}
			self.columns.forEach( function ( col ) {
				var td = document.createElement( 'td' );
				var source = tr.querySelector( '[data-c="' + col.key + '"]' );
				var value = '';
				if ( source ) {
					value = text( source );
					// Merge spans (the merged-cells slice): the run's lead
					// cell carries its text down to the rows it covers, so
					// the printed grid stays FLAT -- every row shows its
					// value, matching what the CSV export prints.
					var span = parseInt( source.getAttribute( 'rowspan' ) || '1', 10 );
					if ( span > 1 ) {
						open[ col.key ] = { value: value, left: span - 1 };
					}
				} else if ( open[ col.key ] && open[ col.key ].left > 0 ) {
					--open[ col.key ].left;
					value = open[ col.key ].value;
				}
				td.textContent = value;
				row.appendChild( td );
			} );
			body.appendChild( row );
		} );
		table.appendChild( body );

		// The live table's footer row (label + sums) rides along as plain
		// text: it is part of the grid the visitor sees. The scope note's
		// span text is flattened into the cell, exactly as it reads.
		var foot = this.table.querySelector( 'tfoot' );
		if ( foot ) {
			var printFoot = document.createElement( 'tfoot' );
			[].forEach.call( foot.querySelectorAll( 'tr' ), function ( sourceRow ) {
				var row = document.createElement( 'tr' );
				[].forEach.call( sourceRow.querySelectorAll( 'td, th' ), function ( source ) {
					var td = document.createElement( 'td' );
					td.textContent = text( source );
					row.appendChild( td );
				} );
				printFoot.appendChild( row );
			} );
			if ( printFoot.firstChild ) {
				table.appendChild( printFoot );
			}
		}

		view.appendChild( table );

		return view;
	};

	/**
	 * How many DATA rows the print view's table will carry -- the same
	 * walk buildPrintView() does, kept as its own tiny method so the
	 * "rows X-Y of Z" line and the table can never disagree. Group header
	 * rows do not count (they are labels, not rows) and neither do hidden
	 * detail disclosures.
	 */
	Instance.prototype.printRowCount = function () {
		var count = 0;
		[].forEach.call( this.tbody.children, function ( tr ) {
			if ( ! tr.classList.contains( 'o4dt-detail' ) && ! tr.classList.contains( 'o4dt-group-header' ) ) {
				count++;
			}
		} );
		return count;
	};

	/**
	 * The applied-criteria parts the print header line names, as plain
	 * text: the search term, each builder condition, each per-column
	 * filter, and the sorts -- every piece the visitor set, or an empty
	 * array when the view is unfiltered. Op labels come from the same
	 * dtString() table the builder's own menus use, so the line never
	 * invents vocabulary the UI does not.
	 */
	Instance.prototype.printFilterParts = function () {
		var parts = [];
		var self = this;
		var builderLabels = {};
		BUILDER_ALL_OPS.forEach( function ( op ) {
			builderLabels[ op ] = dtString( 'op' + op.charAt( 0 ).toUpperCase() + op.slice( 1 ) );
		} );
		var labelOf = function ( key ) {
			var col = self.columns.filter( function ( c ) {
				return c.key === key;
			} )[ 0 ];
			return col ? col.label : key;
		};

		if ( this.query ) {
			parts.push( dtString( 'printSearchPart' ).replace( '%1$s', this.query ) );
		}

		this.builderConditions.forEach( function ( condition ) {
			var label = builderLabels[ condition.op ] || condition.op;
			// The emptiness ops carry no operand; everything else reads
			// "Column <op> value" in the same words the builder's menu used.
			parts.push( 'empty' === condition.op || 'notEmpty' === condition.op
				? labelOf( condition.column ) + ' ' + label
				: labelOf( condition.column ) + ' ' + label + ' ' + condition.value );
		} );

		Object.keys( this.filters ).forEach( function ( key ) {
			var spec = self.filters[ key ];
			var label = labelOf( key );
			if ( 'select' === spec.type ) {
				parts.push( label + ': ' + spec.values.join( ', ' ) );
			} else if ( 'range' === spec.type ) {
				parts.push( label + ': ' + spec.min + '–' + spec.max );
			} else {
				parts.push( label + ': ' + spec.value );
			}
		} );

		if ( this.sorts.length ) {
			var sortParts = this.sorts.map( function ( s ) {
				return labelOf( s.key ) + ' ' + dtString( 'asc' === s.dir ? 'sortAscending' : 'sortDescending' );
			} );
			parts.push( dtString( 'printSortPart' ).replace( '%1$s', sortParts.join( ', ' ) ) );
		}

		return parts;
	};

	/**
	 * How far the page-level header moves down and the footer moves up
	 * (dt#29), from the table's box in viewport coordinates. The header
	 * follows the sticky line (`stickTop`) once the table's top has scrolled
	 * past it; the footer follows the viewport's bottom while the table's
	 * bottom is below it. Each stops at the table's own edges -- neither ever
	 * leaves the table -- and when both would cross, the header wins and the
	 * footer stops beneath it. `headH` / `footH` of 0 mean "not pinned".
	 * Pure: exported for tests/js/fixed-layout.test.cjs.
	 */
	function pageShift( g ) {
		var room = Math.max( 0, ( g.bottom - g.top ) - g.headH - g.footH );
		var head = g.headH > 0 ? Math.min( Math.max( g.stickTop - g.top, 0 ), room ) : 0;
		var lift = g.footH > 0 ? Math.min( Math.max( g.bottom - g.viewH, 0 ), room ) : 0;

		if ( head + lift > room ) {
			lift = Math.max( 0, room - head );
		}

		return { head: head, foot: 0 === lift ? 0 : -lift };
	}

	window.Ops404DataTables = window.Ops404DataTables || { instances: new Map() };

	/* Pure functions, exported so bin/js-rules-differential.mjs can run them
	   against the SAME cases tests/Unit/CrossLanguageRulesTest.php runs against
	   their PHP twins (Export\CsvWriter::neutralize() and
	   Support\Money::minor_units()/to_cents()).

	   These rules are duplicated across two languages by necessity: the export
	   buttons and the range filters both work with no server round trip, so the
	   browser needs its own copy of the formula-neutralising rule and of the
	   minor-units conversion. Duplication nothing checks is duplication that
	   drifts, and neither kind of drift announces itself -- a stale
	   neutralize() reopens CSV formula injection on the visitor-facing export
	   (the PHP export stays safe, so nothing else notices), and a stale
	   minor-units conversion makes a currency range filter compare
	   differently-scaled numbers and quietly return the wrong rows. */
	window.Ops404DataTables.rules = {
		neutralize: neutralize,
		currencyMinorUnits: currencyMinorUnits,
		currencyRangeValue: currencyRangeValue,
		/* The LIST itself, not just sampled conversions. Sampling only catches
		   a currency the fixture happens to name; comparing the whole list
		   catches a currency added to (or dropped from) either side -- which is
		   the drift that actually happens. */
		zeroDecimalCurrencies: Object.keys( CURRENCY_ZERO_DECIMAL )
	};

	/* The page-level header/footer geometry (dt#29), for its unit test. */
	window.Ops404DataTables.layout = {
		pageShift: pageShift
	};

	window.Ops404DataTables.init = function ( root ) {
		if ( ! root || root.dataset.o4dtReady ) {
			return;
		}
		root.dataset.o4dtReady = '1';
		try {
			window.Ops404DataTables.instances.set( root.getAttribute( 'data-table-id' ), new Instance( root ) );
		} catch ( e ) {
			/* Degrade to the server-rendered table. It is complete and correct
			   on its own; an enhancer failure must never hide data. */
			if ( window.console && window.console.warn ) {
				window.console.warn( '404ops Data Tables: enhancer failed, showing the plain table.', e );
			}
		}
	};

	function boot() {
		[].forEach.call( document.querySelectorAll( '.o4dt-wrap' ), window.Ops404DataTables.init );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
}() );
