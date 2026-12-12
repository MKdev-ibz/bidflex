<?php
/**
 * Email sender.
 *
 * @package Bidflex
 */

namespace Bidflex\Emails;

use Bidflex\Frontend\Renderer;

defined( 'ABSPATH' ) || exit;

/**
 * Sends HTML emails with an overridable template (your-theme/bidflex/email.php).
 */
final class Mailer {

	/**
	 * Sends an email.
	 *
	 * @param string   $to        Recipient.
	 * @param string   $subject   Subject.
	 * @param string[] $paragraphs Plain-text paragraphs (escaped here).
	 * @param string   $button_url   Optional button URL.
	 * @param string   $button_label Optional button label.
	 */
	public static function send( string $to, string $subject, array $paragraphs, string $button_url = '', string $button_label = '' ): bool {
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
		 */
		$email = (array) apply_filters(
			'bidfx_email',
			array(
				'to'      => $to,
				'subject' => $subject,
				'html'    => $html,
			)
		);

		return wp_mail( $email['to'], $email['subject'], $email['html'], array( 'Content-Type: text/html; charset=UTF-8' ) );
	}
}
