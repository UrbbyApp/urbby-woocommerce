<?php
/**
 * Punto de venta con inventario por local.
 *
 * Con ese ajuste el punto de venta guarda una cantidad por local en cada producto, y la tienda en línea vende
 * la de UN local, el «enlazado». El `_stock` de WooCommerce queda de adorno: nadie lo mueve al vender en el
 * mostrador ni al corregir el inventario. Por eso, en ese modo, lo que representa a Urbby en esta tienda es la
 * cantidad del local enlazado; las de los otros locales no viajan.
 *
 * Todo lo que depende de cómo guarda sus datos el punto de venta está en este archivo. Sin él (o con otro
 * ajuste de inventario) `outlet()` da 0 y el plugin trabaja como siempre, con `_stock`.
 *
 * @package UrbbyWooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Lectura y escritura de la cantidad del local enlazado, y de quién descuenta cada orden.
 */
final class Urbby_WC_Pos {

	/** Quien dice cómo lleva el inventario el punto de venta. */
	const SETTINGS = 'VitePos\Modules\POS_Settings';

	/** Quien anota en la bitácora de inventario del punto de venta. */
	const LOG = 'Vitepos\Models\Database\Mapbd_Pos_Stock_Log';

	/** Meta del producto: `[ local => cantidad ]`. Un local que no está tiene 0. */
	const STOCKS = '_vt_stocks';

	/** Metas de la orden: la hizo el mostrador, de qué local salió y si su stock ya se descontó. */
	const ORDER_SALE   = '_is_vitepos';
	const ORDER_OUTLET = '_vtp_outlet_id';
	const ORDER_TAKEN  = '_vt_stock_cal';

	/** Meta nuestra de la orden: la descontó `claim`, no el punto de venta. */
	const ORDER_CLAIMED = '_urbby_stock_claimed';

	public static function hooks() {
		foreach ( Urbby_WC_Stock::SOLD as $status ) {
			// Antes de la prioridad 10, que es donde descuenta el punto de venta.
			add_action( 'woocommerce_order_status_' . $status, array( __CLASS__, 'claim' ), 5 );
		}
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'claim' ), 5 );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'before_refund' ), 5 );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'after_refund' ), 20 );
	}

	/**
	 * El local enlazado a la tienda en línea. Se le pregunta al punto de venta: así no cuenta si está
	 * desactivado, aunque sus datos sigan en la base. Si no sabe contestar, se trabaja sin él: esto corre
	 * también en el checkout.
	 *
	 * @return int 0 si no hay punto de venta o no lleva el inventario por local.
	 */
	public static function outlet() {
		if ( ! is_callable( array( self::SETTINGS, 'get_stock_settings' ) ) ) {
			return 0;
		}
		try {
			$s = (object) call_user_func( array( self::SETTINGS, 'get_stock_settings' ) );
		} catch ( \Throwable $e ) {
			return 0;
		}
		return 'Y' === ( $s->is_stockable ?? '' ) && 'O' === ( $s->stock_type ?? '' ) && 'Y' === ( $s->is_linked_outlet ?? '' ) ? (int) ( $s->linked_outlet ?? 0 ) : 0;
	}

	/**
	 * @param int $product_id Producto o variación.
	 * @return array<int,mixed> Cantidad por local.
	 */
	public static function stocks( $product_id ) {
		$stocks = get_post_meta( $product_id, self::STOCKS, true );
		return is_array( $stocks ) ? $stocks : array();
	}

	/**
	 * Cambia la cantidad del local enlazado y deja igual la de los otros, solo si nadie la movió desde que se
	 * leyó `$before`: una venta de mostrador en ese instante no se pisa.
	 *
	 * @param int   $product_id Producto o variación.
	 * @param array $before     Lo que había (`stocks()`).
	 * @param int   $stock      Cantidad nueva, distinta de la que había.
	 * @return bool false si otro la cambió primero.
	 */
	public static function write( $product_id, array $before, $stock ) {
		$outlet           = self::outlet();
		$was              = (int) ( $before[ $outlet ] ?? 0 );
		$after            = $before;
		$after[ $outlet ] = (int) $stock;
		if ( ! update_post_meta( $product_id, self::STOCKS, $after, $before ) ) {
			return false;
		}
		self::tell( $product_id, $outlet, $was, (int) $stock );
		return true;
	}

	/**
	 * El cambio queda en la bitácora del punto de venta (si no, el comercio ve bajar una cantidad sin saber por
	 * qué) y las cajas abiertas se enteran. Si algo de eso falla, la cantidad ya está bien: no se corta la venta.
	 *
	 * @param int $product_id Producto o variación.
	 * @param int $outlet     Local.
	 * @param int $was        Cantidad anterior.
	 * @param int $stock      Cantidad nueva.
	 */
	private static function tell( $product_id, $outlet, $was, $stock ) {
		try {
			if ( is_callable( array( self::LOG, 'AddLog' ) ) ) {
				// El último dato hace única la línea: la bitácora descarta una igual a otra.
				call_user_func( array( self::LOG, 'AddLog' ), $stock > $was ? 'I' : 'O', $outlet, $product_id, $was, abs( $stock - $was ), __( 'Urbby: venta en línea o ajuste', 'urbby-woocommerce' ), $product_id, 'PE', 'O', uniqid() );
			}
			$parent = 'product_variation' === get_post_type( $product_id ) ? (int) wp_get_post_parent_id( $product_id ) : 0;
			$row    = array(
				'product_id'   => $parent ? $parent : $product_id,
				'variation_id' => $parent ? $product_id : 0,
				'stock'        => $stock,
			);
			// phpcs:ignore WordPress.NamingConventions -- Hook del punto de venta, no nuestro.
			do_action( 'vitepos/action/stock-updated', array( (object) $row ), $outlet );
		} catch ( \Throwable $e ) {
			Urbby_WC_Log::error(
				'El punto de venta no pudo anotar un cambio de stock.',
				array(
					'product' => $product_id,
					'error'   => $e->getMessage(),
				)
			);
		}
	}

	/**
	 * La orden es una venta de mostrador: ya ocurrió y la mercadería ya salió. No se aparta, no se frena y no se
	 * devuelve desde acá. El punto de venta mueve su cantidad y, si era la del local enlazado, esa diferencia
	 * viaja a Urbby como cualquier otro cambio.
	 *
	 * @param WC_Order $order Orden.
	 * @return bool
	 */
	public static function is_sale( WC_Order $order ) {
		return 'Y' === $order->get_meta( self::ORDER_SALE );
	}

	/**
	 * El punto de venta ya descontó esta orden (o se le dijo que no lo haga).
	 *
	 * @param WC_Order $order Orden.
	 * @return bool
	 */
	public static function is_taken( WC_Order $order ) {
		return 'Y' === $order->get_meta( self::ORDER_TAKEN );
	}

	/**
	 * Un reembolso de esta orden lo devuelve el punto de venta al local enlazado, por las unidades reembolsadas.
	 * Una orden de $0 pasa a «Reembolsado» sin crear ningún reembolso: esa no la ve.
	 *
	 * @param WC_Order $order Orden.
	 * @return bool
	 */
	public static function returns( WC_Order $order ) {
		$outlet = self::outlet();
		return $outlet && (int) $order->get_meta( self::ORDER_OUTLET ) === $outlet && $order->get_total() > 0;
	}

	/**
	 * El punto de venta devuelve todo reembolso de una orden que tenga local anotado, aunque su stock no esté
	 * descontado: una cancelada que después se reembolsa, una que nunca tuvo stock, un pedido de Urbby. En esas
	 * se le borra el local antes de que corra (prioridad 10); si la orden se reabre, él lo vuelve a anotar.
	 *
	 * Techo: en una orden mixta tampoco devuelve ahí las líneas que no están en Urbby; se corrigen a mano.
	 *
	 * @param int $order_id Orden.
	 */
	public static function before_refund( $order_id ) {
		$order = self::outlet() ? wc_get_order( $order_id ) : null;
		if ( $order && $order->get_meta( self::ORDER_CLAIMED ) && ! in_array( $order->get_meta( Urbby_WC_Stock::ORDER_STATE ), array( 'confirmed', 'returned' ), true ) ) {
			$order->delete_meta_data( self::ORDER_OUTLET );
			$order->save_meta_data();
		}
	}

	/**
	 * Con un solo reembolso total el punto de venta devuelve la orden entera; con varios, solo las unidades que
	 * cada uno diga. Si entre todos devolvieron la plata completa, lo que nadie contó vuelve acá.
	 *
	 * @param int $order_id Orden.
	 */
	public static function after_refund( $order_id ) {
		$order = self::outlet() ? wc_get_order( $order_id ) : null;
		if ( $order && 'refunded' === $order->get_status() && count( $order->get_refunds() ) > 1 && $order->get_meta( Urbby_WC_Stock::ORDER_RESERVATION ) ) {
			self::square( $order, true );
		}
	}

	/**
	 * Cuadra los reembolsos parciales de una orden, que devolvió el punto de venta, con lo que tenía que volver.
	 * Sube a Urbby como cualquier otro cambio del local.
	 *
	 * @param WC_Order $order Orden.
	 * @param bool     $add   true: suma lo que falta para la orden entera. false: Urbby ya la devolvió entera; resta lo reembolsado.
	 */
	public static function square( WC_Order $order, $add ) {
		foreach ( self::returns( $order ) ? $order->get_items() : array() as $item ) {
			$product = $item instanceof WC_Order_Item_Product ? $item->get_product() : null;
			if ( $product && get_post_meta( $product->get_id(), Urbby_WC_Catalog::META_VARIANT, true ) ) {
				$back = abs( (int) $order->get_qty_refunded_for_item( $item->get_id() ) );
				self::move( $product->get_id(), $add ? (int) $item->get_quantity() - $back : -1 * $back );
			}
		}
	}

	/**
	 * El punto de venta descuenta del local enlazado toda orden que no hizo él, también las de Urbby. Lo que está
	 * en Urbby ya se descontó allá y llega con la copia: se le avisa que esa orden está hecha. Las líneas que no
	 * están en Urbby se descuentan acá, como lo habría hecho él.
	 *
	 * @param int $order_id Orden.
	 */
	public static function claim( $order_id ) {
		$outlet = self::outlet();
		$order  = $outlet ? wc_get_order( $order_id ) : null;
		if ( ! $order || self::is_sale( $order ) || self::is_taken( $order ) ) {
			return;
		}
		$from_urbby = (bool) $order->get_meta( Urbby_WC_Orders::META_FULFILLMENT );
		if ( ! $from_urbby && ! Urbby_WC_Stock::urbby_lines( $order ) ) {
			return; // Nada de Urbby en la orden: la lleva el punto de venta.
		}
		$order->update_meta_data( self::ORDER_TAKEN, 'Y' );
		$order->update_meta_data( self::ORDER_CLAIMED, 'yes' );
		$order->save_meta_data();
		foreach ( $from_urbby ? array() : $order->get_items() as $item ) {
			$product = $item instanceof WC_Order_Item_Product ? $item->get_product() : null;
			if ( $product && true === $product->get_manage_stock() && ! get_post_meta( $product->get_id(), Urbby_WC_Catalog::META_VARIANT, true ) ) {
				self::move( $product->get_id(), -1 * (int) $item->get_quantity() );
			}
		}
	}

	/**
	 * Suma o resta en el local enlazado, sobre lo que haya en la base.
	 *
	 * @param int $product_id Producto o variación.
	 * @param int $by         Unidades; negativo resta. Nunca deja menos de 0.
	 * @return int Cómo quedó.
	 */
	public static function move( $product_id, $by ) {
		$outlet = self::outlet();
		for ( $i = 0; $i < 5; $i++ ) {
			wp_cache_delete( $product_id, 'post_meta' );
			$stocks = self::stocks( $product_id );
			$now    = (int) ( $stocks[ $outlet ] ?? 0 );
			$next   = max( 0, max( 0, $now ) + $by );
			if ( $next === $now || self::write( $product_id, $stocks, $next ) ) {
				return $next;
			}
		}
		return $now;
	}
}
