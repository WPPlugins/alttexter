/**
 * Agency audit scanner UI (Media → AltTexter Audit).
 * Enqueued by AltTexter_Audit::enqueue_assets as alttexter-audit.
 * No prior audit JS. User: "go with phase 3"
 */
( function ( $ ) {
    'use strict';

    if ( typeof window.alttexterAudit === 'undefined' ) {
        return;
    }

    var $status = $( '#alttexter-audit-status' );
    var $refresh = $( '#alttexter-audit-refresh' );
    var $fix = $( '#alttexter-audit-fix' );
    var running = false;

    function setStatus( message, state ) {
        $status.removeClass( 'is-error is-success is-busy' );
        if ( state ) {
            $status.addClass( 'is-' + state );
        }
        $status.text( message || '' );
    }

    function refreshScore( report ) {
        if ( ! report || typeof report.score === 'undefined' ) {
            return;
        }
        var score = report.score;
        var missing = report.missing_count || 0;
        var total = report.total || 0;
        var text = missing + ' of ' + total + ' images are missing alt text.';
        var $block = $( '.alttexter-health-score' );
        $block.css( '--altx-score', score );
        $block.find( '.alttexter-score-value' ).html(
            score + '<span class="alttexter-score-unit">%</span>'
        );
        $block.find( '.alttexter-score-detail-text' ).text( text );
        $fix.prop( 'disabled', ! missing );
    }

    $refresh.on( 'click', function () {
        if ( running ) {
            return;
        }
        running = true;
        setStatus( alttexterAudit.i18n.refreshing, 'busy' );
        $.post( alttexterAudit.ajaxUrl, {
            action: 'alttexter_audit_refresh',
            security: alttexterAudit.nonce
        } ).done( function ( response ) {
            if ( ! response || ! response.success ) {
                setStatus( alttexterAudit.i18n.error, 'error' );
                return;
            }
            refreshScore( response.data );
            setStatus( alttexterAudit.i18n.done, 'success' );
            window.location.reload();
        } ).fail( function () {
            setStatus( alttexterAudit.i18n.error, 'error' );
        } ).always( function () {
            running = false;
        } );
    } );

    $fix.on( 'click', function () {
        if ( running ) {
            return;
        }
        if ( alttexterAudit.canFixAll === false ) {
            setStatus( alttexterAudit.i18n.fixLocked || alttexterAudit.i18n.error, 'error' );
            return;
        }
        running = true;
        $fix.prop( 'disabled', true );
        $refresh.prop( 'disabled', true );
        setStatus( alttexterAudit.i18n.fixing, 'busy' );

        var exclude = [];
        var fixed = 0;

        function step() {
            $.post( alttexterAudit.ajaxUrl, {
                action: 'alttexter_audit_fix_step',
                security: alttexterAudit.nonce,
                exclude: exclude
            } ).done( function ( response ) {
                if ( ! response || ! response.success || ! response.data ) {
                    setStatus( alttexterAudit.i18n.error, 'error' );
                    running = false;
                    $refresh.prop( 'disabled', false );
                    return;
                }
                var data = response.data;
                fixed += data.processed || 0;
                if ( $.isArray( data.exclude ) ) {
                    exclude = data.exclude;
                }
                refreshScore( data.report );
                setStatus( alttexterAudit.i18n.fixing + ' ' + fixed + ' fixed, ' + ( data.remaining || 0 ) + ' remaining.', 'busy' );

                if ( data.quota ) {
                    setStatus( alttexterAudit.i18n.quota, 'error' );
                    running = false;
                    $refresh.prop( 'disabled', false );
                    return;
                }
                if ( data.done ) {
                    setStatus( alttexterAudit.i18n.done + ' (' + fixed + ')', 'success' );
                    running = false;
                    $refresh.prop( 'disabled', false );
                    window.location.reload();
                    return;
                }
                step();
            } ).fail( function () {
                setStatus( alttexterAudit.i18n.error, 'error' );
                running = false;
                $refresh.prop( 'disabled', false );
            } );
        }

        step();
    } );
}( jQuery ) );
