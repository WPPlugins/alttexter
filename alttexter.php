<?php
/**
 * Plugin Name: AltTexter
 * Plugin URI: https://aixplugins.com/alttexter
 * Description: Generates alt text for WordPress media with the hosted AltTexter API.
 * Version: 1.5.1
 * Author: aixplugins
 * Author URI: https://aixplugins.com
 * Requires at least: 6.2
 * Requires PHP: 8.1
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: alttexter
 *
 * @fs_premium_only /includes/pro/, /assets/pro/
 *
 * @package AltTexter
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( function_exists( 'alttexter_fs' ) ) {
    // Another AltTexter copy (free or premium) already loaded the SDK; let Freemius pick the active one.
    alttexter_fs()->set_basename( false, __FILE__ );
} else {
    /**
     * DO NOT REMOVE THIS IF, IT IS ESSENTIAL FOR THE
     * `function_exists` CALL ABOVE TO PROPERLY WORK.
     */
    if ( ! function_exists( 'alttexter_fs' ) ) {
        /**
         * Create a helper function for easy SDK access.
         *
         * @return Freemius
         */
        function alttexter_fs() {
            global $alttexter_fs;

            if ( ! isset( $alttexter_fs ) ) {
                require_once dirname( __FILE__ ) . '/vendor/freemius/start.php';

                $alttexter_fs = fs_dynamic_init(
                    array(
                        'id'                  => '44757',
                        'slug'                => 'alttexter',
                        'premium_slug'        => 'alttexter-premium',
                        'type'                => 'plugin',
                        'public_key'          => 'pk_0cbd4300b271fca7b3d5ea0068f95',
                        'is_premium'          => false,
                        'has_addons'          => false,
                        'has_paid_plans'      => true,
                        'has_premium_version' => true,
                        'is_org_compliant'    => true,
                        'menu'                => array(
                            'slug'       => 'alttexter',
                            'first-path' => 'options-general.php?page=alttexter',
                            'account'    => true,
                            'contact'    => true,
                            'support'    => false,
                            'pricing'    => true,
                            'parent'     => array(
                                'slug' => 'options-general.php',
                            ),
                        ),
                    )
                );
            }

            return $alttexter_fs;
        }

        alttexter_fs();
        // Opt-in is optional; do not pre-tick sharing the plugins & themes list.
        alttexter_fs()->add_filter( 'permission_extensions_default', '__return_false' );
        alttexter_fs()->add_filter( 'connect_message', 'alttexter_fs_connect_message', 10, 6 );
        alttexter_fs()->add_filter( 'connect_message_on_update', 'alttexter_fs_connect_message', 10, 6 );
        // Keep Freemius in its lane: no redirect after activation, its notices only on
        // AltTexter's own screens, and no deactivation survey or affiliate prompt.
        alttexter_fs()->add_filter( 'redirect_on_activation', '__return_false' );
        alttexter_fs()->add_filter( 'show_admin_notice', 'alttexter_fs_show_admin_notice', 10, 2 );
        alttexter_fs()->add_filter( 'show_deactivation_feedback_form', '__return_false' );
        alttexter_fs()->add_filter( 'show_affiliate_program_notice', '__return_false' );
        do_action( 'alttexter_fs_loaded' );
    }

    define( 'ALTTEXTER_VERSION', '1.5.1' );
    define( 'ALTTEXTER_PLUGIN_FILE', __FILE__ );
    define( 'ALTTEXTER_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
    define( 'ALTTEXTER_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

    require_once ALTTEXTER_PLUGIN_DIR . 'includes/plugin.php';
}
