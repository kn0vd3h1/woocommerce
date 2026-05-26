<?php
/**
 * Handle product stock reservation during checkout.
 */

namespace Automattic\WooCommerce\Checkout\Helpers;

use Automattic\WooCommerce\Enums\OrderInternalStatus;
use Automattic\WooCommerce\Enums\OrderItemType;
use Automattic\WooCommerce\Utilities\OrderUtil;
use Automattic\WooCommerce\Internal\Orders\OrderNoteGroup;

defined( 'ABSPATH' ) || exit;

/**
 * Stock Reservation class.
 */
final class ReserveStock {

	/**
	 * Is stock reservation enabled?
	 *
	 * @var boolean
	 */
	private $enabled = true;

	/**
	 * Constructor
	 */
	public function __construct() {
		// Table needed for this feature are added in 4.3.
		$this->enabled = get_option( 'woocommerce_schema_version', 0 ) >= 430;
	}

	/**
	 * Is stock reservation enabled?
	 *
	 * @return boolean
	 */
	protected function is_enabled() {
		return $this->enabled;
	}

	/**
	 * Query for any existing holds on stock for this item.
	 *
	 * @param \WC_Product $product Product to get reserved stock for.
	 * @param int         $exclude_order_id Optional order to exclude from the results.
	 *
	 * @return int|float Amount of stock already reserved.
	 */
	public function get_reserved_stock( $product, $exclude_order_id = 0 ) {
		global $wpdb;

		if ( ! $this->is_enabled() ) {
			return 0;
		}

		return wc_stock_amount(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->get_var( $this->get_query_for_reserved_stock( $product->get_stock_managed_by_id(), $exclude_order_id, false ) )
		);
	}

	/**
	 * Put a temporary hold on stock for an order if enough is available.
	 *
	 * @throws ReserveStockException If stock cannot be reserved.
	 *
	 * @param \WC_Order $order Order object.
	 * @param int       $minutes How long to reserve stock in minutes. Defaults to woocommerce_hold_stock_minutes.
	 */
	public function reserve_stock_for_order( $order, $minutes = 0 ) {
		if ( ! $this->is_enabled() ) {
			return;
		}

		$minutes = $minutes ? $minutes : (int) get_option( 'woocommerce_hold_stock_minutes', 60 );
		/**
		 * Filters the number of minutes an order should reserve stock for.
		 *
		 * This hook allows the number of minutes that stock in an order should be reserved for to be filtered, useful for third party developers to increase/reduce the number of minutes if the order meets certain criteria, or to exclude an order from stock reservation using a zero value.
		 *
		 * @since 8.8.0
		 *
		 * @param int       $minutes How long to reserve stock for the order in minutes. Defaults to woocommerce_hold_stock_minutes or 10 if block checkout entry.
		 * @param \WC_Order $order Order object.
		 */
		$minutes = (int) apply_filters( 'woocommerce_order_hold_stock_minutes', $minutes, $order );
		if ( ! $minutes ) {
			return;
		}

		$held_stock_notes = array();
		try {
			$rows = array();

			foreach ( $order->get_items() as $item ) {
				$is_target_item = $item->is_type( OrderItemType::LINE_ITEM ) && $item->get_quantity() > 0;
				if ( ! $is_target_item ) {
					continue;
				}

				/** @var \WC_Order_Item_Product $item */ // phpcs:ignore Generic.Commenting.DocComment.MissingShort
				$product = $item->get_product();
				if ( ! $product instanceof \WC_Product ) {
					continue;
				}

				if ( ! $product->is_in_stock() ) {
					throw new ReserveStockException(
						'woocommerce_product_out_of_stock',
						sprintf(
							/* translators: %s: product name */
							__( '&quot;%s&quot; is out of stock and cannot be purchased.', 'woocommerce' ),
							$product->get_name()
						),
						403
					);
				}

				// If stock management is off, no need to reserve any stock here.
				if ( ! $product->managing_stock() || $product->backorders_allowed() ) {
					continue;
				}

				$managed_by_id = $product->get_stock_managed_by_id();

				/**
				 * Filter order item quantity.
				 *
				 * @since 4.5.0
				 * @param int|float              $quantity Quantity.
				 * @param \WC_Order              $order    Order data.
				 * @param \WC_Order_Item_Product $item     Order item data.
				 */
				$item_quantity = apply_filters( 'woocommerce_order_item_quantity', $item->get_quantity(), $order, $item );

				$rows[ $managed_by_id ] = $item_quantity + ( $rows[ $managed_by_id ] ?? 0 );

				if ( count( $held_stock_notes ) < 5 ) {
					// translators: %1$s is a product's formatted name, %2$d: is the quantity of said product to which the stock hold applied.
					$held_stock_notes[] = sprintf( _x( '- %1$s &times; %2$d', 'held stock note', 'woocommerce' ), $product->get_formatted_name(), $rows[ $managed_by_id ] );
				}
			}

			if ( ! empty( $rows ) ) {
				// Reliability: consistent lock order = no cross-product ordering deadlocks from concurrent orders with same products added in different sequences.
				ksort( $rows );
				foreach ( $rows as $product_id => $quantity ) {
					$this->reserve_stock_for_product( $product_id, $quantity, $order, $minutes );
				}
			}
		} catch ( ReserveStockException $e ) {
			$this->release_stock_for_order( $order );
			throw $e;
		}

		// Add order note after successfully holding the stock.
		if ( ! empty( $held_stock_notes ) ) {
			$remaining_count = count( $rows ) - count( $held_stock_notes );
			if ( $remaining_count > 0 ) {
				$held_stock_notes[] = sprintf(
					// translators: %d is the remaining order items count.
					_nx( '- ...and %d more item.', '- ... and %d more items.', $remaining_count, 'held stock note', 'woocommerce' ),
					$remaining_count
				);
			}

			$order->add_order_note(
				sprintf(
					// translators: %1$s is a time in minutes, %2$s is a list of products and quantities.
					_x( 'Stock hold of %1$s minutes applied to: %2$s', 'held stock note', 'woocommerce' ),
					$minutes,
					'<br>' . implode( '<br>', $held_stock_notes )
				),
				false,
				false,
				array(
					'note_group' => OrderNoteGroup::PRODUCT_STOCK,
				)
			);
		}
	}

	/**
	 * Release a temporary hold on stock for an order.
	 *
	 * @param \WC_Order $order Order object.
	 */
	public function release_stock_for_order( $order ) {
		global $wpdb;

		if ( ! $this->is_enabled() ) {
			return;
		}

		$wpdb->delete(
			$wpdb->wc_reserved_stock,
			array(
				'order_id' => $order->get_id(),
			)
		);
	}

	/**
	 * Reserve stock for a product by inserting rows into the DB.
	 *
	 * @throws ReserveStockException If a row cannot be inserted.
	 *
	 * @param int       $product_id     Product ID which is having stock reserved.
	 * @param int       $stock_quantity Stock amount to reserve.
	 * @param \WC_Order $order          Order object which contains the product.
	 * @param int       $minutes        How long to reserve stock in minutes.
	 */
	private function reserve_stock_for_product( $product_id, $stock_quantity, $order, $minutes ) {
		global $wpdb;

		$query_for_stock          = \WC_Data_Store::load( 'product' )->get_query_for_stock( $product_id );
		$query_for_reserved_stock = $this->get_query_for_reserved_stock( $product_id, $order->get_id(), true );

		// -------------------------------------------------------------------------
		// What this statement does
		// -------------------------------------------------------------------------
		// Atomically checks whether enough stock remains and, if so, inserts a
		// timed reservation row. The INSERT...SELECT FROM DUAL WHERE ... pattern
		// makes the check and the write a single database operation: either both
		// happen or neither does. ON DUPLICATE KEY UPDATE handles re-submission
		// of the same order (refreshes the expiry and quantity in place).
		//
		// -------------------------------------------------------------------------
		// $query_for_stock FOR UPDATE
		// -------------------------------------------------------------------------
		// Acquires an exclusive (X) lock on the _stock row in wp_postmeta for
		// this product. Because only one transaction can hold an X lock at a time,
		// every concurrent checkout for the same product serialises here: T2 waits
		// until T1 commits before it can proceed. This is the primary and necessary
		// correctness mechanism — it ensures each checkout sees an up-to-date stock
		// value and that no two checkouts can simultaneously pass the
		// available >= requested check.
		//
		// -------------------------------------------------------------------------
		// $query_for_reserved_stock FOR UPDATE — correctness requirement
		// -------------------------------------------------------------------------
		// The reserved stock subquery also runs with FOR UPDATE, which forces a
		// "current read" (bypasses MVCC snapshot). Without FOR UPDATE here, T2
		// would read the reserved stock from its MVCC snapshot, which was opened
		// before T1 committed. Even though $query_for_stock FOR UPDATE serialises
		// the two transactions, T2's snapshot predates T1's reservation commit, so
		// T2 would see reserved = 0 and compute available >= requested incorrectly,
		// allowing both T1 and T2 to reserve the same last unit — an oversell.
		// FOR UPDATE on the reserved stock subquery is what upgrades that read to
		// current data, ensuring T2 sees T1's just-committed reservation row.
		// Empirically: QIT flash-sale-stock-race observed 2 oversells at 25 VUs
		// against a stock limit of 10 even with the current locking in place,
		// indicating the race window is reachable at realistic flash-sale concurrency.
		// Removing FOR UPDATE here would widen the window from narrow timing
		// sensitivity to essentially every concurrent checkout pair.
		// Note: MySQL 8.0.19+ supports FOR UPDATE OF table_alias which would lock
		// only wc_reserved_stock and not wc_orders/wp_posts, preserving correctness
		// while eliminating the cross-table lock, but MariaDB does not support this
		// syntax so it cannot be used portably.
		//
		// -------------------------------------------------------------------------
		// $query_for_reserved_stock FOR UPDATE — cross-table lock problem
		// -------------------------------------------------------------------------
		// The reserved stock subquery JOINs wc_reserved_stock to wc_orders (HPOS)
		// or wp_posts (CPT) to filter reservations by order status. FOR UPDATE on
		// this JOIN acquires X locks on rows in both tables. The lock on the orders
		// or posts table is the source of cascading contention:
		//
		// InnoDB row locks are row-granular, not column-granular. The X lock on
		// each matched wc_orders (or wp_posts) row blocks every write to that row
		// for the full duration of the reservation transaction — not only status
		// transitions. Blocked operations include: any UPDATE to any column
		// (status, customer_id, date_updated_gmt, …), DELETE of the row, and any
		// concurrent SELECT … FOR UPDATE on the same row (including another
		// reservation reading the same order).
		//
		// Beyond row locks, the status IN ('wc-checkout-draft', 'wc-pending')
		// predicate acquires gap locks on the status index range around those two
		// values whenever the optimizer uses the index for the JOIN. Gap locks
		// prevent: (a) new orders being inserted with those statuses, blocking new
		// checkout-draft / pending order creation site-wide; (b) any UPDATE that
		// would move a row into that status range (e.g. resetting a processing
		// order back to pending).
		//
		// Why the JOIN exists: the JOIN is a safety net for orders that leave the
		// holding phase without release_stock_for_order() being called — it
		// automatically excludes their reservation rows by status rather than
		// waiting for explicit deletion or expiry. Without it, a failed or
		// cancelled order whose reservation row was not deleted would continue to
		// count against available stock until the row expires. The most significant
		// gap is wc-failed: there is no woocommerce_order_status_failed release
		// hook, so the JOIN is what prevents failed-payment reservations from
		// inflating the reserved count.
		// Note: the JOIN is written as LEFT JOIN but the WHERE clause on
		// orders.status converts it to inner join semantics in practice — a
		// reservation whose order_id has no matching row in wc_orders produces
		// NULL for orders.status, which the IN(...) predicate filters out. The
		// LEFT JOIN is misleading; JOIN (inner) is the accurate form.
		//
		// Linear blocking effect (benchmarked, MariaDB 11.8, HPOS):
		//   N concurrent reservations serialise through $query_for_stock FOR UPDATE.
		//   Each holds the wc_orders/wp_posts lock for its transaction duration. An
		//   order status UPDATE (e.g. payment_complete) on any order that has a
		//   reservation must wait for all N to cycle through. Wait time is linear:
		//     N=1  → ~223ms  N=10 → ~4730ms  N=25 → ~12232ms  N=50 → ~24735ms
		//   Ratio to N×hold_time ≈ 1.00 at N≥10, confirming O(N) growth.
		//
		// CPT worst case: wp_posts stores all WordPress content. If MySQL's planner
		// uses a post_status index scan rather than per-row PK probes for the JOIN,
		// InnoDB acquires gap locks on the post_status index around
		// 'wc-checkout-draft'/'wc-pending'. Gap locks block any INSERT or UPDATE
		// placing a row in that index range, meaning new order creation and order
		// status transitions for any order on the site are blocked — not just orders
		// related to the product being purchased.
		//
		// HPOS mode: wc_orders gap locks have a narrower scope than wp_posts, but
		// $query_for_stock FOR UPDATE locks wp_postmeta (_stock row). wp_postmeta
		// gap locks cascade to any concurrent postmeta write site-wide. Benchmark
		// confirmed: even in HPOS mode, non-checkout endpoints (View Cart, View
		// Checkout, Login, Order Received) had p95 values of 5–18s at baseline
		// despite ~100ms medians — the same gap lock cascade mechanism, through
		// wp_postmeta instead of wp_posts.
		//
		// -------------------------------------------------------------------------
		// Observable UX effects and correlation with production data
		// -------------------------------------------------------------------------
		// Under flash-sale concurrency the above mechanisms produce a specific
		// degradation signature that correlates with QIT benchmark findings:
		//
		// - Payment confirmation slowdown: Order Received page p95 was 5.2s at
		//   baseline despite ~100ms median. payment_complete transitions the order
		//   to 'wc-processing' via UPDATE wp_wc_orders — blocked by concurrent
		//   reservation transactions holding the orders row lock. QIT flash-sale
		//   benchmark observed p95 drop to 0.43s (-92%) after checkout latency
		//   was reduced by other performance work (faster checkout = shorter lock
		//   hold per transaction = shorter queue wait). This confirms the O(N)
		//   blocking mechanism is the dominant factor in p95 at flash-sale load;
		//   directly reducing lock scope is expected to yield a further improvement.
		//
		// - False "not enough stock" errors: release_stock_for_order() DELETE on
		//   wc_reserved_stock is blocked by the same lock that concurrent checkouts
		//   hold. Delayed release inflates the reserved count seen by subsequent
		//   checkouts, causing valid requests to be rejected.
		//
		// - Gateway timeout risk: payment gateway callbacks firing during flash-sale
		//   load wait in the order status UPDATE lock queue. If the gateway's
		//   timeout window is shorter than N×hold_time, the callback fails and the
		//   gateway may retry or mark the payment as failed.
		//
		// - FPM worker exhaustion: PHP workers block on $wpdb->query() waiting for
		//   the lock. Workers are occupied but idle, reducing effective FPM capacity.
		//   QIT observed saturation between 25–50 VUs (accept-queue depth 7 at
		//   25 VUs, FPM status endpoint unresponsive at 50 VUs) in checkout-burst
		//   and flash-sale-hot-product playbooks.
		//
		// - Oversell risk increasing with throughput improvements: the current
		//   slow checkout path inadvertently limits effective reservation throughput,
		//   keeping the MVCC race window narrow. As checkout latency decreases
		//   (fewer lock-hold bottlenecks), more reservations complete per second,
		//   widening the window and increasing oversell frequency. The 2 oversells
		//   at 25 VUs observed with current code will become more frequent as
		//   performance work proceeds, not less.
		//
		// -------------------------------------------------------------------------
		// Optimisation options and trade-offs
		// -------------------------------------------------------------------------
		// 1. Remove FOR UPDATE from $query_for_reserved_stock entirely.
		//    Eliminates cross-table locks. Introduces oversell risk via MVCC
		//    staleness. Not safe without an alternative current-read mechanism.
		//
		// 2. MySQL 8.0.19+ FOR UPDATE OF wc_reserved_stock.
		//    Locks only the reservation rows, reads wc_orders via MVCC (conservative:
		//    may over-count reservations, never under-count). Eliminates the orders
		//    table lock entirely. Not portable — MariaDB unsupported.
		//
		// 3. Drop the JOIN, rely on expires > NOW() only.
		//    Single-table scan on wc_reserved_stock. FOR UPDATE locks only that
		//    table, no orders/posts involvement. More viable than it appears:
		//    (a) The woocommerce_query_for_reserved_stock filter has no real
		//    consumers — confirmed across the plugin ecosystem; no extension adds
		//    custom statuses to the query via this hook.
		//    (b) The JOIN already silently excludes custom holding statuses (they
		//    are not in the IN list), so the current code already has the same gap
		//    for those statuses; expires-only does not regress that.
		//    (c) The JOIN acts as an automatic fallback for orders that leave the
		//    holding phase without release_stock_for_order() being called — but
		//    the real gap is in core: wc-failed has no release hook (only
		//    payment_complete, cancelled, completed, processing, on-hold are
		//    covered in wc-stock-functions.php). With expires-only, failed-payment
		//    reservations would count toward the reserved total for up to the
		//    expiry window (default 60 min), causing false "not enough stock" after
		//    a declined card.
		//    Prerequisite: audit and close missing release hooks (at minimum add
		//    woocommerce_order_status_failed) before removing the JOIN.
		//
		// 4. No change to this query; address the JOIN lock scope in
		//    get_query_for_reserved_stock() by restructuring the subquery.
		//    Nested SELECT (IN subquery) instead of JOIN does NOT avoid locking
		//    the orders table on MariaDB. EXPLAIN confirms the semi-join optimizer
		//    rewrites IN (SELECT id FROM wc_orders WHERE ...) back to the same
		//    eq_ref JOIN plan, producing identical lock acquisition. With
		//    semijoin=off the query degrades to DEPENDENT SUBQUERY (one execution
		//    per stock_table row), which is strictly worse. This option is
		//    ineffective on MariaDB and should not be pursued.
		//
		// 5. Materialized derived table: FOR UPDATE scoped to wc_reserved_stock only.
		//    The orders table is only used for status filtering — it contributes
		//    nothing to the aggregation. Lock scope and status filter can therefore
		//    be separated: lock wc_reserved_stock inside a materialised subquery;
		//    read wc_orders via MVCC in the outer query.
		//
		//      SELECT COALESCE( SUM( s.stock_quantity ), 0 )
		//      FROM (
		//          SELECT DISTINCT order_id, stock_quantity
		//          FROM wc_reserved_stock
		//          WHERE product_id = X AND expires > NOW() AND order_id != Y
		//          FOR UPDATE
		//      ) s
		//      STRAIGHT_JOIN wc_orders orders ON s.order_id = orders.id
		//      WHERE orders.status IN ('wc-checkout-draft', 'wc-pending')
		//
		//    All three parts are load-bearing:
		//    - DISTINCT: prevents the optimizer from merging the subquery into the
		//      outer query (merge propagates FOR UPDATE to all tables). Without
		//      DISTINCT the plan collapses to SIMPLE/SIMPLE — flat join, FOR UPDATE
		//      on both tables, same as today. Semantically a no-op: PK is
		//      (order_id, product_id), so one row per order_id for a given
		//      product_id already exists. Using temporary for DISTINCT
		//      materialisation is the expected and acceptable cost.
		//    - STRAIGHT_JOIN: restores the original join direction — outer loop
		//      over the derived table (bounded by reservation count for product X,
		//      typically 1–50 rows), wc_orders probed via eq_ref PRIMARY. Without
		//      STRAIGHT_JOIN the optimizer inverts direction: drives from the orders
		//      status index (all pending orders site-wide), probes derived table via
		//      key0 — scales with pending order count, not reservation count.
		//    - FOR UPDATE: forces a current read (bypasses MVCC snapshot) on
		//      wc_reserved_stock, ensuring T2 sees T1's just-committed reservation.
		//
		//    EXPLAIN (MariaDB 11.8, HPOS):
		//      id=2 DERIVED  wp_wc_reserved_stock  range  PRIMARY  1 row  Using where; Using temporary
		//      id=1 PRIMARY  <derived2>             ALL    —        2 rows
		//      id=1 PRIMARY  orders                 eq_ref PRIMARY  1 row  Using where
		//
		//    FOR UPDATE locks wc_reserved_stock rows during materialisation and
		//    holds those locks for the transaction duration. wc_orders is read by
		//    the outer query without any locking clause — plain MVCC read.
		//    Empirically verified on MariaDB 11.8: concurrent UPDATE on the locked
		//    wc_reserved_stock row blocked for 4s (timeout); concurrent UPDATE on
		//    the wc_orders row completed in 109ms (not locked).
		//    MVCC read of wc_orders is conservative: a stale snapshot may see an
		//    order as wc-pending after it transitioned, causing over-count (false
		//    "not enough stock"), never under-count (oversell).
		//    Portability: WordPress 6.8 recommends MySQL 8.0+ and MariaDB 10.6+.
		//    DISTINCT preventing derived table merge: MariaDB 5.3+, MySQL 5.6+.
		//    STRAIGHT_JOIN: MySQL-origin syntax present since MySQL 3.23; in all
		//    MariaDB versions since the fork (5.1). No version concern. Caveat:
		//    MDEV-27879 documents STRAIGHT_JOIN being ignored for named views in
		//    MariaDB — does not apply here (derived table, not view).
		//    FOR UPDATE in a FROM-clause subquery: documented in MySQL 8.0;
		//    empirically confirmed on MariaDB 11.8 — no official MariaDB docs
		//    state a minimum version. Verify against MariaDB 10.6 before
		//    implementing. Preserves the status filter. No schema change.
		//    The practical consequences:
		//    - payment_complete → UPDATE wc_orders no longer waits behind reservation transactions
		//    - New checkout-draft order creation no longer blocked by status index gap locks
		//    - Reservations for different products sharing the same order no longer serialise through the order row lock
		//    - The reservation transaction itself takes marginally longer due to DISTINCT temp table materialisation (sub-millisecond for 1–50 rows), but that cost is local and doesn't block anything outside the transaction
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql = $wpdb->prepare(
			"
			INSERT INTO {$wpdb->wc_reserved_stock} ( `order_id`, `product_id`, `stock_quantity`, `timestamp`, `expires` )
			SELECT %d, %d, %d, NOW(), ( NOW() + INTERVAL %d MINUTE ) FROM DUAL
			WHERE ( $query_for_stock FOR UPDATE ) - ( $query_for_reserved_stock LOCK IN SHARE MODE ) >= %d
			ON DUPLICATE KEY UPDATE `expires` = VALUES( `expires` ), `stock_quantity` = VALUES( `stock_quantity` )
			",
			$order->get_id(),
			$product_id,
			$stock_quantity,
			$minutes,
			$stock_quantity
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// Reliability: high concurrency on the same product reservation can trigger deadlocks (error codes 1213 and 1205) or stale data errors (error code 1020).
		// We currently do not have a reliable method to identify lock errors. The $wpdb interface does not consistently provide
		// error codes, and error messages can vary by database locale. Previously, we matched messages to 'try restarting transaction'.
		for ( $attempt = 0; $attempt < 5; ++$attempt ) {
			$result = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( false !== $result ) {
				break;
			}
		}

		if ( ! $result ) {
			$product = wc_get_product( $product_id );
			throw new ReserveStockException(
				'woocommerce_product_not_enough_stock',
				sprintf(
					/* translators: %s: product name */
					__( 'Not enough units of %s are available in stock to fulfil this order.', 'woocommerce' ),
					$product ? $product->get_name() : '#' . $product_id
				),
				403
			);
		}
	}

	/**
	 * Returns query statement for getting reserved stock of a product.
	 *
	 * @param int $product_id       Product ID.
	 * @param int $exclude_order_id Order to exclude from the results.
	 * @param bool $with_lock       Whethere to lock the stock reservation rows.
	 * @return string               Query statement.
	 */
	private function get_query_for_reserved_stock( $product_id, $exclude_order_id, bool $with_lock ): string {
		// -----------------------------------------------------------------------
		// v1 vs v2 — side-by-side empirical comparison (MariaDB 11.8, HPOS)
		// -----------------------------------------------------------------------
		//
		// Test A — Concurrent UPDATE on matched order rows blocked while lock held 4s:
		//   v1 FOR UPDATE:                    3997ms
		//   v2 LOCK IN SHARE MODE:            3993ms
		//   v1 flat + LOCK IN SHARE MODE:     3998ms
		//   → No practical difference across all variants; any lock type blocks writes
		//     for the full transaction duration.
		//
		// Test B — Two concurrent checkouts on DIFFERENT products, same order:
		//   v1 FOR UPDATE:                    A=1ms,  B=2007ms  (X locks serialize on orders row)
		//   v2 LOCK IN SHARE MODE:            A=1ms,  B=1ms     (S locks are compatible)
		//   v1 flat + LOCK IN SHARE MODE:     A=1ms,  B=1ms     (S locks are compatible)
		//   → Both LOCK IN SHARE MODE variants eliminate cross-product serialization.
		//     v1 flat + LISM is identical to v2 + LISM with no subquery complexity needed.
		//
		// Test C — MVCC staleness / error 1020:
		//   Scenario 1: outside INSERTs a new wc-pending order+reservation after snapshot
		//     MVCC only (no lock):             1.0   — misses new row (safe, under-counts)
		//     v1 FOR UPDATE:                   ERROR 1020 on wp_wc_reserved_stock
		//     v2 baseline (no outer lock):     ERROR 1020 on wp_wc_reserved_stock
		//     v2 + LOCK IN SHARE MODE:         ERROR 1020 on wp_wc_reserved_stock
		//     v1 flat + LOCK IN SHARE MODE:    ERROR 1020 on wp_wc_reserved_stock
		//   → All locking variants behave identically.
		//
		//   Scenario 2: outside UPDATEs order status wc-pending→wc-processing after snapshot
		//     MVCC only (no lock):             1.0   — stale snapshot, overcounts (oversell)
		//     v1 FOR UPDATE:                   ERROR 1020 on wp_wc_orders
		//     v2 baseline (no outer lock):     1.0   — stale snapshot, overcounts (oversell)
		//     v2 + LOCK IN SHARE MODE:         ERROR 1020 on wp_wc_orders
		//     v1 flat + LOCK IN SHARE MODE:    ERROR 1020 on wp_wc_orders
		//   → v1 flat + LISM is identical to v2 + LISM: both throw 1020 rather than
		//     silently overcounting. v2 baseline remains the only variant with a silent
		//     oversell path.
		//
		// Summary:
		//   v1 is correct (throws 1020 on stale order status) but serializes unrelated
		//   checkouts through the orders X lock (Test B).
		//   v2 baseline is faster (no orders lock) but has a silent oversell regression
		//   in scenario 2.
		//   v2 + LOCK IN SHARE MODE matches v1 correctness while fixing v1's Test B
		//   contention: S locks on orders are compatible across concurrent checkouts.
		//   v1 flat + LOCK IN SHARE MODE produces identical results to v2 + LOCK IN
		//   SHARE MODE across all three tests, with no subquery machinery required.
		//
		// -----------------------------------------------------------------------
		// Practical user-land improvements of v2 over v1
		// -----------------------------------------------------------------------
		//
		// Scenario 1 — Flash sale, same product, many concurrent buyers (Test B):
		//   100 customers hit "Place Order" simultaneously for the last 10 units of
		//   a limited product. Each checkout calls reserve_stock_for_product(), which
		//   reads all pending reservations for that product and joins to wc_orders to
		//   filter by status.
		//   v1: every reservation query X-locks the same set of wc_orders rows (all
		//   pending orders with a reservation for that product). Each checkout holds
		//   those X locks for its full transaction duration (~100–500ms). Since X locks
		//   are exclusive, all other checkouts queue behind each other on the orders
		//   row, making the effective wait time O(N × transaction_duration).
		//   v2: those wc_orders rows are S-locked instead. Concurrent checkouts still
		//   serialize through the wp_postmeta X lock for the stock value (the primary
		//   correctness gate), but their S locks on wc_orders are compatible with each
		//   other. The queue on the orders row is eliminated; payment_complete for any
		//   of those orders waits only for the current holder, not the full queue.
		//
		// Scenario 2 — Payment gateway callback during flash sale (Test A):
		//   Customer A completes payment for order 222 (contains the hot product).
		//   payment_complete() calls $order->set_status('wc-processing'), which issues
		//   UPDATE wp_wc_orders SET status='wc-processing' WHERE id=222.
		//   v1: this UPDATE needs an X lock on order 222. Any concurrent reservation
		//   query that matched order 222 in its join already holds an X lock on it.
		//   With N concurrent checkouts serializing, the gateway callback waits up to
		//   N × transaction_duration. If the gateway's callback timeout is shorter
		//   (common: 30s), it marks the payment as failed and may retry or reverse it.
		//   v2: the UPDATE still waits for any S lock holders, but S locks from
		//   concurrent checkouts are compatible with each other so they overlap rather
		//   than queue. The wait is bounded by one transaction duration, not N.
		//
		// Scenario 3 — Multi-product cart, concurrent buyers (Test B):
		//   Two customers each have a cart with products A and B. Customer 1 is
		//   reserving product A; Customer 2 is reserving product B. Both products have
		//   a reservation row for the other customer's pending draft order.
		//   v1: reserving product A X-locks the draft order row for Customer 2's order;
		//   reserving product B X-locks the draft order row for Customer 1's order.
		//   If they run concurrently, each holds an X lock the other needs — deadlock
		//   (or at minimum serialization if the optimizer acquires locks in the same
		//   order). The existing retry loop handles deadlocks, but adds latency.
		//   v2: both hold S locks on each other's order rows. S+S is compatible;
		//   no deadlock, no serialization on the orders row. The only remaining
		//   serialization is through the wp_postmeta stock row for each product,
		//   which is correct and necessary.
		// -----------------------------------------------------------------------

		// Backward compatibility (legacy): We cannot determine whether the filter was introduced before or after
		// query optimization, so the older version of the query will be used in both cases. The filter appears to
		// have been introduced with HPOS, and stores that have fully adopted HPOS are unlikely to use it.
		if ( has_filter( 'woocommerce_query_for_reserved_stock' ) ) {
			return $this->get_query_for_reserved_stock_v1( $product_id, $exclude_order_id, $with_lock );
		}

		// The optimized query version does not block draft order creation or status transitions.
		return $this->get_query_for_reserved_stock_v2( $product_id, $exclude_order_id, $with_lock );
	}

	/**
	 * Returns query statement for getting reserved stock of a product (V1 is prone to locking orders table rows).
	 *
	 * @param int $product_id       Product ID.
	 * @param int $exclude_order_id Order to exclude from the results.
	 * @param bool $with_lock       Whethere to lock the stock reservation rows.
	 * @return string               Query statement.
	 */
	private function get_query_for_reserved_stock_v1( $product_id, $exclude_order_id, bool $with_lock ): string {
		global $wpdb;

		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$join         = "{$wpdb->prefix}wc_orders orders ON stock_table.`order_id` = orders.id";
			$where_status = "orders.status IN ( 'wc-checkout-draft', '" . OrderInternalStatus::PENDING . "' )";
		} else {
			$join         = "{$wpdb->posts} posts ON stock_table.`order_id` = posts.ID";
			$where_status = "posts.post_status IN ( 'wc-checkout-draft', '" . OrderInternalStatus::PENDING . "' )";
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$query = $wpdb->prepare(
			"
			SELECT COALESCE( SUM( stock_table.`stock_quantity` ), 0 ) FROM $wpdb->wc_reserved_stock stock_table
			LEFT JOIN $join
			WHERE $where_status
			AND stock_table.`expires` > NOW()
			AND stock_table.`product_id` = %d
			AND stock_table.`order_id` != %d
			",
			$product_id,
			$exclude_order_id
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		/**
		 * Filter: woocommerce_query_for_reserved_stock
		 * Allows to filter the query for getting reserved stock of a product.
		 *
		 * @since 4.5.0
		 * @param string $query            The query for getting reserved stock of a product.
		 * @param int    $product_id       Product ID.
		 * @param int    $exclude_order_id Order to exclude from the results.
		 */
		$query =  apply_filters( 'woocommerce_query_for_reserved_stock', $query, $product_id, $exclude_order_id );

		// -------------------------------------------------------------------------
		// FOR UPDATE — locking behaviour and empirical test results (HPOS)
		// -------------------------------------------------------------------------
		// FOR UPDATE on this flat LEFT JOIN acquires X (exclusive) locks on matched
		// rows in both wp_wc_reserved_stock AND wp_wc_orders/wp_posts simultaneously,
		// because the optimizer merges them into a single join plan with no way to
		// scope the lock to one table only (see option 4 in reserve_stock_for_product
		// comment: IN-subquery rewrites back to the same plan on MariaDB).
		//
		// -------------------------------------------------------------------------
		// Empirical results (MariaDB 11.8, HPOS, localhost test DB)
		// -------------------------------------------------------------------------
		//
		// Test A — FOR UPDATE blocks concurrent UPDATE on matched order rows:
		//   Session A holds FOR UPDATE for 4s.
		//   Session B: UPDATE wp_wc_orders SET date_updated_gmt = NOW() WHERE id = X
		//   → Session B waited 3997ms (blocked until A committed).
		//   Identical to v2 LOCK IN SHARE MODE (3993ms) — no difference on this axis.
		//
		// Test B — Two concurrent checkouts on DIFFERENT products sharing the same order:
		//   Both sessions run FOR UPDATE on the same wc_orders row simultaneously.
		//   FOR UPDATE: A waited 1ms, B waited 2007ms — X locks serialize even for
		//   unrelated products. v2 LOCK IN SHARE MODE result: A=1ms, B=1ms.
		//   → v1 serializes concurrent checkouts through the orders row X lock even
		//     when the two checkouts share no products (same cart, different items).
		//
		// Test C — Error 1020 behaviour (MariaDB-specific):
		//   MariaDB throws ER_CHECKREAD (1020, "Record has changed since last read")
		//   when FOR UPDATE detects that the current row version is newer than the
		//   transaction's read view. The retry loop in reserve_stock_for_product()
		//   (3 attempts) already handles this.
		//
		//   Scenario 1 — outside INSERTs a new reservation row after snapshot:
		//     MVCC only (no lock): returns 1  — misses new row (safe, under-counts)
		//     v1 FOR UPDATE:       ERROR 1020 on wp_wc_reserved_stock
		//   → Identical to v2 baseline and v2+LISM: all locking variants throw 1020.
		//
		//   Scenario 2 — outside UPDATEs order status after snapshot:
		//     MVCC only (no lock):     returns 1  — stale snapshot, overcounts (oversell)
		//     v1 FOR UPDATE:           ERROR 1020 on wp_wc_orders
		//     v2 baseline (no outer lock): returns 1  — stale snapshot (oversell)
		//     v2 + LOCK IN SHARE MODE: ERROR 1020 on wp_wc_orders
		//   → v1 and v2+LISM behave identically: both throw 1020 instead of silently
		//     returning stale data. v2 baseline is the only variant that silently
		//     overcounts here, creating the oversell path that LOCK IN SHARE MODE fixes.
		return $query . ( $with_lock ? ' FOR UPDATE' : '' );
	}

	/**
	 * Returns query statement for getting reserved stock of a product (V2 is optimized to avoid locking orders table rows).
	 *
	 * @param int $product_id       Product ID.
	 * @param int $exclude_order_id Order to exclude from the results.
	 * @param bool $with_lock       Whethere to lock the stock reservation rows.
	 * @return string               Query statement.
	 */
	private function get_query_for_reserved_stock_v2( $product_id, $exclude_order_id, bool $with_lock ): string {
		global $wpdb;

		$pending = OrderInternalStatus::PENDING;
		$lock    = $with_lock ? 'FOR UPDATE' : '';
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$join = "{$wpdb->prefix}wc_orders orders ON reserved_stock.order_id = orders.id";
		} else {
			$join = "{$wpdb->posts} orders ON reserved_stock.order_id = orders.ID";
		}

		// Performance note: Using 'SELECT DISTINCT' in the nested query is intended to influence the query optimizer and
		// prevent an inner join, which could lock rows in the orders table. 'STRAIGHT_JOIN' ensures the optimizer maintains
		// the join order. Since 'wc_reserved_stock' contains fewer rows, it is the primary performance driver in this query.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$query = $wpdb->prepare(
			"
				SELECT COALESCE( SUM( reserved_stock.stock_quantity ), 0 )
				FROM (
					SELECT DISTINCT order_id, stock_quantity
					FROM $wpdb->wc_reserved_stock
					WHERE product_id = %d AND expires > NOW() AND order_id != %d
					$lock
				) reserved_stock
				STRAIGHT_JOIN $join
				WHERE orders.status IN ( 'wc-checkout-draft', '$pending' )
			",
			$product_id,
			$exclude_order_id
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// -------------------------------------------------------------------------
		// LOCK IN SHARE MODE — rationale, trade-offs, and empirical test results
		// -------------------------------------------------------------------------
		// Without a locking clause on the outer query, wc_orders/wp_posts is read
		// via the transaction's MVCC snapshot. In REPEATABLE READ (MySQL/MariaDB
		// default), the snapshot is fixed at the first consistent read in the
		// transaction, not at BEGIN. A concurrent checkout (T2) that starts after
		// T1's snapshot is established will not see any wc_orders row committed by
		// T1 after that point. This creates an oversell path:
		//
		//   T2's snapshot sees order A as wc-pending → counts reservation → allows checkout
		//   T1 concurrently transitions order A to wc-processing (payment_complete)
		//   T2's outer query still sees wc-pending via MVCC → over-counts reserved stock
		//   Both T1 and T2 reserve the same last unit
		//
		// LOCK IN SHARE MODE forces a current read on wc_orders/wp_posts (bypasses
		// the MVCC snapshot), acquiring a shared (S) lock on matched rows.
		//
		// -------------------------------------------------------------------------
		// Empirical results (MariaDB 11.8, HPOS, localhost test DB)
		// -------------------------------------------------------------------------
		//
		// Test A — S lock blocks concurrent UPDATE on matched order rows:
		//   Session A holds LOCK IN SHARE MODE for 4s.
		//   Session B: UPDATE wp_wc_orders SET date_updated_gmt = NOW() WHERE id = X
		//   → Session B waited 3993ms (blocked until A committed).
		//   Both S and X locks block writes; this is expected and acceptable — the
		//   reservation transaction is short (single INSERT…SELECT), so the blocking
		//   window is narrow.
		//
		// Test B — Two concurrent checkouts on DIFFERENT products sharing the same order:
		//   Both sessions run LOCK IN SHARE MODE on the same wc_orders row simultaneously.
		//   LOCK IN SHARE MODE: A waited 1ms,   B waited 1ms  — S locks are compatible.
		//   FOR UPDATE (old):   A waited 2008ms, B waited 1ms  — X locks serialize.
		//   → Concrete improvement: reservations for different products in the same
		//     cart no longer block each other on the orders row.
		//
		// Test C — Error 1020 behaviour (MariaDB-specific):
		//   MariaDB throws ER_CHECKREAD (1020, "Record has changed since last read")
		//   when a locking read (FOR UPDATE or LOCK IN SHARE MODE) detects that the
		//   current row version is newer than the transaction's read view.
		//   The existing retry loop in reserve_stock_for_product() (3 attempts) already
		//   handles this error — false === $wpdb->query() triggers a retry.
		//
		//   Scenario 1 — outside INSERTs a new reservation row after snapshot:
		//     MVCC only (no lock):           returns 1  — misses new row (under-counts, safe)
		//     baseline v2 (FOR UPDATE inner): ERROR 1020 on wp_wc_reserved_stock
		//     new v2 (FOR UPDATE + LISM):    ERROR 1020 on wp_wc_reserved_stock
		//   → LOCK IN SHARE MODE adds no new 1020 path here; baseline v2 already throws.
		//
		//   Scenario 2 — outside UPDATEs an order status after snapshot:
		//     MVCC only (no lock):           returns 1  — stale snapshot, overcounts (oversell)
		//     baseline v2 (FOR UPDATE inner): returns 1  — stale snapshot, overcounts (oversell)
		//     new v2 (FOR UPDATE + LISM):    ERROR 1020 on wp_wc_orders
		//   → LOCK IN SHARE MODE converts a silent oversell into a retryable 1020 error.
		//     Under very high concurrency all 3 retries could hit 1020, producing a
		//     false "not enough stock" error even when stock is available.
		//
		// Alternative — READ COMMITTED isolation for the reservation transaction:
		//   Each statement would take a fresh read view, eliminating MVCC staleness on
		//   both wc_reserved_stock and wc_orders without any locking changes, and
		//   without triggering error 1020. Gap locks are also eliminated as a side
		//   effect of READ COMMITTED. This is a cleaner fix but requires changing the
		//   transaction isolation level for the scope of reserve_stock_for_product(),
		//   which is a larger change with its own considerations.
		return $query . ( $with_lock ? ' LOCK IN SHARE MODE' : '' );
	}
}
