<?php
/**
 * Email template.
 *
 * Override it in your theme: your-theme/bidflex/email.php
 *
 * @package Bidflex
 *
 * @var array $args {
 *     @type string   $subject      Subject.
 *     @type string[] $paragraphs   Plain-text paragraphs.
 *     @type string   $button_url   Button URL ('' = no button).
 *     @type string   $button_label Button label.
 *     @type string   $site_name    Site name.
 * }
 */

defined( 'ABSPATH' ) || exit;
?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title><?php echo esc_html( $args['subject'] ); ?></title>
</head>
<body style="margin:0;padding:24px;background:#f4f4f5;font-family:Arial,Helvetica,sans-serif;color:#1f2933;">
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;margin:0 auto;background:#ffffff;border-radius:8px;">
		<tr>
			<td style="padding:32px;">
				<p style="margin:0 0 24px;font-size:14px;color:#52606d;"><?php echo esc_html( $args['site_name'] ); ?></p>
				<h1 style="margin:0 0 16px;font-size:20px;line-height:1.3;"><?php echo esc_html( $args['subject'] ); ?></h1>
				<?php foreach ( $args['paragraphs'] as $bidfx_paragraph ) : ?>
					<p style="margin:0 0 16px;font-size:16px;line-height:1.5;"><?php echo esc_html( $bidfx_paragraph ); ?></p>
				<?php endforeach; ?>
				<?php if ( '' !== $args['button_url'] ) : ?>
					<p style="margin:24px 0;">
						<a href="<?php echo esc_url( $args['button_url'] ); ?>" style="display:inline-block;padding:12px 24px;background:#1f2933;color:#ffffff;text-decoration:none;border-radius:6px;font-weight:bold;"><?php echo esc_html( $args['button_label'] ); ?></a>
					</p>
					<p style="margin:0;font-size:12px;color:#52606d;word-break:break-all;"><?php echo esc_html( $args['button_url'] ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
	</table>
</body>
</html>
