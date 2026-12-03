<?php
/**
 * Coverage audit / health score (free and paid). Fix-all is Agency-only.
 *
 * @package AltTexter
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Scans media for missing alt text and computes a 0–100% health score.
 *
 * Callers: admin menu, dashboard widget, weekly report, badge.
 * Cache option alttexter_audit_cache:
 * { score: 87, total: 120, missing_count: 16, missing: [{id,title}], scanned_at: 1731450000 }
 */
class AltTexter_Audit {

    public const OPTION_CACHE = AltTexter_Settings::AUDIT_CACHE;

    /**
     * @var string
     */
    private $page_hook = '';

    /**
     * Register audit UI and AJAX.
     */
    public function __construct() {
        add_action( 'admin_menu', array( $this, 'register_menu' ) );
        add_action( 'wp_dashboard_setup', array( $this, 'register_dashboard_widget' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
        add_action( 'wp_ajax_alttexter_audit_refresh', array( $this, 'ajax_refresh' ) );
        add_action( 'wp_ajax_alttexter_audit_fix_step', array( $this, 'ajax_fix_step' ) );
    }

    /**
     * Media → AltTexter Audit (Agency only).
     */
    public function register_menu() {
        $this->page_hook = (string) add_media_page(
            __( 'AltTexter Audit', 'alttexter' ),
            __( 'AltTexter Audit', 'alttexter' ),
            'upload_files',
            'alttexter-audit',
            array( $this, 'render_page' )
        );
    }

    /**
     * Dashboard health widget for Agency.
     */
    public function register_dashboard_widget() {
        if ( ! current_user_can( 'upload_files' ) ) {
            return;
        }

        $title = ( class_exists( 'AltTexter_License' ) && AltTexter_License::is_whitelabeled() )
            ? __( 'Accessibility health', 'alttexter' )
            : __( 'AltTexter health', 'alttexter' );

        wp_add_dashboard_widget(
            'alttexter_health',
            $title,
            array( $this, 'render_dashboard_widget' )
        );
    }

    /**
     * @param string $hook Admin page hook.
     */
    public function enqueue_assets( $hook ) {
        $audit_page = ( $this->page_hook === $hook || 'media_page_alttexter-audit' === $hook );
        $dashboard  = ( 'index.php' === $hook );

        if ( ! $audit_page && ! $dashboard ) {
            return;
        }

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

        if ( ! $audit_page ) {
            return;
        }

        wp_enqueue_script(
            'alttexter-audit',
            ALTTEXTER_PLUGIN_URL . 'assets/js/alttexter-audit.js',
            array( 'jquery' ),
            ALTTEXTER_VERSION,
            true
        );
        wp_localize_script(
            'alttexter-audit',
            'alttexterAudit',
            array(
                'ajaxUrl' => admin_url( 'admin-ajax.php' ),
                'nonce'   => wp_create_nonce( 'alttexter_audit' ),
                'canFixAll' => self::can_fix_all(),
                'upgradeUrl' => class_exists( 'AltTexter_Admin' ) ? AltTexter_Admin::upgrade_url() : '',
                'i18n'    => array(
                    'refreshing' => __( 'Scanning…', 'alttexter' ),
                    'fixing'    => __( 'Fixing missing alt text…', 'alttexter' ),
                    'done'       => __( 'Done.', 'alttexter' ),
                    'error'      => __( 'Audit request failed.', 'alttexter' ),
                    'quota'      => __( 'Monthly free quota reached. Upgrade for more credits, or wait until next month.', 'alttexter' ),
                    'fixLocked' => __( 'Fix all missing requires an Agency plan.', 'alttexter' ),
                ),
            )
        );
    }

    /**
     * Full audit page.
     */
    public function render_page() {
        if ( ! current_user_can( 'upload_files' ) ) {
            return;
        }

        echo '<div class="wrap aix-admin alttexter-app alttexter-audit aix-product--alttexter">';
        $heading = ( class_exists( 'AltTexter_License' ) && AltTexter_License::is_whitelabeled() )
            ? __( 'Accessibility audit', 'alttexter' )
            : __( 'AltTexter Audit', 'alttexter' );
        echo '<h1>' . esc_html( $heading ) . '</h1>';
        echo '<p class="alttexter-app__lead">' . esc_html__( 'Scan your Media Library for missing alt text and fix gaps in batches.', 'alttexter' ) . '</p>';

        $report = self::get_report( true );
        $this->render_score_block( $report, true );

        echo '<div class="alttexter-card alttexter-audit-actions">';
        echo '<button type="button" class="button" id="alttexter-audit-refresh">' . esc_html__( 'Refresh scan', 'alttexter' ) . '</button> ';
        if ( self::can_fix_all() ) {
            echo '<button type="button" class="button button-primary" id="alttexter-audit-fix"' . ( empty( $report['missing'] ) ? ' disabled' : '' ) . '>' . esc_html__( 'Fix all missing', 'alttexter' ) . '</button>';
        } else {
            echo '<button type="button" class="button button-primary" id="alttexter-audit-fix" disabled title="' . esc_attr__( 'Agency plan required', 'alttexter' ) . '">' . esc_html__( 'Fix all missing', 'alttexter' ) . '</button>';
            echo '<p class="description">';
            esc_html_e( 'Fix all missing is available on the Agency plan. Use Media → AltTexter Bulk to generate within your free monthly allowance.', 'alttexter' );
            if ( class_exists( 'AltTexter_Admin' ) ) {
                $url = AltTexter_Admin::upgrade_url();
                if ( '' !== $url ) {
                    echo ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Upgrade', 'alttexter' ) . '</a>';
                }
            }
            echo '</p>';
        }
        echo '<p id="alttexter-audit-status" class="alttexter-status" aria-live="polite"></p>';
        echo '</div>';

        echo '<div class="alttexter-card alttexter-audit-table-card">';
        echo '<h2 class="alttexter-card__title">' . esc_html__( 'Non-compliant images', 'alttexter' ) . '</h2>';
        $this->render_missing_table( isset( $report['missing'] ) && is_array( $report['missing'] ) ? $report['missing'] : array() );
        echo '</div></div>';
    }

    /**
     * Compact dashboard widget.
     */
    public function render_dashboard_widget() {
        $report = self::get_report( false );
        $this->render_score_block( $report, false );
        $url = admin_url( 'upload.php?page=alttexter-audit' );
        echo '<p><a href="' . esc_url( $url ) . '">' . esc_html__( 'Open full audit', 'alttexter' ) . '</a></p>';
    }

    /**
     * AJAX: recompute audit cache.
     */
    public function ajax_refresh() {
        check_ajax_referer( 'alttexter_audit', 'security' );
        if ( ! current_user_can( 'upload_files' ) ) {
            wp_send_json_error( array( 'message' => __( 'Not allowed.', 'alttexter' ) ), 403 );
        }

        wp_send_json_success( self::scan_and_cache() );
    }

    /**
     * AJAX: one Fix-all batch (reuses bulk missing query).
     */
    public function ajax_fix_step() {
        check_ajax_referer( 'alttexter_audit', 'security' );
        if ( ! current_user_can( 'upload_files' ) || ! self::can_fix_all() ) {
            wp_send_json_error( array( 'message' => __( 'Fix all missing requires an Agency plan.', 'alttexter' ) ), 403 );
        }

        $exclude = array();
        if ( isset( $_POST['exclude'] ) && is_array( $_POST['exclude'] ) ) {
            $exclude = array_values( array_unique( array_filter( array_map( 'absint', wp_unslash( $_POST['exclude'] ) ) ) ) );
        }

        // Quota is enforced by the hosted API (quota_exceeded); do not hard-block on the local mirror.

        $ids = class_exists( 'AltTexter_Bulk' )
            ? AltTexter_Bulk::query_missing_alt_ids( 5, $exclude )
            : array();

        $processed   = 0;
        $new_exclude = $exclude;
        foreach ( $ids as $attachment_id ) {
            if ( ! current_user_can( 'edit_post', $attachment_id ) ) {
                $new_exclude[] = $attachment_id;
                continue;
            }
            $result = AltTexter_API::generate_alt_text( $attachment_id, 20 );
            if ( is_wp_error( $result ) ) {
                $new_exclude[] = $attachment_id;
                if ( 'quota_exceeded' === $result->get_error_code() ) {
                    break;
                }
                continue;
            }
            ++$processed;
            // Weekly fixed count is incremented in AltTexter_Usage::log_success().
        }

        $new_exclude = array_values( array_unique( $new_exclude ) );
        $remaining   = class_exists( 'AltTexter_Bulk' ) ? AltTexter_Bulk::count_missing_alt( $new_exclude ) : 0;
        $done        = ( 0 === $remaining ) || ( 0 === count( $ids ) );

        wp_send_json_success(
            array(
                'processed' => $processed,
                'remaining' => $remaining,
                'exclude'   => $new_exclude,
                'done'      => $done,
                'quota'     => false,
                'report'    => $done ? self::scan_and_cache() : self::get_report( false ),
            )
        );
    }

    /**
     * @param bool $fresh Force rescan.
     * @return array{score: int, total: int, missing_count: int, missing: array<int, array{id: int, title: string}>, scanned_at: int}
     */
    /**
     * Whether Fix-all is unlocked (Agency). Free builds always return false.
     *
     * @return bool
     */
    public static function can_fix_all() {
        return class_exists( 'AltTexter_License' ) && AltTexter_License::can_fix_all();
    }

    public static function get_report( $fresh = false ) {
        if ( ! $fresh ) {
            $cached = get_option( self::OPTION_CACHE, null );
            if ( is_array( $cached ) && isset( $cached['score'], $cached['total'] ) ) {
                return $cached;
            }
        }

        return self::scan_and_cache();
    }

    /**
     * @return array{score: int, total: int, missing_count: int, missing: array<int, array{id: int, title: string}>, scanned_at: int}
     */
    public static function scan_and_cache() {
        $total         = self::count_images();
        $missing_ids   = class_exists( 'AltTexter_Bulk' ) ? AltTexter_Bulk::query_missing_alt_ids( 100, array() ) : array();
        $missing_count = class_exists( 'AltTexter_Bulk' ) ? AltTexter_Bulk::count_missing_alt() : count( $missing_ids );
        $compliant     = max( 0, $total - $missing_count );
        $score         = ( $total > 0 ) ? (int) round( ( $compliant / $total ) * 100 ) : 100;

        $missing = array();
        foreach ( array_slice( $missing_ids, 0, 50 ) as $id ) {
            $title = get_the_title( $id );
            $missing[] = array(
                'id'    => (int) $id,
                'title' => ( is_string( $title ) && '' !== $title ) ? $title : ( '#' . $id ),
            );
        }

        $report = array(
            'score'         => $score,
            'total'         => $total,
            'missing_count' => $missing_count,
            'missing'       => $missing,
            'scanned_at'    => time(),
        );
        update_option( self::OPTION_CACHE, $report, false );

        return $report;
    }

    /**
     * @return int
     */
    public static function health_score() {
        $report = self::get_report( false );
        return isset( $report['score'] ) ? (int) $report['score'] : 0;
    }

    /**
     * @return int
     */
    private static function count_images() {
        $q = new WP_Query(
            array(
                'post_type'              => 'attachment',
                'post_status'            => 'inherit',
                'post_mime_type'         => 'image',
                'posts_per_page'         => 1,
                'fields'                 => 'ids',
                'no_found_rows'          => false,
                'update_post_meta_cache' => false,
                'update_post_term_cache' => false,
            )
        );
        return (int) $q->found_posts;
    }

    /**
     * @param array<string, mixed> $report Audit report.
     */
    private function render_score_block( array $report, $as_card = true ) {
        $score   = isset( $report['score'] ) ? (int) $report['score'] : 0;
        $missing = isset( $report['missing_count'] ) ? (int) $report['missing_count'] : 0;
        $total   = isset( $report['total'] ) ? (int) $report['total'] : 0;
        $classes = 'alttexter-health-score';
        if ( $as_card ) {
            $classes .= ' alttexter-card';
        }
        printf(
            '<div class="%1$s" style="%2$s">',
            esc_attr( $classes ),
            esc_attr( '--altx-score: ' . $score )
        );
        echo '<div class="alttexter-score-ring" aria-hidden="true">';
        echo '<span class="alttexter-score-value">';
        echo esc_html( (string) $score );
        echo '<span class="alttexter-score-unit">%</span></span></div>';
        echo '<p class="alttexter-score-detail"><span class="alttexter-score-detail-text">';
        echo esc_html(
            sprintf(
                /* translators: 1: missing count, 2: total images */
                __( '%1$d of %2$d images are missing alt text.', 'alttexter' ),
                $missing,
                $total
            )
        );
        echo '</span></p></div>';
    }

    /**
     * @param array<int, array{id: int, title: string}> $missing Missing rows.
     */
    private function render_missing_table( array $missing ) {
        if ( ! $missing ) {
            echo '<p>' . esc_html__( 'All scanned images have alt text.', 'alttexter' ) . '</p>';
            return;
        }

        echo '<table class="widefat striped"><thead><tr>';
        echo '<th>' . esc_html__( 'ID', 'alttexter' ) . '</th>';
        echo '<th>' . esc_html__( 'Title', 'alttexter' ) . '</th>';
        echo '<th>' . esc_html__( 'Edit', 'alttexter' ) . '</th>';
        echo '</tr></thead><tbody>';
        foreach ( $missing as $row ) {
            $id = (int) $row['id'];
            $edit = get_edit_post_link( $id, 'raw' );
            echo '<tr>';
            echo '<td>#' . esc_html( (string) $id ) . '</td>';
            echo '<td>' . esc_html( $row['title'] ) . '</td>';
            echo '<td>';
            if ( is_string( $edit ) && '' !== $edit ) {
                echo '<a href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit', 'alttexter' ) . '</a>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
    }
}
