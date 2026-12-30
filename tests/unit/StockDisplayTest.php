<?php
/**
 * `Urbby_WC_Stock::write_display()` no guarda cuando nada cambió. Guardar igual hacía que WooCommerce
 * resincronizara al producto padre al final del request, eso encolaba otra subida, y cada producto con
 * variaciones se subía a Urbby sin parar.
 *
 * Con dobles mínimos de WooCommerce: el recorrido completo se prueba contra un WordPress real.
 *
 * @package UrbbyWooCommerce
 */

use PHPUnit\Framework\TestCase;

defined( 'ABSPATH' ) || define( 'ABSPATH', __DIR__ );
require_once dirname( __DIR__, 2 ) . '/includes/class-urbby-wc-stock.php';

class WC_Product {
	public $manage = true;
	public $raw;
	/** Lo que muestra la tienda si otro plugin filtra la lectura (un punto de venta con inventario propio). */
	public $shown;
	public $saves = 0;

	public function __construct( $raw, $shown = null ) {
		$this->raw   = $raw;
		$this->shown = null === $shown ? $raw : $shown;
	}
	public function get_id() {
		return 7;
	}
	public function get_manage_stock() {
		return $this->manage;
	}
	public function set_manage_stock( $manage ) {
		$this->manage = $manage;
	}
	public function get_stock_quantity( $context = 'view' ) {
		return 'edit' === $context ? $this->raw : $this->shown;
	}
	public function save() {
		++$this->saves;
	}
}

function get_post_meta( $id, $key ) {
	return isset( StockDisplayTest::$meta[ $key ] ) ? StockDisplayTest::$meta[ $key ] : '';
}

function update_post_meta( $id, $key, $value ) {
	StockDisplayTest::$meta[ $key ] = (string) $value;
}

function wc_update_product_stock( $product, $stock ) {
	$product->raw = $stock;
	$product->save();
}

final class StockDisplayTest extends TestCase {

	/** @var array<string,string> */
	public static $meta = array();

	protected function setUp(): void {
		self::$meta = array();
	}

	public function test_no_guarda_si_ya_esta_igual() {
		self::$meta[ Urbby_WC_Stock::META_SYNCED ] = '5';
		$product                                   = new WC_Product( 5 );
		Urbby_WC_Stock::write_display( $product, 5 );
		$this->assertSame( 0, $product->saves );
	}

	public function test_agotado_en_los_dos_lados_tampoco_guarda() {
		self::$meta[ Urbby_WC_Stock::META_SYNCED ] = '0';
		$product                                   = new WC_Product( 0 );
		Urbby_WC_Stock::write_display( $product, 0 );
		$this->assertSame( 0, $product->saves );
	}

	public function test_compara_con_el_dato_guardado_y_no_con_lo_que_filtra_otro_plugin() {
		self::$meta[ Urbby_WC_Stock::META_SYNCED ] = '5';
		$product                                   = new WC_Product( 5, 3 );
		Urbby_WC_Stock::write_display( $product, 5 );
		$this->assertSame( 0, $product->saves );
	}

	public function test_escribe_cuando_urbby_tiene_otro_numero() {
		self::$meta[ Urbby_WC_Stock::META_SYNCED ] = '5';
		$product                                   = new WC_Product( 5 );
		Urbby_WC_Stock::write_display( $product, 4 );
		$this->assertSame( 4, $product->raw );
		$this->assertSame( '4', self::$meta[ Urbby_WC_Stock::META_SYNCED ] );
		$this->assertFalse( Urbby_WC_Stock::$writing );
	}

	/** Sin la marca, `on_stock_set` ignora los cambios a mano: vincular tiene que dejarla aunque el número coincida. */
	public function test_la_primera_vez_deja_la_marca_aunque_el_numero_coincida() {
		$product = new WC_Product( 5 );
		Urbby_WC_Stock::write_display( $product, 5 );
		$this->assertSame( '5', self::$meta[ Urbby_WC_Stock::META_SYNCED ] );
	}

	/** Agotado y sin marca: '' no es lo mismo que '0'. */
	public function test_la_primera_vez_con_cero_tambien_deja_la_marca() {
		$product = new WC_Product( 0 );
		Urbby_WC_Stock::write_display( $product, 0 );
		$this->assertSame( '0', self::$meta[ Urbby_WC_Stock::META_SYNCED ] );
	}

	public function test_activa_gestionar_inventario_si_estaba_apagado() {
		self::$meta[ Urbby_WC_Stock::META_SYNCED ] = '5';
		$product                                   = new WC_Product( 5 );
		$product->manage                           = false;
		Urbby_WC_Stock::write_display( $product, 5 );
		$this->assertTrue( $product->manage );
		$this->assertGreaterThan( 0, $product->saves );
	}
}
