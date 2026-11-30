<?php
/**
 * Block-aware diffs.
 *
 * @package revisions-digest
 */

declare( strict_types=1 );

namespace RevisionsDigest;

use Text_Diff;
use WP_Block_Type_Registry;
use WP_HTML_Tag_Processor;
use WP_Text_Diff_Renderer_Table;

/**
 * Compares two revisions block by block instead of line by line.
 *
 * Both sides are parsed with parse_blocks() and flattened, so nested blocks
 * are compared at every depth. Identical blocks are paired in order first,
 * then the blocks left between those anchors are paired by type and text
 * similarity. Text changes are diffed without delimiters or wrapper markup,
 * attribute changes are described in words, and blocks with no partner are
 * reported as added, removed or moved.
 *
 * @since 1.1.0
 */
final class Block_Diff {

	/**
	 * Default cap on the blocks each side may have left to pair after the
	 * unchanged blocks at the start and end are set aside.
	 *
	 * @since 1.1.0
	 */
	const DEFAULT_MAX_BLOCKS = 300;

	/**
	 * Lowest word overlap for two blocks of the same type to count as one edited block.
	 *
	 * @since 1.1.0
	 */
	const SIMILARITY_THRESHOLD = 0.3;

	/**
	 * Longest attribute value shown in a description, in characters.
	 *
	 * @since 1.1.0
	 */
	const MAX_VALUE_LENGTH = 80;

	/**
	 * Attributes whose changes are left out because they only follow another change.
	 *
	 * The attachment ID changes with the image source, which is reported instead.
	 *
	 * @since 1.1.0
	 *
	 * @var string[]
	 */
	const IGNORED_ATTRIBUTES = [ 'id', 'mediaId' ];

	/**
	 * Whether block diffs are on for a post.
	 *
	 * @since 1.1.0
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_enabled( int $post_id ): bool {
		/**
		 * Filters whether a post's content changes are shown as a block diff.
		 *
		 * Return false to show the line diff of the raw post content, as
		 * before 1.1.0. Content without blocks always uses the line diff.
		 *
		 * @since 1.1.0
		 *
		 * @param bool $enabled Whether to use the block diff. Default true.
		 * @param int  $post_id Post ID.
		 */
		return (bool) apply_filters( 'revisions_digest_block_diffs', true, $post_id );
	}

	/**
	 * Render the block diff of two versions of post content as table rows.
	 *
	 * @since 1.1.0
	 *
	 * @param string $before Earlier post content.
	 * @param string $after  Later post content.
	 * @return string|null Table rows for a `table.diff`, an empty string when no
	 *                     block changed, or null when the block diff does not
	 *                     apply and the line diff should be used.
	 */
	public static function render( string $before, string $after ): ?string {
		$result = self::build( $before, $after );

		return null === $result ? null : $result['rendered'];
	}

	/**
	 * Render the block diff and keep the text diffs behind it.
	 *
	 * The text diffs let callers count the lines shown, so line counts agree
	 * with the rendered rows.
	 *
	 * @since 1.1.0
	 *
	 * @param string $before Earlier post content.
	 * @param string $after  Later post content.
	 * @return array{rendered: string, text_diffs: list<Text_Diff>}|null The rows (see
	 *         {@see Block_Diff::render()}) and the text diff of each changed block,
	 *         or null when the block diff does not apply.
	 */
	public static function build( string $before, string $after ): ?array {
		$changes = self::compare( $before, $after );

		if ( null === $changes ) {
			return null;
		}

		$renderer = new WP_Text_Diff_Renderer_Table(
			[
				'show_split_view'        => false,
				'leading_context_lines'  => 1,
				'trailing_context_lines' => 1,
			]
		);

		$rendered   = '';
		$text_diffs = [];
		foreach ( $changes as $change ) {
			$text_diff = null;

			// A moved block shows its first line as context, not as a change.
			if ( 'moved' !== $change['type'] && $change['before'] !== $change['after'] ) {
				$text_diff    = new Text_Diff( $change['before'], $change['after'] );
				$text_diffs[] = $text_diff;
			}

			$rendered .= self::render_change( $change, $renderer, $text_diff );
		}

		return compact( 'rendered', 'text_diffs' );
	}

	/**
	 * Compare two versions of post content block by block.
	 *
	 * @since 1.1.0
	 *
	 * @param string $before Earlier post content.
	 * @param string $after  Later post content.
	 * @return array[]|null {
	 *     The changed blocks in document order, or null when neither side has
	 *     blocks or there are too many to pair.
	 *
	 *     @type array ...$0 {
	 *         @type string   $type   One of 'modified', 'added', 'removed' or 'moved'.
	 *         @type string   $label  The block's title, with its parents' titles when nested.
	 *         @type string[] $notes  Attribute changes, described in words.
	 *         @type string[] $before Text lines before the change.
	 *         @type string[] $after  Text lines after the change.
	 *     }
	 * }
	 * @phpstan-return list<array{type: string, label: string, notes: list<string>, before: list<string>, after: list<string>}>|null
	 */
	public static function compare( string $before, string $after ): ?array {
		if ( ! function_exists( 'parse_blocks' ) || ( ! has_blocks( $before ) && ! has_blocks( $after ) ) ) {
			return null;
		}

		if ( ! class_exists( 'Text_Diff', false ) ) {
			require_once ABSPATH . WPINC . '/wp-diff.php';
		}

		$left  = self::flatten( parse_blocks( normalize_whitespace( $before ) ) );
		$right = self::flatten( parse_blocks( normalize_whitespace( $after ) ) );

		$pairs = self::pair( $left, $right );
		if ( null === $pairs ) {
			return null;
		}

		return self::collect_changes( $left, $right, $pairs );
	}

	/**
	 * Flatten a block tree into a list in document order.
	 *
	 * @since 1.1.0
	 *
	 * @param array[] $blocks       Parsed blocks.
	 * @param int     $parent_index Index of the parent entry, or -1 at the top level.
	 * @param array[] $entries      Entries collected so far.
	 * @return array[] Entries with name, label, attrs, lines, hash and parent.
	 * @phpstan-param array<mixed> $blocks
	 * @phpstan-param list<array{name: string, label: string, attrs: array<string, string>, lines: list<string>, hash: string, words: array<string, true>, parent: int}> $entries
	 * @phpstan-return list<array{name: string, label: string, attrs: array<string, string>, lines: list<string>, hash: string, words: array<string, true>, parent: int}>
	 */
	private static function flatten( array $blocks, int $parent_index = -1, array $entries = [] ): array {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			$name = isset( $block['blockName'] ) && is_string( $block['blockName'] ) ? $block['blockName'] : '';
			$html = self::get_own_html( $block );

			// Whitespace between blocks parses as an empty classic block.
			if ( '' === $name && '' === trim( $html ) ) {
				continue;
			}

			$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? self::flatten_attributes( $block['attrs'] ) : [];

			// Hash the flattened, stringified attributes in key order, so that
			// key order and 3 vs "3" do not count as a change, the same as
			// when the notes are written.
			ksort( $attrs );
			$hash  = md5( $name . "\0" . (string) wp_json_encode( $attrs ) . "\0" . trim( $html ) );
			$attrs = array_merge( $attrs, self::get_markup_attributes( $html ) );
			$lines = self::get_lines( $name, $html );
			$label = self::get_block_title( $name );

			if ( $parent_index >= 0 ) {
				$label = sprintf(
					/* translators: Label of a nested block. 1: Parent block label, eg. "Columns". 2: Block name, eg. "Paragraph". Swap them or change the separator for RTL languages. */
					_x( '%1$s › %2$s', 'nested block label', 'revisions-digest' ),
					$entries[ $parent_index ]['label'],
					$label
				);
			}

			$entries[] = [
				'name'   => $name,
				'label'  => $label,
				'attrs'  => $attrs,
				'lines'  => $lines,
				'hash'   => $hash,
				'words'  => self::get_words( $lines ),
				'parent' => $parent_index,
			];

			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$entries = self::flatten( $block['innerBlocks'], count( $entries ) - 1, $entries );
			}
		}

		return $entries;
	}

	/**
	 * Get a block's own markup, leaving out its inner blocks.
	 *
	 * @since 1.1.0
	 *
	 * @param array $block Parsed block.
	 * @return string
	 * @phpstan-param array<mixed> $block
	 */
	private static function get_own_html( array $block ): string {
		if ( ! isset( $block['innerContent'] ) || ! is_array( $block['innerContent'] ) ) {
			return isset( $block['innerHTML'] ) && is_string( $block['innerHTML'] ) ? $block['innerHTML'] : '';
		}

		$html = '';
		foreach ( $block['innerContent'] as $chunk ) {
			if ( is_string( $chunk ) ) {
				$html .= $chunk;
			}
		}

		return $html;
	}

	/**
	 * Get the lines of a block to diff.
	 *
	 * Classic content and Custom HTML blocks keep their markup, as in the line
	 * diff. Other blocks are reduced to their visible text.
	 *
	 * @since 1.1.0
	 *
	 * @param string $name Block name, or an empty string for classic content.
	 * @param string $html The block's own markup.
	 * @return string[]
	 * @phpstan-return list<string>
	 */
	private static function get_lines( string $name, string $html ): array {
		if ( '' !== $name && 'core/html' !== $name ) {
			// End a line at each break and block-level closing tag.
			$html = (string) preg_replace( '#<br\s*/?>#i', "\n", $html );
			$html = (string) preg_replace( '#</(?:p|div|li|h[1-6]|blockquote|figcaption|pre|tr|th|td|dt|dd|cite|summary)>#i', "$0\n", $html );
			$html = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}

		$lines = [];
		foreach ( explode( "\n", $html ) as $line ) {
			$line = trim( (string) preg_replace( '/[ \t]+/', ' ', $line ) );
			if ( '' !== $line ) {
				$lines[] = $line;
			}
		}

		return $lines;
	}

	/**
	 * Get the lowercase words in a block's text, for similarity scoring.
	 *
	 * @since 1.1.0
	 *
	 * @param string[] $lines Text lines.
	 * @return array<string, true>
	 */
	private static function get_words( array $lines ): array {
		$words = preg_split( '/[^\p{L}\p{N}]+/u', strtolower( implode( ' ', $lines ) ), -1, PREG_SPLIT_NO_EMPTY );

		return is_array( $words ) ? array_fill_keys( $words, true ) : [];
	}

	/**
	 * Flatten nested attributes to dotted paths with string values.
	 *
	 * @since 1.1.0
	 *
	 * @param array  $attrs  Block attributes.
	 * @param string $prefix Path of the parent attribute.
	 * @return array<string, string>
	 * @phpstan-param array<mixed> $attrs
	 */
	private static function flatten_attributes( array $attrs, string $prefix = '' ): array {
		$flat = [];

		foreach ( $attrs as $key => $value ) {
			$path = '' === $prefix ? (string) $key : $prefix . '.' . $key;

			// Associative arrays, such as style, are compared key by key.
			if ( is_array( $value ) && ! empty( $value ) && array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) {
				$flat = array_merge( $flat, self::flatten_attributes( $value, $path ) );
				continue;
			}

			if ( is_bool( $value ) ) {
				$flat[ $path ] = $value ? 'true' : 'false';
			} elseif ( is_scalar( $value ) ) {
				$flat[ $path ] = (string) $value;
			} else {
				$flat[ $path ] = (string) wp_json_encode( $value );
			}
		}

		return $flat;
	}

	/**
	 * Read sources, links and alternative text from a block's markup.
	 *
	 * Blocks such as Image keep these in their HTML rather than in their
	 * attributes, so they are compared like attributes.
	 *
	 * @since 1.1.0
	 *
	 * @param string $html The block's own markup.
	 * @return array<string, string> Values keyed '@src', '@href' and '@alt'.
	 */
	private static function get_markup_attributes( string $html ): array {
		if ( ! class_exists( 'WP_HTML_Tag_Processor' ) || false === strpos( $html, '<' ) ) {
			return [];
		}

		$found     = [];
		$processor = new WP_HTML_Tag_Processor( $html );

		while ( $processor->next_tag() ) {
			$tag = $processor->get_tag();

			foreach ( [ 'src', 'href', 'alt' ] as $attribute ) {
				if ( 'alt' === $attribute && 'IMG' !== $tag ) {
					continue;
				}

				$value = $processor->get_attribute( $attribute );
				if ( is_string( $value ) && '' !== $value ) {
					$found[ '@' . $attribute ][] = $value;
				}
			}
		}

		return array_map(
			static function ( array $values ): string {
				return implode( ', ', array_unique( $values ) );
			},
			$found
		);
	}

	/**
	 * Get a block's display title.
	 *
	 * @since 1.1.0
	 *
	 * @param string $name Block name, or an empty string for classic content.
	 * @return string
	 */
	private static function get_block_title( string $name ): string {
		if ( '' === $name ) {
			return __( 'Classic content', 'revisions-digest' );
		}

		$type = WP_Block_Type_Registry::get_instance()->get_registered( $name );
		if ( $type && '' !== $type->title ) {
			return $type->title;
		}

		// Unregistered blocks: "my-plugin/call-to-action" becomes "Call to action".
		$slug = substr( $name, (int) strrpos( $name, '/' ) + ( false === strpos( $name, '/' ) ? 0 : 1 ) );

		return ucfirst( str_replace( [ '-', '_' ], ' ', $slug ) );
	}

	/**
	 * Pair the blocks of the two sides.
	 *
	 * @since 1.1.0
	 *
	 * @param array[] $left  Earlier entries.
	 * @param array[] $right Later entries.
	 * @return array{same: array<int, int>, moved: array<int, int>, edited: array<int, int>, shifted: array<int, int>}|null
	 *         Maps of left index to right index, or null when there are too many blocks to pair.
	 *         `shifted` holds blocks edited and moved at once.
	 * @phpstan-param list<array{name: string, label: string, attrs: array<string, string>, lines: list<string>, hash: string, words: array<string, true>, parent: int}> $left
	 * @phpstan-param list<array{name: string, label: string, attrs: array<string, string>, lines: list<string>, hash: string, words: array<string, true>, parent: int}> $right
	 */
	private static function pair( array $left, array $right ): ?array {
		$left_count  = count( $left );
		$right_count = count( $right );
		$same        = [];

		// Unchanged blocks at the start and end are paired without the table.
		$start = 0;
		while ( $start < $left_count && $start < $right_count && $left[ $start ]['hash'] === $right[ $start ]['hash'] ) {
			$same[ $start ] = $start;
			++$start;
		}

		$left_end  = $left_count - 1;
		$right_end = $right_count - 1;
		while ( $left_end >= $start && $right_end >= $start && $left[ $left_end ]['hash'] === $right[ $right_end ]['hash'] ) {
			$same[ $left_end ] = $right_end;
			--$left_end;
			--$right_end;
		}

		$rows = $left_end - $start + 1;
		$cols = $right_end - $start + 1;

		/**
		 * Filters how many blocks each side may have left to pair in a block diff.
		 *
		 * Unchanged blocks at the start and end of the content do not count.
		 * Above the cap the line diff is used, which keeps long posts cheap.
		 *
		 * @since 1.1.0
		 *
		 * @param int $max_blocks Maximum blocks per side. Default 300.
		 */
		$max = apply_filters( 'revisions_digest_block_diff_max_blocks', self::DEFAULT_MAX_BLOCKS );
		$max = is_numeric( $max ) ? (int) $max : self::DEFAULT_MAX_BLOCKS;
		if ( $rows > $max || $cols > $max ) {
			return null;
		}

		// Longest common subsequence of identical blocks in the middle.
		$row   = array_fill( 0, max( 0, $cols ) + 1, 0 );
		$table = [];
		for ( $i = 0; $i <= $rows; $i++ ) {
			$table[ $i ] = $row;
		}
		for ( $i = $rows - 1; $i >= 0; $i-- ) {
			for ( $j = $cols - 1; $j >= 0; $j-- ) {
				$table[ $i ][ $j ] = $left[ $start + $i ]['hash'] === $right[ $start + $j ]['hash']
					? $table[ $i + 1 ][ $j + 1 ] + 1
					: max( $table[ $i + 1 ][ $j ], $table[ $i ][ $j + 1 ] );
			}
		}

		// Gaps between the paired blocks, as [ left indexes, right indexes ].
		$gaps = [];
		$gap  = [ [], [] ];
		$i    = 0;
		$j    = 0;
		while ( $i < $rows || $j < $cols ) {
			if ( $i < $rows && $j < $cols && $left[ $start + $i ]['hash'] === $right[ $start + $j ]['hash'] ) {
				$same[ $start + $i ] = $start + $j;
				$gaps[]              = $gap;
				$gap                 = [ [], [] ];
				++$i;
				++$j;
			} elseif ( $j >= $cols || ( $i < $rows && $table[ $i + 1 ][ $j ] >= $table[ $i ][ $j + 1 ] ) ) {
				$gap[0][] = $start + $i;
				++$i;
			} else {
				$gap[1][] = $start + $j;
				++$j;
			}
		}
		$gaps[] = $gap;

		// A block found unchanged out of order was moved.
		$moved     = [];
		$unmatched = [];
		foreach ( $gaps as $gap ) {
			foreach ( $gap[1] as $right_index ) {
				$unmatched[ $right[ $right_index ]['hash'] ][] = $right_index;
			}
		}
		foreach ( $gaps as $gap ) {
			foreach ( $gap[0] as $left_index ) {
				$hash = $left[ $left_index ]['hash'];
				if ( ! empty( $unmatched[ $hash ] ) ) {
					$moved[ $left_index ] = (int) array_shift( $unmatched[ $hash ] );
				}
			}
		}

		// Within a gap, blocks of the same type are one block edited when their
		// text is similar, or when each side has only one block of that type.
		$edited = [];
		foreach ( $gaps as $gap ) {
			$left_free  = array_values( array_diff( $gap[0], array_keys( $moved ) ) );
			$right_free = array_values( array_diff( $gap[1], $moved ) );

			$left_types  = array_count_values( array_map( static fn( int $index ): string => $left[ $index ]['name'], $left_free ) );
			$right_types = array_count_values( array_map( static fn( int $index ): string => $right[ $index ]['name'], $right_free ) );

			foreach ( $left_free as $left_index ) {
				$name       = $left[ $left_index ]['name'];
				$best       = null;
				$best_score = -1.0;

				foreach ( $right_free as $right_index ) {
					if ( in_array( $right_index, $edited, true ) || $right[ $right_index ]['name'] !== $name ) {
						continue;
					}

					$score = self::similarity( $left[ $left_index ]['words'], $right[ $right_index ]['words'] );
					if ( $score > $best_score ) {
						$best       = $right_index;
						$best_score = $score;
					}
				}

				$only_one = 1 === $left_types[ $name ] && 1 === ( $right_types[ $name ] ?? 0 );
				if ( null !== $best && ( $only_one || $best_score >= self::SIMILARITY_THRESHOLD ) ) {
					$edited[ $left_index ] = $best;
				}
			}
		}

		// Blocks still unpaired may be one block that was edited and moved past
		// an unchanged block, eg. an image whose alignment changed while the
		// paragraphs around it were swapped.
		$shifted    = [];
		$left_rest  = array_values( array_diff( array_keys( $left ), array_keys( $same ), array_keys( $moved ), array_keys( $edited ) ) );
		$right_rest = array_values( array_diff( array_keys( $right ), $same, $moved, $edited ) );

		$left_types  = array_count_values( array_map( static fn( int $index ): string => $left[ $index ]['name'], $left_rest ) );
		$right_types = array_count_values( array_map( static fn( int $index ): string => $right[ $index ]['name'], $right_rest ) );

		foreach ( $left_rest as $left_index ) {
			$name       = $left[ $left_index ]['name'];
			$best       = null;
			$best_score = -1.0;

			foreach ( $right_rest as $right_index ) {
				if ( in_array( $right_index, $shifted, true ) || $right[ $right_index ]['name'] !== $name ) {
					continue;
				}

				$score = self::similarity( $left[ $left_index ]['words'], $right[ $right_index ]['words'] );
				if ( $score > $best_score ) {
					$best       = $right_index;
					$best_score = $score;
				}
			}

			// Blocks with text need similar text. Blocks without, such as
			// images, can only be told apart by type, so need to be the only one.
			$has_text = ! empty( $left[ $left_index ]['words'] );
			$only_one = 1 === $left_types[ $name ] && 1 === ( $right_types[ $name ] ?? 0 );
			if ( null !== $best && ( $has_text ? $best_score >= self::SIMILARITY_THRESHOLD : $only_one && empty( $right[ $best ]['words'] ) ) ) {
				$shifted[ $left_index ] = $best;
			}
		}

		return compact( 'same', 'moved', 'edited', 'shifted' );
	}

	/**
	 * Score how much two blocks' words overlap, from 0 to 1.
	 *
	 * Two blocks without text, such as two images, score 1.
	 *
	 * @since 1.1.0
	 *
	 * @param array<string, true> $left  Earlier words.
	 * @param array<string, true> $right Later words.
	 * @return float
	 */
	private static function similarity( array $left, array $right ): float {
		$union = count( $left + $right );
		if ( 0 === $union ) {
			return 1.0;
		}

		return count( array_intersect_key( $left, $right ) ) / $union;
	}

	/**
	 * Build the list of changed blocks in document order.
	 *
	 * Removed blocks are listed where they were, before the later content
	 * that took their place. A block added or removed with its parent is
	 * folded into the parent's entry.
	 *
	 * @since 1.1.0
	 *
	 * @param array[] $left  Earlier entries.
	 * @param array[] $right Later entries.
	 * @param array   $pairs Pairs from {@see Block_Diff::pair()}.
	 * @return array[] See {@see Block_Diff::compare()}.
	 * @phpstan-param list<array{name: string, label: string, attrs: array<string, string>, lines: list<string>, hash: string, words: array<string, true>, parent: int}> $left
	 * @phpstan-param list<array{name: string, label: string, attrs: array<string, string>, lines: list<string>, hash: string, words: array<string, true>, parent: int}> $right
	 * @phpstan-param array{same: array<int, int>, moved: array<int, int>, edited: array<int, int>, shifted: array<int, int>} $pairs
	 * @phpstan-return list<array{type: string, label: string, notes: list<string>, before: list<string>, after: list<string>}>
	 */
	private static function collect_changes( array $left, array $right, array $pairs ): array {
		// Moved blocks are left out: their old position says nothing about where
		// the blocks around them were.
		$partner_of_right = array_flip( $pairs['same'] + $pairs['edited'] );
		$moved_right      = array_flip( $pairs['moved'] );
		$shifted_right    = array_flip( $pairs['shifted'] );

		// Removed blocks wait until the next later block whose partner comes
		// after them, so they appear where they used to be.
		$removed = [];
		foreach ( $left as $index => $entry ) {
			if ( ! isset( $pairs['same'][ $index ] ) && ! isset( $pairs['moved'][ $index ] ) && ! isset( $pairs['edited'][ $index ] ) && ! isset( $pairs['shifted'][ $index ] ) ) {
				$removed[ $index ] = $entry;
			}
		}
		$all_removed = $removed;

		$changes = [];
		$added   = [];

		$flush_removed = static function ( int $before_left_index ) use ( &$removed, &$changes, $left, $all_removed ): void {
			foreach ( $removed as $index => $entry ) {
				if ( $index >= $before_left_index ) {
					break;
				}

				$target = self::find_ancestor_in( $index, $left, $all_removed );
				if ( null !== $target && isset( $changes[ 'l' . $target ] ) ) {
					$changes[ 'l' . $target ]['before'] = array_merge( $changes[ 'l' . $target ]['before'], $entry['lines'] );
				} else {
					$changes[ 'l' . $index ] = self::make_change( 'removed', $entry['label'], self::describe_media( $entry ), $entry['lines'], [] );
				}
				unset( $removed[ $index ] );
			}
		};

		foreach ( $right as $index => $entry ) {
			if ( isset( $moved_right[ $index ] ) ) {
				// Children of a moved block moved with it.
				if ( null === self::find_ancestor_in( $index, $right, $moved_right ) ) {
					$changes[ 'r' . $index ] = self::make_change( 'moved', $entry['label'], [], [], array_slice( $entry['lines'], 0, 1 ) );
				}
				continue;
			}

			if ( isset( $shifted_right[ $index ] ) ) {
				$old   = $left[ $shifted_right[ $index ] ];
				$notes = array_merge( [ __( 'Moved.', 'revisions-digest' ) ], self::describe_attribute_changes( $old['attrs'], $entry['attrs'] ) );

				$changes[ 'r' . $index ] = self::make_change( 'modified', $entry['label'], $notes, $old['lines'], $entry['lines'] );
				continue;
			}

			$left_index = $partner_of_right[ $index ] ?? null;

			if ( null === $left_index ) {
				$target = self::find_ancestor_in( $index, $right, $added );
				if ( null !== $target && isset( $changes[ 'r' . $target ] ) ) {
					$changes[ 'r' . $target ]['after'] = array_merge( $changes[ 'r' . $target ]['after'], $entry['lines'] );
				} else {
					$changes[ 'r' . $index ] = self::make_change( 'added', $entry['label'], self::describe_media( $entry ), [], $entry['lines'] );
				}
				$added[ $index ] = $entry;
				continue;
			}

			$flush_removed( $left_index );

			if ( isset( $pairs['edited'][ $left_index ] ) ) {
				$old   = $left[ $left_index ];
				$notes = self::describe_attribute_changes( $old['attrs'], $entry['attrs'] );

				// Same text and attributes, different markup: bold, italics and the like.
				if ( empty( $notes ) && $old['lines'] === $entry['lines'] ) {
					$notes[] = __( 'Formatting changed.', 'revisions-digest' );
				}

				$changes[ 'r' . $index ] = self::make_change( 'modified', $entry['label'], $notes, $old['lines'], $entry['lines'] );
			}
		}

		$flush_removed( PHP_INT_MAX );

		return array_values( $changes );
	}

	/**
	 * Describe the media and links of an added or removed block without text.
	 *
	 * Without this an added or removed image would show only its heading.
	 *
	 * @since 1.1.0
	 *
	 * @param array $entry Flattened entry.
	 * @return string[]
	 * @phpstan-param array{name: string, label: string, attrs: array<string, string>, lines: list<string>, hash: string, words: array<string, true>, parent: int} $entry
	 * @phpstan-return list<string>
	 */
	private static function describe_media( array $entry ): array {
		if ( ! empty( $entry['lines'] ) ) {
			return [];
		}

		$notes = [];
		foreach ( [ '@src', '@alt', '@href' ] as $path ) {
			if ( isset( $entry['attrs'][ $path ] ) ) {
				/* translators: 1: Attribute name, eg. "Source". 2: Value. */
				$notes[] = sprintf( __( '%1$s: "%2$s".', 'revisions-digest' ), self::get_attribute_label( $path ), self::shorten( $entry['attrs'][ $path ] ) );
			}
		}

		return $notes;
	}

	/**
	 * Find the nearest ancestor of an entry that is in a set of entries.
	 *
	 * @since 1.1.0
	 *
	 * @param int     $index   Entry index.
	 * @param array[] $entries All entries on that side.
	 * @param array   $set     Entries keyed by index.
	 * @return int|null Index of the ancestor, or null.
	 * @phpstan-param list<array{name: string, label: string, attrs: array<string, string>, lines: list<string>, hash: string, words: array<string, true>, parent: int}> $entries
	 * @phpstan-param array<int, mixed> $set
	 */
	private static function find_ancestor_in( int $index, array $entries, array $set ): ?int {
		$found  = null;
		$parent = $entries[ $index ]['parent'];

		// Walk to the top so the outermost added or removed ancestor wins.
		while ( $parent >= 0 ) {
			if ( isset( $set[ $parent ] ) ) {
				$found = $parent;
			} else {
				break;
			}
			$parent = $entries[ $parent ]['parent'];
		}

		return $found;
	}

	/**
	 * Build one change record.
	 *
	 * @since 1.1.0
	 *
	 * @param string   $type   Change type.
	 * @param string   $label  Block label.
	 * @param string[] $notes  Attribute changes.
	 * @param string[] $before Earlier lines.
	 * @param string[] $after  Later lines.
	 * @return array{type: string, label: string, notes: list<string>, before: list<string>, after: list<string>}
	 * @phpstan-param list<string> $notes
	 * @phpstan-param list<string> $before
	 * @phpstan-param list<string> $after
	 */
	private static function make_change( string $type, string $label, array $notes, array $before, array $after ): array {
		return compact( 'type', 'label', 'notes', 'before', 'after' );
	}

	/**
	 * Describe the attribute changes between two blocks in words.
	 *
	 * @since 1.1.0
	 *
	 * @param array<string, string> $old_attrs Earlier flattened attributes.
	 * @param array<string, string> $new_attrs Later flattened attributes.
	 * @return string[]
	 * @phpstan-return list<string>
	 */
	private static function describe_attribute_changes( array $old_attrs, array $new_attrs ): array {
		$notes = [];

		foreach ( array_unique( array_merge( array_keys( $old_attrs ), array_keys( $new_attrs ) ) ) as $path ) {
			$path = (string) $path;
			if ( in_array( $path, self::IGNORED_ATTRIBUTES, true ) ) {
				continue;
			}

			$was = $old_attrs[ $path ] ?? null;
			$now = $new_attrs[ $path ] ?? null;
			if ( $was === $now ) {
				continue;
			}

			$name = self::get_attribute_label( $path );

			if ( null === $was ) {
				/* translators: 1: Attribute name, eg. "Alignment". 2: New value. */
				$notes[] = sprintf( __( '%1$s set to "%2$s".', 'revisions-digest' ), $name, self::shorten( (string) $now ) );
			} elseif ( null === $now ) {
				/* translators: 1: Attribute name, eg. "Alignment". 2: Old value. */
				$notes[] = sprintf( __( '%1$s removed (was "%2$s").', 'revisions-digest' ), $name, self::shorten( $was ) );
			} else {
				/* translators: 1: Attribute name, eg. "Alignment". 2: Old value. 3: New value. */
				$notes[] = sprintf( __( '%1$s changed from "%2$s" to "%3$s".', 'revisions-digest' ), $name, self::shorten( $was ), self::shorten( $now ) );
			}
		}

		return $notes;
	}

	/**
	 * Get a readable name for an attribute path.
	 *
	 * @since 1.1.0
	 *
	 * @param string $path Dotted attribute path, eg. "style.color.background".
	 * @return string
	 */
	private static function get_attribute_label( string $path ): string {
		$known = [
			'@src'            => __( 'Source', 'revisions-digest' ),
			'@href'           => __( 'Link', 'revisions-digest' ),
			'@alt'            => __( 'Alternative text', 'revisions-digest' ),
			'align'           => __( 'Alignment', 'revisions-digest' ),
			'textAlign'       => __( 'Text alignment', 'revisions-digest' ),
			'level'           => __( 'Heading level', 'revisions-digest' ),
			'className'       => __( 'CSS class', 'revisions-digest' ),
			'sizeSlug'        => __( 'Size', 'revisions-digest' ),
			'linkDestination' => __( 'Link destination', 'revisions-digest' ),
		];

		if ( isset( $known[ $path ] ) ) {
			return $known[ $path ];
		}

		// "style.color.background" becomes "Style color background".
		$words = (string) preg_replace( '/(?<=[a-z0-9])(?=[A-Z])/', ' ', str_replace( [ '.', '-', '_' ], ' ', $path ) );

		return ucfirst( strtolower( $words ) );
	}

	/**
	 * Shorten a value for display.
	 *
	 * @since 1.1.0
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function shorten( string $value ): string {
		if ( mb_strlen( $value ) <= self::MAX_VALUE_LENGTH ) {
			return $value;
		}

		return mb_substr( $value, 0, self::MAX_VALUE_LENGTH - 1 ) . '…';
	}

	/**
	 * Render one change as table rows.
	 *
	 * @since 1.1.0
	 *
	 * @param array                       $change   Change record.
	 * @param WP_Text_Diff_Renderer_Table $renderer  Renderer for the text lines.
	 * @param Text_Diff|null              $text_diff Diff of the block's text lines, if they changed.
	 * @return string
	 * @phpstan-param array{type: string, label: string, notes: list<string>, before: list<string>, after: list<string>} $change
	 */
	private static function render_change( array $change, WP_Text_Diff_Renderer_Table $renderer, ?Text_Diff $text_diff ): string {
		switch ( $change['type'] ) {
			case 'added':
				/* translators: %s: Block name, eg. "Paragraph". */
				$heading = __( '%s added', 'revisions-digest' );
				break;
			case 'removed':
				/* translators: %s: Block name, eg. "Paragraph". */
				$heading = __( '%s removed', 'revisions-digest' );
				break;
			case 'moved':
				/* translators: %s: Block name, eg. "Paragraph". */
				$heading = __( '%s moved', 'revisions-digest' );
				break;
			default:
				/* translators: %s: Block name, eg. "Paragraph". */
				$heading = __( '%s changed', 'revisions-digest' );
		}

		$rows = sprintf(
			"<tr class='revisions-digest-block-change revisions-digest-block-%1\$s'><th scope='row' class='revisions-digest-block-heading'>%2\$s</th></tr>\n",
			esc_attr( $change['type'] ),
			esc_html( sprintf( $heading, $change['label'] ) )
		);

		foreach ( $change['notes'] as $note ) {
			$rows .= "<tr><td class='revisions-digest-block-note'>" . esc_html( $note ) . "</td></tr>\n";
		}

		if ( 'moved' === $change['type'] ) {
			foreach ( $change['after'] as $line ) {
				// Encode like the renderer does, so visible "&lt;b&gt;" stays literal.
				$rows .= '<tr>' . $renderer->contextLine( htmlspecialchars( self::shorten( $line ), ENT_QUOTES, 'UTF-8' ) ) . "</tr>\n";
			}
			return $rows;
		}

		if ( null !== $text_diff ) {
			$rows .= $renderer->render( $text_diff );
		}

		return $rows;
	}
}
