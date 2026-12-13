<?php
/**
 * Email sender.
 *
 * @package Bidflex
 */

namespace Bidflex\Emails;

use Bidflex\Auction\Auction;

use Bidflex\Frontend\Renderer;

defined( 'ABSPATH' ) || exit;

/**
 * Sends HTML emails with an overridable template (your-theme/bidflex/email.php).
 */
final class Mailer {

	/**
	 * Sends one of the plugin emails, unless it was turned off in the settings.
	 *
	 * @param string   $id           Email ID (see Catalog).
	 * @param string   $to           Recipient.
	 * @param string   $subject      Subject.
	 * @param string[] $paragraphs   Plain-text paragraphs (escaped here).
	 * @param string   $button_url   Optional button URL.
	 * @param string   $button_label Optional button label.
	 * @param ?Auction $auction      Auction the email is about, if any.
	 */
	public static function send_email( string $id, string $to, string $subject, array $paragraphs, string $button_url = '', string $button_label = '', ?Auction $auction = null ): bool {
		if ( ! Catalog::enabled( $id ) ) {
			return false;
		}

		/**
		 * Filters the content of a plugin email before it is built. Return false to skip it.
		 *
		 * @param array{subject:string,paragraphs:string[],button_url:string,button_label:string}|false $content Content.
		 * @param string       $id      Email ID (see Catalog).
		 * @param Auction|null $auction Auction the email is about.
		 * @param string       $to      Recipient.
		 */
		$content = apply_filters(
			'bidfx_email_content',
			array(
				'subject'      => $subject,
				'paragraphs'   => $paragraphs,
				'button_url'   => $button_url,
				'button_label' => $button_label,
			),
			$id,
			$auction,
			$to
		);
		if ( ! is_array( $content ) ) {
			return false;
		}

		return self::send(
			$to,
			(string) ( $content['subject'] ?? $subject ),
			array_map( 'strval', (array) ( $content['paragraphs'] ?? $paragraphs ) ),
			(string) ( $content['button_url'] ?? '' ),
			(string) ( $content['button_label'] ?? '' ),
			$id
		);
	}

	/**
	 * Sends an email.
	 *
	 * @param string   $to           Recipient.
	 * @param string   $subject      Subject.
	 * @param string[] $paragraphs   Plain-text paragraphs (escaped here).
	 * @param string   $button_url   Optional button URL.
	 * @param string   $button_label Optional button label.
	 * @param string   $id           Email ID, passed to the filter.
	 */
	public static function send( string $to, string $subject, array $paragraphs, string $button_url = '', string $button_label = '', string $id = '' ): bool {
		if ( ! is_email( $to ) ) {
			return false;
		}

		$html = Renderer::template(
			'email',
			array(
				'subject'      => $subject,
				'paragraphs'   => $paragraphs,
				'button_url'   => $button_url,
				'button_label' => $button_label,
				'site_name'    => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			)
		);

		/**
		 * Filters an email before sending it.
		 *
		 * @param array{to:string,subject:string,html:string} $email Email.
		 * @param string                                      $id    Email ID (see Catalog).
		 */
		$email = (array) apply_filters(
			'bidfx_email',
			array(
				'to'      => $to,
				'subject' => $subject,
				'html'    => $html,
			),
			$id
		);

		return wp_mail( $email['to'], $email['subject'], $email['html'], array( 'Content-Type: text/html; charset=UTF-8' ) );
	}
}
