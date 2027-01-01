<?php
/**
 * Dobles mínimos de WordPress, WooCommerce y Urbby para probar el stock sin levantar una tienda. Hay un solo
 * producto, el 7. La base y la caché del request van por separado: varias fallas eran leer de la caché lo
 * que otro proceso ya había cambiado en la base.
 *
 * @package UrbbyWooCommerce
 */

defined( 'ABSPATH' ) || define( 'ABSPATH', __DIR__ );

final class Tienda {
	/** @var array<string,string|array> Los meta del producto en la base. */
	public static $db = array();
	/** @var array<string,string>|null Lo que este request ya leyó. */
	public static $cache = null;
	/** @var int Lo que otro plugin le suma a la cantidad al mostrarla. */
	public static $filtro = 0;
	/** @var string[] Tareas pendientes. */
	public static $cola = array();
	/** @var int Stock en Urbby. */
	public static $urbby = 0;
	/** @var int[] Cantidades que se le mandaron a Urbby. */
	public static $enviado = array();
	/** @var callable|null Lo que hace otro proceso mientras se espera la respuesta de Urbby. */
	public static $mientras = null;
	/** @var callable|null Lo que hace otro proceso justo después de que se borra la marca de pendiente. */
	public static $al_soltar = null;
	/** @var WC_Product|null La instancia que WooCommerce guarda en memoria (`product_instance_caching`). */
	public static $instancia = null;
	/** @var string La próxima llamada se queda sin respuesta ('llega': Urbby la aplicó igual; 'se pierde') o Urbby la 'rechaza'. */
	public static $corte = '';
	/** @var int Veces que se guardó el producto. */
	public static $guardados = 0;
	/** @var string El hook de WordPress que está corriendo. */
	public static $hook = '';
	/** @var array<string,callable[]> Lo que el plugin enganchó a cada hook. */
	public static $enganches = array();
	/** @var WC_Order|null La orden 90. */
	public static $orden = null;
	/** @var string[] Lo que se le pidió a Urbby sobre la orden. */
	public static $pedidos = array();
	/** @var array<string,array{0:int,1:string}> Reservas en Urbby: unidades y estado, por reference. */
	public static $reservas = array();
	/** @var callable|null Lo que hace otro proceso justo antes de que se escriba la cantidad por local. */
	public static $al_escribir = null;

	/** Woo, su marca y Urbby en estos números. */
	public static function dejar( $woo, $marca, $urbby ) {
		self::$db       = array(
			'_stock'                       => (string) $woo,
			'_stock_status'                => $woo > 0 ? 'instock' : 'outofstock',
			'_manage_stock'                => 'yes',
			Urbby_WC_Catalog::META_VARIANT => 'v7',
		);
		self::$cache     = null;
		self::$filtro    = 0;
		self::$cola      = array();
		self::$urbby     = $urbby;
		self::$enviado   = array();
		self::$mientras  = null;
		self::$al_soltar = null;
		self::$instancia = null;
		self::$corte     = '';
		self::$guardados = 0;
		self::$hook      = '';
		self::$orden       = null;
		self::$pedidos     = array();
		self::$reservas    = array();
		self::$al_escribir = null;
		self::proceso_nuevo();
		if ( null !== $marca ) {
			self::$db[ Urbby_WC_Stock::META_SYNCED ] = (string) $marca;
		}
		VitePos\Modules\POS_Settings::$ajuste = array();
	}

	/** Lo mismo, con un punto de venta que lleva el inventario por local y el local 1 enlazado a la tienda. */
	public static function dejar_con_locales( array $locales, $marca, $urbby ) {
		self::dejar( $urbby, $marca, $urbby );
		self::$db[ Urbby_WC_Pos::STOCKS ]   = $locales;
		VitePos\Modules\POS_Settings::$ajuste = array(
			'is_stockable'     => 'Y',
			'stock_type'       => 'O',
			'is_linked_outlet' => 'Y',
			'linked_outlet'    => '1',
		);
		foreach ( array( 'added_post_meta', 'updated_post_meta' ) as $hook ) {
			self::$enganches[ $hook ] = array( array( 'Urbby_WC_Stock', 'on_outlet_stock' ) );
		}
	}

	/** El punto de venta mueve la cantidad de un local, en su propio proceso. */
	public static function mover_local( $local, $unidades ) {
		$escribiendo               = Urbby_WC_Stock::$writing;
		Urbby_WC_Stock::$writing   = false;
		$locales                   = self::$db[ Urbby_WC_Pos::STOCKS ];
		$locales[ $local ]         = ( isset( $locales[ $local ] ) ? $locales[ $local ] : 0 ) + $unidades;
		self::$cache               = null;
		update_post_meta( 7, Urbby_WC_Pos::STOCKS, $locales );
		Urbby_WC_Stock::$writing   = $escribiendo;
	}

	/** El comercio edita desde otra pestaña: cambia la base, no la caché de este request. */
	public static function editar_en_otro_proceso( $woo ) {
		self::$db['_stock']                       = (string) $woo;
		self::$db['_stock_status']                = $woo > 0 ? 'instock' : 'outofstock';
		self::$db[ Urbby_WC_Stock::META_PENDING ] = 'yes';
		if ( ! in_array( Urbby_WC_Stock::ACTION_DELTA, self::$cola, true ) ) {
			self::$cola[] = Urbby_WC_Stock::ACTION_DELTA;
		}
	}

	private static function proceso_nuevo() {
		self::$cache             = null;
		self::$instancia         = null;
		Urbby_WC_Stock::$touched = array();
	}

	/** Al terminar el proceso WooCommerce vuelve a guardar al padre de una variación que cambió. */
	public static function terminar_el_proceso( $padre = 6 ) {
		self::$hook = 'shutdown';
		Urbby_WC_Catalog::queue( $padre );
		self::$hook = '';
	}

	/** Corre la próxima tarea, en un proceso nuevo. */
	public static function correr_una() {
		array_shift( self::$cola );
		self::proceso_nuevo();
		Urbby_WC_Stock::push_delta( 7 );
	}

	/** Corre la cola entera. Falla si no termina. */
	public static function correr_cola() {
		for ( $i = 0; self::$cola; $i++ ) {
			if ( $i > 5 ) {
				throw new RuntimeException( 'La cola no termina.' );
			}
			self::correr_una();
		}
	}

	public static function woo() {
		return (int) self::$db['_stock'];
	}
}

class WC_Product {
	/** Lo que había al leer el producto. */
	public $stock;
	private $status;
	private $manage;

	public function __construct() {
		$this->stock  = (int) get_post_meta( 7, '_stock' );
		$this->status = get_post_meta( 7, '_stock_status' );
		$this->manage = 'yes' === get_post_meta( 7, '_manage_stock' );
	}
	public function get_id() {
		return 7;
	}
	public function is_type( $type ) {
		return 'simple' === $type;
	}
	public function get_status() {
		return 'publish';
	}
	public function get_name() {
		return 'Crema de prueba';
	}
	public function get_description() {
		return 'Una descripción de más de veinte caracteres.';
	}
	public function get_category_ids() {
		return array( 1 );
	}
	public function get_image_id() {
		return 0;
	}
	public function get_gallery_image_ids() {
		return array();
	}
	public function get_price() {
		return '10';
	}
	public function get_regular_price() {
		return '10';
	}
	public function is_on_sale() {
		return false;
	}
	public function get_manage_stock() {
		return $this->manage;
	}
	public function managing_stock() {
		return $this->manage;
	}
	public function set_manage_stock( $manage ) {
		$this->manage = $manage;
	}
	public function get_stock_quantity( $context = 'view' ) {
		return 'edit' === $context ? $this->stock : $this->stock + Tienda::$filtro;
	}
	/** Como WooCommerce: calcula el estado, y solo escribe lo que cambió respecto de lo que leyó. */
	public function save() {
		++Tienda::$guardados;
		$status = $this->stock > 0 ? 'instock' : 'outofstock';
		if ( $status !== $this->status ) {
			update_post_meta( 7, '_stock_status', $status );
		}
		update_post_meta( 7, '_manage_stock', $this->manage ? 'yes' : 'no' );
	}
}

class WC_Order_Item_Product {
	private $unidades;
	public function __construct( $unidades = 1 ) {
		$this->unidades = $unidades;
	}
	public function get_id() {
		return 1;
	}
	public function get_product() {
		return new WC_Product();
	}
	public function get_quantity() {
		return $this->unidades;
	}
	public function get_meta() {
		return '';
	}
}

/** Una orden del producto 7. */
class WC_Order {
	public $meta;
	public $status;
	public $unidades     = 1;
	public $reembolsadas = 0;
	public $reembolsos   = 0;
	public $total        = 10;

	public function __construct( $status, array $meta = array() ) {
		$this->status = $status;
		$this->meta   = $meta;
	}
	public function get_id() {
		return 90;
	}
	public function get_status() {
		return $this->status;
	}
	public function update_status( $status ) {
		$this->status = $status;
	}
	public function get_items() {
		return array( new WC_Order_Item_Product( $this->unidades ) );
	}
	public function get_meta( $key ) {
		return isset( $this->meta[ $key ] ) ? $this->meta[ $key ] : '';
	}
	public function update_meta_data( $key, $value ) {
		$this->meta[ $key ] = $value;
	}
	public function delete_meta_data( $key ) {
		unset( $this->meta[ $key ] );
	}
	public function get_total() {
		return $this->total;
	}
	public function get_refunds() {
		return array_fill( 0, $this->reembolsos, 'r' );
	}
	public function get_qty_refunded_for_item() {
		return -1 * $this->reembolsadas;
	}
	public function save() {}
	public function save_meta_data() {}
	public function add_order_note() {}
	public function get_data_store() {
		return $this;
	}
	public function set_stock_reduced() {}
}

final class ActionScheduler_Store {
	const STATUS_PENDING = 'pending';
}

final class Urbby_WC_Settings {
	public static function connected() {
		return true;
	}
	public static function sells_via_urbby() {
		return true;
	}
	public static function get() {
		return array( 'hold_minutes' => 60 );
	}
	public static function urbby_category_for() {
		return 'c1';
	}
}

final class Urbby_WC_Api {
	private static function otro_proceso() {
		if ( Tienda::$mientras ) {
			$otro             = Tienda::$mientras;
			Tienda::$mientras = null;
			$otro();
		}
	}
	/** La reserva de una orden que la prueba armó ya confirmada no está en la lista: es de 1 unidad. */
	private static function reserva( $que, $id, $unidades, $estado ) {
		Tienda::$pedidos[]       = $que;
		Tienda::$reservas[ $id ] = array( isset( Tienda::$reservas[ $id ] ) ? Tienda::$reservas[ $id ][0] : abs( $unidades ), $estado );
		Tienda::$urbby    += $unidades;
		$linea             = array(
			'variantId' => 'v7',
			'stock'     => Tienda::$urbby,
		);
		return new Urbby_WC_Response(
			200,
			array(
				'id'     => $id,
				'status' => $estado,
				'lines'  => array( $linea ),
			)
		);
	}
	/** Idempotente por reference, como Urbby: la que ya existe se devuelve tal cual, sin apartar otra vez. */
	public static function reserve( $reference, array $lines ) {
		if ( isset( Tienda::$reservas[ $reference ] ) ) {
			return self::reserva( 'repetida', $reference, 0, Tienda::$reservas[ $reference ][1] );
		}
		if ( Tienda::$urbby < $lines[0]['quantity'] ) {
			Tienda::$pedidos[] = 'sin stock';
			$falta             = array(
				'variantId' => 'v7',
				'available' => Tienda::$urbby,
			);
			return new Urbby_WC_Response(
				409,
				array(
					'code'    => 'STOCK_INSUFFICIENT',
					'details' => array( 'lines' => array( $falta ) ),
				)
			);
		}
		return self::reserva( 'aparta', $reference, -1 * $lines[0]['quantity'], 'held' );
	}
	public static function confirm( $id ) {
		return self::reserva( 'confirma', $id, 0, 'confirmed' );
	}
	public static function release( $id ) {
		return self::reserva( 'devuelve', $id, isset( Tienda::$reservas[ $id ] ) ? Tienda::$reservas[ $id ][0] : 1, 'released' );
	}
	public static function bulk_stock( array $items ) {
		$item              = $items[0];
		$corte             = Tienda::$corte;
		Tienda::$corte     = '';
		Tienda::$enviado[] = $item['amount'];
		if ( 'se pierde' === $corte ) {
			return new Urbby_WC_Response( 0, null, 'timeout' );
		}
		if ( 'rechaza' === $corte ) {
			self::otro_proceso();
			return new Urbby_WC_Response( 422, array( 'message' => 'no' ) );
		}
		if ( Tienda::$urbby === $item['expectedStock'] ) {
			Tienda::$urbby = $item['amount'];
			$row           = array(
				'status' => 'applied',
				'stock'  => $item['amount'],
			);
		} else {
			$row = array(
				'status' => 'failed',
				'error'  => array(
					'code'    => 'STOCK_CHANGED',
					'details' => array( 'currentStock' => Tienda::$urbby ),
				),
			);
		}
		if ( 'applied' === $row['status'] ) {
			self::otro_proceso();
		}
		return $corte ? new Urbby_WC_Response( 0, null, 'timeout' ) : new Urbby_WC_Response( 200, array( 'results' => array( $row ) ) );
	}
}

/** La base: solo el mapa de variantes, donde está el producto 7. */
final class Base {
	public $postmeta = 'postmeta';
	public function prepare( $sql ) {
		return $sql;
	}
	public function get_results() {
		return array(
			(object) array(
				'post_id'    => 7,
				'meta_value' => 'v7',
			),
		);
	}
}
$GLOBALS['wpdb'] = new Base();

function __( $text ) {
	return $text;
}
function add_action( $hook, $callback ) {
	Tienda::$enganches[ $hook ][] = $callback;
}
function do_action( $hook, ...$args ) {
	foreach ( isset( Tienda::$enganches[ $hook ] ) ? Tienda::$enganches[ $hook ] : array() as $callback ) {
		$callback( ...$args );
	}
}
function wc_get_order() {
	return Tienda::$orden;
}
function home_url() {
	return 'https://tienda.test';
}
function get_option() {
	return 'yes';
}
function doing_action( $hook ) {
	return Tienda::$hook === $hook;
}
/** El producto 7 es una variación del 6, y el 9 una foto suya. */
function wp_get_post_parent_id( $id ) {
	return 7 === $id || 9 === $id ? 6 : 0;
}
function get_post_type( $id ) {
	$types = array(
		7 => 'product_variation',
		9 => 'attachment',
	);
	return isset( $types[ $id ] ) ? $types[ $id ] : 'product';
}
function is_wp_error() {
	return false;
}
function wp_get_attachment_url() {
	return false;
}
function wc_get_product() {
	if ( ! Tienda::$instancia ) {
		Tienda::$instancia = new WC_Product();
	}
	return Tienda::$instancia;
}
function clean_post_cache() {
	Tienda::$cache     = null;
	Tienda::$instancia = null;
}
function wp_cache_delete() {
	Tienda::$cache = null;
}
function get_post_meta( $id, $key ) {
	if ( null === Tienda::$cache ) {
		Tienda::$cache = Tienda::$db;
	}
	return isset( Tienda::$cache[ $key ] ) ? Tienda::$cache[ $key ] : '';
}
/** Como WordPress: con un valor previo solo escribe si en la base sigue ese, y avisa de lo que cambió. */
function update_post_meta( $id, $key, $value, $previous = '' ) {
	if ( $previous && Tienda::$al_escribir ) {
		$otro                = Tienda::$al_escribir;
		Tienda::$al_escribir = null;
		$otro();
	}
	if ( $previous && ( ! isset( Tienda::$db[ $key ] ) || Tienda::$db[ $key ] !== $previous ) ) {
		return false;
	}
	Tienda::$db[ $key ] = is_array( $value ) ? $value : (string) $value;
	Tienda::$cache      = null;
	do_action( 'updated_post_meta', 1, $id, $key, $value );
	return true;
}
function delete_post_meta( $id, $key ) {
	unset( Tienda::$db[ $key ] );
	Tienda::$cache = null;
	if ( Tienda::$al_soltar && Urbby_WC_Stock::META_PENDING === $key ) {
		$otro              = Tienda::$al_soltar;
		Tienda::$al_soltar = null;
		$otro();
	}
}
/** Como WooCommerce: 'set' pone el número; 'increase' y 'decrease' operan sobre lo que haya en la base. */
function wc_update_product_stock( $product, $stock, $operation = 'set' ) {
	$product = $product instanceof WC_Product ? $product : wc_get_product( $product );
	$now     = array(
		'set'      => $stock,
		'increase' => Tienda::woo() + $stock,
		'decrease' => Tienda::woo() - $stock,
	);
	update_post_meta( 7, '_stock', $now[ $operation ] );
	$product->stock = $now[ $operation ];
	$product->save();
}
function as_get_scheduled_actions( $query ) {
	return in_array( $query['hook'], Tienda::$cola, true ) ? array( 1 ) : array();
}
function as_schedule_single_action( $time, $hook ) {
	Tienda::$cola[] = $hook;
}

require_once __DIR__ . '/pos.php';
require_once dirname( __DIR__ ) . '/includes/class-urbby-wc-stock.php';
require_once dirname( __DIR__ ) . '/includes/class-urbby-wc-pos.php';
require_once dirname( __DIR__ ) . '/includes/class-urbby-wc-orders.php';
require_once dirname( __DIR__ ) . '/includes/class-urbby-wc-catalog.php';
