<?php
/**
 * Suggested-alt-text review queue (bulk screen).
 *
 * @package AltTexter
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Stores API output as a pending suggestion until a reviewer approves it.
 */
class AltTexter_Review {

    /** Post meta key for pending review suggestions. */
    public const SUGGESTED_META = '_alttexter_suggested_alt';

    /**
     * Hook into the free plugin.
     */
    public static function init() {
        add_action( 'alttexter_alt_text_saved', array( __CLASS__, 'clear_suggestion' ) );
    }

    /**
     * A directly generated alt text supersedes any pending suggestion.
     *
     * @param int $attachment_id Attachment ID.
     */
    public static function clear_suggestion( $attachment_id ) {
        delete_post_meta( (int) $attachment_id, self::SUGGESTED_META );
    }

    /**
     * Generate alt text and store it as a pending suggestion.
     *
     * @param int $attachment_id Attachment post ID.
     * @param int $timeout       HTTP timeout in seconds.
     * @return string|WP_Error Suggestion text, or an error.
     */
    public static function suggest_alt_text( $attachment_id, $timeout = 30 ) {
        $alt_text = AltTexter_API::request_alt_text( $attachment_id, $timeout );
        if ( is_wp_error( $alt_text ) ) {
            return $alt_text;
        }

        update_post_meta( $attachment_id, self::SUGGESTED_META, $alt_text );
        delete_post_meta( $attachment_id, '_alttexter_last_error' );

        return $alt_text;
    }

    /**
     * Publish a reviewed suggestion (or edited text) as the attachment alt text.
     *
     * @param int    $attachment_id Attachment post ID.
     * @param string $text          Alt text from the reviewer.
     * @return string|WP_Error
     */
    public static function approve_suggestion( $attachment_id, $text ) {
        $attachment_id = (int) $attachment_id;
        if ( $attachment_id <= 0 ) {
            return new WP_Error( 'invalid_attachment', __( 'Invalid attachment.', 'alttexter' ) );
        }

        $text = is_string( $text ) ? trim( sanitize_text_field( $text ) ) : '';
        if ( '' === $text ) {
            return new WP_Error( 'empty_alt', __( 'Alt text cannot be empty.', 'alttexter' ) );
        }

        update_post_meta( $attachment_id, '_wp_attachment_image_alt', $text );
        delete_post_meta( $attachment_id, self::SUGGESTED_META );
        delete_post_meta( $attachment_id, '_alttexter_last_error' );
        AltTexter_Usage::log_success( $attachment_id, $text );

        return $text;
    }

    /**
     * Drop a pending suggestion without changing published alt text.
     *
     * @param int $attachment_id Attachment post ID.
     * @return true|WP_Error
     */
    public static function discard_suggestion( $attachment_id ) {
        $attachment_id = (int) $attachment_id;
        if ( $attachment_id <= 0 ) {
            return new WP_Error( 'invalid_attachment', __( 'Invalid attachment.', 'alttexter' ) );
        }

        delete_post_meta( $attachment_id, self::SUGGESTED_META );

        return true;
    }
}
