<?php
/**
 * `Urbby_WC_Stock::write_display()`: la copia del stock de Urbby en Woo. No guarda cuando nada cambió: guardar
 * igual hacía que WooCommerce resincronizara al producto padre al final del request, eso encolaba otra
 * subida, y cada producto con variaciones se subía a Urbby sin parar.
 *
 * @package UrbbyWooCommerce
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/dobles.php';

final class StockDisplayTest extends TestCase {

	public function test_no_guarda_si_ya_esta_igual() {
		Tienda::dejar( 5, 5, 5 );
		$product = new WC_Product();
		Urbby_WC_Stock::write_display( $product, 5 );
		$this->assertSame( 0, Tienda::$guardados );
	}

	public function test_agotado_en_los_dos_lados_tampoco_guarda() {
		Tienda::dejar( 0, 0, 0 );
		$product = new WC_Product();
		Urbby_WC_Stock::write_display( $product, 0 );
		$this->assertSame( 0, Tienda::$guardados );
	}

	public function test_compara_con_el_dato_guardado_y_no_con_lo_que_filtra_otro_plugin() {
		Tienda::dejar( 5, 5, 5 );
		Tienda::$filtro = 3;
		$product        = new WC_Product();
		Urbby_WC_Stock::write_display( $product, 5 );
		$this->assertSame( 0, Tienda::$guardados );
	}

	public function test_escribe_cuando_urbby_tiene_otro_numero() {
		Tienda::dejar( 5, 5, 4 );
		Urbby_WC_Stock::write_display( new WC_Product(), 4 );
		$this->assertSame( 4, Tienda::woo() );
		$this->assertSame( '4', Tienda::$db[ Urbby_WC_Stock::META_SYNCED ] );
		$this->assertFalse( Urbby_WC_Stock::$writing );
	}

	/** Sin la marca, `on_stock_set` ignora los cambios a mano: vincular tiene que dejarla aunque el número coincida. */
	public function test_la_primera_vez_deja_la_marca_aunque_el_numero_coincida() {
		Tienda::dejar( 5, null, 5 );
		Urbby_WC_Stock::write_display( new WC_Product(), 5 );
		$this->assertSame( '5', Tienda::$db[ Urbby_WC_Stock::META_SYNCED ] );
	}

	/** Agotado y sin marca: '' no es lo mismo que '0'. */
	public function test_la_primera_vez_con_cero_tambien_deja_la_marca() {
		Tienda::dejar( 0, null, 0 );
		Urbby_WC_Stock::write_display( new WC_Product(), 0 );
		$this->assertSame( '0', Tienda::$db[ Urbby_WC_Stock::META_SYNCED ] );
	}

	public function test_activa_gestionar_inventario_si_estaba_apagado() {
		Tienda::dejar( 5, 5, 5 );
		Tienda::$db['_manage_stock'] = 'no';
		Urbby_WC_Stock::write_display( new WC_Product(), 5 );
		$this->assertSame( 'yes', Tienda::$db['_manage_stock'] );
	}

	/** El producto se leyó en 5; mientras se esperaba a Urbby, otra copia dejó Woo en 6 y Urbby volvió a 5. */
	public function test_compara_con_la_base_y_no_con_lo_leido_antes() {
		Tienda::dejar( 5, 5, 5 );
		$product                                  = new WC_Product();
		Tienda::$db['_stock']                     = '6';
		Tienda::$db[ Urbby_WC_Stock::META_SYNCED ] = '6';
		Urbby_WC_Stock::write_display( $product, 5 );
		$this->assertSame( 5, Tienda::woo() );
	}

	/** Quedaba 1: se vendió mientras se subía el catálogo y después se canceló. Con 1 unidad no puede quedar agotado. */
	public function test_corrige_el_estado_aunque_el_producto_se_haya_leido_antes() {
		Tienda::dejar( 1, 1, 1 );
		$product                                   = wc_get_product( 7 );
		Tienda::$db['_stock']                      = '0';
		Tienda::$db['_stock_status']               = 'outofstock';
		Tienda::$db[ Urbby_WC_Stock::META_SYNCED ] = '0';
		Urbby_WC_Stock::write_display( $product, 1 );
		$this->assertSame( array( 1, 'instock' ), array( Tienda::woo(), Tienda::$db['_stock_status'] ) );
	}

	/** El comercio edita mientras se sube el catálogo y en Urbby hubo una venta: la copia no puede pisar su edición. */
	public function test_no_pisa_una_edicion_hecha_mientras_se_esperaba_a_urbby() {
		Tienda::dejar( 8, 8, 7 );
		$product = new WC_Product();
		Tienda::editar_en_otro_proceso( 12 );
		Urbby_WC_Stock::write_display( $product, 7 );
		$this->assertSame( 12, Tienda::woo() );
		Tienda::correr_cola();
		$this->assertSame( array( 11, 11 ), array( Tienda::$urbby, Tienda::woo() ) );
	}
}
