<?php

declare( strict_types=1 );

namespace Switchyard\Access;

use Switchyard\Admin\TagPicker;
use Switchyard\Sync\TagEngine;

/**
 * Per-block visibility: any block can be limited to logged-in users, logged-out
 * visitors, or users holding CRM tags.
 *
 * The rule is stored in the block's own attributes, so it travels with the
 * content. The attributes are also registered server-side, so server-rendered
 * previews in the editor accept them.
 */
final class BlockVisibility {

	private TagEngine $tags;
	private TagPicker $picker;
	public function __construct( TagEngine $tags, TagPicker $picker ) {
		$this->tags   = $tags;
		$this->picker = $picker;
	}
	public function register_hooks(): void {
		add_filter( 'render_block', array( $this, 'filter_block' ), 10, 2 );
		add_filter( 'content_pagination', array( $this, 'filter_pages' ) );
		add_filter( 'register_block_type_args', array( $this, 'register_attributes' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_editor' ) );
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>
	 */
	public function register_attributes( array $args ): array {
		$attributes = is_array( $args['attributes'] ?? null ) ? $args['attributes'] : array();

		$args['attributes'] = $attributes + array(
			'switchyardAudience' => array(
				'type'    => 'string',
				'default' => '',
			),
			'switchyardTags'     => array(
				'type'    => 'array',
				'default' => array(),
			),
			'switchyardMatch'    => array(
				'type'    => 'string',
				'default' => 'any',
			),
		);

		return $args;
	}

	/**
	 * @param array<string, mixed> $block
	 */
	public function filter_block( string $content, array $block ): string {
		return $this->is_visible( $block ) ? $content : '';
	}

	/**
	 * Takes hidden blocks out before anything is made from the content. An excerpt
	 * renders what is inside a group or a column without the block itself, and a
	 * page break can put the two on different pages.
	 *
	 * @param mixed $pages
	 * @return mixed
	 */
	public function filter_pages( $pages ) {
		if ( ! is_array( $pages ) ) {
			return $pages;
		}

		$content = implode( '<!--nextpage-->', $pages );

		if ( ! str_contains( $content, 'switchyardAudience' ) ) {
			return $pages;
		}

		$blocks  = parse_blocks( $content );
		$visible = $this->visible_blocks( $blocks );

		return $visible === $blocks ? $pages : explode( '<!--nextpage-->', serialize_blocks( $visible ) );
	}

	/**
	 * @param array<array<string, mixed>> $blocks
	 * @return list<array<string, mixed>>
	 */
	private function visible_blocks( array $blocks ): array {
		$visible = array();

		foreach ( $blocks as $block ) {
			if ( ! $this->is_visible( $block ) ) {
				continue;
			}

			$inner   = array();
			$content = array();
			$index   = 0;

			// A null stands for the next inner block.
			foreach ( $block['innerContent'] as $chunk ) {
				$kept = null === $chunk && isset( $block['innerBlocks'][ $index ] ) ? $this->visible_blocks( array( $block['innerBlocks'][ $index++ ] ) ) : array();

				if ( null !== $chunk || ! empty( $kept ) ) {
					$content[] = $chunk;
				}

				$inner = array_merge( $inner, $kept );
			}

			$block['innerBlocks']  = $inner;
			$block['innerContent'] = $content;

			$visible[] = $block;
		}

		return $visible;
	}

	/**
	 * @param array<string, mixed> $block
	 */
	private function is_visible( array $block ): bool {
		$attrs    = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		$audience = isset( $attrs['switchyardAudience'] ) && is_string( $attrs['switchyardAudience'] ) ? $attrs['switchyardAudience'] : '';

		if ( '' === $audience ) {
			return true;
		}

		$user_id = get_current_user_id();

		if ( 'logged_out' === $audience ) {
			return 0 === $user_id;
		}

		if ( 0 === $user_id ) {
			return false;
		}

		if ( 'tags' !== $audience ) {
			return true;
		}

		$required = is_array( $attrs['switchyardTags'] ?? null ) ? array_values( array_map( 'strval', $attrs['switchyardTags'] ) ) : array();

		if ( array() === $required ) {
			return true;
		}

		return 'all' === ( $attrs['switchyardMatch'] ?? 'any' )
			? $this->tags->has_all_tags( $user_id, $required )
			: $this->tags->has_any_tag( $user_id, $required );
	}

	public function enqueue_editor(): void {
		wp_enqueue_script(
			'switchyard-block-visibility',
			SWITCHYARD_URL . 'assets/block-visibility.js',
			array( 'wp-hooks', 'wp-compose', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-i18n' ),
			SWITCHYARD_VERSION,
			true
		);

		wp_set_script_translations( 'switchyard-block-visibility', 'switchyard-crm' );

		$options = array();

		foreach ( $this->picker->choices() ?? array() as $id => $label ) {
			$options[] = array(
				'value' => (string) $id,
				'label' => $label,
			);
		}

		wp_add_inline_script(
			'switchyard-block-visibility',
			'window.switchyardBlockVisibility = ' . wp_json_encode( array( 'tags' => $options ), JSON_HEX_TAG ) . ';',
			'before'
		);
	}
}
