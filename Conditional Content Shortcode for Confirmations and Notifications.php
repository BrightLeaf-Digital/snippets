<?php
/**
 * Conditional Content Shortcode for Confirmations and Notifications
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Show text only when the conditions you write match, in confirmations, notifications and
 * pages. Conditions can use AND, OR, NOT, brackets, and compare merge tags with "is",
 * "contains", "greater than" and more, with "else if" and "else" branches.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * USAGE:
 * Wrap the text in a block:
 *
 *     [bld_if test="{Total:5} > 100 and ({Country:3} is 'Israel' or {Plan:7} contains Gold)"]
 *     Thanks for your order! Shipping is free.
 *     [bld_elseif test="{Total:5} > 50"]
 *     Add a little more for free shipping.
 *     [bld_else]
 *     Shipping is calculated at checkout.
 *     [/bld_if]
 *
 * - Operands are merge tags, numbers, or text. Put text with spaces in quotes.
 * - Joining words: and, or, not (also &&, || and !), and brackets for grouping.
 * - Comparisons: is, is not, =, !=, >, >=, <, <=, contains, does not contain, starts with,
 *   ends with, in, not in (a comma list: {Plan:7} in 'Gold, Silver'), is empty, is not empty.
 * - A merge tag on its own is true when the field has a value.
 * - Blocks can be nested inside each other.
 *
 * FEATURES:
 * - Each merge tag is read on its own before the condition is checked, so a visitor's answer can
 *   never change the condition itself.
 * - No eval: conditions are read by a small parser.
 * - Numbers compare as numbers (currency symbols and separators are read the way Gravity Forms
 *   reads them); text compares without regard to case.
 * - Works wherever Gravity Forms fills in merge tags, including GravityView custom content, and
 *   in post and page content, where non-entry merge tags such as {user:display_name} work.
 *
 * FILTERS:
 * - `bld_if_operators` ( array $operators ): add comparisons. Keys are single words, values are
 *   callables that take the left and right text and return true or false.
 *
 * NOTES:
 * - A condition that cannot be read counts as false, so its text is not shown.
 * - In a widget or other place where only the shortcode runs, blocks of the same name cannot be
 *   nested; that is a limit of WordPress shortcodes.
 */

add_action(
	'init',
	static function () {
		add_filter( 'gform_pre_replace_merge_tags', 'bld_if_gf_text', 1, 7 );
		add_filter( 'the_content', 'bld_if_post_content', 8 );
		add_shortcode( 'bld_if', 'bld_if_shortcode' );
		foreach ( [ 'bld_elseif', 'bld_else' ] as $tag ) {
			add_shortcode( $tag, '__return_empty_string' );
		}
	}
);

/** Gravity Forms texts: blocks are decided before Gravity Forms fills in merge tags. */
function bld_if_gf_text( $text, $form = false, $entry = false, $url_encode = false, $esc_html = false, $nl2br = false, $format = 'html' ) {
	if ( ! is_string( $text ) || false === stripos( $text, '[bld_if' ) ) {
		return $text;
	}
	$read = static function ( $tag ) use ( $form, $entry ) {
		return class_exists( 'GFCommon' ) ? (string) GFCommon::replace_variables( $tag, is_array( $form ) ? $form : [], is_array( $entry ) ? $entry : false, false, false, false, 'text' ) : '';
	};
	return bld_if_render( $text, $read );
}

/** Post and page content: merge tags that do not need an entry. */
function bld_if_post_content( $content ) {
	if ( ! is_string( $content ) || false === stripos( $content, '[bld_if' ) ) {
		return $content;
	}
	return bld_if_render( $content, 'bld_if_read_prepopulate' );
}

/** Shortcode-only places (no nesting of the same block). */
function bld_if_shortcode( $atts, $content = '' ) {
	$test = is_array( $atts ) ? (string) ( $atts['test'] ?? '' ) : '';
	return do_shortcode( bld_if_render( '[bld_if test="' . str_replace( '"', '&quot;', $test ) . '"]' . (string) $content . '[/bld_if]', 'bld_if_read_prepopulate' ) );
}

/** Reads a merge tag that does not need an entry. */
function bld_if_read_prepopulate( $tag ) {
	return class_exists( 'GFCommon' ) ? (string) GFCommon::replace_variables_prepopulate( $tag ) : '';
}

/**
 * Replaces every block in a text with the branch whose condition matches.
 *
 * @param string   $text Text.
 * @param callable $read Reads one merge tag to its text.
 * @return string
 */
function bld_if_render( $text, $read ) {
	$tag = '/\[bld_(?:else)?if\s+test\s*=\s*(?:&quot;(.*?)&quot;|"([^"]*)"|\'([^\']*)\')\s*\]|\[bld_else\s*\]|\[\/bld_if\s*\]/i';
	if ( ! preg_match_all( $tag, $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
		return $text;
	}
	$out   = '';
	$pos   = 0;
	$stack = [];
	foreach ( $m as $hit ) {
		$raw   = $hit[0][0];
		$at    = $hit[0][1];
		$lower = strtolower( substr( $raw, 0, 10 ) );
		$test  = '';
		foreach ( [ 1, 2, 3 ] as $g ) {
			if ( isset( $hit[ $g ] ) && -1 !== $hit[ $g ][1] ) {
				$test = $hit[ $g ][0];
			}
		}
		$chunk = substr( $text, $pos, $at - $pos );
		$pos   = $at + strlen( $raw );
		if ( $stack ) {
			$stack[ count( $stack ) - 1 ]['branches'][ count( $stack[ count( $stack ) - 1 ]['branches'] ) - 1 ]['text'] .= $chunk;
		} else {
			$out .= $chunk;
		}
		if ( 0 === strpos( $lower, '[bld_if' ) ) {
			if ( count( $stack ) >= 10 ) {
				return $text;
			}
			$stack[] = [ 'branches' => [ [ 'test' => $test, 'text' => '' ] ] ];
		} elseif ( 0 === strpos( $lower, '[bld_else' ) && $stack ) {
			$stack[ count( $stack ) - 1 ]['branches'][] = [ 'test' => 0 === strpos( $lower, '[bld_elsei' ) ? $test : null, 'text' => '' ];
		} elseif ( 0 === strpos( $lower, '[/bld_if' ) && $stack ) {
			$block  = array_pop( $stack );
			$chosen = '';
			foreach ( $block['branches'] as $branch ) {
				if ( null === $branch['test'] || bld_if_test( $branch['test'], $read ) ) {
					$chosen = $branch['text'];
					break;
				}
			}
			if ( $stack ) {
				$stack[ count( $stack ) - 1 ]['branches'][ count( $stack[ count( $stack ) - 1 ]['branches'] ) - 1 ]['text'] .= $chosen;
			} else {
				$out .= $chosen;
			}
		} else {
			return $text;
		}
	}
	// An unclosed block leaves the text as written.
	return $stack ? $text : $out . substr( $text, $pos );
}

/** The comparisons: name => callable( $left, $right ). */
function bld_if_operators() {
	// A number, or a money amount such as "$1,250.00", read the way Gravity Forms reads it; text is null.
	$num = static function ( $v ) {
		$v = trim( (string) $v );
		if ( is_numeric( $v ) ) {
			return (float) $v;
		}
		if ( '' === $v || ! preg_match( '/\d/', $v ) || preg_match( '/\pL/u', $v ) || ! class_exists( 'GFCommon' ) ) {
			return null;
		}
		$n = GFCommon::to_number( $v );
		return is_numeric( $n ) ? (float) $n : null;
	};
	$cmp = static function ( $a, $b ) use ( $num ) {
		$x = $num( $a );
		$y = $num( $b );
		return ( null !== $x && null !== $y ) ? $x <=> $y : strnatcasecmp( mb_strtolower( trim( $a ) ), mb_strtolower( trim( $b ) ) );
	};
	$list = static fn( $b ) => array_map( static fn( $v ) => mb_strtolower( trim( $v ) ), explode( ',', $b ) );
	$ops  = [
		'is'          => static fn( $a, $b ) => 0 === $cmp( $a, $b ),
		'isnot'       => static fn( $a, $b ) => 0 !== $cmp( $a, $b ),
		'>'           => static fn( $a, $b ) => $cmp( $a, $b ) > 0,
		'>='          => static fn( $a, $b ) => $cmp( $a, $b ) >= 0,
		'<'           => static fn( $a, $b ) => $cmp( $a, $b ) < 0,
		'<='          => static fn( $a, $b ) => $cmp( $a, $b ) <= 0,
		'contains'    => static fn( $a, $b ) => '' !== $b && false !== mb_stripos( $a, $b ),
		'notcontains' => static fn( $a, $b ) => '' === $b || false === mb_stripos( $a, $b ),
		'startswith'  => static fn( $a, $b ) => 0 === mb_stripos( $a, $b ),
		'endswith'    => static fn( $a, $b ) => '' === $b || mb_strtolower( mb_substr( $a, -mb_strlen( $b ) ) ) === mb_strtolower( $b ),
		'in'          => static fn( $a, $b ) => in_array( mb_strtolower( trim( $a ) ), $list( $b ), true ),
		'notin'       => static fn( $a, $b ) => ! in_array( mb_strtolower( trim( $a ) ), $list( $b ), true ),
	];
	$extra = apply_filters( 'bld_if_operators', [] );
	foreach ( is_array( $extra ) ? $extra : [] as $name => $fn ) {
		if ( is_callable( $fn ) && preg_match( '/^[a-z_]+$/', (string) $name ) && ! isset( $ops[ $name ] ) ) {
			$ops[ $name ] = $fn;
		}
	}
	return $ops;
}

/**
 * Splits a condition into tokens: [ type, value ] with types tag, text, op, word, (, ).
 *
 * @param string $s Condition.
 * @return array[]|null Null when it cannot be read.
 */
function bld_if_tokens( $s ) {
	$s = html_entity_decode( $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$s = str_replace( [ "\u{2018}", "\u{2019}", "\u{201C}", "\u{201D}", "\u{00A0}" ], [ "'", "'", '"', '"', ' ' ], $s );
	if ( strlen( $s ) > 2000 ) {
		return null;
	}
	$out = [];
	$len = strlen( $s );
	for ( $i = 0; $i < $len; ) {
		$c = $s[ $i ];
		if ( ctype_space( $c ) ) {
			++$i;
		} elseif ( '{' === $c ) {
			$end = strpos( $s, '}', $i );
			if ( false === $end ) {
				return null;
			}
			$out[] = [ 'tag', substr( $s, $i, $end - $i + 1 ) ];
			$i     = $end + 1;
		} elseif ( '"' === $c || "'" === $c ) {
			$end = strpos( $s, $c, $i + 1 );
			if ( false === $end ) {
				return null;
			}
			$out[] = [ 'text', substr( $s, $i + 1, $end - $i - 1 ) ];
			$i     = $end + 1;
		} elseif ( '(' === $c || ')' === $c ) {
			$out[] = [ $c, $c ];
			++$i;
		} elseif ( preg_match( '/\G(>=|<=|!=|<>|==|&&|\|\||=|>|<|!)/', $s, $m, 0, $i ) ) {
			$out[] = [ 'op', $m[1] ];
			$i    += strlen( $m[1] );
		} elseif ( preg_match( '/\G[^\s(){}"\'<>=!&|]+/', $s, $m, 0, $i ) ) {
			$out[] = [ 'word', $m[0] ];
			$i    += strlen( $m[0] );
		} else {
			return null;
		}
	}
	return $out;
}

/** Whether a condition is true. Unreadable conditions are false. */
function bld_if_test( $condition, $read ) {
	$tokens = bld_if_tokens( (string) $condition );
	if ( ! $tokens ) {
		return false;
	}
	$p = [ 't' => $tokens, 'i' => 0, 'read' => $read, 'ops' => bld_if_operators(), 'ok' => true, 'depth' => 0 ];
	$v = bld_if_or( $p );
	return $p['ok'] && $p['i'] === count( $tokens ) && $v;
}

/** The next token's lower-case word, or ''. */
function bld_if_peek( &$p, $ahead = 0 ) {
	$t = $p['t'][ $p['i'] + $ahead ] ?? null;
	return ( $t && in_array( $t[0], [ 'word', 'op' ], true ) ) ? strtolower( $t[1] ) : '';
}

/** Conditions joined by "or". */
function bld_if_or( &$p ) {
	$v = bld_if_and( $p );
	while ( in_array( bld_if_peek( $p ), [ 'or', '||' ], true ) ) {
		++$p['i'];
		$r = bld_if_and( $p );
		$v = $v || $r;
	}
	return $v;
}

/** Conditions joined by "and". */
function bld_if_and( &$p ) {
	$v = bld_if_not( $p );
	while ( in_array( bld_if_peek( $p ), [ 'and', '&&' ], true ) ) {
		++$p['i'];
		$r = bld_if_not( $p );
		$v = $v && $r;
	}
	return $v;
}

/** "not", a bracketed group, or a comparison. */
function bld_if_not( &$p ) {
	if ( in_array( bld_if_peek( $p ), [ 'not', '!' ], true ) ) {
		++$p['i'];
		return ! bld_if_not( $p );
	}
	$t = $p['t'][ $p['i'] ] ?? null;
	if ( $t && '(' === $t[0] ) {
		if ( ++$p['depth'] > 20 ) {
			$p['ok'] = false;
			return false;
		}
		++$p['i'];
		$v = bld_if_or( $p );
		if ( ')' !== ( $p['t'][ $p['i'] ][0] ?? '' ) ) {
			$p['ok'] = false;
			return false;
		}
		++$p['i'];
		--$p['depth'];
		return $v;
	}
	return bld_if_compare( $p );
}

/** One operand's text, or null at a place where an operand cannot be. */
function bld_if_operand( &$p ) {
	$t = $p['t'][ $p['i'] ] ?? null;
	if ( ! $t || ! in_array( $t[0], [ 'tag', 'text', 'word' ], true ) || ( 'word' === $t[0] && in_array( strtolower( $t[1] ), [ 'and', 'or', 'not' ], true ) ) ) {
		$p['ok'] = false;
		return null;
	}
	++$p['i'];
	return 'tag' === $t[0] ? (string) call_user_func( $p['read'], $t[1] ) : (string) $t[1];
}

/** "a op b", "a is empty", or a lone operand. */
function bld_if_compare( &$p ) {
	$left = bld_if_operand( $p );
	if ( null === $left ) {
		return false;
	}
	$w = bld_if_peek( $p );
	$n = bld_if_peek( $p, 1 );
	$m = bld_if_peek( $p, 2 );
	$map = [ '=' => 'is', '==' => 'is', '!=' => 'isnot', '<>' => 'isnot' ];
	if ( 'is' === $w && 'empty' === $n ) {
		$p['i'] += 2;
		return '' === trim( $left );
	}
	if ( 'is' === $w && 'not' === $n && 'empty' === $m ) {
		$p['i'] += 3;
		return '' !== trim( $left );
	}
	if ( 'is' === $w && 'not' === $n ) {
		$op = 'isnot';
		$p['i'] += 2;
	} elseif ( 'does' === $w && 'not' === $n && 'contain' === $m ) {
		$op = 'notcontains';
		$p['i'] += 3;
	} elseif ( in_array( $w, [ 'starts', 'ends' ], true ) && 'with' === $n ) {
		$op = $w . 'with';
		$p['i'] += 2;
	} elseif ( 'not' === $w && in_array( $n, [ 'in', 'contains' ], true ) ) {
		$op = 'not' . $n;
		$p['i'] += 2;
	} elseif ( isset( $map[ $w ] ) || ( '' !== $w && isset( $p['ops'][ $w ] ) && ! in_array( $w, [ 'and', 'or', 'not', '&&', '||', '!' ], true ) ) ) {
		$op = $map[ $w ] ?? $w;
		++$p['i'];
	} else {
		// A lone operand: true when it has a value.
		return '' !== trim( $left );
	}
	$right = bld_if_operand( $p );
	if ( null === $right ) {
		return false;
	}
	return (bool) call_user_func( $p['ops'][ $op ], $left, $right );
}
