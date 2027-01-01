<?php
/**
 * Un punto de venta que lleva el inventario por local, con el local 1 enlazado a la tienda en línea: Urbby sigue
 * a ESE local. Lo que se vende o se corrige en los otros no le toca, y una venta de mostrador nunca se frena.
 *
 * @package UrbbyWooCommerce
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/dobles.php';

final class PosStockTest extends TestCase {

	/** Corre la cola y compara `[ Urbby, local 1, local 2, _stock, marca, ¿queda algo pendiente? ]`. */
	private function queda( $urbby, $otro ) {
		Tienda::correr_cola();
		$locales = Tienda::$db[ Urbby_WC_Pos::STOCKS ];
		$this->assertSame(
			array( $urbby, $urbby, $otro, $urbby, (string) $urbby, false ),
			array( Tienda::$urbby, $locales[1], $locales[2], Tienda::woo(), Tienda::$db[ Urbby_WC_Stock::META_SYNCED ], isset( Tienda::$db[ Urbby_WC_Stock::META_PENDING ] ) )
		);
	}

	private function orden_de_mostrador( $estado = 'completed', array $meta = array() ) {
		Tienda::$orden = new WC_Order( $estado, $meta + array( Urbby_WC_Pos::ORDER_SALE => 'Y' ) );
		return Tienda::$orden;
	}

	private function orden_en_linea( $estado = 'processing', array $meta = array() ) {
		Tienda::$orden = new WC_Order( $estado, $meta );
		return Tienda::$orden;
	}

	/** Una compra en línea con sus hooks en el orden real: el punto de venta anota su local a prioridad 10. */
	private function compra_en_linea( $unidades = 1, $total = 10 ) {
		$orden           = $this->orden_en_linea();
		$orden->unidades = $unidades;
		$orden->total    = $total;
		$this->procesa( $orden );
		return $orden;
	}

	private function procesa( WC_Order $orden ) {
		$orden->status = 'processing';
		Urbby_WC_Pos::claim( 90 );
		$orden->meta[ Urbby_WC_Pos::ORDER_OUTLET ] = '1';
		Urbby_WC_Stock::settle( 90 );
		Tienda::correr_cola();
	}

	private function pasa_a( WC_Order $orden, $estado ) {
		$orden->status = $estado;
		Urbby_WC_Stock::release_for_order( 90 );
		Tienda::correr_cola();
	}

	/** El punto de venta, si la orden tiene local anotado: todo con un solo reembolso total; si no, lo que diga. */
	private function reembolsa( WC_Order $orden, $unidades, $total = true ) {
		$orden->reembolsadas += $unidades;
		++$orden->reembolsos;
		if ( $total ) {
			$orden->status = 'refunded';
			Urbby_WC_Stock::release_for_order( 90 );
		}
		Urbby_WC_Pos::before_refund( 90 );
		if ( $orden->get_meta( Urbby_WC_Pos::ORDER_OUTLET ) ) {
			$vuelven = $total && 1 === $orden->reembolsos ? $orden->unidades : $unidades;
			if ( $vuelven ) {
				Tienda::mover_local( 1, $vuelven );
			}
		}
		Urbby_WC_Pos::after_refund( 90 );
		Tienda::correr_cola();
	}

	// ─────────────────────────────────────────── 1. lo que se cambia en el punto de venta llega a Urbby

	public function test_una_correccion_en_el_local_enlazado_llega_a_urbby() {
		Tienda::dejar_con_locales( array( 1 => 5, 2 => 3 ), 5, 5 );
		Tienda::mover_local( 1, 7 );
		$this->queda( 12, 3 );
		$this->assertSame( array( 12 ), Tienda::$enviado );
	}

	public function test_una_correccion_y_una_venta_en_urbby_suman_bien() {
		Tienda::dejar_con_locales( array( 1 => 5, 2 => 3 ), 5, 4 );
		Tienda::mover_local( 1, 7 );
		$this->queda( 11, 3 );
	}

	public function test_una_segunda_correccion_mientras_viaja_la_primera_no_se_pierde() {
		Tienda::dejar_con_locales( array( 1 => 5, 2 => 3 ), 5, 4 );
		Tienda::mover_local( 1, 3 );
		Tienda::$mientras = function () {
			Tienda::mover_local( 1, 4 );
		};
		$this->queda( 11, 3 );
	}

	/** Hasta la v0.2.3 los cambios del punto de venta no subían: al actualizar, la primera copia los encuentra. */
	public function test_la_primera_copia_sube_lo_que_ya_estaba_distinto() {
		Tienda::dejar_con_locales( array( 1 => 20, 2 => 3 ), 24, 24 );
		Urbby_WC_Stock::write_display( new WC_Product(), 24 );
		$this->assertSame( 20, Tienda::$db[ Urbby_WC_Pos::STOCKS ][1] );
		$this->queda( 20, 3 );
	}

	/** Ya lo corrigieron a mano en los dos lados: están de acuerdo, no hay diferencia que aplicar. */
	public function test_si_los_dos_lados_coinciden_solo_se_pone_la_marca() {
		Tienda::dejar_con_locales( array( 1 => 20, 2 => 3 ), 24, 20 );
		Tienda::$db['_stock'] = '24';
		Urbby_WC_Stock::write_display( new WC_Product(), 20 );
		$this->assertSame( array(), Tienda::$cola );
		$this->queda( 20, 3 );
	}

	public function test_la_primera_subida_lleva_la_cantidad_del_local_enlazado() {
		Tienda::dejar_con_locales( array( 1 => 8, 2 => 3 ), null, 0 );
		Tienda::$db['_stock'] = '99';
		$built                = Urbby_WC_Catalog::build( new WC_Product() );
		$this->assertSame( 8, $built['item']['stock'] );
	}

	/** El punto de venta reescribe `_stock` por su cuenta: no es un cambio del comercio. */
	public function test_un_cambio_en_el_stock_de_woocommerce_no_sube() {
		Tienda::dejar_con_locales( array( 1 => 5, 2 => 3 ), 5, 5 );
		Urbby_WC_Stock::on_stock_set( new WC_Product() );
		$this->assertSame( array(), Tienda::$cola );
	}

	// ─────────────────────────────────────────── 2. una venta de mostrador no se frena

	/** Urbby en 0 y una unidad en la mano del cliente: la venta ya ocurrió. */
	public function test_una_venta_de_mostrador_sin_stock_en_urbby_no_queda_en_espera() {
		Tienda::dejar_con_locales( array( 1 => 0, 2 => 3 ), 0, 0 );
		$orden = $this->orden_de_mostrador();
		Urbby_WC_Stock::settle( 90 );
		$this->assertSame( array( 'completed', array() ), array( $orden->status, Tienda::$pedidos ) );
	}

	public function test_una_venta_de_mostrador_se_descuenta_una_sola_vez() {
		Tienda::dejar_con_locales( array( 1 => 5, 2 => 3 ), 5, 5 );
		$orden = $this->orden_de_mostrador();
		Urbby_WC_Pos::claim( 90 );
		$this->assertFalse( Urbby_WC_Pos::is_taken( $orden ) );
		Urbby_WC_Stock::settle( 90 );
		Tienda::mover_local( 1, -1 );
		$this->queda( 4, 3 );
		$this->assertSame( array( array(), array( 4 ) ), array( Tienda::$pedidos, Tienda::$enviado ) );
	}

	/** El mismo punto de venta, pero con el stock de WooCommerce: lo baja él, y sube como cualquier edición. */
	public function test_con_el_stock_de_woocommerce_tampoco_se_descuenta_dos_veces() {
		Tienda::dejar( 5, 5, 5 );
		$this->orden_de_mostrador();
		Urbby_WC_Stock::settle( 90 );
		Tienda::editar_en_otro_proceso( 4 );
		Tienda::correr_cola();
		$this->assertSame( array( 4, 4, array() ), array( Tienda::$urbby, Tienda::woo(), Tienda::$pedidos ) );
	}

	/** Completar después una venta que ya se descontó no la descuenta otra vez. */
	public function test_completar_una_venta_de_mostrador_ya_descontada_no_la_repite() {
		Tienda::dejar_con_locales( array( 1 => 5, 2 => 3 ), 5, 5 );
		$this->assertFalse( Urbby_WC_Stock::can_reduce( true, $this->orden_de_mostrador( 'completed', array( Urbby_WC_Pos::ORDER_TAKEN => 'Y' ) ) ) );
		$this->assertTrue( Urbby_WC_Stock::can_reduce( true, $this->orden_de_mostrador() ) );
	}

	/** Una venta que la versión anterior apartó en Urbby: al anularla, devuelve solo el punto de venta. */
	public function test_anular_una_venta_de_mostrador_la_devuelve_una_vez() {
		foreach ( array( 'cancelled', 'refunded' ) as $estado ) {
			Tienda::dejar_con_locales( array( 1 => 4, 2 => 3 ), 4, 4 );
			$this->orden_de_mostrador(
				$estado,
				array(
					Urbby_WC_Stock::ORDER_RESERVATION => 'r1',
					Urbby_WC_Stock::ORDER_STATE       => 'confirmed',
				)
			);
			Urbby_WC_Stock::release_for_order( 90 );
			Urbby_WC_Stock::release_on_remove( 90 );
			$this->assertSame( array( array(), array() ), array( Tienda::$pedidos, Tienda::$cola ) );
			Tienda::mover_local( 1, 1 );
			$this->queda( 5, 3 );
		}
	}

	// ─────────────────────────────────────────── 3. lo que pasa en otro local no le toca a Urbby

	public function test_una_venta_en_otro_local_no_cambia_urbby() {
		Tienda::dejar_con_locales( array( 1 => 5, 2 => 3 ), 5, 5 );
		$this->orden_de_mostrador();
		Urbby_WC_Stock::settle( 90 );
		Tienda::mover_local( 2, -1 );
		$this->assertSame( array( array(), array() ), array( Tienda::$cola, Tienda::$pedidos ) );
		$this->queda( 5, 2 );
	}

	// ─────────────────────────────────────────── la copia de Urbby en el local

	public function test_una_venta_en_urbby_baja_solo_el_local_enlazado() {
		Tienda::dejar_con_locales( array( 1 => 5, 2 => 3 ), 5, 4 );
		Urbby_WC_Stock::write_display( new WC_Product(), 4 );
		$this->assertSame( array(), Tienda::$cola );
		$this->queda( 4, 3 );
	}

	public function test_un_producto_sin_cantidad_en_el_local_vale_cero() {
		Tienda::dejar_con_locales( array( 2 => 3 ), 0, 2 );
		Urbby_WC_Stock::write_display( new WC_Product(), 2 );
		$this->queda( 2, 3 );
	}

	public function test_si_ya_esta_igual_no_guarda() {
		Tienda::dejar_con_locales( array( 1 => 5, 2 => 3 ), 5, 5 );
		Urbby_WC_Stock::write_display( new WC_Product(), 5 );
		$this->assertSame( 0, Tienda::$guardados );
	}

	public function test_corrige_la_copia_de_woocommerce_aunque_el_local_este_bien() {
		Tienda::dejar_con_locales( array( 1 => 5, 2 => 3 ), 5, 5 );
		Tienda::$db['_stock'] = '9';
		Urbby_WC_Stock::write_display( new WC_Product(), 5 );
		$this->queda( 5, 3 );
	}

	/** Venden en el mostrador justo cuando se está copiando una venta de Urbby: se cuentan las dos. */
	public function test_una_venta_de_mostrador_en_el_instante_de_la_copia_no_se_pisa() {
		Tienda::dejar_con_locales( array( 1 => 5, 2 => 3 ), 5, 4 );
		Tienda::$al_escribir = function () {
			Tienda::mover_local( 1, -1 );
		};
		Urbby_WC_Stock::write_display( new WC_Product(), 4 );
		$this->assertSame( 4, Tienda::$db[ Urbby_WC_Pos::STOCKS ][1] );
		$this->queda( 3, 3 );
	}

	/** Otro plugin corta el proceso al guardar: lo que ya se copió en el local no puede parecer un cambio del comercio. */
	public function test_si_el_guardado_se_corta_la_copia_no_sube_como_cambio() {
		Tienda::dejar_con_locales( array( 1 => 5, 2 => 3 ), 5, 4 );
		Tienda::$enganches['updated_post_meta'][] = function ( $meta_id, $id, $key ) {
			if ( '_stock' === $key ) {
				throw new RuntimeException( 'corte' );
			}
		};
		try {
			Urbby_WC_Stock::write_display( new WC_Product(), 4 );
			$this->fail();
		} catch ( RuntimeException $e ) {
			array_pop( Tienda::$enganches['updated_post_meta'] );
		}
		Tienda::$urbby = 3;
		Urbby_WC_Stock::write_display( new WC_Product(), 3 );
		$this->assertSame( array(), Tienda::$cola );
		$this->queda( 3, 3 );
	}

	/** Mientras se guarda el producto, otro proceso vende 1 en el mostrador y ya la subió: la marca nueva es la suya. */
	public function test_una_venta_que_sube_mientras_se_guarda_la_copia_no_se_cuenta_dos_veces() {
		Tienda::dejar_con_locales( array( 1 => 5, 2 => 3 ), 5, 4 );
		Tienda::$enganches['updated_post_meta'][] = function ( $meta_id, $id, $key ) {
			if ( '_stock' === $key && 4 === Tienda::$urbby ) {
				Tienda::$urbby                             = 3;
				Tienda::$db[ Urbby_WC_Pos::STOCKS ][1]     = 3;
				Tienda::$db[ Urbby_WC_Stock::META_SYNCED ] = '3';
			}
		};
		Urbby_WC_Stock::write_display( new WC_Product(), 4 );
		Tienda::mover_local( 1, -1 ); // La siguiente venta se mide contra la marca.
		$this->queda( 2, 3 );
	}

	/** Lo mismo, mientras termina de subir otro cambio. */
	public function test_una_venta_de_mostrador_en_el_instante_de_terminar_un_envio_no_se_pisa() {
		Tienda::dejar_con_locales( array( 1 => 5, 2 => 3 ), 5, 4 );
		Tienda::mover_local( 1, 3 );
		Tienda::$al_escribir = function () {
			Tienda::mover_local( 1, -1 );
		};
		$this->queda( 6, 3 );
	}

	// ─────────────────────────────────────────── ventas en línea y de Urbby

	/** El punto de venta descontaría otra vez del local lo que ya se apartó en Urbby. */
	public function test_una_venta_en_linea_queda_marcada_antes_de_que_la_descuente_el_punto_de_venta() {
		Tienda::dejar_con_locales( array( 1 => 5, 2 => 3 ), 5, 5 );
		$orden = $this->orden_en_linea();
		Urbby_WC_Pos::claim( 90 );
		Urbby_WC_Stock::settle( 90 );
		$this->assertTrue( Urbby_WC_Pos::is_taken( $orden ) );
		$this->assertSame( array( 'aparta', 'confirma' ), Tienda::$pedidos );
		$this->queda( 4, 3 );
	}

	public function test_un_pedido_de_urbby_tambien_queda_marcado() {
		Tienda::dejar_con_locales( array( 1 => 5, 2 => 3 ), 5, 5 );
		$orden = $this->orden_en_linea( 'processing', array( Urbby_WC_Orders::META_FULFILLMENT => 'f1' ) );
		Urbby_WC_Pos::claim( 90 );
		$this->assertTrue( Urbby_WC_Pos::is_taken( $orden ) );
		$this->queda( 5, 3 );
	}

	/** Lo que no está en Urbby lo descuenta el plugin del local, porque el punto de venta ya no va a tocar la orden. */
	public function test_las_lineas_que_no_estan_en_urbby_se_descuentan_del_local() {
		Tienda::dejar_con_locales( array( 1 => 5, 2 => 3 ), null, 5 );
		Urbby_WC_Pos::move( 7, -2 );
		$this->assertSame( array( 1 => 3, 2 => 3 ), Tienda::$db[ Urbby_WC_Pos::STOCKS ] );
		Urbby_WC_Pos::move( 7, -9 );
		$this->assertSame( array( 1 => 0, 2 => 3 ), Tienda::$db[ Urbby_WC_Pos::STOCKS ] );
	}

	public function test_una_orden_sin_nada_de_urbby_la_lleva_el_punto_de_venta() {
		Tienda::dejar_con_locales( array( 1 => 5, 2 => 3 ), null, 5 );
		unset( Tienda::$db[ Urbby_WC_Catalog::META_VARIANT ] );
		$orden = $this->orden_en_linea();
		Urbby_WC_Pos::claim( 90 );
		$this->assertFalse( Urbby_WC_Pos::is_taken( $orden ) );
	}

	/** El punto de venta devuelve el reembolso a su local: si Urbby además suelta la reserva, son dos unidades. */
	public function test_un_reembolso_en_linea_se_devuelve_una_vez() {
		Tienda::dejar_con_locales( array( 1 => 4, 2 => 3 ), 4, 4 );
		$orden = $this->orden_en_linea(
			'refunded',
			array(
				Urbby_WC_Stock::ORDER_RESERVATION => 'r1',
				Urbby_WC_Stock::ORDER_STATE       => 'confirmed',
				Urbby_WC_Pos::ORDER_OUTLET        => '1',
			)
		);
		Urbby_WC_Stock::release_for_order( 90 );
		Tienda::mover_local( 1, 1 );
		$this->queda( 5, 3 );
		Urbby_WC_Stock::release_on_remove( 90 );
		$this->assertSame( array( array(), 'returned', array() ), array( Tienda::$pedidos, $orden->get_meta( Urbby_WC_Stock::ORDER_STATE ), Tienda::$cola ) );
	}

	/** Cancelar en línea sí lo devuelve el plugin: el punto de venta no devuelve las cancelaciones. */
	public function test_cancelar_en_linea_devuelve_por_urbby() {
		Tienda::dejar_con_locales( array( 1 => 4, 2 => 3 ), 4, 4 );
		$this->orden_en_linea(
			'cancelled',
			array(
				Urbby_WC_Stock::ORDER_RESERVATION => 'r1',
				Urbby_WC_Stock::ORDER_STATE       => 'confirmed',
				Urbby_WC_Pos::ORDER_OUTLET        => '1',
			)
		);
		Urbby_WC_Stock::release_for_order( 90 );
		$this->assertSame( array( 'devuelve' ), Tienda::$pedidos );
		$this->queda( 5, 3 );
	}

	public function test_reembolsar_una_que_ya_se_habia_cancelado_no_devuelve_otra_vez() {
		Tienda::dejar_con_locales( array( 1 => 5, 2 => 3 ), 5, 5 );
		$orden = $this->compra_en_linea();
		$this->queda( 4, 3 );
		$this->pasa_a( $orden, 'cancelled' );
		$this->queda( 5, 3 );
		$this->reembolsa( $orden, 1 );
		$this->queda( 5, 3 );
	}

	/** Quedó en espera porque Urbby no tenía, y se le devuelve la plata al cliente: no salió ni vuelve nada. */
	public function test_reembolsar_una_que_nunca_tuvo_stock_no_inventa_una_unidad() {
		Tienda::dejar_con_locales( array( 1 => 0, 2 => 3 ), 0, 0 );
		$orden = $this->compra_en_linea();
		$this->assertSame( 'on-hold', $orden->status );
		$this->reembolsa( $orden, 1 );
		$this->queda( 0, 3 );
	}

	public function test_un_reembolso_parcial_y_despues_el_resto() {
		Tienda::dejar_con_locales( array( 1 => 5, 2 => 3 ), 5, 5 );
		$orden = $this->compra_en_linea( 2 );
		$this->queda( 3, 3 );
		$this->reembolsa( $orden, 1, false );
		$this->queda( 4, 3 );
		$this->reembolsa( $orden, 1 );
		$this->queda( 5, 3 );
	}

	/** El resto se devuelve solo en plata (o con el estado «Reembolsado»): ese reembolso no dice unidades. */
	public function test_un_reembolso_parcial_y_despues_el_resto_sin_unidades() {
		Tienda::dejar_con_locales( array( 1 => 5, 2 => 3 ), 5, 5 );
		$orden = $this->compra_en_linea( 2 );
		$this->reembolsa( $orden, 1, false );
		$this->reembolsa( $orden, 0 );
		$this->queda( 5, 3 );
	}

	public function test_un_reembolso_total_sin_unidades() {
		Tienda::dejar_con_locales( array( 1 => 5, 2 => 3 ), 5, 5 );
		$this->reembolsa( $this->compra_en_linea( 2 ), 0 );
		$this->queda( 5, 3 );
	}

	public function test_un_reembolso_parcial_y_despues_cancelar() {
		Tienda::dejar_con_locales( array( 1 => 5, 2 => 3 ), 5, 5 );
		$orden = $this->compra_en_linea( 2 );
		$this->reembolsa( $orden, 1, false );
		$this->pasa_a( $orden, 'cancelled' );
		$this->queda( 5, 3 );
	}

	/** Urbby conserva la reserva confirmada: con la misma reference no apartaría nada. */
	public function test_reabrir_una_reembolsada_vuelve_a_descontar() {
		Tienda::dejar_con_locales( array( 1 => 5, 2 => 3 ), 5, 5 );
		$orden = $this->compra_en_linea();
		$this->reembolsa( $orden, 1 );
		$this->procesa( $orden );
		$this->queda( 4, 3 );
		$this->assertNotContains( 'devuelve', Tienda::$pedidos );
	}

	/** WooCommerce no crea un reembolso para una orden de $0: el punto de venta no se entera y devuelve Urbby. */
	public function test_una_orden_gratis_reembolsada_la_devuelve_urbby() {
		Tienda::dejar_con_locales( array( 1 => 5, 2 => 3 ), 5, 5 );
		$this->pasa_a( $this->compra_en_linea( 1, 0 ), 'refunded' );
		$this->assertContains( 'devuelve', Tienda::$pedidos );
		$this->queda( 5, 3 );
	}

	/** La orden de un pedido de Urbby es un registro: reembolsarla en la tienda no mueve stock. */
	public function test_reembolsar_en_la_tienda_un_pedido_de_urbby_no_suma() {
		Tienda::dejar_con_locales( array( 1 => 4, 2 => 3 ), 4, 4 );
		$orden = $this->orden_en_linea( 'processing', array( Urbby_WC_Orders::META_FULFILLMENT => 'f1' ) );
		$this->procesa( $orden );
		$this->reembolsa( $orden, 1 );
		$this->queda( 4, 3 );
	}

	/** Una orden que descontó el punto de venta, de antes de vincular el producto: la sigue devolviendo él. */
	public function test_un_reembolso_de_una_orden_que_desconto_el_punto_de_venta_es_suyo() {
		Tienda::dejar_con_locales( array( 1 => 4, 2 => 3 ), 4, 4 );
		$orden = $this->orden_en_linea( 'processing', array( Urbby_WC_Pos::ORDER_TAKEN => 'Y', Urbby_WC_Pos::ORDER_OUTLET => '1' ) );
		$this->reembolsa( $orden, 1 );
		$this->queda( 5, 3 );
	}

	// ─────────────────────────────────────────── el punto de venta se apaga, se prende o cambia

	public function test_lo_que_vendio_urbby_con_el_punto_de_venta_apagado_no_se_revierte_al_prenderlo() {
		Tienda::dejar_con_locales( array( 1 => 5, 2 => 3 ), 5, 5 );
		$ajuste                               = VitePos\Modules\POS_Settings::$ajuste;
		VitePos\Modules\POS_Settings::$ajuste = array();
		Tienda::$urbby                        = 3;
		Urbby_WC_Stock::write_display( new WC_Product(), 3 );
		$this->assertSame( array( 3, 5 ), array( Tienda::woo(), Tienda::$db[ Urbby_WC_Pos::STOCKS ][1] ) );
		VitePos\Modules\POS_Settings::$ajuste = $ajuste;
		Urbby_WC_Stock::write_display( new WC_Product(), 3 );
		$this->queda( 3, 3 );
		Tienda::mover_local( 1, -1 );
		$this->queda( 2, 3 );
	}

	/** Enlazar la tienda a otro local: Urbby pasa a tener lo de ese local, no al revés. */
	public function test_al_cambiar_el_local_enlazado_urbby_sigue_al_nuevo() {
		Tienda::dejar_con_locales( array( 1 => 5, 2 => 3 ), 5, 5 );
		Urbby_WC_Stock::write_display( new WC_Product(), 5 );
		VitePos\Modules\POS_Settings::$ajuste['linked_outlet'] = '2';
		Urbby_WC_Stock::write_display( new WC_Product(), 5 );
		Tienda::correr_cola();
		$this->assertSame( array( 3, array( 1 => 5, 2 => 3 ), 3 ), array( Tienda::$urbby, Tienda::$db[ Urbby_WC_Pos::STOCKS ], Tienda::woo() ) );
	}

	public function test_un_punto_de_venta_que_falla_al_contestar_no_corta_nada() {
		Tienda::dejar_con_locales( array( 1 => 9, 2 => 3 ), 5, 4 );
		VitePos\Modules\POS_Settings::$ajuste = null;
		$this->assertSame( 0, Urbby_WC_Pos::outlet() );
		Urbby_WC_Stock::write_display( new WC_Product(), 4 );
		$this->assertSame( 4, Tienda::woo() );
	}

	// ─────────────────────────────────────────── sin punto de venta por local

	public function test_con_otro_ajuste_sigue_mandando_el_stock_de_woocommerce() {
		$otros = array(
			'sin inventario'           => array( 'is_stockable' => 'N' ),
			'el stock de WooCommerce'  => array( 'stock_type' => 'W' ),
			'por local y sin enlazar'  => array( 'is_linked_outlet' => 'N' ),
			'enlazado, sin decir cuál' => array( 'linked_outlet' => '' ),
		);
		foreach ( $otros as $nombre => $ajuste ) {
			Tienda::dejar_con_locales( array( 1 => 9, 2 => 3 ), 5, 4 );
			VitePos\Modules\POS_Settings::$ajuste = $ajuste + VitePos\Modules\POS_Settings::$ajuste;
			Urbby_WC_Stock::write_display( new WC_Product(), 4 );
			$this->assertSame( array( 4, array( 1 => 9, 2 => 3 ), array() ), array( Tienda::woo(), Tienda::$db[ Urbby_WC_Pos::STOCKS ], Tienda::$cola ), $nombre );
			$orden = $this->orden_en_linea();
			Urbby_WC_Pos::claim( 90 );
			$this->assertFalse( Urbby_WC_Pos::is_taken( $orden ), $nombre );
		}
	}
}
