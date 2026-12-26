<?php

declare( strict_types=1 );

namespace Switchyard\Access;

use Switchyard\Admin\TagPicker;
use Switchyard\Sync\TagEngine;
use WP_Post;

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

	/** @var list<array<string, mixed>> Blocks that sit inside a hidden one, while an excerpt is made. */
	private array $inside_hidden = array();

	public function __construct( TagEngine $tags, TagPicker $picker ) {
		$this->tags   = $tags;
		$this->picker = $picker;
	}
	public function register_hooks(): void {
		add_filter( 'render_block', array( $this, 'filter_block' ), 10, 2 );

		// Either side of wp_trim_excerpt(), which renders what is inside a group or
		// a column without the block itself.
		add_filter( 'get_the_excerpt', array( $this, 'before_excerpt' ), 9, 2 );
		add_filter( 'pre_render_block', array( $this, 'skip_inside_hidden' ), 10, 2 );
		add_filter( 'get_the_excerpt', array( $this, 'after_excerpt' ), 11 );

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
	 * @param mixed $excerpt
	 * @param mixed $post
	 * @return mixed
	 */
	public function before_excerpt( $excerpt, $post = null ) {
		$post = get_post( $post );

		$this->inside_hidden = $post instanceof WP_Post && str_contains( $post->post_content, 'switchyardAudience' )
			? $this->blocks_inside_hidden( parse_blocks( $post->post_content ), false )
			: array();

		return $excerpt;
	}

	/**
	 * @param mixed $excerpt
	 * @return mixed
	 */
	public function after_excerpt( $excerpt ) {
		$this->inside_hidden = array();

		return $excerpt;
	}

	/**
	 * @param mixed                $rendered
	 * @param array<string, mixed> $block
	 * @return mixed
	 */
	public function skip_inside_hidden( $rendered, array $block ) {
		return in_array( $block, $this->inside_hidden, true ) ? '' : $rendered;
	}

	/**
	 * @param array<array<string, mixed>> $blocks
	 * @return list<array<string, mixed>>
	 */
	private function blocks_inside_hidden( array $blocks, bool $hidden ): array {
		$found = array();

		foreach ( $blocks as $block ) {
			if ( $hidden ) {
				$found[] = $block;
			}

			$found = array_merge( $found, $this->blocks_inside_hidden( $block['innerBlocks'], $hidden || ! $this->is_visible( $block ) ) );
		}

		return $found;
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
