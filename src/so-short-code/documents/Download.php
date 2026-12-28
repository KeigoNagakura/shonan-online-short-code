<?php
/**
 * Read-only customer access to Welcart documents.
 *
 * @package ShonanOnlineShortCode
 */

namespace ShonanOnline\ShortCode\Documents;

defined( 'ABSPATH' ) || exit;

final class Download {
	public const STAMP_MAX_BYTES = 2 * 1024 * 1024;

	public static function boot() {
		add_action( 'init', array( __CLASS__, 'register_shortcode' ), 20 );
		add_action( 'admin_post_sosc_wc_documents', array( __CLASS__, 'download' ) );
		add_action( 'admin_post_nopriv_sosc_wc_documents', array( __CLASS__, 'download' ) );
		add_action( 'delete_expired_transients', array( __CLASS__, 'cleanup' ) );
	}

	public static function register_shortcode() {
		add_shortcode( 'sosc_wc_documents', array( __CLASS__, 'form' ) );
	}

	/** Remove only our database counters, including when an external object cache is used. */
	public static function cleanup() {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				"DELETE counter, expiry FROM {$wpdb->options} expiry LEFT JOIN {$wpdb->options} counter ON counter.option_name = REPLACE(expiry.option_name, '_transient_timeout_', '_transient_') WHERE expiry.option_name LIKE %s AND CAST(expiry.option_value AS UNSIGNED) < %d",
				$wpdb->esc_like( '_transient_timeout_sosc_doc_' ) . '%',
				time()
			)
		);
	}

	public static function available() {
		return defined( 'USCES_PLUGIN_DIR' ) && isset( $GLOBALS['usces'] ) && function_exists( 'usces_get_deco_order_id' ) && function_exists( 'usces_is_reduced_taxrate' );
	}

	/** Return a local, bounded PNG/JPEG stamp path or false. */
	public static function stamp_path( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		if ( $attachment_id <= 0 || 'attachment' !== get_post_type( $attachment_id ) ) {
			return false;
		}
		$path = get_attached_file( $attachment_id );
		if ( ! is_string( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
			return false;
		}
		$size = filesize( $path );
		if ( false === $size || 0 === $size || $size > self::STAMP_MAX_BYTES ) {
			return false;
		}
		$mime = self::stamp_image_mime( @getimagesize( $path ) );
		if ( false === $mime || $mime !== get_post_mime_type( $attachment_id ) ) {
			return false;
		}
		return is_wp_error( wp_get_image_editor( $path ) ) ? false : $path;
	}

	/** Validate image metadata returned by getimagesize or getimagesizefromstring. */
	public static function stamp_image_mime( $image ) {
		if ( ! is_array( $image ) || $image[0] < 1 || $image[1] < 1 || $image[0] > 2000 || $image[1] > 2000 ) {
			return false;
		}
		return in_array( $image['mime'], array( 'image/png', 'image/jpeg' ), true ) ? $image['mime'] : false;
	}

	public static function form() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Cache plugin interoperability constant.
		}
		if ( ! headers_sent() ) {
			nocache_headers();
		}
		if ( ! self::available() ) {
			return '<p>' . esc_html__( '現在、帳票のダウンロードは利用できません。', 'so-short-code' ) . '</p>';
		}
		$form_id = wp_unique_id( 'sosc-wc-documents-' );
		$help_id = $form_id . '-recipient-help';
		$type_id = $form_id . '-type';
		ob_start();
		?>
		<div class="sosc-bs-scope">
		<form class="sosc-wc-documents p-4 border rounded-3" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<p class="mb-3"><?php esc_html_e( '注文・見積時のメールアドレスと、注文・見積のメールに記載された注文番号を入力してください。領収書の取得方法は支払方法によって異なります。', 'so-short-code' ); ?></p>
			<div class="mb-3"><label class="form-label d-block"><?php esc_html_e( 'メールアドレス', 'so-short-code' ); ?><input class="form-control mt-2" type="email" name="sosc_email" maxlength="100" autocomplete="email" required></label></div>
			<div class="mb-3"><label class="form-label d-block"><?php esc_html_e( '注文番号', 'so-short-code' ); ?><input class="form-control mt-2" type="text" name="sosc_order_number" maxlength="100" autocomplete="off" required></label></div>
			<p class="mb-2" id="<?php echo esc_attr( $help_id ); ?>"><?php esc_html_e( '宛名を変更する場合は入力してください。入力した項目だけを使い、両方空欄なら注文時の宛名を使います。', 'so-short-code' ); ?></p>
			<div class="mb-3"><label class="form-label d-block"><?php esc_html_e( '会社・団体名（任意・30文字以内）', 'so-short-code' ); ?><input class="form-control mt-2" type="text" name="sosc_recipient_company" maxlength="30" autocomplete="off" aria-describedby="<?php echo esc_attr( $help_id ); ?>"></label></div>
			<div class="mb-3"><label class="form-label d-block"><?php esc_html_e( '名前（任意・30文字以内）', 'so-short-code' ); ?><input class="form-control mt-2" type="text" name="sosc_recipient_name" maxlength="30" autocomplete="off" aria-describedby="<?php echo esc_attr( $help_id ); ?>"></label></div>
			<div class="mb-3"><label class="form-label d-block" for="<?php echo esc_attr( $type_id ); ?>"><?php esc_html_e( '帳票の種類', 'so-short-code' ); ?></label><select class="form-select mt-2" id="<?php echo esc_attr( $type_id ); ?>" name="sosc_document" required><option value="" disabled selected><?php esc_html_e( '帳票を選択してください', 'so-short-code' ); ?></option><option value="mitumori"><?php esc_html_e( '見積書', 'so-short-code' ); ?></option><option value="bill"><?php esc_html_e( '請求書', 'so-short-code' ); ?></option><option value="nohin"><?php esc_html_e( '納品書', 'so-short-code' ); ?></option><option value="receipt"><?php esc_html_e( '領収書', 'so-short-code' ); ?></option></select></div>
			<input type="hidden" name="action" value="sosc_wc_documents">
			<input type="hidden" name="sosc_nonce" value="<?php echo esc_attr( wp_create_nonce( 'sosc_wc_documents' ) ); ?>">
			<button class="btn btn-primary mt-2" type="submit"><?php esc_html_e( '選択した帳票をダウンロード', 'so-short-code' ); ?></button>
		</form>
		</div>
		<?php
		return ob_get_clean();
	}

	private static function input( $key ) {
		if ( ! isset( $_POST[ $key ] ) || ! is_string( $_POST[ $key ] ) ) {
			return '';
		}
		$value = trim( wp_unslash( $_POST[ $key ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Raw credentials are compared with their sanitized form below and rejected if different.
		// Credentials must match as entered; stripping markup must not authorize them.
		return strlen( $value ) <= 100 && sanitize_text_field( $value ) === $value ? $value : '';
	}

	private static function recipient_input( $key ) {
		if ( ! isset( $_POST[ $key ] ) ) {
			return '';
		}
		if ( ! is_string( $_POST[ $key ] ) ) {
			return null;
		}
		$value = trim( wp_unslash( $_POST[ $key ] ) );
		return mb_strlen( $value, 'UTF-8' ) <= 30 && sanitize_text_field( $value ) === $value ? $value : null;
	}

	/**
	 * Look up the customer-visible number, never authorize an internal ID alone.
	 * Only read queries are issued against Welcart tables.
	 */
	public static function find_order( $email, $number ) {
		global $wpdb;
		if ( ! is_string( $email ) || ! is_string( $number ) || ! is_email( $email ) || strlen( $email ) > 100 || '' === $number || strlen( $number ) > 100 || ! self::available() ) {
			return null;
		}
		// Narrow stored numbers in SQL; only legacy orders without a number need fallback.
		$orders = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT o.ID, o.order_email, o.order_status, o.order_payment_name, (o.order_item_total_price - o.order_usedpoint + o.order_discount + o.order_shipping_charge + o.order_cod_fee + o.order_tax) AS total FROM {$wpdb->prefix}usces_order o LEFT JOIN {$wpdb->prefix}usces_order_meta m ON m.order_id = o.ID AND m.meta_key = 'dec_order_id' WHERE o.order_email = %s AND (m.meta_value IS NULL OR m.meta_value IN ('', '0', %s))",
				$email,
				$number
			),
			ARRAY_A
		);
		$match  = null;
		foreach ( (array) $orders as $order ) {
			if ( ! hash_equals( strtolower( $order['order_email'] ), strtolower( $email ) ) || ! self::matches_order_number( $order['ID'], $number ) ) {
				continue;
			}
			if ( null !== $match ) {
				return null;
			}
			$match = $order;
		}
		return $match;
	}

	private static function matches_order_number( $order_id, $number ) {
		global $usces;
		$stored = $usces->get_order_meta_value( 'dec_order_id', $order_id );
		if ( $stored ) {
			return is_scalar( $stored ) && hash_equals( (string) $stored, $number );
		}
		$options = get_option( 'usces', array() );
		$mode = $options['system']['dec_orderID_flag'] ?? null;
		// Welcart generates a fresh random number when metadata is missing in random mode.
		if ( ! in_array( $mode, array( 0, '0' ), true ) ) {
			return false;
		}
		return hash_equals( (string) usces_get_deco_order_id( $order_id ), $number );
	}

	private static function settlement_type( $payment_name ) {
		if ( ! is_string( $payment_name ) || '' === $payment_name ) {
			return null;
		}
		$payment = usces_get_payments_by_name( $payment_name );
		$settlement = $payment['settlement'] ?? null;
		if ( is_string( $settlement ) && ! in_array( $settlement, array( '', '#NONE#' ), true ) ) {
			return $settlement;
		}
		return '代金引換' === $payment_name ? 'COD' : null;
	}

	private static function has_welcartpay_sale( $order ) {
		global $usces;
		$order_id = (int) ( $order['ID'] ?? 0 );
		if ( $order_id <= 0 || ! class_exists( 'WELCARTPAY_SETTLEMENT', false ) ) {
			return false;
		}
		$transaction = usces_unserialize( $usces->get_order_meta_value( 'acting_welcart_card', $order_id ) );
		$transaction_id = $transaction['MerchantFree1'] ?? null;
		if ( ! is_string( $transaction_id ) || '' === $transaction_id ) {
			return false;
		}
		$history = \WELCARTPAY_SETTLEMENT::get_instance()->get_acting_history_log( $order_id . '_' . $transaction_id );
		$history = (array) $history;
		// IDs order events that Welcart recorded in the same second.
		usort( $history, static function ( $a, $b ) {
			return array( $a['datetime'], (int) $a['ID'] ) <=> array( $b['datetime'], (int) $b['ID'] );
		} );
		$settled = false;
		$amount = null;
		foreach ( $history as $row ) {
			$event = usces_unserialize( $row['log'] ?? null );
			if ( 'OK' !== ( $event['ResponseCd'] ?? null ) ) {
				continue;
			}
			$operation = $event['OperateId'] ?? null;
			// An amount change preserves the WelcartPay transaction's sales status.
			if ( '1Change' !== $operation ) {
				$settled = in_array( $operation, array( '1Gathering', '1Capture' ), true );
			}
			$amount = $event['Amount'] ?? null;
		}
		return $settled
			&& is_numeric( $amount )
			&& is_numeric( $order['total'] ?? null )
			// Welcart stores monetary columns to two decimal places, but orderDataObject sums them as floats.
			&& (float) $amount === round( (float) $order['total'], 2 );
	}

	public static function allowed( $order, $type ) {
		if ( ! is_array( $order ) || ! isset( $order['order_status'] ) || ! in_array( $type, array( 'mitumori', 'bill', 'nohin', 'receipt' ), true ) ) {
			return false;
		}
		if ( ! is_string( $order['order_status'] ) ) {
			return false;
		}
		$status = array_filter( array_map( 'trim', explode( ',', $order['order_status'] ) ), 'strlen' );
		if ( ( ! $status && '' !== $order['order_status'] ) || in_array( 'cancel', $status, true ) ) {
			return false;
		}
		if ( in_array( 'estimate', $status, true ) ) {
			return 'mitumori' === $type;
		}
		if ( 'receipt' !== $type ) {
			return true;
		}
		$settlement = self::settlement_type( $order['order_payment_name'] ?? null );
		if ( array_intersect( array( 'noreceipt', 'pending' ), $status ) || 'COD' === $settlement ) {
			return false;
		}
		// An unrecognized historical label cannot establish a non-COD payment.
		// WelcartPay's order-specific records can still establish a completed card sale.
		if ( null === $settlement || 'acting_welcart_card' === $settlement ) {
			return self::has_welcartpay_sale( $order );
		}
		return in_array( 'receipted', $status, true );
	}

	/**
	 * Atomic fixed-window counters. No raw email or IP is persisted.
	 */
	private static function consume_attempt( $identity, $limit, $window ) {
		global $wpdb;
		$key    = '_transient_sosc_doc_' . hash_hmac( 'sha256', $identity . '|' . $window, wp_salt( 'nonce' ) );
		$timeout = str_replace( '_transient_', '_transient_timeout_', $key );
		// Create both rows together and avoid a stale option-cache lookup during concurrent initialization.
		$initialized = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '0', 'no'), (%s, %d, 'no') ON DUPLICATE KEY UPDATE option_name = option_name",
				$key,
				$timeout,
				( $window + 2 ) * 15 * MINUTE_IN_SECONDS
			)
		);
		if ( false === $initialized ) {
			return null;
		}
		// The write claims one remaining attempt. A later request cannot change this result.
		$result = $wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->options} SET option_value = CAST(option_value AS UNSIGNED) + 1 WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d",
			$key,
			$limit
		) );
		return false === $result ? null : 1 === $result;
	}

	private static function fail( $code = 403, $retry_after = 0 ) {
		$message = esc_html__( 'ダウンロードできませんでした。入力内容と入金状況をご確認ください。', 'so-short-code' );
		if ( 429 === $code ) {
			header( 'Retry-After: ' . max( 1, $retry_after ) );
			$message = esc_html__( 'ダウンロードの試行回数が上限に達しました。時間をおいてから再度お試しください。', 'so-short-code' );
		} elseif ( 503 === $code ) {
			$message = esc_html__( '現在、帳票を作成できません。時間をおいて再度お試しください。解消しない場合は店舗へお問い合わせください。', 'so-short-code' );
		}
		wp_die(
			$message,
			esc_html__( '帳票ダウンロード', 'so-short-code' ),
			array(
				'response'  => (int) $code,
				'back_link' => true,
			)
		);
	}

	private static function valid_pdf( $buffer ) {
		return is_string( $buffer ) && 0 === strpos( $buffer, '%PDF-' ) && 1 === preg_match( '/%%EOF[\r\n\t ]*\z/', $buffer );
	}

	private static function same_order( $data, $order_id ) {
		if ( ! is_object( $data ) || ! isset( $data->order ) || ! is_array( $data->order ) || ! isset( $data->order['ID'] ) ) {
			return false;
		}
		$id = $data->order['ID'];
		return ( is_int( $id ) || ( is_string( $id ) && ctype_digit( $id ) ) ) && (string) $id === (string) $order_id;
	}

	public static function download() {
		nocache_headers();
		header( 'Cache-Control: private, no-store, max-age=0' );
		header( 'X-Robots-Tag: noindex, nofollow, noarchive' );
		header( 'Referrer-Policy: no-referrer' );
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] || ! wp_verify_nonce( self::input( 'sosc_nonce' ), 'sosc_wc_documents' ) || ! self::available() ) {
			self::fail();
			return;
		}
		$email  = self::input( 'sosc_email' );
		$number = self::input( 'sosc_order_number' );
		$type   = self::input( 'sosc_document' );
		$company = self::recipient_input( 'sosc_recipient_company' );
		$name = self::recipient_input( 'sosc_recipient_name' );
		if ( null === $company || null === $name ) {
			self::fail();
			return;
		}
		$ip     = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		$period = 15 * MINUTE_IN_SECONDS;
		$window = intdiv( time(), $period );
		foreach ( array( 'ip:' . $ip => 20, 'email:' . strtolower( $email ) => 10 ) as $identity => $limit ) {
			$allowed = self::consume_attempt( $identity, $limit, $window );
			if ( true !== $allowed ) {
				self::fail( null === $allowed ? 503 : 429, ( $window + 1 ) * $period - time() );
				return;
			}
		}
		$order = self::find_order( $email, $number );
		if ( 'receipt' === $type && self::allowed( $order, 'bill' ) && 'COD' === self::settlement_type( $order['order_payment_name'] ?? null ) ) {
			wp_die(
				esc_html__( '代金引換でお支払いの場合は、領収書を配送会社からお受け取りください。', 'so-short-code' ),
				esc_html__( '代金引換の領収書について', 'so-short-code' ),
				array( 'response' => 200, 'back_link' => true )
			);
			return;
		}
		if ( ! self::allowed( $order, $type ) ) {
			self::fail();
			return;
		}
		self::output( $order, $number, $type, $company, $name );
	}

	private static function output( array $authorized, $number, $type, $company, $name ) {
		$order_id = (int) $authorized['ID'];
		$engine = USCES_PLUGIN_DIR . '/pdf/tcpdf/tcpdf.php';
		$font = USCES_PLUGIN_DIR . '/pdf/tcpdf/fonts/msgothic.php';
		$order_data = USCES_PLUGIN_DIR . '/classes/orderData.class.php';
		if ( headers_sent() || ! is_readable( $engine ) || ! is_readable( $font ) || ! is_readable( $order_data ) ) {
			self::fail( 503 );
			return;
		}

		ob_start();
		try {
			if ( ! class_exists( 'TCPDF', false ) ) {
				require_once $engine;
			}
			require_once $order_data;
			require_once __DIR__ . '/PdfTemplate.php';
			$data = new \orderDataObject( $order_id );
			if ( self::same_order( $data, $order_id )
				&& hash_equals( strtolower( $authorized['order_email'] ), strtolower( $data->customer['email'] ) )
				&& self::matches_order_number( $order_id, $number )
				&& self::allowed( array( 'ID' => $order_id, 'order_status' => $data->order['status'], 'order_payment_name' => $data->order['payment_name'], 'total' => $data->order['total_full_price'] ), $type )
				&& self::has_order_details( $data ) ) {
				$pdf = PdfTemplate::render( $data, $type, $company, $name, self::stamp_path( (int) get_option( 'sosc_document_stamp_id', 0 ) ), $number );
			}
		} catch ( \Throwable $error ) {
			$pdf = null;
		} finally {
			$unexpected = ob_get_clean();
		}
		if ( '' !== $unexpected || ! self::valid_pdf( $pdf ?? null ) ) {
			self::fail( 503 );
			return;
		}

		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="' . $type . '-' . $order_id . '.pdf"' );
		header( 'Cache-Control: private, no-store, max-age=0' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $pdf;
		exit;
	}

	private static function has_order_details( $data ) {
		$subtotal = $data->order['item_total_price'] ?? null;
		if ( ! is_array( $data->cart ) || ! is_numeric( $subtotal ) || ! is_finite( (float) $subtotal ) ) {
			return false;
		}
		foreach ( $data->cart as $item ) {
			if ( ! is_array( $item ) || ! is_numeric( $item['price'] ?? null ) || ! is_numeric( $item['quantity'] ?? null )
				|| ! is_finite( (float) $item['price'] * (float) $item['quantity'] ) ) {
				return false;
			}
		}
		return ! empty( $data->cart ) || 0.0 === (float) $subtotal;
	}
}
