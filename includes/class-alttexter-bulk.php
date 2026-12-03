<?php
/**
 * Chunked bulk optimizer (free and paid).
 *
 * @package AltTexter
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Media → AltTexter Bulk admin UI and AJAX queue.
 *
 * Booted from alttexter_init_plugin(); AJAX from assets/js/alttexter-bulk.js.
 * Reads attachments missing _wp_attachment_image_alt; AJAX returns processed/remaining/exclude/logs.
 */
class AltTexter_Bulk {

    public const BATCH_SIZE = 5;

    public const PER_PAGE = 20;

    /**
     * @var string
     */
    private $page_hook = '';

    /**
     * Register menu and AJAX.
     */
    public function __construct() {
        add_action( 'admin_menu', array( $this, 'register_menu' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
        add_action( 'wp_ajax_alttexter_review_generate', array( $this, 'ajax_review_generate' ) );
        add_action( 'wp_ajax_alttexter_review_approve', array( $this, 'ajax_review_approve' ) );
        add_action( 'wp_ajax_alttexter_review_discard', array( $this, 'ajax_review_discard' ) );
        add_action( 'wp_ajax_alttexter_review_auto_apply', array( $this, 'ajax_review_auto_apply' ) );
        add_action( 'wp_ajax_alttexter_review_recent', array( $this, 'ajax_review_recent' ) );
    }

    /**
     * Whether bulk generation should publish alt text immediately.
     */
    public static function is_auto_apply_enabled() {
        if ( class_exists( 'AltTexter_License' ) && ! AltTexter_License::can_auto_apply() ) {
            return false;
        }
        if ( class_exists( 'AltTexter_Pro_Settings' ) ) {
            return AltTexter_Pro_Settings::is_enabled( AltTexter_Pro_Settings::AUTO_APPLY, '0' );
        }
        return AltTexter_Settings::is_truthy( get_option( 'alttexter_auto_apply', '0' ) );
    }

    /**
     * Whether auto-apply may be toggled (Personal+).
     */
    public static function can_toggle_auto_apply() {
        return class_exists( 'AltTexter_License' ) && AltTexter_License::can_auto_apply();
    }

    /**
     * Media → AltTexter Bulk.
     */
    public function register_menu() {
        $this->page_hook = (string) add_media_page(
            __( 'AltTexter Bulk', 'alttexter' ),
            __( 'AltTexter Bulk', 'alttexter' ),
            'upload_files',
            'alttexter-bulk',
            array( $this, 'render_page' )
        );
    }

    /**
     * @param string $hook Current admin page hook.
     */
    public function enqueue_assets( $hook ) {
        if ( $this->page_hook !== $hook && 'media_page_alttexter-bulk' !== $hook ) {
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

        wp_enqueue_script(
            'alttexter-bulk',
            ALTTEXTER_PLUGIN_URL . 'assets/js/alttexter-bulk.js',
            array( 'jquery' ),
            ALTTEXTER_VERSION,
            true
        );
        wp_localize_script(
            'alttexter-bulk',
            'alttexterBulk',
            array(
                'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
                'nonce'       => wp_create_nonce( 'alttexter_review' ),
                'batchSize'   => self::BATCH_SIZE,
                'autoApply'   => self::is_auto_apply_enabled(),
                'canAutoApply'=> self::can_toggle_auto_apply(),
                'upgradeUrl'  => class_exists( 'AltTexter_Admin' ) ? AltTexter_Admin::upgrade_url() : '',
                'settingsUrl' => admin_url( 'options-general.php?page=alttexter' ),
                'i18n'        => array(
                    'starting'        => __( 'Starting…', 'alttexter' ),
                    'running'         => __( 'Generating…', 'alttexter' ),
                    'done'            => __( 'Generation finished.', 'alttexter' ),
                    'error'           => __( 'Request failed.', 'alttexter' ),
                    'stopped'         => __( 'Stopped.', 'alttexter' ),
                    'quota'           => __( 'Monthly free quota reached. Upgrade for more credits, or wait until next month.', 'alttexter' ),
                    'approveEmpty'    => __( 'Enter alt text before approving.', 'alttexter' ),
                    'approveSuccess'  => __( 'Alt text saved.', 'alttexter' ),
                    'discardSuccess'  => __( 'Suggestion discarded.', 'alttexter' ),
                    'bulkApproveDone' => __( 'Selected images approved.', 'alttexter' ),
                    'bulkDiscardDone' => __( 'Suggestions discarded.', 'alttexter' ),
                    'selectImages'    => __( 'Select at least one image.', 'alttexter' ),
                ),
            )
        );
    }

    /**
     * Admin page markup.
     */
    public function render_page() {
        if ( ! current_user_can( 'upload_files' ) ) {
            return;
        }

        echo '<div class="wrap aix-admin alttexter-app alttexter-bulk alttexter-review aix-product--alttexter">';

        $auto_apply = self::is_auto_apply_enabled();
        $missing    = self::count_missing_alt();

        echo '<div class="alttexter-card alttexter-review-toolbar">';
        echo '<div class="alttexter-review-header">';
        echo '<h1>' . esc_html__( 'Alt text review', 'alttexter' ) . '</h1>';
        echo '<div class="alttexter-review-header-actions">';
        echo '<a class="button" href="' . esc_url( admin_url( 'options-general.php?page=alttexter' ) ) . '">' . esc_html__( 'Settings', 'alttexter' ) . '</a> ';
        echo '<button type="button" class="button button-primary" id="alttexter-review-generate-all">' . esc_html__( 'Generate alt text', 'alttexter' ) . '</button> ';
        echo '<button type="button" class="button" id="alttexter-bulk-stop" disabled>' . esc_html__( 'Stop', 'alttexter' ) . '</button>';
        echo '</div></div>';

        echo '<p class="alttexter-review-intro description" id="alttexter-review-intro">';
        if ( $auto_apply ) {
            esc_html_e( 'Generating spends a credit and publishes alt text immediately.', 'alttexter' );
        } else {
            esc_html_e( 'Generating spends a credit. Approving does not use another credit.', 'alttexter' );
        }
        echo '</p>';

        if ( current_user_can( 'manage_options' ) && self::can_toggle_auto_apply() ) {
            echo '<p class="alttexter-review-auto-apply">';
            echo '<label for="alttexter-review-auto-apply">';
            printf(
                '<input type="checkbox" id="alttexter-review-auto-apply" value="1" %s /> ',
                checked( $auto_apply, true, false )
            );
            esc_html_e( 'Auto-apply (publish without review)', 'alttexter' );
            echo '</label></p>';
        } elseif ( current_user_can( 'manage_options' ) ) {
            echo '<p class="description">';
            esc_html_e( 'Auto-apply (publish without review) is available on Personal plans and higher.', 'alttexter' );
            if ( class_exists( 'AltTexter_Admin' ) ) {
                $url = AltTexter_Admin::upgrade_url();
                if ( '' !== $url ) {
                    echo ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Upgrade', 'alttexter' ) . '</a>';
                }
            }
            echo '</p>';
        }

        echo '<div class="alttexter-stat" id="alttexter-review-pending-stat">';
        echo '<span class="alttexter-stat__value">' . esc_html( (string) $missing ) . '</span>';
        echo '<span class="alttexter-stat__label">';
        echo esc_html(
            _n(
                'image missing alt text',
                'images missing alt text',
                $missing,
                'alttexter'
            )
        );
        echo '</span></div>';
        echo '</div>';

        $layout_class = ( 0 === $missing ) ? 'alttexter-review-layout alttexter-review-layout--balanced' : 'alttexter-review-layout';
        echo '<div class="' . esc_attr( $layout_class ) . '">';
        echo '<div class="alttexter-card alttexter-review-main-card alttexter-review-main">';
        $this->render_pending_section( $missing );
        echo '</div>';
        echo '<aside class="alttexter-card alttexter-review-aside-card alttexter-review-aside" aria-labelledby="alttexter-recent-heading">';
        echo '<h2 id="alttexter-recent-heading" class="alttexter-card__title">' . esc_html__( 'Recent images', 'alttexter' ) . '</h2>';
        echo '<div id="alttexter-review-recent" class="alttexter-review-recent">';
        $this->render_recent_grid();
        echo '</div></aside></div>';

        echo '<div class="alttexter-bulk-progress alttexter-review-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" aria-label="' . esc_attr__( 'Generation progress', 'alttexter' ) . '">';
        echo '<div class="alttexter-bulk-progress-bar" id="alttexter-bulk-bar" style="width:0%"></div>';
        echo '</div>';
        echo '<p id="alttexter-bulk-status" class="alttexter-status" aria-live="polite"></p>';
        echo '</div>';
    }

    /**
     * Pending images table with bulk controls.
     */
    private function render_pending_section( $total = null ) {
        $paged = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
        if ( null === $total ) {
            $total = self::count_missing_alt();
        }
        $pages = (int) max( 1, ceil( $total / self::PER_PAGE ) );
        $ids   = self::query_missing_alt_ids_paged( self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE );

        echo '<h2 class="screen-reader-text">' . esc_html__( 'Pending images', 'alttexter' ) . '</h2>';

        if ( ! $ids ) {
            echo '<div class="alttexter-empty-state">';
            echo '<p class="alttexter-empty-state__title">' . esc_html__( 'Queue is clear', 'alttexter' ) . '</p>';
            echo '<p class="description">' . esc_html__( 'No images are waiting for alt text. Use Generate alt text to fill gaps in your library.', 'alttexter' ) . '</p>';
            echo '</div>';
            return;
        }

        echo '<div class="tablenav top"><div class="alignleft actions bulkactions">';
        echo '<label for="alttexter-bulk-action" class="screen-reader-text">' . esc_html__( 'Bulk action', 'alttexter' ) . '</label>';
        echo '<select id="alttexter-bulk-action"><option value="">' . esc_html__( 'Bulk actions', 'alttexter' ) . '</option>';
        echo '<option value="generate">' . esc_html__( 'Generate alt text for selected', 'alttexter' ) . '</option>';
        echo '<option value="approve">' . esc_html__( 'Approve selected', 'alttexter' ) . '</option>';
        echo '<option value="discard">' . esc_html__( 'Discard alt text', 'alttexter' ) . '</option></select> ';
        echo '<button type="button" class="button action" id="alttexter-bulk-apply">' . esc_html__( 'Apply', 'alttexter' ) . '</button>';
        echo '</div></div>';

        echo '<table class="wp-list-table widefat fixed striped alttexter-review-table"><thead><tr>';
        echo '<td class="manage-column column-cb check-column"><input id="alttexter-select-all" type="checkbox" /></td>';
        echo '<th scope="col" class="column-thumb"></th>';
        echo '<th scope="col">' . esc_html__( 'Filename', 'alttexter' ) . '</th>';
        echo '<th scope="col">' . esc_html__( 'Suggested alt text', 'alttexter' ) . '</th>';
        echo '<th scope="col" class="column-actions">' . esc_html__( 'Actions', 'alttexter' ) . '</th>';
        echo '</tr></thead><tbody>';

        foreach ( $ids as $attachment_id ) {
            $this->render_pending_row( $attachment_id );
        }

        echo '</tbody></table>';

        if ( $pages > 1 ) {
            echo '<div class="tablenav bottom"><div class="tablenav-pages">';
            $pagination = paginate_links(
                array(
                    'base'      => add_query_arg( 'paged', '%#%' ),
                    'format'    => '',
                    'prev_text' => '&laquo;',
                    'next_text' => '&raquo;',
                    'total'     => $pages,
                    'current'   => $paged,
                )
            );
            if ( is_string( $pagination ) ) {
                echo wp_kses_post( $pagination );
            }
            echo '</div></div>';
        }
    }

    /**
     * @param int $attachment_id Attachment ID.
     */
    private function render_pending_row( $attachment_id ) {
        $attachment_id = (int) $attachment_id;
        $file          = get_attached_file( $attachment_id );
        $filename      = is_string( $file ) && '' !== $file ? basename( $file ) : ( '#' . $attachment_id );
        $meta          = wp_get_attachment_metadata( $attachment_id );
        $dims          = '';
        if ( is_array( $meta ) && ! empty( $meta['width'] ) && ! empty( $meta['height'] ) ) {
            $dims = (int) $meta['width'] . ' x ' . (int) $meta['height'];
        }
        $suggested = get_post_meta( $attachment_id, AltTexter_Review::SUGGESTED_META, true );
        $suggested = is_string( $suggested ) ? $suggested : '';
        $error     = get_post_meta( $attachment_id, '_alttexter_last_error', true );
        $error     = is_string( $error ) ? $error : '';
        $thumb     = wp_get_attachment_image( $attachment_id, array( 60, 60 ), true, array( 'class' => 'alttexter-review-thumb' ) );

        echo '<tr data-attachment-id="' . esc_attr( (string) $attachment_id ) . '">';
        echo '<th scope="row" class="check-column">';
        printf(
            '<input type="checkbox" class="alttexter-row-check" value="%s" />',
            esc_attr( (string) $attachment_id )
        );
        echo '</th><td class="column-thumb">' . ( is_string( $thumb ) ? wp_kses_post( $thumb ) : '' ) . '</td>';
        echo '<td class="column-filename"><span class="alttexter-review-filename">' . esc_html( $filename ) . '</span>';
        if ( '' !== $dims ) {
            echo '<br /><span class="description">' . esc_html( $dims ) . '</span>';
        }
        echo '</td><td class="column-suggestion">';
        printf(
            '<textarea class="alttexter-suggestion-field large-text" rows="2" data-attachment-id="%s">%s</textarea>',
            esc_attr( (string) $attachment_id ),
            esc_textarea( $suggested )
        );
        if ( '' !== $error ) {
            echo '<p class="description alttexter-row-error is-error">' . esc_html( $error ) . '</p>';
        }
        echo '</td><td class="column-actions">';
        echo '<button type="button" class="button button-primary alttexter-approve-row"';
        if ( '' === trim( $suggested ) ) {
            echo ' disabled="disabled"';
        }
        echo ' data-attachment-id="' . esc_attr( (string) $attachment_id ) . '">' . esc_html__( 'Approve', 'alttexter' ) . '</button> ';
        echo '<button type="button" class="button alttexter-discard-row" data-attachment-id="' . esc_attr( (string) $attachment_id ) . '">' . esc_html__( 'Discard', 'alttexter' ) . '</button>';
        echo '</td></tr>';
    }

    /**
     * Recent approved images grid.
     */
    private function render_recent_grid() {
        if ( ! class_exists( 'AltTexter_Usage' ) ) {
            echo '<p class="description">' . esc_html__( 'No recent generations yet.', 'alttexter' ) . '</p>';
            return;
        }

        $logs = array_slice( AltTexter_Usage::recent_logs(), 0, 9 );
        if ( ! $logs ) {
            echo '<p class="description">' . esc_html__( 'No recent generations yet.', 'alttexter' ) . '</p>';
            return;
        }

        echo '<ul class="alttexter-review-recent-list">';
        foreach ( $logs as $row ) {
            $id = isset( $row['attachment_id'] ) ? (int) $row['attachment_id'] : 0;
            if ( $id <= 0 ) {
                continue;
            }
            $alt = isset( $row['alt_text'] ) && is_string( $row['alt_text'] ) ? $row['alt_text'] : '';
            $img = wp_get_attachment_image( $id, 'thumbnail', true, array( 'class' => 'alttexter-recent-thumb' ) );
            echo '<li><figure>';
            if ( is_string( $img ) ) {
                echo wp_kses_post( $img );
            }
            echo '<figcaption>' . esc_html( wp_html_excerpt( $alt, 80, '…' ) ) . '</figcaption></figure></li>';
        }
        echo '</ul>';
    }

    /**
     * Return recent grid HTML for AJAX refresh.
     */
    public function ajax_review_recent() {
        check_ajax_referer( 'alttexter_review', 'security' );
        if ( ! current_user_can( 'upload_files' ) ) {
            wp_send_json_error( array( 'message' => __( 'Not allowed.', 'alttexter' ) ), 403 );
        }

        ob_start();
        $this->render_recent_grid();
        wp_send_json_success( array( 'html' => ob_get_clean() ) );
    }

    /**
     * Persist auto-apply from the review screen.
     */
    public function ajax_review_auto_apply() {
        check_ajax_referer( 'alttexter_review', 'security' );
        if ( ! current_user_can( 'manage_options' ) || ! self::can_toggle_auto_apply() ) {
            wp_send_json_error( array( 'message' => __( 'Not allowed.', 'alttexter' ) ), 403 );
        }

        $value = isset( $_POST['enabled'] ) && '1' === (string) wp_unslash( $_POST['enabled'] ) ? '1' : '0';
        $value = class_exists( 'AltTexter_Pro_Settings' )
            ? AltTexter_Pro_Settings::sanitize_auto_apply_value( $value )
            : ( AltTexter_Settings::is_truthy( $value ) ? '1' : '0' );
        update_option( 'alttexter_auto_apply', $value, false );

        wp_send_json_success( array( 'enabled' => '1' === $value ) );
    }

    /**
     * Chunked generation for the review queue.
     */
    public function ajax_review_generate() {
        check_ajax_referer( 'alttexter_review', 'security' );
        if ( ! current_user_can( 'upload_files' ) ) {
            wp_send_json_error( array( 'message' => __( 'Not allowed.', 'alttexter' ) ), 403 );
        }

        $batch = isset( $_POST['batch_size'] ) ? absint( wp_unslash( $_POST['batch_size'] ) ) : self::BATCH_SIZE;
        $batch = max( 1, min( 10, $batch ) );

        $exclude              = self::parse_id_list( 'exclude' );
        $only_ids             = self::parse_id_list( 'attachment_ids' );
        $skip_with_suggestion = ! empty( $_POST['only_without_suggestion'] );

        $auto_apply = self::is_auto_apply_enabled();
        if ( self::can_toggle_auto_apply() && current_user_can( 'manage_options' ) && isset( $_POST['auto_apply'] ) ) {
            $auto_apply = filter_var( wp_unslash( $_POST['auto_apply'] ), FILTER_VALIDATE_BOOLEAN );
        } else {
            $auto_apply = self::is_auto_apply_enabled();
        }

        if ( $only_ids ) {
            $ids = self::filter_pending_ids( $only_ids, $exclude, $skip_with_suggestion, $batch );
        } elseif ( $skip_with_suggestion ) {
            $ids = self::query_missing_without_suggestion( $batch, $exclude );
        } else {
            $ids = self::query_missing_alt_ids( $batch, $exclude );
        }

        $results     = array();
        $processed   = 0;
        $new_exclude = $exclude;
        $quota_hit   = false;

        foreach ( $ids as $attachment_id ) {
            if ( ! current_user_can( 'edit_post', $attachment_id ) ) {
                $new_exclude[] = $attachment_id;
                $results[]     = array(
                    'id'      => $attachment_id,
                    'ok'      => false,
                    'message' => __( 'Skipped: no permission.', 'alttexter' ),
                );
                continue;
            }

            $result = $auto_apply
                ? AltTexter_API::generate_alt_text( $attachment_id, 20 )
                : AltTexter_Review::suggest_alt_text( $attachment_id, 20 );

            if ( is_wp_error( $result ) ) {
                $new_exclude[] = $attachment_id;
                $results[]     = array(
                    'id'      => $attachment_id,
                    'ok'      => false,
                    'message' => $result->get_error_message(),
                );
                if ( 'quota_exceeded' === $result->get_error_code() ) {
                    $quota_hit = true;
                    break;
                }
                continue;
            }

            ++$processed;
            $results[] = array(
                'id'         => $attachment_id,
                'ok'         => true,
                'alt_text'   => $result,
                'auto_apply' => $auto_apply,
            );
        }

        $new_exclude = array_values( array_unique( $new_exclude ) );
        $remaining   = self::count_targets_for_generate( $only_ids, $new_exclude, $skip_with_suggestion );
        $done        = $quota_hit || 0 === $remaining || 0 === count( $ids );

        wp_send_json_success(
            array(
                'processed'  => $processed,
                'remaining'  => $remaining,
                'exclude'    => $new_exclude,
                'results'    => $results,
                'done'       => $done,
                'quota'      => $quota_hit,
                'auto_apply' => $auto_apply,
            )
        );
    }

    /**
     * Approve one or many pending suggestions.
     */
    public function ajax_review_approve() {
        check_ajax_referer( 'alttexter_review', 'security' );
        if ( ! current_user_can( 'upload_files' ) ) {
            wp_send_json_error( array( 'message' => __( 'Not allowed.', 'alttexter' ) ), 403 );
        }

        $items = self::parse_approve_payload();
        if ( ! $items ) {
            wp_send_json_error( array( 'message' => __( 'Nothing to approve.', 'alttexter' ) ), 400 );
        }

        $approved = array();
        $errors   = array();

        foreach ( $items as $item ) {
            $id = (int) $item['id'];
            if ( $id <= 0 || ! current_user_can( 'edit_post', $id ) ) {
                $errors[] = array( 'id' => $id, 'message' => __( 'Not allowed.', 'alttexter' ) );
                continue;
            }
            $result = AltTexter_Review::approve_suggestion( $id, $item['text'] );
            if ( is_wp_error( $result ) ) {
                $errors[] = array( 'id' => $id, 'message' => $result->get_error_message() );
                continue;
            }
            $approved[] = $id;
        }

        wp_send_json_success(
            array(
                'approved' => $approved,
                'errors'   => $errors,
            )
        );
    }

    /**
     * Discard pending suggestions.
     */
    public function ajax_review_discard() {
        check_ajax_referer( 'alttexter_review', 'security' );
        if ( ! current_user_can( 'upload_files' ) ) {
            wp_send_json_error( array( 'message' => __( 'Not allowed.', 'alttexter' ) ), 403 );
        }

        $ids = self::parse_id_list( 'attachment_ids' );
        if ( ! $ids ) {
            $id = isset( $_POST['attachment_id'] ) ? absint( wp_unslash( $_POST['attachment_id'] ) ) : 0;
            if ( $id > 0 ) {
                $ids = array( $id );
            }
        }
        if ( ! $ids ) {
            wp_send_json_error( array( 'message' => __( 'Nothing to discard.', 'alttexter' ) ), 400 );
        }

        $discarded = array();
        foreach ( $ids as $id ) {
            if ( ! current_user_can( 'edit_post', $id ) ) {
                continue;
            }
            $result = AltTexter_Review::discard_suggestion( $id );
            if ( ! is_wp_error( $result ) ) {
                $discarded[] = $id;
            }
        }

        wp_send_json_success( array( 'discarded' => $discarded ) );
    }

    /**
     * @param string $key POST array key.
     * @return int[]
     */
    private static function parse_id_list( $key ) {
        if ( ! isset( $_POST[ $key ] ) || ! is_array( $_POST[ $key ] ) ) {
            return array();
        }
        return array_values(
            array_unique(
                array_filter( array_map( 'absint', wp_unslash( $_POST[ $key ] ) ) )
            )
        );
    }

    /**
     * @return array<int, array{id: int, text: string}>
     */
    private static function parse_approve_payload() {
        $items = array();
        if ( isset( $_POST['items'] ) && is_array( $_POST['items'] ) ) {
            foreach ( wp_unslash( $_POST['items'] ) as $raw ) {
                if ( ! is_array( $raw ) ) {
                    continue;
                }
                $id   = isset( $raw['id'] ) ? absint( $raw['id'] ) : 0;
                $text = isset( $raw['text'] ) && is_string( $raw['text'] ) ? $raw['text'] : '';
                if ( $id > 0 ) {
                    $items[] = array( 'id' => $id, 'text' => $text );
                }
            }
            return $items;
        }

        $id   = isset( $_POST['attachment_id'] ) ? absint( wp_unslash( $_POST['attachment_id'] ) ) : 0;
        $text = isset( $_POST['alt_text'] ) ? wp_unslash( (string) $_POST['alt_text'] ) : '';
        if ( $id > 0 ) {
            $items[] = array( 'id' => $id, 'text' => $text );
        }

        return $items;
    }

    /**
     * @param int[] $only_ids             Restrict to these IDs when non-empty.
     * @param int[] $exclude              Skip these IDs.
     * @param bool  $skip_with_suggestion Skip rows that already have a suggestion.
     * @return int
     */
    private static function count_targets_for_generate( $only_ids, $exclude, $skip_with_suggestion ) {
        if ( $only_ids ) {
            return count( self::filter_pending_ids( $only_ids, $exclude, $skip_with_suggestion, 10000 ) );
        }
        if ( $skip_with_suggestion ) {
            return self::count_missing_without_suggestion( $exclude );
        }
        return self::count_missing_alt( $exclude );
    }

    /**
     * @param int[] $only_ids Allowed attachment IDs.
     * @param int[] $exclude  Excluded IDs.
     * @param bool  $skip_with_suggestion Skip when suggestion exists.
     * @param int   $limit    Max rows.
     * @return int[]
     */
    private static function filter_pending_ids( $only_ids, $exclude, $skip_with_suggestion, $limit ) {
        $out = array();
        foreach ( $only_ids as $id ) {
            if ( in_array( $id, $exclude, true ) ) {
                continue;
            }
            if ( ! self::is_missing_alt( $id ) ) {
                continue;
            }
            if ( $skip_with_suggestion && self::has_suggestion( $id ) ) {
                continue;
            }
            $out[] = $id;
            if ( count( $out ) >= $limit ) {
                break;
            }
        }
        return $out;
    }

    /**
     * @param int $attachment_id Attachment ID.
     * @return bool
     */
    private static function is_missing_alt( $attachment_id ) {
        $existing = get_post_meta( (int) $attachment_id, '_wp_attachment_image_alt', true );
        return ! ( is_string( $existing ) && '' !== trim( $existing ) );
    }

    /**
     * @param int $attachment_id Attachment ID.
     * @return bool
     */
    private static function has_suggestion( $attachment_id ) {
        $suggested = get_post_meta( (int) $attachment_id, AltTexter_Review::SUGGESTED_META, true );
        return is_string( $suggested ) && '' !== trim( $suggested );
    }

    /**
     * @param int[] $exclude Attachment IDs to ignore (failed this run).
     * @return int
     */
    public static function count_missing_alt( $exclude = array() ) {
        $args = array(
            'post_type'              => 'attachment',
            'post_status'            => 'inherit',
            'post_mime_type'         => 'image',
            'posts_per_page'         => 1,
            'fields'                 => 'ids',
            'no_found_rows'          => false,
            'meta_query'             => self::missing_alt_meta_query(),
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        );
        if ( $exclude ) {
            $args['post__not_in'] = array_map( 'intval', $exclude );
        }

        $q = new WP_Query( $args );
        return (int) $q->found_posts;
    }

    /**
     * @param int   $limit   Batch size.
     * @param int[] $exclude Failed IDs to skip.
     * @return int[]
     */
    public static function query_missing_alt_ids( $limit, $exclude = array() ) {
        $args = array(
            'post_type'              => 'attachment',
            'post_status'            => 'inherit',
            'post_mime_type'         => 'image',
            'posts_per_page'         => (int) $limit,
            'fields'                 => 'ids',
            'orderby'                => 'ID',
            'order'                  => 'ASC',
            'no_found_rows'          => true,
            'meta_query'             => self::missing_alt_meta_query(),
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        );
        if ( $exclude ) {
            $args['post__not_in'] = array_map( 'intval', $exclude );
        }

        $q = new WP_Query( $args );
        return array_map( 'intval', $q->posts );
    }

    /**
     * @param int $limit  Page size.
     * @param int $offset SQL offset.
     * @return int[]
     */
    public static function query_missing_alt_ids_paged( $limit, $offset = 0 ) {
        $args = array(
            'post_type'              => 'attachment',
            'post_status'            => 'inherit',
            'post_mime_type'         => 'image',
            'posts_per_page'         => (int) $limit,
            'offset'                 => max( 0, (int) $offset ),
            'fields'                 => 'ids',
            'orderby'                => 'ID',
            'order'                  => 'ASC',
            'no_found_rows'          => true,
            'meta_query'             => self::missing_alt_meta_query(),
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        );

        $q = new WP_Query( $args );
        return array_map( 'intval', $q->posts );
    }

    /**
     * @param int   $limit   Batch size.
     * @param int[] $exclude Failed IDs to skip.
     * @return int[]
     */
    public static function query_missing_without_suggestion( $limit, $exclude = array() ) {
        $args = array(
            'post_type'              => 'attachment',
            'post_status'            => 'inherit',
            'post_mime_type'         => 'image',
            'posts_per_page'         => (int) $limit,
            'fields'                 => 'ids',
            'orderby'                => 'ID',
            'order'                  => 'ASC',
            'no_found_rows'          => true,
            'meta_query'             => self::missing_without_suggestion_meta_query(),
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        );
        if ( $exclude ) {
            $args['post__not_in'] = array_map( 'intval', $exclude );
        }

        $q = new WP_Query( $args );
        return array_map( 'intval', $q->posts );
    }

    /**
     * @param int[] $exclude Attachment IDs to ignore.
     * @return int
     */
    public static function count_missing_without_suggestion( $exclude = array() ) {
        $args = array(
            'post_type'              => 'attachment',
            'post_status'            => 'inherit',
            'post_mime_type'         => 'image',
            'posts_per_page'         => 1,
            'fields'                 => 'ids',
            'no_found_rows'          => false,
            'meta_query'             => self::missing_without_suggestion_meta_query(),
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        );
        if ( $exclude ) {
            $args['post__not_in'] = array_map( 'intval', $exclude );
        }

        $q = new WP_Query( $args );
        return (int) $q->found_posts;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function missing_alt_meta_query() {
        return array(
            'relation' => 'OR',
            array(
                'key'     => '_wp_attachment_image_alt',
                'compare' => 'NOT EXISTS',
            ),
            array(
                'key'     => '_wp_attachment_image_alt',
                'value'   => '',
                'compare' => '=',
            ),
        );
    }

    /**
     * Missing published alt and no stored suggestion.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function missing_without_suggestion_meta_query() {
        return array(
            'relation' => 'AND',
            self::missing_alt_meta_query(),
            array(
                'relation' => 'OR',
                array(
                    'key'     => AltTexter_Review::SUGGESTED_META,
                    'compare' => 'NOT EXISTS',
                ),
                array(
                    'key'     => AltTexter_Review::SUGGESTED_META,
                    'value'   => '',
                    'compare' => '=',
                ),
            ),
        );
    }
}
