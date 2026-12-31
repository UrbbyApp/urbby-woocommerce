<?php
/**
 * `Urbby_WC_Stock::push_delta()`: lo que el comercio edita en Woo llega a Urbby, con el número que él puso y
 * aunque edite dos veces seguidas.
 *
 * @package UrbbyWooCommerce
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/dobles.php';

final class StockEditTest extends TestCase {

	/** Corre la cola y compara `[ Urbby, Woo, marca, ¿queda algo pendiente? ]`. */
	private function queda( $urbby, $woo ) {
		Tienda::correr_cola();
		$this->assertSame(
			array( $urbby, $woo, (string) $urbby, false ),
			array( Tienda::$urbby, Tienda::woo(), Tienda::$db[ Urbby_WC_Stock::META_SYNCED ], isset( Tienda::$db[ Urbby_WC_Stock::META_PENDING ] ) )
		);
	}

	public function test_una_edicion_llega_una_sola_vez() {
		Tienda::dejar( 5, 5, 5 );
		Tienda::editar_en_otro_proceso( 8 );
		$this->queda( 8, 8 );
		$this->assertSame( array( 8 ), Tienda::$enviado );
	}

	public function test_manda_el_numero_guardado_y_no_el_que_filtra_otro_plugin() {
		Tienda::dejar( 5, 5, 5 );
		Tienda::$filtro = 3;
		Tienda::editar_en_otro_proceso( 8 );
		$this->queda( 8, 8 );
		$this->assertSame( array( 8 ), Tienda::$enviado );
	}

	public function test_la_primera_subida_tambien_manda_el_numero_guardado() {
		Tienda::dejar( 8, null, 0 );
		Tienda::$filtro = 3;
		$built          = Urbby_WC_Catalog::build( new WC_Product() );
		$this->assertSame( 8, $built['item']['stock'] );
	}

	public function test_una_segunda_edicion_mientras_viaja_la_primera_no_se_pierde() {
		Tienda::dejar( 5, 5, 5 );
		Tienda::editar_en_otro_proceso( 8 );
		Tienda::$mientras = function () {
			Tienda::editar_en_otro_proceso( 12 );
		};
		$this->queda( 12, 12 );
		$this->assertSame( array( 8, 12 ), Tienda::$enviado );
	}

	/** De 5 a 8 y de 8 a 12 son +7; Urbby vendió 1 en el medio: quedan 11 y no se revive la unidad vendida. */
	public function test_dos_ediciones_y_una_venta_en_urbby_suman_bien() {
		Tienda::dejar( 5, 5, 4 );
		Tienda::editar_en_otro_proceso( 8 );
		Tienda::$mientras = function () {
			Tienda::editar_en_otro_proceso( 12 );
		};
		$this->queda( 11, 11 );
	}

	public function test_la_segunda_edicion_puede_dejarlo_agotado() {
		Tienda::dejar( 5, 5, 4 );
		Tienda::editar_en_otro_proceso( 8 );
		Tienda::$mientras = function () {
			Tienda::editar_en_otro_proceso( 0 );
		};
		$this->queda( 0, 0 );
	}

	public function test_una_edicion_y_una_venta_en_urbby() {
		Tienda::dejar( 5, 5, 4 );
		Tienda::editar_en_otro_proceso( 8 );
		$this->queda( 7, 7 );
	}

	/** El comercio lo deja en 0 mientras viaja su edición, y Urbby había sumado 1: queda 1 y a la venta. */
	public function test_la_segunda_edicion_deja_bien_el_estado() {
		Tienda::dejar( 5, 5, 6 );
		Tienda::editar_en_otro_proceso( 8 );
		Tienda::$mientras = function () {
			Tienda::editar_en_otro_proceso( 0 );
		};
		$this->queda( 1, 1 );
		$this->assertSame( 'instock', Tienda::$db['_stock_status'] );
	}

	/** La tienda vendió 1 en el mostrador y Urbby otra: eran 5, quedan 3. */
	public function test_una_venta_en_cada_lado_descuenta_las_dos() {
		Tienda::dejar( 5, 5, 4 );
		Tienda::editar_en_otro_proceso( 4 );
		$this->queda( 3, 3 );
	}

	/** El comercio cuenta 20 y lo pone en los dos lados: son 20, no 35. */
	public function test_el_mismo_numero_puesto_en_los_dos_lados_no_se_suma_dos_veces() {
		Tienda::dejar( 5, 5, 20 );
		Tienda::editar_en_otro_proceso( 20 );
		$this->queda( 20, 20 );
	}

	/** Un envío en el aire deja el producto pendiente aunque nadie lo haya marcado: la copia no puede pisarlo. */
	public function test_un_envio_sin_respuesta_siempre_queda_pendiente() {
		Tienda::dejar( 5, 5, 5 );
		Tienda::editar_en_otro_proceso( 8 );
		Tienda::$corte    = 'rechaza';
		Tienda::$mientras = function () {
			Tienda::editar_en_otro_proceso( 12 );
		};
		Tienda::correr_una();
		Tienda::$corte = 'se pierde';
		Tienda::correr_una();
		Tienda::$urbby = 4;
		Urbby_WC_Stock::write_display( new WC_Product(), 4 );
		$this->assertSame( 12, Tienda::woo() );
		$this->queda( 4, 4 );
		$this->assertStringContainsString( 'No sabemos', Tienda::$db[ Urbby_WC_Catalog::META_ERROR ] );
	}

	/** 5 + 3 - 1 vendida en Urbby = 7, y otro cliente aparta 1 en Woo justo cuando la edición termina: quedan 6. */
	public function test_una_compra_justo_al_terminar_no_se_descuenta_dos_veces() {
		Tienda::dejar( 5, 5, 4 );
		Tienda::editar_en_otro_proceso( 8 );
		Tienda::$al_soltar = function () {
			Tienda::$urbby = 6;
			Urbby_WC_Stock::write_display( new WC_Product(), 6 );
		};
		$this->queda( 6, 6 );
	}

	/** Urbby no contestó: el envío se repite tal cual, y recién después sube lo que el comercio cambió mientras tanto. */
	private function sin_respuesta() {
		return array(
			'llegó, sin más cambios'     => array( 'llega', null, 8 ),
			'llegó y después pone 12'    => array( 'llega', 12, 12 ),
			'llegó y después vuelve a 5' => array( 'llega', 5, 5 ),
			'se perdió, sin más cambios' => array( 'se pierde', null, 8 ),
			'se perdió y después 12'     => array( 'se pierde', 12, 12 ),
			'se perdió y vuelve a 5'     => array( 'se pierde', 5, 5 ),
		);
	}

	public function test_sin_respuesta_no_se_pierde_ni_se_duplica() {
		foreach ( $this->sin_respuesta() as $caso => list( $corte, $despues, $final ) ) {
			Tienda::dejar( 5, 5, 5 );
			Tienda::editar_en_otro_proceso( 8 );
			Tienda::$corte = $corte;
			Tienda::correr_una();
			if ( null !== $despues ) {
				Tienda::editar_en_otro_proceso( $despues );
			}
			Tienda::correr_cola();
			$this->assertSame( array( $final, $final ), array( Tienda::$urbby, Tienda::woo() ), $caso );
			$this->assertArrayNotHasKey( Urbby_WC_Catalog::META_ERROR, Tienda::$db, $caso );
			$this->assertArrayNotHasKey( Urbby_WC_Stock::META_INFLIGHT, Tienda::$db, $caso );
		}
	}

	/** Con una venta de Urbby de por medio no hay forma de saber si llegó: queda el número de Urbby y se avisa. */
	public function test_sin_respuesta_y_con_una_venta_en_el_medio_avisa() {
		Tienda::dejar( 5, 5, 5 );
		Tienda::editar_en_otro_proceso( 8 );
		Tienda::$corte = 'llega';
		Tienda::correr_una();
		Tienda::$urbby = 7;
		$this->queda( 7, 7 );
		$this->assertArrayHasKey( Urbby_WC_Catalog::META_ERROR, Tienda::$db );
	}

	/** Un envío que quedó a medias con la v0.2.1, que anotaba solo «yes». */
	public function test_termina_un_envio_que_dejo_a_medias_la_version_anterior() {
		Tienda::dejar( 5, 5, 8 );
		Tienda::editar_en_otro_proceso( 8 );
		Tienda::$db[ Urbby_WC_Stock::META_INFLIGHT ] = 'yes';
		$this->queda( 8, 8 );
	}

	/** Woo estaba en -2 y, mientras viaja, el comercio pone 5: son 5, no 7. */
	public function test_un_negativo_corregido_mientras_viaja() {
		Tienda::dejar( 1, 1, 1 );
		Tienda::editar_en_otro_proceso( -2 );
		Tienda::$mientras = function () {
			Tienda::editar_en_otro_proceso( 5 );
		};
		$this->queda( 5, 5 );
	}

	/** Con ventas en espera Woo queda en negativo; Urbby no tiene negativos. */
	public function test_un_negativo_en_woo_termina_en_cero_y_no_se_repite() {
		Tienda::dejar( 5, 5, 5 );
		Tienda::editar_en_otro_proceso( -2 );
		$this->queda( 0, 0 );
		$this->assertSame( array( 0 ), Tienda::$enviado );
	}
}
