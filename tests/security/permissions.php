<?php
/**
 * Who may change what, and which entry points are closed.
 *
 *   wp eval-file tests/security/permissions.php
 *
 * Runs inside WordPress because these cases need a special user, filter or
 * server variable. Only on a local site; it puts ccsm_settings back.
 *
 * @package ColorlibComingSoon
 */

if ( ! defined( 'WP_CLI' ) || 'local' !== wp_get_environment_type() ) {
	echo "Run with WP-CLI on a site whose WP_ENVIRONMENT_TYPE is \"local\".\n";
	exit( 2 );
}

$ccsm_failed = 0;
$ccsm_check  = static function ( $name, $ok, $detail = '' ) use ( &$ccsm_failed ) {
	$ccsm_failed += $ok ? 0 : 1;
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $name . ( $ok || '' === $detail ? '' : "  ($detail)" ) . "\n";
};

// Requests end in wp_die() or a redirect; turn both into exceptions.
$ccsm_stop = static function ( $what ) {
	return static function ( $value = '' ) use ( $what ) {
		if ( 'redirect' === $what ) {
			throw new RuntimeException( 'redirect ' . $value );
		}
		return static function () {
			throw new RuntimeException( 'denied' );
		};
	};
};
add_filter( 'wp_redirect', $ccsm_stop( 'redirect' ), 1 ); // Before WP-CLI's own callback, which prints a backtrace.
foreach ( array( 'wp_die_handler', 'wp_die_ajax_handler', 'wp_die_xmlrpc_handler' ) as $ccsm_hook ) {
	add_filter( $ccsm_hook, $ccsm_stop( 'die' ) );
}
$ccsm_try = static function ( $callback ) {
	try {
		$callback();
	} catch ( RuntimeException $e ) {
		return $e->getMessage();
	}
	return 'allowed';
};

$ccsm_before = get_option( 'ccsm_settings' );
$ccsm_set    = static function ( $values ) {
	update_option( 'ccsm_settings', array_merge( ccsm_defaults(), $values ) );
};

$ccsm_user = static function ( $name, $role, $caps ) {
	$id   = username_exists( $name );
	$id   = $id ? $id : wp_create_user( $name, wp_generate_password(), $name . '@example.test' );
	$user = new WP_User( $id );
	$user->set_role( $role );
	foreach ( $caps as $cap => $grant ) {
		$user->add_cap( $cap, $grant );
	}
	return $id;
};

$ccsm_admin    = $ccsm_user( 'ccsm_admin', 'administrator', array( 'unfiltered_html' => true ) );
$ccsm_no_css   = $ccsm_user( 'ccsm_no_css', 'administrator', array( 'unfiltered_html' => false ) );
$ccsm_designer = $ccsm_user( 'ccsm_designer', 'editor', array( 'edit_theme_options' => true ) );
if ( is_multisite() ) {
	grant_super_admin( $ccsm_admin );
}

try {
	/* ---- Customizer ---- */
	require_once ABSPATH . WPINC . '/class-wp-customize-manager.php';
	$ccsm_manager = new WP_Customize_Manager();
	( new CCSM_Customizer() )->ccsm_panels_initialize( $ccsm_manager );
	( new CCSM_Customizer() )->ccsm_customizer_controls( $ccsm_manager );

	$ccsm_can = static function ( $user, $key ) use ( $ccsm_manager ) {
		wp_set_current_user( $user );
		return $ccsm_manager->get_setting( "ccsm_settings[colorlib_coming_soon_$key]" )->check_capabilities();
	};

	$ccsm_site_keys = array( 'activation', 'mode', 'noindex', 'google_analytics_id', 'subscribe_form_url', 'subscribe_form_other' );
	foreach ( $ccsm_site_keys as $ccsm_key ) {
		$ccsm_check( "$ccsm_key needs manage_options", $ccsm_can( $ccsm_no_css, $ccsm_key ) && ! $ccsm_can( $ccsm_designer, $ccsm_key ) );
	}
	$ccsm_check( 'custom CSS needs edit_css', $ccsm_can( $ccsm_admin, 'page_custom_css' ) && ! $ccsm_can( $ccsm_no_css, 'page_custom_css' ) );
	$ccsm_check( 'the design stays open to theme editors', $ccsm_can( $ccsm_designer, 'template_selection' ) && $ccsm_can( $ccsm_designer, 'page_heading' ) && $ccsm_can( $ccsm_designer, 'plugin_logo' ) );

	/* ---- Rich text reaches the Customizer as it is stored ---- */
	$ccsm_text = '<strong>Fish &amp; chips</strong> &lt;em data-marker="1"&gt;text&lt;/em&gt; &amp;lt;';
	foreach ( array( 'page_heading', 'page_content', 'page_footer' ) as $ccsm_key ) {
		$ccsm_set( array( "colorlib_coming_soon_$ccsm_key" => $ccsm_text ) );
		WP_Customize_Setting::reset_aggregated_multidimensionals(); // Core keeps the option it read first.
		$ccsm_fresh = new WP_Customize_Manager();
		( new CCSM_Customizer() )->ccsm_panels_initialize( $ccsm_fresh );
		( new CCSM_Customizer() )->ccsm_customizer_controls( $ccsm_fresh );
		$ccsm_js = $ccsm_fresh->get_setting( "ccsm_settings[colorlib_coming_soon_$ccsm_key]" )->js_value();
		$ccsm_check( "$ccsm_key: the editor gets the saved value unchanged", $ccsm_text === $ccsm_js, $ccsm_js );
	}

	/* ---- Import ---- */
	$ccsm_import = static function ( $user, $data ) use ( $ccsm_try ) {
		wp_set_current_user( $user );
		$_POST    = wp_slash(
			array(
				'ccsm_action' => 'import',
				'ccsm_import' => wp_json_encode( $data ),
			)
		);
		$_REQUEST = array( '_wpnonce' => wp_create_nonce( 'ccsm_tools' ) );
		$result   = $ccsm_try( array( new CCSM_Customizer(), 'handle_tools_actions' ) );
		$_POST    = array();
		$_REQUEST = array();
		return preg_match( '/ccsm_notice=(\w+)/', $result, $m ) ? $m[1] : $result;
	};
	$ccsm_get = static function ( $key ) {
		return get_option( 'ccsm_settings' )[ "colorlib_coming_soon_$key" ] ?? null;
	};
	$ccsm_file = array(
		'colorlib_coming_soon_page_custom_css' => 'h1{color:blue}',
		'colorlib_coming_soon_mode'            => 'maintenance',
	);

	$ccsm_set( array( 'colorlib_coming_soon_page_custom_css' => 'h1{color:red}' ) );
	$ccsm_notice = $ccsm_import( $ccsm_no_css, $ccsm_file );
	$ccsm_check( 'import without edit_css keeps the saved CSS', 'h1{color:red}' === $ccsm_get( 'page_custom_css' ) && 'maintenance' === $ccsm_get( 'mode' ), (string) $ccsm_get( 'page_custom_css' ) );
	$ccsm_check( 'and says so', 'imported_no_css' === $ccsm_notice, $ccsm_notice );
	$ccsm_notice = $ccsm_import( $ccsm_admin, $ccsm_file );
	$ccsm_check( 'import with edit_css takes the CSS', 'h1{color:blue}' === $ccsm_get( 'page_custom_css' ) && 'imported' === $ccsm_notice, $ccsm_notice );
	$ccsm_check( 'import of the same CSS is no problem', 'imported' === $ccsm_import( $ccsm_no_css, $ccsm_file ) );

	/* ---- The settings screen tells the truth ---- */
	update_option( 'ccsm_settings', array( 'givemereview' => 'x' ) );
	wp_set_current_user( $ccsm_admin );
	ob_start();
	( new CCSM_Customizer() )->settings_page();
	$ccsm_html = ob_get_clean();
	$ccsm_check( 'without a stored activation the screen says the page is off', ! ccsm_is_enabled() && false !== strpos( $ccsm_html, 'The coming soon page is off.' ) );
	$ccsm_check( 'and so does the Customizer', '' === $ccsm_manager->get_setting( 'ccsm_settings[colorlib_coming_soon_activation]' )->default );

	$_POST    = array( 'ccsm_action' => 'toggle_activation' );
	$_REQUEST = array( '_wpnonce' => wp_create_nonce( 'ccsm_tools' ) );
	$ccsm_try( array( new CCSM_Customizer(), 'handle_tools_actions' ) );
	$_POST    = array();
	$_REQUEST = array();
	$ccsm_check( 'the first click turns it on', ccsm_is_enabled() );

	/* ---- ccsm_force_redirect closes every entry point ---- */
	$ccsm_set( array( 'colorlib_coming_soon_activation' => '' ) );
	$ccsm_rest = static function ( $user ) {
		wp_set_current_user( $user );
		return rest_do_request( '/wp/v2/posts' )->get_status();
	};
	$ccsm_check( 'page off: REST is open', 200 === $ccsm_rest( 0 ) );
	add_filter( 'ccsm_force_redirect', '__return_true' );
	$ccsm_check( 'page forced: REST is closed to visitors', 403 === $ccsm_rest( 0 ), (string) $ccsm_rest( 0 ) );
	$ccsm_check( 'page forced: administrators keep REST and wp-admin', 200 === $ccsm_rest( $ccsm_admin ) && 'allowed' === $ccsm_try( 'ccsm_guard_admin_entry_points' ) );
	remove_filter( 'ccsm_force_redirect', '__return_true' );

	/* ---- Closed files ---- */
	$ccsm_set( array( 'colorlib_coming_soon_activation' => '1' ) );
	$ccsm_open = static function ( $user, $pagenow, $file ) use ( $ccsm_try ) {
		wp_set_current_user( $user );
		$saved                      = array( $GLOBALS['pagenow'], $_SERVER['SCRIPT_FILENAME'] );
		$GLOBALS['pagenow']         = $pagenow;
		$_SERVER['SCRIPT_FILENAME'] = $file;
		$result                     = $ccsm_try( 'ccsm_guard_front_doors' );
		list( $GLOBALS['pagenow'], $_SERVER['SCRIPT_FILENAME'] ) = $saved;
		return $result;
	};
	$ccsm_check( 'the comment endpoint is closed', 'denied' === $ccsm_open( 0, 'wp-comments-post.php', '/srv/wp-comments-post.php' ) );
	$ccsm_check( 'also when the URL hides the file name from $pagenow', 'denied' === $ccsm_open( 0, 'x.php', '/srv/wp-comments-post.php' ) );
	$ccsm_check( 'pages stay reachable for the placeholder', 'allowed' === $ccsm_open( 0, 'index.php', '/srv/index.php' ) );
	$ccsm_check( 'editors may still comment', 'allowed' === $ccsm_open( $ccsm_admin, 'wp-comments-post.php', '/srv/wp-comments-post.php' ) );

	$ccsm_methods = ccsm_filter_xmlrpc_methods( array( 'mt.getTrackbackPings' => 1, 'jetpack.verifyAction' => 1 ) );
	$ccsm_check( 'XML-RPC methods of other plugins are kept', array( 'jetpack.verifyAction' ) === array_keys( $ccsm_methods ) );

	if ( is_multisite() ) {
		$ccsm_registration = get_site_option( 'registration' );

		update_site_option( 'registration', 'none' );
		$ccsm_check( 'multisite: sign-up is closed when registration is off', 'denied' === $ccsm_open( 0, 'wp-signup.php', '/srv/wp-signup.php' ) );
		update_site_option( 'registration', 'user' );
		$ccsm_check( 'multisite: sign-up is open when registration is on', 'allowed' === $ccsm_open( 0, 'wp-signup.php', '/srv/wp-signup.php' ) );
		update_site_option( 'registration', $ccsm_registration );
	}
} finally {
	if ( false === $ccsm_before ) {
		delete_option( 'ccsm_settings' );
	} else {
		update_option( 'ccsm_settings', $ccsm_before );
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	if ( is_multisite() ) {
		require_once ABSPATH . 'wp-admin/includes/ms.php';
		revoke_super_admin( $ccsm_admin );
	}
	foreach ( array( $ccsm_admin, $ccsm_no_css, $ccsm_designer ) as $ccsm_id ) {
		is_multisite() ? wpmu_delete_user( $ccsm_id ) : wp_delete_user( $ccsm_id );
	}
}

echo $ccsm_failed ? "\n$ccsm_failed failed\n" : "\nAll passed\n";
exit( $ccsm_failed ? 1 : 0 );
