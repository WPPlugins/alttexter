<?php
/**
 * Monthly usage counter and recent generation logs.
 *
 * @package AltTexter
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Tracks site-wide monthly generations and a short recent-log list.
 */
class AltTexter_Usage {

    public const OPTION_USAGE        = AltTexter_Settings::MONTHLY_USAGE;
    public const OPTION_LOGS         = AltTexter_Settings::RECENT_LOGS;

    private const LOG_LIMIT = 10;

    /**
     * Generations already used in the current calendar month (site timezone).
     *
     * @return int
     */
    public static function current_count() {
        $usage = self::normalized_usage();
        return (int) $usage['count'];
    }

    /**
     * YYYY-MM key for the active usage window.
     *
     * @return string
     */
    public static function current_month_key() {
        if ( function_exists( 'wp_date' ) ) {
            return wp_date( 'Y-m' );
        }

        return gmdate( 'Y-m' );
    }

    /**
     * Mirror the server's credits snapshot into the local usage option.
     *
     * The hosted API is the authority; this only feeds the local display.
     *
     * @param array $credits Keys: used, limit, remaining, month.
     */
    public static function sync_from_credits( array $credits ) {
        if ( ! isset( $credits['used'] ) || ! is_numeric( $credits['used'] ) ) {
            return;
        }

        $month = isset( $credits['month'] ) && is_string( $credits['month'] ) && '' !== $credits['month']
            ? $credits['month']
            : self::current_month_key();

        update_option(
            self::OPTION_USAGE,
            array(
                'month' => $month,
                'count' => max( 0, (int) $credits['used'] ),
            ),
            false
        );
    }

    /**
     * Append a successful generation to the recent log (newest first).
     *
     * Does not touch the monthly counter; see sync_from_credits().
     *
     * @param int    $attachment_id Attachment ID.
     * @param string $alt_text      Saved alt text.
     */
    public static function log_success( $attachment_id, $alt_text ) {
        $attachment_id = (int) $attachment_id;
        $alt_text      = is_string( $alt_text ) ? sanitize_text_field( $alt_text ) : '';
        if ( $attachment_id <= 0 || '' === $alt_text ) {
            return;
        }

        $logs = get_option( self::OPTION_LOGS, array() );
        if ( ! is_array( $logs ) ) {
            $logs = array();
        }

        array_unshift(
            $logs,
            array(
                'attachment_id' => $attachment_id,
                'alt_text'      => $alt_text,
                'time'          => time(),
            )
        );

        if ( count( $logs ) > self::LOG_LIMIT ) {
            $logs = array_slice( $logs, 0, self::LOG_LIMIT );
        }

        update_option( self::OPTION_LOGS, $logs, false );

        /**
         * Fires after a successful generation is added to the recent log.
         *
         * @param int    $attachment_id Attachment ID.
         * @param string $alt_text      Saved alt text.
         */
        do_action( 'alttexter_generation_logged', $attachment_id, $alt_text );
    }

    /**
     * Recent successful generations for the settings UI.
     *
     * @return array<int, array{attachment_id: int, alt_text: string, time: int}>
     */
    public static function recent_logs() {
        $logs = get_option( self::OPTION_LOGS, array() );
        if ( ! is_array( $logs ) ) {
            return array();
        }

        $clean = array();
        foreach ( $logs as $row ) {
            if ( ! is_array( $row ) ) {
                continue;
            }
            $clean[] = array(
                'attachment_id' => isset( $row['attachment_id'] ) ? (int) $row['attachment_id'] : 0,
                'alt_text'      => isset( $row['alt_text'] ) && is_string( $row['alt_text'] ) ? $row['alt_text'] : '',
                'time'          => isset( $row['time'] ) ? (int) $row['time'] : 0,
            );
        }

        return $clean;
    }

    /**
     * @return array{count: int, month: string}
     */
    private static function normalized_usage() {
        $month = self::current_month_key();
        $usage = get_option( self::OPTION_USAGE, null );

        if ( ! is_array( $usage )
            || ! isset( $usage['month'], $usage['count'] )
            || (string) $usage['month'] !== $month ) {
            $usage = array(
                'month' => $month,
                'count' => 0,
            );
            update_option( self::OPTION_USAGE, $usage, false );
        }

        $usage['count'] = max( 0, (int) $usage['count'] );
        $usage['month'] = $month;

        return $usage;
    }
}
