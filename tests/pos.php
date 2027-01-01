<?php
/**
 * Doble del ajuste de inventario del punto de venta.
 *
 * @package UrbbyWooCommerce
 */

namespace VitePos\Modules;

final class POS_Settings {
	/** @var array|null Sin `linked_outlet` no hay punto de venta por local; null: falla al contestar. */
	public static $ajuste = array();

	public static function get_stock_settings() {
		if ( null === self::$ajuste ) {
			throw new \ArgumentCountError( 'cambió' );
		}
		return (object) self::$ajuste;
	}
}
