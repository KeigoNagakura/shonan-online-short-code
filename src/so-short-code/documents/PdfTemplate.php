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
		$delivery_address = self::address( $data->deliveri, $japanese_address );
		$has_delivery = '' !== $delivery_name || '' !== $delivery_company || '' !== $delivery_address;
		$ship_to = 'nohin' === $type && 1 === (int) ( $options['system']['pdf_delivery'] ?? 0 ) && $has_delivery;
		$address = $ship_to ? $data->deliveri : $data->customer;
		if ( '' === $company && '' === $name ) {
			$company = $ship_to ? $delivery_company : (string) $usces->get_order_meta_value( 'cscs_company', $order['ID'] );
			$name    = self::name( $address, $japanese_address );
		}
		$recipient = self::lines( array(
			'' !== $company ? $company . ' 御中' : '',
			'' !== $name ? $name . ' 様' : '',
			self::address( $address, $japanese_address ),
		) );
		$seller = self::lines( array(
			get_option( 'blogname' ),
			$options['company_name'] ?? '',
			$options['zip_code'] ?? '',
			$options['address1'] ?? '',
			$options['address2'] ?? '',
			empty( $options['tel_number'] ) ? '' : 'TEL ' . $options['tel_number'],
			empty( $options['business_registration_number'] ) ? '' : '登録番号 ' . $options['business_registration_number'],
		) );
		$order_date = self::calendar_date( $order['date'] );
		$receipt_date = 'receipt' === $type ? self::calendar_date( $usces->get_order_meta_value( 'receipted_date', $order['ID'] ) ) : '';
		$order_info = self::lines( array(
			'注文番号 ' . $order_number,
			'' !== $order_date ? '注文日 ' . $order_date : '',
			'' !== $receipt_date ? '入金日 ' . $receipt_date : '',
		) );
		$pdf->writeHTML(
			'<h1 style="color:#15384a">' . self::escape( $title ) . '</h1>'
			. '<p>' . $order_info . '</p>'
			. '<table cellpadding="5"><tr><td width="55%">' . $recipient . '</td><td width="45%">' . $seller . '</td></tr></table>',
			true, false, true, false, ''
		);
		if ( $stamp ) {
			if ( false === $pdf->Image( $stamp, 176, '', 16, 16, '', '', '', false, 300, '', false, false, 0, true ) ) {
				throw new \RuntimeException( 'The stamp image could not be rendered.' );
			}
			$pdf->Ln( 18 );
		}
		if ( 'nohin' === $type && ! $ship_to && $has_delivery ) {
			$pdf->writeHTML( '<p>配送先<br>' . self::lines( array(
				'' !== $delivery_company ? $delivery_company . ' 御中' : '',
				'' !== $delivery_name ? $delivery_name . ' 様' : '',
				$delivery_address,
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
			$has_saved_rates = isset( $data->condition['tax_mode'], $data->condition['tax_rate'] )
				&& in_array( $data->condition['tax_mode'], array( 'include', 'exclude' ), true )
				&& is_numeric( $data->condition['tax_rate'] )
				&& ( 0.0 === (float) $tax->subtotal_reduced || is_numeric( $data->condition['tax_rate_reduced'] ?? null ) );
			$tax_breakdown_available =
				$has_saved_rates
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
				$label .= '<br>' . self::lines( array( urldecode( (string) $key ) . '：' . $value ) );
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
		$pdf->writeHTML( '<p>' . self::lines( array(
			empty( $order['payment_name'] ) ? '' : 'お支払い方法：' . $order['payment_name'],
			$transfer && ! empty( $options['transferee'] ) ? 'お振込先：' . $options['transferee'] : '',
			'nohin' === $type && ! empty( $order['delidue_date'] ) ? '発送日：' . $order['delidue_date'] : '',
			! $transfer && ! empty( $order['note'] ) ? '備考：' . $order['note'] : '',
		) ) . '</p>' );

		return $pdf->Output( '', 'S' );
	}

	private static function new_pdf() {
		return new class( 'P', 'mm', 'A4', true, 'UTF-8' ) extends \TCPDF {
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

	private static function escape( $value ) {
		return htmlspecialchars( html_entity_decode( (string) $value, ENT_QUOTES, 'UTF-8' ), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	private static function lines( array $values ) {
		return implode( '<br>', array_map( static function ( $value ) {
			return nl2br( self::escape( $value ), false );
		}, array_filter( $values, static function ( $value ) { return null !== $value && '' !== $value; } ) ) );
	}

	private static function option_text( $value ) {
		$parts = array();
		$values = is_array( $value ) ? $value : array( $value );
		array_walk_recursive( $values, static function ( $part ) use ( &$parts ) {
			if ( is_scalar( $part ) ) {
				$parts[] = rawurldecode( (string) $part );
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

	private static function address( array $address, $japanese ) {
		$zip = trim( (string) ( $address['zipcode'] ?? '' ) );
		$address['zip'] = '' !== $zip ? $zip : ( $address['zip'] ?? '' );
		if ( in_array( $address['pref'] ?? '', array( '-- Select --', __( '-- Select --', 'usces' ) ), true ) ) {
			$address['pref'] = '';
		}
		$address['country'] = ( $address['country'] ?? '' ) ?: ( $address['country_code'] ?? '' );
		$fields = $japanese
			? array( 'zip', 'pref', 'address1', 'address2', 'address3' )
			: array( 'address2', 'address3', 'address1', 'pref', 'zip', 'country' );
		if ( $japanese && ! in_array( $address['country_code'] ?? $address['country'], array( '', 'JP', 'Japan', '日本' ), true ) ) {
			$fields[] = 'country';
		}
		$parts = array_map( static function ( $field ) use ( $address ) {
			return trim( (string) ( $address[ $field ] ?? '' ) );
		}, $fields );
		return implode( ' ', array_filter( $parts, 'strlen' ) );
	}
}
