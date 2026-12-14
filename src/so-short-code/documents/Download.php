<?php
/**
 * Read-only customer access to Welcart documents.
 *
 * @package ShonanOnlineShortCode
 */

namespace ShonanOnline\ShortCode\Documents;

defined( 'ABSPATH' ) || exit;

final class Download {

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
				"DELETE counter, expiry FROM {$wpdb->options} counter INNER JOIN {$wpdb->options} expiry ON counter.option_name = REPLACE(expiry.option_name, '_transient_timeout_', '_transient_') WHERE expiry.option_name LIKE %s AND CAST(expiry.option_value AS UNSIGNED) < %d",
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
		if ( false === $size || 0 === $size || $size > 2 * MB_IN_BYTES ) {
			return false;
		}
		$image = @getimagesize( $path );
		if ( ! is_array( $image ) || $image[0] < 1 || $image[1] < 1 || $image[0] > 2000 || $image[1] > 2000 || ! in_array( $image['mime'], array( 'image/png', 'image/jpeg' ), true ) || $image['mime'] !== get_post_mime_type( $attachment_id ) ) {
			return false;
		}
		return is_wp_error( wp_get_image_editor( $path ) ) ? false : $path;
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
		ob_start();
		?>
		<div class="sosc-bs-scope">
		<form class="sosc-wc-documents p-4 border rounded-3" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<p class="mb-3"><?php esc_html_e( '注文・見積時のメールアドレスと、注文・見積のメールに記載された注文番号を入力してください。領収書は入金済みの注文のみ取得できます。', 'so-short-code' ); ?></p>
			<div class="mb-3"><label class="form-label d-block"><?php esc_html_e( 'メールアドレス', 'so-short-code' ); ?><input class="form-control mt-2" type="email" name="sosc_email" maxlength="100" autocomplete="email" required></label></div>
			<div class="mb-3"><label class="form-label d-block"><?php esc_html_e( '注文番号', 'so-short-code' ); ?><input class="form-control mt-2" type="text" name="sosc_order_number" maxlength="100" autocomplete="off" required></label></div>
			<p class="mb-2" id="sosc_recipient_help"><?php esc_html_e( '宛名を変更する場合は入力してください。入力した項目だけを使い、両方空欄なら注文時の宛名を使います。', 'so-short-code' ); ?></p>
			<div class="mb-3"><label class="form-label d-block"><?php esc_html_e( '会社・団体名（任意・30文字以内）', 'so-short-code' ); ?><input class="form-control mt-2" type="text" name="sosc_recipient_company" maxlength="30" autocomplete="off" aria-describedby="sosc_recipient_help"></label></div>
			<div class="mb-3"><label class="form-label d-block"><?php esc_html_e( '名前（任意・30文字以内）', 'so-short-code' ); ?><input class="form-control mt-2" type="text" name="sosc_recipient_name" maxlength="30" autocomplete="off" aria-describedby="sosc_recipient_help"></label></div>
			<div class="mb-3"><label class="form-label d-block" for="sosc_document"><?php esc_html_e( '帳票の種類', 'so-short-code' ); ?></label><select class="form-select mt-2" id="sosc_document" name="sosc_document" required><option value="" disabled selected><?php esc_html_e( '帳票を選択してください', 'so-short-code' ); ?></option><option value="mitumori"><?php esc_html_e( '見積書', 'so-short-code' ); ?></option><option value="bill"><?php esc_html_e( '請求書', 'so-short-code' ); ?></option><option value="nohin"><?php esc_html_e( '納品書', 'so-short-code' ); ?></option><option value="receipt"><?php esc_html_e( '領収書', 'so-short-code' ); ?></option></select></div>
			<input type="hidden" name="action" value="sosc_wc_documents">
			<?php wp_nonce_field( 'sosc_wc_documents', 'sosc_nonce', false ); ?>
			<button class="btn btn-primary" type="submit"><?php esc_html_e( '選択した帳票をダウンロード', 'so-short-code' ); ?></button>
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
				"SELECT DISTINCT o.ID, o.order_email, o.order_status FROM {$wpdb->prefix}usces_order o LEFT JOIN {$wpdb->prefix}usces_order_meta m ON m.order_id = o.ID AND m.meta_key = 'dec_order_id' WHERE o.order_email = %s AND (m.meta_value IS NULL OR m.meta_value IN ('', '0', %s))",
				$email,
				$number
			),
			ARRAY_A
		);
		$match  = null;
		foreach ( (array) $orders as $order ) {
			if ( ! hash_equals( strtolower( $order['order_email'] ), strtolower( $email ) ) || ! hash_equals( (string) usces_get_deco_order_id( $order['ID'] ), $number ) ) {
				continue;
			}
			if ( null !== $match ) {
				return null;
			}
			$match = $order;
		}
		return $match;
	}

	public static function allowed( $order, $type ) {
		if ( ! is_array( $order ) || ! isset( $order['order_status'] ) || ! in_array( $type, array( 'mitumori', 'bill', 'nohin', 'receipt' ), true ) ) {
			return false;
		}
		if ( ! is_string( $order['order_status'] ) || '' === trim( $order['order_status'] ) ) {
			return false;
		}
		$status = array_map( 'trim', explode( ',', $order['order_status'] ) );
		if ( in_array( 'cancel', $status, true ) ) {
			return false;
		}
		if ( in_array( 'estimate', $status, true ) ) {
			return 'mitumori' === $type;
		}
		// Settlement/point helpers also accept COD and unpaid orders; do not use them.
		return 'receipt' !== $type || ( in_array( 'receipted', $status, true ) && ! array_intersect( array( 'noreceipt', 'pending' ), $status ) );
	}

	/**
	 * Atomic fixed-window counters. No raw email or IP is persisted.
	 */
	private static function consume_attempt( $identity, $limit ) {
		global $wpdb;
		$window = (int) floor( time() / ( 15 * MINUTE_IN_SECONDS ) );
		$key    = '_transient_sosc_doc_' . hash_hmac( 'sha256', $identity . '|' . $window, wp_salt( 'nonce' ) );
		// These transients deliberately use SQL so concurrent requests cannot lose increments.
		$timeout = str_replace( '_transient_', '_transient_timeout_', $key );
		add_option( $timeout, ( $window + 2 ) * 15 * MINUTE_IN_SECONDS, '', false );
		$result = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'no') ON DUPLICATE KEY UPDATE option_value = CAST(option_value AS UNSIGNED) + 1",
				$key
			)
		);
		if ( false === $result ) {
			return false;
		}
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) );
		return null !== $count && (int) $count <= $limit;
	}

	private static function fail( $code = 403 ) {
		wp_die(
			esc_html__( 'ダウンロードできませんでした。入力内容と入金状況をご確認ください。繰り返し操作した場合は、15分ほど待ってから再度お試しください。', 'so-short-code' ),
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
		if ( ! self::consume_attempt( 'ip:' . $ip, 20 ) || ! self::consume_attempt( 'email:' . strtolower( $email ), 10 ) ) {
			self::fail( 429 );
			return;
		}
		$order = self::find_order( $email, $number );
		if ( ! self::allowed( $order, $type ) ) {
			self::fail();
			return;
		}
		self::output( (int) $order['ID'], $type, $company, $name );
	}

	private static function output( $order_id, $type, $company, $name ) {
		global $usces;
		$reduced = isset( $usces->options['tax_display'] ) && 'activate' === $usces->options['tax_display'] && usces_is_reduced_taxrate( $order_id );
		$path    = USCES_PLUGIN_DIR . '/includes/' . ( $reduced ? 'order_print_ex.php' : 'order_print.php' );
		if ( ! is_readable( $path ) || function_exists( 'usces_pdf_out' ) || headers_sent() ) {
			self::fail( 503 );
			return;
		}
		add_filter( 'usces_filter_pdf_order_data', static function ( $data ) use ( $order_id ) {
			if ( ! self::same_order( $data, $order_id ) ) {
				self::fail( 503 );
			}
			return $data;
		}, PHP_INT_MAX );
		if ( '' !== $company || '' !== $name ) {
			$customer_contact = false;
			add_filter( 'usces_filters_pdf_company_honor', static function ( $honor, $pdf_type, $data, $recipient_type ) use ( $company ) {
				return '' !== $company && 'customer' === $recipient_type ? '御中' : $honor;
			}, 10, 4 );
			add_filter( 'usces_filters_pdf_person_honor', static function ( $honor, $pdf_type, $data, $recipient_type ) use ( $name ) {
				return '' !== $name && 'customer' === $recipient_type ? ' 様' : $honor;
			}, 10, 4 );
			if ( 'nohin' === $type ) {
				if ( 1 === (int) ( $usces->options['system']['pdf_delivery'] ?? 0 ) ) {
					// Welcart addresses delivery statements to the shipping recipient.
					add_filter( 'usces_filter_pdf_company_key', static function () { return 'sosc_pdf_recipient_override'; } );
					add_filter( 'usces_filter_pdf_shipping_name', static function () use ( $company, $name ) {
						return implode( "\n", array_filter( array( '' === $company ? '' : $company . ' 御中', '' === $name ? '' : $name . ' 様' ), static function ( $part ) { return '' !== $part; } ) );
					} );
					add_filter( 'usces_filters_pdf_person_honor', static function ( $honor, $pdf_type, $data, $recipient_type ) {
						return 'nohin' === $pdf_type && 'delivery' === $recipient_type ? '' : $honor;
					}, 10, 4 );
				} else {
					// A separate shipping block must keep the original shipping recipient.
					add_filter( 'usces_filter_pdf_shipping_name', static function ( $original ) use ( &$customer_contact ) {
						$customer_contact = false;
						return $original;
					} );
				}
			}
			add_filter( 'usces_filter_pdf_customer_company', static function ( $original, $pdf_order_id ) use ( $order_id, $company, &$customer_contact ) {
				if ( (int) $pdf_order_id === $order_id ) {
					$customer_contact = true;
					return $company;
				}
				return $original;
			}, 10, 2 );
			add_filter( 'usces_filter_pdf_customer_name', static function ( $original ) use ( $name ) {
				return $name;
			} );
			add_filter( 'usces_filter_pdf_contact_person', static function ( $original, $pdf_type, $pdf_company, $pdf_order_id ) use ( $order_id, $name, &$customer_contact ) {
				$override = $customer_contact && (int) $pdf_order_id === $order_id;
				$customer_contact = false;
				return $override ? ( '' === $name ? '' : $name . ' 様' ) : $original;
			}, 10, 4 );
		}
		$stamp_id = (int) get_option( 'sosc_document_stamp_id', 0 );
		$stamp_path = self::stamp_path( $stamp_id );
		if ( $stamp_path ) {
			foreach ( array( 'estimate', 'bill', 'invoice', 'receipt' ) as $kind ) {
				add_filter( 'usces_filter_pdf_' . $kind . '_sign', static function () use ( $stamp_path ) { return $stamp_path; } );
			}
		}
		// The stock renderer consumes only these two request fields and terminates.
		// Do not set order_action, change the current user, or grant Welcart capabilities.
		$_REQUEST = array(
			'order_id' => $order_id,
			'type'     => $type,
		);
		ob_start(
			static function ( $buffer ) use ( $order_id, $type ) {
				if ( self::valid_pdf( $buffer ) ) {
					header( 'Content-Disposition: attachment; filename="' . $type . '-' . $order_id . '.pdf"' );
					header( 'Cache-Control: private, no-store, max-age=0' );
					header( 'X-Content-Type-Options: nosniff' );
					return $buffer;
				}
				// Never expose renderer diagnostics or partial documents to a customer.
				status_header( 503 );
				header_remove( 'Content-Length' );
				header_remove( 'Content-Disposition' );
				header( 'Content-Type: text/plain; charset=UTF-8' );
				header( 'Cache-Control: private, no-store, max-age=0' );
				return __( '帳票を生成できませんでした。店舗へお問い合わせください。', 'so-short-code' );
			}
		);
		// Welcart closes one buffer before streaming the PDF; preserve our outer buffer.
		ob_start();
		require $path;
	}
}
