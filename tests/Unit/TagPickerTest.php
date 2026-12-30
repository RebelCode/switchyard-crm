<?php

declare( strict_types=1 );

namespace Switchyard\Tests\Unit;

use Brain\Monkey\Functions;
use Switchyard\Admin\TagPicker;
use Switchyard\Tests\TestCase;

final class TagPickerTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'esc_attr__' )->returnArg( 1 );
		Functions\when( 'absint' )->returnArg( 1 );
		Functions\when( 'checked' )->alias( static fn ( $value ): string => $value ? 'checked' : '' );
	}

	/**
	 * @param array<string, string> $choices
	 * @param list<string>          $selected
	 */
	private function render( array $choices, array $selected = array() ): string {
		ob_start();
		$picker = ( new \ReflectionClass( TagPicker::class ) )->newInstanceWithoutConstructor();
		$picker->render( 'tags', 'picker', 'Tags', $choices, $selected );

		return (string) ob_get_clean();
	}

	public function test_a_long_list_gets_a_search_box(): void {
		$choices = array_fill( 1, 9, 'Tag' );

		$this->assertStringContainsString( 'type="search"', $this->render( $choices ) );
		$this->assertStringNotContainsString( 'type="search"', $this->render( array_slice( $choices, 1, null, true ) ) );
	}

	public function test_a_saved_tag_the_crm_no_longer_lists_stays_ticked(): void {
		$this->assertStringContainsString( 'value="99" checked', $this->render( array( '10' => 'Customer' ), array( '99' ) ) );
	}

	public function test_each_checkbox_has_its_own_name(): void {
		$html = $this->render(
			array(
				'10' => 'Customer',
				'11' => 'VIP',
			)
		);

		$this->assertStringContainsString( 'name="tags[0]"', $html );
		$this->assertStringContainsString( 'name="tags[1]"', $html );
	}

	public function test_an_empty_list_says_so(): void {
		$html = $this->render( array() );

		$this->assertStringContainsString( 'no tags or lists yet', $html );
		$this->assertStringNotContainsString( 'name="tags[', $html );
	}
}
