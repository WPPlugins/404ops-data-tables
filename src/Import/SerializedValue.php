<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

defined( 'ABSPATH' ) || exit;

/**
 * A strict reader for PHP-serialized data another plugin stored: scalars and
 * arrays only, never an object.
 *
 * The estate's SerializedValue pattern, carried over from knowledge-base
 * (`Ops404KnowledgeBase\Migration\SerializedValue`, #18) for the Visualizer
 * migration (dt#28) -- the first importer in this repository that has to
 * read serialized data it must not trust. The older sources here either read
 * JSON (Ninja Tables' rows) or call `unserialize()` with `allowed_classes`
 * false (wpDataTables' serialized tables); this class is the stricter shape,
 * and the one new foreign-serialized readers should use.
 *
 * WHY NOT unserialize() OR maybe_unserialize(): Visualizer keeps each chart's
 * rows as a serialized array in `post_content` and its series, settings and
 * source metadata as serialized post meta. unserialize() on foreign data is
 * an object-injection vector -- a crafted `O:` entry instantiates any loaded
 * class and runs its magic methods -- and the estate's semgrep rule blocks
 * it outright. maybe_unserialize() (and so get_post_meta()) is the same call
 * WITHOUT the allowed_classes guard, so the meta is read as its raw string
 * (`VisualizerSource::meta()`) and decoded here instead.
 *
 * WHAT IS ACCEPTED: `N;`, `b:0;`/`b:1;`, `i:<int>;`, `d:<float>;`,
 * `s:<bytes>:"…";` and `a:<n>:{…}` whose keys are ints or strings --
 * everything update_post_meta() writes for an array of scalars. Anything
 * else (objects `O:`/`C:`, enums `E:`, references `r:`/`R:`, escaped
 * strings `S:`), a length that disagrees with the bytes, trailing bytes,
 * nesting deeper than MAX_DEPTH or more than MAX_ELEMENTS values refuses
 * the WHOLE value -- a half-read chart is worse than none, because the
 * caller then names the refusal instead of importing silently wrong rows.
 *
 * THE ONE TOLERANCE, AND IT IS SEPARATE: `repair_string_lengths()` mirrors
 * the repair Visualizer's own reader (`Visualizer_Module::get_chart_data()`)
 * applies to `post_content` before it decodes: WordPress unslashes and may
 * filter `post_content` on save, so a stored `s:N:"…"` can disagree with its
 * own bytes, and Visualizer recounts every string before reading. The repair
 * is a pure text transform; its output still goes through `decode()`, so it
 * can change WHICH scalars are read but can never let an object through. It
 * is never applied implicitly -- the caller decides, and reports it.
 *
 * Pure: no WordPress, so every refusal is unit-tested.
 *
 * @since 3.22.0
 */
final class SerializedValue {

	/** Deeper than any shape Visualizer stores (rows, series, settings). */
	public const MAX_DEPTH = 16;

	/** Values in one decode -- bounds work on a hostile or corrupt value. */
	public const MAX_ELEMENTS = 1000000;

	private string $raw;

	private int $pos = 0;

	private int $elements = 0;

	private function __construct( string $raw ) {
		$this->raw = $raw;
	}

	/**
	 * Decode one serialized value.
	 *
	 * @param string $raw The stored string, exactly as the database holds it.
	 * @return array{ok:bool, value:mixed} `ok` false (value null) when the input is not a complete, accepted serialized value.
	 */
	public static function decode( string $raw ): array {
		$reader = new self( trim( $raw ) );

		try {
			$value = $reader->value( 0 );
			if ( strlen( $reader->raw ) !== $reader->pos ) {
				throw new \UnexpectedValueException( 'trailing bytes' );
			}
		} catch ( \UnexpectedValueException $refused ) {
			unset( $refused ); // The refusal is the answer; its reason is for debugging only.

			return array(
				'ok'    => false,
				'value' => null,
			);
		}

		return array(
			'ok'    => true,
			'value' => $value,
		);
	}

	/**
	 * Visualizer's own pre-decode repair, byte for byte: every `s:N:"…";`
	 * gets N recounted from the bytes up to the first following `";`
	 * (`Visualizer_Module::get_chart_data()`, 4.0.9). Like theirs, a string
	 * that itself contains `";` is cut short -- the strict decode of the
	 * result then refuses it rather than reading a wrong value. Null when
	 * the transform fails (a PCRE error on hostile input).
	 */
	public static function repair_string_lengths( string $raw ): ?string {
		$repaired = preg_replace_callback(
			'!s:(\d+):"(.*?)";!s',
			static function ( array $matches ): string {
				return 's:' . strlen( $matches[2] ) . ':"' . $matches[2] . '";';
			},
			$raw
		);

		return is_string( $repaired ) ? $repaired : null;
	}

	/**
	 * @return mixed
	 * @throws \UnexpectedValueException On anything not accepted.
	 */
	private function value( int $depth ) {
		if ( $depth > self::MAX_DEPTH ) {
			throw new \UnexpectedValueException( 'too deep' );
		}

		if ( ++$this->elements > self::MAX_ELEMENTS ) {
			throw new \UnexpectedValueException( 'too many values' );
		}

		$type = $this->raw[ $this->pos ] ?? '';

		switch ( $type ) {
			case 'N':
				$this->expect( 'N;' );

				return null;
			case 'b':
				$this->expect( 'b:' );
				$digit = $this->until( ';' );
				if ( '0' !== $digit && '1' !== $digit ) {
					throw new \UnexpectedValueException( 'bad bool' );
				}

				return '1' === $digit;
			case 'i':
				$this->expect( 'i:' );

				return $this->integer( $this->until( ';' ) );
			case 'd':
				$this->expect( 'd:' );
				$number = $this->until( ';' );
				if ( 1 !== preg_match( '/^(?:-?(?:\d+(?:\.\d+)?(?:[eE][+-]?\d+)?|INF)|NAN)$/', $number ) ) {
					throw new \UnexpectedValueException( 'bad float' );
				}

				return (float) $number;
			case 's':
				return $this->string_value();
			case 'a':
				return $this->array_value( $depth );
			default:
				// O, C, E, r, R, S and anything unknown.
				throw new \UnexpectedValueException( 'refused type' );
		}
	}

	/**
	 * @throws \UnexpectedValueException On a malformed string.
	 */
	private function string_value(): string {
		$this->expect( 's:' );
		$length = $this->length( $this->until( ':' ) );
		$this->expect( '"' );

		// A length past the end yields a short substr, and the `";` that
		// must follow it is then missing -- refused by expect().
		$value      = substr( $this->raw, $this->pos, $length );
		$this->pos += $length;
		$this->expect( '";' );

		return $value;
	}

	/**
	 * @return array<int|string, mixed>
	 * @throws \UnexpectedValueException On a malformed array.
	 */
	private function array_value( int $depth ): array {
		$this->expect( 'a:' );
		$count = $this->length( $this->until( ':' ) );
		$this->expect( '{' );

		// A count the input cannot hold needs no separate check: every pass
		// of the loop consumes input or throws, so a huge count ends at the
		// first missing key ('huge count, tiny input' in the unit test).
		$array = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$type = $this->raw[ $this->pos ] ?? '';
			if ( 'i' === $type ) {
				$this->expect( 'i:' );
				$key = $this->integer( $this->until( ';' ) );
			} elseif ( 's' === $type ) {
				$key = $this->string_value();
			} else {
				throw new \UnexpectedValueException( 'bad key' );
			}

			$array[ $key ] = $this->value( $depth + 1 );
		}

		$this->expect( '}' );

		return $array;
	}

	/**
	 * The bytes up to (not including) a delimiter, consuming the delimiter.
	 *
	 * @throws \UnexpectedValueException When the delimiter never comes.
	 */
	private function until( string $delimiter ): string {
		$end = strpos( $this->raw, $delimiter, $this->pos );
		if ( false === $end ) {
			throw new \UnexpectedValueException( 'unterminated' );
		}

		$token     = substr( $this->raw, $this->pos, $end - $this->pos );
		$this->pos = $end + 1;

		return $token;
	}

	/**
	 * @throws \UnexpectedValueException When the input does not continue with $literal.
	 */
	private function expect( string $literal ): void {
		if ( substr( $this->raw, $this->pos, strlen( $literal ) ) !== $literal ) {
			throw new \UnexpectedValueException( 'unexpected byte' );
		}

		$this->pos += strlen( $literal );
	}

	/**
	 * @throws \UnexpectedValueException On anything but a PHP int.
	 */
	private function integer( string $token ): int {
		if ( 1 !== preg_match( '/^-?\d{1,19}$/', $token ) ) {
			throw new \UnexpectedValueException( 'bad int' );
		}

		$value = filter_var( $token, FILTER_VALIDATE_INT );
		if ( false === $value ) {
			throw new \UnexpectedValueException( 'int out of range' );
		}

		return $value;
	}

	/**
	 * @throws \UnexpectedValueException On anything but a non-negative length.
	 */
	private function length( string $token ): int {
		if ( 1 !== preg_match( '/^\d{1,10}$/', $token ) ) {
			throw new \UnexpectedValueException( 'bad length' );
		}

		return (int) $token;
	}
}
