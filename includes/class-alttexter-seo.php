<?php
/**
 * SEO focus keyphrase helpers (Yoast, Rank Math, AIOSEO, SEOPress).
 *
 * Available on every plan, including Free. Detection is meta/API-safe: missing
 * plugins never fatally error.
 *
 * @package AltTexter
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Reads the active SEO plugin's focus keyphrase for the post/product related to an image.
 */
class AltTexter_Seo {

    /** Max characters sent to the API (must match api/lib/plans.ts). */
    public const MAX_KEYPHRASE_CHARS = 120;

    /** Max distinct keyphrases after splitting/deduping. */
    public const MAX_KEYPHRASES = 3;

    /**
     * Whether the site setting allows sending a focus keyphrase (default on).
     *
     * @return bool
     */
    public static function is_enabled() {
        if ( ! class_exists( 'AltTexter_Settings' ) ) {
            return true;
        }
        $raw = AltTexter_Settings::get_local( AltTexter_Settings::USE_FOCUS_KEYPHRASE, '1' );
        // Missing option → on. Explicit "0" → off.
        if ( false === $raw || null === $raw || '' === $raw ) {
            return true;
        }
        return AltTexter_Settings::is_truthy( $raw );
    }

    /**
     * Focus keyphrase(s) for an attachment, or empty string.
     *
     * @param int $attachment_id Attachment post ID.
     * @return string
     */
    public static function get_focus_keyphrase( $attachment_id ) {
        if ( ! self::is_enabled() ) {
            return '';
        }

        $attachment_id = (int) $attachment_id;
        if ( $attachment_id <= 0 ) {
            return '';
        }

        $post_id = self::related_post_id( $attachment_id );
        if ( $post_id <= 0 ) {
            return '';
        }

        return self::keyphrase_for_post( $post_id );
    }

    /**
     * Keyphrase string for a post/product ID from whichever SEO plugin is active.
     *
     * Priority when more than one is active: Yoast → Rank Math → AIOSEO → SEOPress.
     *
     * @param int $post_id Post or product ID.
     * @return string
     */
    public static function keyphrase_for_post( $post_id ) {
        $post_id = (int) $post_id;
        if ( $post_id <= 0 ) {
            return '';
        }

        $phrases = array();
        if ( self::yoast_active() ) {
            $phrases = self::from_yoast( $post_id );
        } elseif ( self::rank_math_active() ) {
            $phrases = self::from_rank_math( $post_id );
        } elseif ( self::aioseo_active() ) {
            $phrases = self::from_aioseo( $post_id );
        } elseif ( self::seopress_active() ) {
            $phrases = self::from_seopress( $post_id );
        }

        return self::normalize_phrases( $phrases );
    }

    /**
     * Find a post/product that owns or uses this attachment.
     *
     * @param int $attachment_id Attachment ID.
     * @return int Post ID or 0.
     */
    public static function related_post_id( $attachment_id ) {
        $attachment_id = (int) $attachment_id;
        if ( $attachment_id <= 0 ) {
            return 0;
        }

        $parent_id = (int) wp_get_post_parent_id( $attachment_id );
        if ( $parent_id > 0 && self::can_read_post( $parent_id ) ) {
            $parent = get_post( $parent_id );
            if ( $parent instanceof WP_Post && in_array( $parent->post_type, array( 'post', 'page', 'product' ), true ) ) {
                return $parent_id;
            }
        }

        if ( post_type_exists( 'product' ) ) {
            $featured = get_posts(
                array(
                    'post_type'      => 'product',
                    'post_status'    => array( 'publish', 'draft', 'private', 'pending' ),
                    'posts_per_page' => 1,
                    'fields'         => 'ids',
                    'meta_key'       => '_thumbnail_id',
                    'meta_value'     => $attachment_id,
                    'no_found_rows'  => true,
                )
            );
            if ( ! empty( $featured[0] ) && self::can_read_post( (int) $featured[0] ) ) {
                return (int) $featured[0];
            }
        }

        return self::find_post_embedding_attachment( $attachment_id );
    }

    /**
     * @param string[] $phrases Raw phrases.
     * @return string Joined, length-capped keyphrase string.
     */
    public static function normalize_phrases( array $phrases ) {
        $clean = array();
        foreach ( $phrases as $phrase ) {
            if ( ! is_string( $phrase ) ) {
                continue;
            }
            $phrase = sanitize_text_field( $phrase );
            $phrase = trim( $phrase );
            if ( '' === $phrase ) {
                continue;
            }
            $key = function_exists( 'mb_strtolower' ) ? mb_strtolower( $phrase ) : strtolower( $phrase );
            if ( isset( $clean[ $key ] ) ) {
                continue;
            }
            $clean[ $key ] = $phrase;
            if ( count( $clean ) >= self::MAX_KEYPHRASES ) {
                break;
            }
        }

        if ( ! $clean ) {
            return '';
        }

        $joined = implode( ', ', array_values( $clean ) );
        if ( function_exists( 'mb_strlen' ) && mb_strlen( $joined ) > self::MAX_KEYPHRASE_CHARS ) {
            $joined = rtrim( mb_substr( $joined, 0, self::MAX_KEYPHRASE_CHARS ) );
        } elseif ( strlen( $joined ) > self::MAX_KEYPHRASE_CHARS ) {
            $joined = rtrim( substr( $joined, 0, self::MAX_KEYPHRASE_CHARS ) );
        }

        return $joined;
    }

    /**
     * Split a comma-/semicolon-separated list into phrases.
     *
     * @param string $raw Raw keyphrase field.
     * @return string[]
     */
    public static function split_keyphrase_list( $raw ) {
        if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
            return array();
        }
        $parts = preg_split( '/[,;]+/', $raw );
        if ( ! is_array( $parts ) ) {
            return array();
        }
        $out = array();
        foreach ( $parts as $part ) {
            $part = trim( (string) $part );
            if ( '' !== $part ) {
                $out[] = $part;
            }
        }
        return $out;
    }

    /**
     * @return bool
     */
    public static function yoast_active() {
        return defined( 'WPSEO_VERSION' ) || class_exists( 'WPSEO_Meta', false ) || function_exists( 'YoastSEO' );
    }

    /**
     * @return bool
     */
    public static function rank_math_active() {
        return defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath', false ) || function_exists( 'rank_math' );
    }

    /**
     * @return bool
     */
    public static function aioseo_active() {
        return defined( 'AIOSEO_VERSION' ) || function_exists( 'aioseo' ) || class_exists( 'AIOSEO\\Plugin\\AIOSEO', false );
    }

    /**
     * @return bool
     */
    public static function seopress_active() {
        return defined( 'SEOPRESS_VERSION' ) || function_exists( 'seopress_get_toggle_option' ) || class_exists( 'SEOPRESS_Options', false );
    }

    /**
     * @param int $post_id Post ID.
     * @return string[]
     */
    public static function from_yoast( $post_id ) {
        $phrases = array();
        $primary = get_post_meta( $post_id, '_yoast_wpseo_focuskw', true );
        if ( is_string( $primary ) && '' !== trim( $primary ) ) {
            $phrases[] = $primary;
        }

        $extra = get_post_meta( $post_id, '_yoast_wpseo_focuskeywords', true );
        if ( is_string( $extra ) && '' !== $extra ) {
            $decoded = json_decode( $extra, true );
            if ( is_array( $decoded ) ) {
                foreach ( $decoded as $row ) {
                    if ( is_array( $row ) && ! empty( $row['keyword'] ) && is_string( $row['keyword'] ) ) {
                        $phrases[] = $row['keyword'];
                    } elseif ( is_string( $row ) ) {
                        $phrases[] = $row;
                    }
                }
            }
        } elseif ( is_array( $extra ) ) {
            foreach ( $extra as $row ) {
                if ( is_array( $row ) && ! empty( $row['keyword'] ) && is_string( $row['keyword'] ) ) {
                    $phrases[] = $row['keyword'];
                } elseif ( is_string( $row ) ) {
                    $phrases[] = $row;
                }
            }
        }

        return $phrases;
    }

    /**
     * @param int $post_id Post ID.
     * @return string[]
     */
    public static function from_rank_math( $post_id ) {
        $raw = get_post_meta( $post_id, 'rank_math_focus_keyword', true );
        return is_string( $raw ) ? self::split_keyphrase_list( $raw ) : array();
    }

    /**
     * @param int $post_id Post ID.
     * @return string[]
     */
    public static function from_aioseo( $post_id ) {
        $phrases = self::from_aioseo_table( $post_id );
        if ( $phrases ) {
            return $phrases;
        }

        // Older / alternate storage.
        foreach ( array( '_aioseo_keywords', '_aioseop_keywords' ) as $meta_key ) {
            $raw = get_post_meta( $post_id, $meta_key, true );
            if ( is_string( $raw ) && '' !== trim( $raw ) ) {
                return self::split_keyphrase_list( $raw );
            }
        }

        if ( function_exists( 'aioseo' ) ) {
            try {
                $aioseo = aioseo();
                if ( is_object( $aioseo ) && isset( $aioseo->meta ) && is_object( $aioseo->meta )
                    && isset( $aioseo->meta->metaData ) && is_object( $aioseo->meta->metaData )
                    && method_exists( $aioseo->meta->metaData, 'getMetaData' ) ) {
                    $data = $aioseo->meta->metaData->getMetaData( $post_id );
                    $phrases = self::phrases_from_aioseo_keyphrases( is_object( $data ) && isset( $data->keyphrases ) ? $data->keyphrases : null );
                    if ( $phrases ) {
                        return $phrases;
                    }
                }
            } catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
                unset( $e );
            }
        }

        return array();
    }

    /**
     * @param int $post_id Post ID.
     * @return string[]
     */
    public static function from_seopress( $post_id ) {
        $raw = get_post_meta( $post_id, '_seopress_analysis_target_kw', true );
        return is_string( $raw ) ? self::split_keyphrase_list( $raw ) : array();
    }

    /**
     * @param int $post_id Post ID.
     * @return string[]
     */
    private static function from_aioseo_table( $post_id ) {
        global $wpdb;
        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_var' ) ) {
            return array();
        }

        $table = $wpdb->prefix . 'aioseo_posts';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
        if ( ! is_string( $exists ) || $exists !== $table ) {
            return array();
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $json = $wpdb->get_var( $wpdb->prepare( "SELECT keyphrases FROM {$table} WHERE post_id = %d LIMIT 1", $post_id ) );
        return self::phrases_from_aioseo_keyphrases( $json );
    }

    /**
     * @param mixed $keyphrases JSON string, array, or object from AIOSEO.
     * @return string[]
     */
    private static function phrases_from_aioseo_keyphrases( $keyphrases ) {
        if ( is_string( $keyphrases ) && '' !== $keyphrases ) {
            $decoded = json_decode( $keyphrases, true );
            $keyphrases = is_array( $decoded ) ? $decoded : null;
        } elseif ( is_object( $keyphrases ) ) {
            $keyphrases = json_decode( wp_json_encode( $keyphrases ), true );
        }

        if ( ! is_array( $keyphrases ) ) {
            return array();
        }

        $phrases = array();
        if ( ! empty( $keyphrases['focus']['keyphrase'] ) && is_string( $keyphrases['focus']['keyphrase'] ) ) {
            $phrases[] = $keyphrases['focus']['keyphrase'];
        } elseif ( ! empty( $keyphrases['focus'] ) && is_string( $keyphrases['focus'] ) ) {
            $phrases[] = $keyphrases['focus'];
        }

        if ( ! empty( $keyphrases['additional'] ) && is_array( $keyphrases['additional'] ) ) {
            foreach ( $keyphrases['additional'] as $row ) {
                if ( is_array( $row ) && ! empty( $row['keyphrase'] ) && is_string( $row['keyphrase'] ) ) {
                    $phrases[] = $row['keyphrase'];
                } elseif ( is_string( $row ) ) {
                    $phrases[] = $row;
                }
            }
        }

        return $phrases;
    }

    /**
     * @param int $attachment_id Attachment ID.
     * @return int
     */
    private static function find_post_embedding_attachment( $attachment_id ) {
        global $wpdb;
        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || empty( $wpdb->posts ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_var' ) ) {
            return 0;
        }

        $needle = 'wp-image-' . (int) $attachment_id;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $post_id = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ('post','page') AND post_content LIKE %s ORDER BY post_modified DESC LIMIT 1",
                '%' . $wpdb->esc_like( $needle ) . '%'
            )
        );

        $post_id = (int) $post_id;
        return ( $post_id > 0 && self::can_read_post( $post_id ) ) ? $post_id : 0;
    }

    /**
     * @param int $post_id Post ID.
     * @return bool
     */
    private static function can_read_post( $post_id ) {
        $post_id = (int) $post_id;
        if ( $post_id <= 0 ) {
            return false;
        }
        if ( function_exists( 'current_user_can' ) && ! current_user_can( 'read_post', $post_id ) ) {
            return false;
        }
        if ( function_exists( 'post_password_required' ) && post_password_required( $post_id ) ) {
            return false;
        }
        return true;
    }
}
