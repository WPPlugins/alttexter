<?php
/**
 * Plugin bootstrap, loaded from alttexter.php once the Freemius SDK is ready.
 *
 * @package AltTexter
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Accurate opt-in text: explain why AltTexter asks and what skipping means.
 *
 * @return string
 */
function alttexter_fs_connect_message() {
    return esc_html__( 'AltTexter can optionally share your name, email address, and basic site info (site URL, WordPress and PHP versions) with Freemius for licensing, account, and updates. This opt-in is optional: you can skip it and still connect to the AltTexter API from Settings → AltTexter to generate alt text within the free monthly allowance. Nothing is sent to Freemius until you choose Allow & Continue.', 'alttexter' );
}

/**
 * Whether the current admin screen belongs to AltTexter.
 *
 * Covers Settings → AltTexter and the Freemius account, pricing, and contact
 * pages that hang off it (page=alttexter, alttexter-account, alttexter-pricing, ...).
 *
 * @return bool
 */
function alttexter_is_own_screen() {
    // Read-only screen check; no state changes, so no nonce is involved.
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
    return 'alttexter' === $page || 0 === strpos( $page, 'alttexter-' );
}

/**
 * Show Freemius notices (opt-in reminders, license and account messages) only on
 * AltTexter's own screens, never on the dashboard or other plugins' pages.
 *
 * @param bool  $show Whether Freemius would show the notice.
 * @param array $msg  Notice data.
 * @return bool
 */
function alttexter_fs_show_admin_notice( $show, $msg = array() ) {
    unset( $msg );
    return $show && alttexter_is_own_screen();
}

/**
 * Admin notice shown when the server PHP version is too old to boot the plugin.
 */
function alttexter_php_version_notice() {
    $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
    if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'plugins-network' ), true ) ) {
        return;
    }
    echo '<div class="notice notice-error"><p>';
    echo esc_html__( 'AltTexter requires PHP 8.1 or newer.', 'alttexter' );
    echo '</p></div>';
}

/**
 * Remove plugin options, queued jobs, and generation errors for one site.
 */
function alttexter_delete_site_data() {
    require_once ALTTEXTER_PLUGIN_DIR . 'includes/class-alttexter-settings.php';

    $site_token_option = class_exists( 'AltTexter_Settings' )
        ? AltTexter_Settings::SITE_TOKEN
        : 'alttexter_site_token';

    if (
        '' !== (string) get_option( $site_token_option, '' )
        && class_exists( 'AltTexter_Cloud' )
    ) {
        // Best-effort server revoke; local options are cleared below either way.
        AltTexter_Cloud::disconnect();
    }

    $options = AltTexter_Settings::deletable_option_names();
    foreach ( $options as $option ) {
        delete_option( $option );
    }
    delete_transient( 'alttexter_legacy_key_notice' );
    delete_option( 'vaf_openai_api_key' );
    delete_option( 'vaf_auto_on_upload' );
    delete_option( 'vaf_custom_prompt' );
    delete_option( 'vaf_rate_count' );
    delete_option( 'vaf_rate_expires' );
    delete_metadata( 'user', 0, 'alttexter_connect_notice_dismissed', '', true );
    delete_post_meta_by_key( '_alttexter_last_error' );
    delete_post_meta_by_key( '_alttexter_suggested_alt' );
    delete_post_meta_by_key( '_vaf_last_error' );
    wp_clear_scheduled_hook( 'alttexter_generate_attachment_alt' );
    wp_clear_scheduled_hook( 'vaf_generate_attachment_alt' );

    global $wpdb;
    // Uninstall cleanup of wildcard lock/transient rows; no API exists for LIKE deletes and caching does not apply.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $wpdb->query(
        $wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
            $wpdb->esc_like( '_transient_alttexter_lock_' ) . '%',
            $wpdb->esc_like( '_transient_timeout_alttexter_lock_' ) . '%',
            $wpdb->esc_like( '_transient_alttexter_admin_notices_' ) . '%',
            $wpdb->esc_like( '_transient_timeout_alttexter_admin_notices_' ) . '%',
            $wpdb->esc_like( 'alttexter_lock_' ) . '%',
            $wpdb->esc_like( '_transient_vaf_admin_notices_' ) . '%',
            $wpdb->esc_like( '_transient_timeout_vaf_admin_notices_' ) . '%',
            $wpdb->esc_like( 'vaf_lock_' ) . '%'
        )
    );
}

/**
 * Whether the other AltTexter build (free "alttexter" or premium "alttexter-premium") is still installed.
 *
 * @return bool
 */
function alttexter_other_build_installed() {
    $self = plugin_basename( ALTTEXTER_PLUGIN_FILE );
    foreach ( array( 'alttexter/alttexter.php', 'alttexter-premium/alttexter.php' ) as $basename ) {
        if ( $basename !== $self && file_exists( WP_PLUGIN_DIR . '/' . $basename ) ) {
            return true;
        }
    }
    return false;
}

/**
 * Remove plugin data on uninstall.
 *
 * Freemius overwrites the uninstall callback on deactivation and then fires
 * after_uninstall, so this function is hooked both ways. It is safe to run twice.
 */
function alttexter_uninstall() {
    /*
     * WordPress deletes the plugin files right after this callback, then saves the
     * update_plugins transient in the same request. Freemius hooks that save and
     * lazy-loads its API client from this plugin's folder, which by then is gone
     * (fatal error). Load the client now, while the files still exist.
     */
    if ( defined( 'WP_FS__DIR_SDK' ) && ! class_exists( 'Freemius_Api_WordPress' ) && file_exists( WP_FS__DIR_SDK . '/FreemiusWordPress.php' ) ) {
        require_once WP_FS__DIR_SDK . '/FreemiusWordPress.php';
    }

    if ( alttexter_other_build_installed() ) {
        // Upgrading free -> premium (or back) and deleting the old copy must not wipe shared settings.
        return;
    }

    if ( is_multisite() ) {
        $site_ids = get_sites(
            array(
                'fields' => 'ids',
                'number' => 0,
            )
        );
        foreach ( $site_ids as $site_id ) {
            switch_to_blog( (int) $site_id );
            alttexter_delete_site_data();
            restore_current_blog();
        }
        foreach ( AltTexter_Settings::deletable_network_option_names() as $option ) {
            delete_site_option( $option );
        }
        return;
    }

    alttexter_delete_site_data();
}

if ( version_compare( PHP_VERSION, '8.1', '<' ) ) {
    add_action( 'admin_notices', 'alttexter_php_version_notice' );
    return;
}

register_activation_hook( ALTTEXTER_PLUGIN_FILE, 'alttexter_activate' );
register_deactivation_hook( ALTTEXTER_PLUGIN_FILE, 'alttexter_deactivate' );
register_uninstall_hook( ALTTEXTER_PLUGIN_FILE, 'alttexter_uninstall' );
alttexter_fs()->add_action( 'after_uninstall', 'alttexter_uninstall' );
alttexter_fs()->add_filter( 'plugin_icon', 'alttexter_plugin_icon' );

/**
 * Local plugin icon for Freemius connect, pricing, and update screens.
 *
 * @return string Absolute filesystem path to the icon PNG.
 */
function alttexter_plugin_icon() {
    return ALTTEXTER_PLUGIN_DIR . 'assets/icon.png';
}

/**
 * Seed options without autoloading the API key on the front end.
 *
 * @param bool $network_wide Whether this is a network activation.
 */
function alttexter_activate( $network_wide = false ) {
    alttexter_maybe_migrate_options();

    $seeds = array(
        AltTexter_Settings::SITE_TOKEN    => '',
        AltTexter_Settings::SITE_SECRET   => '',
        AltTexter_Settings::API_BASE_URL  => AltTexter_Settings::DEFAULT_API_BASE_URL,
        AltTexter_Settings::AUTO_ON_UPLOAD => '0',
        AltTexter_Settings::MONTHLY_USAGE => array( 'month' => '', 'count' => 0 ),
        AltTexter_Settings::RECENT_LOGS   => array(),
    );
    foreach ( $seeds as $option => $default ) {
        if ( false === get_option( $option ) ) {
            add_option( $option, $default, '', false );
        }
    }

    // One coherent first-run flow: land on Settings → AltTexter (Connect primary,
    // Freemius opt-in optional). Freemius redirect_on_activation is already false.
    if (
        ! $network_wide
        && ! ( defined( 'WP_CLI' ) && WP_CLI )
        && ! is_network_admin()
    ) {
        set_transient( AltTexter_Settings::ACTIVATION_REDIRECT, 1, 30 );
    }
}

/**
 * Redirect once to Settings → AltTexter after activation (WordPress.org best practice).
 *
 * Skips bulk activation, network admin, WP-CLI, AJAX/REST, and users without manage_options.
 */
function alttexter_maybe_activation_redirect() {
    if ( ! get_transient( AltTexter_Settings::ACTIVATION_REDIRECT ) ) {
        return;
    }

    delete_transient( AltTexter_Settings::ACTIVATION_REDIRECT );

    if ( ! current_user_can( 'manage_options' ) ) {
        return;
    }

    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- activation flag only.
    if ( isset( $_GET['activate-multi'] ) ) {
        return;
    }

    if ( is_network_admin() ) {
        return;
    }

    if ( defined( 'WP_CLI' ) && WP_CLI ) {
        return;
    }

    if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
        return;
    }

    if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
        return;
    }

    if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
        return;
    }

    wp_safe_redirect( admin_url( 'options-general.php?page=alttexter' ) );
    // Tests set ALTTEXTER_EXIT_ON_REDIRECT to false so the harness can assert the redirect.
    if ( ! defined( 'ALTTEXTER_EXIT_ON_REDIRECT' ) || ALTTEXTER_EXIT_ON_REDIRECT ) {
        exit;
    }
}
add_action( 'admin_init', 'alttexter_maybe_activation_redirect' );

/**
 * Stop queued generation when the plugin is deactivated.
 *
 * @param bool $network_wide Whether this is a network deactivation.
 */
function alttexter_deactivate( $network_wide = false ) {
    if ( is_multisite() && $network_wide ) {
        $site_ids = get_sites(
            array(
                'fields' => 'ids',
                'number' => 0,
            )
        );
        foreach ( $site_ids as $site_id ) {
            switch_to_blog( (int) $site_id );
            wp_clear_scheduled_hook( 'alttexter_generate_attachment_alt' );
            wp_clear_scheduled_hook( 'vaf_generate_attachment_alt' );
            wp_clear_scheduled_hook( 'alttexter_weekly_report' );
            restore_current_blog();
        }
        return;
    }

    wp_clear_scheduled_hook( 'alttexter_generate_attachment_alt' );
    wp_clear_scheduled_hook( 'vaf_generate_attachment_alt' );
    wp_clear_scheduled_hook( 'alttexter_weekly_report' );
}

/**
 * One-time migration from vaf_* options to alttexter_*.
 */
function alttexter_maybe_migrate_options() {
    if ( get_option( AltTexter_Settings::OPTIONS_MIGRATED ) ) {
        return;
    }

    $map = array(
        'vaf_openai_api_key' => AltTexter_Settings::OPENAI_API_KEY,
        'vaf_auto_on_upload' => 'alttexter_auto_on_upload',
        'vaf_custom_prompt'  => 'alttexter_custom_prompt',
    );

    foreach ( $map as $old => $new ) {
        if ( false !== get_option( $new, false ) ) {
            delete_option( $old );
            continue;
        }
        $value = get_option( $old, null );
        if ( null === $value || false === $value ) {
            continue;
        }
        add_option( $new, $value, '', false );
        delete_option( $old );
    }

    delete_option( 'vaf_rate_count' );
    delete_option( 'vaf_rate_expires' );
    update_option( AltTexter_Settings::OPTIONS_MIGRATED, '1', false );
}

/**
 * Disclose off-site processing in the WordPress privacy guide.
 */
function alttexter_register_privacy_policy() {
    if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
        return;
    }

    $content = '<p>' . esc_html__( 'AltTexter sends the selected image and the generation prompt to the AltTexter API (api.aixplugins.com) to write the alt text, when alt text is generated. A site token that identifies this site is stored in the WordPress database on this site. Connecting without the Freemius opt-in also stores a local site secret used only to prove ownership to the AltTexter API. If you opt in to Freemius, Freemius receives the site address and the administrator contact details in order to manage licensing and updates.', 'alttexter' ) . '</p>';

    wp_add_privacy_policy_content( 'AltTexter', wp_kses_post( $content ) );
}
add_action( 'admin_init', 'alttexter_register_privacy_policy' );

require_once ALTTEXTER_PLUGIN_DIR . 'includes/class-alttexter-settings.php';
require_once ALTTEXTER_PLUGIN_DIR . 'includes/class-alttexter-usage.php';
require_once ALTTEXTER_PLUGIN_DIR . 'includes/class-alttexter-cloud.php';
require_once ALTTEXTER_PLUGIN_DIR . 'includes/class-alttexter-api.php';
require_once ALTTEXTER_PLUGIN_DIR . 'includes/class-alttexter-seo.php';
require_once ALTTEXTER_PLUGIN_DIR . 'includes/class-alttexter-hooks.php';
require_once ALTTEXTER_PLUGIN_DIR . 'includes/class-alttexter-admin.php';
require_once ALTTEXTER_PLUGIN_DIR . 'includes/class-alttexter-review.php';
require_once ALTTEXTER_PLUGIN_DIR . 'includes/class-alttexter-auto.php';
require_once ALTTEXTER_PLUGIN_DIR . 'includes/class-alttexter-bulk.php';
require_once ALTTEXTER_PLUGIN_DIR . 'includes/class-alttexter-audit.php';
require_once ALTTEXTER_PLUGIN_DIR . 'includes/class-alttexter-feedback.php';

/*
 * Pro features: only in the premium build. Freemius strips this block and includes/pro/
 * from the free build.
 *
 * All Freemius products on a site share ONE copy of the SDK (the newest one installed).
 * When that copy comes from another plugin's free build, its is__premium_only() method has
 * been stripped, so call it only when it exists and otherwise fall back to is_premium().
 * Always require the Pro folder to exist (CI free-build / Plugin Check strips it without
 * rewriting Freemius markers the way Freemius's own free generator does).
 */
$alttexter_pro_loader = ALTTEXTER_PLUGIN_DIR . 'includes/pro/loader.php';
if (
    file_exists( $alttexter_pro_loader )
    && (
        method_exists( alttexter_fs(), 'is__premium_only' )
            ? alttexter_fs()->is__premium_only()
            : alttexter_fs()->is_premium()
    )
) {
    require_once $alttexter_pro_loader;
}

/**
 * Whether the old standalone "AltTexter Pro" add-on (alttexter-premium/alttexter-premium.php) is loaded.
 *
 * @return bool
 */
function alttexter_legacy_addon_active() {
    return defined( 'ALTTEXTER_PRO_FILE' ) || function_exists( 'alttexter_pro_boot' );
}

/**
 * Unhook the old add-on before it boots: it needs classes this version no longer
 * ships in the core, and the premium build now contains the same features.
 */
function alttexter_disable_legacy_addon() {
    if ( ! alttexter_legacy_addon_active() ) {
        return;
    }
    remove_action( 'plugins_loaded', 'alttexter_pro_boot', 20 );
    remove_action( 'plugins_loaded', 'alttexter_pro_check_dependency', 20 );
    remove_action( 'alttexter_loaded', 'alttexter_pro_boot' );
    add_action( 'admin_notices', 'alttexter_legacy_addon_notice' );
    add_action( 'network_admin_notices', 'alttexter_legacy_addon_notice' );
}
add_action( 'plugins_loaded', 'alttexter_disable_legacy_addon', 4 );

/**
 * Tell admins the old add-on is no longer used.
 */
function alttexter_legacy_addon_notice() {
    if ( ! current_user_can( 'activate_plugins' ) ) {
        return;
    }
    $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
    if ( ! alttexter_is_own_screen() && ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'plugins-network' ), true ) ) ) {
        return;
    }
    $message = __( 'The separate "AltTexter Pro" add-on does not work with this version of AltTexter. Pro features now come in the AltTexter Pro plugin, which you can download from your AltTexter account. Please deactivate and delete the old add-on.', 'alttexter' );
    // Same shared-SDK guard as the Pro loader above.
    if (
        method_exists( alttexter_fs(), 'is__premium_only' )
            ? alttexter_fs()->is__premium_only()
            : ( alttexter_fs()->is_premium() && file_exists( ALTTEXTER_PLUGIN_DIR . 'includes/pro/loader.php' ) )
    ) {
        $message = __( 'AltTexter Pro features are now built into this plugin. Please deactivate and delete the old "AltTexter Pro" add-on.', 'alttexter' );
    }
    echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html( $message ) . '</p></div>';
}

/**
 * Boot runtime classes after WordPress has loaded.
 */
function alttexter_init_plugin() {
    alttexter_maybe_migrate_options();

    if ( class_exists( 'AltTexter_Hooks' ) ) {
        new AltTexter_Hooks();
    }
    if ( class_exists( 'AltTexter_Auto' ) ) {
        new AltTexter_Auto();
    }
    if ( class_exists( 'AltTexter_Review' ) ) {
        AltTexter_Review::init();
    }
    if ( class_exists( 'AltTexter_Feedback' ) ) {
        AltTexter_Feedback::init();
    }
    if ( is_admin() && class_exists( 'AltTexter_Admin' ) ) {
        new AltTexter_Admin();
    }
    if ( is_admin() && class_exists( 'AltTexter_Bulk' ) ) {
        new AltTexter_Bulk();
    }
    if ( is_admin() && class_exists( 'AltTexter_Audit' ) ) {
        new AltTexter_Audit();
    }

    /**
     * Fires once AltTexter's classes are loaded and its hooks are registered.
     *
     * Add-ons should boot from this action instead of checking for classes.
     */
    do_action( 'alttexter_loaded' );
}

add_action( 'plugins_loaded', 'alttexter_init_plugin' );

/**
 * Freemius returns the free plan with pricing set to null until a paid
 * price exists. The pricing app iterates that field and leaves the page blank.
 */
function alttexter_patch_freemius_pricing_script() {
    if ( ! wp_script_is( 'freemius-pricing', 'enqueued' ) ) {
        return;
    }

    $js = <<<'JS'
(function () {
    if (!window.fetch || window.fetch.alttexterPricingNormalized) {
        return;
    }
    var nativeFetch = window.fetch.bind(window);
    window.fetch = function (input, init) {
        var url = typeof input === 'string' ? input : (input && input.url) || '';
        var pending = nativeFetch(input, init);
        if (url.indexOf('fs_pricing_ajax_action') === -1) {
            return pending;
        }
        return pending.then(function (response) {
            return response.clone().json().then(function (body) {
                var plans = body && body.data && body.data.plans;
                if (Array.isArray(plans)) {
                    plans.forEach(function (plan) {
                        if (plan && !Array.isArray(plan.pricing)) {
                            plan.pricing = [];
                        }
                    });
                }
                var headers = new Headers(response.headers);
                headers.set('Content-Type', 'application/json');
                return new Response(JSON.stringify(body), {
                    status: response.status,
                    statusText: response.statusText,
                    headers: headers
                });
            }).catch(function () {
                return response;
            });
        });
    };
    window.fetch.alttexterPricingNormalized = true;
})();
JS;

    wp_add_inline_script( 'freemius-pricing', $js, 'before' );
}
add_action( 'admin_print_footer_scripts', 'alttexter_patch_freemius_pricing_script', 1 );
