<?php
/**
 * Alt text generation via the hosted AltTexter API.
 *
 * @package AltTexter
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Prepares the image and prompt locally, then calls AltTexter_Cloud::generate().
 */
class AltTexter_API {

    /**
     * Default accessibility prompt.
     */
    public const DEFAULT_PROMPT = 'Write a concise, SEO-friendly alt text (maximum 12 words) describing this image for accessibility. Do not include filler phrases like image of or photo of.';

    /**
     * MIME types the vision model accepts from this plugin.
     *
     * @var string[]
     */
    private const ALLOWED_MIME_TYPES = array(
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
    );

    /**
     * Generate alt text for an attachment and store it in the media library.
     *
     * @param int $attachment_id Attachment post ID.
     * @param int $timeout       HTTP timeout in seconds.
     * @return string|WP_Error Generated alt text, or an error.
     */
    public static function generate_alt_text( $attachment_id, $timeout = 30 ) {
        $alt_text = self::request_alt_text( $attachment_id, $timeout );
        if ( is_wp_error( $alt_text ) ) {
            return $alt_text;
        }

        update_post_meta( $attachment_id, '_wp_attachment_image_alt', $alt_text );
        delete_post_meta( $attachment_id, '_alttexter_last_error' );
        AltTexter_Usage::log_success( $attachment_id, $alt_text );

        /**
         * Fires after generated alt text is saved to an attachment.
         *
         * @param int    $attachment_id Attachment ID.
         * @param string $alt_text      Saved alt text.
         */
        do_action( 'alttexter_alt_text_saved', (int) $attachment_id, $alt_text );

        return $alt_text;
    }

    /**
     * Call the hosted API and return normalized alt text without saving it.
     *
     * Public so extensions can store the result elsewhere (for example a review queue).
     *
     * @param int $attachment_id Attachment post ID.
     * @param int $timeout       HTTP timeout in seconds.
     * @return string|WP_Error
     */
    public static function request_alt_text( $attachment_id, $timeout = 30 ) {
        $attachment_id = (int) $attachment_id;
        if ( $attachment_id <= 0 ) {
            return new WP_Error( 'invalid_attachment', __( 'Invalid attachment.', 'alttexter' ) );
        }

        if ( ! wp_attachment_is_image( $attachment_id ) ) {
            return self::fail( $attachment_id, 'not_image', __( 'Attachment is not a supported image.', 'alttexter' ) );
        }

        if ( ! AltTexter_Cloud::is_connected() ) {
            return self::fail(
                $attachment_id,
                'not_connected',
                class_exists( 'AltTexter_Admin' ) ? AltTexter_Admin::not_connected_message() : __( 'Connect AltTexter to generate alt text.', 'alttexter' ),
                '',
                false
            );
        }

        $file_path = self::resolve_image_file( $attachment_id );
        if ( is_wp_error( $file_path ) ) {
            return self::fail( $attachment_id, $file_path->get_error_code(), $file_path->get_error_message() );
        }

        $mime_type = self::detect_mime_type( $file_path );
        if ( ! in_array( $mime_type, self::ALLOWED_MIME_TYPES, true ) ) {
            return self::fail( $attachment_id, 'unsupported_type', __( 'Only JPEG, PNG, GIF, and WebP images can be described.', 'alttexter' ) );
        }

        $image_data = file_get_contents( $file_path );
        if ( ! is_string( $image_data ) || '' === $image_data ) {
            return self::fail( $attachment_id, 'file_unreadable', __( 'The image file could not be read.', 'alttexter' ) );
        }

        list( $prompt, $using_default ) = self::resolve_prompt( $attachment_id );

        $prompt_payload = array(
            'text'          => $prompt,
            'using_default' => (bool) $using_default,
        );

        if ( class_exists( 'AltTexter_Seo' ) ) {
            $keyphrase = AltTexter_Seo::get_focus_keyphrase( $attachment_id );
            if ( '' !== $keyphrase ) {
                $prompt_payload['focus_keyphrase'] = $keyphrase;
            }
        }

        $body = array(
            'image'  => array(
                'mime'        => $mime_type,
                'data_base64' => base64_encode( $image_data ),
                'filename'    => sanitize_file_name( basename( $file_path ) ),
            ),
            'prompt' => $prompt_payload,
            'meta'   => array(
                'plugin_version' => defined( 'ALTTEXTER_VERSION' ) ? ALTTEXTER_VERSION : '1',
                /** This filter is documented in includes/class-alttexter-cloud.php */
                'plan_hint'      => (string) apply_filters( 'alttexter_plan_hint', 'free' ),
            ),
        );

        $timeout = (int) $timeout;
        if ( $timeout < 5 ) {
            $timeout = 5;
        } elseif ( $timeout > 30 ) {
            $timeout = 30;
        }

        $lock_key = 'alttexter_lock_' . $attachment_id;
        $owns_lock = self::acquire_lock( $lock_key );
        if ( ! $owns_lock ) {
            return self::fail(
                $attachment_id,
                'in_progress',
                __( 'Alt text is already being generated for this image.', 'alttexter' ),
                '',
                false
            );
        }

        try {
            // The hosted API is the quota authority and charges on success.
            $result = AltTexter_Cloud::generate( $body, $timeout );
            if ( is_wp_error( $result ) ) {
                return self::fail_from_cloud( $attachment_id, $result );
            }

            // Mirror charged credits before prepare_alt_text so a prepare failure still updates usage.
            AltTexter_Usage::sync_from_credits( $result['credits'] );

            $alt_text = self::prepare_alt_text( $result['alt_text'], $using_default );
            if ( is_wp_error( $alt_text ) ) {
                return self::fail( $attachment_id, $alt_text->get_error_code(), $alt_text->get_error_message() );
            }

            return $alt_text;
        } finally {
            delete_option( $lock_key );
        }
    }

    /**
     * Turn a hosted API error into a user-facing failure.
     *
     * @param int      $attachment_id Attachment post ID.
     * @param WP_Error $error         Error from AltTexter_Cloud.
     * @return WP_Error
     */
    private static function fail_from_cloud( $attachment_id, $error ) {
        $code   = $error->get_error_code();
        $detail = $error->get_error_message();

        switch ( $code ) {
            case 'quota_exceeded':
                return self::fail(
                    $attachment_id,
                    'quota_exceeded',
                    __( 'This site has used all of its AltTexter credits for this month. Upgrade or wait until next month.', 'alttexter' ),
                    '',
                    false
                );
            case 'rate_limited':
                return self::fail( $attachment_id, 'rate_limited', $detail, '', false );
            case 'not_connected':
            case 'unauthorized':
                return self::fail(
                    $attachment_id,
                    $code,
                    __( 'This site is not connected to AltTexter, or its connection was revoked. Reconnect in AltTexter settings.', 'alttexter' ),
                    $detail,
                    false
                );
            case 'license_inactive':
            case 'unsupported_type':
            case 'image_too_large':
                return self::fail( $attachment_id, $code, $detail, '', false );
            case 'timeout':
            case 'network_error':
            case 'upstream_error':
            case 'http_error':
                return self::fail(
                    $attachment_id,
                    'api_error',
                    __( 'The image service could not be reached. Try again in a moment.', 'alttexter' ),
                    $code . ': ' . $detail
                );
            default:
                return self::fail( $attachment_id, 'api_error', $detail, $code );
        }
    }

    /**
     * Choose the prompt: the built-in default unless the alttexter_resolve_prompt filter supplies one.
     *
     * @param int $attachment_id Optional attachment passed to the filter.
     * @return array{0: string, 1: bool} Prompt text and whether the default is in use.
     */
    public static function resolve_prompt( $attachment_id = 0 ) {
        $resolved = apply_filters( 'alttexter_resolve_prompt', null, (int) $attachment_id );
        if (
            is_array( $resolved )
            && isset( $resolved[0], $resolved[1] )
            && is_string( $resolved[0] )
            && '' !== trim( $resolved[0] )
            && is_bool( $resolved[1] )
        ) {
            return array( $resolved[0], $resolved[1] );
        }

        return array( self::DEFAULT_PROMPT, true );
    }

    /**
     * Normalize model output into alt text that can be stored.
     *
     * The default prompt is capped at 12 words. A filtered prompt is not,
     * beyond a hard length cap that keeps the media field usable.
     *
     * @param mixed $text        Raw model content.
     * @param bool  $limit_words Whether to enforce the default 12-word limit.
     * @return string|WP_Error
     */
    public static function prepare_alt_text( $text, $limit_words = false ) {
        if ( ! is_string( $text ) ) {
            return new WP_Error( 'empty_alt', __( 'The model returned an empty description.', 'alttexter' ) );
        }

        $text = trim( $text, " \t\n\r\0\x0B\"'`“”‘’" );
        $collapsed = preg_replace( '/\s+/u', ' ', $text );
        if ( is_string( $collapsed ) ) {
            $text = $collapsed;
        }

        if ( $limit_words ) {
            $without_label = preg_replace( '/^(alt text|image description)\s*:\s*/iu', '', $text );
            if ( is_string( $without_label ) ) {
                $text = $without_label;
            }
            $without_filler = preg_replace( '/^(an? )?(image|photo|picture|photograph) of\s+/iu', '', $text );
            if ( is_string( $without_filler ) ) {
                $text = $without_filler;
            }
        }

        $text = sanitize_text_field( $text );
        $text = trim( $text );

        if ( '' === $text ) {
            return new WP_Error( 'empty_alt', __( 'The model returned an empty description.', 'alttexter' ) );
        }

        if ( $limit_words ) {
            $words = preg_split( '/\s+/', $text, -1, PREG_SPLIT_NO_EMPTY );
            if ( is_array( $words ) && count( $words ) > 12 ) {
                $text = implode( ' ', array_slice( $words, 0, 12 ) );
            }
        }

        if ( function_exists( 'mb_strlen' ) && mb_strlen( $text ) > 500 ) {
            $text = rtrim( mb_substr( $text, 0, 500 ) );
        } elseif ( strlen( $text ) > 500 ) {
            $text = rtrim( substr( $text, 0, 500 ) );
        }

        return $text;
    }

    /**
     * Pick a readable image file, preferring a generated large size for big originals.
     *
     * @param int $attachment_id Attachment post ID.
     * @return string|WP_Error Absolute filesystem path.
     */
    private static function resolve_image_file( $attachment_id ) {
        $file_path = get_attached_file( $attachment_id );
        if ( ! is_string( $file_path ) || '' === $file_path || false !== strpos( $file_path, '://' ) || false !== strpos( $file_path, "\0" ) ) {
            return new WP_Error( 'file_not_found', __( 'Image file does not exist on the server.', 'alttexter' ) );
        }

        $real = realpath( $file_path );
        if ( false === $real || ! is_file( $real ) || ! is_readable( $real ) || ! self::is_inside_uploads( $real ) ) {
            return new WP_Error( 'file_not_found', __( 'Image file does not exist on the server.', 'alttexter' ) );
        }

        $preferred = $real;
        $size = filesize( $real );
        if ( false !== $size && $size > 2 * MB_IN_BYTES ) {
            $meta = wp_get_attachment_metadata( $attachment_id );
            if ( is_array( $meta ) && ! empty( $meta['sizes']['large']['file'] ) && is_string( $meta['sizes']['large']['file'] ) ) {
                $large_name = basename( $meta['sizes']['large']['file'] );
                $candidate = dirname( $real ) . DIRECTORY_SEPARATOR . $large_name;
                $candidate_real = ( '' !== $large_name ) ? realpath( $candidate ) : false;
                if ( is_string( $candidate_real ) && is_file( $candidate_real ) && is_readable( $candidate_real ) && self::is_inside_uploads( $candidate_real ) ) {
                    $preferred = $candidate_real;
                }
            }
        }

        $final_size = filesize( $preferred );
        if ( false === $final_size || $final_size <= 0 ) {
            return new WP_Error( 'file_unreadable', __( 'The image file could not be read.', 'alttexter' ) );
        }
        if ( $final_size > 20 * MB_IN_BYTES ) {
            return new WP_Error( 'file_too_large', __( 'This image is larger than the 20 MB vision limit. Upload a smaller copy and try again.', 'alttexter' ) );
        }

        return $preferred;
    }

    /**
     * Detect a MIME type from file contents, then fall back to the extension.
     *
     * @param string $file_path Absolute path.
     * @return string
     */
    private static function detect_mime_type( $file_path ) {
        if ( class_exists( 'finfo' ) ) {
            $finfo = new finfo( FILEINFO_MIME_TYPE );
            $detected = $finfo->file( $file_path );
            if ( is_string( $detected ) && '' !== $detected ) {
                return $detected;
            }
        }

        if ( function_exists( 'mime_content_type' ) ) {
            $detected = mime_content_type( $file_path );
            if ( is_string( $detected ) && '' !== $detected ) {
                return $detected;
            }
        }

        $checked = wp_check_filetype( $file_path );
        if ( isset( $checked['type'] ) && is_string( $checked['type'] ) ) {
            return $checked['type'];
        }

        return '';
    }

    /**
     * Record a generation failure and return it to the caller.
     *
     * @param int    $attachment_id Attachment post ID.
     * @param string $code          Error code.
     * @param string $message       Message safe to show in wp-admin.
     * @param string $log_detail    Optional provider detail. Secrets are stripped before logging.
     * @param bool   $log          Whether to store and log this failure. Expected limits stay quiet.
     * @return WP_Error
     */
    private static function fail( $attachment_id, $code, $message, $log_detail = '', $log = true ) {
        $message = sanitize_text_field( (string) $message );
        if ( '' === $message ) {
            $message = __( 'Failed to receive a valid response from the AltTexter API.', 'alttexter' );
        }
        if ( function_exists( 'mb_substr' ) ) {
            $message = mb_substr( $message, 0, 300 );
        } else {
            $message = substr( $message, 0, 300 );
        }

        if ( $log && $attachment_id > 0 ) {
            update_post_meta( $attachment_id, '_alttexter_last_error', $message );
        }

        if ( $log ) {
            $logged = '' !== (string) $log_detail ? self::redact_secrets( $log_detail ) : $message;
            $logged = sanitize_text_field( $logged );

            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log( '[AltTexter] Attachment #' . (int) $attachment_id . ': ' . $logged );
        }

        return new WP_Error( $code, $message );
    }

    /**
     * Take a per-image lock. add_option is atomic, so a second click cannot start another request.
     *
     * A lock older than 90 seconds is treated as abandoned.
     *
     * @param string $lock_key Option name.
     * @return bool
     */
    private static function acquire_lock( $lock_key ) {
        $now = time();
        if ( add_option( $lock_key, (string) $now, '', false ) ) {
            return true;
        }

        $started = (int) get_option( $lock_key, 0 );
        if ( $started > 0 && ( $now - $started ) < 90 ) {
            return false;
        }

        update_option( $lock_key, (string) $now, false );
        return true;
    }

    /**
     * Whether a resolved path sits inside the uploads directory.
     *
     * @param string $real_path Absolute path from realpath().
     * @return bool
     */
    private static function is_inside_uploads( $real_path ) {
        $uploads = wp_get_upload_dir();
        if ( ! is_array( $uploads ) || ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) || ! is_string( $uploads['basedir'] ) ) {
            return false;
        }

        $base = realpath( $uploads['basedir'] );
        if ( false === $base ) {
            return false;
        }

        $prefix = rtrim( $base, '/\\' ) . DIRECTORY_SEPARATOR;
        return 0 === strpos( (string) $real_path, $prefix );
    }

    /**
     * Remove key-like fragments before anything is logged.
     *
     * @param string $message Raw provider or transport message.
     * @return string
     */
    private static function redact_secrets( $message ) {
        $message = (string) $message;
        $redacted = preg_replace( '/sk-[A-Za-z0-9_\-.]{4,}/', 'sk-redacted', $message );
        if ( ! is_string( $redacted ) ) {
            $redacted = $message;
        }
        $bearer = preg_replace( '/Bearer\s+\S+/i', 'Bearer redacted', $redacted );
        return is_string( $bearer ) ? $bearer : $redacted;
    }
}
