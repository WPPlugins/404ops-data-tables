<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Export;

// WordPress.Security.EscapeOutput.ExceptionNotEscaped (applies to the scoped disable/enable pairs below): TemplateRefused carries a fixed reason code and a fixed English message; it is never rendered -- the admin surface maps the CODE to translated, escaped text.

// WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase (applies to the scoped disable/enable pairs below): localName, textContent, namespaceURI and documentElement are native \DOM* properties (ext-dom), not this plugin's naming to change.

defined( 'ABSPATH' ) || exit;

/**
 * An admin's Word template (.dotx, or a .docx used as one), VALIDATED and
 * reduced to the parts a report borrows from it (dt#29): its styles, its
 * theme, numbering and font table, and the header and footer of its
 * default section, with the images those two show.
 *
 * WHY "REDUCED": a Word file can carry macros, ActiveX controls, embedded
 * OLE objects, sub-documents, fields that fetch remote content
 * (INCLUDEPICTURE, INCLUDETEXT, LINK, DDE), images and templates linked
 * from the web, and a body this report does not want. The exported report
 * goes to PUBLIC visitors, so nothing of the template reaches it unless this
 * class named it and checked it:
 *
 *  - the container: `ZipReader` (bounded, no zip64, no encryption, safe and
 *    unique names, declared sizes and ratio checked before any inflation,
 *    CRC-32 after);
 *  - every XML part read: refused if it is not UTF-8 or declares a DOCTYPE
 *    or an entity at all (so no external entity, no entity expansion -- XXE
 *    and "billion laughs" cannot start), then parsed with network access
 *    off (and no DTD loading or entity substitution flags), and must be
 *    well-formed, DOCTYPE-free after parsing, with the expected root;
 *  - the package: the main part's content type must be a Word document or
 *    template, never the macro-enabled kinds; any vbaProject, ActiveX or
 *    OLE part refuses the whole file;
 *  - the header and footer: no embedded objects, controls, sub-documents or
 *    altChunks; fields limited to page numbers, dates and the title; every
 *    relationship an INTERNAL image (PNG, JPEG or GIF, checked by its
 *    signature, at most `ReportImage::MAX_BYTES`), every r:id/r:embed in
 *    the part resolving to one -- an external link refuses the template;
 *  - theme, numbering and font table are optional extras: one that refers
 *    to anything outside itself (theme images, picture bullets, embedded
 *    fonts) is simply LEFT OUT, never half-copied.
 *
 * The parts keep their bytes (the styles and header ARE the admin's
 * design); only names change: each lands under a fixed name of the
 * writer's choosing, and the header and footer get relationship files this
 * class writes from the validated list, pointing at renamed media.
 *
 * Pure and WordPress-free.
 *
 * @since 3.28.0
 */
final class DocxTemplate {

	/** Largest template file read. */
	public const MAX_BYTES = 10485760;

	/** Largest XML part read. */
	private const MAX_XML_BYTES = 4194304;

	private const NS_W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

	private const NS_R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

	private const NS_PKG_REL = 'http://schemas.openxmlformats.org/package/2006/relationships';

	private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/';

	/** The main part's acceptable content types: a document or a template, never macro-enabled. */
	private const MAIN_TYPES = array(
		'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml',
		'application/vnd.openxmlformats-officedocument.wordprocessingml.template.main+xml',
	);

	/** Field instructions a header or footer may carry: page numbers, dates, the title, style references. */
	private const FIELDS = array( 'PAGE', 'NUMPAGES', 'SECTIONPAGES', 'SECTION', 'DATE', 'TIME', 'TITLE', 'STYLEREF' );

	/** Elements a header or footer may not contain (local names, any namespace). */
	private const FORBIDDEN = array( 'object', 'control', 'altChunk', 'subDoc', 'OLEObject', 'oleObj', 'embed' );

	/** Attributes that name a relationship (local names, relationship namespace). */
	private const REL_ATTRIBUTES = array( 'id', 'embed', 'link', 'pict', 'href', 'dm', 'lo', 'qs', 'cs' );

	private string $styles = '';

	/** @var array<string,string> Lower-cased built-in style name => styleId. */
	private array $style_ids = array();

	/** @var list<array{path:string,type:string|null,rel:string|null,ref:string|null,bytes:string}> */
	private array $parts = array();

	private function __construct() {
	}

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * Reads and validates a template.
	 *
	 * @throws TemplateRefused With the reason it cannot be used.
	 */
	public static function from_bytes( string $bytes ): self {
		if ( strlen( $bytes ) > self::MAX_BYTES ) {
			throw new TemplateRefused( TemplateRefused::TOO_LARGE, 'The template file is larger than the report reads.' );
		}
		$zip      = new ZipReader( $bytes );
		$template = new self();
		$template->read( $zip );

		return $template;
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	/** The template's own styles part (well-formed, `w:styles`). */
	public function styles(): string {
		return $this->styles;
	}

	/**
	 * The styleId of a style by its built-in NAME (`Title`, `Subtitle`):
	 * names are English in every language's Word, styleIds are not. Null
	 * when the template has no such style.
	 */
	public function style_id( string $name ): ?string {
		return $this->style_ids[ strtolower( $name ) ] ?? null;
	}

	/**
	 * The parts a document borrows, under the writer's names, with their
	 * content types (null: typed by extension) and, for those the document
	 * part links, the relationship type and the section reference
	 * (`header`, `footer`).
	 *
	 * @return list<array{path:string,type:string|null,rel:string|null,ref:string|null,bytes:string}>
	 */
	public function parts(): array {
		return $this->parts;
	}

	/** Whether the template brings a header (resp. footer) for the default section. */
	public function has( string $ref ): bool {
		foreach ( $this->parts as $part ) {
			if ( $ref === $part['ref'] ) {
				return true;
			}
		}

		return false;
	}

	/** A short description of what the template brings (for the admin read-out): e.g. `styles, header, footer`. */
	public function summary(): string {
		$what = array( 'styles' );
		foreach ( $this->parts as $part ) {
			if ( null !== $part['ref'] ) {
				$what[] = $part['ref'];
			} elseif ( null !== $part['rel'] ) {
				$what[] = $part['rel'];
			}
		}

		return implode( ', ', array_values( array_unique( $what ) ) );
	}

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	private function read( ZipReader $zip ): void {
		foreach ( $zip->names() as $name ) {
			$lower = strtolower( $name );
			if ( str_contains( $lower, 'vbaproject' ) || str_contains( $lower, 'activex' ) || str_contains( $lower, 'vbadata' ) ) {
				throw new TemplateRefused( TemplateRefused::MACROS, 'The file carries macros or ActiveX controls.' );
			}
		}

		// The package: what the main part is, and that it is Word's.
		$types = self::xml( $zip, '[Content_Types].xml', 'Types' );
		$main  = self::main_part( $zip );
		$found = '';
		foreach ( $types->getElementsByTagName( 'Override' ) as $override ) {
			$type = (string) $override->getAttribute( 'ContentType' );
			if ( str_contains( strtolower( $type ), 'macroenabled' ) || str_contains( strtolower( $type ), 'vbaproject' ) || str_contains( strtolower( $type ), 'activex' ) ) {
				throw new TemplateRefused( TemplateRefused::MACROS, 'The file is macro-enabled.' );
			}
			if ( ltrim( (string) $override->getAttribute( 'PartName' ), '/' ) === $main ) {
				$found = $type;
			}
		}
		if ( ! in_array( $found, self::MAIN_TYPES, true ) ) {
			throw new TemplateRefused( TemplateRefused::NOT_WORD, 'The file is not a Word document or template.' );
		}

		$base     = self::directory( $main );
		$rels     = self::relationships( $zip, self::rels_path( $main ), $base );
		$document = self::xml( $zip, $main, 'document' );

		// Styles: required, kept as they are.
		$styles = self::target( $rels, 'styles' );
		if ( null === $styles ) {
			throw new TemplateRefused( TemplateRefused::NOT_WORD, 'The template has no styles.' );
		}
		$styles_dom   = self::xml( $zip, $styles, 'styles' );
		$this->styles = $zip->read( $styles );
		foreach ( $styles_dom->getElementsByTagNameNS( self::NS_W, 'style' ) as $style ) {
			$id    = (string) $style->getAttributeNS( self::NS_W, 'styleId' );
			$names = $style->getElementsByTagNameNS( self::NS_W, 'name' );
			$name  = $names->item( 0 );
			if ( '' !== $id && $name instanceof \DOMElement && 1 === preg_match( '/\A[A-Za-z0-9_-]{1,64}\z/', $id ) ) {
				$this->style_ids[ strtolower( $name->getAttributeNS( self::NS_W, 'val' ) ) ] ??= $id;
			}
		}

		// Optional extras, kept only when self-contained.
		foreach ( array(
			'theme'     => array( 'word/theme/theme1.xml', 'application/vnd.openxmlformats-officedocument.theme+xml', 'theme' ),
			'numbering' => array( 'word/numbering.xml', 'application/vnd.openxmlformats-officedocument.wordprocessingml.numbering+xml', 'numbering' ),
			'fontTable' => array( 'word/fontTable.xml', 'application/vnd.openxmlformats-officedocument.wordprocessingml.fontTable+xml', 'fonts' ),
		) as $type => $spec ) {
			$path = self::target( $rels, $type );
			if ( null === $path || ! $zip->has( $path ) ) {
				continue;
			}
			$dom = self::xml( $zip, $path, $spec[2] );
			if ( $zip->has( self::rels_path( $path ) ) || self::refers_outside( $dom ) ) {
				continue;
			}
			$this->parts[] = array(
				'path'  => $spec[0],
				'type'  => $spec[1],
				'rel'   => $type,
				'ref'   => null,
				'bytes' => $zip->read( $path ),
			);
		}

		// The default section's header and footer (the body's last sectPr).
		$sections = $document->getElementsByTagNameNS( self::NS_W, 'sectPr' );
		$section  = $sections->length > 0 ? $sections->item( $sections->length - 1 ) : null;
		$media    = 0;
		foreach ( array( 'header', 'footer' ) as $kind ) {
			$id = null;
			if ( $section instanceof \DOMElement ) {
				foreach ( $section->getElementsByTagNameNS( self::NS_W, $kind . 'Reference' ) as $reference ) {
					if ( 'default' === (string) $reference->getAttributeNS( self::NS_W, 'type' ) ) {
						$id = (string) $reference->getAttributeNS( self::NS_R, 'id' );
					}
				}
			}
			if ( null === $id ) {
				continue;
			}
			if ( ! isset( $rels[ $id ] ) || self::REL . $kind !== $rels[ $id ]['type'] || $rels[ $id ]['external'] ) {
				throw new TemplateRefused( TemplateRefused::NOT_WORD, 'The template names a ' . $kind . ' it does not contain.' );
			}
			$this->add_header_footer( $zip, $kind, $rels[ $id ]['target'], $media );
		}
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- native \DOM properties (ext-dom), not this plugin's naming.
	/**
	 * Validates one header or footer and adds it, its images and a fresh
	 * relationship file naming them.
	 */
	private function add_header_footer( ZipReader $zip, string $kind, string $path, int &$media ): void {
		$dom  = self::xml( $zip, $path, 'header' === $kind ? 'hdr' : 'ftr' );
		$rels = $zip->has( self::rels_path( $path ) ) ? self::relationships( $zip, self::rels_path( $path ), self::directory( $path ) ) : array();

		foreach ( $dom->getElementsByTagName( '*' ) as $element ) {
			if ( in_array( $element->localName, self::FORBIDDEN, true ) ) {
				throw new TemplateRefused( TemplateRefused::UNSUPPORTED, 'The ' . $kind . ' contains an embedded object or control.' );
			}
			if ( 'fldSimple' === $element->localName ) {
				self::check_field( (string) $element->getAttributeNS( self::NS_W, 'instr' ) );
			}
			if ( 'instrText' === $element->localName ) {
				self::check_field( (string) $element->textContent );
			}
			foreach ( $element->attributes as $attribute ) {
				$names_rel = self::NS_R === $attribute->namespaceURI && in_array( $attribute->localName, self::REL_ATTRIBUTES, true );
				$legacy    = 'urn:schemas-microsoft-com:office:office' === $attribute->namespaceURI && in_array( $attribute->localName, array( 'relid', 'href' ), true );
				if ( $names_rel || $legacy ) {
					$target = $rels[ $attribute->value ] ?? null;
					if ( null === $target || $target['external'] || 'link' === $attribute->localName || 'href' === $attribute->localName ) {
						throw new TemplateRefused( TemplateRefused::EXTERNAL, 'The ' . $kind . ' links to something outside the file.' );
					}
				}
			}
		}

		// Relationships: internal images only, rewritten to renamed media.
		$out = '';
		foreach ( $rels as $id => $rel ) {
			if ( $rel['external'] ) {
				throw new TemplateRefused( TemplateRefused::EXTERNAL, 'The ' . $kind . ' links to something outside the file.' );
			}
			if ( self::REL . 'image' !== $rel['type'] || ! $zip->has( $rel['target'] ) ) {
				throw new TemplateRefused( TemplateRefused::UNSUPPORTED, 'The ' . $kind . ' refers to a part that is not an image.' );
			}
			if ( $zip->size( $rel['target'] ) > ReportImage::MAX_BYTES ) {
				throw new TemplateRefused( TemplateRefused::TOO_LARGE, 'An image in the ' . $kind . ' is too large.' );
			}
			$bytes     = $zip->read( $rel['target'] );
			$extension = self::image_extension( $bytes );
			if ( null === $extension ) {
				throw new TemplateRefused( TemplateRefused::UNSUPPORTED, 'An image in the ' . $kind . ' is not PNG, JPEG or GIF.' );
			}
			++$media;
			$name          = 'media/template-' . $media . '.' . $extension;
			$this->parts[] = array(
				'path'  => 'word/' . $name,
				'type'  => null,
				'rel'   => null,
				'ref'   => null,
				'bytes' => $bytes,
			);
			$out          .= '<Relationship Id="' . htmlspecialchars( (string) $id, ENT_QUOTES | ENT_XML1, 'UTF-8' ) . '" Type="' . self::REL . 'image" Target="' . $name . '"/>';
		}

		$part          = 'word/template-' . $kind . '.xml';
		$this->parts[] = array(
			'path'  => $part,
			'type'  => 'application/vnd.openxmlformats-officedocument.wordprocessingml.' . $kind . '+xml',
			'rel'   => $kind,
			'ref'   => $kind,
			'bytes' => $zip->read( $path ),
		);
		if ( '' !== $out ) {
			$this->parts[] = array(
				'path'  => 'word/_rels/template-' . $kind . '.xml.rels',
				'type'  => null,
				'rel'   => null,
				'ref'   => null,
				'bytes' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="' . self::NS_PKG_REL . '">' . $out . '</Relationships>',
			);
		}
	}
	// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/** A field instruction must start with an allowed field name. */
	private static function check_field( string $instruction ): void {
		$instruction = trim( $instruction );
		if ( '' === $instruction ) {
			return;
		}
		$word = strtoupper( (string) strtok( $instruction, " \t\\\"" ) );
		if ( ! in_array( $word, self::FIELDS, true ) ) {
			throw new TemplateRefused( TemplateRefused::FIELDS, 'A header or footer field is not a page-number, date or title field.' );
		}
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- native \DOM properties (ext-dom), not this plugin's naming.
	/** Whether an optional part names a relationship (and so depends on something outside itself). */
	private static function refers_outside( \DOMDocument $dom ): bool {
		foreach ( $dom->getElementsByTagName( '*' ) as $element ) {
			foreach ( $element->attributes as $attribute ) {
				if ( self::NS_R === $attribute->namespaceURI ) {
					return true;
				}
			}
		}

		return false;
	}
	// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/** The main part's name from the package relationships. */
	private static function main_part( ZipReader $zip ): string {
		$rels = self::relationships( $zip, '_rels/.rels', '' );
		$main = self::target( $rels, 'officeDocument' );
		if ( null === $main ) {
			throw new TemplateRefused( TemplateRefused::NOT_WORD, 'The file names no main document.' );
		}

		return $main;
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	/**
	 * A relationship part, resolved: Id => [type, target as a zip entry name, external].
	 *
	 * @return array<string,array{type:string,target:string,external:bool}>
	 */
	private static function relationships( ZipReader $zip, string $path, string $base ): array {
		if ( ! $zip->has( $path ) ) {
			return array();
		}
		$dom  = self::xml( $zip, $path, 'Relationships' );
		$rels = array();
		foreach ( $dom->getElementsByTagNameNS( self::NS_PKG_REL, 'Relationship' ) as $rel ) {
			$id       = (string) $rel->getAttribute( 'Id' );
			$external = 'External' === (string) $rel->getAttribute( 'TargetMode' );
			$target   = (string) $rel->getAttribute( 'Target' );
			if ( '' === $id ) {
				continue;
			}
			$rels[ $id ] = array(
				'type'     => (string) $rel->getAttribute( 'Type' ),
				'target'   => $external ? $target : self::resolve( $base, $target ),
				'external' => $external,
			);
		}

		return $rels;
	}

	/**
	 * The first target of a relationship type (by its last path segment).
	 *
	 * @param array<string,array{type:string,target:string,external:bool}> $rels
	 */
	private static function target( array $rels, string $type ): ?string {
		foreach ( $rels as $rel ) {
			if ( ! $rel['external'] && ( self::REL . $type === $rel['type'] ) ) {
				return $rel['target'];
			}
		}

		return null;
	}

	/** A relative target against a base directory, normalized; '' when it escapes the package. */
	private static function resolve( string $base, string $target ): string {
		$path     = str_starts_with( $target, '/' ) ? ltrim( $target, '/' ) : $base . $target;
		$segments = array();
		foreach ( explode( '/', $path ) as $segment ) {
			if ( '' === $segment || '.' === $segment ) {
				continue;
			}
			if ( '..' === $segment ) {
				if ( array() === $segments ) {
					return '';
				}
				array_pop( $segments );
				continue;
			}
			$segments[] = $segment;
		}

		return implode( '/', $segments );
	}

	private static function directory( string $path ): string {
		$slash = strrpos( $path, '/' );

		return false === $slash ? '' : substr( $path, 0, $slash + 1 );
	}

	private static function rels_path( string $path ): string {
		return self::directory( $path ) . '_rels/' . substr( $path, strlen( self::directory( $path ) ) ) . '.rels';
	}

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- native \DOM properties (ext-dom), not this plugin's naming.
	/**
	 * One XML part, parsed SAFELY: refused outright if it declares a
	 * document type or an entity (no DTD is ever loaded, so no external
	 * entity and no entity expansion), parsed with network access off, and
	 * required to be well-formed with the expected root element.
	 */
	private static function xml( ZipReader $zip, string $path, string $root ): \DOMDocument {
		if ( '' === $path || ! $zip->has( $path ) ) {
			throw new TemplateRefused( TemplateRefused::NOT_WORD, 'A required part is missing.' );
		}
		if ( $zip->size( $path ) > self::MAX_XML_BYTES ) {
			throw new TemplateRefused( TemplateRefused::TOO_LARGE, 'An XML part is larger than the report reads.' );
		}
		$xml = $zip->read( $path );
		// UTF-8 only: a NUL byte means UTF-16 (or garbage), where a byte
		// search for a declaration would see nothing.
		if ( str_contains( $xml, "\0" ) || 1 === preg_match( '/<!(?:DOCTYPE|ENTITY)/i', $xml ) ) {
			throw new TemplateRefused( TemplateRefused::UNSAFE_XML, 'An XML part declares a document type or entities.' );
		}
		$dom      = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$loaded   = $dom->loadXML( $xml, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( ! $loaded || null !== $dom->doctype || null === $dom->documentElement || $root !== $dom->documentElement->localName ) {
			throw new TemplateRefused( TemplateRefused::UNSAFE_XML, 'An XML part is not well-formed.' );
		}

		return $dom;
	}
	// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	/** An image's extension by its signature: png, jpeg or gif; null otherwise. */
	private static function image_extension( string $bytes ): ?string {
		if ( str_starts_with( $bytes, "\x89PNG\r\n\x1A\n" ) ) {
			return 'png';
		}
		if ( str_starts_with( $bytes, "\xFF\xD8\xFF" ) ) {
			return 'jpeg';
		}
		if ( str_starts_with( $bytes, 'GIF87a' ) || str_starts_with( $bytes, 'GIF89a' ) ) {
			return 'gif';
		}

		return null;
	}
}
