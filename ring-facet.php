<?php
/**
 * Plugin Name: Ring Facet
 * Description: Prices configured rings from Ring Facet and records the configuration on the cart and the order.
 * Version:     1.2.1
 * Author:      Ring Facet
 * Plugin URI:  https://ringfacet.com/woocommerce-ring-builder
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: ring-facet
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 8.0
 * WC tested up to: 11.3
 *
 * Install: Plugins -> Add New -> Upload Plugin -> choose the .zip -> Activate.
 * (Or drop this file straight into wp-content/plugins/.)
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Called directly — nothing to do.
}

// Before 1.2.0 this plugin was "Ring Facet for WooCommerce" (folder ring-facet-woocommerce), or
// the same code in a snippet manager. The two must never run together, so this copy stays
// inactive until that one is gone. Product bindings and settings carry over.
if ( function_exists( 'ringfacet_bound_embed' ) ) {
	add_action(
		'admin_notices',
		function () {
			if ( current_user_can( 'activate_plugins' ) ) {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'Ring Facet is waiting: deactivate and delete the older "Ring Facet for WooCommerce" plugin (or remove its code snippet). Your product bindings and settings carry over.', 'ring-facet' ) . '</p></div>';
			}
		}
	);
	return;
}

const RING_FACET_API = 'https://ringfacet.com/api/ring-embed/';

// Tested with order tables (HPOS) and with the Cart and Checkout blocks.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

/*
 * The add-to-cart request comes from the storefront embed through WooCommerce's
 * own add_to_cart endpoint, which carries no nonce. It is guarded instead by the
 * store manager's product binding and by the server-side price check, which
 * refuses to sell any design Ring Facet does not price for this site.
 */
function ring_facet_posted_embed() {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- see the note above.
	$embed_id = isset( $_POST['ringfacet_embed'] ) && is_string( $_POST['ringfacet_embed'] )
		? sanitize_text_field( wp_unslash( $_POST['ringfacet_embed'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
	return preg_match( '/^[A-Za-z0-9_-]+$/D', $embed_id ) ? $embed_id : '';
}

/** Parse and sanitize the design before it enters the cart. */
function ring_facet_posted_design() {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- public WooCommerce add-to-cart; ring_facet_parse_design sanitizes individual fields after decoding.
	return isset( $_POST['ringfacet_design'] ) && is_string( $_POST['ringfacet_design'] ) ? ring_facet_parse_design( wp_unslash( $_POST['ringfacet_design'] ) ) : null;
}

/** Stock IDs can contain punctuation from a merchant's CSV. Validate the ID without rewriting it. */
function ring_facet_stock_id( $value ) {
	if ( ! is_string( $value ) ) {
		return null;
	}
	$value = trim( $value, ' ' );
	return preg_match( '/\A[^\x00-\x1f\x7f<>]{1,120}\z/u', $value ) ? $value : null;
}

/**
 * Keep the supported ring and earring fields, including those from older carts.
 * The pricing service checks which selections are offered by the bound builder.
 */
function ring_facet_parse_design( $json ) {
	if ( ! is_string( $json ) || strlen( $json ) > 8192 ) {
		return null;
	}
	$design = json_decode( $json, false, 4 );
	if ( ! $design instanceof stdClass ) {
		return null;
	}

	$text_fields = array(
		'mode', 'diamondType', 'shape', 'head', 'shank', 'headKey', 'shankKey', 'secondBand',
		'metalId', 'headMetalId', 'bandMetalId', 'diamond', 'color', 'clarity', 'gemColor',
		'haloGemColor', 'sideGemColor', 'bandGemColor', 'secondBandGemColor', 'size', 'finish',
		'headVariantKey', 'shankVariantKey', 'engraving', 'engravingFont', 'engravingLocation',
		'setting', 'variant', 'metal', 'origin', 'post', 'nut', 'cut',
	);
	$clean = array();
	foreach ( $text_fields as $field ) {
		if ( ! property_exists( $design, $field ) ) {
			continue;
		}
		$value = $design->$field;
		if ( ! is_string( $value ) || strlen( $value ) > 240 ) {
			return null;
		}
		$clean[ $field ] = sanitize_text_field( $value );
	}

	if ( empty( $clean['setting'] ) || empty( $clean['metal'] ) ) {
		if ( empty( $clean['metalId'] ) || ( empty( $clean['headKey'] ) && empty( $clean['head'] ) ) ) {
			return null;
		}
	}

	if ( property_exists( $design, 'carat' ) ) {
		$carat = $design->carat;
		if ( ! is_string( $carat ) && ! is_int( $carat ) && ! is_float( $carat ) ) {
			return null;
		}
		$value = (string) $carat;
		if ( '' !== $value && 'Fixed' !== $value && ( strlen( $value ) > 16 || ! preg_match( '/\A[0-9]+(?:\.[0-9]+)?\z/', $value ) || (float) $value <= 0 ) ) {
			return null;
		}
		$clean['carat'] = $carat;
	}

	if ( property_exists( $design, 'stoneId' ) ) {
		$stone_id = '' === $design->stoneId ? '' : ring_facet_stock_id( $design->stoneId );
		if ( null === $stone_id ) {
			return null;
		}
		$clean['stoneId'] = $stone_id;
	}

	if ( property_exists( $design, 'pair' ) ) {
		if ( ! is_array( $design->pair ) || 2 !== count( $design->pair ) ) {
			return null;
		}
		$pair = array_map( 'ring_facet_stock_id', $design->pair );
		if ( in_array( null, $pair, true ) || $pair[0] === $pair[1] ) {
			return null;
		}
		$clean['pair'] = $pair;
	}

	if ( property_exists( $design, 'gemHex' ) ) {
		$hex = is_string( $design->gemHex ) ? sanitize_hex_color( $design->gemHex ) : null;
		if ( null === $hex ) {
			return null;
		}
		$clean['gemHex'] = $hex;
	}

	if ( property_exists( $design, 'stones' ) ) {
		if ( ! $design->stones instanceof stdClass || count( get_object_vars( $design->stones ) ) > 16 ) {
			return null;
		}
		$stones = new stdClass();
		foreach ( $design->stones as $role => $value ) {
			$hex = is_string( $value ) ? sanitize_hex_color( $value ) : null;
			if ( ! preg_match( '/\A[a-z][a-z0-9_-]{0,31}\z/', $role ) || ! is_string( $hex ) || 7 !== strlen( $hex ) ) {
				return null;
			}
			$stones->$role = $hex;
		}
		$clean['stones'] = $stones;
	}

	return $clean;
}

/** Whether the request carries any Ring Facet field at all. */
function ring_facet_posted_any() {
	return isset( $_POST['ringfacet_embed'] ) || isset( $_POST['ringfacet_design'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
}

/** Whether shoppers see their own design as the cart and order picture (on unless turned off). */
function ring_facet_cart_picture_on() {
	return 'no' !== get_option( 'ringfacet_cart_picture', 'yes' );
}

/** A design picture kept by Ring Facet for this builder. Any other address is refused. */
function ring_facet_valid_image( $url, $embed_id ) {
	return is_string( $url ) && is_string( $embed_id ) && '' !== $embed_id
		&& 1 === preg_match( '#^https://ringfacet\.com/api/(?:ring|earring)-embed/' . preg_quote( $embed_id, '#' ) . '/cart-picture/[a-f0-9]{24}\.jpg$#D', $url );
}

/** The posted design picture for the bound builder, or ''. */
function ring_facet_posted_image( $embed_id ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- see the note above; only an exact Ring Facet address is kept.
	$url = isset( $_POST['ringfacet_image'] ) && is_string( $_POST['ringfacet_image'] ) ? esc_url_raw( wp_unslash( $_POST['ringfacet_image'] ) ) : '';
	return ring_facet_valid_image( $url, $embed_id ) ? $url : '';
}

/** A WooCommerce product can sell only the builder selected by the store manager. */
function ring_facet_bound_embed( $product_id ) {
	$bindings = get_option( 'ringfacet_product_bindings', array() );
	$embed_id = is_array( $bindings ) ? ( $bindings[ (int) $product_id ] ?? '' ) : '';
	return is_string( $embed_id ) && preg_match( '/^[A-Za-z0-9_-]+$/D', $embed_id ) ? $embed_id : '';
}

/** Bound products have no stored price, so WooCommerce cannot sell one when this plugin is inactive. */
function ring_facet_clear_product_price( $product ) {
	$product->set_regular_price( '' );
	$product->set_sale_price( '' );
	$product->set_price( '' );
	$product->set_date_on_sale_from( null );
	$product->set_date_on_sale_to( null );
}

add_action(
	'woocommerce_before_product_object_save',
	function ( $product ) {
		if ( ring_facet_bound_embed( $product->get_id() ) ) {
			ring_facet_clear_product_price( $product );
		}
	}
);

add_filter(
	'woocommerce_is_purchasable',
	function ( $purchasable, $product ) {
		if ( ! ring_facet_bound_embed( $product->get_id() ) ) {
			return $purchasable;
		}
		return $product->is_type( 'simple' ) && $product->exists() && $product->is_viewable();
	},
	10,
	2
);

add_action(
	'admin_menu',
	function () {
		add_submenu_page(
			'woocommerce',
			__( 'Ring Facet product bindings', 'ring-facet' ),
			__( 'Ring Facet', 'ring-facet' ),
			'manage_woocommerce',
			'ring-facet-bindings',
			'ring_facet_bindings_page'
		);
	}
);

/** The IDs are copied from WooCommerce Products and the Ring Facet dashboard. */
function ring_facet_bindings_page() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html__( 'You cannot manage these settings.', 'ring-facet' ) );
	}
	$bindings = get_option( 'ringfacet_product_bindings', array() );
	$bindings = is_array( $bindings ) ? $bindings : array();
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Ring Facet product bindings', 'ring-facet' ); ?></h1>
		<p><?php esc_html_e( 'Bind each simple WooCommerce product to one Ring Facet Builder ID. Binding clears the product\'s stored price so it cannot be sold if this plugin is inactive. The plugin verifies each configured design and sets its price in the cart.', 'ring-facet' ); ?></p>
		<?php if ( isset( $_GET['ringfacet_saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
			<div class="notice notice-success"><p><?php esc_html_e( 'Product binding saved.', 'ring-facet' ); ?></p></div>
		<?php endif; ?>
		<?php if ( $bindings ) : ?>
			<table class="widefat striped" style="max-width:900px"><thead><tr>
				<th><?php esc_html_e( 'Product', 'ring-facet' ); ?></th>
				<th><?php esc_html_e( 'Builder ID', 'ring-facet' ); ?></th>
				<th><?php esc_html_e( 'Action', 'ring-facet' ); ?></th>
			</tr></thead><tbody>
			<?php foreach ( $bindings as $product_id => $embed_id ) :
				$product = wc_get_product( (int) $product_id );
				?>
				<tr><td><?php echo esc_html( $product ? $product->get_name() : __( 'Missing product', 'ring-facet' ) ); ?> <small>ID <?php echo esc_html( (string) $product_id ); ?></small></td>
				<td><code><?php echo esc_html( (string) $embed_id ); ?></code></td>
				<td><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'ringfacet_remove_binding' ); ?>
					<input type="hidden" name="action" value="ringfacet_remove_binding">
					<input type="hidden" name="product_id" value="<?php echo esc_attr( (string) $product_id ); ?>">
					<?php submit_button( __( 'Remove', 'ring-facet' ), 'secondary small', 'submit', false ); ?>
				</form></td></tr>
			<?php endforeach; ?>
			</tbody></table>
		<?php endif; ?>
		<h2><?php esc_html_e( 'Add or change a binding', 'ring-facet' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'ringfacet_save_binding' ); ?>
			<input type="hidden" name="action" value="ringfacet_save_binding">
			<table class="form-table"><tbody>
				<tr><th><label for="ringfacet-product-id"><?php esc_html_e( 'WooCommerce Product ID', 'ring-facet' ); ?></label></th><td><input id="ringfacet-product-id" name="product_id" type="number" min="1" required></td></tr>
				<tr><th><label for="ringfacet-embed-id"><?php esc_html_e( 'Ring Facet Builder ID', 'ring-facet' ); ?></label></th><td><input id="ringfacet-embed-id" name="embed_id" type="text" pattern="[A-Za-z0-9_-]+" required class="regular-text"></td></tr>
			</tbody></table>
			<?php submit_button( __( 'Save binding', 'ring-facet' ) ); ?>
		</form>
		<h2><?php esc_html_e( 'Design picture', 'ring-facet' ); ?></h2>
		<?php if ( isset( $_GET['ringfacet_settings'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
			<div class="notice notice-success"><p><?php esc_html_e( 'Settings saved.', 'ring-facet' ); ?></p></div>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'ringfacet_save_settings' ); ?>
			<input type="hidden" name="action" value="ringfacet_save_settings">
			<p><label><input type="checkbox" name="cart_picture" value="yes" <?php checked( ring_facet_cart_picture_on() ); ?>>
				<?php esc_html_e( 'Show each shopper\'s own design as the picture in the cart, at checkout, on the order and in order emails', 'ring-facet' ); ?></label></p>
			<p class="description"><?php esc_html_e( 'Ring Facet keeps the picture for the cart. When the order is placed, it is copied into your Media Library.', 'ring-facet' ); ?></p>
			<?php submit_button( __( 'Save settings', 'ring-facet' ), 'secondary' ); ?>
		</form>
	</div>
	<?php
}

/** Save only a real simple product and a well-formed Builder ID. */
add_action(
	'admin_post_ringfacet_save_binding',
	function () {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You cannot manage these settings.', 'ring-facet' ) );
		}
		check_admin_referer( 'ringfacet_save_binding' );
		$product_id = isset( $_POST['product_id'] ) && is_string( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) ) : 0;
		$embed_id   = isset( $_POST['embed_id'] ) && is_string( $_POST['embed_id'] ) ? sanitize_text_field( wp_unslash( $_POST['embed_id'] ) ) : '';
		$product    = $product_id ? wc_get_product( $product_id ) : false;
		if ( ! $product || ! $product->is_type( 'simple' ) || ! preg_match( '/^[A-Za-z0-9_-]+$/D', $embed_id ) ) {
			wp_die( esc_html__( 'Choose a simple product and enter a valid Ring Facet Builder ID.', 'ring-facet' ) );
		}
		$bindings                = get_option( 'ringfacet_product_bindings', array() );
		$bindings                = is_array( $bindings ) ? $bindings : array();
		$bindings[ $product_id ] = $embed_id;
		update_option( 'ringfacet_product_bindings', $bindings, false );
		ring_facet_clear_product_price( $product );
		$product->save();
		wp_safe_redirect( admin_url( 'admin.php?page=ring-facet-bindings&ringfacet_saved=1' ) );
		exit;
	}
);

add_action(
	'admin_post_ringfacet_save_settings',
	function () {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You cannot manage these settings.', 'ring-facet' ) );
		}
		check_admin_referer( 'ringfacet_save_settings' );
		$picture = isset( $_POST['cart_picture'] ) && is_string( $_POST['cart_picture'] ) ? sanitize_text_field( wp_unslash( $_POST['cart_picture'] ) ) : '';
		update_option( 'ringfacet_cart_picture', 'yes' === $picture ? 'yes' : 'no' );
		wp_safe_redirect( admin_url( 'admin.php?page=ring-facet-bindings&ringfacet_settings=1' ) );
		exit;
	}
);

add_action(
	'admin_post_ringfacet_remove_binding',
	function () {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You cannot manage these settings.', 'ring-facet' ) );
		}
		check_admin_referer( 'ringfacet_remove_binding' );
		$product_id = isset( $_POST['product_id'] ) && is_string( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) ) : 0;
		$bindings   = get_option( 'ringfacet_product_bindings', array() );
		$bindings   = is_array( $bindings ) ? $bindings : array();
		unset( $bindings[ $product_id ] );
		update_option( 'ringfacet_product_bindings', $bindings, false );
		wp_safe_redirect( admin_url( 'admin.php?page=ring-facet-bindings' ) );
		exit;
	}
);

/** Reject direct product purchases and attempts to switch a design to another product. */
add_filter(
	'woocommerce_add_to_cart_validation',
	function ( $valid, $product_id ) {
		$bound_embed = ring_facet_bound_embed( $product_id );
		if ( '' === $bound_embed && ! ring_facet_posted_any() ) {
			return $valid; // An unrelated WooCommerce product.
		}
		if ( '' === $bound_embed || ring_facet_posted_embed() !== $bound_embed || null === ring_facet_posted_design() ) {
			wc_add_notice( __( 'This configured product is not linked to a valid Ring Facet builder. Please contact the store.', 'ring-facet' ), 'error' );
			return false;
		}
		return $valid;
	},
	10,
	2
);

/**
 * Cart lines whose price could not be verified this request.
 * Keyed by cart item key.
 */
function ring_facet_unpriced( $key = null ) {
	static $keys = array();
	if ( null !== $key ) {
		$keys[ $key ] = true;
	}
	return $keys;
}

// 1. Capture the configuration when a ring is added to the cart.
add_filter(
	'woocommerce_add_cart_item_data',
	function ( $data, $product_id ) {
		$bound_embed = ring_facet_bound_embed( $product_id );
		$design      = ring_facet_posted_design();
		if ( '' !== $bound_embed && ring_facet_posted_embed() === $bound_embed && null !== $design ) {
			$data['ringfacet_embed']  = $bound_embed;
			$data['ringfacet_design'] = wp_json_encode( $design );
			$data['ringfacet_uid']    = uniqid( 'ring_facet_', true ); // one cart line per configuration
			$image                    = ring_facet_cart_picture_on() ? ring_facet_posted_image( $bound_embed ) : '';
			if ( '' !== $image ) {
				$data['ringfacet_image'] = $image;
			}
		}
		return $data;
	},
	10,
	2
);

// 2. Recompute the trusted price from Ring Facet. The browser never sets a price.
add_action(
	'woocommerce_before_calculate_totals',
	function ( $cart ) {
		if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
			return;
		}
		foreach ( $cart->get_cart() as $key => $item ) {
			if ( empty( $item['ringfacet_embed'] ) || empty( $item['ringfacet_design'] ) ) {
				if ( ring_facet_bound_embed( $item['product_id'] ?? 0 ) ) {
					ring_facet_unpriced( $key ); // Bound product with no verified design.
				}
				continue;
			}
			if ( ring_facet_bound_embed( $item['product_id'] ?? 0 ) !== $item['ringfacet_embed'] ) {
				ring_facet_unpriced( $key ); // Binding changed while this line was in the cart.
				continue;
			}
			$design = ring_facet_parse_design( $item['ringfacet_design'] );
			if ( null === $design ) {
				ring_facet_unpriced( $key );
				continue;
			}
			$cart->cart_contents[ $key ]['ringfacet_design'] = wp_json_encode( $design );
			$answer = ring_facet_lookup_price( $item['ringfacet_embed'], $design );
			if ( null !== $answer ) {
				$item['data']->set_price( $answer['price'] );
				$cart->cart_contents[ $key ]['ringfacet_verified_props'] = $answer['properties'];
			} else {
				// FAIL CLOSED. Without this the line silently keeps the product's
				// base variant price — usually a placeholder — and the customer is
				// charged the wrong amount for a real ring. Better a visible error.
				ring_facet_unpriced( $key );
			}
		}
	},
	20,
	1
);

// 2b. Stop checkout while any ring line is unpriced, and say so plainly.
add_action(
	'woocommerce_check_cart_items',
	function () {
		if ( ring_facet_unpriced() ) {
			wc_add_notice(
				__( 'We could not confirm the price of your custom ring just now. Please refresh, or contact us so we can complete your order.', 'ring-facet' ),
				'error'
			);
		}
	}
);

/**
 * Ask Ring Facet for the price and order rows. Returns null when the answer
 * cannot be trusted, which callers must treat as "do not sell".
 */
function ring_facet_lookup_price( $embed_id, $design ) {
	if ( ! is_string( $embed_id ) || ! preg_match( '/^[A-Za-z0-9_-]+$/D', $embed_id ) ) {
		return null;
	}

	// This site, as Ring Facet knows it. The configurator id arrives with the shopper's
	// request, so Ring Facet prices it only if that configurator is set up for this site.
	$site = (string) wp_parse_url( home_url(), PHP_URL_HOST );
	if ( '' === $site ) {
		return null;
	}
	$store_currency = strtoupper( (string) get_woocommerce_currency() );
	if ( ! preg_match( '/^[A-Z]{3}$/D', $store_currency ) ) {
		return null;
	}
	// A specific diamond or earring pair can sell between cart views. Always
	// recheck it with Ring Facet; only catalogue-priced designs use the cache.
	$live_inventory = '' !== ( $design['stoneId'] ?? '' ) || isset( $design['pair'] );

	// Keyed on the configuration, so two different rings never share a price.
	$cache_key = 'ring_facet_quote_' . md5( $site . '|' . $store_currency . '|' . $embed_id . '|' . wp_json_encode( $design ) );
	$cached    = $live_inventory ? false : get_transient( $cache_key );
	if ( is_array( $cached ) && isset( $cached['price'], $cached['properties'] ) ) {
		return $cached;
	}

	$resp = wp_remote_post(
		RING_FACET_API . rawurlencode( $embed_id ) . '/price',
		array(
			'timeout' => 8,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( array( 'site' => $site, 'design' => $design ) ),
		)
	);

	if ( is_wp_error( $resp ) ) {
		ring_facet_log( 'price lookup failed: ' . $resp->get_error_message() );
		return null;
	}
	$code = wp_remote_retrieve_response_code( $resp );
	if ( 200 !== $code ) {
		ring_facet_log( 'price lookup returned HTTP ' . $code );
		return null;
	}

	$data = json_decode( wp_remote_retrieve_body( $resp ), true );
	// No forSite means the check did not run: never sell on that answer.
	if ( ! isset( $data['forSite'] ) || $data['forSite'] !== $site ) {
		ring_facet_log( 'price lookup did not confirm this site' );
		return null;
	}
	if ( ! isset( $data['price'] ) || ! is_numeric( $data['price'] ) ) {
		ring_facet_log( 'price lookup returned no usable price' );
		return null;
	}
	if ( ! isset( $data['currency'] ) || ! is_string( $data['currency'] ) || strtoupper( $data['currency'] ) !== $store_currency ) {
		ring_facet_log( 'price lookup currency does not match the store' );
		return null;
	}

	$price = floatval( $data['price'] );
	if ( ! is_finite( $price ) || $price <= 0 ) {
		ring_facet_log( 'price lookup returned an invalid amount' );
		return null;
	}
	$properties = ring_facet_props( $data['properties'] ?? null );
	if ( ! $properties ) {
		ring_facet_log( 'price lookup returned no verified order details' );
		return null;
	}
	$answer = array( 'price' => $price, 'properties' => $properties );
	if ( ! $live_inventory ) {
		set_transient( $cache_key, $answer, 5 * MINUTE_IN_SECONDS );
	}
	return $answer;
}

/** Only speaks up when WP_DEBUG_LOG is on, so a normal site stays quiet. */
function ring_facet_log( $message ) {
	if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
		error_log( '[Ring Facet] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
	}
}

/** Bounded text rows returned by the pricing service, never by the shopper. */
function ring_facet_props( $rows ) {
	if ( ! is_array( $rows ) ) {
		return array();
	}
	$props = array();
	foreach ( array_slice( $rows, 0, 40, true ) as $key => $value ) {
		if ( ! is_scalar( $value ) ) {
			continue;
		}
		$label = sanitize_text_field( (string) $key );
		$text  = sanitize_text_field( (string) $value );
		if ( '' !== $label && '' !== $text && '_' !== $label[0] ) {
			$props[ $label ] = $text;
		}
	}
	return $props;
}

// 3. Show the configuration on cart and checkout lines.
add_filter(
	'woocommerce_get_item_data',
	function ( $item_data, $cart_item ) {
		foreach ( ring_facet_props( $cart_item['ringfacet_verified_props'] ?? null ) as $key => $value ) {
			$item_data[] = array(
				'key'     => sanitize_text_field( $key ),
				'value'   => sanitize_text_field( $value ),
				'display' => '',
			);
		}
		return $item_data;
	},
	10,
	2
);

// 4. Record it on the order line — this is what the bench actually works from.
add_action(
	'woocommerce_checkout_create_order_line_item',
	function ( $item, $cart_item_key, $values ) {
		foreach ( ring_facet_props( $values['ringfacet_verified_props'] ?? null ) as $key => $value ) {
			$item->add_meta_data( sanitize_text_field( $key ), sanitize_text_field( $value ) );
		}
		if ( ! empty( $values['ringfacet_embed'] ) ) {
			$item->add_meta_data( '_ringfacet_embed', sanitize_text_field( $values['ringfacet_embed'] ), true );
		}
		// Hidden configuration for support and re-opening the build later.
		$design = ring_facet_parse_design( $values['ringfacet_design'] ?? null );
		if ( null !== $design ) {
			$item->add_meta_data( '_ringfacet_design', wp_json_encode( $design ), true );
		}
		$image = ring_facet_cart_image( $values );
		if ( '' !== $image ) {
			$item->add_meta_data( '_ringfacet_image', $image, true );
		}
	},
	10,
	3
);

// WooCommerce's order screen shows every item field a plugin does not list here.
add_filter(
	'woocommerce_hidden_order_itemmeta',
	function ( $hidden ) {
		return array_merge( (array) $hidden, array( '_ringfacet_embed', '_ringfacet_design', '_ringfacet_image', '_ringfacet_image_id' ) );
	}
);

// 5. The shopper's own design as the line's picture.
/** The cart line's design picture, or '' for the product's own photo. */
function ring_facet_cart_image( $cart_item ) {
	$url = $cart_item['ringfacet_image'] ?? '';
	return ring_facet_cart_picture_on() && ring_facet_valid_image( $url, $cart_item['ringfacet_embed'] ?? '' ) ? $url : '';
}

/** An <img> for a picture address, at the width WooCommerce asked for. */
function ring_facet_image_tag( $url, $width, $class = '' ) {
	$width = max( 16, min( 600, (int) $width ) );
	return sprintf(
		'<img src="%1$s" alt="%2$s" width="%3$d" height="%3$d" class="%4$s" loading="lazy" decoding="async">',
		esc_url( $url ),
		esc_attr__( 'Your design', 'ring-facet' ),
		$width,
		esc_attr( $class )
	);
}

/** The width of an <img> from WooCommerce, so the replacement keeps the layout. */
function ring_facet_img_width( $html, $fallback ) {
	return is_string( $html ) && preg_match( '/\bwidth="(\d+)"/', $html, $m ) ? (int) $m[1] : $fallback;
}

// Classic cart, mini-cart and checkout.
add_filter(
	'woocommerce_cart_item_thumbnail',
	function ( $thumbnail, $cart_item ) {
		$url = ring_facet_cart_image( $cart_item );
		return '' === $url ? $thumbnail : ring_facet_image_tag( $url, ring_facet_img_width( $thumbnail, 300 ), 'attachment-woocommerce_thumbnail size-woocommerce_thumbnail' );
	},
	10,
	2
);

// Cart and Checkout blocks (WooCommerce 9.6 and later).
add_filter(
	'woocommerce_store_api_cart_item_images',
	function ( $images, $cart_item ) {
		$url = ring_facet_cart_image( $cart_item );
		if ( '' === $url ) {
			return $images;
		}
		return array(
			(object) array(
				'id'        => 0,
				'src'       => $url,
				'thumbnail' => $url,
				'srcset'    => '',
				'sizes'     => '',
				'name'      => '',
				'alt'       => __( 'Your design', 'ring-facet' ),
			),
		);
	},
	10,
	2
);

/**
 * Copy each design picture into the Media Library when the order is placed, so the order
 * keeps its picture after Ring Facet's cart copy expires. Runs before payment, so order
 * emails can use the store's own copy. A failure leaves Ring Facet's address in place.
 */
function ring_facet_copy_order_pictures( $order ) {
	$order = $order instanceof WC_Order ? $order : wc_get_order( $order );
	if ( ! $order ) {
		return;
	}
	foreach ( $order->get_items() as $item ) {
		$url = (string) $item->get_meta( '_ringfacet_image' );
		if ( ! ring_facet_valid_image( $url, (string) $item->get_meta( '_ringfacet_embed' ) ) || $item->get_meta( '_ringfacet_image_id' ) ) {
			continue;
		}
		$attachment = ring_facet_sideload_picture( $url, sprintf( 'ring-facet-order-%d-%d.jpg', $order->get_id(), $item->get_id() ) );
		if ( $attachment ) {
			$item->update_meta_data( '_ringfacet_image_id', $attachment );
			$item->save();
		}
	}
}

/** Download a Ring Facet picture into the Media Library. Returns the attachment ID, or 0. */
function ring_facet_sideload_picture( $url, $name ) {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';
	$tmp = download_url( $url, 5 );
	if ( is_wp_error( $tmp ) ) {
		ring_facet_log( 'design picture download failed: ' . $tmp->get_error_message() );
		return 0;
	}
	$attachment = media_handle_sideload( array( 'name' => $name, 'tmp_name' => $tmp ), 0, __( 'Ring Facet design', 'ring-facet' ) );
	if ( is_wp_error( $attachment ) ) {
		wp_delete_file( $tmp );
		ring_facet_log( 'design picture was not saved: ' . $attachment->get_error_message() );
		return 0;
	}
	return (int) $attachment;
}

add_action(
	'woocommerce_checkout_order_processed',
	function ( $order_id ) {
		ring_facet_copy_order_pictures( $order_id );
	},
	5
);
add_action( 'woocommerce_store_api_checkout_order_processed', 'ring_facet_copy_order_pictures', 5 );

/** The order line's design picture as an <img>, or '' for the product's own photo. */
function ring_facet_order_item_image( $item, $width ) {
	if ( ! $item instanceof WC_Order_Item_Product ) {
		return '';
	}
	$attachment = (int) $item->get_meta( '_ringfacet_image_id' );
	if ( $attachment && wp_attachment_is_image( $attachment ) ) {
		return wp_get_attachment_image( $attachment, array( $width, $width ), false, array( 'alt' => __( 'Your design', 'ring-facet' ) ) );
	}
	$url = (string) $item->get_meta( '_ringfacet_image' );
	return ring_facet_valid_image( $url, (string) $item->get_meta( '_ringfacet_embed' ) ) ? ring_facet_image_tag( $url, $width ) : '';
}

// The order screen in WordPress admin.
add_filter(
	'woocommerce_admin_order_item_thumbnail',
	function ( $thumbnail, $item_id, $item ) {
		$image = ring_facet_order_item_image( $item, 150 );
		return '' === $image ? $thumbnail : $image;
	},
	10,
	3
);

// Order emails, where WooCommerce shows item pictures.
add_filter(
	'woocommerce_order_item_thumbnail',
	function ( $image, $item ) {
		$design = ring_facet_order_item_image( $item, ring_facet_img_width( $image, 48 ) );
		return '' === $design ? $image : $design;
	},
	10,
	2
);

