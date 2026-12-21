<?php
/**
 * WooCommerce (and its Action Scheduler) after a move.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Compat;

use Zipline\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * What WooCommerce needs after its database moves:
 *
 * - Action Scheduler's claims belong to the old server's queue runners,
 *   which will never finish them. Claims are released (and its lock options
 *   deleted), so this site's runner picks pending actions up. Actions that
 *   were in progress are left for Action Scheduler's own timeout handling,
 *   so nothing runs twice.
 * - Permalinks for shop pages are rebuilt on the next request.
 * - High-performance order storage (HPOS): orders live in the wc_orders
 *   tables when it is on. If the setting is on but those tables did not come
 *   along, orders would look missing: that is reported.
 * - A copy of a shop can contact the real world: active webhooks post order
 *   data to other services, and scheduled subscription renewals charge
 *   customers. On a site that is not marked as production, they are counted
 *   and reported, so they can be paused before testing. Zipline does not
 *   change them itself: on a real move they are exactly what should carry on.
 */
final class WooCommerce implements PostProcessor {

	/**
	 * Scheduled actions that reach outside the site.
	 */
	private const OUTSIDE_HOOKS = array( 'woocommerce_deliver_webhook_async', 'woocommerce_scheduled_subscription_payment', 'woocommerce_scheduled_subscription_payment_retry' );

	/**
	 * Name for the log.
	 */
	public function name(): string {
		return 'WooCommerce';
	}

	/**
	 * Releases the queue, checks orders and warns about outside calls.
	 *
	 * @param Context $context What changed.
	 * @param Logger  $log     Log.
	 */
	public function run( Context $context, Logger $log ): void {
		$woo = null !== $context->option( 'woocommerce_version' ) || null !== $context->option( 'woocommerce_db_version' );

		if ( $context->has_table( 'actionscheduler_actions' ) ) {
			$released = $this->release_queue( $context );

			if ( $released > 0 ) {
				$log->info(
					sprintf(
						/* translators: %d: number of scheduled actions. */
						_n( 'Action Scheduler: released %d scheduled action claimed by the old server, so this site runs them.', 'Action Scheduler: released %d scheduled actions claimed by the old server, so this site runs them.', $released, 'zipline' ),
						$released
					)
				);
			}
		}

		if ( ! $woo ) {
			return;
		}

		$context->db->execute( 'DELETE FROM ' . $context->table( 'options' ) . " WHERE `option_name` = 'woocommerce_queue_flush_rewrite_rules'" );
		$context->db->execute( 'INSERT INTO ' . $context->table( 'options' ) . " (`option_name`, `option_value`, `autoload`) VALUES ('woocommerce_queue_flush_rewrite_rules', 'yes', 'yes')" );

		if ( 'yes' === $context->option( 'woocommerce_custom_orders_table_enabled' ) && ! $context->has_table( 'wc_orders' ) ) {
			$log->warning( __( 'WooCommerce is set to keep orders in its own tables (high-performance order storage), but the wc_orders tables are missing, so orders will look empty. Turn the setting off under WooCommerce › Settings › Advanced › Features, or move the site again with those tables.', 'zipline' ) );
		}

		if ( 'production' !== $context->environment ) {
			$this->warn_outside_calls( $context, $log );
		}
	}

	/**
	 * Releases claims of the old server's queue runners.
	 *
	 * @param Context $context What changed.
	 * @return int Actions released.
	 */
	private function release_queue( Context $context ): int {
		$released = $context->db->execute( 'UPDATE ' . $context->table( 'actionscheduler_actions' ) . " SET `claim_id` = 0 WHERE `claim_id` <> 0 AND `status` = 'pending'" );

		if ( $context->has_table( 'actionscheduler_claims' ) ) {
			$context->db->execute( 'DELETE FROM ' . $context->table( 'actionscheduler_claims' ) );
		}

		$context->db->execute( 'DELETE FROM ' . $context->table( 'options' ) . " WHERE SUBSTRING(`option_name`, 1, 22) = 'action_scheduler_lock_'" );

		return $released;
	}

	/**
	 * Reports webhooks and scheduled payments that would reach real services.
	 *
	 * @param Context $context What changed.
	 * @param Logger  $log     Log.
	 */
	private function warn_outside_calls( Context $context, Logger $log ): void {
		$webhooks = $context->has_table( 'wc_webhooks' ) ? (int) $context->db->value( 'SELECT COUNT(*) FROM ' . $context->table( 'wc_webhooks' ) . " WHERE `status` = 'active'" ) : 0;
		$payments = 0;

		if ( $context->has_table( 'actionscheduler_actions' ) ) {
			$payments = (int) $context->db->value(
				'SELECT COUNT(*) FROM ' . $context->table( 'actionscheduler_actions' ) . " WHERE `status` = 'pending' AND `hook` IN ('" . implode( "', '", self::OUTSIDE_HOOKS ) . "')"
			);
		}

		if ( $webhooks > 0 || $payments > 0 ) {
			$log->warning(
				sprintf(
					/* translators: 1: number of active webhooks, 2: number of scheduled deliveries or subscription payments. */
					_n( 'This copy of the shop can still reach real services: %1$d active webhook and %2$d scheduled deliveries or subscription payments. Pause the webhooks (WooCommerce › Settings › Advanced › Webhooks) and payment gateways before testing here.', 'This copy of the shop can still reach real services: %1$d active webhooks and %2$d scheduled deliveries or subscription payments. Pause the webhooks (WooCommerce › Settings › Advanced › Webhooks) and payment gateways before testing here.', $webhooks, 'zipline' ),
					$webhooks,
					$payments
				)
			);
		}
	}
}
