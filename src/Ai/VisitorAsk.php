<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Ai;

use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\DbConnector\LiveTables;
use Ops404DataTables\Frontend\ManagedView;
use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Join\JoinGuard;
use Ops404DataTables\Support\RateLimiter;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * dt#29 -- "Ask about this table" for VISITORS: the admin Ask (dt#9 surface
 * 3, `TableAsker`) offered on the public page of a table whose owner opted
 * in. Free, like the admin Ask it extends.
 *
 * WHAT IT COSTS AND WHO PAYS. Every question is a call on the SITE OWNER'S
 * chosen WordPress AI connector, asked by
 * anyone on the internet. So it is OFF by default, per table, and strictly
 * bounded before a single call is spent: at most MAX_QUESTION characters,
 * and three atomic windows (`Support\RateLimiter`) -- per visitor per hour
 * (a logged-in user by id, anyone else by a salted hash of their address),
 * per table per day (the admin's own number, 1 to MAX_DAILY), and per site
 * per day -- each refusing with a named 429, never a silent drop. The
 * limits are filterable (`LIMITS_FILTER`) and a proxy-aware address can be
 * supplied (`IP_FILTER`); nothing trusts a forwarded header by itself.
 *
 * ONLY WHAT A VISITOR CAN ALREADY SEE. The answer is `TableAsker`'s -- the
 * model plans, the table computes -- over the visible columns and the
 * visible rows only (hidden rows are neither sampled, answered over nor
 * counted). The public payload is a whitelist of the answer's keys
 * (`public_payload()`): the AI's own restatement is dropped (only the
 * server-built "Understood as" travels), and so is the number of hidden
 * rows -- a visitor is not told a table hides anything. Tables that hold
 * personal data by construction, separately managed (private) views, live
 * query-through tables and darkened joins/site queries are never offered,
 * whatever the setting says (`unavailable()`).
 *
 * NO MODEL TEXT AS A DIAGNOSIS. A provider failure (bad key, quota, outage)
 * answers a generic sentence; the owner's WordPress Connectors screen is where the
 * real reason lives.
 */
final class VisitorAsk {

	/** The per-table setting: `{enabled: bool, daily_limit: int}`. */
	public const SETTING = 'visitor_ask';

	public const MAX_QUESTION  = 200;
	public const DEFAULT_DAILY = 50;
	public const MAX_DAILY     = 1000;

	/** Visitor-per-hour and site-per-day defaults (filterable). */
	public const VISITOR_PER_HOUR = 5;
	public const SITE_PER_DAY     = 500;

	/**
	 * `( array{visitor_hour:int,table_day:int,site_day:int} $limits, TableDef $table )`.
	 */
	public const LIMITS_FILTER = 'ops404_data_tables_visitor_ask_limits';

	/**
	 * `( string $ip )`: the visitor address to rate-limit by. Defaults to
	 * REMOTE_ADDR; a site behind a trusted proxy answers with the real one.
	 */
	public const IP_FILTER = 'ops404_data_tables_visitor_ask_ip';

	/** The public endpoint's nonce action (per table: `NONCE . '_' . id`). */
	public const NONCE = 'ops404_dt_visitor_ask';

	/** ImportException code for a spent rate window. */
	public const LIMITED = 429;

	private TableAsker $asker;

	public function __construct( ?TableAsker $asker = null ) {
		$this->asker = $asker ?? new TableAsker( new RowRepository() );
	}

	/**
	 * The table's stored opt-in, normalized.
	 *
	 * @return array{enabled:bool,daily_limit:int}
	 */
	public static function settings( TableDef $table ): array {
		$raw = $table->setting( self::SETTING );

		return self::sanitize( is_array( $raw ) ? ( $raw['enabled'] ?? false ) : false, is_array( $raw ) ? ( $raw['daily_limit'] ?? self::DEFAULT_DAILY ) : self::DEFAULT_DAILY );
	}

	/**
	 * @param mixed $enabled
	 * @param mixed $daily_limit
	 * @return array{enabled:bool,daily_limit:int}
	 */
	public static function sanitize( $enabled, $daily_limit ): array {
		$limit = is_numeric( $daily_limit ) ? (int) $daily_limit : self::DEFAULT_DAILY;

		return array(
			'enabled'     => true === $enabled || '1' === $enabled || 1 === $enabled,
			'daily_limit' => max( 1, min( self::MAX_DAILY, $limit ) ),
		);
	}

	/**
	 * Stores the opt-in through the settings repository (the stored settings
	 * are carried; only this one key changes) and bumps the revision -- the
	 * render cache key, since the public widget appears or disappears.
	 *
	 * @param array{enabled:bool,daily_limit:int} $settings
	 */
	public static function save( TableRepository $tables, TableDef $table, array $settings ): bool {
		$all                  = $table->settings();
		$all[ self::SETTING ] = self::sanitize( $settings['enabled'], $settings['daily_limit'] );
		if ( ! $tables->update_settings( $table->id(), $all ) ) {
			return false;
		}
		$tables->bump_revision( $table->id() );

		return true;
	}

	/**
	 * Why the public surface may not serve this table, or null when it may.
	 * A closed reason code (never shown to a visitor beyond "unavailable").
	 */
	public static function unavailable( TableDef $table ): ?string {
		if ( ! self::settings( $table )['enabled'] ) {
			return 'disabled';
		}
		if ( ! self::offerable( $table ) ) {
			return 'unavailable';
		}
		if ( ! Authoring::available() ) {
			return 'no_connection';
		}

		return null;
	}

	/**
	 * Whether this KIND of table may ever be offered to visitors, whatever
	 * its setting: not personal by construction, not a separately managed
	 * (private) view, not a live query-through table, not dark.
	 */
	public static function offerable( TableDef $table ): bool {
		return null === TableAsker::refusal( $table ) && ! ManagedView::applies( $table ) && ! LiveTables::applies( $table ) && ! JoinGuard::is_dark( $table );
	}

	/**
	 * The three windows' limits for a table.
	 *
	 * @return array{visitor_hour:int,table_day:int,site_day:int}
	 */
	public static function limits( TableDef $table ): array {
		$limits = array(
			'visitor_hour' => self::VISITOR_PER_HOUR,
			'table_day'    => self::settings( $table )['daily_limit'],
			'site_day'     => self::SITE_PER_DAY,
		);
		/** @var mixed $filtered */
		$filtered = apply_filters( self::LIMITS_FILTER, $limits, $table ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- LIMITS_FILTER is the constant 'ops404_data_tables_visitor_ask_limits' (prefixed); the sniff cannot resolve class constants.
		if ( is_array( $filtered ) ) {
			foreach ( array_keys( $limits ) as $key ) {
				if ( isset( $filtered[ $key ] ) && is_numeric( $filtered[ $key ] ) ) {
					$limits[ $key ] = max( 0, (int) $filtered[ $key ] );
				}
			}
		}

		return $limits;
	}

	/**
	 * The rate-limit identity of the current visitor: a logged-in user's id,
	 * otherwise a salted hash of their address (never the address itself).
	 */
	public static function visitor_key(): string {
		$user = get_current_user_id();
		if ( $user > 0 ) {
			return 'user:' . $user;
		}
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';
		/** @var mixed $filtered */
		$filtered = apply_filters( self::IP_FILTER, $ip ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- IP_FILTER is the constant 'ops404_data_tables_visitor_ask_ip' (prefixed); the sniff cannot resolve class constants.
		$ip       = is_string( $filtered ) ? $filtered : $ip;

		return 'ip:' . hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) );
	}

	/**
	 * Answers a visitor's question, after the bounds and the rate windows.
	 *
	 * @return array<string,mixed> The public payload.
	 * @throws ImportException On every refusal (code LIMITED for a spent window).
	 */
	public function ask( TableDef $table, string $question, string $visitor ): array {
		$question = sanitize_text_field( $question );
		if ( '' === $question ) {
			throw new ImportException( esc_html__( 'Type a question about this table first.', '404ops-data-tables' ) );
		}
		if ( mb_strlen( $question ) > self::MAX_QUESTION ) {
			throw new ImportException(
				esc_html(
					sprintf(
						/* translators: %d: maximum question length in characters. */
						__( 'Keep the question under %d characters.', '404ops-data-tables' ),
						self::MAX_QUESTION
					)
				)
			);
		}

		// Each window is taken in turn; a refusal stops before the next and
		// before any AI call. A spent visitor window costs the table nothing.
		$limits = self::limits( $table );
		if ( ! RateLimiter::take( 'visitor-ask:' . $visitor, $limits['visitor_hour'], HOUR_IN_SECONDS ) ) {
			throw new ImportException( esc_html__( 'You have asked several questions in a short time. Please try again in an hour.', '404ops-data-tables' ), self::LIMITED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is escaped; the code is an int constant.
		}
		if ( ! RateLimiter::take( 'visitor-ask-table:' . $table->id(), $limits['table_day'], DAY_IN_SECONDS ) ) {
			throw new ImportException( esc_html__( 'This table has answered as many questions as it can today. Please try again tomorrow.', '404ops-data-tables' ), self::LIMITED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is escaped; the code is an int constant.
		}
		if ( ! RateLimiter::take( 'visitor-ask-site', $limits['site_day'], DAY_IN_SECONDS ) ) {
			throw new ImportException( esc_html__( 'This site has answered as many questions as it can today. Please try again tomorrow.', '404ops-data-tables' ), self::LIMITED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is escaped; the code is an int constant.
		}

		try {
			$payload = $this->asker->ask( $table, $question );
		} catch ( ImportException $error ) {
			if ( TableAsker::ERROR_PROVIDER === $error->getCode() ) {
				throw new ImportException( esc_html__( 'The question could not be answered right now. Please try again later.', '404ops-data-tables' ) );
			}
			throw $error;
		}

		return self::public_payload( $payload );
	}

	/**
	 * The answer as a visitor may see it: a whitelist of keys, a note that
	 * counts only the rows a visitor can see, and nothing about hidden rows
	 * or the model's own words.
	 *
	 * @param array<string,mixed> $payload From TableAsker::ask().
	 * @return array<string,mixed>
	 */
	public static function public_payload( array $payload ): array {
		$out     = array_intersect_key( $payload, array_flip( array( 'answer', 'understood', 'matched', 'value', 'label', 'counted', 'groups', 'columns', 'rows', 'truncated' ) ) );
		$visible = (int) ( $payload['visible'] ?? 0 );

		$out['note'] = 'query_index' === ( $payload['source'] ?? '' )
			? sprintf(
				/* translators: %d: rows the answer was computed from. */
				_n( 'Computed from %d row of this table. Blank number cells count as 0.', 'Computed from %d rows of this table. Blank number cells count as 0.', $visible, '404ops-data-tables' ),
				$visible
			)
			: sprintf(
				/* translators: %d: rows the answer was computed from. */
				_n( 'Computed from %d row of this table.', 'Computed from %d rows of this table.', $visible, '404ops-data-tables' ),
				$visible
			);

		return $out;
	}

	/**
	 * The disclosure every visitor reads before asking.
	 */
	public static function disclosure(): string {
		return __( 'This site’s WordPress AI connector sends your question, visible column names and a sample of visible rows to the selected AI provider. The answer is computed from the table. Do not include personal information.', '404ops-data-tables' );
	}
}
