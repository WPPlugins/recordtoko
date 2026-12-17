<?php
/**
 * The scan app's look at a record's Discogs listing (0.7.7): is it still for
 * sale there, and did a Discogs buyer get a copy the shop has not taken off
 * its stock yet? Only ever reads, asks once, never waits for long, and keeps
 * to a share of the requests Discogs allows a minute: whatever goes wrong,
 * the sale goes on, with "not checked" on the card. What an answer means is
 * decided in DiscogsVerdict.
 *
 * The same read carries the record's price and grades on Discogs, which are
 * followed the way the daily run does it (ReconcileRunner::followListingPrice()
 * and, since 0.8.1, followListingGrades()), so the card and a sticker that is
 * printed show the price and the grade of now.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use RecordToko\DiscogsClient;
use RecordToko\FairScan\DiscogsBudget;
use RecordToko\FairScan\DiscogsVerdict;

final class RTFS_Discogs {
	/** Seconds to wait for Discogs: next to a card, before a sale is booked, before a sticker is printed. */
	const WAIT = array(
		'card'  => 3,
		'sale'  => 2,
		'print' => 2,
	);
	/** Seconds an answer is good for, and for a sale. */
	const KEEP      = 15;
	const SALE_KEEP = 10;
	/** Seconds a copy seen sold on Discogs is remembered for a seller who sells it all the same: see last_sold(). */
	const SOLD_KEEP = 86400;
	/** Seconds the listing may take for a sale to wait for the orders as well. */
	const QUICK = 1.5;
	/** Requests a minute at most, and how many of them a print leaves to sales. */
	const PER_MINUTE   = 20;
	const PRINT_LEAVES = 5;
	/** Records per PDF whose price and grades are read first (0.8.1: whatever the price on the sticker), and the seconds for all of them together. */
	const PRINT_MAX  = 10;
	const PRINT_TIME = 3.0;
	/** The newest orders read. */
	const ORDERS = 25;

	/** @var array<int,array> product id => listing just read, whose price and grades wait for the sale to be booked */
	private static $read = array();

	/**
	 * What is known without asking Discogs: none (nothing to ask), unchecked
	 * (it cannot be asked now) or pending (check() will ask).
	 */
	public static function expected( WC_Product $product ): array {
		if ( (int) $product->get_meta( '_recordtoko_listing_id' ) <= 0 || ! $product->managing_stock() || (int) $product->get_stock_quantity() <= 0 ) {
			return DiscogsVerdict::none();
		}
		$closed = self::closed();
		return '' === $closed ? DiscogsVerdict::pending() : DiscogsVerdict::unchecked( $closed );
	}

	/**
	 * A DiscogsVerdict on this record.
	 *
	 * @param string $moment 'card' (the app shows the record) or 'sale' (it is being booked)
	 * @param bool   $forced the seller was shown that the copy sold on Discogs and sells it here all the same
	 */
	public static function check( WC_Product $product, string $moment, bool $forced = false ): array {
		$verdict = self::look( $product, $moment );
		return $forced && 'unchecked' === $verdict['state'] ? self::last_sold( $product ) ?? $verdict : $verdict;
	}

	/**
	 * What the seller was shown, when Discogs cannot be read a second time:
	 * the copy sold there, and that is now sold twice. Without this the sale
	 * would be booked as any other, and nobody told to cancel that order.
	 */
	private static function last_sold( WC_Product $product ): ?array {
		try {
			$listing_id = (int) $product->get_meta( '_recordtoko_listing_id' );
			$kept       = get_transient( 'rtfs_dc_sold_' . $listing_id );
			return is_array( $kept ) ? DiscogsVerdict::fromRead( $kept['listing'], self::shop( $product, $listing_id ), $kept['orders'], $kept['at'] ) : null;
		} catch ( \Throwable $e ) {
			return null; // a look never stops a sale
		}
	}

	/** Remembers a copy that sold on Discogs and that the shop still has (last_sold()); forgets it once that is over. */
	private static function keep_sold( int $listing_id, array $read, ?array $orders, array $verdict ): void {
		if ( 'sold' !== $verdict['state'] || $verdict['unbooked'] < 1 ) {
			delete_transient( 'rtfs_dc_sold_' . $listing_id );
			return;
		}
		$order = null === $orders ? null : DiscogsVerdict::findOrder( $orders, $listing_id );
		set_transient(
			'rtfs_dc_sold_' . $listing_id,
			array(
				'listing' => $read['listing'],
				'orders'  => null === $order ? null : array( $order ),
				'at'      => $read['at'],
			),
			self::SOLD_KEEP
		);
	}

	/** check(), by what Discogs answers now. */
	private static function look( WC_Product $product, string $moment ): array {
		$expected = self::expected( $product );
		if ( 'pending' !== $expected['state'] ) {
			return $expected;
		}
		$listing_id = (int) $product->get_meta( '_recordtoko_listing_id' );
		try {
			/**
			 * Filters how old (in seconds) the last look at Discogs may be for a sale (0.7.7).
			 *
			 * @param int $seconds
			 */
			$keep = 'sale' === $moment ? (int) apply_filters( 'rtfs_discogs_sale_cache', self::SALE_KEEP ) : self::KEEP;
			$read = self::listing( $listing_id, $keep, self::WAIT[ $moment ] );
			if ( '' !== $read['problem'] ) {
				return DiscogsVerdict::unchecked( $read['problem'] );
			}
			$shop   = self::shop( $product, $listing_id );
			$orders = DiscogsVerdict::needsOrders( $read['listing'], $shop ) && ( 'sale' !== $moment || $read['took'] < self::QUICK )
				? self::orders( self::WAIT[ $moment ] )
				: null;
			$verdict = DiscogsVerdict::fromRead( $read['listing'], $shop, $orders, $read['at'] );
			self::keep_sold( $listing_id, $read, $orders, $verdict );
			if ( 'sold' === $verdict['state'] && $verdict['auto_book'] && in_array( $verdict['booked'], array( 'no', 'unknown' ), true ) ) {
				RecordToko_Sync_Scheduler::orders_soon(); // the shop takes that sale off now, not at its next poll
			}
			if ( $read['fresh'] ) {
				self::$read[ (int) $product->get_id() ] = $read['listing'];
				if ( 'sale' !== $moment ) {
					self::follow_listings();
				}
			}
			return $verdict;
		} catch ( \Throwable $e ) {
			return DiscogsVerdict::unchecked( 'no_answer' ); // a look never stops a sale
		}
	}

	/** rtfs_after_sell and rtfs_after_undo: the next look at this record is a new one. */
	public static function forget( int $product_id ): void {
		$product = RTFS_Products::get( $product_id );
		if ( null !== $product ) {
			$listing_id = (int) $product->get_meta( '_recordtoko_listing_id' );
			delete_transient( 'rtfs_dc_l_' . $listing_id );
			delete_transient( 'rtfs_dc_sold_' . $listing_id );
		}
	}

	/**
	 * Is a copy that comes back from a scan's sale owed to a Discogs buyer?
	 * Only when the order check came for the Discogs sale the scan clashed
	 * with and found no copy left to take off the stock (counted_none_left()),
	 * and that sale still stands: the listing it was sold on, as read just
	 * before the undo (before_undo()), is still Sold. Anything else there
	 * (For Sale again: its order was cancelled; Draft; gone) owes nobody the
	 * copy. Not read (Discogs did not answer, or may not be asked now): it
	 * stands, as the order check left it.
	 *
	 * @param array $conflict the conflict kept with the scan (ScanLog::conflict())
	 * @param int   $sold_at  when the scan's sale was booked
	 */
	public static function found_none_left( WC_Product $product, array $conflict, int $sold_at ): bool {
		return self::counted_none_left( $product, $conflict ) && false !== self::still_sold( self::listing_at( $product, $sold_at ) );
	}

	/**
	 * Before an undo takes the sale lock (0.7.7), so nobody waits for it: the
	 * listing a sale found_none_left() may count as owed was sold on is read,
	 * once and as a sale reads it (the same wait, within the same requests a
	 * minute). Only ever reads; whatever goes wrong, the undo goes on.
	 *
	 * @param array $conflict the conflict kept with the scan (ScanLog::conflict())
	 * @param int   $sold_at  when the scan's sale was booked
	 */
	public static function before_undo( WC_Product $product, array $conflict, int $sold_at ): void {
		try {
			$listing_id = self::listing_at( $product, $sold_at );
			if ( $listing_id > 0 && '' === self::closed() && self::counted_none_left( $product, $conflict ) ) {
				/** This filter is documented in look(). */
				self::listing( $listing_id, (int) apply_filters( 'rtfs_discogs_sale_cache', self::SALE_KEEP ), self::WAIT['sale'] );
			}
		} catch ( \Throwable $e ) {
			return; // a look never stops an undo
		}
	}

	/**
	 * Before the undo of a record that left with a customer here while the
	 * shop's copy had gone to a Discogs buyer (0.7.7), before the sale lock:
	 * the listing that buyer's sale was on, kept with the scan, is read once,
	 * as before_undo() reads one. Only ever reads; whatever goes wrong, the
	 * undo goes on.
	 */
	public static function before_taking_back( int $listing_id ): void {
		try {
			if ( $listing_id > 0 && '' === self::closed() ) {
				/** This filter is documented in look(). */
				self::listing( $listing_id, (int) apply_filters( 'rtfs_discogs_sale_cache', self::SALE_KEEP ), self::WAIT['sale'] );
			}
		} catch ( \Throwable $e ) {
			return; // a look never stops an undo
		}
	}

	/**
	 * Does the Discogs sale on this listing still stand (0.7.7)? Not when the
	 * listing was read just now (before_taking_back()) and is no longer Sold:
	 * For Sale again (its order was cancelled), Draft, or gone. Not read
	 * (Discogs did not answer, or may not be asked now): it stands.
	 */
	public static function sale_stands( int $listing_id ): bool {
		return false !== self::still_sold( $listing_id );
	}

	/** Whether the listing is Sold, by a read of the last KEEP seconds; null: none. */
	private static function still_sold( int $listing_id ): ?bool {
		$kept = $listing_id > 0 ? get_transient( 'rtfs_dc_l_' . $listing_id ) : false;
		if ( ! is_array( $kept ) || (int) ( $kept['at'] ?? 0 ) < time() - self::KEEP ) {
			return null;
		}
		return 'Sold' === (string) ( $kept['listing']['status'] ?? '' );
	}

	/**
	 * The listing the record was linked to when a sale was booked at $at: the
	 * first link archived since (by the daily run, or when the record followed
	 * the copies Discogs split off its listing), else the one it has now.
	 */
	private static function listing_at( WC_Product $product, int $at ): int {
		$history = json_decode( (string) $product->get_meta( '_recordtoko_listing_history' ), true );
		foreach ( is_array( $history ) ? $history : array() as $entry ) {
			$detached = is_array( $entry ) ? strtotime( (string) ( $entry['detached_at'] ?? '' ) ) : false;
			if ( false !== $detached && $detached >= $at ) {
				return (int) ( $entry['listing_id'] ?? 0 );
			}
		}
		return (int) $product->get_meta( '_recordtoko_listing_id' );
	}

	/**
	 * Did the order check come for the Discogs sale a scan clashed with, and
	 * find no copy left to take off the stock (SyncEngine::soldTwice())? By
	 * RecordToko's own bookkeeping, without asking Discogs. A sale that did
	 * take a copy (took_since) has what it is owed.
	 *
	 * @param array $conflict the conflict kept with the scan (ScanLog::conflict())
	 */
	private static function counted_none_left( WC_Product $product, array $conflict ): bool {
		$listing_id = (int) $product->get_meta( '_recordtoko_listing_id' );
		$shop       = self::shop( $product, $listing_id );
		$sales      = (int) $product->get_meta( '_recordtoko_sales_since' );
		$took       = (int) $product->get_meta( '_recordtoko_took_since' );
		if ( ! $shop['auto_book'] || ( $sales > 0 && $took >= $sales ) ) {
			return false;
		}
		if ( null === $conflict['order'] || null === $conflict['at'] ) {
			return $sales > $took; // which order it was is not known
		}
		$order = array(
			'id'      => $conflict['order'],
			'created' => gmdate( 'c', $conflict['at'] ),
		);
		return 'yes' === DiscogsVerdict::booked( $shop, $listing_id, array( $order ), $order );
	}

	/**
	 * The shop follows the prices and grades read in this request. After a
	 * sale it is the last thing done: a price or grade that changed means a
	 * product to save, and the sale itself goes by the price the buyer saw.
	 */
	public static function follow_listings(): void {
		$read       = self::$read;
		self::$read = array();
		foreach ( $read as $product_id => $listing ) {
			$product = RTFS_Products::get( $product_id );
			if ( null !== $product && (int) $product->get_stock_quantity() > 0 ) {
				self::follow_listing( $product, $listing );
			}
		}
	}

	/**
	 * Right before stickers are put in a PDF: the Discogs price, grades and
	 * location of each record that gets one, as they are now, when the
	 * sticker carries any of them (0.8.2: StickerLayout::needsDiscogsRead()). The print does
	 * not wait for it: a long list, a Discogs that does not answer or a busy
	 * minute prints what the shop has. A phone asks for the PDF before the tap
	 * on Print, and may do so again at the tap: within KEEP seconds that is
	 * one read.
	 *
	 * @param int[] $ids
	 */
	public static function before_print( array $ids ): void {
		$ids = array_values( array_unique( $ids ) );
		if ( count( $ids ) > self::PRINT_MAX || ! RTFS_Products::sticker_layout()->needsDiscogsRead( RTFS_Products::price_mode() ) ) {
			return; // 0.8.2: no price, grading or location on the sticker, nothing to read for it
		}
		if ( ! self::follows_discogs() || '' !== self::closed() ) {
			return;
		}
		$until = microtime( true ) + self::PRINT_TIME;
		try {
			foreach ( $ids as $id ) {
				$product    = RTFS_Products::get( $id );
				$listing_id = $product ? (int) $product->get_meta( '_recordtoko_listing_id' ) : 0;
				if ( $listing_id <= 0 || ! RTFS_Rest::may_use( $product ) ) {
					continue;
				}
				$left = (int) floor( $until - microtime( true ) );
				if ( $left < 1 ) {
					return;
				}
				$read = self::listing( $listing_id, self::KEEP, min( self::WAIT['print'], $left ), self::PRINT_LEAVES );
				if ( '' !== $read['problem'] ) {
					return;
				}
				if ( $read['fresh'] ) {
					self::follow_listing( $product, $read['listing'] );
				}
			}
		} catch ( \Throwable $e ) {
			return; // the print goes on
		}
	}

	/**
	 * Does the shop follow Discogs, and not just now in the daily run? That
	 * run has read many prices and grades already: one followed in between
	 * would go back to what it was, until the next day.
	 */
	private static function follows_discogs(): bool {
		return '1' === RecordToko_Sync_Scheduler::sync_settings()['enabled_pull'] && null === ( new RecordToko_Reconcile_Cursor_Store() )->cursor();
	}

	/**
	 * The price (a listing For Sale), then the grades and the location (one
	 * not sold, 0.8.2) of a listing just read, each as the daily run follows it. Both are written
	 * with the shop muted, as in the daily run: what comes from Discogs is
	 * not sent back there. Each on its own: one that fails leaves the other,
	 * and neither stops what the read was for.
	 */
	private static function follow_listing( WC_Product $product, array $listing ): void {
		if ( ! self::follows_discogs() ) {
			return;
		}
		$status     = (string) ( $listing['status'] ?? '' );
		$product_id = (int) $product->get_id();
		$listing_id = (int) $product->get_meta( '_recordtoko_listing_id' );
		$reconciler = null;
		$muted      = RecordToko_Order_Listener::$suppress;
		try {
			if ( 'For Sale' === $status ) {
				try {
					RecordToko_Order_Listener::$suppress = true;
					$reconciler                          = recordtoko_container()['reconciler'];
					$reconciler->followListingPrice( $product_id, $listing_id, $listing );
				} catch ( \Throwable $e ) {
					self::log_failure( $listing_id, 'scan app: the Discogs price could not be brought up to date (%s)', $e );
				}
			}
			if ( 'Sold' !== $status ) {
				try {
					RecordToko_Order_Listener::$suppress = true; // again: a write before may have let go of it
					$reconciler                          = $reconciler ?? recordtoko_container()['reconciler'];
					$reconciler->followListingGrades( $product_id, $listing_id, $listing );
				} catch ( \Throwable $e ) {
					self::log_failure( $listing_id, 'scan app: the media/sleeve condition could not be brought up to date (%s)', $e );
				}
			}
			// Where it is stored (0.8.2): a record just put in another crate gets that crate on its sticker.
			try {
				RecordToko_Order_Listener::$suppress = true;
				$reconciler                          = $reconciler ?? recordtoko_container()['reconciler'];
				$reconciler->followListingPlace( $product_id, $listing_id, $listing );
			} catch ( \Throwable $e ) {
				self::log_failure( $listing_id, 'scan app: the storage location could not be brought up to date (%s)', $e );
			}
		} finally {
			RecordToko_Order_Listener::$suppress = $muted;
		}
	}

	/**
	 * One line in the Sync log: what the scan app could not bring up to date.
	 *
	 * @param string $format one of RecordToko_Log_Text's formats, %s the error
	 */
	private static function log_failure( int $listing_id, string $format, \Throwable $e ): void {
		( new RecordToko_WP_Change_Logger() )->log( 'RTK-' . $listing_id, 'fair-scan-check', sprintf( $format, $e->getMessage() ) );
	}

	/** Why the app cannot look at Discogs now: no_token, paused, token or off; '' when it can. */
	private static function closed(): string {
		if ( '' === (string) get_option( 'recordtoko_token', '' ) ) {
			return 'no_token';
		}
		if ( array() !== RecordToko_Sync_Scheduler::account_change() ) {
			return 'paused';
		}
		if ( RecordToko_Sync_Scheduler::token_refused() > 0 ) {
			return 'token';
		}
		return self::per_minute() <= 0 ? 'off' : '';
	}

	private static function per_minute(): int {
		/**
		 * Filters how many Discogs requests a minute the scan app may make (0.7.7); 0 turns its look at Discogs off.
		 *
		 * @param int $requests
		 */
		return (int) apply_filters( 'rtfs_discogs_checks_per_minute', self::PER_MINUTE );
	}

	/** What the shop knows about this record, for DiscogsVerdict::fromRead(). */
	private static function shop( WC_Product $product, int $listing_id ): array {
		$settings = RecordToko_Sync_Scheduler::sync_settings();
		$state    = new RecordToko_Sync_State_Store();
		return array(
			'stock'            => (int) $product->get_stock_quantity(),
			'listing_status'   => (string) $product->get_meta( '_recordtoko_listing_status' ),
			'split_waiting'    => DiscogsVerdict::splitWaiting( (string) $state->get( 'splits_waiting' ), $listing_id ),
			'auto_book'        => '1' === $settings['enabled_pull'] && '1' !== $settings['practice_pull'],
			'offline_sold_out' => '1' === ( $settings['offline_sold_out'] ?? '0' ),
			'orders_seen'      => (array) json_decode( (string) $state->get( 'orders_seen' ), true ),
			'orders_read_at'   => (int) $state->get( 'orders_read_at' ),
			'orders_retry'     => (array) json_decode( (string) $state->get( 'orders_retry' ), true ),
		);
	}

	/**
	 * The listing, at most $keep seconds old.
	 *
	 * @param int $leave requests to leave to others this minute
	 * @return array{listing: array, at: int, fresh: bool, took: float, problem: string}
	 *         problem: '' or the reason it could not be read (DiscogsVerdict::unchecked())
	 */
	private static function listing( int $listing_id, int $keep, int $wait, int $leave = 0 ): array {
		$key  = 'rtfs_dc_l_' . $listing_id;
		$kept = get_transient( $key );
		if ( is_array( $kept ) && $kept['at'] >= time() - $keep ) {
			return $kept + array(
				'fresh'   => false,
				'took'    => 0.0,
				'problem' => '',
			);
		}
		$began = microtime( true );
		$read  = self::ask(
			static function ( DiscogsClient $client ) use ( $listing_id ): array {
				$listing = $client->getListingOnce( $listing_id );
				// Only what is needed (the grades since 0.8.1, where it is stored since 0.8.2), and the id that was asked for.
				return array( 'id' => $listing_id ) + array_intersect_key( $listing, array_flip( array( 'status', 'quantity', 'price', 'original_price', 'condition', 'sleeve_condition', 'location', 'posted' ) ) );
			},
			$wait,
			$leave
		);
		if ( 'gone' === $read['kind'] ) {
			$read = array(
				'kind' => 'ok',
				'data' => array(
					'id'     => $listing_id,
					'status' => 'Deleted',
				),
			);
		}
		$out = array(
			'listing' => $read['data'],
			'at'      => time(),
		);
		if ( 'ok' === $read['kind'] ) {
			set_transient( $key, $out, self::KEEP );
		}
		return $out + array(
			'fresh'   => true,
			'took'    => microtime( true ) - $began,
			'problem' => 'ok' === $read['kind'] ? '' : $read['kind'],
		);
	}

	/** @return array|null the newest orders, without anything about their buyers; null when they could not be read */
	private static function orders( int $wait ): ?array {
		$kept = get_transient( 'rtfs_dc_orders' );
		if ( is_array( $kept ) && $kept['at'] >= time() - self::KEEP ) {
			return $kept['orders'];
		}
		$read = self::ask(
			static function ( DiscogsClient $client ): array {
				return array_map(
					static function ( array $order ): array {
						$items = array();
						foreach ( (array) ( $order['items'] ?? array() ) as $item ) {
							$items[] = array( 'id' => (int) ( $item['id'] ?? 0 ) );
						}
						return array(
							'id'      => (string) ( $order['id'] ?? '' ),
							'status'  => (string) ( $order['status'] ?? '' ),
							'created' => (string) ( $order['created'] ?? '' ),
							'items'   => $items,
						);
					},
					$client->getRecentOrdersOnce( self::ORDERS )
				);
			},
			$wait
		);
		if ( 'ok' !== $read['kind'] ) {
			return null;
		}
		set_transient(
			'rtfs_dc_orders',
			array(
				'orders' => $read['data'],
				'at'     => time(),
			),
			self::KEEP
		);
		return $read['data'];
	}

	/**
	 * One request, if this minute still has one.
	 *
	 * @param callable $question gets the client, returns the answer
	 * @return array{kind: string, data: array} kind: ok, gone, busy, token or no_answer
	 */
	private static function ask( callable $question, int $wait, int $leave = 0 ): array {
		$now   = time();
		$count = 'rtfs_dc_n_' . (int) floor( $now / MINUTE_IN_SECONDS );
		$sent  = (int) get_transient( $count );
		if ( ! DiscogsBudget::allow( $now, $sent, self::per_minute() - $leave, (int) get_transient( 'rtfs_dc_backoff' ) ) ) {
			return array(
				'kind' => 'busy',
				'data' => array(),
			);
		}
		set_transient( $count, $sent + 1, 2 * MINUTE_IN_SECONDS );
		$client = new DiscogsClient(
			new RecordToko_WP_Transport( $wait ),
			(string) get_option( 'recordtoko_token', '' ),
			RecordToko_Sync_Scheduler::user_agent(),
			static function () {
				throw new RuntimeException( 'the scan app does not wait for Discogs' );
			}
		);
		RecordToko_Sync_Scheduler::guard_client( $client, new RecordToko_Sync_State_Store() );
		$data = array();
		try {
			$data = $question( $client );
			$kind = 'ok';
		} catch ( \RecordToko\NotFoundException $e ) {
			$kind = 'gone';
		} catch ( \RecordToko\AuthException $e ) {
			$kind = 'token';
		} catch ( \RecordToko\RateLimitedException $e ) {
			$kind = 'busy';
		} catch ( \Throwable $e ) {
			$kind = 'no_answer';
		}
		$rest = DiscogsBudget::backoffAfter( $kind, $client->lastRemaining(), time() );
		if ( $rest > 0 ) {
			set_transient( 'rtfs_dc_backoff', $rest, 2 * MINUTE_IN_SECONDS );
		}
		return array(
			'kind' => $kind,
			'data' => $data,
		);
	}
}
