<?php
/**
 * Packing activation readiness checks.
 *
 * @package ShonanOnlineShortCode
 */

namespace ShonanOnline\ShortCode\Packing;

final class Readiness {
	public static function valid_shipping_amount( $amount ) {
		return is_numeric( $amount ) && is_finite( (float) $amount ) && (float) $amount >= 0;
	}

	public static function check( $settings = null, &$issues = null ) {
		$issues = array();
		global $wpdb, $usces;
		$settings = is_array( $settings ) ? $settings : Settings::all();
		$errors   = new \WP_Error();
		if ( ! isset( $usces ) || ! is_object( $usces ) || ! method_exists( $usces, 'get_delivery_method_index' ) || ! method_exists( $usces, 'get_shipping_charge_index' ) ) {
			$errors->add( 'welcart_missing', 'Welcartの配送連携を利用できません。Welcartの状態を確認してください。' );
			return $errors;
		}
		$boxes = $wpdb->get_results( 'SELECT * FROM ' . Database::table( 'boxes' ) . ' WHERE enabled=1 AND inner_width BETWEEN 1 AND 10000 AND inner_length BETWEEN 1 AND 10000 AND inner_depth BETWEEN 1 AND 10000 ORDER BY priority,id' );
		if ( ! is_array( $boxes ) || '' !== $wpdb->last_error ) {
			$errors->add( 'boxes_read_failed', '箱設定を確認できませんでした。データベースの状態を確認してください。' );
			return $errors;
		}
		$valid_boxes = array();
		foreach ( $boxes as $box ) {
			$charge_index = $usces->get_shipping_charge_index( $box->shipping_charge_id );
			$method_index = $usces->get_delivery_method_index( $box->delivery_method_id );
			if ( false !== $method_index && $method_index >= 0 && false !== $charge_index && $charge_index >= 0 && self::has_shipping_destination( $usces->options['shipping_charge'][ $charge_index ] ?? array() ) ) {
				$valid_boxes[] = $box;
			}
		}
		if ( ! $valid_boxes ) {
			$errors->add( 'boxes_missing', '有効な外箱を1件以上登録してください。' );
		}
		$skus = $wpdb->get_results( "SELECT s.meta_id,s.post_id,s.code,s.weight FROM {$wpdb->prefix}usces_skus s INNER JOIN {$wpdb->posts} p ON p.ID=s.post_id WHERE p.post_mime_type='item' AND p.post_status='publish'" );
		if ( ! is_array( $skus ) || '' !== $wpdb->last_error ) {
			$errors->add( 'skus_read_failed', '公開中SKUを確認できませんでした。データベースの状態を確認してください。' );
			return $errors;
		}
		$config_rows = $wpdb->get_results( 'SELECT c.* FROM ' . Database::table( 'skus' ) . " c INNER JOIN {$wpdb->prefix}usces_skus s ON s.post_id=c.post_id AND s.meta_id=c.sku_meta_id INNER JOIN {$wpdb->posts} p ON p.ID=s.post_id WHERE p.post_mime_type='item' AND p.post_status='publish' AND c.width BETWEEN 1 AND 10000 AND c.length BETWEEN 1 AND 10000 AND c.depth BETWEEN 1 AND 10000" );
		if ( ! is_array( $config_rows ) || '' !== $wpdb->last_error ) {
			$errors->add( 'sku_settings_read_failed', 'SKU梱包設定を確認できませんでした。データベースの状態を確認してください。' );
			return $errors;
		}
		$configs = array();
		foreach ( $config_rows as $config_row ) {
			$configs[ (int) $config_row->post_id . ':' . (int) $config_row->sku_meta_id ] = $config_row;
		}
		$product_rows = $wpdb->get_results( 'SELECT post_id,cool_required,keep_flat FROM ' . Database::table( 'products' ) );
		if ( ! is_array( $product_rows ) || '' !== $wpdb->last_error ) {
			$errors->add( 'product_settings_read_failed', '商品梱包設定を確認できませんでした。' );
			return $errors;
		}
		$products = array();
		foreach ( $product_rows as $product_row ) {
			$products[ (int) $product_row->post_id ] = $product_row;
		}
		$missing = 0;
		$unpackable = 0;
		$missing_posts = array();
		$unpackable_posts = array();
		$destinations = array();
		foreach ( (array) ( $usces->options['system']['target_market'] ?? array() ) as $country ) {
			$provinces = (array) ( $usces->options['province'][ $country ] ?? array() );
			// Welcart reserves the first entry for its unselected placeholder.
			foreach ( array_slice( $provinces, 1 ) as $province ) {
				$destinations[] = array( $country, $province );
			}
		}
		$missing_regions = array();
		$missing_region_posts = array();
		foreach ( $skus as $sku ) {
			if ( method_exists( $usces, 'getItemDivision' ) && 'shipped' !== $usces->getItemDivision( $sku->post_id ) ) {
				continue;
			}
			$sku_label = 'SKU ' . $sku->code . ' ';
			$no_weight = '1' === (string) $settings['use_weight'] && false === Settings::sku_weight( $sku->weight );
			if ( method_exists( $usces, 'getItemIndividualSCharge' ) && $usces->getItemIndividualSCharge( $sku->post_id ) ) {
				if ( $no_weight ) {
					$issues[ $sku->post_id ][] = $sku_label . '重量未設定（Welcart）';
					++$missing;
					$missing_posts[] = (int) $sku->post_id;
				}
				continue;
			}
			$config         = isset( $configs[ (int) $sku->post_id . ':' . (int) $sku->meta_id ] ) ? $configs[ (int) $sku->post_id . ':' . (int) $sku->meta_id ] : null;
			$margin         = $config && '1' === (string) $settings['use_margin'] && $config->margin_required ? (int) $config->margin : 0;
			$invalid_margin = $config && ( $margin < 0 || $margin > 1000 || ( $config->margin_required && '1' === (string) $settings['use_margin'] && $margin < 1 ) || $config->width + 2 * $margin > 10000 || $config->length + 2 * $margin > 10000 || $config->depth + 2 * $margin > 10000 );
			if ( ! $config || $invalid_margin || $no_weight ) {
				$fields = array();
				if ( ! $config ) {
					$fields[] = '寸法';
				}
				if ( $invalid_margin ) {
					$fields[] = 'マージン';
				}
				if ( $no_weight ) {
					$fields[] = '重量（Welcart）';
				}
				$issues[ $sku->post_id ][] = $sku_label . implode( '・', $fields ) . 'を確認';
				++$missing;
				$missing_posts[] = (int) $sku->post_id;
				continue;
			}
			$product = $products[ (int) $sku->post_id ] ?? null;
			if ( ! self::sku_fits_any_box( $config, $product, $settings, $valid_boxes, $usces ) ) {
				++$unpackable;
				$issues[ $sku->post_id ][] = $sku_label . '収納できる外箱なし';
				$unpackable_posts[] = (int) $sku->post_id;
				continue;
			}
			foreach ( $destinations as $destination ) {
				if ( ! self::sku_fits_any_box( $config, $product, $settings, $valid_boxes, $usces, $destination ) ) {
					$missing_regions[ implode( ' / ', $destination ) ] = true;
					$missing_region_posts[ (int) $sku->post_id ] = true;
					$issues[ $sku->post_id ][] = $sku_label . '配送先の送料不足';
				}
			}
		}
		if ( $missing ) {
			$errors->add( 'sku_settings_missing', sprintf( '公開中の配送対象SKUに必須設定不足が%d件あります。', $missing ), array_values( array_unique( $missing_posts ) ) );
		}
		if ( $unpackable ) {
			$errors->add( 'sku_box_missing', sprintf( '収納可能な有効外箱がない公開中SKUが%d件あります。', $unpackable ), array_values( array_unique( $unpackable_posts ) ) );
		}
		$delivery_id = Settings::welcart_id( $settings['individual_delivery_id'] ?? null );
		$shipping_id = Settings::welcart_id( $settings['individual_shipping_id'] ?? null );
		$individual_method_index = false === $delivery_id ? false : $usces->get_delivery_method_index( $delivery_id );
		$individual_charge_index = false === $shipping_id ? false : $usces->get_shipping_charge_index( $shipping_id );
		if ( $missing_regions ) {
			$errors->add( 'sku_region_shipping_missing', '収納できる箱に送料設定がない配送先: ' . implode( '、', array_keys( $missing_regions ) ), array_keys( $missing_region_posts ) );
		}
		if ( false === $individual_method_index || $individual_method_index < 0 || false === $individual_charge_index || $individual_charge_index < 0 || ! self::has_shipping_destination( $usces->options['shipping_charge'][ $individual_charge_index ] ?? array() ) ) {
			$errors->add( 'individual_delivery_missing', '個別対応配送用の配送方法と送料を選択してください。' );
		} else {
			$missing_individual = array();
			foreach ( $destinations as list( $country, $province ) ) {
				$amount = $usces->options['shipping_charge'][ $individual_charge_index ][ $country ][ $province ] ?? null;
				if ( ! self::valid_shipping_amount( $amount ) ) {
					$missing_individual[] = $country . ' / ' . $province;
				}
			}
			if ( $missing_individual ) {
				$errors->add( 'individual_region_shipping_missing', '個別対応配送の送料設定がない配送先: ' . implode( '、', $missing_individual ) );
			}
		}
		return $errors;
	}

	public static function sku_fits_any_box( $config, $product, $settings, $boxes, $usces, $destination = null ) {
		$margin = '1' === (string) $settings['use_margin'] && $config->margin_required ? (int) $config->margin : 0;
		$keep_flat = '1' === (string) $settings['use_keep_flat'] && $product && (int) $product->keep_flat;
		$needs_cool = '1' === (string) $settings['use_cool'] && $product && (int) $product->cool_required;
		foreach ( $boxes as $box ) {
			$method_index = $usces->get_delivery_method_index( $box->delivery_method_id );
			$charge_index = $usces->get_shipping_charge_index( $box->shipping_charge_id );
			if ( false === $method_index || $method_index < 0 || false === $charge_index || $charge_index < 0 || ! self::has_shipping_destination( $usces->options['shipping_charge'][ $charge_index ] ?? array() ) ) {
				continue;
			}
			if ( $needs_cool && empty( $usces->options['delivery_method'][ $method_index ]['cool_category'] ) ) {
				continue;
			}
			if ( null !== $destination ) {
				list( $country, $province ) = $destination;
				$amount = $usces->options['shipping_charge'][ $charge_index ][ $country ][ $province ] ?? null;
				if ( ! self::valid_shipping_amount( $amount ) ) {
					continue;
				}
			}
			if ( self::fits_box( (int) $config->width + 2 * $margin, (int) $config->length + 2 * $margin, (int) $config->depth + 2 * $margin, $box, $keep_flat ) ) {
				return true;
			}
		}
		return false;
	}

	private static function fits_box( $width, $length, $depth, $box, $keep_flat ) {
		if ( $keep_flat ) {
			return $depth <= (int) $box->inner_depth
				&& ( ( $width <= (int) $box->inner_width && $length <= (int) $box->inner_length )
					|| ( $length <= (int) $box->inner_width && $width <= (int) $box->inner_length ) );
		}
		$item = array( $width, $length, $depth );
		$inside = array( (int) $box->inner_width, (int) $box->inner_length, (int) $box->inner_depth );
		sort( $item, SORT_NUMERIC );
		sort( $inside, SORT_NUMERIC );
		return $item[0] <= $inside[0] && $item[1] <= $inside[1] && $item[2] <= $inside[2];
	}

	private static function has_shipping_destination( $charge ) {
		if ( ! is_array( $charge ) ) {
			return false;
		}
		foreach ( $charge as $country_values ) {
			if ( ! is_array( $country_values ) ) {
				continue;
			}
			foreach ( $country_values as $amount ) {
				if ( self::valid_shipping_amount( $amount ) ) {
					return true;
				}
			}
		}
		return false;
	}
}
