<?php
/** Order-level capability and policy filter must be checked for staff. */
function current_user_can( $capability, ...$args ) {
	if ( 'manage_options' === $capability ) { return false; }
	return 'wel_manage_order' === $capability && 12 === ( $args[0] ?? 0 );
}
function apply_filters( $name, $allowed, $order_id, $action ) {
	return $allowed && 'sosc_packing_can_manage_order' === $name && 'read' === $action;
}
require $argv[1] ?? dirname( __DIR__ ) . '/src/so-short-code/packing/src/Admin.php';
$check = new ReflectionMethod( \ShonanOnline\ShortCode\Packing\Admin::class, 'can_manage_order' );
if ( true !== $check->invoke( null, 12, 'read' ) || false !== $check->invoke( null, 12, 'edit' ) || false !== $check->invoke( null, 13, 'read' ) || false !== $check->invoke( null, 0, 'read' ) ) {
	throw new RuntimeException( 'Order authorization boundary failed.' );
}
echo "Order-level authorization: passed\n";
