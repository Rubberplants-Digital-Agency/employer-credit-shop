<?php
/**
 * Invite model — CRUD, batch creation, email sending.
 */

defined( 'ABSPATH' ) || exit;

class ECS_Invite {

	/* --------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------ */

	/**
	 * Generate a cryptographically secure 64-char hex token.
	 */
	public static function generate_token(): string {
		return bin2hex( random_bytes( 32 ) );
	}

	/**
	 * Return the invites table name.
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'ecs_invites';
	}

	/* --------------------------------------------------------
	 * Batch creation
	 * ------------------------------------------------------ */

	/**
	 * Create invites for a list of emails.
	 *
	 * @param int    $shop_id     Shop post ID.
	 * @param array  $emails      Email addresses.
	 * @param bool   $send_emails Whether to send invite emails immediately.
	 * @return array {created: int, skipped: int, errors: string[]}
	 */
	public static function create_batch( int $shop_id, array $emails, bool $send_emails = true ): array {
		global $wpdb;

		$token_balance = (int) get_field( 'ecs_token_balance', $shop_id );
		$result        = array(
			'created' => 0,
			'skipped' => 0,
			'errors'  => array(),
		);

		foreach ( $emails as $raw_email ) {
			$email = sanitize_email( trim( $raw_email ) );

			if ( ! is_email( $email ) ) {
				$result['errors'][] = sprintf(
					/* translators: %s: invalid email address */
					__( 'Invalid email: %s', 'employer-credit-shop' ),
					esc_html( $raw_email )
				);
				continue;
			}

			// Skip if already invited for this shop.
			$existing = self::get_by_shop_and_email( $shop_id, $email );
			if ( $existing ) {
				$result['skipped']++;
				continue;
			}

			$token = self::generate_token();

			$inserted = $wpdb->insert(
				self::table(),
				array(
					'shop_id'       => $shop_id,
					'email'         => $email,
					'token'         => $token,
					'token_balance' => $token_balance,
					'status'        => 'invited',
					'invited_at'    => current_time( 'mysql' ),
				),
				array( '%d', '%s', '%s', '%d', '%s', '%s' )
			);

			if ( ! $inserted ) {
				$result['errors'][] = sprintf(
					/* translators: %s: email address */
					__( 'Could not create invite for %s.', 'employer-credit-shop' ),
					esc_html( $email )
				);
				continue;
			}

			$result['created']++;

			if ( $send_emails ) {
				self::send_invite_email( $shop_id, $email, $token );
			}
		}

		return $result;
	}

	/* --------------------------------------------------------
	 * Email
	 * ------------------------------------------------------ */

	/**
	 * Send an invite email with a branded HTML template.
	 */
	public static function send_invite_email( int $shop_id, string $email, string $token ): bool {
		$employer_name = get_field( 'ecs_employer_name', $shop_id ) ?: get_the_title( $shop_id );
		$token_balance = (int) get_field( 'ecs_token_balance', $shop_id );
		$logo_id       = get_field( 'ecs_employer_logo', $shop_id );
		$logo_url       = $logo_id ? wp_get_attachment_image_url( $logo_id, 'medium' ) : '';
		$invite_message = get_post_meta( $shop_id, 'ecs_invite_message', true );
		$palette        = ECS_Color::email_palette( $shop_id );

		$invite_url = add_query_arg(
			array( 'invite_token' => $token ),
			get_permalink( $shop_id )
		);

		$subject = sprintf(
			/* translators: %s: employer name */
			__( 'You are invited to the %s Shop', 'employer-credit-shop' ),
			$employer_name
		);

		$logo_html = $logo_url
			? '<img src="' . esc_url( $logo_url ) . '" alt="' . esc_attr( $employer_name ) . '" style="max-width:180px;height:auto;margin-bottom:20px;">'
			: '';

		$preheader = sprintf(
			/* translators: 1: employer name, 2: token balance */
			__( 'You have been invited to the %1$s Shop! You have %2$d credits to spend.', 'employer-credit-shop' ),
			$employer_name,
			$token_balance
		);

		$html = '<!DOCTYPE html>
<html lang="nl">
<head><meta charset="UTF-8"></head>
<body style="margin:0;padding:0;background-color:#f4f4f7;font-family:Arial,Helvetica,sans-serif;">
<div style="display:none;font-size:1px;color:#f4f4f7;line-height:1px;max-height:0;max-width:0;opacity:0;overflow:hidden;">' . esc_html( $preheader ) . '</div>
<table width="100%" cellpadding="0" cellspacing="0" style="background-color:#f4f4f7;padding:40px 0;">
<tr><td align="center">
<table width="600" cellpadding="0" cellspacing="0" style="background-color:#ffffff;border-radius:8px;overflow:hidden;">
	<tr>
		<td style="padding:40px 40px 20px;text-align:center;">
			' . $logo_html . '
			<h1 style="margin:0 0 8px;font-size:22px;color:#1a1a2e;">' . esc_html( $employer_name ) . '</h1>
		</td>
	</tr>
	<tr>
		<td style="padding:0 40px 20px;text-align:center;">
			<p style="font-size:16px;color:#4a4a68;line-height:1.5;margin:0 0 16px;">
				' . sprintf(
					/* translators: %s: employer name */
					esc_html__( 'You have been invited to the %s Shop!', 'employer-credit-shop' ),
					'<strong>' . esc_html( $employer_name ) . '</strong>'
				) . '
			</p>'
			. ( $invite_message ? '<p style="font-size:15px;color:#4a4a68;line-height:1.6;margin:0 0 16px;font-style:italic;">' . nl2br( esc_html( $invite_message ) ) . '</p>' : '' ) . '
			<div style="background-color:' . esc_attr( $palette['pale'] ) . ';border-radius:8px;padding:20px;margin:0 0 24px;">
				<p style="margin:0;font-size:14px;color:#4a4a68;">' . esc_html__( 'Your balance', 'employer-credit-shop' ) . '</p>
				<p style="margin:4px 0 0;font-size:32px;font-weight:bold;color:' . esc_attr( $palette['primary'] ) . ';">' . esc_html( $token_balance ) . ' ' . esc_html__( 'credits', 'employer-credit-shop' ) . '</p>
			</div>
		</td>
	</tr>
	<tr>
		<td style="padding:0 40px 40px;text-align:center;">
			<!-- Bulletproof CTA: some email clients (Outlook, Gmail Android)
			     drop inline padding on <a> even with display:inline-block.
			     The wrapping table+td renders the shape reliably; the <a>
			     keeps padding to make the whole button clickable. -->
			<table role="presentation" border="0" cellpadding="0" cellspacing="0" style="margin:0 auto;">
				<tr>
					<td align="center" style="border-radius:6px;background-color:' . esc_attr( $palette['primary'] ) . ';padding:14px 32px;">
						<a href="' . esc_url( $invite_url ) . '" style="display:inline-block;padding:14px 32px;color:#ffffff;text-decoration:none;font-size:16px;font-weight:bold;line-height:1.2;font-family:Arial,Helvetica,sans-serif;border-radius:6px;">'
							. esc_html__( 'Open your shop', 'employer-credit-shop' ) .
						'</a>
					</td>
				</tr>
			</table>
			<p style="margin:20px 0 0;font-size:13px;color:#9ca3af;">'
				. esc_html__( 'This link is personal and can only be used by you.', 'employer-credit-shop' ) .
			'</p>
		</td>
	</tr>
</table>
</td></tr>
</table>
</body>
</html>';

		$headers = array( 'Content-Type: text/html; charset=UTF-8' );

		return wp_mail( $email, $subject, $html, $headers );
	}

	/**
	 * Send an order confirmation email after a credit-shop order is placed.
	 * Short branded message + a list of items (no prices, no personal data).
	 */
	public static function send_order_confirmation_email( \WC_Order $order ): bool {
		$email = $order->get_billing_email();
		if ( ! $email ) {
			return false;
		}

		$shop_id       = (int) $order->get_meta( 'ecs_shop_id' );
		$employer_name = $shop_id ? ( get_field( 'ecs_employer_name', $shop_id ) ?: get_the_title( $shop_id ) ) : '';
		$logo_id       = $shop_id ? get_field( 'ecs_employer_logo', $shop_id ) : 0;
		$logo_url      = $logo_id ? wp_get_attachment_image_url( $logo_id, 'medium' ) : '';
		$palette       = $shop_id ? ECS_Color::email_palette( $shop_id ) : array( 'primary' => ECS_Color::LEGACY_EMAIL_PRIMARY, 'pale' => ECS_Color::LEGACY_EMAIL_PALE );

		// Identify charity products so they can be rendered with a donation label
		// instead of a quantity.
		$charity_ids = array();
		if ( $shop_id ) {
			$raw         = get_field( 'ecs_charity_product', $shop_id );
			$charity_ids = is_array( $raw ) ? array_map( 'intval', $raw ) : ( $raw ? array( (int) $raw ) : array() );
		}

		$rows_html = '';
		foreach ( $order->get_items() as $item ) {
			$is_charity = in_array( (int) $item->get_product_id(), $charity_ids, true );
			$right_col  = $is_charity
				? '<span style="display:inline-block;padding:3px 10px;background:#f3e5f4;color:#76267b;border-radius:99px;font-size:12px;font-weight:600;">' . esc_html__( 'Donated to charity', 'employer-credit-shop' ) . '</span>'
				: '&times; ' . (int) $item->get_quantity();

			$rows_html .= '<tr>'
				. '<td style="padding:10px 0;border-bottom:1px solid ' . esc_attr( $palette['pale'] ) . ';color:#1a1a2e;font-size:15px;">' . esc_html( $item->get_name() ) . '</td>'
				. '<td style="padding:10px 0;border-bottom:1px solid ' . esc_attr( $palette['pale'] ) . ';color:#4a4a68;font-size:15px;text-align:right;white-space:nowrap;">' . $right_col . '</td>'
				. '</tr>';
		}

		$subject = $employer_name
			? sprintf( /* translators: %s: employer name */ __( 'Your %s order is confirmed', 'employer-credit-shop' ), $employer_name )
			: __( 'Your order is confirmed', 'employer-credit-shop' );

		$logo_html = $logo_url
			? '<img src="' . esc_url( $logo_url ) . '" alt="' . esc_attr( $employer_name ) . '" style="max-width:180px;height:auto;margin-bottom:20px;">'
			: '';

		$preheader = __( 'Thanks for your order — it is on its way!', 'employer-credit-shop' );

		$html = '<!DOCTYPE html>
<html lang="nl">
<head><meta charset="UTF-8"></head>
<body style="margin:0;padding:0;background-color:#f4f4f7;font-family:Arial,Helvetica,sans-serif;">
<div style="display:none;font-size:1px;color:#f4f4f7;line-height:1px;max-height:0;max-width:0;opacity:0;overflow:hidden;">' . esc_html( $preheader ) . '</div>
<table width="100%" cellpadding="0" cellspacing="0" style="background-color:#f4f4f7;padding:40px 0;">
<tr><td align="center">
<table width="600" cellpadding="0" cellspacing="0" style="background-color:#ffffff;border-radius:8px;overflow:hidden;">
	<tr>
		<td style="padding:40px 40px 20px;text-align:center;">
			' . $logo_html . '
			<h1 style="margin:0 0 8px;font-size:22px;color:#1a1a2e;">' . esc_html__( 'Thank you for your order!', 'employer-credit-shop' ) . '</h1>'
			. ( $employer_name ? '<p style="margin:0;font-size:15px;color:#9ca3af;">' . esc_html( $employer_name ) . '</p>' : '' ) . '
		</td>
	</tr>
	<tr>
		<td style="padding:0 40px 20px;">
			<p style="font-size:16px;color:#4a4a68;line-height:1.6;margin:0 0 24px;text-align:center;">'
				. esc_html__( 'Your order has been received and is being prepared. You will hear from us when it is ready.', 'employer-credit-shop' ) .
			'</p>
			<h2 style="font-size:14px;font-weight:bold;color:#9ca3af;text-transform:uppercase;letter-spacing:1px;margin:0 0 12px;">'
				. esc_html__( 'Your items', 'employer-credit-shop' ) .
			'</h2>
			<table width="100%" cellpadding="0" cellspacing="0" style="border-top:1px solid ' . esc_attr( $palette['pale'] ) . ';">'
				. $rows_html .
			'</table>
		</td>
	</tr>
	<tr>
		<td style="padding:20px 40px 40px;text-align:center;">
			<p style="margin:0;font-size:13px;color:#9ca3af;">'
				. esc_html__( 'Questions? Just reply to this email.', 'employer-credit-shop' ) .
			'</p>
		</td>
	</tr>
</table>
</td></tr>
</table>
</body>
</html>';

		$headers = array( 'Content-Type: text/html; charset=UTF-8' );

		return wp_mail( $email, $subject, $html, $headers );
	}

	/* --------------------------------------------------------
	 * Lookups
	 * ------------------------------------------------------ */

	/**
	 * Get an invite by its primary key.
	 */
	public static function get_by_id( int $invite_id ): ?object {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM %i WHERE id = %d",
			self::table(),
			$invite_id
		) );

		return $row ?: null;
	}

	/**
	 * Get an invite by its token.
	 */
	public static function get_by_token( string $token ): ?object {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM %i WHERE token = %s",
			self::table(),
			$token
		) );

		return $row ?: null;
	}

	/**
	 * Get an invite by shop + email (composite unique key).
	 */
	public static function get_by_shop_and_email( int $shop_id, string $email ): ?object {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM %i WHERE shop_id = %d AND email = %s",
			self::table(),
			$shop_id,
			$email
		) );

		return $row ?: null;
	}

	/**
	 * Get all invites for a shop, optionally filtered by status.
	 */
	public static function get_by_shop( int $shop_id, string $status = '' ): array {
		global $wpdb;

		if ( $status ) {
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT * FROM %i WHERE shop_id = %d AND status = %s ORDER BY invited_at DESC",
				self::table(),
				$shop_id,
				$status
			) );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT * FROM %i WHERE shop_id = %d ORDER BY invited_at DESC",
				self::table(),
				$shop_id
			) );
		}

		return $rows ?: array();
	}

	/* --------------------------------------------------------
	 * Status updates
	 * ------------------------------------------------------ */

	/**
	 * Update an invite's status with optional extra data.
	 */
	public static function update_status( int $invite_id, string $status, array $extra = array() ): bool {
		global $wpdb;

		$allowed = array( 'invited', 'active', 'completed' );
		if ( ! in_array( $status, $allowed, true ) ) {
			return false;
		}

		$data   = array_merge( $extra, array( 'status' => $status ) );
		$format = array();

		// Auto-set timestamps.
		if ( 'active' === $status ) {
			$data['activated_at'] = current_time( 'mysql' );
		}
		if ( 'completed' === $status ) {
			$data['completed_at'] = current_time( 'mysql' );
		}

		$updated = $wpdb->update(
			self::table(),
			$data,
			array( 'id' => $invite_id ),
			null,
			array( '%d' )
		);

		return false !== $updated;
	}

	/**
	 * Claim an active invite to pay for one Order: a single conditional
	 * UPDATE from 'active' to 'completed'. Only one of several checkouts
	 * racing on the same invite changes the row, so only that one gets true.
	 */
	public static function claim( int $invite_id ): bool {
		global $wpdb;

		$updated = $wpdb->update(
			self::table(),
			array(
				'status'       => 'completed',
				'completed_at' => current_time( 'mysql' ),
			),
			array(
				'id'     => $invite_id,
				'status' => 'active',
			),
			array( '%s', '%s' ),
			array( '%d', '%s' )
		);

		return 1 === $updated;
	}

	/**
	 * Undo claim() when the Order could not be paid, so the invite is
	 * active again.
	 */
	public static function release_claim( int $invite_id ): void {
		global $wpdb;

		$wpdb->update(
			self::table(),
			array(
				'status'       => 'active',
				'completed_at' => null,
			),
			array(
				'id'     => $invite_id,
				'status' => 'completed',
			),
			array( '%s', '%s' ),
			array( '%d', '%s' )
		);
	}

	/* --------------------------------------------------------
	 * Counts
	 * ------------------------------------------------------ */

	/**
	 * Get invite counts grouped by status for a shop.
	 */
	public static function get_counts( int $shop_id ): array {
		global $wpdb;

		$counts = array(
			'invited'   => 0,
			'active'    => 0,
			'completed' => 0,
			'total'     => 0,
		);

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT status, COUNT(*) as cnt FROM %i WHERE shop_id = %d GROUP BY status",
			self::table(),
			$shop_id
		) );

		if ( $rows ) {
			foreach ( $rows as $row ) {
				if ( isset( $counts[ $row->status ] ) ) {
					$counts[ $row->status ] = (int) $row->cnt;
				}
				$counts['total'] += (int) $row->cnt;
			}
		}

		return $counts;
	}

	/* --------------------------------------------------------
	 * Actions
	 * ------------------------------------------------------ */

	/**
	 * Resend an invite email (only for 'invited' status).
	 */
	public static function resend_invite( int $invite_id ): bool {
		global $wpdb;

		$invite = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM %i WHERE id = %d",
			self::table(),
			$invite_id
		) );

		if ( ! $invite || 'invited' !== $invite->status ) {
			return false;
		}

		// Update the invited_at timestamp to track the resend.
		$wpdb->update(
			self::table(),
			array( 'invited_at' => current_time( 'mysql' ) ),
			array( 'id' => $invite_id ),
			array( '%s' ),
			array( '%d' )
		);

		return self::send_invite_email( (int) $invite->shop_id, $invite->email, $invite->token );
	}

	/**
	 * Revoke an active invite — reset to 'invited' and clear the user link.
	 */
	public static function revoke_invite( int $invite_id ): bool {
		global $wpdb;

		$invite = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM %i WHERE id = %d",
			self::table(),
			$invite_id
		) );

		if ( ! $invite || 'active' !== $invite->status ) {
			return false;
		}

		// No user-meta to clear: there is no singleton tracking "the user's
		// current shop." Other shops the user holds invites for stay untouched.

		// Reset invite back to 'invited'.
		$wpdb->update(
			self::table(),
			array(
				'status'             => 'invited',
				'user_id'            => null,
				'magic_link_token'   => null,
				'magic_link_expires' => null,
				'magic_link_used_at' => null,
				'activated_at'       => null,
			),
			array( 'id' => $invite_id ),
			null,
			array( '%d' )
		);

		return true;
	}

	/**
	 * Reset an invite back to 'invited' status.
	 *
	 * Works on invites in 'active' OR 'completed' status. Clears all auth state
	 * (user link, magic link, activation/completion timestamps) AND regenerates
	 * the invite token so any previously distributed link is permanently dead.
	 *
	 * If a WooCommerce order is linked to this invite and is not already
	 * cancelled, it is moved to 'cancelled' so stock and reporting stay
	 * consistent. Already-deleted orders are silently skipped.
	 *
	 * @param int  $invite_id    Invite primary key.
	 * @param bool $resend_email Whether to send a fresh invite email to the user.
	 * @return bool True on success.
	 */
	public static function reset_invite( int $invite_id, bool $resend_email = false ): bool {
		global $wpdb;

		$invite = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM %i WHERE id = %d",
			self::table(),
			$invite_id
		) );

		if ( ! $invite || ! in_array( $invite->status, array( 'active', 'completed' ), true ) ) {
			return false;
		}

		// Cancel the linked WooCommerce order if it still exists and isn't
		// already cancelled. `ecs_invite_id` is stamped on the order by
		// ECS_Payment_Gateway::process_payment().
		if ( function_exists( 'wc_get_orders' ) ) {
			$orders = wc_get_orders( array(
				'limit'      => 1,
				'type'       => 'shop_order',
				'meta_query' => array(
					array(
						'key'   => 'ecs_invite_id',
						'value' => $invite_id,
					),
				),
			) );
			if ( $orders && isset( $orders[0] ) && $orders[0] instanceof \WC_Order ) {
				$order = $orders[0];
				if ( 'cancelled' !== $order->get_status() ) {
					$order->update_status(
						'cancelled',
						__( 'Cancelled because the credit-shop invite was reset.', 'employer-credit-shop' )
					);
				}
			}
		}

		// No user-meta to clear: there is no singleton tracking "the user's
		// current shop." Invites for other shops the WP user holds stay intact.

		// Regenerate the invite token so the original invite URL no longer works.
		$new_token = self::generate_token();

		$updated = $wpdb->update(
			self::table(),
			array(
				'status'             => 'invited',
				'token'              => $new_token,
				'user_id'            => null,
				'magic_link_token'   => null,
				'magic_link_expires' => null,
				'magic_link_used_at' => null,
				'activated_at'       => null,
				'completed_at'       => null,
				'invited_at'         => current_time( 'mysql' ),
			),
			array( 'id' => $invite_id ),
			null,
			array( '%d' )
		);

		if ( false === $updated ) {
			return false;
		}

		if ( $resend_email ) {
			self::send_invite_email( (int) $invite->shop_id, $invite->email, $new_token );
		}

		return true;
	}

	/**
	 * Delete an invite (only for 'invited' status).
	 */
	public static function delete_invite( int $invite_id ): bool {
		global $wpdb;

		$invite = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM %i WHERE id = %d",
			self::table(),
			$invite_id
		) );

		if ( ! $invite || 'invited' !== $invite->status ) {
			return false;
		}

		$deleted = $wpdb->delete(
			self::table(),
			array( 'id' => $invite_id ),
			array( '%d' )
		);

		return false !== $deleted;
	}
}
