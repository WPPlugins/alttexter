<?php
/**
 * Option names and helpers.
 *
 * @package AltTexter
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Canonical option names used by the plugin.
 */
class AltTexter_Settings {

    /** @deprecated Legacy BYOK option; kept only so migration/uninstall can clean it up. */
    public const OPENAI_API_KEY = 'alttexter_openai_api_key';
    public const SITE_TOKEN     = 'alttexter_site_token';
    public const API_BASE_URL   = 'alttexter_api_base_url';

    public const DEFAULT_API_BASE_URL = 'https://api.aixplugins.com';

    /** Local mirror of server-side usage (display only). */
    public const MONTHLY_USAGE     = 'alttexter_monthly_usage';
    public const RECENT_LOGS       = 'alttexter_recent_logs';
    public const OPTIONS_MIGRATED  = 'alttexter_options_migrated';
    public const LEGACY_NOTICE_SET = 'alttexter_legacy_key_notice_set';

    /**
     * Site-local option value.
     *
     * @param string $name    Option name.
     * @param mixed  $default Default when missing.
     * @return mixed
     */
    public static function get_local( $name, $default = false ) {
        return get_option( $name, $default );
    }

    /**
     * Normalize WP-style checkbox / flag storage.
     *
     * @param mixed $value Stored or submitted value.
     * @return bool
     */
    public static function is_truthy( $value ) {
        return '1' === $value || 1 === $value || true === $value;
    }

    /**
     * Hosted API base URL (no trailing slash).
     *
     * @return string
     */
    public static function api_base_url() {
        $url = get_option( self::API_BASE_URL, '' );
        if ( ! is_string( $url ) || '' === trim( $url ) ) {
            $url = self::DEFAULT_API_BASE_URL;
        }

        return rtrim( trim( $url ), '/' );
    }

    /**
     * Option names removed on uninstall (per site).
     *
     * Includes options written by older versions and by the AltTexter Pro
     * add-on so that uninstalling AltTexter leaves no plugin data behind.
     *
     * @return string[]
     */
    public static function deletable_option_names() {
        return array(
            self::OPENAI_API_KEY,
            self::SITE_TOKEN,
            self::API_BASE_URL,
            self::MONTHLY_USAGE,
            self::RECENT_LOGS,
            self::OPTIONS_MIGRATED,
            self::LEGACY_NOTICE_SET,
            'alttexter_auto_on_upload',
            'alttexter_auto_apply',
            'alttexter_custom_prompt',
            'alttexter_weekly_fixed',
            'alttexter_audit_cache',
            'alttexter_white_label',
            'alttexter_badge_enabled',
            'alttexter_badge_label',
            'alttexter_weekly_report',
            'alttexter_weekly_report_email',
        );
    }

    /**
     * Network-level option names removed on multisite uninstall.
     *
     * @return string[]
     */
    public static function deletable_network_option_names() {
        return array(
            'alttexter_network_inherit',
            'alttexter_auto_on_upload',
            'alttexter_auto_apply',
            'alttexter_custom_prompt',
            'alttexter_white_label',
            'alttexter_badge_enabled',
            'alttexter_badge_label',
            'alttexter_weekly_report',
            'alttexter_weekly_report_email',
        );
    }
}
