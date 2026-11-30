<?php
/**
 * WordPress and AJAX hooks.
 *
 * @package AltTexter
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Connects upload, media-library, and AJAX events to the vision client.
 */
class AltTexter_Hooks {

    /**
     * Register hooks for single-image generation.
     */
    public function __construct() {
        add_action( 'added_post_meta', array( $this, 'clear_error_when_alt_changes' ), 10, 4 );
        add_action( 'updated_post_meta', array( $this, 'clear_error_when_alt_changes' ), 10, 4 );
        add_action( 'wp_ajax_alttexter_generate_single', array( $this, 'ajax_generate_single' ) );
        add_filter( 'media_row_actions', array( $this, 'add_row_action' ), 10, 2 );
        add_filter( 'wp_prepare_attachment_for_js', array( $this, 'expose_last_error' ), 10, 2 );
    }

    /**
     * Drop a stale generation error once alt text is saved by any path.
     *
     * @param int    $meta_id    Meta row ID.
     * @param int    $object_id  Post ID.
     * @param string $meta_key   Meta key.
     * @param mixed  $meta_value Meta value.
     */
    public function clear_error_when_alt_changes( $meta_id, $object_id, $meta_key, $meta_value ) {
        unset( $meta_id, $meta_value );
        if ( '_wp_attachment_image_alt' !== $meta_key ) {
            return;
        }
        delete_post_meta( (int) $object_id, '_alttexter_last_error' );
        delete_post_meta( (int) $object_id, '_vaf_last_error' );
    }

    /**
     * Generate alt text for one attachment from the media modal or list view.
     */
    public function ajax_generate_single() {
        check_ajax_referer( 'alttexter_nonce', 'security' );

        $attachment_id = isset( $_POST['attachment_id'] ) ? absint( wp_unslash( $_POST['attachment_id'] ) ) : 0;

        if ( ! $attachment_id || ! current_user_can( 'upload_files' ) || ! current_user_can( 'edit_post', $attachment_id ) ) {
            wp_send_json_error(
                array(
                    'message' => __( 'You are not allowed to edit this attachment.', 'alttexter' ),
                ),
                403
            );
        }

        $result = AltTexter_API::generate_alt_text( $attachment_id );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error(
                array(
                    'message' => $result->get_error_message(),
                ),
                500
            );
        }

        wp_send_json_success(
            array(
                'alt_text' => $result,
            )
        );
    }

    /**
     * Add a per-image action in the media library list view.
     *
     * @param array<string, string> $actions Row actions.
     * @param WP_Post               $post    Attachment.
     * @return array<string, string>
     */
    public function add_row_action( $actions, $post ) {
        if ( ! is_array( $actions ) || ! $post instanceof WP_Post || ! wp_attachment_is_image( $post ) ) {
            return $actions;
        }
        if ( ! current_user_can( 'edit_post', $post->ID ) ) {
            return $actions;
        }

        $actions['alttexter_generate'] = sprintf(
            '<button type="button" class="button-link alttexter-generate-row" data-id="%1$d" aria-label="%2$s">%3$s</button>',
            (int) $post->ID,
            esc_attr(
                sprintf(
                    /* translators: %s: attachment title */
                    __( 'Generate AI alt text for %s', 'alttexter' ),
                    get_the_title( $post )
                )
            ),
            esc_html__( 'Generate AI Alt Text', 'alttexter' )
        );

        return $actions;
    }

    /**
     * Surface the last generation error in the media modal model.
     *
     * @param array<string, mixed> $response   Attachment data for JavaScript.
     * @param WP_Post              $attachment Attachment post.
     * @return array<string, mixed>
     */
    public function expose_last_error( $response, $attachment ) {
        if ( ! is_array( $response ) || ! $attachment instanceof WP_Post ) {
            return $response;
        }

        if ( ! current_user_can( 'edit_post', $attachment->ID ) ) {
            return $response;
        }

        $error = get_post_meta( $attachment->ID, '_alttexter_last_error', true );
        if ( ! is_string( $error ) || '' === $error ) {
            $error = get_post_meta( $attachment->ID, '_vaf_last_error', true );
        }
        if ( is_string( $error ) && '' !== $error ) {
            $response['alttexterError'] = $error;
        }

        return $response;
    }

    /**
     * Queue an admin notice for the current user.
     *
     * @param string $message Notice text.
     * @param string $type    WordPress notice type.
     * @param int    $user_id User who should see the notice. Defaults to the current user.
     */
    public static function push_notice( $message, $type = 'error', $user_id = 0 ) {
        $user_id = $user_id ? (int) $user_id : get_current_user_id();
        if ( ! $user_id || ! is_string( $message ) || '' === trim( $message ) ) {
            return;
        }

        $type = in_array( $type, array( 'error', 'warning', 'success', 'info' ), true ) ? $type : 'error';
        $key = self::notice_key( $user_id );
        $notices = get_transient( $key );
        if ( ! is_array( $notices ) ) {
            $notices = array();
        }

        $notices[] = array(
            'type'    => $type,
            'message' => sanitize_text_field( $message ),
        );
        if ( count( $notices ) > 8 ) {
            $notices = array_slice( $notices, -8 );
        }

        set_transient( $key, $notices, 15 * MINUTE_IN_SECONDS );
    }

    /**
     * Fetch and clear queued notices for the current user.
     *
     * @return array<int, array{type: string, message: string}>
     */
    public static function pull_notices() {
        $user_id = get_current_user_id();
        if ( ! $user_id ) {
            return array();
        }

        $key = self::notice_key( $user_id );
        $notices = get_transient( $key );
        if ( ! is_array( $notices ) ) {
            return array();
        }

        delete_transient( $key );
        return $notices;
    }

    /**
     * @param int $user_id User ID.
     * @return string
     */
    private static function notice_key( $user_id ) {
        return 'alttexter_admin_notices_' . (int) $user_id;
    }
}
