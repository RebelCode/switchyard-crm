<?php

declare( strict_types=1 );

namespace Switchyard\Admin;

use Switchyard\Crm\Exception\CrmException;
use Switchyard\Sync\TagEngine;

/**
 * The CRM's tags as a searchable checklist, shared by every screen that picks tags.
 */
final class TagPicker {

	private TagEngine $tags;
	public function __construct( TagEngine $tags ) {
		$this->tags = $tags;
	}
	private const SEARCH_FROM = 9;

	public function register_hooks(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	public function enqueue( string $hook ): void {
		$screens = array( 'toplevel_page_switchyard-crm', 'post.php', 'post-new.php', 'term.php', 'edit-tags.php', 'nav-menus.php' );

		if ( ! in_array( $hook, $screens, true ) ) {
			return;
		}

		wp_enqueue_style( 'switchyard-tag-picker', SWITCHYARD_URL . 'assets/tag-picker.css', array(), SWITCHYARD_VERSION );
		wp_enqueue_script( 'switchyard-tag-picker', SWITCHYARD_URL . 'assets/tag-picker.js', array(), SWITCHYARD_VERSION, true );
	}

	/**
	 * @return array<string, string>|null Tag ID => label, or null when no CRM with tags is connected or it could not be reached.
	 */
	public function choices(): ?array {
		$adapter = $this->tags->adapter();

		if ( null === $adapter || ! $adapter->supported() ) {
			return null;
		}

		try {
			$choices = array();

			foreach ( $adapter->available() as $id => $label ) {
				$choices[ (string) $id ] = (string) $label;
			}

			return $choices;
		} catch ( CrmException $e ) {
			return null;
		}
	}

	/**
	 * @param array<string, string> $choices
	 * @param list<string>          $selected
	 */
	public function render( string $name, string $id, string $label, array $choices, array $selected ): void {
		// Tags that were saved but are no longer listed stay selectable, so
		// saving doesn't silently drop them.
		foreach ( $selected as $tag ) {
			if ( ! isset( $choices[ $tag ] ) ) {
				$choices[ $tag ] = '#' . $tag;
			}
		}

		if ( array() === $choices ) {
			echo '<p class="description">' . esc_html__( 'Your CRM has no tags or lists yet.', 'switchyard-crm' ) . '</p>';

			return;
		}

		echo '<div class="switchyard-tags">';

		if ( count( $choices ) >= self::SEARCH_FROM ) {
			printf( '<label for="%s" class="screen-reader-text">%s</label>', esc_attr( $id ), esc_html__( 'Search', 'switchyard-crm' ) );
			printf( '<input type="search" id="%s" class="switchyard-tags-search" placeholder="%s" autocomplete="off">', esc_attr( $id ), esc_attr__( 'Search', 'switchyard-crm' ) );
		}

		printf( '<ul class="switchyard-tags-list" role="group" aria-label="%s">', esc_attr( $label ) );

		$index = 0;

		foreach ( $choices as $tag => $tag_label ) {
			// Numbered, because the menus screen keeps only the last of repeated "[]" names.
			printf(
				'<li><label><input type="checkbox" name="%s[%d]" value="%s" %s> <span>%s</span></label></li>',
				esc_attr( $name ),
				absint( $index++ ),
				esc_attr( (string) $tag ),
				checked( in_array( (string) $tag, $selected, true ), true, false ),
				esc_html( $tag_label )
			);
		}

		echo '</ul>';
		echo '<p class="description switchyard-tags-none" hidden>' . esc_html__( 'No matches.', 'switchyard-crm' ) . '</p>';
		echo '</div>';
	}

	/**
	 * @param mixed $value Raw posted value.
	 * @return list<string>
	 */
	public static function posted( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		return array_values(
			array_filter(
				array_map(
					static fn ( $tag ): string => is_scalar( $tag ) ? sanitize_text_field( wp_unslash( (string) $tag ) ) : '',
					$value
				),
				static fn ( string $tag ): bool => '' !== $tag
			)
		);
	}
}
