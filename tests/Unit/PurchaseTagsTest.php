<?php

declare( strict_types=1 );

namespace Switchyard\Tests\Unit;

use Brain\Monkey\Functions;
use Switchyard\Access\Rules;
use Switchyard\Admin\PostMetaBox;
use Switchyard\Logger\Logger;
use Switchyard\Sync\ContactResolver;
use Switchyard\Tests\Support\Shop;
use Switchyard\Tests\TestCase;
use WC_Order;

/**
 * Every tag belongs to the orders that give it, whichever store, status or
 * account they came through, and goes when the last of them is refunded.
 */
final class PurchaseTagsTest extends TestCase {

	private Shop $shop;

	protected function setUp(): void {
		parent::setUp();

		$this->open_shop( false );
	}

	private function open_shop( bool $lists_only ): void {
		$this->shop           = new Shop( $this->createMock( Logger::class ), $lists_only );
		$this->shop->options  = array( 'remove_tags_on_refund' => true );
		$this->shop->products = array(
			1 => array( '10' ),
			2 => array( '20' ),
		);
	}

	private function buy( int $id, int $user_id, int $product_id, string $status = 'processing' ): void {
		$this->shop->checkout( $id, $user_id, 'buyer@example.com', array( $product_id ) );
		$this->shop->move( $id, $status, true );
	}

	/** @return array<string, array{0: bool}> */
	public function crm_kinds(): array {
		return array(
			'tags'       => array( false ),
			'lists only' => array( true ),
		);
	}

	/** @return array<string, array{0: bool}> */
	public function profile_sync(): array {
		return array(
			'new address synced'     => array( true ),
			'new address not synced' => array( false ),
		);
	}

	/**
	 * @dataProvider profile_sync
	 */
	public function test_an_edd_refund_takes_the_tags_from_a_buyer_who_changed_email( bool $synced ): void {
		$this->shop->user( 4, 'first@example.com' );
		$this->shop->edd_buy( 70, 4, 'first@example.com', array( 2 ) );
		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '20' ), $this->shop->contact_tags( 'N1' ) );

		$this->shop->users[4]->user_email = 'second@example.com';

		if ( $synced ) {
			$this->shop->world->users->push( 4 );
		}

		$this->shop->edd_refund( 70 );

		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array(), $this->shop->contact_tags( 'N1' ) );

		$this->shop->users[4]->user_email = 'first@example.com';
		$this->shop->world->users->confirm_email( 4 );

		$this->assertSame( 'N1', $this->shop->world->resolver->cached_id( 4 ) );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	public function test_an_edd_refund_untags_a_guest(): void {
		$this->shop->edd_buy( 70, 0, 'guest@example.com', array( 1 ) );
		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'N1' ) );

		$this->shop->edd_refund( 70 );

		$this->assertSame( array(), $this->shop->contact_tags( 'N1' ) );
	}

	/** Someone who registered with the buyer's address, and hasn't shown EDD that it is theirs. */
	private function pending_account(): void {
		$this->shop->user( 4, 'buyer@example.com' );
		$this->shop->edd_set_pending( 4 );
		$this->shop->crm->contacts['buyer@example.com'] = 'C1';
		$this->shop->crm->tags['C1']                    = array( '99' );
	}

	/** @return list<string> Without the one the contact had anyway. */
	private function purchase_tags_of_user(): array {
		return array_values( array_diff( $this->shop->user_tags( 4 ), array( '99' ) ) );
	}

	/**
	 * @dataProvider crm_kinds
	 */
	public function test_an_edd_payment_gives_an_account_awaiting_verification_nothing( bool $lists_only ): void {
		$this->open_shop( $lists_only );
		$this->shop->options['refund_tags'] = array( '99' );
		$this->pending_account();

		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 2 ) );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '20', '99' ), $this->shop->contact_tags( 'C1' ) );

		$this->shop->edd_move( 70, 'revoked' );
		$this->shop->edd_move( 70, 'complete' );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );

		$this->shop->edd_refund( 70 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	/** @return array<string, array{0: bool, 1: int, 2: bool}> */
	public function guest_payments(): array {
		return array(
			'tags, attached at checkout'              => array( false, 4, false ),
			'tags, attached on verification'          => array( false, 0, false ),
			'lists, attached at checkout'             => array( true, 4, false ),
			'lists, attached on verification'         => array( true, 0, false ),
			'tags, confirmed here before EDD was'     => array( false, 4, true ),
			'lists, confirmed here before EDD was'    => array( true, 0, true ),
		);
	}

	/**
	 * EDD's word alone isn't enough: its link doesn't say which address it was sent to.
	 *
	 * @dataProvider guest_payments
	 */
	public function test_an_account_gets_the_tags_of_guest_payments_once_its_address_is_confirmed( bool $lists_only, int $attached_to, bool $confirmed_first ): void {
		$this->open_shop( $lists_only );
		$this->pending_account();
		$this->shop->edd_buy( 70, $attached_to, 'Buyer@Example.com', array( 2 ), 0 );
		$this->shop->edd_buy( 71, $attached_to, 'buyer@example.com', array( 1, 2 ), 0 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );

		if ( $confirmed_first ) {
			$this->shop->world->users->confirm_email( 4 );
			$this->shop->edd_verify( 4 );
		} else {
			$this->shop->edd_verify( 4 );
			$this->assertSame( array(), $this->shop->user_tags( 4 ) );
			$this->shop->world->users->confirm_email( 4 );
		}

		$this->assertSame( array( '10', '20' ), $this->purchase_tags_of_user() );

		$this->shop->edd_refund( 71 );
		$this->assertSame( array( '20' ), $this->purchase_tags_of_user() );

		$this->shop->edd_refund( 70 );
		$this->assertSame( array(), $this->purchase_tags_of_user() );
	}

	/**
	 * Someone registers, a stranger buys as a guest, the address of the account
	 * changes and EDD verifies it, in every order that is possible.
	 *
	 * @return array<string, array{0: list<string>, 1: string, 2: string, 3: bool, 4: bool}>
	 */
	public function takeovers(): array {
		$orders = array();
		$steps  = array( 'register', 'buy', 'change', 'verify' );

		foreach ( $steps as $a ) {
			foreach ( array_diff( $steps, array( $a ) ) as $b ) {
				foreach ( array_diff( $steps, array( $a, $b ) ) as $c ) {
					$order = array_merge( array( $a, $b, $c ), array_values( array_diff( $steps, array( $a, $b, $c ) ) ) );

					if ( in_array( $order[0], array( 'register', 'buy' ), true ) && ( 'buy' !== $order[0] || 'register' === $order[1] ) ) {
						$orders[] = $order;
					}
				}
			}
		}

		$cases = array();

		foreach ( $orders as $order ) {
			foreach ( array( array( 'buyer@example.com', 'own@example.com' ), array( 'own@example.com', 'buyer@example.com' ) ) as list( $from, $to ) ) {
				foreach ( array( 'attached on verification' => false, 'attached at once' => true ) as $when => $at_once ) {
					foreach ( array( 'tags' => false, 'lists' => true ) as $kind => $lists_only ) {
						$cases[ implode( ', ', $order ) . ", $from to $to, $when, $kind" ] = array( $order, $from, $to, $at_once, $lists_only );
					}
				}
			}
		}

		return $cases;
	}

	/**
	 * @dataProvider takeovers
	 *
	 * @param list<string> $order
	 */
	public function test_an_account_never_gets_the_tags_of_a_strangers_payment( array $order, string $from, string $to, bool $at_once, bool $lists_only ): void {
		$this->open_shop( $lists_only );
		$this->shop->options['refund_tags'] = array( '99' );
		$bought                             = 0;

		$buy = function () use ( &$bought ): void {
			// EDD also knows a customer by the addresses they had before.
			$this->shop->edd_buy( 70 + $bought, isset( $this->shop->users[4] ) ? 4 : 0, 'buyer@example.com', array( 1, 2 ), 0 );
			++$bought;
		};

		foreach ( $order as $step ) {
			if ( 'register' === $step ) {
				$this->shop->user( 4, $from );
				$this->shop->edd_set_pending( 4 );

				if ( 'own@example.com' === $from ) {
					$this->shop->world->users->confirm_email( 4 );
				}
			} elseif ( 'buy' === $step ) {
				$buy();
			} elseif ( 'change' === $step ) {
				$this->shop->users[4]->user_email = $to;

				if ( 'own@example.com' === $to ) {
					$this->shop->world->users->confirm_email( 4 );
				}
			} else {
				$this->shop->edd_verify( 4 );
			}

			if ( $at_once && isset( $this->shop->users[4] ) ) {
				$this->shop->edd_attach( 4 );
			}

			$this->assertSame( array(), $this->shop->user_tags( 4 ), $step );
		}

		$buy();
		$this->assertSame( array(), $this->shop->user_tags( 4 ), 'Bought later.' );

		$this->shop->edd_move( 70, 'revoked' );
		$this->shop->edd_move( 70, 'complete' );
		$this->assertSame( array(), $this->shop->user_tags( 4 ), 'Paid again.' );
		$this->assertSame( array( '10', '20' ), $this->shop->contact_tags( $this->shop->crm->contacts['buyer@example.com'] ) );

		$this->shop->edd_refund( 70 );
		$this->shop->edd_refund( 71 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ), 'Refunded.' );
	}

	public function test_a_user_who_was_logged_in_gets_tags_whatever_billing_address_they_used(): void {
		$this->shop->user( 4, 'buyer@example.com' );
		$this->shop->edd_buy( 70, 4, 'billing@example.com', array( 2 ) );
		$this->shop->edd_set_pending( 4 );
		$this->shop->edd_buy( 71, 4, 'billing@example.com', array( 1 ) );
		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );

		$this->shop->edd_verify( 4 );
		$this->assertSame( array( '10', '20' ), $this->shop->user_tags( 4 ) );

		$this->shop->edd_move( 70, 'revoked' );
		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );

		$this->shop->edd_move( 70, 'complete' );
		$this->assertSame( array( '10', '20' ), $this->shop->user_tags( 4 ) );
	}

	/** @return array<string, array{0: bool}> */
	public function sessions(): array {
		return array(
			'and logged in'     => array( true ),
			'but not logged in' => array( false ),
		);
	}

	/**
	 * @dataProvider sessions
	 */
	public function test_an_account_that_is_created_by_a_checkout_gets_its_tags( bool $logged_in ): void {
		$this->shop->edd_checkout( 70, 0, 'buyer@example.com', array( 2 ) );

		$this->shop->user( 4, 'buyer@example.com' );
		$this->shop->edd->on_user_registered( 4 );
		$this->shop->payments[70]['user_id'] = 4;
		$this->shop->session                 = $logged_in ? 4 : 0;
		$this->shop->edd->on_payment_built( 70 );
		$this->shop->edd_move( 70, 'complete' );

		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );
	}

	public function test_an_account_registered_in_another_request_gets_nothing_from_a_guest_payment(): void {
		$this->shop->user( 4, 'buyer@example.com' );
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 2 ), 0 );

		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	/** @return array<string, array{0: string, 1: bool, 2: list<string>}> */
	public function added_payments(): array {
		return array(
			'their confirmed address'   => array( 'buyer@example.com', true, array( '20' ) ),
			'their unconfirmed address' => array( 'buyer@example.com', false, array() ),
			'another address'           => array( 'billing@example.com', true, array() ),
		);
	}

	/**
	 * An administrator picks a customer record, and EDD fills in the account that is on it.
	 *
	 * @dataProvider added_payments
	 *
	 * @param list<string> $tags
	 */
	public function test_a_payment_an_administrator_adds_counts_for_a_confirmed_address( string $email, bool $confirmed, array $tags ): void {
		$this->shop->user( 4, 'buyer@example.com' );

		if ( $confirmed ) {
			$this->shop->world->users->confirm_email( 4 );
		}

		$this->shop->edd_buy( 70, 4, $email, array( 2 ), 1 );

		$this->assertSame( $tags, $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '20' ), $this->shop->contact_tags( $this->shop->crm->contacts[ $email ] ) );
	}

	/** @return array<string, array{0: int, 1: list<string>}> */
	public function first_payments(): array {
		return array(
			'made by the user'  => array( 4, array( '20' ) ),
			'made by a guest'   => array( 0, array() ),
		);
	}

	/**
	 * @dataProvider first_payments
	 *
	 * @param list<string> $tags
	 */
	public function test_a_renewal_belongs_to_whoever_made_the_first_payment( int $session, array $tags ): void {
		$this->shop->user( 4, 'buyer@example.com' );
		$this->shop->edd_buy( 70, 4, 'billing@example.com', array( 2 ), $session );
		$this->shop->edd_checkout( 71, 4, 'billing@example.com', array( 2 ), 0 );
		$this->shop->payments[71]['parent'] = 70;
		$this->shop->edd_move( 71, 'complete' );

		$this->shop->edd_refund( 70 );
		$this->assertSame( $tags, $this->shop->user_tags( 4 ) );

		$this->shop->edd_refund( 71 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	public function test_a_payment_started_on_an_earlier_version_counts_for_a_confirmed_address(): void {
		$this->shop->user( 4, 'buyer@example.com' );

		foreach ( array( 70, 71 ) as $id ) {
			$this->shop->edd_checkout( $id, 4, 'buyer@example.com', array( 1 === $id % 2 ? 1 : 2 ) );
			$this->shop->payments[ $id ]['meta'] = array();
		}

		$this->shop->edd_move( 70, 'complete' );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );

		$this->shop->world->users->confirm_email( 4 );
		$this->shop->edd_move( 71, 'complete' );
		$this->assertSame( array( '10', '20' ), $this->shop->user_tags( 4 ) );
	}

	/** @return array<string, array{0: bool, 1: list<string>}> */
	public function confirmations(): array {
		return array(
			'address confirmed'     => array( true, array( '20' ) ),
			'address not confirmed' => array( false, array() ),
		);
	}

	/**
	 * Nothing tells who made it, and EDD can have attached it to the account since.
	 *
	 * @dataProvider confirmations
	 *
	 * @param list<string> $left
	 */
	public function test_a_payment_from_an_earlier_version_only_keeps_a_tag_for_a_confirmed_address( bool $confirmed, array $left ): void {
		$this->shop->user( 4, 'buyer@example.com' );
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 2 ), 0 );
		$this->shop->payments[70]['meta'] = array();

		if ( $confirmed ) {
			$this->shop->world->users->confirm_email( 4 );
		}

		$this->shop->edd_buy( 71, 4, 'buyer@example.com', array( 2 ) );
		$this->shop->edd_refund( 71 );

		$this->assertSame( $left, $this->shop->user_tags( 4 ) );
	}

	/**
	 * @dataProvider confirmations
	 *
	 * @param list<string> $again
	 */
	public function test_a_payment_from_an_earlier_version_that_is_undone_needs_proof_to_count_again( bool $confirmed, array $again ): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 2 ) );
		$this->shop->payments[70]['meta'] = array();

		if ( $confirmed ) {
			$this->shop->world->users->confirm_email( 4 );
		}

		$this->shop->edd_move( 70, 'on_hold' );
		$this->shop->edd_move( 70, 'complete' );
		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );

		$this->shop->edd_move( 70, 'revoked' );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );

		$this->shop->edd_move( 70, 'complete' );
		$this->assertSame( $again, $this->shop->user_tags( 4 ) );
	}

	public function test_a_strangers_payment_from_an_earlier_version_gives_an_account_nothing_when_it_is_paid_again(): void {
		$this->shop->edd_buy( 70, 0, 'buyer@example.com', array( 1, 2 ) );
		$this->shop->payments[70]['meta'] = array();

		$this->shop->user( 4, 'buyer@example.com' );
		$this->shop->edd_attach( 4 );
		$this->shop->edd_refund( 70, 1 );
		$this->shop->edd_move( 70, 'cancelled' );
		$this->shop->edd_move( 70, 'complete' );

		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	public function test_a_payment_started_as_a_user_and_finished_as_a_guest_is_a_guests(): void {
		$this->shop->user( 4, 'buyer@example.com' );
		$this->shop->edd_checkout( 70, 4, 'buyer@example.com', array( 2 ) );

		// EDD picks up the same payment when a checkout is tried again.
		$this->shop->payments[70]['user_id'] = 0;
		$this->shop->edd->on_payment_built( 70 );
		$this->shop->payments[70]['user_id'] = 4;
		$this->shop->edd_move( 70, 'complete' );

		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	/** @return array<string, array{0: bool}> */
	public function sharing(): array {
		return array(
			'waiting for EDD' => array( true ),
			'never proven'    => array( false ),
		);
	}

	/**
	 * @dataProvider sharing
	 */
	public function test_an_account_cannot_keep_a_tag_because_of_a_payment_that_is_not_its_own( bool $pending ): void {
		$this->shop->user( 4, 'buyer@example.com' );
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 2 ) );

		if ( $pending ) {
			$this->shop->edd_set_pending( 4 );
		}

		// Paid, but its tags are still queued.
		$this->shop->hold_jobs = true;
		$this->shop->edd_buy( 71, 4, 'buyer@example.com', array( 2 ), 0 );
		$this->shop->hold_jobs = false;

		$this->shop->edd_refund( 70 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );

		$this->shop->run_held_jobs();
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	/** @return array<string, array{0: bool, 1: int, 2: bool}> */
	public function confirmed_while_pending(): array {
		$cases = array();

		foreach ( $this->crm_kinds() as $kind => list( $lists_only ) ) {
			foreach ( array( 'logged in' => 4, 'logged out' => 0 ) as $who => $session ) {
				$cases[ "$kind, $who, confirmed before the purchases" ] = array( $lists_only, $session, true );
				$cases[ "$kind, $who, confirmed after the purchases" ]  = array( $lists_only, $session, false );
			}
		}

		return $cases;
	}

	/**
	 * A password reset confirms the address, while EDD goes on waiting for its own link.
	 *
	 * @dataProvider confirmed_while_pending
	 */
	public function test_a_confirmed_address_counts_while_edd_still_waits_for_its_own_verification( bool $lists_only, int $session, bool $confirmed_first ): void {
		$this->open_shop( $lists_only );
		$this->shop->user( 4, 'buyer@example.com' );
		$this->shop->edd_set_pending( 4 );

		if ( $confirmed_first ) {
			$this->shop->world->users->confirm_email( 4 );
		}

		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 1, 2 ), $session );
		$this->shop->edd_buy( 71, 4, 'buyer@example.com', array( 2 ), $session );

		if ( ! $confirmed_first ) {
			$this->assertSame( array(), $this->shop->user_tags( 4 ) );
			$this->shop->world->users->confirm_email( 4 );
		}

		$this->assertSame( array( '10', '20' ), $this->shop->user_tags( 4 ) );

		$this->shop->edd_refund( 70 );
		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );

		$this->shop->edd_refund( 71 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	/** @return array<string, array{0: list<string>, 1: bool, 2: bool}> */
	public function ways_back(): array {
		$cases = array();
		$steps = array( 'confirm', 'buy', 'take address', 'verify', 'give address back' );
		$mix   = static function ( array $done, array $left ) use ( &$mix, &$cases, $steps ): void {
			if ( empty( $left ) ) {
				if ( array_search( 'take address', $done, true ) < array_search( 'give address back', $done, true ) ) {
					foreach ( array( 'attached on verification' => false, 'attached at once' => true ) as $when => $at_once ) {
						foreach ( array( 'tags' => false, 'lists' => true ) as $kind => $lists_only ) {
							$cases[ implode( ', ', $done ) . ", $when, $kind" ] = array( $done, $at_once, $lists_only );
						}
					}
				}

				return;
			}

			foreach ( $left as $step ) {
				$mix( array_merge( $done, array( $step ) ), array_values( array_diff( $left, array( $step ) ) ) );
			}
		};

		$mix( array(), $steps );

		return $cases;
	}

	/**
	 * What someone confirmed for their own address says nothing about a stranger's,
	 * however they move between the two while EDD is waiting.
	 *
	 * @dataProvider ways_back
	 * @param list<string> $order
	 */
	public function test_a_confirmed_address_gives_nothing_from_a_strangers_payment_while_edd_waits( array $order, bool $at_once, bool $lists_only ): void {
		$this->open_shop( $lists_only );
		$this->shop->user( 4, 'own@example.com' );
		$this->shop->edd_set_pending( 4 );

		foreach ( $order as $n => $step ) {
			if ( 'buy' === $step ) {
				$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 1, 2 ), 0 );
			} elseif ( 'verify' === $step ) {
				$this->shop->edd_verify( 4 );
			} elseif ( 'take address' === $step ) {
				$this->shop->users[4]->user_email = 'buyer@example.com';
			} elseif ( 'give address back' === $step ) {
				$this->shop->users[4]->user_email = 'own@example.com';
			} elseif ( 'own@example.com' === $this->shop->users[4]->user_email ) {
				$this->shop->world->users->confirm_email( 4 );
			}

			if ( $at_once ) {
				$this->shop->edd_attach( 4 );
			}

			$this->shop->edd_buy( 80 + $n, 0, 'buyer@example.com', array( 2 ), 0 );
			$this->shop->edd->settle_user_payments( 4 );
			$this->shop->world->tags->load_tags( 4 );
			$this->assertSame( array(), $this->shop->user_tags( 4 ), $step );
		}
	}

	public function test_a_payment_made_while_pending_gives_all_its_tags_after_another_one_is_refunded(): void {
		$this->shop->user( 4, 'buyer@example.com' );
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 1 ) );
		$this->shop->world->users->confirm_email( 4 );
		$this->shop->edd_set_pending( 4 );
		$this->shop->edd_buy( 71, 4, 'buyer@example.com', array( 1, 2 ) );

		$this->shop->edd_refund( 70 );
		$this->shop->edd_verify( 4 );
		$this->assertSame( array( '10', '20' ), $this->shop->user_tags( 4 ) );

		$this->shop->edd_refund( 71 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	public function test_a_verified_account_gets_nothing_from_a_refunded_payment(): void {
		$this->pending_account();
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 2 ) );
		$this->shop->edd_refund( 70 );

		$this->shop->edd_verify( 4 );

		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '99' ), $this->shop->contact_tags( 'C1' ) );
	}

	public function test_an_account_that_awaits_verification_again_keeps_and_loses_its_own_tags(): void {
		$this->shop->user( 4, 'buyer@example.com' );
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 2 ) );
		$this->shop->edd_buy( 71, 4, 'buyer@example.com', array( 2 ) );
		$this->shop->edd_set_pending( 4 );

		$this->shop->edd_refund( 70 );
		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );

		$this->shop->edd_refund( 71 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	public function test_a_payment_an_earlier_version_tagged_an_unverified_account_for_is_still_taken_back(): void {
		$this->pending_account();
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 2 ) );
		$this->shop->payments[70]['meta']           = array();
		$this->shop->user_meta[4]['switchyard_tags'] = array( '20' );

		$this->shop->edd_refund( 70 );

		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '99' ), $this->shop->contact_tags( 'C1' ) );
	}

	public function test_a_partial_edd_refund_only_removes_the_refunded_downloads_tags(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 1, 2 ) );

		$this->shop->edd_refund( 70, 2 );
		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'C4' ) );

		$this->shop->edd_refund( 70, 1 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	public function test_an_edd_refund_leaves_a_tag_another_payment_gives(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 1 ) );
		$this->shop->edd_buy( 71, 0, 'buyer@example.com', array( 1 ) );

		$this->shop->edd_refund( 70 );
		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'C4' ) );

		$this->shop->edd_refund( 71 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array(), $this->shop->contact_tags( 'C4' ) );
	}

	public function test_an_edd_refund_leaves_a_tag_the_contact_already_had(): void {
		$this->shop->linked_user( 4, 'buyer@example.com', array( '10' ) );
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 1, 2 ) );
		$this->shop->edd_refund( 70 );

		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'C4' ) );
	}

	public function test_an_edd_payment_tagged_by_an_earlier_version_still_loses_its_tags(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 1 ) );
		$this->shop->payments[70]['meta'] = array();

		$this->shop->edd_refund( 70 );

		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array(), $this->shop->contact_tags( 'C4' ) );
	}

	/** @return array<string, array{0: string}> */
	public function undone_statuses(): array {
		return array(
			'revoked'   => array( 'revoked' ),
			'failed'    => array( 'failed' ),
			'cancelled' => array( 'cancelled' ),
			'abandoned' => array( 'abandoned' ),
		);
	}

	/**
	 * @dataProvider undone_statuses
	 */
	public function test_an_edd_payment_that_is_undone_while_on_hold_loses_its_tags( string $status ): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 1 ) );

		$this->shop->edd_move( 70, 'on_hold' );
		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );

		$this->shop->edd_move( 70, $status );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array(), $this->shop->contact_tags( 'C4' ) );
	}

	/**
	 * @dataProvider undone_statuses
	 */
	public function test_an_edd_payment_that_is_undone_loses_its_tags_until_it_is_paid_again( string $status ): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 1 ) );

		$this->shop->edd_move( 70, $status );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array(), $this->shop->contact_tags( 'C4' ) );

		$this->shop->edd_move( 70, 'complete' );
		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'C4' ) );
	}

	/**
	 * @dataProvider undone_statuses
	 */
	public function test_an_undone_edd_payment_does_not_keep_the_tags_of_another( string $status ): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 1 ) );
		$this->shop->edd_buy( 71, 4, 'buyer@example.com', array( 1 ) );

		$this->shop->edd_move( 70, $status );
		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );

		$this->shop->edd_refund( 71 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array(), $this->shop->contact_tags( 'C4' ) );
	}

	/**
	 * @dataProvider undone_statuses
	 */
	public function test_an_edd_payment_that_was_never_paid_takes_no_tags_away( string $status ): void {
		$this->shop->linked_user( 4, 'buyer@example.com', array( '10' ) );
		$this->shop->user_meta[4]['switchyard_tags'] = array( '10' );
		$this->shop->edd_checkout( 70, 4, 'buyer@example.com', array( 1 ) );

		$this->shop->edd_move( 70, $status );

		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'C4' ) );
	}

	public function test_an_edd_payment_put_on_hold_before_it_was_synced_gets_its_tags_later(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->shop->hold_jobs = true;
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 1 ) );
		$this->shop->edd_move( 70, 'on_hold' );
		$this->shop->run_held_jobs();
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );

		$this->shop->edd_move( 70, 'complete' );

		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
	}

	public function test_a_partial_refund_of_an_order_on_hold_removes_the_products_tags(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->shop->checkout( 50, 4, 'buyer@example.com', array( 1, 2 ) );
		$this->shop->move( 50, 'processing', true );
		$this->shop->move( 50, 'on-hold' );

		$this->shop->refund_product( 50, 2 );

		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'C4' ) );
	}

	/** @return array<string, array{0: bool, 1: bool}> */
	public function guest_orders_from_an_earlier_version(): array {
		return array(
			'WooCommerce, linked contact'   => array( false, true ),
			'WooCommerce, nobody\'s contact' => array( false, false ),
			'EDD, linked contact'           => array( true, true ),
			'EDD, nobody\'s contact'         => array( true, false ),
		);
	}

	/**
	 * Nothing says whether the user has the tag from the order or some other way.
	 *
	 * @dataProvider guest_orders_from_an_earlier_version
	 */
	public function test_a_guest_order_from_an_earlier_version_takes_nothing_from_a_linked_user( bool $edd, bool $linked ): void {
		if ( $linked ) {
			$this->shop->linked_user( 4, 'buyer@example.com', array( '20' ) );
		} else {
			$this->shop->crm->contacts['buyer@example.com'] = 'C4';
			$this->shop->crm->tags['C4']                    = array( '20' );
		}

		if ( $edd ) {
			$this->shop->edd_buy( 70, 0, 'buyer@example.com', array( 2 ) );
			$this->shop->payments[70]['meta'] = array();
			$this->shop->edd_refund( 70 );
		} else {
			$this->buy( 50, 0, 2 );
			WC_Order::$stored[50]->meta = array( '_switchyard_synced' => 1 );
			$this->shop->refund( 50 );
		}

		$this->assertSame( $linked ? array( '20' ) : array(), $this->shop->contact_tags( 'C4' ) );
		$this->assertSame( $linked ? array( '20' ) : array(), $this->shop->user_tags( 4 ) );
	}

	/** @return array<string, array{0: bool, 1: bool}> */
	public function addresses(): array {
		return array(
			'WooCommerce, not confirmed' => array( false, false ),
			'WooCommerce, confirmed'     => array( false, true ),
			'EDD, not confirmed'         => array( true, false ),
			'EDD, confirmed'             => array( true, true ),
		);
	}

	/**
	 * @dataProvider addresses
	 */
	public function test_orders_under_an_address_only_count_for_an_account_that_confirmed_it( bool $edd, bool $confirmed ): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );

		// A guest order from before orders kept a record of their contact.
		if ( $edd ) {
			$this->shop->edd_buy( 80, 0, 'other@example.com', array( 2 ) );
			$this->shop->payments[80]['meta'] = array();
			$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 2 ) );
		} else {
			$this->shop->checkout( 80, 0, 'other@example.com', array( 2 ) );
			$this->shop->move( 80, 'processing', true );
			WC_Order::$stored[80]->meta = array( '_switchyard_synced' => 1 );
			$this->buy( 50, 4, 2 );
		}

		$this->shop->users[4]->user_email = 'other@example.com';

		if ( $confirmed ) {
			$this->shop->user_meta[4]['switchyard_confirmed_email'] = ContactResolver::email_hash( 'other@example.com' );
		}

		$edd ? $this->shop->edd_refund( 70 ) : $this->shop->refund( 50 );

		$this->assertSame( $confirmed ? array( '20' ) : array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( $confirmed ? array( '20' ) : array(), $this->shop->contact_tags( 'C4' ) );
	}

	/**
	 * @dataProvider store_statuses
	 */
	public function test_an_order_in_a_status_the_store_defined_counts_as_paid( string $first, string $second ): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->buy( 50, 4, 2, $first );
		$this->buy( 51, 4, 2, $second );

		$this->shop->refund( 50 );
		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '20' ), $this->shop->contact_tags( 'C4' ) );

		$this->shop->refund( 51 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array(), $this->shop->contact_tags( 'C4' ) );
	}

	/** @return array<string, array{0: string, 1: string}> */
	public function store_statuses(): array {
		return array(
			'first order'  => array( 'awaiting-shipment', 'processing' ),
			'second order' => array( 'processing', 'awaiting-shipment' ),
			'both orders'  => array( 'awaiting-shipment', 'awaiting-shipment' ),
		);
	}

	public function test_an_order_moved_to_such_a_status_later_still_counts(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->buy( 50, 4, 2 );
		$this->buy( 51, 4, 2 );
		$this->shop->move( 50, 'awaiting-shipment' );

		$this->shop->refund( 51 );
		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );

		$this->shop->refund( 50 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	/**
	 * @dataProvider crm_kinds
	 */
	public function test_an_order_that_fails_after_a_dispute_hands_its_tag_on( bool $lists_only ): void {
		$this->open_shop( $lists_only );
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->buy( 50, 4, 2 );
		$this->shop->move( 50, 'on-hold' );
		$this->buy( 51, 4, 2 );

		$this->shop->move( 50, 'failed' );
		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );

		$this->shop->refund( 51 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	/**
	 * @dataProvider mixed_orders
	 */
	public function test_a_tag_from_guest_and_user_orders_goes_with_the_last_of_them( bool $lists_only, int $first, int $second ): void {
		$this->open_shop( $lists_only );
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->buy( 50, 4, 2 );
		$this->buy( 51, 0, 2 );

		$this->shop->refund( $first );
		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '20' ), $this->shop->contact_tags( 'C4' ) );

		$this->shop->refund( $second );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	/** @return array<string, array{0: bool, 1: int, 2: int}> */
	public function mixed_orders(): array {
		return array(
			'tags, user order first'   => array( false, 50, 51 ),
			'tags, guest order first'  => array( false, 51, 50 ),
			'lists, user order first'  => array( true, 50, 51 ),
			'lists, guest order first' => array( true, 51, 50 ),
		);
	}

	public function test_a_guest_refund_reaches_the_user_linked_to_the_contact_at_once(): void {
		$this->shop->user( 4, 'buyer@example.com' );
		$this->buy( 50, 0, 2 );
		$this->shop->world->users->confirm_email( 4 );
		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );

		$this->shop->refund( 50 );

		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	public function test_a_tag_from_two_stores_goes_with_the_last_order(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->buy( 50, 4, 2 );
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 2 ) );

		$this->shop->refund( 50 );
		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );

		$this->shop->edd_refund( 70 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array(), $this->shop->contact_tags( 'C4' ) );
	}

	/** User 4's contact is merged into C9, and the CRM tells the site about it or doesn't. */
	private function merge_contact( bool $webhook ): void {
		$this->shop->world->users->confirm_email( 4 );
		$this->shop->crm->tags['C9'] = array( '99' );
		$this->shop->crm->merge_contact( 'C4', 'C9' );

		if ( $webhook ) {
			$this->shop->world->resolver->resolve_by_email( 'buyer@example.com', 4 );
			$this->shop->world->tags->load_tags( 4 );
			$this->assertSame( array( '20', '99' ), $this->shop->user_tags( 4 ) );
		}
	}

	/** @return array<string, array{0: bool}> */
	public function webhooks(): array {
		return array(
			'user already linked to the new contact' => array( true ),
			'user still linked to the old one'       => array( false ),
		);
	}

	/**
	 * @dataProvider webhooks
	 */
	public function test_a_refund_after_the_contact_was_merged_takes_the_tag_from_the_contact_that_is_left( bool $webhook ): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->buy( 50, 4, 2 );
		$this->merge_contact( $webhook );

		$this->shop->refund( 50 );
		$this->assertNotContains( '20', $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '99' ), $this->shop->contact_tags( 'C9' ) );

		$this->shop->world->tags->load_tags( 4 );
		$this->assertSame( array( '99' ), $this->shop->user_tags( 4 ) );
	}

	/**
	 * @dataProvider webhooks
	 */
	public function test_a_tag_on_a_merged_contact_stays_until_the_last_order_for_it_is_refunded( bool $webhook ): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->buy( 50, 4, 2 );
		$this->buy( 51, 4, 2 );
		$this->merge_contact( $webhook );

		if ( $webhook ) {
			$this->buy( 52, 4, 2 );
			$this->shop->refund( 51 );
			$this->assertSame( array( '20', '99' ), $this->shop->user_tags( 4 ) );
		}

		$this->shop->refund( 50 );
		$this->assertContains( '20', $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '20', '99' ), $this->shop->contact_tags( 'C9' ) );

		$this->shop->refund( $webhook ? 52 : 51 );
		$this->assertNotContains( '20', $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '99' ), $this->shop->contact_tags( 'C9' ) );
	}

	public function test_a_guest_refund_after_the_contact_was_merged_takes_the_tag_from_the_contact_that_is_left(): void {
		$this->shop->edd_buy( 70, 0, 'guest@example.com', array( 1 ) );
		$this->shop->crm->tags['C9'] = array( '99' );
		$this->shop->crm->merge_contact( 'N1', 'C9' );

		$this->shop->edd_refund( 70 );

		$this->assertSame( array( '99' ), $this->shop->contact_tags( 'C9' ) );
	}

	public function test_a_guest_refund_after_a_merge_leaves_a_tag_their_other_order_gives(): void {
		$this->shop->edd_buy( 70, 0, 'guest@example.com', array( 1, 2 ) );
		$this->shop->edd_buy( 71, 0, 'guest@example.com', array( 2 ) );
		$this->shop->crm->merge_contact( 'N1', 'C9' );

		$this->shop->edd_refund( 70 );
		$this->assertSame( array( '20' ), $this->shop->contact_tags( 'C9' ) );

		$this->shop->edd_refund( 71 );
		$this->assertSame( array(), $this->shop->contact_tags( 'C9' ) );
	}

	public function test_a_refund_after_the_contact_was_deleted_takes_the_tag_from_the_user(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->buy( 50, 4, 2 );
		$this->shop->crm->gone['C4'] = true;
		$this->shop->crm->contacts   = array();

		$this->shop->refund( 50 );

		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	/**
	 * The buyer is a guest, a user linked to their contact from before addresses
	 * were confirmed, or a user whose contact was found by their address.
	 *
	 * @return array<string, array{0: string, 1: bool, 2: bool, 3: string, 4: list<string>, 5: list<string>, 6: list<string>}>
	 */
	public function refunds(): array {
		$table = array();

		foreach ( array( 'guest', 'linked', 'found' ) as $buyer ) {
			foreach ( 'guest' === $buyer ? array( false ) : array( true, false ) as $confirmed ) {
				$name = $buyer . ( $confirmed ? ', confirmed' : '' );

				// A linked user has what their contact has, so they lose it along with that.
				$user = 'found' === $buyer ? array( '20' ) : array();

				foreach ( array( 'found', 'empty', 'failed' ) as $lookup ) {
					$table[ "$name, contact there, lookup $lookup" ] = array( $buyer, $confirmed, false, $lookup, array(), array( '99' ), array( '99' ) );
				}

				// Nobody has shown that the address this contact goes by is theirs.
				if ( 'linked' === $buyer && ! $confirmed ) {
					foreach ( array( 'found', 'empty', 'failed' ) as $lookup ) {
						$table[ "$name, contact gone, lookup $lookup" ] = array( $buyer, $confirmed, true, $lookup, array(), array( '20', '99' ), array( '20', '99' ) );
					}

					continue;
				}

				// Someone who confirmed the address is linked to that contact from now on.
				$table[ "$name, contact gone, lookup found" ]  = array( $buyer, $confirmed, true, 'found', 'found' === $buyer && $confirmed ? array( '99' ) : array(), array( '99' ), array( '99' ) );
				$table[ "$name, contact gone, lookup empty" ]  = array( $buyer, $confirmed, true, 'empty', array(), array( '20', '99' ), array( '20', '99' ) );
				$table[ "$name, contact gone, lookup failed" ] = array( $buyer, $confirmed, true, 'failed', $user, array( '20', '99' ), array( '99' ) );
			}
		}

		return $table;
	}

	/**
	 * @dataProvider refunds
	 *
	 * @param list<string> $user    What the user has after the refund.
	 * @param list<string> $contact What the contact has, or the one it was merged into.
	 * @param list<string> $later   What that contact has once the CRM answers again and the order is looked at again.
	 */
	public function test_who_loses_a_refunded_tag( string $buyer, bool $confirmed, bool $gone, string $lookup, array $user, array $contact, array $later ): void {
		$user_id    = 'guest' === $buyer ? 0 : 4;
		$contact_id = 'linked' === $buyer ? 'C4' : 'N1';

		if ( 'linked' === $buyer ) {
			$this->shop->linked_user( 4, 'buyer@example.com' );
		} elseif ( 'found' === $buyer ) {
			$this->shop->user( 4, 'buyer@example.com' );
		}

		$this->shop->edd_buy( 70, $user_id, 'buyer@example.com', array( 2 ) );
		$this->shop->crm->tags[ $contact_id ][] = '99';

		// Someone else, who was given the tag by hand.
		$this->shop->crm->contacts['other@example.com'] = 'C8';
		$this->shop->crm->tags['C8']                    = array( '20' );

		if ( $confirmed ) {
			$this->shop->world->resolver->confirm_email( 4 );
		}

		if ( $gone ) {
			$this->shop->crm->merge_contact( $contact_id, 'C9' );
			$contact_id = 'C9';
		}

		if ( 'empty' === $lookup ) {
			unset( $this->shop->crm->contacts['buyer@example.com'] );
		}

		$this->shop->crm->lookups_down = 'failed' === $lookup;
		$this->shop->edd_refund( 70 );
		$this->assertSame( $user, $this->shop->user_tags( 4 ) );
		$this->assertSame( $contact, $this->shop->contact_tags( $contact_id ) );

		$this->shop->crm->lookups_down = false;
		$this->shop->edd->settle_payment_tags( 70 );
		$this->assertSame( array(), array_diff( $this->shop->user_tags( 4 ), array( '99' ) ) );
		$this->assertSame( $later, $this->shop->contact_tags( $contact_id ) );
		$this->assertSame( array( '20' ), $this->shop->contact_tags( 'C8' ) );

		if ( $gone ) {
			$this->assertNotSame( 'C4', $this->shop->world->resolver->cached_id( 4 ) );
			$this->assertNotSame( 'N1', $this->shop->world->resolver->writable_contact( 4 ) );
		}
	}

	public function test_a_refund_follows_a_contact_that_was_merged_twice(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->shop->world->resolver->confirm_email( 4 );
		$this->buy( 50, 4, 2 );

		$this->shop->crm->merge_contact( 'C4', 'M1' );
		$this->shop->world->resolver->store_id( 4, 'M1' );
		$this->shop->crm->merge_contact( 'M1', 'M2' );
		$this->shop->refund( 50 );

		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array(), $this->shop->contact_tags( 'M2' ) );
	}

	public function test_a_refund_after_two_merges_leaves_a_tag_another_order_gives(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->shop->world->resolver->confirm_email( 4 );
		$this->buy( 50, 4, 2 );

		$this->shop->crm->merge_contact( 'C4', 'M1' );
		$this->shop->world->resolver->store_id( 4, 'M1' );
		$this->buy( 51, 0, 2 );
		$this->shop->crm->merge_contact( 'M1', 'M2' );

		$this->shop->refund( 50 );
		$this->assertSame( array( '20' ), $this->shop->contact_tags( 'M2' ) );

		$this->shop->refund( 51 );
		$this->assertSame( array(), $this->shop->contact_tags( 'M2' ) );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	public function test_a_refund_that_failed_after_two_merges_still_leaves_a_tag_another_order_gives(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->shop->world->resolver->confirm_email( 4 );
		$this->buy( 50, 4, 2 );
		$this->buy( 52, 4, 1 );

		$this->shop->crm->merge_contact( 'C4', 'M1' );
		$this->shop->world->resolver->store_id( 4, 'M1' );
		$this->buy( 51, 0, 2 );
		$this->shop->users[4]->user_email = 'new@example.com';
		$this->shop->crm->merge_contact( 'M1', 'M2' );

		foreach ( array( 50, 52 ) as $id ) {
			$this->shop->crm->tags_missing = true;
			$this->shop->refund( $id );
			$this->shop->crm->tags_missing = false;
			$this->shop->store->settle_order_tags( $id );
		}

		$this->assertSame( array( '20' ), $this->shop->contact_tags( 'M2' ) );
	}

	public function test_a_refund_after_a_merge_links_a_confirmed_user_to_the_contact_that_is_left(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->shop->world->resolver->confirm_email( 4 );
		$this->buy( 50, 4, 2 );
		$this->shop->edd_buy( 70, 0, 'buyer@example.com', array( 1 ) );
		$this->shop->world->tags->load_tags( 4 );
		$this->assertSame( array( '10', '20' ), $this->shop->user_tags( 4 ) );

		$this->shop->crm->merge_contact( 'C4', 'M1' );
		$this->shop->refund( 50 );
		$this->assertSame( 'M1', $this->shop->world->resolver->cached_id( 4 ) );

		$this->shop->edd_refund( 70 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	public function test_a_refund_is_not_settled_while_the_crm_finds_a_contact_it_no_longer_has(): void {
		$this->shop->edd_buy( 70, 0, 'guest@example.com', array( 1 ) );
		$this->shop->crm->tags['C9'] = array( '99' );
		$this->shop->crm->merge_contact( 'N1', 'C8' );
		$this->shop->crm->merge_contact( 'C8', 'C9' );

		// An index that is behind.
		$this->shop->crm->contacts['guest@example.com'] = 'C8';
		$this->shop->edd_refund( 70 );
		$this->assertSame( array( '10', '99' ), $this->shop->contact_tags( 'C9' ) );

		$this->shop->crm->contacts['guest@example.com'] = 'C9';
		$this->shop->edd->settle_payment_tags( 70 );
		$this->assertSame( array( '99' ), $this->shop->contact_tags( 'C9' ) );
	}

	/** @return array<string, array{0: bool}> */
	public function links(): array {
		return array(
			'linked'     => array( true ),
			'not linked' => array( false ),
		);
	}

	/**
	 * @dataProvider links
	 */
	public function test_a_refund_after_a_merge_cannot_reach_someone_else_by_their_address( bool $linked ): void {
		if ( $linked ) {
			$this->shop->linked_user( 4, 'own@example.com' );
		} else {
			$this->shop->user( 4, 'own@example.com' );
		}

		$this->shop->edd_buy( 70, 4, 'victim@example.com', array( 2 ) );
		$this->shop->crm->gone[ $linked ? 'C4' : 'N1' ]  = true;
		$this->shop->crm->contacts['victim@example.com'] = 'C9';
		$this->shop->crm->tags['C9']                     = array( '20' );
		$this->shop->users[4]->user_email                = 'victim@example.com';

		$this->shop->edd_refund( 70 );

		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '20' ), $this->shop->contact_tags( 'C9' ) );
	}

	public function test_a_refund_after_a_merge_finds_the_contact_by_the_address_it_was_tagged_under(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->shop->world->resolver->confirm_email( 4 );
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 2 ) );
		$this->shop->users[4]->user_email = 'new@example.com';
		$this->shop->crm->merge_contact( 'C4', 'C9' );

		$this->shop->edd_refund( 70 );

		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array(), $this->shop->contact_tags( 'C9' ) );
	}

	/** @return array<string, array{0: bool, 1: string, 2: bool}> */
	public function members_on_a_list(): array {
		$cases = array();

		foreach ( array( 'woocommerce' => false, 'edd' => true ) as $store => $edd ) {
			foreach ( array( 'linked', 'confirmed', 'unconfirmed' ) as $buyer ) {
				$cases[ "$store, $buyer, new to the list" ]     = array( $edd, $buyer, false );
				$cases[ "$store, $buyer, already on the list" ] = array( $edd, $buyer, true );
			}
		}

		return $cases;
	}

	/**
	 * A CRM that can't say who is on a list keeps the contact there, but the site
	 * goes by its own record.
	 *
	 * @dataProvider members_on_a_list
	 */
	public function test_a_refund_ends_access_on_the_site_when_the_contact_stays_on_the_list( bool $edd, string $buyer, bool $on_list ): void {
		$this->open_shop( true );
		Functions\when( 'user_can' )->justReturn( false );
		Functions\when( 'get_post_meta' )->alias(
			static function ( int $id, string $key ) {
				$meta = array(
					PostMetaBox::META_PURCHASE_TAGS => array( '20' ),
					Rules::META_ENABLED             => '1',
					Rules::META_TAGS                => array( '20' ),
				);

				return $meta[ $key ] ?? '';
			}
		);

		$can_read = fn (): bool => ( new Rules( $this->shop->world->tags ) )->can_access( 9, 4 );

		if ( 'linked' === $buyer ) {
			$this->shop->linked_user( 4, 'buyer@example.com' );
		} else {
			$this->shop->user( 4, 'buyer@example.com' );
			$this->shop->crm->contacts['buyer@example.com'] = 'C4';
		}

		if ( 'confirmed' === $buyer ) {
			$this->shop->world->users->confirm_email( 4 );
		}

		$this->shop->crm->tags['C4'] = $on_list ? array( '20' ) : array();

		$edd ? $this->shop->edd_buy( 50, 4, 'buyer@example.com', array( 2 ) ) : $this->buy( 50, 4, 2 );
		$this->assertTrue( $can_read() );

		$edd ? $this->shop->edd_refund( 50 ) : $this->shop->refund( 50 );
		$this->assertFalse( $can_read() );
		$this->assertSame( array( '20' ), $this->shop->contact_tags( 'C4' ) );

		$this->shop->world->users->on_login( 'buyer', $this->shop->users[4] );
		$this->shop->world->users->confirm_email( 4 );
		$this->shop->world->users->pull( 4 );
		$this->shop->world->tags->load_tags( 4 );
		$this->assertFalse( $can_read(), 'It does not come back.' );
	}

	/** @return array<string, array{0: bool, 1: string}> */
	public function merged_buyers(): array {
		$cases = array();

		foreach ( array( 'woocommerce' => false, 'edd' => true ) as $store => $edd ) {
			foreach ( array( 'guest', 'unconfirmed', 'confirmed' ) as $buyer ) {
				$cases[ "$store, $buyer" ] = array( $edd, $buyer );
			}
		}

		return $cases;
	}

	/** @return list<array<string, mixed>> What the log says about tags that stay behind. */
	private function refund_after_merge( bool $edd, string $buyer, bool $keeps_address, bool $two_orders = false ): array {
		$logged = array();
		$user   = 'guest' === $buyer ? 0 : 4;

		$this->shop->world->logger->method( 'error' )->willReturnCallback(
			static function ( string $message, array $context ) use ( &$logged ): void {
				if ( str_contains( $message, 'by hand' ) ) {
					$logged[] = $context;
				}
			}
		);

		if ( $user > 0 ) {
			$this->shop->user( 4, 'buyer@example.com' );
		}

		if ( 'confirmed' === $buyer ) {
			$this->shop->world->users->confirm_email( 4 );
		}

		foreach ( $two_orders ? array( 50, 51 ) : array( 50 ) as $id ) {
			$edd ? $this->shop->edd_buy( $id, $user, 'buyer@example.com', array( 2 ) ) : $this->buy( $id, $user, 2 );
		}

		$this->shop->crm->tags['C9'] = array( '99' );
		$this->shop->crm->merge_contact( 'N1', 'C9' );

		if ( ! $keeps_address ) {
			$this->shop->crm->contacts = array( 'other@example.com' => 'C9' );
		}

		$edd ? $this->shop->edd_refund( 50 ) : $this->shop->refund( 50 );

		return $logged;
	}

	/**
	 * @dataProvider merged_buyers
	 */
	public function test_a_refund_logs_the_tags_it_cannot_find_after_a_merge( bool $edd, string $buyer ): void {
		$logged = $this->refund_after_merge( $edd, $buyer, false );

		$this->assertSame(
			array(
				array(
					'store'      => $edd ? 'edd' : 'woocommerce',
					'order_id'   => 50,
					'contact_id' => 'N1',
					'tags'       => array( 20 => 'Course' ),
				),
			),
			$logged
		);
		$this->assertSame( array( '20', '99' ), $this->shop->contact_tags( 'C9' ), 'It does not guess.' );

		if ( 'guest' !== $buyer ) {
			$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		}
	}

	/**
	 * @dataProvider merged_buyers
	 */
	public function test_a_refund_logs_nothing_when_it_finds_the_merged_contact( bool $edd, string $buyer ): void {
		$this->assertSame( array(), $this->refund_after_merge( $edd, $buyer, true ) );
		$this->assertSame( array( '99' ), $this->shop->contact_tags( 'C9' ) );
	}

	/**
	 * @dataProvider merged_buyers
	 */
	public function test_a_refund_after_a_merge_logs_nothing_about_a_tag_another_order_gives( bool $edd, string $buyer ): void {
		$this->assertSame( array(), $this->refund_after_merge( $edd, $buyer, false, true ) );
	}

	/** @return array<string, array{0: string, 1: bool}> */
	public function contacts_after_a_merge(): array {
		return array(
			'a new address, given the tag as well' => array( 'moved on', true ),
			'another contact, without the tag'     => array( 'other', true ),
			'the merged contact'                   => array( 'merged', false ),
		);
	}

	/**
	 * @dataProvider contacts_after_a_merge
	 */
	public function test_a_refund_logs_the_tags_when_the_user_has_a_contact_the_old_one_was_not_merged_into( string $now, bool $left ): void {
		$logged = 0;
		$logger = $this->createMock( Logger::class );
		$logger->method( 'error' )->willReturnCallback(
			static function () use ( &$logged ): void {
				++$logged;
			}
		);

		$this->shop           = new Shop( $logger );
		$this->shop->options  = array( 'remove_tags_on_refund' => true );
		$this->shop->products = array( 2 => array( '20' ) );
		$this->shop->user( 4, 'buyer@example.com' );
		$this->shop->crm->contacts['buyer@example.com'] = 'C4';
		$this->shop->crm->tags                          = array(
			'C4' => array(),
			'C5' => array(),
			'C9' => array( '99' ),
		);
		$this->buy( 50, 4, 2 );

		if ( 'moved on' === $now ) {
			$this->shop->users[4]->user_email = 'new@example.com';
			$this->shop->world->users->push( 4 );
		}

		$this->shop->crm->merge_contact( 'C4', 'C9' );
		unset( $this->shop->crm->contacts['buyer@example.com'] );

		if ( 'moved on' === $now ) {
			$this->shop->world->users->confirm_email( 4 );
			$this->assertSame( array( '20' ), $this->shop->contact_tags( 'N1' ) );
		} else {
			$this->shop->user_meta[4]['switchyard_contact_id'] = 'merged' === $now ? 'C9' : 'C5';
		}

		$linked = $this->shop->user_meta[4]['switchyard_contact_id'];
		$this->assertSame( 0, $logged );
		$this->shop->refund( 50 );

		$this->assertSame( $left ? 1 : 0, $logged );
		$this->assertSame( $left ? array( '20', '99' ) : array( '99' ), $this->shop->contact_tags( 'C9' ) );
		$this->assertNotContains( '20', $this->shop->contact_tags( $linked ) );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	public function test_a_404_for_a_tag_is_not_taken_for_a_missing_contact(): void {
		$logger = $this->createMock( Logger::class );
		$logger->expects( $this->once() )->method( 'error' )->with( 'Could not remove tags.' );

		$this->shop           = new Shop( $logger );
		$this->shop->options  = array( 'remove_tags_on_refund' => true );
		$this->shop->products = array( 2 => array( '20' ) );
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->buy( 50, 4, 2 );
		$this->shop->crm->tags_missing = true;

		$this->shop->move( 50, 'refunded' );

		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );
	}

	public function test_a_refund_after_a_merge_leaves_the_contact_of_an_address_the_user_has_not_confirmed(): void {
		$this->shop->user( 4, 'buyer@example.com' );
		$this->buy( 50, 4, 2 );
		$this->shop->crm->contacts['other@example.com'] = 'C9';
		$this->shop->crm->tags['C9']                    = array( '20' );
		$this->shop->crm->gone['N1']                    = true;
		$this->shop->users[4]->user_email               = 'other@example.com';

		unset( $this->shop->crm->contacts['buyer@example.com'] );

		$this->shop->refund( 50 );

		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '20' ), $this->shop->contact_tags( 'C9' ) );
	}

	public function test_a_refunded_order_does_not_hold_on_to_a_tag_the_crm_could_not_remove(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->buy( 50, 4, 2 );
		$this->buy( 51, 4, 2 );

		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 1 ) );
		$this->shop->crm->down = true;
		$this->shop->refund( 50 );
		$this->shop->crm->down = false;
		$this->shop->refund( 51 );

		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'C4' ) );
	}
}
