<?php
/**
 * Admin metabox for managing invites on the Shop CPT.
 */

defined( 'ABSPATH' ) || exit;

class ECS_Admin_Invite {

	public function __construct() {
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
		add_action( 'save_post_shop', array( $this, 'save_invite_message' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		// AJAX handlers.
		add_action( 'wp_ajax_ecs_create_invites', array( $this, 'ajax_create_invites' ) );
		add_action( 'wp_ajax_ecs_resend_invite', array( $this, 'ajax_resend_invite' ) );
		add_action( 'wp_ajax_ecs_delete_invite', array( $this, 'ajax_delete_invite' ) );
		add_action( 'wp_ajax_ecs_revoke_invite', array( $this, 'ajax_revoke_invite' ) );
		add_action( 'wp_ajax_ecs_reset_invite', array( $this, 'ajax_reset_invite' ) );
		add_action( 'wp_ajax_ecs_load_invites', array( $this, 'ajax_load_invites' ) );
		add_action( 'wp_ajax_ecs_save_invite_message', array( $this, 'ajax_save_invite_message' ) );
	}

	/* --------------------------------------------------------
	 * Meta box registration
	 * ------------------------------------------------------ */

	public function add_meta_box(): void {
		add_meta_box(
			'ecs_invites',
			__( 'Invites', 'employer-credit-shop' ),
			array( $this, 'render_meta_box' ),
			'shop',
			'normal',
			'default'
		);
	}

	/* --------------------------------------------------------
	 * Assets
	 * ------------------------------------------------------ */

	public function enqueue_assets( string $hook ): void {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen || 'shop' !== $screen->post_type ) {
			return;
		}

		wp_enqueue_style(
			'ecs-admin-invite',
			ECS_PLUGIN_URL . 'assets/css/admin-invite.css',
			array(),
			ECS_VERSION
		);
		wp_enqueue_style(
			'ecs-admin-modal',
			ECS_PLUGIN_URL . 'assets/css/admin-modal.css',
			array(),
			ECS_VERSION
		);
		wp_enqueue_script(
			'ecs-admin-modal',
			ECS_PLUGIN_URL . 'assets/js/admin-modal.js',
			array( 'jquery' ),
			ECS_VERSION,
			true
		);

		wp_enqueue_script(
			'ecs-admin-invite',
			ECS_PLUGIN_URL . 'assets/js/admin-invite.js',
			array( 'jquery', 'ecs-admin-modal' ),
			ECS_VERSION,
			true
		);

		wp_localize_script( 'ecs-admin-invite', 'ecsAdmin', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'ecs_admin_invites' ),
			'shopId'  => get_the_ID(),
			'i18n'    => array(
				'sending'        => __( 'Saving…', 'employer-credit-shop' ),
				'saveAndSend'    => __( 'Save and send', 'employer-credit-shop' ),
				'saveOnly'       => __( 'Save only', 'employer-credit-shop' ),
				'created'        => __( 'invited', 'employer-credit-shop' ),
				'skipped'        => __( 'skipped (already invited)', 'employer-credit-shop' ),
				'resent'         => __( 'Invite resent successfully.', 'employer-credit-shop' ),
				'confirmResend'  => __( 'Resend invite email?', 'employer-credit-shop' ),
				'confirmDelete'  => __( 'Are you sure you want to delete this invite?', 'employer-credit-shop' ),
				'confirmRevoke'  => __( 'Are you sure? This user has already activated their account.', 'employer-credit-shop' ),
				'revoked'        => __( 'Invite revoked. The user has been reset to invited status.', 'employer-credit-shop' ),
				'resetTitle'        => __( 'Reset invite', 'employer-credit-shop' ),
				'resetBody'         => __( 'Reset this employee back to invited? This <strong>regenerates their invite link</strong> and clears their order link. If the order still exists and is not cancelled, it will be cancelled.', 'employer-credit-shop' ),
				'resetConfirmLabel' => __( 'Reset', 'employer-credit-shop' ),
				'resetCancelLabel'  => __( 'Cancel', 'employer-credit-shop' ),
				'resetResendLabel'  => __( 'Also send a new invite email', 'employer-credit-shop' ),
				'resetDone'         => __( 'Invite reset. The employee can now choose again.', 'employer-credit-shop' ),
				'error'          => __( 'Something went wrong. Please try again.', 'employer-credit-shop' ),
			),
		) );
	}

	/* --------------------------------------------------------
	 * Metabox render
	 * ------------------------------------------------------ */

	public function render_meta_box( \WP_Post $post ): void {
		$shop_id        = $post->ID;
		$counts         = ECS_Invite::get_counts( $shop_id );
		$token_balance  = (int) get_field( 'ecs_token_balance', $shop_id );
		$invite_message = get_post_meta( $shop_id, 'ecs_invite_message', true );

		echo '<div id="ecs-invites-metabox">';

		// Notices container.
		echo '<div id="ecs-notices"></div>';

		// Invite email message.
		$this->render_invite_message( $invite_message );

		// Stats bar.
		$this->render_stats_bar( $counts );

		// Add invites form.
		$this->render_add_form( $token_balance );

		// Invite list (loaded via AJAX).
		echo '<div id="ecs-invites-list"></div>';

		echo '</div>';
	}

	/* --------------------------------------------------------
	 * Save invite message
	 * ------------------------------------------------------ */

	public function save_invite_message( int $post_id ): void {
		if ( ! isset( $_POST['ecs_invite_message_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( $_POST['ecs_invite_message_nonce'], 'ecs_save_invite_message' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! ECS_Capabilities::can_manage_shop( $post_id ) ) {
			return;
		}

		$message = sanitize_textarea_field( $_POST['ecs_invite_message'] ?? '' );
		update_post_meta( $post_id, 'ecs_invite_message', $message );
	}

	/* --------------------------------------------------------
	 * Render helpers
	 * ------------------------------------------------------ */

	private function render_invite_message( string $message ): void {
		wp_nonce_field( 'ecs_save_invite_message', 'ecs_invite_message_nonce' );
		?>
		<div class="ecs-invite-message-field" style="margin-bottom:16px;">
			<label for="ecs-invite-message" style="display:block;margin-bottom:4px;font-weight:600;">
				<?php esc_html_e( 'Invite Email Message', 'employer-credit-shop' ); ?>
			</label>
			<p class="description" style="margin:0 0 6px;"><?php esc_html_e( 'Optional personalized message from the employer, shown in the invite email.', 'employer-credit-shop' ); ?></p>
			<textarea id="ecs-invite-message" name="ecs_invite_message" rows="3" style="width:100%;"><?php echo esc_textarea( $message ); ?></textarea>
			<button type="button" class="button" id="ecs-save-invite-message" style="margin-top:8px;">
				<?php esc_html_e( 'Save message', 'employer-credit-shop' ); ?>
			</button>
			<span id="ecs-invite-message-saved" style="display:none;margin-left:8px;color:#00a32a;font-size:13px;"><?php esc_html_e( 'Saved!', 'employer-credit-shop' ); ?></span>
		</div>
		<?php
	}

	private function render_stats_bar( array $counts ): void {
		?>
		<div class="ecs-stats-bar">
			<div class="ecs-stat">
				<span class="ecs-stat__label"><?php esc_html_e( 'Total', 'employer-credit-shop' ); ?></span>
				<span class="ecs-stat__value" id="ecs-count-total"><?php echo esc_html( $counts['total'] ); ?></span>
			</div>
			<div class="ecs-stat ecs-stat--invited">
				<span class="ecs-stat__label"><?php esc_html_e( 'Invited', 'employer-credit-shop' ); ?></span>
				<span class="ecs-stat__value" id="ecs-count-invited"><?php echo esc_html( $counts['invited'] ); ?></span>
			</div>
			<div class="ecs-stat ecs-stat--active">
				<span class="ecs-stat__label"><?php esc_html_e( 'Active', 'employer-credit-shop' ); ?></span>
				<span class="ecs-stat__value" id="ecs-count-active"><?php echo esc_html( $counts['active'] ); ?></span>
			</div>
			<div class="ecs-stat ecs-stat--completed">
				<span class="ecs-stat__label"><?php esc_html_e( 'Completed', 'employer-credit-shop' ); ?></span>
				<span class="ecs-stat__value" id="ecs-count-completed"><?php echo esc_html( $counts['completed'] ); ?></span>
			</div>
		</div>
		<?php
	}

	private function render_add_form( int $token_balance ): void {
		?>
		<div class="ecs-add-invites">
			<h3><?php esc_html_e( 'Add Invites', 'employer-credit-shop' ); ?></h3>

			<textarea id="ecs-invite-emails" rows="5"
				placeholder="<?php esc_attr_e( 'Enter email addresses — one per line, or separated by commas or semicolons', 'employer-credit-shop' ); ?>"></textarea>

			<div class="ecs-add-invites__actions">
				<button type="button" class="button button-primary" id="ecs-send-invites">
					<?php esc_html_e( 'Save and send', 'employer-credit-shop' ); ?>
				</button>

				<label>
					<input type="checkbox" id="ecs-send-emails" checked>
					<?php esc_html_e( 'Send invite emails immediately', 'employer-credit-shop' ); ?>
				</label>
			</div>

			<?php if ( $token_balance > 0 ) : ?>
				<p class="ecs-add-invites__info">
					<?php
					printf(
						/* translators: %d: number of tokens per employee */
						esc_html__( 'Each employee will receive %d credits.', 'employer-credit-shop' ),
						$token_balance
					);
					?>
				</p>
			<?php else : ?>
				<p class="ecs-add-invites__info ecs-notice ecs-notice--info" style="margin-top:8px;">
					<?php esc_html_e( 'Please set a credit balance in the Shop Settings above before sending invites.', 'employer-credit-shop' ); ?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render the invite list table HTML (used both in the initial load and AJAX responses).
	 */
	private function render_invite_table( array $invites ): string {
		ob_start();

		if ( empty( $invites ) ) {
			echo '<div class="ecs-empty-state">';
			esc_html_e( 'No invites yet. Add email addresses above to get started.', 'employer-credit-shop' );
			echo '</div>';
			return ob_get_clean();
		}

		// Filter links.
		$counts = array(
			'all'       => count( $invites ),
			'invited'   => 0,
			'active'    => 0,
			'completed' => 0,
		);
		foreach ( $invites as $inv ) {
			if ( isset( $counts[ $inv->status ] ) ) {
				$counts[ $inv->status ]++;
			}
		}

		?>
		<ul class="ecs-filter-links">
			<li><a href="#" class="current" data-status="all">
				<?php esc_html_e( 'All', 'employer-credit-shop' ); ?>
				<span class="count">(<?php echo esc_html( $counts['all'] ); ?>)</span>
			</a></li>
			<li><a href="#" data-status="invited">
				<?php esc_html_e( 'Invited', 'employer-credit-shop' ); ?>
				<span class="count">(<?php echo esc_html( $counts['invited'] ); ?>)</span>
			</a></li>
			<li><a href="#" data-status="active">
				<?php esc_html_e( 'Active', 'employer-credit-shop' ); ?>
				<span class="count">(<?php echo esc_html( $counts['active'] ); ?>)</span>
			</a></li>
			<li><a href="#" data-status="completed">
				<?php esc_html_e( 'Completed', 'employer-credit-shop' ); ?>
				<span class="count">(<?php echo esc_html( $counts['completed'] ); ?>)</span>
			</a></li>
		</ul>

		<table class="wp-list-table widefat striped ecs-invites-table">
			<thead>
				<tr>
					<th class="column-email"><?php esc_html_e( 'Email', 'employer-credit-shop' ); ?></th>
					<th class="column-status"><?php esc_html_e( 'Status', 'employer-credit-shop' ); ?></th>
					<th class="column-tokens"><?php esc_html_e( 'Credits', 'employer-credit-shop' ); ?></th>
					<th class="column-dates"><?php esc_html_e( 'Dates', 'employer-credit-shop' ); ?></th>
					<th class="column-actions"><?php esc_html_e( 'Actions', 'employer-credit-shop' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $invites as $inv ) : ?>
				<tr data-status="<?php echo esc_attr( $inv->status ); ?>">
					<td class="column-email"><?php echo esc_html( $inv->email ); ?></td>
					<td class="column-status">
						<span class="ecs-badge ecs-badge--<?php echo esc_attr( $inv->status ); ?>">
							<?php echo esc_html( ucfirst( $inv->status ) ); ?>
						</span>
					</td>
					<td class="column-tokens"><?php echo esc_html( $inv->token_balance ); ?></td>
					<td class="column-dates">
						<?php
						$dates = array();
						if ( $inv->invited_at ) {
							/* translators: %s: date string */
							$dates[] = sprintf( __( 'Invited: %s', 'employer-credit-shop' ), wp_date( get_option( 'date_format' ), strtotime( $inv->invited_at ) ) );
						}
						if ( $inv->activated_at ) {
							/* translators: %s: date string */
							$dates[] = sprintf( __( 'Activated: %s', 'employer-credit-shop' ), wp_date( get_option( 'date_format' ), strtotime( $inv->activated_at ) ) );
						}
						if ( $inv->completed_at ) {
							/* translators: %s: date string */
							$dates[] = sprintf( __( 'Completed: %s', 'employer-credit-shop' ), wp_date( get_option( 'date_format' ), strtotime( $inv->completed_at ) ) );
						}
						echo esc_html( implode( ' | ', $dates ) );
						?>
					</td>
					<td class="column-actions">
						<div class="ecs-row-actions">
							<?php if ( 'invited' === $inv->status ) : ?>
								<button type="button" class="button ecs-resend-invite" data-id="<?php echo esc_attr( $inv->id ); ?>">
									<?php esc_html_e( 'Resend', 'employer-credit-shop' ); ?>
								</button>
								<button type="button" class="button ecs-delete-invite" data-id="<?php echo esc_attr( $inv->id ); ?>">
									<?php esc_html_e( 'Delete', 'employer-credit-shop' ); ?>
								</button>
							<?php elseif ( 'active' === $inv->status ) : ?>
								<button type="button" class="button ecs-revoke-invite" data-id="<?php echo esc_attr( $inv->id ); ?>">
									<?php esc_html_e( 'Revoke', 'employer-credit-shop' ); ?>
								</button>
							<?php elseif ( 'completed' === $inv->status ) : ?>
								<span class="dashicons dashicons-yes-alt" style="color:#00a32a;vertical-align:middle;"
								      title="<?php esc_attr_e( 'Completed', 'employer-credit-shop' ); ?>"></span>
								<button type="button" class="button ecs-reset-invite"
								        data-id="<?php echo esc_attr( $inv->id ); ?>"
								        style="margin-left:6px;">
									<?php esc_html_e( 'Reset', 'employer-credit-shop' ); ?>
								</button>
							<?php endif; ?>
						</div>
					</td>
				</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php

		return ob_get_clean();
	}

	/* --------------------------------------------------------
	 * AJAX handlers
	 * ------------------------------------------------------ */

	public function ajax_create_invites(): void {
		check_ajax_referer( 'ecs_admin_invites', 'nonce' );

		$shop_id     = absint( $_POST['shop_id'] ?? 0 );
		$emails_raw  = sanitize_textarea_field( $_POST['emails'] ?? '' );
		$send_emails = ! empty( $_POST['send_emails'] );

		if ( ! $shop_id || ! $emails_raw ) {
			wp_send_json_error( array( 'message' => __( 'Please enter at least one email address.', 'employer-credit-shop' ) ) );
		}

		if ( ! ECS_Capabilities::can_manage_shop( $shop_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'employer-credit-shop' ) ) );
		}

		// Parse emails: split by newline, comma, or semicolon.
		$emails = preg_split( '/[\n,;]+/', $emails_raw );
		$emails = array_filter( array_map( 'trim', $emails ) );

		if ( empty( $emails ) ) {
			wp_send_json_error( array( 'message' => __( 'No valid email addresses found.', 'employer-credit-shop' ) ) );
		}

		$result = ECS_Invite::create_batch( $shop_id, $emails, $send_emails );

		wp_send_json_success( $result );
	}

	public function ajax_resend_invite(): void {
		check_ajax_referer( 'ecs_admin_invites', 'nonce' );

		$invite_id = absint( $_POST['invite_id'] ?? 0 );

		if ( ! $invite_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid invite.', 'employer-credit-shop' ) ) );
		}

		$invite = ECS_Invite::get_by_id( $invite_id );
		if ( ! $invite ) {
			wp_send_json_error( array( 'message' => __( 'Invite not found.', 'employer-credit-shop' ) ) );
		}

		if ( ! ECS_Capabilities::can_manage_shop( (int) $invite->shop_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'employer-credit-shop' ) ) );
		}

		$sent = ECS_Invite::resend_invite( $invite_id );

		if ( $sent ) {
			wp_send_json_success();
		} else {
			wp_send_json_error( array( 'message' => __( 'Could not resend invite.', 'employer-credit-shop' ) ) );
		}
	}

	public function ajax_revoke_invite(): void {
		check_ajax_referer( 'ecs_admin_invites', 'nonce' );

		$invite_id = absint( $_POST['invite_id'] ?? 0 );

		if ( ! $invite_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid invite.', 'employer-credit-shop' ) ) );
		}

		$invite = ECS_Invite::get_by_id( $invite_id );
		if ( ! $invite ) {
			wp_send_json_error( array( 'message' => __( 'Invite not found.', 'employer-credit-shop' ) ) );
		}

		if ( ! ECS_Capabilities::can_manage_shop( (int) $invite->shop_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'employer-credit-shop' ) ) );
		}

		$revoked = ECS_Invite::revoke_invite( $invite_id );

		if ( $revoked ) {
			// Counts for the invite's own Shop, the one checked above.
			$counts = ECS_Invite::get_counts( (int) $invite->shop_id );

			wp_send_json_success( array( 'counts' => $counts ) );
		} else {
			wp_send_json_error( array( 'message' => __( 'Could not revoke invite.', 'employer-credit-shop' ) ) );
		}
	}

	public function ajax_reset_invite(): void {
		check_ajax_referer( 'ecs_admin_invites', 'nonce' );

		$invite_id    = absint( $_POST['invite_id'] ?? 0 );
		$resend_email = ! empty( $_POST['resend_email'] );

		if ( ! $invite_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid invite.', 'employer-credit-shop' ) ) );
		}

		$invite = ECS_Invite::get_by_id( $invite_id );
		if ( ! $invite ) {
			wp_send_json_error( array( 'message' => __( 'Invite not found.', 'employer-credit-shop' ) ) );
		}

		if ( ! ECS_Capabilities::can_manage_shop( (int) $invite->shop_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'employer-credit-shop' ) ) );
		}

		$ok = ECS_Invite::reset_invite( $invite_id, $resend_email );

		if ( $ok ) {
			// Counts for the invite's own Shop, the one checked above.
			$counts = ECS_Invite::get_counts( (int) $invite->shop_id );
			wp_send_json_success( array( 'counts' => $counts ) );
		} else {
			wp_send_json_error( array( 'message' => __( 'Could not reset invite.', 'employer-credit-shop' ) ) );
		}
	}

	public function ajax_delete_invite(): void {
		check_ajax_referer( 'ecs_admin_invites', 'nonce' );

		$invite_id = absint( $_POST['invite_id'] ?? 0 );

		if ( ! $invite_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid invite.', 'employer-credit-shop' ) ) );
		}

		$invite = ECS_Invite::get_by_id( $invite_id );
		if ( ! $invite ) {
			wp_send_json_error( array( 'message' => __( 'Invite not found.', 'employer-credit-shop' ) ) );
		}

		if ( ! ECS_Capabilities::can_manage_shop( (int) $invite->shop_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'employer-credit-shop' ) ) );
		}

		$deleted = ECS_Invite::delete_invite( $invite_id );

		if ( $deleted ) {
			// Return updated counts so the JS can refresh the stats bar.
			// Counts for the invite's own Shop, the one checked above.
			$counts = ECS_Invite::get_counts( (int) $invite->shop_id );

			wp_send_json_success( array( 'counts' => $counts ) );
		} else {
			wp_send_json_error( array( 'message' => __( 'Could not delete invite.', 'employer-credit-shop' ) ) );
		}
	}

	public function ajax_save_invite_message(): void {
		check_ajax_referer( 'ecs_admin_invites', 'nonce' );

		$shop_id = absint( $_POST['shop_id'] ?? 0 );
		$message = sanitize_textarea_field( $_POST['message'] ?? '' );

		if ( ! $shop_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid shop.', 'employer-credit-shop' ) ) );
		}

		if ( ! ECS_Capabilities::can_manage_shop( $shop_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'employer-credit-shop' ) ) );
		}

		update_post_meta( $shop_id, 'ecs_invite_message', $message );

		wp_send_json_success();
	}

	public function ajax_load_invites(): void {
		check_ajax_referer( 'ecs_admin_invites', 'nonce' );

		$shop_id = absint( $_POST['shop_id'] ?? 0 );

		if ( ! $shop_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid shop.', 'employer-credit-shop' ) ) );
		}

		if ( ! ECS_Capabilities::can_manage_shop( $shop_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'employer-credit-shop' ) ) );
		}

		$invites = ECS_Invite::get_by_shop( $shop_id );
		$counts  = ECS_Invite::get_counts( $shop_id );
		$html    = $this->render_invite_table( $invites );

		wp_send_json_success( array(
			'html'   => $html,
			'counts' => $counts,
		) );
	}
}

new ECS_Admin_Invite();
