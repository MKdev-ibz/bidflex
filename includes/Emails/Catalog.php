<?php
/**
 * List of the emails the plugin sends.
 *
 * @package Bidflex
 */

namespace Bidflex\Emails;

use Bidflex\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Email IDs, labels and on/off state.
 */
final class Catalog {

	/**
	 * Emails grouped by recipient: group label => [ id => description ].
	 *
	 * @return array<string,array<string,string>>
	 */
	public static function groups(): array {
		$groups = array(
			__( 'Bidders', 'bidflex' )        => array(
				'won'              => __( 'You won (with the payment link, if there is one)', 'bidflex' ),
				'payment_reminder' => __( 'Payment reminder', 'bidflex' ),
				'payment_expired'  => __( 'Payment deadline expired', 'bidflex' ),
				'payment_received' => __( 'Payment received', 'bidflex' ),
				'payment_refunded' => __( 'Payment refunded', 'bidflex' ),
				'outbid'           => __( 'You have been outbid (forward auction)', 'bidflex' ),
				'lost'             => __( 'You did not win (forward auction)', 'bidflex' ),
				'ending_soon'      => __( 'The auction ends soon (to everyone who has taken part or follows it)', 'bidflex' ),
				'started'          => __( 'An auction you follow has started', 'bidflex' ),
			),
			__( 'Providers', 'bidflex' )      => array(
				'lower_offer'     => __( 'There is a lower offer (reverse auction)', 'bidflex' ),
				'offer_won'       => __( 'Your offer has won / has been chosen', 'bidflex' ),
				'offer_lost'      => __( 'Your offer was not chosen', 'bidflex' ),
				'offers_declined' => __( 'Closed without choosing any offer (open offers)', 'bidflex' ),
			),
			__( 'Administration', 'bidflex' ) => array(
				'admin_won'              => __( 'Auction won, pending payment', 'bidflex' ),
				'admin_ended'            => __( 'Auction ended without payment (unsold, awarded or pending your choice)', 'bidflex' ),
				'admin_payment_expired'  => __( 'Payment not received in time', 'bidflex' ),
				'admin_payment_received' => __( 'Payment received', 'bidflex' ),
				'admin_unexpected_payment' => __( 'Unexpected payment (paid twice or with another amount)', 'bidflex' ),
			),
		);

		/**
		 * Filters the list of emails shown in the settings.
		 *
		 * @param array<string,array<string,string>> $groups Group label => [ id => description ].
		 */
		return (array) apply_filters( 'bidfx_email_catalog', $groups );
	}

	/**
	 * All email IDs.
	 *
	 * @return string[]
	 */
	public static function ids(): array {
		$ids = array();
		foreach ( self::groups() as $emails ) {
			$ids = array_merge( $ids, array_keys( (array) $emails ) );
		}
		return $ids;
	}

	/**
	 * Whether an email is enabled. Every email is on unless it was turned off.
	 *
	 * @param string $id Email ID ('' = always on).
	 */
	public static function enabled( string $id ): bool {
		$enabled = '' === $id || ! in_array( $id, (array) Settings::get( 'emails_off' ), true );

		/**
		 * Filters whether an email is sent.
		 *
		 * @param bool   $enabled Whether it is on.
		 * @param string $id      Email ID.
		 */
		return (bool) apply_filters( 'bidfx_email_enabled', $enabled, $id );
	}
}
