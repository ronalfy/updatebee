<?php
/**
 * Match a CSS selector against an HTML response.
 *
 * @package updatebee
 */

namespace UpdateBee\UrlChecks;

/**
 * Do not load directly.
 */
if ( ! defined( 'ABSPATH' ) ) {
	die();
}

/**
 * Presence and text for the selectors a URL check can store.
 *
 * The matcher covers type, class, id, attribute, and the descendant, child,
 * adjacent, and sibling combinators. A pseudo-class is not guessed: the caller
 * treats an unreadable selector as unconfirmed.
 */
class Selector {

	/**
	 * Bytes of selected text one comparison may walk.
	 *
	 * Past this budget the comparison is incomplete. A partial digest is not stored.
	 *
	 * @var int
	 */
	private const TEXT_BUDGET = 1048576;

	/**
	 * CSS whitespace: space, tab, line feed, form feed, and carriage return.
	 *
	 * @var string
	 */
	private const CSS_WHITESPACE = " \t\n\x0C\r";

	/**
	 * HTML attributes whose selector values are ASCII case-insensitive.
	 *
	 * @var array<int, string>
	 */
	private const ASCII_CASE_INSENSITIVE_ATTRIBUTES = array(
		'accept',
		'accept-charset',
		'align',
		'alink',
		'axis',
		'bgcolor',
		'charset',
		'checked',
		'clear',
		'codetype',
		'color',
		'compact',
		'declare',
		'defer',
		'dir',
		'direction',
		'disabled',
		'enctype',
		'face',
		'frame',
		'hreflang',
		'http-equiv',
		'lang',
		'language',
		'link',
		'media',
		'method',
		'multiple',
		'nohref',
		'noresize',
		'noshade',
		'nowrap',
		'readonly',
		'rel',
		'rev',
		'rules',
		'scope',
		'scrolling',
		'selected',
		'shape',
		'target',
		'text',
		'type',
		'valign',
		'valuetype',
		'vlink',
	);

	/**
	 * Whether the selector matches at least one element.
	 *
	 * @param string $html     Response body.
	 * @param string $selector CSS selector.
	 * @return bool|null True or false when the selector was applied. Null when it could not be read.
	 */
	public static function matches( string $html, string $selector ): ?bool {
		$nodes = self::query( $html, $selector );
		if ( null === $nodes ) {
			return null;
		}

		return array() !== $nodes;
	}

	/**
	 * Digest of every matched element's text, in document order.
	 *
	 * Each value is length-prefixed before it is hashed, so a newline inside one
	 * value cannot join two entries. Identical ordered selections still compare equal.
	 * Walking more text than the budget returns null instead of a partial digest.
	 *
	 * @param string $html     Response body.
	 * @param string $selector CSS selector.
	 * @return string|null SHA-256 digest, or null when the selector or the budget could not be completed.
	 */
	public static function text( string $html, string $selector ): ?string {
		$nodes = self::query( $html, $selector );
		if ( null === $nodes ) {
			return null;
		}

		$hash = hash_init( 'sha256' );
		$used = 0;
		foreach ( $nodes as $node ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM property.
			$value  = trim( (string) $node->textContent );
			$length = strlen( $value );
			if ( $length > self::TEXT_BUDGET || $used > self::TEXT_BUDGET - $length ) {
				return null;
			}

			$used += $length;
			hash_update( $hash, pack( 'N', $length ) . $value );
		}

		return hash_final( $hash );
	}

	/**
	 * Elements that match one selector.
	 *
	 * @param string $html     Response body.
	 * @param string $selector CSS selector.
	 * @return array<int, \DOMElement>|null Null when the selector or document could not be read.
	 */
	private static function query( string $html, string $selector ): ?array {
		$groups = self::parse( $selector );
		if ( null === $groups ) {
			return null;
		}

		$document = self::document( $html );
		if ( null === $document ) {
			return null;
		}

		$matched = array();
		foreach ( $groups as $group ) {
			foreach ( self::match_group( $document, $group ) as $node ) {
				$matched[ spl_object_id( $node ) ] = $node;
			}
		}

		$ordered = array();
		foreach ( self::element_descendants( $document ) as $element ) {
			$id = spl_object_id( $element );
			if ( isset( $matched[ $id ] ) ) {
				$ordered[] = $matched[ $id ];
			}
		}

		return $ordered;
	}

	/**
	 * Load HTML without sending network requests or leaking parser warnings.
	 *
	 * @param string $html Response body.
	 * @return \DOMDocument|null
	 */
	private static function document( string $html ): ?\DOMDocument {
		if ( ! class_exists( \DOMDocument::class ) ) {
			return null;
		}

		$previous = libxml_use_internal_errors( true );
		$document = new \DOMDocument();
		$flags    = 0;
		if ( defined( 'LIBXML_NOWARNING' ) ) {
			$flags |= LIBXML_NOWARNING;
		}
		if ( defined( 'LIBXML_NOERROR' ) ) {
			$flags |= LIBXML_NOERROR;
		}
		if ( defined( 'LIBXML_NONET' ) ) {
			$flags |= LIBXML_NONET;
		}

		$loaded = $document->loadHTML( '<?xml encoding="UTF-8">' . $html, $flags );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		if ( ! $loaded ) {
			return null;
		}

		return $document;
	}

	/**
	 * Split a selector into groups of compound steps.
	 *
	 * @param string $selector CSS selector.
	 * @return array<int, array<int, array{combinator: string, compound: array<string, mixed>}>>|null
	 */
	private static function parse( string $selector ): ?array {
		$selector = trim( $selector );
		if ( '' === $selector ) {
			return null;
		}

		$groups = array();
		$length = strlen( $selector );
		$offset = 0;
		while ( $offset < $length ) {
			$group = self::parse_group( $selector, $offset );
			if ( null === $group || array() === $group ) {
				return null;
			}

			$groups[] = $group;
			self::skip_whitespace( $selector, $offset );
			if ( $offset >= $length ) {
				break;
			}

			if ( ',' !== $selector[ $offset ] ) {
				return null;
			}

			++$offset;
			self::skip_whitespace( $selector, $offset );
			if ( $offset >= $length ) {
				return null;
			}
		}

		return array() === $groups ? null : $groups;
	}

	/**
	 * One comma-separated selector.
	 *
	 * @param string $selector Full selector.
	 * @param int    $offset   Byte offset, advanced past this group.
	 * @return array<int, array{combinator: string, compound: array<string, mixed>}>|null
	 */
	private static function parse_group( string $selector, int &$offset ): ?array {
		$steps  = array();
		$length = strlen( $selector );

		while ( $offset < $length ) {
			$whitespace = self::skip_whitespace( $selector, $offset );
			if ( $offset >= $length || ',' === $selector[ $offset ] ) {
				break;
			}

			$combinator = '';
			$current    = $selector[ $offset ];
			if ( '>' === $current || '+' === $current || '~' === $current ) {
				$combinator = $current;
				++$offset;
				self::skip_whitespace( $selector, $offset );
			} elseif ( array() !== $steps ) {
				if ( ! $whitespace ) {
					return null;
				}
				$combinator = ' ';
			}

			if ( array() === $steps && '' !== $combinator ) {
				return null;
			}

			if ( array() !== $steps && '' === $combinator ) {
				return null;
			}

			$compound = self::parse_compound( $selector, $offset );
			if ( null === $compound ) {
				return null;
			}

			$steps[] = array(
				'combinator' => '' === $combinator ? 'self' : $combinator,
				'compound'   => $compound,
			);
		}

		return $steps;
	}

	/**
	 * One compound selector: tag, classes, id, and attributes.
	 *
	 * @param string $selector Full selector.
	 * @param int    $offset   Byte offset, advanced past this compound.
	 * @return array<string, mixed>|null
	 */
	private static function parse_compound( string $selector, int &$offset ): ?array {
		$length     = strlen( $selector );
		$tag        = '*';
		$ids        = array();
		$classes    = array();
		$attributes = array();
		$saw        = false;

		while ( $offset < $length ) {
			$current = $selector[ $offset ];
			if ( '.' === $current ) {
				++$offset;
				$class = self::read_ident( $selector, $offset );
				if ( '' === $class ) {
					return null;
				}
				$classes[] = $class;
				$saw       = true;
				continue;
			}

			if ( '#' === $current ) {
				++$offset;
				$ident = self::read_ident( $selector, $offset );
				if ( '' === $ident ) {
					return null;
				}
				$ids[] = $ident;
				$saw   = true;
				continue;
			}

			if ( '[' === $current ) {
				$attribute = self::parse_attribute( $selector, $offset );
				if ( null === $attribute ) {
					return null;
				}
				$attributes[] = $attribute;
				$saw          = true;
				continue;
			}

			if ( '*' === $current && ! $saw ) {
				++$offset;
				$saw = true;
				continue;
			}

			if ( ':' === $current || '(' === $current ) {
				return null;
			}

			if ( ! $saw && self::is_ident_char( $current ) ) {
				$ident = self::read_ident( $selector, $offset );
				if ( '' === $ident ) {
					return null;
				}
				$tag = strtolower( $ident );
				$saw = true;
				continue;
			}

			break;
		}

		if ( ! $saw ) {
			return null;
		}

		return array(
			'tag'        => $tag,
			'ids'        => $ids,
			'classes'    => $classes,
			'attributes' => $attributes,
		);
	}

	/**
	 * One attribute selector, including its closing bracket.
	 *
	 * @param string $selector Full selector.
	 * @param int    $offset   Byte offset positioned on `[`.
	 * @return array{name: string, operator: string, value: string}|null
	 */
	private static function parse_attribute( string $selector, int &$offset ): ?array {
		++$offset;
		self::skip_whitespace( $selector, $offset );
		$name = self::read_ident( $selector, $offset );
		if ( '' === $name ) {
			return null;
		}

		self::skip_whitespace( $selector, $offset );
		$operator = 'exists';
		$value    = '';
		$length   = strlen( $selector );
		if ( $offset < $length && ']' !== $selector[ $offset ] ) {
			$operator = self::read_operator( $selector, $offset );
			if ( null === $operator ) {
				return null;
			}

			self::skip_whitespace( $selector, $offset );
			$read = self::read_attribute_value( $selector, $offset );
			if ( null === $read ) {
				return null;
			}
			$value = $read;
			self::skip_whitespace( $selector, $offset );
		}

		if ( $offset >= $length || ']' !== $selector[ $offset ] ) {
			return null;
		}

		++$offset;

		return array(
			'name'     => strtolower( $name ),
			'operator' => $operator,
			'value'    => $value,
		);
	}

	/**
	 * Attribute comparison operator.
	 *
	 * @param string $selector Full selector.
	 * @param int    $offset   Byte offset.
	 * @return string|null
	 */
	private static function read_operator( string $selector, int &$offset ): ?string {
		$two = substr( $selector, $offset, 2 );
		if ( in_array( $two, array( '*=', '^=', '$=', '~=', '|=' ), true ) ) {
			$offset += 2;
			return $two;
		}

		if ( isset( $selector[ $offset ] ) && '=' === $selector[ $offset ] ) {
			++$offset;
			return '=';
		}

		return null;
	}

	/**
	 * Quoted or bare attribute value.
	 *
	 * @param string $selector Full selector.
	 * @param int    $offset   Byte offset.
	 * @return string|null
	 */
	private static function read_attribute_value( string $selector, int &$offset ): ?string {
		$length = strlen( $selector );
		if ( $offset >= $length ) {
			return null;
		}

		$quote = $selector[ $offset ];
		if ( '"' === $quote || "'" === $quote ) {
			++$offset;
			$value = '';
			while ( $offset < $length ) {
				$current = $selector[ $offset ];
				++$offset;
				if ( $current === $quote ) {
					return $value;
				}
				if ( '\\' === $current && $offset < $length ) {
					$value .= $selector[ $offset ];
					++$offset;
					continue;
				}
				$value .= $current;
			}

			return null;
		}

		$start = $offset;
		while ( $offset < $length && ! self::is_attribute_value_end( $selector[ $offset ] ) ) {
			++$offset;
		}

		if ( $start === $offset ) {
			return null;
		}

		return substr( $selector, $start, $offset - $start );
	}

	/**
	 * Whether a byte ends a bare attribute value.
	 *
	 * @param string $char One byte.
	 * @return bool
	 */
	private static function is_attribute_value_end( string $char ): bool {
		return '' === trim( $char ) || ']' === $char || '"' === $char || "'" === $char;
	}

	/**
	 * Read one CSS identifier.
	 *
	 * @param string $selector Full selector.
	 * @param int    $offset   Byte offset.
	 * @return string
	 */
	private static function read_ident( string $selector, int &$offset ): string {
		$length = strlen( $selector );
		$start  = $offset;
		while ( $offset < $length && self::is_ident_char( $selector[ $offset ] ) ) {
			++$offset;
		}

		if ( $start === $offset ) {
			return '';
		}

		return substr( $selector, $start, $offset - $start );
	}

	/**
	 * Whether a byte can appear inside an identifier.
	 *
	 * ASCII delimiters stop the identifier. Other bytes, including UTF-8
	 * continuations, stay part of the name.
	 *
	 * @param string $char One byte.
	 * @return bool
	 */
	private static function is_ident_char( string $char ): bool {
		if ( strlen( $char ) < 1 ) {
			return false;
		}

		$byte = ord( $char );
		if ( $byte <= 32 ) {
			return false;
		}

		return ! in_array( $char, array( '.', '#', '[', ']', ',', '>', '+', '~', ':', '(', ')', '\'', '"', '=', '*', '^', '$', '|' ), true );
	}

	/**
	 * Advance past CSS whitespace. A non-breaking space stays an identifier character.
	 *
	 * @param string $selector Full selector.
	 * @param int    $offset   Byte offset.
	 * @return bool True when at least one whitespace byte was skipped.
	 */
	private static function skip_whitespace( string $selector, int &$offset ): bool {
		$length  = strlen( $selector );
		$started = $offset;
		while ( $offset < $length ) {
			if ( ! str_contains( self::CSS_WHITESPACE, $selector[ $offset ] ) ) {
				break;
			}
			++$offset;
		}

		return $offset > $started;
	}

	/**
	 * Elements in one selector group.
	 *
	 * @param \DOMDocument                                                          $document Document.
	 * @param array<int, array{combinator: string, compound: array<string, mixed>}> $steps    Parsed selector steps.
	 * @return array<int, \DOMElement>
	 */
	private static function match_group( \DOMDocument $document, array $steps ): array {
		$first = array_shift( $steps );
		if ( ! is_array( $first ) ) {
			return array();
		}

		$current = array();
		foreach ( self::element_descendants( $document ) as $element ) {
			if ( self::compound_matches( $element, $first['compound'] ) ) {
				$current[] = $element;
			}
		}

		foreach ( $steps as $step ) {
			$combinator = (string) $step['combinator'];
			if ( '~' === $combinator ) {
				$current = self::general_siblings( $current, $step['compound'] );
			} else {
				$next = array();
				foreach ( $current as $element ) {
					foreach ( self::candidates( $element, $combinator ) as $candidate ) {
						if ( self::compound_matches( $candidate, $step['compound'] ) ) {
							$next[ spl_object_id( $candidate ) ] = $candidate;
						}
					}
				}
				$current = array_values( $next );
			}
			if ( array() === $current ) {
				break;
			}
		}

		return $current;
	}

	/**
	 * Elements related to one match by a combinator.
	 *
	 * @param \DOMElement $element    Current match.
	 * @param string      $combinator Combinator byte or word.
	 * @return array<int, \DOMElement>
	 */
	private static function candidates( \DOMElement $element, string $combinator ): array {
		if ( '>' === $combinator ) {
			return self::element_children( $element );
		}

		if ( '+' === $combinator ) {
			$sibling = self::next_element_sibling( $element );
			return $sibling instanceof \DOMElement ? array( $sibling ) : array();
		}

		return self::element_descendants( $element );
	}

	/**
	 * Elements that follow a previous match under the same parent.
	 *
	 * Each parent is walked once. An earlier sibling that matched the previous
	 * step allows the current sibling to be tested.
	 *
	 * @param array<int, \DOMElement> $current  Elements matched by the previous step.
	 * @param array<string, mixed>    $compound Selector for the following sibling.
	 * @return array<int, \DOMElement>
	 */
	private static function general_siblings( array $current, array $compound ): array {
		$left = array();
		foreach ( $current as $element ) {
			$left[ spl_object_id( $element ) ] = true;
		}

		$parents = array();
		foreach ( $current as $element ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM property.
			$parent = $element->parentNode;
			if ( $parent instanceof \DOMNode ) {
				$parents[ spl_object_id( $parent ) ] = $parent;
			}
		}

		$next = array();
		foreach ( $parents as $parent ) {
			$seen = false;
			foreach ( self::element_children( $parent ) as $child ) {
				if ( $seen && self::compound_matches( $child, $compound ) ) {
					$next[ spl_object_id( $child ) ] = $child;
				}
				if ( isset( $left[ spl_object_id( $child ) ] ) ) {
					$seen = true;
				}
			}
		}

		return array_values( $next );
	}

	/**
	 * Whether one element matches a compound selector.
	 *
	 * @param \DOMElement          $element  Element.
	 * @param array<string, mixed> $compound Parsed compound.
	 * @return bool
	 */
	private static function compound_matches( \DOMElement $element, array $compound ): bool {
		$tag = isset( $compound['tag'] ) ? (string) $compound['tag'] : '*';
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM property.
		if ( '*' !== $tag && strtolower( $element->tagName ) !== $tag ) {
			return false;
		}

		$ids = isset( $compound['ids'] ) && is_array( $compound['ids'] ) ? $compound['ids'] : array();
		if ( array() !== $ids ) {
			$element_id = $element->getAttribute( 'id' );
			foreach ( $ids as $id ) {
				if ( ! is_string( $id ) || $element_id !== $id ) {
					return false;
				}
			}
		}

		$classes = isset( $compound['classes'] ) && is_array( $compound['classes'] ) ? $compound['classes'] : array();
		if ( array() !== $classes ) {
			$tokens = self::split_css_tokens( $element->getAttribute( 'class' ) );
			foreach ( $classes as $class ) {
				if ( ! is_string( $class ) || ! in_array( $class, $tokens, true ) ) {
					return false;
				}
			}
		}

		$attributes = isset( $compound['attributes'] ) && is_array( $compound['attributes'] ) ? $compound['attributes'] : array();
		foreach ( $attributes as $attribute ) {
			if ( ! is_array( $attribute ) || ! self::attribute_matches( $element, $attribute ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether one attribute selector matches.
	 *
	 * @param \DOMElement          $element   Element.
	 * @param array<string, mixed> $attribute Parsed attribute.
	 * @return bool
	 */
	private static function attribute_matches( \DOMElement $element, array $attribute ): bool {
		$name = isset( $attribute['name'] ) ? (string) $attribute['name'] : '';
		if ( '' === $name ) {
			return false;
		}

		$operator = isset( $attribute['operator'] ) ? (string) $attribute['operator'] : 'exists';
		if ( 'exists' === $operator ) {
			return $element->hasAttribute( $name );
		}

		if ( ! $element->hasAttribute( $name ) ) {
			return false;
		}

		$actual   = $element->getAttribute( $name );
		$expected = isset( $attribute['value'] ) ? (string) $attribute['value'] : '';

		switch ( $operator ) {
			case '=':
				return self::attribute_values_equal( $name, $actual, $expected );
			case '*=':
				return '' !== $expected && str_contains( $actual, $expected );
			case '^=':
				return '' !== $expected && str_starts_with( $actual, $expected );
			case '$=':
				return '' !== $expected && str_ends_with( $actual, $expected );
			case '~=':
				$words = self::split_css_tokens( $actual );
				return '' !== $expected && in_array( $expected, $words, true );
			case '|=':
				return $actual === $expected || str_starts_with( $actual, $expected . '-' );
			default:
				return false;
		}
	}

	/**
	 * Whether two attribute values are equal for this attribute name.
	 *
	 * ASCII case-folding applies only to attributes HTML specifies as case-insensitive.
	 * Other attributes, including data-* values, stay case-sensitive.
	 *
	 * @param string $name     Attribute name.
	 * @param string $actual   Value on the element.
	 * @param string $expected Value in the selector.
	 * @return bool
	 */
	private static function attribute_values_equal( string $name, string $actual, string $expected ): bool {
		if ( ! in_array( strtolower( $name ), self::ASCII_CASE_INSENSITIVE_ATTRIBUTES, true ) ) {
			return $actual === $expected;
		}

		return self::ascii_lower( $actual ) === self::ascii_lower( $expected );
	}

	/**
	 * Lower ASCII letters and leave every other byte unchanged.
	 *
	 * @param string $value Attribute value.
	 * @return string
	 */
	private static function ascii_lower( string $value ): string {
		return strtr( $value, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz' );
	}

	/**
	 * Split a class or attribute value on CSS whitespace only.
	 *
	 * A vertical tab stays inside a token.
	 *
	 * @param string $value Raw attribute value.
	 * @return array<int, string>
	 */
	private static function split_css_tokens( string $value ): array {
		$trimmed = trim( $value, self::CSS_WHITESPACE );
		if ( '' === $trimmed ) {
			return array();
		}

		$pattern = '/[' . preg_quote( self::CSS_WHITESPACE, '/' ) . ']+/';
		$parts   = preg_split( $pattern, $trimmed );

		return is_array( $parts ) ? $parts : array();
	}

	/**
	 * Element children, excluding text nodes.
	 *
	 * @param \DOMNode $node Parent.
	 * @return array<int, \DOMElement>
	 */
	private static function element_children( \DOMNode $node ): array {
		$children = array();
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM property.
		foreach ( $node->childNodes as $child ) {
			if ( $child instanceof \DOMElement ) {
				$children[] = $child;
			}
		}

		return $children;
	}

	/**
	 * Descendant elements in document order.
	 *
	 * @param \DOMNode $node Ancestor.
	 * @return array<int, \DOMElement>
	 */
	private static function element_descendants( \DOMNode $node ): array {
		$found = array();
		$stack = array_reverse( self::element_children( $node ) );
		while ( array() !== $stack ) {
			$current = array_pop( $stack );
			if ( ! $current instanceof \DOMElement ) {
				continue;
			}

			$found[] = $current;
			$kids    = self::element_children( $current );
			for ( $index = count( $kids ) - 1; $index >= 0; $index-- ) {
				$stack[] = $kids[ $index ];
			}
		}

		return $found;
	}

	/**
	 * The next element sibling.
	 *
	 * @param \DOMElement $element Element.
	 * @return \DOMElement|null
	 */
	private static function next_element_sibling( \DOMElement $element ): ?\DOMElement {
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM property.
		$sibling = $element->nextSibling;
		while ( $sibling instanceof \DOMNode ) {
			if ( $sibling instanceof \DOMElement ) {
				return $sibling;
			}
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM property.
			$sibling = $sibling->nextSibling;
		}

		return null;
	}
}
