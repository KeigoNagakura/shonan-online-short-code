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
	private const INTRODUCTIONS = array(
		'mitumori' => '下記のとおりお見積り申し上げます。',
		'bill'     => '下記のとおりご請求申し上げます。',
		'nohin'    => '納品明細は下記のとおりです。',
		'receipt'  => '下記、正に領収いたしました。',
	);

	public static function render( $data, $type, $company, $name, $stamp, $order_number ) {
		global $usces;
		$order   = $data->order;
		$options = $usces->options;
		$title   = self::TITLES[ $type ];
		$pdf     = self::new_pdf( $title, $order_number );
		$pdf->setPrintFooter( false );
		$pdf->SetMargins( 23.5, 47, 19.5 );
		$pdf->SetAutoPageBreak( true, 18 );
		$pdf->SetTitle( $title );
		$pdf->SetCreator( 'Shonan Online Short Code' );
		$pdf->SetFont( 'msgothic', '', 10 );
		$pdf->SetLineWidth( 0.18 );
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
		$store_name = get_option( 'blogname' );
		$company_name = $options['company_name'] ?? '';
		$seller = array(
			$options['zip_code'] ?? '',
			$options['address1'] ?? '',
			$options['address2'] ?? '',
			empty( $options['tel_number'] ) ? '' : 'TEL：' . $options['tel_number'],
			empty( $options['business_registration_number'] ) ? '' : '事業者登録番号：' . $options['business_registration_number'],
		);
		$order_date = self::calendar_date( $order['date'] );
		$receipt_date = 'receipt' === $type ? self::calendar_date( $usces->get_order_meta_value( 'receipted_date', $order['ID'] ) ) : '';
		$seller_page = $pdf->getPage();
		$pdf->writeHTMLCell( 50, 0, 78.5, 34, '<b style="font-size:18pt">' . self::escape( $title ) . '</b>', 0, 1, false, true, 'C' );
		$pdf->Line( 78.5, 43.7, 128.5, 43.7, array( 'width' => 0.36 ) );
		$pdf->writeHTMLCell( 50, 0, 78.5, 45.3, self::date_label( $receipt_date ?: $order_date ), 0, 1, false, true, 'C' );
		$pdf->writeHTMLCell( 12, 0, 145, 35.2, 'No.', 0, 1 );
		$pdf->writeHTMLCell( 36, 0, 155, 35.2, self::escape( $order_number, false ), 0, 1, false, true, 'R' );
		$order_rule_y = max( 39.5, $pdf->GetY() );
		$pdf->Line( 144, $order_rule_y, 192, $order_rule_y );
		$recipient_y = max( 58.9, $order_rule_y + 2 );

		if ( '' !== $company ) {
			$pdf->writeHTMLCell( 68, 0, 23.5, $recipient_y, '<b style="font-size:12pt">' . self::lines( array( $company ), ! $custom_recipient ) . '</b>', 0, 1 );
			$company_end = $pdf->GetY();
			$pdf->writeHTMLCell( 18, 0, 92, $recipient_y, '<b style="font-size:12pt">御中</b>', 0, 1 );
			$recipient_rule = max( $recipient_y + 6.9, $company_end + 1 );
			$pdf->Line( 23.1, $recipient_rule, 112.9, $recipient_rule, array( 'width' => 0.42 ) );
			$recipient_y = $recipient_rule + 5.5;
		}
		if ( '' !== $name ) {
			$pdf->writeHTMLCell( 89, 0, 23.5, $recipient_y, '<b style="font-size:12pt">' . self::lines( array( $name . ' 様' ), ! $custom_recipient ) . '</b>', 0, 1 );
			if ( '' === $company ) {
				$pdf->Line( 23.1, $pdf->GetY(), 112.9, $pdf->GetY(), array( 'width' => 0.42 ) );
			}
		}
		$recipient_end_page = $pdf->getPage();
		$recipient_end_y = max( $recipient_y, $pdf->GetY() );

		// Lay out the two columns independently so a long recipient never moves the stamp.
		$pdf->setPage( $seller_page );
		$seller_x = 135.8;
		$seller_width = 54.7;
		$pdf->writeHTMLCell( $seller_width, 0, $seller_x, max( 58.1, $order_rule_y + 2 ),
			'<b style="font-size:13pt">' . self::escape( $store_name ) . '</b>', 0, 1 );
		$company_y = max( 68.5, $pdf->GetY() + 2 );
		$stamp_bottom = 0;
		$stamp_page = 0;
		if ( $stamp ) {
			if ( $company_y + 17 > $pdf->getPageHeight() - 18 ) {
				$pdf->AddPage();
				$company_y = $pdf->GetY();
			}
			$stamp_data = self::stamp_image_data( $stamp );
			list( $image_width, $image_height ) = getimagesizefromstring( $stamp_data );
			$stamp_height = 17 * min( 1, $image_height / $image_width );
			$stamp_y = $company_y - min( 5.6, $stamp_height / 2 );
			$pdf->draw_stamp( $stamp_data, $stamp_y );
			$stamp_bottom = $stamp_y + $stamp_height;
			$stamp_page = $pdf->getPage();
		}
		$company_page = $pdf->getPage();
		$pdf->writeHTMLCell( $stamp ? 38 : $seller_width, 0, $seller_x, $company_y, self::escape( $company_name ), 0, 1 );
		$address_y = $pdf->GetY() + 1;
		if ( $pdf->getPage() === $company_page ) {
			$address_y = max( $address_y, $company_y + 5.9 );
		}
		foreach ( $seller as $line ) {
			if ( '' === $line ) {
				continue;
			}
			$width = $stamp_page === $pdf->getPage() && $address_y < $stamp_bottom ? 39 : $seller_width;
			$address_page = $pdf->getPage();
			$pdf->writeHTMLCell( $width, 0, $seller_x, $address_y, '<span style="font-size:9pt">' . self::lines( array( $line ) ) . '</span>', 0, 1 );
			$address_y = $address_page === $pdf->getPage() ? max( $address_y + 5.9, $pdf->GetY() ) : $pdf->GetY() + 1;
		}
		if ( $recipient_end_page > $pdf->getPage() ) {
			$pdf->setPage( $recipient_end_page );
			$pdf->SetY( $recipient_end_y );
		}
		if ( $recipient_end_page === $pdf->getPage() ) {
			$pdf->SetY( max( $recipient_end_y, $pdf->GetY() ) );
		}
		$pdf->SetY( max( $pdf->getPage() === 1 ? 98.7 : 0, $pdf->GetY() + 1.5 ) );
		if ( 'nohin' === $type && ! $ship_to && $has_delivery ) {
			$pdf->writeHTML( '<p>配送先<br>' . self::lines( array(
				'' !== $delivery_company ? $delivery_company . ' 御中' : '',
				'' !== $delivery_name ? $delivery_name . ' 様' : '',
			) ) . '</p>' );
		}
		$pdf->writeHTML( '<p><b>' . self::INTRODUCTIONS[ $type ] . '</b></p>' );
		$pdf->SetY( max( $pdf->getPage() === 1 ? 108.2 : 0, $pdf->GetY() ) );
		$pdf->writeHTML( '<table cellpadding="1"><tr><td width="45%"><b>ご注文日：</b> ' . self::date_label( $order_date )
			. '</td><td width="55%"><b>お支払い方法：</b> ' . self::escape( $order['payment_name'] ) . '</td></tr></table>',
			true, false, true, false, '' );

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
			$standard_rate = self::saved_tax_rate( $data->condition['tax_rate'] ?? null );
			$reduced_rate = self::saved_tax_rate( $data->condition['tax_rate_reduced'] ?? null );
			// Do not pass invalid historical rates or fall back to present-day rates.
			$condition['tax_rate'] = $standard_rate ?? 0;
			$condition['tax_rate_reduced'] = $reduced_rate ?? 0;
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
			$taxable_fees = 'all' === $condition['tax_target'] ? $order['shipping_charge'] + $order['cod_fee'] : 0;
			$saved_base = $order['item_total_price'] + $order['discount'] + $taxable_fees;
			$calculated_base = $tax->subtotal_standard + $tax->subtotal_reduced + $tax->discount_standard + $tax->discount_reduced;
			$decimal = (int) $usces->get_currency_decimal();
			// Welcart can replace the line-derived subtotals with saved order metadata.
			$matches_tax_subtotals = round( $tax->cart_subtotal_standard + $taxable_fees, $decimal ) === round( (float) $tax->subtotal_standard, $decimal )
				&& round( $tax->cart_subtotal_reduced, $decimal ) === round( (float) $tax->subtotal_reduced, $decimal );
			$has_saved_tax_settings = 'activate' === ( $data->condition['tax_display'] ?? null )
				&& in_array( $data->condition['tax_target'] ?? null, array( 'products', 'all' ), true )
				&& in_array( $data->condition['tax_method'] ?? null, array( 'cutting', 'bring', 'rounding' ), true )
				&& in_array( $data->condition['tax_mode'] ?? null, array( 'include', 'exclude' ), true )
				&& null !== $standard_rate
				&& ( null !== $reduced_rate
					|| ( empty( $tax->cart_reduced ) && 0.0 === (float) $tax->subtotal_reduced ) );
			$tax_breakdown_available =
				$has_saved_tax_settings
				&& $tax->has_saved_tax_categories
				&& $matches_tax_subtotals
				&& round( (float) $saved_base, $decimal ) === round( (float) $calculated_base, $decimal )
				&& round( (float) $order['discount'], $decimal ) === round( (float) ( $tax->discount_standard + $tax->discount_reduced ), $decimal )
				&& self::matches_saved_tax( $order, $tax, $decimal, $included );
			if ( $tax_breakdown_available ) {
				$reduced_items = array_column( (array) $tax->cart_reduced, 'cart_id' );
			}
		}
		$currency = $usces->get_currency_code();
		$amount_heading = '金額(' . ( 'JPY' === $currency ? '円' : $currency ) . ')';
		// Fit comma-separated six- and seven-digit yen values at the summary's font size.
		$columns = array( 'SKU' => 25.4, '商品' => 48.5, '単価' => 8.4, '数量' => 7.2, $amount_heading => 10.5 );
		$headings = '';
		foreach ( $columns as $heading => $width ) {
			$headings .= '<th width="' . $width . '%" align="center" style="height:5.9mm"><b>' . self::escape( $heading ) . '</b></th>';
		}
		$widths = array_values( $columns );
		$margins = $pdf->getMargins();
		$table_width = $pdf->getPageWidth() - $margins['left'] - $margins['right'];
		$rows = '';
		$detail_total = 0.0;
		foreach ( (array) $data->cart as $item ) {
			$quantity = $item['quantity'];
			$price    = $item['price'];
			$row_total = $price * $quantity;
			$detail_total += $row_total;
			$label    = self::lines( array( $item['item_name'], $item['sku_name'] ?? '' ), false );
			foreach ( (array) ( $item['options'] ?? array() ) as $key => $value ) {
				$value = self::option_text( wel_safe_maybe_unserialize( $value ) );
				// Welcart stores option names and values after decoding the cart input.
				$label .= '<br>' . self::lines( array( (string) $key . '：' . $value ), false );
			}
			$sku = self::escape( $item['sku_code'], false );
			if ( in_array( $item['cart_id'], $reduced_items, true ) ) {
				$sku .= '（※）';
			}
			$rows .= '<tr nobr="true"><td width="' . $widths[0] . '%" style="height:7.9mm">' . $sku . '</td>'
				. '<td width="' . $widths[1] . '%">' . $label . '</td>'
				. '<td width="' . $widths[2] . '%" align="right">' . self::detail_number( $pdf, $usces->get_currency( $price ), $table_width * $widths[2] / 100 ) . '</td>'
				. '<td width="' . $widths[3] . '%" align="right">' . self::detail_number( $pdf, $quantity, $table_width * $widths[3] / 100 ) . '</td>'
				. '<td width="' . $widths[4] . '%" align="right">' . self::detail_number( $pdf, $usces->get_currency( $row_total ), $table_width * $widths[4] / 100 ) . '</td></tr>';
		}
		$item_count = count( (array) $data->cart );
		if ( $item_count < 4 && $pdf->getPage() === 1 && $pdf->GetY() < 130 ) {
			$blank_cells = '';
			foreach ( $widths as $width ) {
				$blank_cells .= '<td width="' . $width . '%" style="height:8.9mm"></td>';
			}
			$rows .= str_repeat( '<tr nobr="true">' . $blank_cells . '</tr>', 4 - $item_count );
		}
		$pdf->writeHTML( '<table border="1" style="padding:1.6mm 2px 0"><thead><tr style="background-color:#f0f0f0">'
			. $headings . '</tr></thead>' . $rows . '</table>', true, false, true, false, '' );

		$totals = array(
			'商品合計'     => $order['item_total_price'],
			'値引き・調整' => $order['discount'],
			'送料'         => $order['shipping_charge'],
			'代引手数料'   => $order['cod_fee'],
			'利用ポイント' => -$order['usedpoint'],
		);
		// Welcart stores the order subtotal to two decimal places. A filter can also adjust it.
		$subtotal_matches = round( $detail_total, 2 ) === round( (float) $order['item_total_price'], 2 );
		$tax_warnings = $subtotal_matches ? array() : array(
			'明細合計 ' . $usces->get_currency( $detail_total ) . ' と注文記録の商品合計が一致していません。店舗へお問い合わせください。',
		);
		if ( 0.0 !== (float) $order['tax'] ) {
			$totals['消費税'] = $order['tax'];
		}
		$tax_rows = '';
		$tax_row_count = 0;
		if ( $tax_breakdown_available && $subtotal_matches ) {
			$totals[ $included ? '内消費税' : '消費税' ] = $included ? $tax->tax_standard + $tax->tax_reduced : $order['tax'];
			foreach ( array( 'standard', 'reduced' ) as $rate ) {
				$base = $tax->{'subtotal_' . $rate} + $tax->{'discount_' . $rate};
				if ( 0.0 !== (float) $base || ( 'reduced' === $rate && $reduced_items ) ) {
					++$tax_row_count;
					$rate_label = self::escape( $tax->{'tax_rate_' . $rate} . '%' );
					$tax_rows .= '<tr nobr="true"><td width="26%"></td><td width="20%">（' . $rate_label . '対象</td>'
						. '<td width="13%" align="right">' . self::escape( $usces->get_currency( $base ) ) . '</td>'
						. '<td width="23%" align="center">' . $rate_label . '消費税</td>'
						. '<td width="18%" align="right">' . self::escape( $usces->get_currency( $tax->{'tax_' . $rate} ) ) . '）</td></tr>';
				}
			}
		} elseif ( $tax ) {
			$tax_warnings[] = '税率別内訳は、注文時の金額と照合できなかったため表示していません。';
		}
		$totals['合計'] = $order['total_full_price'];
		$summary = '';
		$summary_row_count = 0;
		foreach ( $totals as $label => $amount ) {
			if ( in_array( $label, array( '合計', '商品合計', '送料', '代引手数料' ), true ) || 0.0 !== (float) $amount ) {
				++$summary_row_count;
				$line = '合計' === $label ? 'border-top:1pt solid #222;border-bottom:1pt solid #222;font-weight:bold' : 'border-bottom:0.5pt solid #222';
				$summary .= '<tr nobr="true"><td width="58.6%" style="height:6.5mm"></td><td width="24.4%" align="center" style="' . $line . '">' . self::escape( '合計' === $label ? '総合計金額' : $label )
					. '</td><td width="17%" align="right" style="' . $line . '">'
					. self::escape( $usces->get_currency( $amount ) ) . '</td></tr>';
			}
		}
		// Allow room for the separator, totals, and their tax breakdown as one block.
		$summary_height = 16 + 6.5 * $summary_row_count;
		if ( $tax_row_count ) {
			$summary_height += 8 + 6 * $tax_row_count;
		}
		if ( $reduced_items ) {
			$summary_height += 6;
		}
		if ( $pdf->GetY() + $summary_height > $pdf->getPageHeight() - $pdf->getBreakMargin() ) {
			$pdf->AddPage();
		}
		$pdf->Ln( 2.5 );
		$pdf->writeHTML( '<br><hr><table cellpadding="2">' . $summary . '</table>' );
		if ( '' !== $tax_rows ) {
			$pdf->writeHTML( '<table cellpadding="2">' . $tax_rows . '</table>' );
		}
		if ( $reduced_items ) {
			$legend_y = $pdf->GetY() - ( '' !== $tax_rows ? 5.5 : 0 );
			$pdf->writeHTMLCell( 167, 0, 23.5, max( $pdf->getMargins()['top'], $legend_y ), '（※）は軽減税率対象', 0, 1, false, true, 'R' );
		}
		if ( $tax_warnings ) {
			$pdf->writeHTML( '<p>' . self::lines( $tax_warnings ) . '</p>' );
		}

		$payment = $usces->getPayments( $order['payment_name'] );
		$transfer = 'bill' === $type && in_array( $payment['settlement'] ?? '', array( 'transferAdvance', 'transferDeferred' ), true );
		$scheduled_shipping_date = 'nohin' === $type ? self::calendar_date( $order['delidue_date'] ?? null ) : '';
		$footer_details = self::lines( array(
			$transfer && ! empty( $options['transferee'] ) ? 'お振込先：' . $options['transferee'] : '',
			'' !== $scheduled_shipping_date ? '発送予定日：' . $scheduled_shipping_date : '',
		) );
		if ( '' !== $footer_details ) {
			$pdf->writeHTML( '<p>' . $footer_details . '</p>' );
		}

		return $pdf->Output( '', 'S' );
	}

	private static function saved_tax_rate( $value ) {
		if ( ! is_numeric( $value ) ) {
			return null;
		}
		// Welcart's tax engine calculates with non-negative integer rates.
		$rate = (int) $value;
		return $rate >= 0 && (float) $value === (float) $rate ? $rate : null;
	}

	private static function matches_saved_tax( array $order, $tax, $decimal, $included ) {
		global $usces;
		// Welcart stores zero for inclusive orders in both the order and its tax metadata.
		$order_tax_matches = $included
			? 0.0 === (float) $order['tax']
			: round( (float) $order['tax'], $decimal ) === round( (float) $tax->tax, $decimal );
		if ( ! $order_tax_matches ) {
			return false;
		}
		if ( empty( $order['ID'] ) ) {
			return true;
		}
		// Welcart casts saved subtotals and discounts to floats before calculation.
		foreach ( array( 'subtotal_standard', 'subtotal_reduced', 'discount_standard', 'discount_reduced' ) as $key ) {
			$saved = $usces->get_order_meta_value( $key, $order['ID'] );
			if ( null !== $saved && ( ! is_numeric( $saved ) || ! is_finite( (float) $saved ) ) ) {
				return false;
			}
		}
		foreach ( array( 'tax_standard', 'tax_reduced' ) as $key ) {
			$saved = $usces->get_order_meta_value( $key, $order['ID'] );
			if ( null === $saved ) {
				continue;
			}
			$matches = $included
				? 0.0 === (float) $saved
				: round( (float) $saved, $decimal ) === round( (float) $tax->{$key}, $decimal );
			if ( ! is_numeric( $saved ) || ! $matches ) {
				return false;
			}
		}
		return true;
	}

	private static function detail_number( $pdf, $value, $cell_width ) {
		$value = html_entity_decode( (string) $value, ENT_QUOTES, 'UTF-8' );
		$text = self::escape( $value, false );
		// Reserve both 2px side paddings and a small rounding margin in TCPDF.
		$available = $cell_width - 1.5;
		$width = $pdf->GetStringWidth( $value );
		if ( $width <= $available ) {
			return $text;
		}
		$stretch = (int) floor( 100 * $available / $width );
		return '<span style="font-stretch:' . max( 1, $stretch ) . '%">' . $text . '</span>';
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

	private static function new_pdf( $title = '', $order_number = '' ) {
		return new class( $title, $order_number ) extends \TCPDF {
			private $document_title;
			private $order_number;

			public function __construct( $title, $order_number ) {
				parent::__construct( 'P', 'mm', 'A4', true, 'UTF-8' );
				$this->document_title = $title;
				$this->order_number = (string) $order_number;
			}

			public function Header() {
				$this->SetFont( 'msgothic', '', 11 );
				$this->Rect( 23.5, 35.6, 22.3, 7.6 );
				$this->SetXY( 27, 35.6 );
				$this->Cell( 0, 7.6, $this->getAliasNumPage() . ' / ' . $this->getAliasNbPages() );
				if ( $this->getPage() > 1 ) {
					$this->SetXY( 52, 35.6 );
					$this->Cell( 24, 7.6, $this->document_title );
					$this->SetFontSize( 10 );
					$this->SetXY( 80, 35.6 );
					$this->Cell( 110.5, 7.6, 'No. ' . $this->order_number, 0, 0, 'R', false, '', 1 );
				}
			}

			public function draw_stamp( $bytes, $y ) {
				$page = $this->getPage();
				$offset = strlen( (string) $this->getPageBuffer( $page ) );
				$this->Image( '@' . $bytes, 175.5, $y, 17, 17, '', '', '', false, 300, '', false, false, 0, 'LT' );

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
			public $cart_subtotal_standard = 0.0;
			public $cart_subtotal_reduced = 0.0;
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
				$this->cart_subtotal_standard = (float) $this->subtotal_standard;
				$this->cart_subtotal_reduced = (float) $this->subtotal_reduced;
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

	private static function date_label( $date ) {
		return '' === $date ? '' : sprintf( '%d年%d月%d日', substr( $date, 0, 4 ), substr( $date, 5, 2 ), substr( $date, 8, 2 ) );
	}

}
