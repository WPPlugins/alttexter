<?php
/**
 * Settings page and Media Library assets.
 *
 * @package AltTexter
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Settings under Settings → AltTexter, plus admin notices and scripts.
 */
class AltTexter_Admin {

    /**
     * Settings page hook suffix.
     *
     * @var string
     */
    private $page_hook = '';

    /**
     * Whether the media-modal script has already been queued this request.
     *
     * @var bool
     */
    private $modal_enqueued = false;

    /**
     * User meta set when the Media Library "connect" notice is dismissed.
     */
    const CONNECT_NOTICE_DISMISSED = 'alttexter_connect_notice_dismissed';

    /**
     * Register admin hooks.
     */
    public function __construct() {
        add_action( 'admin_menu', array( $this, 'register_menu' ) );
        add_action( 'admin_init', array( $this, 'register_settings' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
        add_action( 'wp_enqueue_media', array( $this, 'enqueue_modal_script' ) );
        add_action( 'admin_notices', array( $this, 'render_notices' ) );
        add_action( 'admin_post_alttexter_connect', array( $this, 'handle_connect' ) );
        add_action( 'admin_post_alttexter_disconnect', array( $this, 'handle_disconnect' ) );
        add_action( 'wp_ajax_alttexter_dismiss_connect_notice', array( $this, 'dismiss_connect_notice' ) );
        add_filter( 'plugin_action_links_' . plugin_basename( ALTTEXTER_PLUGIN_FILE ), array( $this, 'plugin_action_links' ) );
        add_filter( 'attachment_fields_to_edit', array( $this, 'add_attachment_field' ), 10, 2 );
    }

    /**
     * Settings → AltTexter.
     */
    public function register_menu() {
        $this->page_hook = (string) add_options_page(
            __( 'AltTexter', 'alttexter' ),
            __( 'AltTexter', 'alttexter' ),
            'manage_options',
            'alttexter',
            array( $this, 'render_page' )
        );
    }

    /**
     * Register options with the Settings API.
     */
    public function register_settings() {
        add_settings_section(
            'alttexter_main',
            __( 'Generation', 'alttexter' ),
            array( $this, 'render_section_intro' ),
            'alttexter'
        );

        do_action( 'alttexter_register_settings', $this );
    }

    /**
     * Settings page markup.
     */
    public function render_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        echo '<div class="wrap aix-admin alttexter-app alttexter-settings aix-product--alttexter">';
        echo '<h1>' . esc_html( get_admin_page_title() ) . '</h1>';
        echo '<p class="alttexter-app__lead">' . esc_html__( 'Connect to the hosted API and review recent activity. Generate one image at a time from the Media Library.', 'alttexter' ) . '</p>';
        $this->render_plan_notice();
        $this->render_connection_panel();

        // Extensions add fields through the alttexter_register_settings action.
        // With no fields registered, skip the empty form and Save button.
        if ( $this->has_registered_settings_fields() ) {
            echo '<form class="alttexter-settings-form" action="options.php" method="post">';
            settings_fields( 'alttexter_settings' );
            do_settings_sections( 'alttexter' );
            submit_button( __( 'Save settings', 'alttexter' ) );
            echo '</form>';
        }

        $this->render_recent_logs();
        echo '</div>';
    }

    /**
     * Whether AltTexter Pro (or another extension) registered editable settings.
     *
     * @return bool
     */
    private function has_registered_settings_fields() {
        global $wp_settings_fields;

        return ! empty( $wp_settings_fields['alttexter'] );
    }

    /**
     * Short introduction above the fields.
     */
    public function render_section_intro() {
        echo '<p>';
        esc_html_e( 'Writes a short accessibility description onto images in the Media Library. The image and prompt are sent to the AltTexter API, which generates the description. Generate one image at a time from the attachment sidebar.', 'alttexter' );
        echo '</p>';
    }

    /**
     * Load styles on plugin screens, and the generator on the media library and editors.
     *
     * The media modal on other screens is covered by the wp_enqueue_media action.
     *
     * @param string $hook Current admin page hook.
     */
    public function enqueue_assets( $hook ) {
        $load_generator = in_array( $hook, array( 'upload.php', 'post.php', 'post-new.php', 'site-editor.php', 'widgets.php' ), true );
        $load_settings = in_array(
            $hook,
            (array) apply_filters( 'alttexter_admin_style_hooks', array( 'settings_page_alttexter' ) ),
            true
        );

        if ( ! $load_generator && ! $load_settings ) {
            return;
        }

        $this->enqueue_style();

        if ( ! $load_generator ) {
            return;
        }

        wp_enqueue_media();
        $this->enqueue_modal_script();

        if ( 'upload.php' === $hook && current_user_can( 'manage_options' ) && ! AltTexter_Cloud::is_connected() ) {
            // Keep the "connect" notice closed once the user dismisses it.
            wp_add_inline_script(
                'alttexter-media-modal',
                sprintf(
                    'jQuery(function($){$(document).on("click",".alttexter-connect-notice .notice-dismiss",function(){$.post(%1$s,{action:"alttexter_dismiss_connect_notice",security:%2$s});});});',
                    wp_json_encode( admin_url( 'admin-ajax.php' ) ),
                    wp_json_encode( wp_create_nonce( 'alttexter_dismiss_connect_notice' ) )
                )
            );
        }
    }

    /**
     * Queue the media-modal script once per request.
     */
    public function enqueue_modal_script() {
        if ( $this->modal_enqueued || ! current_user_can( 'upload_files' ) ) {
            return;
        }
        $this->modal_enqueued = true;

        $this->enqueue_style();
        wp_enqueue_script(
            'alttexter-media-modal',
            ALTTEXTER_PLUGIN_URL . 'assets/js/alttexter-media-modal.js',
            array( 'jquery', 'media-views' ),
            ALTTEXTER_VERSION,
            true
        );
        wp_localize_script(
            'alttexter-media-modal',
            'alttexterMedia',
            array(
                'ajaxUrl' => admin_url( 'admin-ajax.php' ),
                'nonce'   => wp_create_nonce( 'alttexter_nonce' ),
                'i18n'    => array(
                    'button'     => __( 'Generate AI Alt Text', 'alttexter' ),
                    'generating' => __( 'Generating alt text…', 'alttexter' ),
                    'error'      => __( 'Could not generate alt text.', 'alttexter' ),
                ),
            )
        );
    }

    /**
     * Shared admin stylesheet.
     */
    private function enqueue_style() {
        wp_enqueue_style(
            'aix-tokens',
            ALTTEXTER_PLUGIN_URL . 'assets/css/aix-tokens.css',
            array(),
            ALTTEXTER_VERSION
        );
        wp_enqueue_style(
            'aix-components',
            ALTTEXTER_PLUGIN_URL . 'assets/css/aix-components.css',
            array( 'aix-tokens' ),
            ALTTEXTER_VERSION
        );
        wp_enqueue_style(
            'alttexter-admin',
            ALTTEXTER_PLUGIN_URL . 'assets/css/alttexter-admin.css',
            array( 'aix-tokens', 'aix-components' ),
            ALTTEXTER_VERSION
        );
    }

    /**
     * Show queued API failures and a missing-key warning.
     */
    public function render_notices() {
        if ( ! current_user_can( 'upload_files' ) && ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $screen    = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        $screen_id = ( $screen && isset( $screen->id ) ) ? (string) $screen->id : '';

        // Only on the Media Library, attachment and editor screens, and AltTexter's own pages.
        if ( ! in_array( $screen_id, array( 'upload', 'attachment', 'settings_page_alttexter' ), true ) && ! alttexter_is_own_screen() ) {
            return;
        }

        if ( current_user_can( 'upload_files' ) ) {
            foreach ( AltTexter_Hooks::pull_notices() as $notice ) {
                if ( ! is_array( $notice ) || empty( $notice['message'] ) ) {
                    continue;
                }
                $this->render_notice(
                    isset( $notice['type'] ) ? (string) $notice['type'] : 'error',
                    (string) $notice['message']
                );
            }
        }

        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        if (
            'upload' === $screen_id
            && ! AltTexter_Cloud::is_connected()
            && ! get_user_meta( get_current_user_id(), self::CONNECT_NOTICE_DISMISSED, true )
        ) {
            printf(
                '<div class="notice notice-warning is-dismissible alttexter-connect-notice" aria-live="polite"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
                esc_html( self::not_connected_message() ),
                esc_url( admin_url( 'options-general.php?page=alttexter' ) ),
                esc_html__( 'Open settings', 'alttexter' )
            );
        }
    }

    /**
     * Remember that this user closed the Media Library "connect" notice.
     */
    public function dismiss_connect_notice() {
        check_ajax_referer( 'alttexter_dismiss_connect_notice', 'security' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( null, 403 );
        }
        update_user_meta( get_current_user_id(), self::CONNECT_NOTICE_DISMISSED, '1' );
        wp_send_json_success();
    }

    /**
     * Freemius opt-in URL when the site skipped the opt-in, otherwise ''.
     *
     * @return string
     */
    public static function freemius_optin_url() {
        if ( ! function_exists( 'alttexter_fs' ) ) {
            return '';
        }
        $fs = alttexter_fs();
        if ( ! is_object( $fs ) || ! method_exists( $fs, 'is_registered' ) || $fs->is_registered() ) {
            return '';
        }
        if ( method_exists( $fs, 'is_anonymous' ) && $fs->is_anonymous() && method_exists( $fs, 'get_reconnect_url' ) ) {
            return (string) $fs->get_reconnect_url();
        }
        return method_exists( $fs, 'get_activation_url' ) ? (string) $fs->get_activation_url() : '';
    }

    /**
     * Message shown wherever generation needs a hosted connection.
     *
     * @return string
     */
    public static function not_connected_message() {
        return __( 'Connect AltTexter to generate alt text.', 'alttexter' );
    }

    /**
     * Settings link on the Plugins screen.
     *
     * @param array<int, string> $links Existing action links.
     * @return array<int, string>
     */
    public function plugin_action_links( $links ) {
        if ( ! is_array( $links ) ) {
            $links = array();
        }
        $url = admin_url( 'options-general.php?page=alttexter' );
        array_unshift(
            $links,
            '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'alttexter' ) . '</a>'
        );
        return $links;
    }

    /**
     * Button on the attachment edit screen, next to the other attachment fields.
     *
     * @param array<string, array<string, mixed>> $fields Attachment fields.
     * @param WP_Post                             $post   Attachment.
     * @return array<string, array<string, mixed>>
     */
    public function add_attachment_field( $fields, $post ) {
        if ( ! is_array( $fields ) || ! $post instanceof WP_Post || ! wp_attachment_is_image( $post ) ) {
            return $fields;
        }
        if ( ! current_user_can( 'edit_post', $post->ID ) ) {
            return $fields;
        }

        $fields['alttexter_generate'] = array(
            'label'         => __( 'AI Alt Text', 'alttexter' ),
            'input'         => 'html',
            'html'          => sprintf(
                '<div class="alttexter-generate-wrap"><button type="button" class="button button-secondary alttexter-edit-generate" data-attachment-id="%1$d">%2$s</button><p class="alttexter-status" aria-live="polite"></p></div>',
                (int) $post->ID,
                esc_html__( 'Generate AI Alt Text', 'alttexter' )
            ),
            'show_in_edit'  => true,
            'show_in_modal' => false,
        );

        return $fields;
    }

    /**
     * @param string $type    Notice type.
     * @param string $message Plain-text message.
     */
    private function render_notice( $type, $message ) {
        $allowed = array( 'error', 'warning', 'success', 'info' );
        if ( ! in_array( $type, $allowed, true ) ) {
            $type = 'info';
        }

        printf(
            '<div class="notice notice-%1$s is-dismissible" aria-live="polite"><p>%2$s</p></div>',
            esc_attr( $type ),
            esc_html( $message )
        );
    }

    /**
     * Upgrade banner on the plugin's own settings page.
     *
     * Extensions can hide it with the alttexter_show_upgrade_notice filter.
     */
    private function render_plan_notice() {
        if ( ! apply_filters( 'alttexter_show_upgrade_notice', true ) ) {
            return;
        }
        $upgrade_url = self::upgrade_url();
        if ( '' === $upgrade_url ) {
            return;
        }

        echo '<div class="alttexter-card alttexter-plan-card"><p>';
        esc_html_e( 'Need more monthly credits? Paid plans raise the AltTexter API allowance and include AltTexter Pro (auto-generate on upload, bulk generation, custom prompts, and agency tools).', 'alttexter' );
        echo ' <a href="' . esc_url( $upgrade_url ) . '">' . esc_html__( 'See plans', 'alttexter' ) . '</a>';
        echo '</p></div>';
    }

    /**
     * Freemius pricing page URL, or empty string.
     *
     * @return string
     */
    public static function upgrade_url() {
        $url = '';
        if ( function_exists( 'alttexter_fs' ) ) {
            $fs = alttexter_fs();
            if ( is_object( $fs ) && method_exists( $fs, 'get_upgrade_url' ) ) {
                $url = $fs->get_upgrade_url();
            }
        }

        /**
         * Filters the upgrade link shown on the settings page. Return '' to hide it.
         *
         * @param string $url Upgrade URL.
         */
        $url = apply_filters( 'alttexter_upgrade_url', is_string( $url ) ? $url : '' );
        return is_string( $url ) ? $url : '';
    }

    /**
     * Connect this site to the hosted AltTexter API.
     */
    public function handle_connect() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Not allowed.', 'alttexter' ), '', array( 'response' => 403 ) );
        }
        check_admin_referer( 'alttexter_connect' );

        $payload = AltTexter_Cloud::freemius_connect_payload();
        $result  = is_wp_error( $payload ) ? $payload : AltTexter_Cloud::connect( $payload );

        if ( is_wp_error( $result ) ) {
            $this->flash_result( 'error', $result->get_error_message() );
        } else {
            $this->flash_result( 'success', __( 'AltTexter is connected.', 'alttexter' ) );
        }
        $this->redirect_to_settings();
    }

    /**
     * Disconnect this site: revoke the token and clear it locally.
     */
    public function handle_disconnect() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Not allowed.', 'alttexter' ), '', array( 'response' => 403 ) );
        }
        check_admin_referer( 'alttexter_disconnect' );

        $result = AltTexter_Cloud::disconnect();
        if ( is_wp_error( $result ) ) {
            $this->flash_result( 'error', $result->get_error_message() );
        } else {
            $this->flash_result( 'success', __( 'AltTexter is disconnected.', 'alttexter' ) );
        }
        $this->redirect_to_settings();
    }

    /**
     * Queue a one-shot result notice for the current user.
     *
     * @param string $type    success|error.
     * @param string $message Plain-text message.
     */
    private function flash_result( $type, $message ) {
        set_transient(
            'alttexter_connect_result_' . get_current_user_id(),
            array( 'type' => $type, 'message' => $message ),
            60
        );
    }

    /**
     * Back to Settings → AltTexter.
     */
    private function redirect_to_settings() {
        wp_safe_redirect( admin_url( 'options-general.php?page=alttexter' ) );
        exit;
    }

    /**
     * Connection status, credits, and Connect / Disconnect buttons.
     */
    private function render_connection_panel() {
        $key    = 'alttexter_connect_result_' . get_current_user_id();
        $result = get_transient( $key );
        if ( is_array( $result ) && ! empty( $result['message'] ) ) {
            delete_transient( $key );
            $this->render_notice( isset( $result['type'] ) ? (string) $result['type'] : 'info', (string) $result['message'] );
        }

        echo '<div class="alttexter-card alttexter-connection-card">';
        echo '<h2 class="alttexter-card__title">' . esc_html__( 'Connection', 'alttexter' ) . '</h2>';

        if ( ! AltTexter_Cloud::is_connected() ) {
            echo '<span class="alttexter-pill alttexter-pill--disconnected">' . esc_html__( 'Not connected', 'alttexter' ) . '</span>';
            echo '<p>' . esc_html( self::not_connected_message() ) . '</p>';
            $optin_url = self::freemius_optin_url();
            if ( '' !== $optin_url ) {
                echo '<p>' . esc_html__( 'The AltTexter API verifies sites through Freemius, and this site has not opted in. Opting in shares your name, email address, and basic site info with Freemius. Nothing is sent until you choose to.', 'alttexter' ) . '</p>';
                echo '<p><a class="button button-primary" href="' . esc_url( $optin_url ) . '">' . esc_html__( 'Opt in and continue', 'alttexter' ) . '</a></p>';
            } else {
                $this->render_action_form( 'alttexter_connect', __( 'Connect AltTexter', 'alttexter' ), 'primary' );
            }
            echo '</div>';
            return;
        }

        $credits = AltTexter_Cloud::usage();
        if ( is_wp_error( $credits ) && in_array( $credits->get_error_code(), array( 'unauthorized', 'not_connected' ), true ) ) {
            echo '<span class="alttexter-pill alttexter-pill--disconnected">' . esc_html__( 'Reconnect needed', 'alttexter' ) . '</span>';
            echo '<p class="alttexter-credit-label">' . esc_html( $credits->get_error_message() ) . '</p>';
            $this->render_action_form( 'alttexter_connect', __( 'Reconnect', 'alttexter' ), 'primary' );
            $this->render_action_form( 'alttexter_disconnect', __( 'Clear local token', 'alttexter' ), 'secondary' );
            echo '</div>';
            return;
        }

        echo '<span class="alttexter-pill alttexter-pill--connected">' . esc_html__( 'Connected', 'alttexter' ) . '</span>';
        $this->render_credits( $credits );
        $this->render_action_form( 'alttexter_disconnect', __( 'Disconnect', 'alttexter' ), 'secondary' );
        echo '</div>';
    }

    /**
     * Credits remaining this month, from the hosted API.
     *
     * @param array|WP_Error|null $credits Prefetched usage snapshot, or null to fetch.
     */
    private function render_credits( $credits = null ) {
        if ( null === $credits ) {
            $credits = AltTexter_Cloud::usage();
        }
        if ( is_wp_error( $credits ) ) {
            echo '<p class="alttexter-credit-label alttexter-usage alttexter-credit-label--warn">';
            echo esc_html( sprintf(
                /* translators: %s: error message */
                __( 'Could not load credits: %s', 'alttexter' ),
                $credits->get_error_message()
            ) );
            echo '</p>';
            return;
        }

        if ( isset( $credits['limit'] ) && is_numeric( $credits['limit'] ) && (int) $credits['limit'] > 0 ) {
            $used  = isset( $credits['used'] ) ? (int) $credits['used'] : 0;
            $limit = (int) $credits['limit'];
            /**
             * Filters whether to show only the used count instead of a used/limit meter.
             *
             * @param bool $hide  Default false.
             * @param int  $used  Credits used this month.
             * @param int  $limit Monthly credit limit reported by the API.
             */
            if ( apply_filters( 'alttexter_hide_credit_meter', false, $used, $limit ) ) {
                printf(
                    '<p class="alttexter-credit-label alttexter-usage">%s</p>',
                    esc_html(
                        sprintf(
                            /* translators: %d: credits used this month */
                            __( 'Credits this month: %d used.', 'alttexter' ),
                            $used
                        )
                    )
                );
                /**
                 * Fires after the used-credits label when the meter is hidden.
                 *
                 * @param int $used  Credits used this month.
                 * @param int $limit Monthly credit limit reported by the API.
                 */
                do_action( 'alttexter_after_credit_label', $used, $limit );
                return;
            }

            printf(
                '<p class="alttexter-credit-label alttexter-usage">%s</p>',
                esc_html(
                    sprintf(
                        /* translators: 1: credits used, 2: monthly credits */
                        __( 'Credits this month: %1$d / %2$d used.', 'alttexter' ),
                        $used,
                        $limit
                    )
                )
            );
            printf(
                '<meter class="alttexter-credit-meter" min="0" max="%1$d" low="%2$d" high="%3$d" optimum="0" value="%4$d" aria-label="%5$s"></meter>',
                absint( $limit ),
                absint( floor( $limit * 0.5 ) ),
                absint( floor( $limit * 0.85 ) ),
                absint( min( $used, $limit ) ),
                esc_attr__( 'Monthly credit usage', 'alttexter' )
            );
            return;
        }

        echo '<span class="alttexter-pill alttexter-pill--unlimited">' . esc_html__( 'Unlimited credits this month', 'alttexter' ) . '</span>';
    }

    /**
     * One admin-post button form.
     *
     * @param string $action Action / nonce name.
     * @param string $label  Button label.
     * @param string $type   Button class: primary|secondary.
     */
    private function render_action_form( $action, $label, $type ) {
        echo '<form action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" method="post">';
        echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" />';
        wp_nonce_field( $action );
        submit_button( $label, $type, 'submit', false );
        echo '</form>';
    }

    /**
     * Last 10 successful generations.
     */
    private function render_recent_logs() {
        if ( ! class_exists( 'AltTexter_Usage' ) ) {
            return;
        }

        $logs = AltTexter_Usage::recent_logs();
        echo '<div class="alttexter-card alttexter-recent-card">';
        echo '<h2 class="alttexter-card__title">' . esc_html__( 'Recent alt text', 'alttexter' ) . '</h2>';
        if ( ! $logs ) {
            echo '<p>' . esc_html__( 'No generations logged yet.', 'alttexter' ) . '</p>';
            echo '</div>';
            return;
        }

        echo '<table class="widefat striped"><thead><tr>';
        echo '<th>' . esc_html__( 'Attachment', 'alttexter' ) . '</th>';
        echo '<th>' . esc_html__( 'Alt text', 'alttexter' ) . '</th>';
        echo '<th>' . esc_html__( 'When', 'alttexter' ) . '</th>';
        echo '</tr></thead><tbody>';
        foreach ( $logs as $row ) {
            $id = (int) $row['attachment_id'];
            $when = ! empty( $row['time'] ) ? date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $row['time'] ) : '—';
            echo '<tr>';
            echo '<td>' . ( $id > 0 ? '#' . esc_html( (string) $id ) : '—' ) . '</td>';
            echo '<td>' . esc_html( $row['alt_text'] ) . '</td>';
            echo '<td>' . esc_html( $when ) . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
    }

}
