<?php
/**
 * HTTP client for the hosted AltTexter API.
 *
 * @package AltTexter
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Talks to the hosted API: site connect/disconnect, usage, and generation.
 *
 * Callers: settings UI, generation pipeline. Authenticates with the stored
 * site token (`Authorization: Bearer`). Never follows redirects, so the
 * bearer token cannot be forwarded to another host.
 */
class AltTexter_Cloud {

    /** Error codes the API returns that are passed through unchanged. */
    private const KNOWN_CODES = array(
        'unauthorized',
        'license_inactive',
        'quota_exceeded',
        'rate_limited',
        'invalid_request',
        'unsupported_type',
        'image_too_large',
        'freemius_verification_failed',
        'upstream_error',
        'timeout',
        'connect_superseded',
    );

    /**
     * API base URL with trailing slash.
     *
     * HTTPS is allowed only for api.aixplugins.com. HTTP is allowed for
     * loopback hosts and host.docker.internal so local Next.js works from Local WP.
     *
     * @return string
     */
    public static function base_url(): string {
        $default = trailingslashit( AltTexter_Settings::DEFAULT_API_BASE_URL );
        $url     = apply_filters( 'alttexter_api_base_url', AltTexter_Settings::api_base_url() );
        $url     = is_string( $url ) ? trim( $url ) : '';

        $parts = '' === $url ? false : wp_parse_url( $url );
        if (
            ! is_array( $parts )
            || ! isset( $parts['scheme'], $parts['host'] )
            || '' === $parts['host']
            || isset( $parts['user'] )
            || isset( $parts['pass'] )
            || ! self::is_allowed_api_base( $parts )
        ) {
            return $default;
        }

        return trailingslashit( $url );
    }

    /**
     * Whether a parsed URL is an allowed AltTexter API base.
     *
     * @param array $parts Result of wp_parse_url().
     * @return bool
     */
    private static function is_allowed_api_base( array $parts ): bool {
        $scheme = strtolower( (string) $parts['scheme'] );
        $host   = strtolower( (string) $parts['host'] );

        if ( 'https' === $scheme ) {
            return 'api.aixplugins.com' === $host;
        }

        if ( 'http' !== $scheme ) {
            return false;
        }

        return in_array(
            $host,
            array( 'localhost', '127.0.0.1', '::1', 'host.docker.internal' ),
            true
        );
    }

    /**
     * Stored site token ('' when not connected).
     *
     * @return string
     */
    private static function token(): string {
        $token = AltTexter_Settings::get_local( AltTexter_Settings::SITE_TOKEN, '' );
        return is_string( $token ) ? trim( $token ) : '';
    }

    /**
     * Whether a site token is stored.
     *
     * @return bool
     */
    public static function is_connected(): bool {
        return '' !== self::token();
    }

    /**
     * Whether Freemius has an opted-in install that can prove site ownership.
     *
     * @return bool
     */
    public static function freemius_ready() {
        $fs = function_exists( 'alttexter_fs' ) ? alttexter_fs() : null;
        return is_object( $fs ) && method_exists( $fs, 'is_registered' ) && $fs->is_registered();
    }

    /**
     * Payload sent to the hosted API to exchange a Freemius install for a site token.
     *
     * The API verifies the install and any license with Freemius and sets the
     * monthly allowance server-side.
     *
     * @return array|WP_Error
     */
    public static function freemius_connect_payload() {
        if ( ! self::freemius_ready() ) {
            return new WP_Error( 'not_registered', __( 'Connect Freemius first.', 'alttexter' ) );
        }

        $fs = alttexter_fs();

        $site       = method_exists( $fs, 'get_site' ) ? $fs->get_site() : null;
        $install_id = ( is_object( $site ) && isset( $site->id ) ) ? (int) $site->id : 0;

        $license     = method_exists( $fs, '_get_license' ) ? $fs->_get_license() : null;
        $license_id  = ( is_object( $license ) && isset( $license->id ) && (int) $license->id > 0 ) ? (int) $license->id : null;
        $license_key = ( is_object( $license ) && isset( $license->secret_key ) && is_string( $license->secret_key ) ) ? $license->secret_key : '';

        // Install secret proves site ownership to the API (validated against Freemius).
        $install_secret = ( is_object( $site ) && isset( $site->secret_key ) && is_string( $site->secret_key ) ) ? $site->secret_key : '';

        return array(
            'mode'               => 'freemius',
            'install_id'         => $install_id,
            'license_id'         => $license_id, // null (not 0) when there is no license.
            'license_key'        => $license_key,
            'install_secret_key' => $install_secret,
            'site_url'           => (string) home_url(),
            /**
             * Filters the plan name sent to the API as a hint. The API decides the real allowance.
             *
             * @param string $plan Plan slug. Default 'free'.
             */
            'plan_hint'          => (string) apply_filters( 'alttexter_plan_hint', 'free' ),
        );
    }

    /**
     * Payload for Freemius-free site-key connect (WordPress.org free installs).
     *
     * Generates a local site secret once; the API stores only a hash and issues
     * a free-plan site token with the usual per-site quota and rate limits.
     *
     * @return array
     */
    public static function site_key_connect_payload() {
        $secret = AltTexter_Settings::get_local( AltTexter_Settings::SITE_SECRET, '' );
        if ( ! is_string( $secret ) || strlen( $secret ) < 32 ) {
            if ( function_exists( 'wp_generate_password' ) ) {
                $secret = wp_generate_password( 64, false, false );
            } else {
                $secret = bin2hex( random_bytes( 32 ) );
            }
            update_option( AltTexter_Settings::SITE_SECRET, $secret, false );
        }

        return array(
            'mode'        => 'site_key',
            'site_url'    => (string) home_url(),
            'site_secret' => $secret,
        );
    }

    /**
     * Best available connect payload: Freemius when opted in, otherwise site-key.
     *
     * @return array
     */
    public static function connect_payload() {
        if ( self::freemius_ready() ) {
            $payload = self::freemius_connect_payload();
            if ( ! is_wp_error( $payload ) ) {
                return $payload;
            }
        }

        return self::site_key_connect_payload();
    }

    /**
     * Register this site with the API and store the returned token.
     *
     * @param array $payload Freemius connect payload (see self::freemius_connect_payload()).
     * @return array|WP_Error Decoded response (`site_token` removed) or error.
     */
    public static function connect( array $payload ) {
        $seq = self::next_connect_seq();
        $payload['connect_seq'] = $seq;
        $data = self::request( 'POST', 'alttexter/sites/connect', $payload, false, 20 );
        if ( is_wp_error( $data ) ) {
            return $data;
        }
        if ( self::read_connect_seq() !== $seq ) {
            return new WP_Error( 'connect_superseded', __( 'Another connection replaced this one. Refresh and try again.', 'alttexter' ) );
        }

        $token = isset( $data['site_token'] ) && is_string( $data['site_token'] ) ? trim( $data['site_token'] ) : '';
        if ( '' === $token ) {
            return new WP_Error( 'invalid_response', __( 'The AltTexter API returned an unexpected response.', 'alttexter' ) );
        }

        update_option( AltTexter_Settings::SITE_TOKEN, $token, false );
        unset( $data['site_token'] );

        return $data;
    }

    /**
     * Atomically bump the per-site connect sequence used to reject stale Connect races.
     *
     * Uses INSERT IGNORE + UPDATE … LAST_INSERT_ID(option_value + 1) so MySQL/MariaDB
     * return the counter value, not the wp_options AUTO_INCREMENT id (which the previous
     * INSERT … ON DUPLICATE KEY UPDATE form leaked on the first insert).
     *
     * @return int
     */
    private static function next_connect_seq() {
        $key = 'alttexter_connect_seq';
        global $wpdb;
        if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'query' ) && ! empty( $wpdb->options ) ) {
            // Create the counter row once, then bump it atomically. The bump is an UPDATE so
            // LAST_INSERT_ID() returns the new counter, not the options table's auto-increment id.
            $wpdb->query(
                $wpdb->prepare(
                    "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '0', 'no')",
                    $key
                )
            );
            $ok = $wpdb->query(
                $wpdb->prepare(
                    "UPDATE {$wpdb->options} SET option_value = LAST_INSERT_ID(option_value + 1) WHERE option_name = %s",
                    $key
                )
            );
            // Rows affected must be > 0; 0 means the counter row is missing — fall through.
            if ( false !== $ok && (int) $ok > 0 ) {
                $seq = (int) $wpdb->get_var( 'SELECT LAST_INSERT_ID()' );
                if ( $seq > 0 ) {
                    return $seq;
                }
            }
        }
        $seq = (int) get_option( $key, 0 ) + 1;
        update_option( $key, $seq, false );
        return $seq;
    }

    /**
     * @return int
     */
    private static function read_connect_seq() {
        $key = 'alttexter_connect_seq';
        global $wpdb;
        if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'get_var' ) && ! empty( $wpdb->options ) ) {
            $val = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) );
            if ( null !== $val ) {
                return (int) $val;
            }
        }
        return (int) get_option( $key, 0 );
    }

    /**
     * Revoke the token server-side and clear it locally.
     *
     * An already-invalid token (401) is cleared locally too. Other failures keep the token.
     *
     * @return true|WP_Error
     */
    public static function disconnect() {
        if ( ! self::is_connected() ) {
            delete_option( AltTexter_Settings::SITE_TOKEN );
            return true;
        }

        $data = self::request( 'POST', 'alttexter/sites/disconnect', array(), true, 20 );
        if ( is_wp_error( $data ) && 'unauthorized' !== $data->get_error_code() ) {
            return $data;
        }

        delete_option( AltTexter_Settings::SITE_TOKEN );
        return true;
    }

    /**
     * Fetch the current credits snapshot.
     *
     * @return array|WP_Error Credits array.
     */
    public static function usage() {
        $data = self::request( 'GET', 'alttexter/usage', null, true, 15 );
        if ( is_wp_error( $data ) ) {
            return $data;
        }
        if ( ! isset( $data['credits'] ) || ! is_array( $data['credits'] ) ) {
            return new WP_Error( 'invalid_response', __( 'The AltTexter API returned an unexpected response.', 'alttexter' ) );
        }

        return $data['credits'];
    }

    /**
     * Generate alt text for one image.
     *
     * @param array $body    Request body: image{mime,data_base64,filename}, prompt{text,using_default}, meta.
     * @param int   $timeout Request timeout in seconds.
     * @return array|WP_Error `{ alt_text, credits }`.
     */
    public static function generate( array $body, int $timeout = 30 ) {
        $data = self::request( 'POST', 'alttexter/generate', $body, true, max( 1, $timeout ) );
        if ( is_wp_error( $data ) ) {
            return $data;
        }
        if ( ! isset( $data['alt_text'] ) || ! is_string( $data['alt_text'] ) || '' === trim( $data['alt_text'] ) ) {
            return new WP_Error( 'invalid_response', __( 'The AltTexter API returned an unexpected response.', 'alttexter' ) );
        }

        return array(
            'alt_text' => $data['alt_text'],
            'credits'  => isset( $data['credits'] ) && is_array( $data['credits'] ) ? $data['credits'] : array(),
        );
    }

    /**
     * Perform one API request and decode the JSON response.
     *
     * @param string     $method  GET or POST.
     * @param string     $path    Path relative to the base URL.
     * @param array|null $body    JSON body for POST.
     * @param bool       $auth    Send the bearer token.
     * @param int        $timeout Timeout in seconds.
     * @return array|WP_Error
     */
    private static function request( string $method, string $path, ?array $body, bool $auth, int $timeout ) {
        $headers = array( 'Accept' => 'application/json' );
        if ( $auth ) {
            $token = self::token();
            if ( '' === $token ) {
                return new WP_Error( 'not_connected', __( 'This site is not connected to AltTexter.', 'alttexter' ) );
            }
            $headers['Authorization'] = 'Bearer ' . $token;
        }

        $args = array(
            'timeout'     => $timeout,
            'redirection' => 0,
            'headers'     => $headers,
        );
        $url  = self::base_url() . ltrim( $path, '/' );

        if ( 'POST' === $method ) {
            $json = wp_json_encode( $body ?? array() );
            if ( ! is_string( $json ) ) {
                return new WP_Error( 'invalid_request', __( 'Could not encode the request.', 'alttexter' ) );
            }
            $args['headers']['Content-Type'] = 'application/json';
            $args['body']                    = $json;
            $response                        = wp_remote_post( $url, $args );
        } else {
            $response = wp_remote_get( $url, $args );
        }

        if ( is_wp_error( $response ) ) {
            $message = $response->get_error_message();
            $code    = false !== stripos( $message, 'timed out' ) ? 'timeout' : 'network_error';
            return new WP_Error( $code, self::message_for( $code ) );
        }

        $status  = (int) wp_remote_retrieve_response_code( $response );
        $raw     = wp_remote_retrieve_body( $response );
        $decoded = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : null;
        $decoded = is_array( $decoded ) ? $decoded : null;

        if ( $status >= 200 && $status < 300 ) {
            if ( null === $decoded ) {
                return new WP_Error( 'invalid_response', __( 'The AltTexter API returned an unexpected response.', 'alttexter' ) );
            }
            return $decoded;
        }

        return self::error_from_response( $status, $decoded );
    }

    /**
     * Map an HTTP error response to a WP_Error with an API-aligned code.
     *
     * @param int        $status  HTTP status.
     * @param array|null $decoded Decoded JSON body, if any.
     * @return WP_Error
     */
    private static function error_from_response( int $status, ?array $decoded ): WP_Error {
        $api_code = ( null !== $decoded && isset( $decoded['error'] ) && is_string( $decoded['error'] ) ) ? $decoded['error'] : '';

        if ( '' !== $api_code && in_array( $api_code, self::KNOWN_CODES, true ) ) {
            $code = $api_code;
        } elseif ( 400 === $status ) {
            $code = 'invalid_request';
        } elseif ( 401 === $status ) {
            $code = 'unauthorized';
        } elseif ( 403 === $status ) {
            $code = 'license_inactive';
        } elseif ( 413 === $status ) {
            $code = 'image_too_large';
        } elseif ( 415 === $status ) {
            $code = 'unsupported_type';
        } elseif ( 429 === $status ) {
            $code = 'rate_limited';
        } elseif ( 504 === $status ) {
            $code = 'timeout';
        } elseif ( $status >= 500 ) {
            $code = 'upstream_error';
        } else {
            $code = 'http_error';
        }

        return new WP_Error( $code, self::message_for( $code ) );
    }

    /**
     * Human-readable message for an error code.
     *
     * @param string $code Error code.
     * @return string
     */
    private static function message_for( string $code ): string {
        switch ( $code ) {
            case 'unauthorized':
                return __( 'This site is not connected to AltTexter, or its connection was revoked.', 'alttexter' );
            case 'license_inactive':
                return __( 'Your AltTexter license is not active.', 'alttexter' );
            case 'quota_exceeded':
                return __( 'You have used all of your free AltTexter credits for this month. Upgrade for a higher monthly allowance, or wait until next month.', 'alttexter' );
            case 'rate_limited':
                return __( 'Too many requests. Please try again shortly.', 'alttexter' );
            case 'invalid_request':
                return __( 'The AltTexter API rejected the request.', 'alttexter' );
            case 'unsupported_type':
                return __( 'This image type is not supported.', 'alttexter' );
            case 'image_too_large':
                return __( 'This image is too large to process.', 'alttexter' );
            case 'freemius_verification_failed':
                return __( 'Could not verify your Freemius license.', 'alttexter' );
            case 'connect_superseded':
                return __( 'Another connection replaced this one. Refresh and try again.', 'alttexter' );
            case 'timeout':
                return __( 'The AltTexter API timed out.', 'alttexter' );
            case 'network_error':
                return __( 'Could not reach the AltTexter API. Check your site\'s outbound HTTPS access and try again.', 'alttexter' );
            case 'upstream_error':
                return __( 'The AltTexter API had a temporary problem. Please try again.', 'alttexter' );
            default:
                return __( 'The AltTexter API returned an unexpected error.', 'alttexter' );
        }
    }
}
