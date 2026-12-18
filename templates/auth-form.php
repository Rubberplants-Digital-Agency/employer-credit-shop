<?php
/**
 * Template partial: Email verification / auth form.
 *
 * Included by single-shop.php when authentication is required.
 * Four states: error, pending invite (show form), dropped session (cookies
 * blocked), or no invite at all.
 */

defined( 'ABSPATH' ) || exit;

$shop_id       = get_the_ID();
$employer_name = get_field( 'ecs_employer_name', $shop_id ) ?: get_the_title( $shop_id );
$logo_id       = get_field( 'ecs_employer_logo', $shop_id );
$logo_url      = $logo_id ? wp_get_attachment_image_url( $logo_id, 'medium' ) : '';

$pending_invite_id = ECS_Auth::pending_invite_id();
$auth_error        = ECS_Auth::get_auth_error();

// ECS_Auth strips the invite token from the URL and redirects with this marker
// in its place. Seeing the marker with no invite in the session means the
// handshake was fine but the session cookie did not survive the redirect —
// worth saying plainly, because "this shop requires an invitation" is baffling
// advice for someone who is holding one.
$session_dropped = ! $pending_invite_id && ! empty( $_GET[ ECS_Auth::QUERY_ARG_INVITE ] );
?>

<div class="ecs-auth-wrapper">
	<div class="ecs-auth-card">

		<?php // Header with employer branding. ?>
		<div class="ecs-auth-header">
			<?php if ( $logo_url ) : ?>
				<img src="<?php echo esc_url( $logo_url ); ?>" alt="<?php echo esc_attr( $employer_name ); ?>" class="ecs-auth-logo">
			<?php endif; ?>
			<h1 class="ecs-auth-employer"><?php echo esc_html( $employer_name ); ?></h1>
		</div>

		<?php if ( $auth_error ) : ?>

			<?php // Error state. ?>
			<div class="ecs-auth-message ecs-auth-message--error">
				<span class="dashicons dashicons-warning"></span>
				<p><?php echo esc_html( $auth_error ); ?></p>
			</div>

		<?php elseif ( $pending_invite_id ) : ?>

			<?php // Email verification form — a match logs the shopper straight in. ?>
			<div id="ecs-auth-form-state">
				<h2 class="ecs-auth-heading"><?php esc_html_e( 'Verify your email', 'employer-credit-shop' ); ?></h2>
				<p class="ecs-auth-subtext"><?php esc_html_e( 'Enter the email address your invitation was sent to.', 'employer-credit-shop' ); ?></p>

				<form id="ecs-auth-form" class="ecs-auth-form" autocomplete="off">
					<div class="ecs-auth-field">
						<input type="email" id="ecs-auth-email" name="email"
							placeholder="<?php esc_attr_e( 'Email address', 'employer-credit-shop' ); ?>"
							autocomplete="email" required>
					</div>

					<div id="ecs-auth-error" class="ecs-auth-inline-error" style="display:none;"></div>

					<button type="submit" id="ecs-auth-submit" class="ecs-auth-button">
						<?php esc_html_e( 'Enter shop', 'employer-credit-shop' ); ?>
					</button>
				</form>
			</div>

		<?php elseif ( $session_dropped ) : ?>

			<?php // Invite was valid, but the session cookie never came back. ?>
			<div class="ecs-auth-message ecs-auth-message--error">
				<span class="dashicons dashicons-warning"></span>
				<p><?php esc_html_e( 'Your browser blocked the cookie this shop needs to sign you in. Please accept cookies for this website, then open the link in your invite email again.', 'employer-credit-shop' ); ?></p>
			</div>

		<?php else : ?>

			<?php // No invite token, no error. ?>
			<div class="ecs-auth-message ecs-auth-message--info">
				<span class="dashicons dashicons-lock"></span>
				<p><?php esc_html_e( 'This shop requires an invitation. Please use the link from your invite email.', 'employer-credit-shop' ); ?></p>
				<p class="ecs-auth-hint"><?php esc_html_e( 'Do you have an invitation and still see this message? Then your browser is blocking cookies. Accept the cookies for this website and open the link in your invite email again.', 'employer-credit-shop' ); ?></p>
			</div>

		<?php endif; ?>

	</div>
</div>
