<?php

namespace ShonanOnline\ShortCode\Documents;

defined( 'ABSPATH' ) || exit;

/** Layout for the customer download endpoint. */
final class PdfTemplate {
	private const TITLES = array(
		'mitumori' => '見積書',
		'bill'     => '請求書',
		'nohin'    => '納品書',
		'receipt'  => '領収書',
	);

	public static function render( $data, $type, $company, $name, $stamp, $order_number ) {
		global $usces;
		$order   = $data->order;
		$options = $usces->options;
		$title   = self::TITLES[ $type ];
		$pdf     = self::new_pdf();
		$pdf->setPrintHeader( false );
		$pdf->setPrintFooter( false );
		$pdf->SetMargins( 18, 18, 18 );
		$pdf->SetAutoPageBreak( true, 18 );
		$pdf->SetTitle( $title );
		$pdf->SetCreator( 'Shonan Online Short Code' );
		$pdf->SetFont( 'msgothic', '', 10 );
		$pdf->AddPage();

		$japanese_address = 'JP' === usces_get_apply_addressform( $options['system']['addressform'] ?? 'JP' );
		$delivery_company = 'nohin' === $type ? (string) $usces->get_order_meta_value( 'csde_company', $order['ID'] ) : '';
		$delivery_name = self::name( $data->deliveri, $japanese_address );
		$has_delivery = '' !== $delivery_name || '' !== $delivery_company;
		$ship_to = 'nohin' === $type && 1 === (int) ( $options['system']['pdf_delivery'] ?? 0 ) && $has_delivery;
		$custom_recipient = '' !== $company || '' !== $name;
		if ( ! $custom_recipient ) {
			$company = $ship_to ? $delivery_company : (string) $usces->get_order_meta_value( 'cscs_company', $order['ID'] );
			$name    = $ship_to ? $delivery_name : self::name( $data->customer, $japanese_address );
		}
		$recipient = self::lines( array(
			'' !== $company ? $company . ' 御中' : '',
			'' !== $name ? $name . ' 様' : '',
		), ! $custom_recipient );
		$store_name = get_option( 'blogname' );
		$company_name = $options['company_name'] ?? '';
		$seller_names = $stamp ? array( $company_name, $store_name ) : array( $store_name, $company_name );
		$seller = self::lines( array_merge( $seller_names, array(
			$options['zip_code'] ?? '',
			$options['address1'] ?? '',
			$options['address2'] ?? '',
			empty( $options['tel_number'] ) ? '' : 'TEL ' . $options['tel_number'],
			empty( $options['business_registration_number'] ) ? '' : '登録番号 ' . $options['business_registration_number'],
		) ) );
		$order_date = self::calendar_date( $order['date'] );
		$receipt_date = 'receipt' === $type ? self::calendar_date( $usces->get_order_meta_value( 'receipted_date', $order['ID'] ) ) : '';
		$order_info = self::lines( array(
			'注文番号 ' . $order_number,
			'' !== $order_date ? '注文日 ' . $order_date : '',
			'' !== $receipt_date ? '入金日 ' . $receipt_date : '',
		) );
		$heading = '<h1 style="color:#15384a">' . self::escape( $title ) . '</h1>'
			. '<p>' . $order_info . '</p>';
		if ( $stamp ) {
			$pdf->writeHTML( $heading, true, false, true, false, '' );
			$heading = '';
			$stamp_page = $pdf->getPage();
			// Keep even very shallow images within the first seller text line.
			$stamp_y = $pdf->GetY() + 4;
			$pdf->draw_stamp( self::stamp_image_data( $stamp ), $stamp_y );
		}
		$seller_width = $stamp ? '34%' : '45%';
		$pdf->writeHTML(
			$heading . '<table cellpadding="5"><tr><td width="55%">' . $recipient . '</td><td width="' . $seller_width . '">' . $seller . '</td></tr></table>',
			true, false, true, false, ''
		);
		if ( $stamp && $pdf->getPage() === $stamp_page ) {
			$pdf->SetY( max( $pdf->GetY(), $stamp_y + 18 ) );
		}
		if ( 'nohin' === $type && ! $ship_to && $has_delivery ) {
			$pdf->writeHTML( '<p>配送先<br>' . self::lines( array(
				'' !== $delivery_company ? $delivery_company . ' 御中' : '',
				'' !== $delivery_name ? $delivery_name . ' 様' : '',
			) ) . '</p>' );
		}

		$condition = $data->condition + array(
			'tax_display' => $options['tax_display'] ?? '',
			'tax_target'  => $options['tax_target'] ?? 'all',
			'tax_mode'    => $options['tax_mode'] ?? 'exclude',
			'display_mode' => '',
			'campaign_privilege' => '',
			'campaign_category'  => 0,
			'privilege_discount' => 0,
		);
		$included = 'include' === $condition['tax_mode'];
		$tax = null;
		$tax_breakdown_available = false;
		$reduced_items = array();
		if ( 'activate' === $condition['tax_display'] && ! empty( $data->cart ) ) {
			$tax = self::historical_tax( $data->condition );
			$tax->get_order_tax( array(
				'total_items_price' => $order['item_total_price'],
				'discount'          => $order['discount'],
				'shipping_charge'   => $order['shipping_charge'],
				'cod_fee'           => $order['cod_fee'],
				'use_point'         => $order['usedpoint'],
				'carts'             => $data->cart,
				'condition'         => $condition,
				'order_id'          => $order['ID'],
			) );
			$saved_base = $order['item_total_price'] + $order['discount'];
			if ( 'all' === $condition['tax_target'] ) {
				$saved_base += $order['shipping_charge'] + $order['cod_fee'];
			}
			$calculated_base = $tax->subtotal_standard + $tax->subtotal_reduced + $tax->discount_standard + $tax->discount_reduced;
			$decimal = (int) $usces->get_currency_decimal();
			$has_saved_tax_settings = 'activate' === ( $data->condition['tax_display'] ?? null )
				&& in_array( $data->condition['tax_target'] ?? null, array( 'products', 'all' ), true )
				&& in_array( $data->condition['tax_method'] ?? null, array( 'cutting', 'bring', 'rounding' ), true )
				&& isset( $data->condition['tax_mode'], $data->condition['tax_rate'] )
				&& in_array( $data->condition['tax_mode'], array( 'include', 'exclude' ), true )
				&& is_numeric( $data->condition['tax_rate'] )
				&& ( 0.0 === (float) $tax->subtotal_reduced || is_numeric( $data->condition['tax_rate_reduced'] ?? null ) );
			$tax_breakdown_available =
				$has_saved_tax_settings
				&& $tax->has_saved_tax_categories
				&& round( (float) $saved_base, $decimal ) === round( (float) $calculated_base, $decimal )
				&& round( (float) $order['discount'], $decimal ) === round( (float) ( $tax->discount_standard + $tax->discount_reduced ), $decimal )
				&& ( $included ? 0.0 === (float) $order['tax'] : round( (float) $order['tax'], $decimal ) === round( (float) $tax->tax, $decimal ) );
			if ( $tax_breakdown_available ) {
				$reduced_items = array_column( (array) $tax->cart_reduced, 'cart_id' );
			}
		}
		$columns = array( '商品・SKU' => 52, '数量' => 10, '単価' => 19, '金額' => 19 );
		$headings = '';
		foreach ( $columns as $heading => $width ) {
			$headings .= '<th width="' . $width . '%">' . self::escape( $heading ) . '</th>';
		}
		$widths = array_values( $columns );
		$rows = '';
		$detail_total = 0.0;
		foreach ( (array) $data->cart as $item ) {
			$quantity = $item['quantity'];
			$price    = $item['price'];
			$row_total = $price * $quantity;
			$detail_total += $row_total;
			$label    = self::lines( array( $item['item_name'], $item['sku_code'], $item['sku_name'] ?? '' ) );
			foreach ( (array) ( $item['options'] ?? array() ) as $key => $value ) {
				$value = self::option_text( wel_safe_maybe_unserialize( $value ) );
				// Welcart stores option names and values after decoding the cart input.
				$label .= '<br>' . self::lines( array( (string) $key . '：' . $value ), false );
			}
			if ( in_array( $item['cart_id'], $reduced_items, true ) ) {
				$label .= '<br>軽減税率対象';
			}
			$rows .= '<tr nobr="true"><td width="' . $widths[0] . '%">' . $label . '</td>'
				. '<td width="' . $widths[1] . '%" align="right">' . self::escape( $quantity ) . '</td>'
				. '<td width="' . $widths[2] . '%" align="right">' . self::escape( $usces->get_currency( $price ) ) . '</td>'
				. '<td width="' . $widths[3] . '%" align="right">' . self::escape( $usces->get_currency( $row_total ) ) . '</td></tr>';
		}
		$pdf->writeHTML( '<table border="1" cellpadding="4"><thead><tr style="background-color:#e7eef2">'
			. $headings . '</tr></thead>' . $rows . '</table>', true, false, true, false, '' );

		$totals = array(
			'商品小計'     => $order['item_total_price'],
			'値引き・調整' => $order['discount'],
			'送料'         => $order['shipping_charge'],
			'手数料'       => $order['cod_fee'],
			'利用ポイント' => -$order['usedpoint'],
		);
		// Welcart stores the order subtotal to two decimal places. A filter can also adjust it.
		$subtotal_matches = round( $detail_total, 2 ) === round( (float) $order['item_total_price'], 2 );
		$tax_details = $subtotal_matches ? array() : array(
			'明細合計 ' . $usces->get_currency( $detail_total ) . ' と注文記録の商品小計が一致していません。店舗へお問い合わせください。',
		);
		if ( 0.0 !== (float) $order['tax'] ) {
			$totals['消費税'] = $order['tax'];
		}
		if ( $tax_breakdown_available && $subtotal_matches ) {
			$totals[ $included ? '内消費税' : '消費税' ] = $included ? $tax->tax_standard + $tax->tax_reduced : $order['tax'];
			foreach ( array( 'standard', 'reduced' ) as $rate ) {
				$base = $tax->{'subtotal_' . $rate} + $tax->{'discount_' . $rate};
				if ( 0.0 !== (float) $base ) {
					$tax_details[] = $tax->{'tax_rate_' . $rate} . '%対象 ' . $usces->get_currency( $base )
						. '（消費税 ' . $usces->get_currency( $tax->{'tax_' . $rate} ) . '）';
				}
			}
		} elseif ( $tax ) {
			$tax_details[] = '税率別内訳は、注文時の金額と照合できなかったため表示していません。';
		}
		$totals['合計'] = $order['total_full_price'];
		$summary = '';
		foreach ( $totals as $label => $amount ) {
			if ( '合計' === $label || '商品小計' === $label || 0.0 !== (float) $amount ) {
				$summary .= '<tr><td width="68%" align="right">' . self::escape( $label ) . '</td><td width="32%" align="right">'
					. self::escape( $usces->get_currency( $amount ) ) . '</td></tr>';
			}
		}
		$pdf->writeHTML( '<br><table cellpadding="3">' . $summary . '</table><p>' . self::lines( $tax_details ) . '</p>' );

		$payment = $usces->getPayments( $order['payment_name'] );
		$transfer = 'bill' === $type && in_array( $payment['settlement'] ?? '', array( 'transferAdvance', 'transferDeferred' ), true );
		$scheduled_shipping_date = 'nohin' === $type ? self::calendar_date( $order['delidue_date'] ?? null ) : '';
		$pdf->writeHTML( '<p>' . self::lines( array(
			empty( $order['payment_name'] ) ? '' : 'お支払い方法：' . $order['payment_name'],
			$transfer && ! empty( $options['transferee'] ) ? 'お振込先：' . $options['transferee'] : '',
			'' !== $scheduled_shipping_date ? '発送予定日：' . $scheduled_shipping_date : '',
			! $transfer && ! empty( $order['note'] ) ? '備考：' . $order['note'] : '',
		) ) . '</p>' );

		return $pdf->Output( '', 'S' );
	}

	private static function stamp_image_data( $path ) {
		// Give TCPDF the bytes so its cache cleanup does not own the attachment.
		$data = @file_get_contents( $path, false, null, 0, Download::STAMP_MAX_BYTES + 1 );
		if ( false === $data || '' === $data ) {
			throw new \RuntimeException( 'The stamp image could not be read.' );
		}
		$mime = strlen( $data ) <= Download::STAMP_MAX_BYTES ? Download::stamp_image_mime( @getimagesizefromstring( $data ) ) : false;
		if ( false === $mime ) {
			throw new \RuntimeException( 'The stamp image data is invalid or exceeds the document limits.' );
		}
		$temporary = tempnam( get_temp_dir(), 'sosc-stamp-' );
		if ( false === $temporary ) {
			throw new \RuntimeException( 'The temporary stamp image could not be created.' );
		}
		$jpeg_path = $temporary . '.jpg';
		try {
			// Decode the same bytes that will be rendered, since the attachment can also be replaced on disk.
			if ( strlen( $data ) !== file_put_contents( $temporary, $data ) ) {
				throw new \RuntimeException( 'The temporary stamp image could not be written.' );
			}
			$editor = wp_get_image_editor( $temporary );
			if ( is_wp_error( $editor ) ) {
				throw new \RuntimeException( 'The stamp image data could not be decoded.' );
			}
			if ( 'image/jpeg' !== $mime || ! function_exists( 'exif_read_data' ) ) {
				return $data;
			}
			$exif = @exif_read_data( $temporary );
			$orientation = (int) ( $exif['Orientation'] ?? 1 );
			if ( $orientation < 2 || $orientation > 8 ) {
				return $data;
			}
			// The browser preview honors EXIF even when upload-time rotation is disabled.
			$preview_orientation = static function ( $value, $filename ) use ( $orientation, $temporary ) {
				return $filename === $temporary ? $orientation : $value;
			};
			add_filter( 'wp_image_maybe_exif_rotate', $preview_orientation, PHP_INT_MAX, 2 );
			try {
				$rotated = $editor->maybe_exif_rotate();
			} finally {
				remove_filter( 'wp_image_maybe_exif_rotate', $preview_orientation, PHP_INT_MAX );
			}
			if ( is_wp_error( $rotated ) ) {
				throw new \RuntimeException( 'The stamp image orientation could not be applied.' );
			}
			if ( ! $rotated ) {
				return $data;
			}
			// Media conversion policies must not change the format of this temporary PDF asset.
			$keep_jpeg = static function ( $formats, $filename ) use ( $jpeg_path ) {
				if ( $filename === $jpeg_path ) {
					unset( $formats['image/jpeg'] );
				}
				return $formats;
			};
			add_filter( 'image_editor_output_format', $keep_jpeg, PHP_INT_MAX, 2 );
			try {
				$saved = $editor->save( $jpeg_path, 'image/jpeg' );
			} finally {
				remove_filter( 'image_editor_output_format', $keep_jpeg, PHP_INT_MAX );
			}
			$normalized = is_wp_error( $saved ) ? false : @file_get_contents( $saved['path'] );
			if ( false === $normalized || '' === $normalized ) {
				throw new \RuntimeException( 'The corrected stamp image could not be read.' );
			}
			return $normalized;
		} finally {
			if ( is_file( $jpeg_path ) ) {
				unlink( $jpeg_path );
			}
			unlink( $temporary );
		}
	}

	private static function new_pdf() {
		return new class( 'P', 'mm', 'A4', true, 'UTF-8' ) extends \TCPDF {
			public function draw_stamp( $bytes, $y ) {
				$page = $this->getPage();
				$offset = strlen( (string) $this->getPageBuffer( $page ) );
				$this->Image( '@' . $bytes, 176, $y, 16, 16, '', '', '', false, 300, '', false, false, 0, 'LT' );

				// TCPDF's alpha PNG path draws the image without returning an image ID.
				$added = substr( (string) $this->getPageBuffer( $page ), $offset );
				if ( 1 !== preg_match( '~/I\d+ Do\b~', $added ) ) {
					throw new \RuntimeException( 'The stamp image could not be rendered.' );
				}
			}

			public function Error( $message ) {
				throw new \RuntimeException( $message );
			}
		};
	}

	private static function historical_tax( array $condition ) {
		$mode = $condition['applicable_taxrate'] ?? '';
		$standard_only = 'standard' === $mode || ( '' === $mode && ! isset( $condition['tax_rate_reduced'] ) );
		$rates = array(
			'standard' => $condition['tax_rate'] ?? null,
			'reduced'  => $condition['tax_rate_reduced'] ?? null,
		);
		return new class( $standard_only, $rates ) extends \Welcart_Tax {
			public $has_saved_tax_categories = true;
			private $standard_only;
			private $rates;

			public function __construct( $standard_only, array $rates ) {
				$this->standard_only = $standard_only;
				$this->rates = $rates;
				parent::__construct();
			}

			public function set_cart( $cart = array() ) {
				$this->subtotal_standard = 0;
				$this->subtotal_reduced = 0;
				$this->cart_standard = array();
				$this->cart_reduced = array();
				$this->has_saved_tax_categories = true;
				foreach ( $cart as $item ) {
					$category = 'standard';
					if ( ! $this->standard_only ) {
						$records = usces_get_ordercart_meta( 'taxrate', $item['cart_id'] );
						$category = $records[0]['meta_key'] ?? '';
						if ( 1 !== count( (array) $records ) || ! in_array( $category, array( 'standard', 'reduced' ), true ) ) {
							$this->has_saved_tax_categories = false;
							$category = 'standard';
						} else {
							$line_rate = $records[0]['meta_value'] ?? '';
							$order_rate = $this->rates[ $category ];
							if ( '' !== $line_rate && ( ! is_numeric( $line_rate ) || ! is_numeric( $order_rate )
								|| (float) $line_rate !== (float) $order_rate ) ) {
								$this->has_saved_tax_categories = false;
							}
						}
					}
					$amount = (float) $item['price'] * (float) $item['quantity'];
					if ( 'reduced' === $category ) {
						$this->subtotal_reduced += $amount;
						$this->cart_reduced[] = $item;
					} else {
						$this->subtotal_standard += $amount;
						$this->cart_standard[] = $item;
					}
				}
			}
		};
	}

	private static function escape( $value, $decode_entities = true ) {
		$text = (string) $value;
		if ( $decode_entities ) {
			$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		}
		return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	private static function lines( array $values, $decode_entities = true ) {
		return implode( '<br>', array_map( static function ( $value ) use ( $decode_entities ) {
			return nl2br( self::escape( $value, $decode_entities ), false );
		}, array_filter( $values, static function ( $value ) { return null !== $value && '' !== $value; } ) ) );
	}

	private static function option_text( $value ) {
		$parts = array();
		$values = is_array( $value ) ? $value : array( $value );
		array_walk_recursive( $values, static function ( $part ) use ( &$parts ) {
			if ( is_scalar( $part ) ) {
				$parts[] = (string) $part;
			}
		} );
		return implode( ', ', $parts );
	}

	private static function name( array $address, $japanese ) {
		$parts = array( $address['name1'] ?? '', $address['name2'] ?? '' );
		return trim( implode( ' ', $japanese ? $parts : array_reverse( $parts ) ) );
	}

	private static function calendar_date( $value ) {
		if ( ! is_string( $value ) || ! preg_match( '/\A(\d{4})-(\d{2})-(\d{2})(?:[ T](?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,6})?)?\z/', $value, $parts ) ) {
			return '';
		}
		return checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ? substr( $parts[0], 0, 10 ) : '';
	}

}
