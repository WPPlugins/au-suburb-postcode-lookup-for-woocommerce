<?php
/**
 * Plugin Name:       AU Suburb & Postcode Lookup for WooCommerce
 * Description:       Shows a suburb dropdown when an Australian postcode is entered on the WooCommerce cart and checkout, so shipping methods match the right suburb.
 * Version:           1.3.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            RK
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       au-suburb-postcode-lookup-for-woocommerce
 *
 * @package AUSL
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'AUSL_VERSION', '1.3.0' );
define( 'AUSL_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'AUSL_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// ---------------------------------------------------------------------------
// 1. AJAX endpoint
// ---------------------------------------------------------------------------
add_action( 'wp_ajax_ausl_get_suburbs', 'ausl_get_suburbs' );
add_action( 'wp_ajax_nopriv_ausl_get_suburbs', 'ausl_get_suburbs' );

/**
 * Returns the suburbs for a postcode as JSON.
 */
function ausl_get_suburbs() {
	check_ajax_referer( 'ausl_nonce', 'nonce' );

	$postcode = isset( $_POST['postcode'] ) ? sanitize_text_field( wp_unslash( $_POST['postcode'] ) ) : '';

	if ( ! preg_match( '/^\d{4}$/', $postcode ) ) {
		wp_send_json_error( array( 'message' => __( 'Invalid postcode', 'au-suburb-postcode-lookup-for-woocommerce' ) ) );
	}

	$suburbs = ausl_lookup_suburbs( $postcode );

	if ( empty( $suburbs ) ) {
		/* translators: %s: postcode */
		wp_send_json_error( array( 'message' => sprintf( __( 'No suburbs found for %s', 'au-suburb-postcode-lookup-for-woocommerce' ), $postcode ) ) );
	}

	wp_send_json_success( array( 'suburbs' => $suburbs ) );
}

// ---------------------------------------------------------------------------
// 2. Lookup — uses the postcode list bundled with the plugin (no external requests)
// ---------------------------------------------------------------------------

/**
 * Looks up the suburbs for a 4-digit postcode.
 *
 * @param string $postcode Postcode.
 * @return string[]
 */
function ausl_lookup_suburbs( $postcode ) {
	$cache_key = 'ausl_v3_pc_' . $postcode;
	$cached    = get_transient( $cache_key );
	if ( false !== $cached && is_array( $cached ) ) {
		return $cached;
	}

	$suburbs = array_values( array_unique( ausl_lookup_from_csv( $postcode ) ) );
	sort( $suburbs );

	if ( ! empty( $suburbs ) ) {
		set_transient( $cache_key, $suburbs, WEEK_IN_SECONDS );
	}

	return $suburbs;
}

/**
 * Looks up suburbs in the bundled CSV file.
 *
 * @param string $postcode Postcode.
 * @return string[]
 */
function ausl_lookup_from_csv( $postcode ) {
	$csv_file = AUSL_PLUGIN_DIR . 'data/au_postcodes.csv';
	if ( ! is_readable( $csv_file ) ) {
		return array();
	}

	$suburbs = array();
	$handle  = fopen( $csv_file, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	if ( ! $handle ) {
		return array();
	}

	fgetcsv( $handle, 0, ',', '"', '' ); // Skip header.
	while ( ( $row = fgetcsv( $handle, 0, ',', '"', '' ) ) !== false ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition
		if ( ! isset( $row[0], $row[1] ) ) {
			continue;
		}
		$code = trim( $row[0] );
		if ( $suburbs && $code !== $postcode ) {
			break; // The list is sorted by postcode, so all matches are together.
		}
		if ( $code === $postcode ) {
			$suburb = strtoupper( trim( $row[1] ) );
			if ( $suburb ) {
				$suburbs[] = $suburb;
			}
		}
	}
	fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	return $suburbs;
}

// ---------------------------------------------------------------------------
// 3. Enqueue assets on cart & checkout only
// ---------------------------------------------------------------------------
add_action( 'wp_enqueue_scripts', 'ausl_enqueue_scripts' );

/**
 * Loads the script and styles on the cart and checkout pages.
 */
function ausl_enqueue_scripts() {
	if ( ! function_exists( 'is_cart' ) || ! ( is_cart() || is_checkout() ) ) {
		return;
	}

	wp_enqueue_style( 'ausl-styles', AUSL_PLUGIN_URL . 'assets/ausl.css', array(), AUSL_VERSION );
	wp_enqueue_script( 'ausl-script', AUSL_PLUGIN_URL . 'assets/ausl.js', array( 'jquery' ), AUSL_VERSION, true );

	wp_localize_script(
		'ausl-script',
		'AUSL',
		array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'ausl_nonce' ),
			'strings' => array(
				'searching'    => __( 'Looking up suburbs…', 'au-suburb-postcode-lookup-for-woocommerce' ),
				'selectSuburb' => __( '— Select your suburb —', 'au-suburb-postcode-lookup-for-woocommerce' ),
				'notFound'     => __( 'No suburbs found — please type your suburb manually', 'au-suburb-postcode-lookup-for-woocommerce' ),
				'invalidPc'    => __( 'Enter a valid 4-digit postcode first', 'au-suburb-postcode-lookup-for-woocommerce' ),
			),
		)
	);
}

// ---------------------------------------------------------------------------
// 4. Admin settings page
// ---------------------------------------------------------------------------
add_action( 'admin_menu', 'ausl_admin_menu' );

/**
 * Adds the settings page under Settings.
 */
function ausl_admin_menu() {
	add_options_page(
		__( 'AU Suburb Lookup', 'au-suburb-postcode-lookup-for-woocommerce' ),
		__( 'AU Suburb Lookup', 'au-suburb-postcode-lookup-for-woocommerce' ),
		'manage_options',
		'au-suburb-lookup',
		'ausl_settings_page'
	);
}

/**
 * Deletes all cached suburb lookups.
 */
function ausl_clear_cache() {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_ausl_v3_pc_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_ausl_v3_pc_' ) . '%'
		)
	);
}

/**
 * Renders the settings page.
 */
function ausl_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	if ( isset( $_POST['ausl_clear_cache'] ) && check_admin_referer( 'ausl_clear_cache' ) ) {
		ausl_clear_cache();
		echo '<div class="notice notice-success"><p>' . esc_html__( 'Suburb cache cleared.', 'au-suburb-postcode-lookup-for-woocommerce' ) . '</p></div>';
	}
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'AU Suburb & Postcode Lookup', 'au-suburb-postcode-lookup-for-woocommerce' ); ?></h1>
		<p><?php esc_html_e( 'Shows a suburb dropdown when customers enter a postcode on the cart or checkout page.', 'au-suburb-postcode-lookup-for-woocommerce' ); ?></p>
		<form method="post">
			<?php wp_nonce_field( 'ausl_clear_cache' ); ?>
			<p><input type="submit" name="ausl_clear_cache" class="button button-secondary" value="<?php esc_attr_e( 'Clear Suburb Cache', 'au-suburb-postcode-lookup-for-woocommerce' ); ?>"></p>
		</form>
		<h2><?php esc_html_e( 'Postcode data', 'au-suburb-postcode-lookup-for-woocommerce' ); ?></h2>
		<p><?php esc_html_e( 'Suburbs are looked up in the postcode list included with the plugin. No data is sent to any external service.', 'au-suburb-postcode-lookup-for-woocommerce' ); ?></p>
		<p><?php esc_html_e( 'Postcode data: GeoNames (geonames.org), licensed under Creative Commons Attribution 4.0.', 'au-suburb-postcode-lookup-for-woocommerce' ); ?></p>
	</div>
	<?php
}
