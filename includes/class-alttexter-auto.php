<?php
/**
 * Auto-generate on upload and Media Library list bulk action.
 *
 * @package AltTexter
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Free-tier generation hooks (also available on paid plans).
 */
class AltTexter_Auto {

    /**
     * Seconds the bulk action may spend calling the API in one request.
     */
    private const BULK_TIME_BUDGET = 20;

    /**
     * Register hooks.
     */
    public function __construct() {
        add_filter( 'wp_generate_attachment_metadata', array( $this, 'maybe_schedule_on_upload' ), 10, 2 );
        add_action( 'alttexter_generate_attachment_alt', array( $this, 'generate_scheduled' ), 10, 2 );
        add_action( 'admin_init', array( $this, 'maybe_run_overdue_generation' ) );
        add_filter( 'bulk_actions-upload', array( $this, 'register_bulk_action' ) );
        add_filter( 'handle_bulk_actions-upload', array( $this, 'handle_bulk_action' ), 10, 3 );
    }

    /**
     * @param array<string, mixed> $metadata      Attachment metadata.
     * @param int                  $attachment_id Attachment post ID.
     * @return array<string, mixed>
     */
    public function maybe_schedule_on_upload( $metadata, $attachment_id ) {
        $attachment_id = (int) $attachment_id;
        if ( $this->should_autogenerate( $attachment_id ) ) {
            $args = array( $attachment_id, get_current_user_id() );
            if ( ! wp_next_scheduled( 'alttexter_generate_attachment_alt', $args ) ) {
                wp_schedule_single_event( time() + 15, 'alttexter_generate_attachment_alt', $args );
                if ( function_exists( 'spawn_cron' ) ) {
                    spawn_cron();
                }
            }
        }

        return $metadata;
    }

    /**
     * @param int $attachment_id Attachment post ID.
     * @param int $user_id       User who uploaded the file.
     * @param int $timeout       HTTP timeout in seconds.
     */
    public function generate_scheduled( $attachment_id, $user_id = 0, $timeout = 30 ) {
        $attachment_id = (int) $attachment_id;
        if ( ! $this->should_autogenerate( $attachment_id ) ) {
            return;
        }

        $result = AltTexter_API::generate_alt_text( $attachment_id, $timeout );
        if ( is_wp_error( $result ) ) {
            $message = $result->get_error_message();
            if ( 'quota_exceeded' === $result->get_error_code() ) {
                $upgrade = class_exists( 'AltTexter_Admin' ) ? AltTexter_Admin::upgrade_url() : '';
                if ( '' !== $upgrade ) {
                    $message .= ' ' . __( 'Upgrade for more monthly credits.', 'alttexter' );
                }
            }
            AltTexter_Hooks::push_notice(
                sprintf(
                    /* translators: 1: attachment ID, 2: error message */
                    __( 'Alt text for attachment #%1$d was not generated: %2$s', 'alttexter' ),
                    $attachment_id,
                    $message
                ),
                'error',
                (int) $user_id
            );
        }
    }

    /**
     * Finish one overdue upload when WP-Cron has not run.
     */
    public function maybe_run_overdue_generation() {
        if ( wp_doing_ajax() || wp_doing_cron() || ! current_user_can( 'upload_files' ) ) {
            return;
        }
        if ( function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request() ) {
            return;
        }

        $crons = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
        if ( ! is_array( $crons ) ) {
            return;
        }

        $cutoff = time() - 90;
        foreach ( $crons as $timestamp => $hooks ) {
            if ( (int) $timestamp > $cutoff || empty( $hooks['alttexter_generate_attachment_alt'] ) || ! is_array( $hooks['alttexter_generate_attachment_alt'] ) ) {
                continue;
            }

            foreach ( $hooks['alttexter_generate_attachment_alt'] as $event ) {
                $args = ( isset( $event['args'] ) && is_array( $event['args'] ) ) ? $event['args'] : array();
                wp_unschedule_event( (int) $timestamp, 'alttexter_generate_attachment_alt', $args );
                $attachment_id = isset( $args[0] ) ? (int) $args[0] : 0;
                $user_id       = isset( $args[1] ) ? (int) $args[1] : 0;
                if ( $attachment_id > 0 ) {
                    $this->generate_scheduled( $attachment_id, $user_id, 15 );
                }
                return;
            }
        }
    }

    /**
     * @param int $attachment_id Attachment post ID.
     * @return bool
     */
    private function should_autogenerate( $attachment_id ) {
        if ( $attachment_id <= 0 ) {
            return false;
        }
        if ( ! AltTexter_Settings::is_truthy( get_option( AltTexter_Settings::AUTO_ON_UPLOAD, '0' ) ) ) {
            return false;
        }
        if ( ! wp_attachment_is_image( $attachment_id ) || ! class_exists( 'AltTexter_Cloud' ) || ! AltTexter_Cloud::is_connected() ) {
            return false;
        }

        $existing = get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );
        return ! ( is_string( $existing ) && '' !== trim( $existing ) );
    }

    /**
     * @param array<string, string> $actions Bulk actions.
     * @return array<string, string>
     */
    public function register_bulk_action( $actions ) {
        if ( ! is_array( $actions ) ) {
            $actions = array();
        }
        $actions['alttexter_generate_alt'] = __( 'Generate AI Alt Text', 'alttexter' );
        return $actions;
    }

    /**
     * @param string          $redirect Redirect URL.
     * @param string          $action   Selected bulk action.
     * @param array<int, int> $ids      Selected attachment IDs.
     * @return string
     */
    public function handle_bulk_action( $redirect, $action, $ids ) {
        if ( 'alttexter_generate_alt' !== $action ) {
            return $redirect;
        }
        if ( ! is_array( $ids ) || ! $ids ) {
            return $redirect;
        }

        $updated    = 0;
        $failed     = 0;
        $deferred   = 0;
        $last_error = '';
        $seen       = 0;

        foreach ( $ids as $id ) {
            ++$seen;
            $timeout = self::remaining_bulk_timeout();
            if ( $timeout < 5 ) {
                $deferred += count( $ids ) - $seen + 1;
                break;
            }

            $attachment_id = absint( $id );
            if ( ! $attachment_id || ! current_user_can( 'edit_post', $attachment_id ) || ! wp_attachment_is_image( $attachment_id ) ) {
                ++$failed;
                continue;
            }

            $result = AltTexter_API::generate_alt_text( $attachment_id, $timeout );
            if ( is_wp_error( $result ) ) {
                if ( in_array( $result->get_error_code(), array( 'rate_limited', 'quota_exceeded' ), true ) ) {
                    $deferred  += count( $ids ) - $seen + 1;
                    $last_error = $result->get_error_message();
                    break;
                }
                ++$failed;
                $last_error = $result->get_error_message();
                continue;
            }
            ++$updated;
        }

        if ( $deferred > 0 ) {
            $message = sprintf(
                /* translators: 1: updated count, 2: failed count, 3: deferred count */
                __( 'Generated alt text for %1$d images. %2$d failed. %3$d were left for another pass — run the bulk action again to continue.', 'alttexter' ),
                $updated,
                $failed,
                $deferred
            );
        } else {
            $message = sprintf(
                /* translators: 1: updated count, 2: failed count */
                __( 'Generated alt text for %1$d images. %2$d failed.', 'alttexter' ),
                $updated,
                $failed
            );
        }

        if ( '' !== $last_error ) {
            $message .= ' ' . sprintf(
                /* translators: %s: safe error message */
                __( 'Last error: %s', 'alttexter' ),
                $last_error
            );
        }

        AltTexter_Hooks::push_notice( $message, ( $failed > 0 || $deferred > 0 ) ? 'warning' : 'success' );
        return $redirect;
    }

    /**
     * @return int
     */
    private static function remaining_bulk_timeout() {
        $limit     = (int) ini_get( 'max_execution_time' );
        $started   = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true );
        $elapsed   = microtime( true ) - $started;
        $remaining = $limit > 0 ? ( $limit - $elapsed - 5 ) : self::BULK_TIME_BUDGET;
        if ( $remaining < 5 ) {
            return 0;
        }

        return (int) min( self::BULK_TIME_BUDGET, floor( $remaining ) );
    }
}
