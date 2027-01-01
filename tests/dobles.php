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
	/** @var array<string,string> Los meta del producto en la base. */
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
		self::proceso_nuevo();
		if ( null !== $marca ) {
			self::$db[ Urbby_WC_Stock::META_SYNCED ] = (string) $marca;
		}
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

final class ActionScheduler_Store {
	const STATUS_PENDING = 'pending';
}

final class Urbby_WC_Settings {
	public static function connected() {
		return true;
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

function __( $text ) {
	return $text;
}
function add_action( $hook, $callback ) {
	Tienda::$enganches[ $hook ][] = $callback;
}
function do_action( $hook, $id ) {
	foreach ( isset( Tienda::$enganches[ $hook ] ) ? Tienda::$enganches[ $hook ] : array() as $callback ) {
		$callback( $id );
	}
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
function update_post_meta( $id, $key, $value ) {
	Tienda::$db[ $key ] = (string) $value;
	Tienda::$cache      = null;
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

require_once dirname( __DIR__ ) . '/includes/class-urbby-wc-stock.php';
require_once dirname( __DIR__ ) . '/includes/class-urbby-wc-catalog.php';
