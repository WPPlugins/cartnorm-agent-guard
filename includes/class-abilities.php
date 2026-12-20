<?php
/**
 * Safe abilities of our own for the questions shop owners ask most — sales and stock — answered with
 * totals only, no customer data.
 *
 * @package Cartnorm\AgentGuard
 */

namespace Cartnorm\AgentGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Abilities.
 */
final class Abilities {

	const CATEGORY = 'cartnorm-guard';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register' ) );
	}

	/**
	 * Category.
	 */
	public static function category() {
		if ( function_exists( 'wp_register_ability_category' ) ) {
			wp_register_ability_category(
				self::CATEGORY,
				array(
					'label'       => __( 'Shop insights (Agent Guard)', 'cartnorm-agent-guard' ),
					'description' => __( 'Sales and stock totals without customer data.', 'cartnorm-agent-guard' ),
				)
			);
		}
	}

	/**
	 * Abilities.
	 */
	public static function register() {
		if ( ! function_exists( 'wp_register_ability' ) || ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		$meta = array(
			'annotations'  => array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
			'show_in_rest' => true,
			'mcp'          => array(
				'public' => true,
				'type'   => 'tool',
			),
		);
		wp_register_ability(
			'cartnorm-guard/store-report',
			array(
				'label'               => __( 'Sales report', 'cartnorm-agent-guard' ),
				'description'         => __( 'Revenue, number of paid orders, average order value, refunds and best-selling products for a period. Totals only, no customer data.', 'cartnorm-agent-guard' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'period' => array(
							'type'        => 'string',
							'enum'        => array( 'today', 'yesterday', 'last_7_days', 'last_30_days', 'this_month', 'last_month', 'this_year', 'custom' ),
							'default'     => 'last_30_days',
							'description' => 'Period of the report.',
						),
						'from'   => array(
							'type'        => 'string',
							'description' => 'Start date (YYYY-MM-DD) for period "custom".',
						),
						'to'     => array(
							'type'        => 'string',
							'description' => 'End date (YYYY-MM-DD) for period "custom", inclusive.',
						),
						'top'    => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 50,
							'default' => 10,
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => array( __CLASS__, 'store_report' ),
				'permission_callback' => function () {
					return current_user_can( 'view_woocommerce_reports' );
				},
				'meta'                => $meta,
			)
		);
		wp_register_ability(
			'cartnorm-guard/stock-alerts',
			array(
				'label'               => __( 'Stock alerts', 'cartnorm-agent-guard' ),
				'description'         => __( 'Products that are out of stock or below the low-stock threshold, with their stock level.', 'cartnorm-agent-guard' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'threshold' => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'description' => 'Low-stock threshold (default: the shop setting).',
						),
						'limit'     => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 200,
							'default' => 50,
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => array( __CLASS__, 'stock_alerts' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_products' ) || current_user_can( 'view_woocommerce_reports' );
				},
				'meta'                => $meta,
			)
		);
	}

	/**
	 * Start and end (timestamps, shop timezone) of a period.
	 *
	 * @param array $in Input.
	 * @return array [ from, to, label ]
	 */
	public static function range( array $in ) {
		$tz     = wp_timezone();
		$now    = new \DateTimeImmutable( 'now', $tz );
		$today  = $now->setTime( 0, 0 );
		$period = isset( $in['period'] ) ? (string) $in['period'] : 'last_30_days';
		switch ( $period ) {
			case 'today':
				$from = $today;
				$to   = $now;
				break;
			case 'yesterday':
				$from = $today->modify( '-1 day' );
				$to   = $today->modify( '-1 second' );
				break;
			case 'last_7_days':
				$from = $today->modify( '-6 days' );
				$to   = $now;
				break;
			case 'this_month':
				$from = $today->modify( 'first day of this month' );
				$to   = $now;
				break;
			case 'last_month':
				$from = $today->modify( 'first day of last month' );
				$to   = $today->modify( 'first day of this month' )->modify( '-1 second' );
				break;
			case 'this_year':
				$from = $today->setDate( (int) $today->format( 'Y' ), 1, 1 );
				$to   = $now;
				break;
			case 'custom':
				$f    = isset( $in['from'] ) ? \DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $in['from'], $tz ) : false;
				$t    = isset( $in['to'] ) ? \DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $in['to'], $tz ) : false;
				$from = $f ? $f : $today->modify( '-29 days' );
				$to   = $t ? $t->setTime( 23, 59, 59 ) : $now;
				break;
			default:
				$period = 'last_30_days';
				$from   = $today->modify( '-29 days' );
				$to     = $now;
		}
		return array( $from->getTimestamp(), $to->getTimestamp(), $period );
	}

	/**
	 * Sales report.
	 *
	 * @param array $in Input.
	 * @return array
	 */
	public static function store_report( $in = array() ) {
		$in                 = is_array( $in ) ? $in : array();
		list( $from, $to, $period ) = self::range( $in );
		$top                = isset( $in['top'] ) ? min( 50, max( 1, (int) $in['top'] ) ) : 10;
		$statuses           = wc_get_is_paid_statuses();
		$revenue            = 0.0;
		$count              = 0;
		$refunds            = 0.0;
		$items              = array();
		$page               = 1;
		$cap                = 5000;
		$truncated          = false;
		do {
			$ids = wc_get_orders(
				array(
					'status'       => $statuses,
					'date_created' => $from . '...' . $to,
					'limit'        => 200,
					'page'         => $page,
					'return'       => 'ids',
					'type'         => 'shop_order',
				)
			);
			foreach ( $ids as $oid ) {
				$order = wc_get_order( $oid );
				if ( ! $order ) {
					continue;
				}
				++$count;
				$revenue += (float) $order->get_total();
				$refunds += (float) $order->get_total_refunded();
				foreach ( $order->get_items() as $item ) {
					if ( ! $item instanceof \WC_Order_Item_Product ) {
						continue;
					}
					$pid = $item->get_product_id();
					if ( ! isset( $items[ $pid ] ) ) {
						$items[ $pid ] = array(
							'product_id' => $pid,
							'name'       => $item->get_name(),
							'quantity'   => 0,
							'revenue'    => 0.0,
						);
					}
					$items[ $pid ]['quantity'] += (int) $item->get_quantity();
					$items[ $pid ]['revenue']  += (float) $item->get_total();
				}
				if ( $count >= $cap ) {
					$truncated = true;
					break 2;
				}
			}
			++$page;
		} while ( count( $ids ) === 200 );
		usort(
			$items,
			function ( $a, $b ) {
				return $b['revenue'] <=> $a['revenue'];
			}
		);
		$dec   = wc_get_price_decimals();
		$items = array_map(
			function ( $r ) use ( $dec ) {
				$r['revenue'] = round( $r['revenue'], $dec );
				return $r;
			},
			array_slice( $items, 0, $top )
		);
		return array(
			'period'              => $period,
			'from'                => wp_date( 'Y-m-d', $from ),
			'to'                  => wp_date( 'Y-m-d', $to ),
			'currency'            => get_woocommerce_currency(),
			'orders'              => $count,
			'revenue'             => round( $revenue, $dec ),
			'refunds'             => round( $refunds, $dec ),
			'net_revenue'         => round( $revenue - $refunds, $dec ),
			'average_order_value' => $count ? round( $revenue / $count, $dec ) : 0,
			'top_products'        => $items,
			'truncated'           => $truncated,
			'note'                => $truncated ? 'Only the first 5000 orders of the period were counted.' : '',
		);
	}

	/**
	 * Stock alerts.
	 *
	 * @param array $in Input.
	 * @return array
	 */
	public static function stock_alerts( $in = array() ) {
		$in        = is_array( $in ) ? $in : array();
		$threshold = isset( $in['threshold'] ) ? max( 0, (int) $in['threshold'] ) : (int) get_option( 'woocommerce_notify_low_stock_amount', 2 );
		$limit     = isset( $in['limit'] ) ? min( 200, max( 1, (int) $in['limit'] ) ) : 50;
		$out       = array();
		$seen      = array();
		foreach ( wc_get_products( array( 'limit' => $limit, 'status' => 'publish', 'stock_status' => 'outofstock' ) ) as $p ) {
			$out[]                = self::stock_row( $p );
			$seen[ $p->get_id() ] = true;
		}
		$q = new \WP_Query(
			array(
				'post_type'      => array( 'product', 'product_variation' ),
				'post_status'    => 'publish',
				'posts_per_page' => $limit,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_key'       => '_stock', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- small, limited query.
				'orderby'        => 'meta_value_num',
				'order'          => 'ASC',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'   => '_manage_stock',
						'value' => 'yes',
					),
					array(
						'key'     => '_stock',
						'value'   => $threshold,
						'compare' => '<=',
						'type'    => 'NUMERIC',
					),
				),
			)
		);
		foreach ( $q->posts as $pid ) {
			$p = wc_get_product( $pid );
			if ( $p && ! isset( $seen[ $pid ] ) ) {
				$out[] = self::stock_row( $p );
			}
		}
		return array(
			'threshold' => $threshold,
			'count'     => count( $out ),
			'products'  => array_slice( $out, 0, $limit ),
		);
	}

	/**
	 * One product row.
	 *
	 * @param \WC_Product $p Product.
	 * @return array
	 */
	private static function stock_row( \WC_Product $p ) {
		return array(
			'product_id' => $p->get_id(),
			'name'       => $p->get_name(),
			'sku'        => $p->get_sku(),
			'stock'      => $p->managing_stock() ? $p->get_stock_quantity() : null,
			'status'     => $p->get_stock_status(),
			'edit_url'   => get_edit_post_link( $p->get_parent_id() ? $p->get_parent_id() : $p->get_id(), 'raw' ),
		);
	}
}
