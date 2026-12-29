<?php
use ShonanOnline\ShortCode\Packing\{Admin, WelcartIntegration};

define('DAY_IN_SECONDS', 86400);
$welcart_available = ! in_array('--without-welcart', $argv, true);
if ($welcart_available) {
	define('USCES_VERSION', 'fixture');
}
foreach (['Admin', 'Database', 'Settings', 'WelcartIntegration'] as $class) {
	require __DIR__ . '/../src/so-short-code/packing/src/' . $class . '.php';
}

function sosc_get_value($key, $default) { return $GLOBALS['packing_settings'][$key] ?? $default; }
function sosc_welcart_is_available() { return $GLOBALS['welcart_available']; }
function current_user_can($capability) { return true; }
function add_action($hook, $callback, ...$args) { $GLOBALS['actions'][$hook] = $callback; }
function add_filter($hook, $callback, ...$args) { $GLOBALS['filters'][$hook] = $callback; }
function add_submenu_page($parent, $title, $label, $capability, $slug, $callback) { $GLOBALS['menus'][] = $slug; }
function absint($value) { return abs((int) $value); }
function esc_html($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_html__($value, $domain) { return esc_html($value); }
function wp_unslash($value) { return $value; }
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
function admin_url($path) { return 'https://example.invalid/wp-admin/' . $path; }
function wp_create_nonce($action) { return 'fixture-nonce'; }
function check_ajax_referer($action, $key) {}
function is_wp_error($value) { return false; }
function wp_send_json_error($data, $status) { throw new ConsentResponse($data['message'], $status); }
function wp_send_json_success() { throw new ConsentResponse('success', 200); }
function sanitize_text_field($value) { return trim($value); }
function sanitize_key($value) { return strtolower($value); }
function wp_die($message, $title, $args) { throw new PurchaseRejected($message, $args['response']); }

class PurchaseRejected extends RuntimeException {}
class ConsentResponse extends RuntimeException {}

function assert_purchase_rejected($validate, $status) {
	try {
		$validate();
	} catch (PurchaseRejected $error) {
		if ($error->getCode() === $status) {
			return;
		}
		throw $error;
	}
	throw new RuntimeException("Purchase validation should have returned $status");
}

$wpdb = new class {
	public $prefix = 'wp_';
	public $row;
	public $updates = 0;
	public $updated_data;
	public function prepare($sql, ...$values) { return sprintf($sql, ...$values); }
	public function get_row($query) { return $this->row; }
	public function get_var($query) { return $this->row->snapshot ?? null; }
	public function update($table, $data, $where, ...$formats) {
		++$this->updates;
		$this->updated_data = $data;
		return 1;
	}
};
$saved = (object) [
	'status' => 'confirmed',
	'snapshot' => '{"result":{"boxes":[{"name":"Fixture box","shipping":800}]}}',
	'shipping_total' => 800,
	'individual_state' => null,
];
$uncalculated = (object) ['status' => 'uncalculated', 'snapshot' => null];
$cases = $welcart_available ? [
	['off', '0', '0', false, ['sosc_packing_individual']],
	['preparing', '1', '0', false, ['sosc_packing_individual', 'sosc_packing']],
	['ready', '1', '1', true, ['sosc_packing_individual', 'sosc_packing']],
] : [['Welcart unavailable', '1', '1', false, []]];
foreach ($cases as [$state, $selected, $ready, $active, $expected_menus]) {
	$packing_settings = ['packing_feature_is_check' => $selected, 'packing_runtime_ready' => $ready];
	$actions = $filters = $menus = [];
	WelcartIntegration::register();
	Admin::register_menu();
	$history_hook = isset($actions['usces_action_order_edit_form_detail_bottom']);
	$mail_hook = isset($filters['usces_filter_send_order_mail_shipping']);
	$checkout_filters = array_diff(array_keys($filters), ['usces_filter_send_order_mail_shipping', 'usces_filter_delivery_check', 'usces_filter_confirm_inform']);
	if ($history_hook !== $welcart_available || $menus !== $expected_menus
		|| $mail_hook !== $welcart_available
		|| isset($filters['usces_filter_delivery_check']) !== $welcart_available
		|| isset($filters['usces_filter_confirm_inform']) !== $welcart_available
		|| ($active ? count($checkout_filters) !== 7 : $checkout_filters !== [])
		|| isset($actions['usces_purchase_validate']) !== $welcart_available
		|| isset($actions['template_redirect'])) {
		throw new RuntimeException("Unexpected hook or menu registration for $state");
	}
	if (!$history_hook) {
		continue;
	}
	foreach ([[null, $active ? '箱詰め未計算' : ''], [$uncalculated, $active ? '箱詰め未計算' : ''], [$saved, 'Fixture box / 800']] as [$row, $expected]) {
		$wpdb->row = $row;
		ob_start();
		WelcartIntegration::order_panel(['ID' => 1], [], []);
		$html = ob_get_clean();
		if ('' === $expected ? '' !== $html : !str_contains($html, $expected)) {
			throw new RuntimeException("Unexpected order panel for $state, " . ($row->status ?? 'no record'));
		}
	}
	$standard_mail = 'Standard shipping';
	$wpdb->row = $uncalculated;
	if ($standard_mail !== WelcartIntegration::mail_shipping($standard_mail, ['ID' => 1], [])) {
		throw new RuntimeException("Unexpected packing mail for an uncalculated order in $state");
	}
	foreach ([
		['fixed', 'ご注文時に表示された送料が確定送料です。', '送料差額が生じる場合'],
		['adjust', '送料差額が生じる場合', 'ご注文時に表示された送料が確定送料です。'],
	] as [$policy, $expected, $unexpected]) {
		$wpdb->row = (object) ['snapshot' => json_encode([
			'price_policy' => $policy,
			'result' => ['status' => 'individual', 'shipping' => 0],
		])];
		$mail = WelcartIntegration::mail_shipping($standard_mail, ['ID' => 1], []);
		if (!str_starts_with($mail, $standard_mail) || !str_contains($mail, $expected)
			|| str_contains($mail, $unexpected) || !str_contains($mail, 'ご注文時の送料: 0')) {
			throw new RuntimeException("Unexpected saved order mail for $policy in $state");
		}
	}
	$wpdb->row = (object) ['snapshot' => '{"result":{"status":"packed","shipping":800,"boxes":[{},{}],"cool":true}}'];
	$mail = WelcartIntegration::mail_shipping($standard_mail, (object) ['ID' => 1], []);
	if (!str_contains($mail, '2箱') || !str_contains($mail, 'クール便') || !str_contains($mail, '800')) {
		throw new RuntimeException("Unexpected saved box or cool shipping details in $state");
	}
	if ($active) {
		$packing_settings['packing_individual_price_policy'] = 'adjust';
		(new ReflectionProperty(WelcartIntegration::class, 'result'))->setValue(null, ['status' => 'individual']);
		(new ReflectionProperty(WelcartIntegration::class, 'fingerprint'))->setValue(null, 'fixture-fingerprint');
		$usces = new class {
			public $pre_order_id = 'fixture-pre-order';
			public function get_current_pre_order_id() { return $this->pre_order_id; }
			public $cart;
		};
		$usces->cart = new class {
			public $quantity = 1;
			public $pref = '東京都';
			public function get_cart() { return [['post_id' => 10, 'sku' => 'fixture-sku', 'quantity' => $this->quantity]]; }
			public function get_entry() { return ['delivery' => ['country' => 'JP', 'pref' => $this->pref]]; }
		};
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST = ['purchase' => '1', 'sosc_packing_adjust_consent' => '1'];
		$validate = $actions['usces_purchase_validate'];
		$wpdb->row = null;
		assert_purchase_rejected($validate, 400);
		$wpdb->row = (object) ['snapshot' => '2026-12-23 12:00:00'];
		$validate();
		$_POST['sosc_packing_confirmed'] = 'standard';
		assert_purchase_rejected($validate, 409);
		$_POST['sosc_packing_confirmed'] = '1';
		$form = $filters['usces_filter_confirm_inform']('<form></form>', [], '', '', false);
		if (!str_contains($form, 'sosc_packing_confirmed') || !str_contains($form, 'sosc_packing_adjust_consent')
			|| !preg_match('/name="sosc_packing_quote" value="([a-f0-9]{64})"/', $form, $match)) {
			throw new RuntimeException('Packing confirmation fields missing.');
		}
		assert_purchase_rejected($validate, 409);
		$_POST['sosc_packing_quote'] = $match[1];
		$validate();
		$usces->cart->quantity = 2;
		assert_purchase_rejected($validate, 409);
		$usces->cart->quantity = 1;
		$usces->cart->pref = '神奈川県';
		assert_purchase_rejected($validate, 409);
		$usces->cart->pref = '東京都';
		$usces->pre_order_id = '';
		assert_purchase_rejected($validate, 409);
		$usces->pre_order_id = 'second-pre-order';
		assert_purchase_rejected($validate, 409);
		$usces->pre_order_id = 'fixture-pre-order';
		$packing_settings['packing_revision'] = '2';
		assert_purchase_rejected($validate, 409);
		unset($packing_settings['packing_revision']);
		$packing_settings['packing_individual_price_policy'] = 'fixed';
		assert_purchase_rejected($validate, 409);
		$packing_settings['packing_individual_price_policy'] = 'adjust';
		$result_property = new ReflectionProperty(WelcartIntegration::class, 'result');
		$result_property->setValue(null, ['status' => 'individual', 'shipping' => 800]);
		assert_purchase_rejected($validate, 409);
		$result_property->setValue(null, ['status' => 'individual']);
		$validate();
		$notes = WelcartIntegration::confirm_notes('');
		if (!str_contains($notes, 'quote="' . $match[1] . '"') || !str_contains($notes, 'nonce:nonce,quote:quote')) {
			throw new RuntimeException('Consent request does not carry the confirmed shipping conditions.');
		}
		$context = (new ReflectionMethod(WelcartIntegration::class, 'checkout_context'))->invoke(null);
		$snapshot = ['price_policy' => 'adjust', 'setting_revision' => 1, 'checkout_context' => $context,
			'result' => ['status' => 'individual', 'shipping' => 800]];
		$wpdb->row = (object) [
			'id' => 1,
			'fingerprint' => 'fixture-fingerprint',
			'snapshot' => json_encode($snapshot),
		];
		$_POST['quote'] = $match[1];
		try {
			WelcartIntegration::record_checkout_consent();
			throw new RuntimeException('Outdated shipping conditions were accepted for consent.');
		} catch (ConsentResponse $response) {
			if (409 !== $response->getCode() || 0 !== $wpdb->updates) {
				throw $response;
			}
		}
		$snapshot['result']['shipping'] = 0;
		$wpdb->row->snapshot = json_encode($snapshot);
		$usces->cart->quantity = 2;
		try {
			WelcartIntegration::record_checkout_consent();
			throw new RuntimeException('Consent was accepted after the cart contents changed.');
		} catch (ConsentResponse $response) {
			if (409 !== $response->getCode() || 0 !== $wpdb->updates) {
				throw $response;
			}
		}
		$usces->cart->quantity = 1;
		$usces->pre_order_id = 'second-pre-order';
		try {
			WelcartIntegration::record_checkout_consent();
			throw new RuntimeException('Consent was accepted for a different reservation with the same shipping conditions.');
		} catch (ConsentResponse $response) {
			if (409 !== $response->getCode() || 0 !== $wpdb->updates) {
				throw $response;
			}
		}
		$usces->pre_order_id = 'fixture-pre-order';
		try {
			WelcartIntegration::record_checkout_consent();
			throw new RuntimeException('Consent did not return a response.');
		} catch (ConsentResponse $response) {
			if (200 !== $response->getCode() || 1 !== $wpdb->updates) {
				throw $response;
			}
		}
		$wpdb->row->status = 'temporary';
		$wpdb->row->checkout_consented_at = '2026-12-23 12:00:00';
		$wpdb->row->snapshot = $wpdb->updated_data['snapshot'];
		try {
			WelcartIntegration::record_checkout_consent();
			throw new RuntimeException('Repeated consent did not return a response.');
		} catch (ConsentResponse $response) {
			if (200 !== $response->getCode() || 1 !== $wpdb->updates) {
				throw $response;
			}
		}
		$save = new ReflectionMethod(WelcartIntegration::class, 'save_temporary');
		if (!$save->invoke(null, ['status' => 'individual', 'shipping' => 0], 'fixture-fingerprint', $usces->get_current_pre_order_id(), $usces->cart->get_entry())
			|| $wpdb->updated_data['checkout_consented_at'] !== $wpdb->row->checkout_consented_at) {
			throw new RuntimeException('An unchanged quote lost its recorded consent.');
		}
		$usces->cart->quantity = 2;
		if (!$save->invoke(null, ['status' => 'individual', 'shipping' => 0], 'fixture-fingerprint', $usces->get_current_pre_order_id(), $usces->cart->get_entry())
			|| $wpdb->updated_data['checkout_consented_at'] !== null) {
			throw new RuntimeException('Consent carried over to a changed quantity with the same shipping charge.');
		}
		$usces->cart->quantity = 1;
		if (!$save->invoke(null, ['status' => 'individual', 'shipping' => 800], 'fixture-fingerprint', $usces->get_current_pre_order_id(), $usces->cart->get_entry())
			|| $wpdb->updated_data['checkout_consented_at'] !== null) {
			throw new RuntimeException('Consent carried over to a changed shipping charge.');
		}
		$external_form = $filters['usces_filter_confirm_inform']('<form></form>', [], 'acting_fixture', '', false);
		if (str_contains($external_form, 'sosc_packing_confirmed') || str_contains($external_form, 'sosc_packing_quote')
			|| !str_contains($external_form, 'sosc_packing_adjust_consent')) {
			throw new RuntimeException('External form payload changed.');
		}
		$error_property = new ReflectionProperty(WelcartIntegration::class, 'error');
		$result_property->setValue(null, null);
		$error_property->setValue(null, new class {
			public function get_error_message() { return 'Fixture calculation failed.'; }
		});
		assert_purchase_rejected($validate, 400);
		$error_property->setValue(null, null);
		unset($usces->cart);
		assert_purchase_rejected($validate, 409);
		$_POST['sosc_packing_confirmed'] = 'standard';
		$validate();
	} else {
		$usces = new class {
			public $cart;
			public function get_current_pre_order_id() { return $this->cart->pre_order_id; }
			public function set_reserve_pre_order_id() { $this->cart->set_pre_order_id('reconfirmed-order'); }
		};
		$usces->cart = new class {
			public $pre_order_id = 'original-order';
			public function set_pre_order_id($value) { $this->pre_order_id = $value; }
		};
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST = ['purchase' => '1', 'sosc_packing_confirmed' => 'standard'];
		$validate = $actions['usces_purchase_validate'];
		$delivery = $filters['usces_filter_delivery_check'];
		$standard_form = $filters['usces_filter_confirm_inform']('<form></form>', [], '', '', false);
		if (!str_contains($standard_form, 'name="sosc_packing_confirmed" value="standard"')
			|| str_contains($standard_form, 'sosc_packing_adjust_consent')) {
			throw new RuntimeException('Standard confirmation form did not record the correct shipping mode.');
		}
		$wpdb->row = (object) ['snapshot' => '{"external_payment":false,"result":{"status":"packed"}}'];
		assert_purchase_rejected($validate, 409);
		if ($usces->cart->pre_order_id !== 'original-order' || $delivery('Invalid address') !== 'Invalid address'
			|| $usces->cart->pre_order_id !== 'original-order') {
			throw new RuntimeException('Purchase rejection altered the reservation or delivery error.');
		}
		if ($delivery('') !== '' || $usces->cart->pre_order_id !== 'reconfirmed-order') {
			throw new RuntimeException('Valid reconfirmation did not renew the reservation.');
		}
		$wpdb->row = null;
		$validate();
		$_POST['sosc_packing_confirmed'] = '1';
		assert_purchase_rejected($validate, 409);
		$usces->cart->pre_order_id = 'external-order';
		$wpdb->row = (object) ['snapshot' => '{"external_payment":true,"result":{"status":"packed"}}'];
		if ($delivery('') !== '' || $usces->cart->pre_order_id !== 'external-order') {
			throw new RuntimeException('External payment reservation was rotated.');
		}
	}
}
echo "Packing feature switch: OK\n";
