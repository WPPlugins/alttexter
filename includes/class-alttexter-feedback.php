<?php
/**
 * Optional WordPress.org review request after successful generations.
 *
 * @package AltTexter
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Shows a dismissible admin notice asking for a WordPress.org review.
 */
class AltTexter_Feedback {

    /** Successful generations before the prompt appears. */
    public const THRESHOLD = 5;

    /** WordPress.org reviews URL for this plugin. */
    public const REVIEW_URL = 'https://wordpress.org/support/plugin/alttexter/reviews/?rate=5#new-post';

    /**
     * Register hooks.
     */
    public static function init() {
        add_action( 'alttexter_generation_logged', array( __CLASS__, 'maybe_arm_prompt' ), 10, 2 );
        add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
        add_action( 'wp_ajax_alttexter_dismiss_wporg_review', array( __CLASS__, 'ajax_dismiss' ) );
    }

    /**
     * After enough successful generations, mark the prompt as eligible.
     *
     * @param int    $attachment_id Attachment ID.
     * @param string $alt_text      Saved alt text.
     */
    public static function maybe_arm_prompt( $attachment_id, $alt_text ) {
        unset( $attachment_id, $alt_text );

        if ( get_option( AltTexter_Settings::WPORG_REVIEW_DISMISSED, '' ) ) {
            return;
        }

        $logs = AltTexter_Usage::recent_logs();
        if ( count( $logs ) < self::THRESHOLD ) {
            return;
        }

        if ( false === get_option( 'alttexter_wporg_review_pending', false ) ) {
            add_option( 'alttexter_wporg_review_pending', '1', '', false );
        } else {
            update_option( 'alttexter_wporg_review_pending', '1', false );
        }
    }

    /**
     * Whether the review notice should show on this screen.
     *
     * @return bool
     */
    private static function should_show() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return false;
        }
        if ( get_option( AltTexter_Settings::WPORG_REVIEW_DISMISSED, '' ) ) {
            return false;
        }
        if ( ! AltTexter_Settings::is_truthy( get_option( 'alttexter_wporg_review_pending', '0' ) ) ) {
            return false;
        }
        if ( function_exists( 'alttexter_is_own_screen' ) && alttexter_is_own_screen() ) {
            return true;
        }
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        $id     = ( $screen && isset( $screen->id ) ) ? (string) $screen->id : '';
        return in_array( $id, array( 'upload', 'attachment', 'media_page_alttexter-bulk', 'media_page_alttexter-audit' ), true );
    }

    /**
     * Admin notice on AltTexter / Media screens.
     */
    public static function render_notice() {
        if ( ! self::should_show() ) {
            return;
        }

        $dismiss_url = wp_nonce_url(
            admin_url( 'admin-ajax.php?action=alttexter_dismiss_wporg_review' ),
            'alttexter_dismiss_wporg_review'
        );

        echo '<div class="notice notice-info is-dismissible alttexter-wporg-review-notice"><p>';
        echo esc_html__( 'Enjoying AltTexter? A short review on WordPress.org helps other site owners find it.', 'alttexter' );
        echo ' <a href="' . esc_url( self::REVIEW_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Leave a review', 'alttexter' ) . '</a>';
        echo ' · <a class="alttexter-wporg-review-dismiss" href="' . esc_url( $dismiss_url ) . '">' . esc_html__( 'Dismiss', 'alttexter' ) . '</a>';
        echo '</p></div>';

        add_action(
            'admin_print_footer_scripts',
            static function () use ( $dismiss_url ) {
                echo '<script>';
                echo 'document.addEventListener("click",function(e){';
                echo 'var t=e.target;';
                echo 'if(!t||!t.closest){return;}';
                echo 'var n=t.closest(".alttexter-wporg-review-notice");';
                echo 'if(!n){return;}';
                echo 'if(t.classList.contains("notice-dismiss")||t.closest(".notice-dismiss")){';
                echo 'fetch(' . wp_json_encode( $dismiss_url ) . ',{credentials:"same-origin"});';
                echo '}';
                echo '});';
                echo '</script>';
            }
        );
    }

    /**
     * Persist dismissal.
     */
    public static function ajax_dismiss() {
        check_ajax_referer( 'alttexter_dismiss_wporg_review' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( '', '', array( 'response' => 403 ) );
        }
        update_option( AltTexter_Settings::WPORG_REVIEW_DISMISSED, '1', false );
        delete_option( 'alttexter_wporg_review_pending' );
        if ( defined( 'DOING_AJAX' ) && DOING_AJAX ) {
            wp_send_json_success();
        }
        $ref = function_exists( 'wp_get_referer' ) ? wp_get_referer() : false;
        wp_safe_redirect( $ref ? $ref : admin_url( 'options-general.php?page=alttexter' ) );
        exit;
    }
}
