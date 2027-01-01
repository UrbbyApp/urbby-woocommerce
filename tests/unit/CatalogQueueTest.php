<?php
/**
 * Qué guardados vuelven a subir un producto. Al escribir el stock de una variación, WooCommerce guarda de nuevo
 * a su padre cuando termina el proceso: si eso cuenta como un cambio del comercio y otro plugin devuelve la
 * cantidad, la subida se repite sin parar.
 *
 * @package UrbbyWooCommerce
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/dobles.php';

final class CatalogQueueTest extends TestCase {

	private function subidas() {
		return count( array_keys( Tienda::$cola, Urbby_WC_Catalog::ACTION_PUSH, true ) );
	}

	public function test_la_copia_de_urbby_no_vuelve_a_subir_el_producto() {
		Tienda::dejar( 0, 1, 1 );
		Urbby_WC_Stock::write_display( new WC_Product(), 1 );
		Tienda::terminar_el_proceso();
		$this->assertSame( 1, Tienda::woo() );
		$this->assertSame( 0, $this->subidas() );
	}

	/** La edición del comercio sube en otra tarea de stock; el catálogo no cambió. */
	public function test_sumar_lo_que_urbby_movio_tampoco() {
		Tienda::dejar( 5, 5, 4 );
		Tienda::editar_en_otro_proceso( 8 );
		Tienda::$mientras = function () {
			Tienda::editar_en_otro_proceso( 12 );
		};
		Tienda::correr_una();
		Tienda::terminar_el_proceso();
		$this->assertSame( 11, Tienda::woo() );
		$this->assertSame( 0, $this->subidas() );
	}

	public function test_un_cambio_del_comercio_en_la_variacion_si_sube() {
		Tienda::dejar( 0, 1, 1 );
		Urbby_WC_Stock::write_display( new WC_Product(), 1 );
		Urbby_WC_Catalog::queue_variation( 7 );
		Tienda::terminar_el_proceso();
		$this->assertSame( 1, $this->subidas() );
	}

	public function test_un_cambio_del_comercio_en_el_producto_si_sube() {
		Tienda::dejar( 0, 1, 1 );
		Urbby_WC_Stock::write_display( new WC_Product(), 1 );
		Urbby_WC_Catalog::queue( 6 );
		$this->assertSame( 1, $this->subidas() );
	}

	/** A la papelera o definitivo: el borrado no dispara ningún hook de producto de WooCommerce. */
	public function test_borrar_una_variacion_si_sube() {
		foreach ( array( 'trashed_post', 'before_delete_post' ) as $hook ) {
			Tienda::dejar( 0, 1, 1 );
			Tienda::$enganches = array();
			Urbby_WC_Catalog::hooks();
			Urbby_WC_Stock::write_display( new WC_Product(), 1 );
			do_action( $hook, 7 );
			Tienda::terminar_el_proceso();
			$this->assertSame( 1, $this->subidas(), $hook );
		}
	}

	/** Urbby lo rechazó la última vez: el próximo movimiento de stock lo reintenta. */
	public function test_un_producto_con_error_se_reintenta() {
		Tienda::dejar( 0, 1, 1 );
		Urbby_WC_Stock::write_display( new WC_Product(), 1 );
		Tienda::$db[ Urbby_WC_Catalog::META_ERROR ] = 'Urbby rechazó este producto.';
		Tienda::$cache                              = null;
		Tienda::terminar_el_proceso();
		$this->assertSame( 1, $this->subidas() );
	}

	/** Con un error que no se va, la subida que escribe no puede pedir otra: sería el mismo bucle. */
	public function test_una_subida_que_escribe_y_falla_no_se_encola_a_si_misma() {
		Tienda::dejar( 0, 1, 1 );
		Tienda::$hook = Urbby_WC_Catalog::ACTION_PUSH;
		Urbby_WC_Stock::write_display( new WC_Product(), 1 );
		Tienda::$hook = '';
		Urbby_WC_Stock::write_display( new WC_Product(), 2 );
		update_post_meta( 6, Urbby_WC_Catalog::META_ERROR, 'Urbby rechazó este producto.' );
		Tienda::terminar_el_proceso();
		$this->assertSame( 0, $this->subidas() );
	}

	public function test_borrar_una_foto_del_producto_no_lo_sube() {
		Tienda::dejar( 1, 1, 1 );
		Urbby_WC_Catalog::queue_variation( 9 );
		$this->assertSame( 0, $this->subidas() );
	}

	public function test_el_guardado_final_de_otro_producto_si_sube() {
		Tienda::dejar( 0, 1, 1 );
		Urbby_WC_Stock::write_display( new WC_Product(), 1 );
		Tienda::terminar_el_proceso( 8 );
		$this->assertSame( 1, $this->subidas() );
	}

	public function test_sin_haber_escrito_nada_el_guardado_final_si_sube() {
		Tienda::dejar( 1, 1, 1 );
		Urbby_WC_Stock::write_display( new WC_Product(), 1 );
		Tienda::terminar_el_proceso();
		$this->assertSame( 1, $this->subidas() );
	}
}
