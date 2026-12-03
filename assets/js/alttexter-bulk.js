/**
 * Alt text review queue (Media → AltTexter Bulk).
 */
( function ( $ ) {
    'use strict';

    if ( typeof window.alttexterBulk === 'undefined' ) {
        return;
    }

    var running = false;
    var stopRequested = false;
    var exclude = [];
    var processed = 0;
    var initialRemaining = 0;
    var generateOptions = null;

    var $generateAll = $( '#alttexter-review-generate-all' );
    var $stop = $( '#alttexter-bulk-stop' );
    var $status = $( '#alttexter-bulk-status' );
    var $bar = $( '#alttexter-bulk-bar' );
    var $progress = $( '.alttexter-review-progress, .alttexter-bulk-progress' );
    var $intro = $( '#alttexter-review-intro' );
    var $autoApply = $( '#alttexter-review-auto-apply' );
    var $recent = $( '#alttexter-review-recent' );

    function isAutoApply() {
        return $autoApply.length && $autoApply.is( ':checked' );
    }

    function setStatus( message, state ) {
        $status.removeClass( 'is-error is-success is-busy' );
        if ( state ) {
            $status.addClass( 'is-' + state );
        }
        $status.text( message || '' );
    }

    function setProgress( remaining ) {
        if ( initialRemaining <= 0 ) {
            $bar.css( 'width', '100%' );
            $progress.attr( 'aria-valuenow', 100 );
            return;
        }
        var done = Math.max( 0, initialRemaining - remaining );
        var pct = Math.min( 100, Math.round( ( done / initialRemaining ) * 100 ) );
        $bar.css( 'width', pct + '%' );
        $progress.attr( 'aria-valuenow', pct );
    }

    function updateIntro() {
        if ( ! $intro.length ) {
            return;
        }
        if ( isAutoApply() ) {
            $intro.text( 'Generating spends a credit and publishes alt text immediately.' );
        } else {
            $intro.text( 'Generating spends a credit. Approving does not use another credit.' );
        }
    }

    function refreshRecent() {
        $.ajax( {
            url: alttexterBulk.ajaxUrl,
            method: 'POST',
            dataType: 'json',
            data: {
                action: 'alttexter_review_recent',
                security: alttexterBulk.nonce
            }
        } ).done( function ( response ) {
            if ( response && response.success && response.data && response.data.html ) {
                $recent.html( response.data.html );
            }
        } );
    }

    function rowForId( id ) {
        return $( 'tr[data-attachment-id="' + id + '"]' );
    }

    function fieldForId( id ) {
        return $( '.alttexter-suggestion-field[data-attachment-id="' + id + '"]' );
    }

    function toggleApproveButton( $field ) {
        var $row = $field.closest( 'tr' );
        var hasText = $.trim( $field.val() ) !== '';
        $row.find( '.alttexter-approve-row' ).prop( 'disabled', ! hasText );
    }

    function applyGenerateResults( results, autoApply ) {
        if ( ! $.isArray( results ) ) {
            return;
        }
        var removed = false;
        results.forEach( function ( row ) {
            if ( ! row || ! row.id ) {
                return;
            }
            if ( ! row.ok ) {
                var $r = rowForId( row.id );
                if ( row.message && $r.length ) {
                    $r.find( '.alttexter-row-error' ).remove();
                    $r.find( '.column-suggestion' ).append(
                        $( '<p class="description alttexter-row-error is-error">' ).text( row.message )
                    );
                }
                return;
            }
            if ( autoApply || row.auto_apply ) {
                rowForId( row.id ).remove();
                removed = true;
            } else {
                var $field = fieldForId( row.id );
                $field.val( row.alt_text || '' );
                toggleApproveButton( $field );
                rowForId( row.id ).find( '.alttexter-row-error' ).remove();
            }
        } );
        if ( removed ) {
            refreshRecent();
        }
    }

    function finishGenerate( message, state ) {
        running = false;
        stopRequested = false;
        generateOptions = null;
        $generateAll.prop( 'disabled', false );
        $stop.prop( 'disabled', true );
        setStatus( message, state || 'success' );
    }

    function generateStep() {
        if ( stopRequested || ! generateOptions ) {
            finishGenerate( alttexterBulk.i18n.stopped, 'busy' );
            return;
        }

        var payload = {
            action: 'alttexter_review_generate',
            security: alttexterBulk.nonce,
            batch_size: alttexterBulk.batchSize,
            exclude: exclude,
            auto_apply: isAutoApply() ? 1 : 0
        };

        if ( generateOptions.onlyWithoutSuggestion ) {
            payload.only_without_suggestion = 1;
        }
        if ( generateOptions.attachmentIds && generateOptions.attachmentIds.length ) {
            payload.attachment_ids = generateOptions.attachmentIds;
        }

        $.ajax( {
            url: alttexterBulk.ajaxUrl,
            method: 'POST',
            dataType: 'json',
            data: payload
        } ).done( function ( response ) {
            if ( ! response || ! response.success || ! response.data ) {
                finishGenerate( alttexterBulk.i18n.error, 'error' );
                return;
            }

            var data = response.data;
            processed += data.processed || 0;
            if ( $.isArray( data.exclude ) ) {
                exclude = data.exclude;
            }
            applyGenerateResults( data.results, data.auto_apply );
            setProgress( data.remaining || 0 );
            setStatus(
                alttexterBulk.i18n.running + ' ' + processed + ' done, ' + ( data.remaining || 0 ) + ' remaining.',
                'busy'
            );

            if ( data.quota ) {
                finishGenerate( alttexterBulk.i18n.quota, 'error' );
                return;
            }
            if ( data.done || stopRequested ) {
                finishGenerate( alttexterBulk.i18n.done + ' (' + processed + ')', 'success' );
                return;
            }
            generateStep();
        } ).fail( function () {
            finishGenerate( alttexterBulk.i18n.error, 'error' );
        } );
    }

    function startGenerate( options ) {
        if ( running ) {
            return;
        }
        running = true;
        stopRequested = false;
        exclude = [];
        processed = 0;
        generateOptions = options || { onlyWithoutSuggestion: true };
        $generateAll.prop( 'disabled', true );
        $stop.prop( 'disabled', false );
        setStatus( alttexterBulk.i18n.starting, 'busy' );

        if ( generateOptions.attachmentIds && generateOptions.attachmentIds.length ) {
            initialRemaining = generateOptions.attachmentIds.length;
        } else {
            initialRemaining = 9999;
        }

        setProgress( initialRemaining );
        generateStep();
    }

    function selectedIds() {
        return $( '.alttexter-row-check:checked' ).map( function () {
            return parseInt( $( this ).val(), 10 );
        } ).get();
    }

    function approveIds( items ) {
        $.ajax( {
            url: alttexterBulk.ajaxUrl,
            method: 'POST',
            dataType: 'json',
            data: {
                action: 'alttexter_review_approve',
                security: alttexterBulk.nonce,
                items: items
            }
        } ).done( function ( response ) {
            if ( ! response || ! response.success || ! response.data ) {
                setStatus( alttexterBulk.i18n.error, 'error' );
                return;
            }
            ( response.data.approved || [] ).forEach( function ( id ) {
                rowForId( id ).remove();
            } );
            refreshRecent();
            setStatus( alttexterBulk.i18n.approveSuccess, 'success' );
        } ).fail( function () {
            setStatus( alttexterBulk.i18n.error, 'error' );
        } );
    }

    function discardIds( ids ) {
        $.ajax( {
            url: alttexterBulk.ajaxUrl,
            method: 'POST',
            dataType: 'json',
            data: {
                action: 'alttexter_review_discard',
                security: alttexterBulk.nonce,
                attachment_ids: ids
            }
        } ).done( function ( response ) {
            if ( ! response || ! response.success ) {
                setStatus( alttexterBulk.i18n.error, 'error' );
                return;
            }
            ( response.data.discarded || [] ).forEach( function ( id ) {
                var $field = fieldForId( id );
                $field.val( '' );
                toggleApproveButton( $field );
            } );
            setStatus( alttexterBulk.i18n.discardSuccess, 'success' );
        } ).fail( function () {
            setStatus( alttexterBulk.i18n.error, 'error' );
        } );
    }

    $generateAll.on( 'click', function () {
        startGenerate( { onlyWithoutSuggestion: true } );
    } );

    $stop.on( 'click', function () {
        stopRequested = true;
        $stop.prop( 'disabled', true );
    } );

    $( '#alttexter-select-all' ).on( 'change', function () {
        $( '.alttexter-row-check' ).prop( 'checked', $( this ).is( ':checked' ) );
    } );

    $( '#alttexter-bulk-apply' ).on( 'click', function () {
        var action = $( '#alttexter-bulk-action' ).val();
        var ids = selectedIds();
        if ( ! action ) {
            return;
        }
        if ( ! ids.length ) {
            setStatus( alttexterBulk.i18n.selectImages, 'error' );
            return;
        }
        if ( action === 'generate' ) {
            startGenerate( { attachmentIds: ids, onlyWithoutSuggestion: false } );
        } else if ( action === 'approve' ) {
            var items = ids.map( function ( id ) {
                return { id: id, text: fieldForId( id ).val() };
            } ).filter( function ( item ) {
                return $.trim( item.text ) !== '';
            } );
            if ( ! items.length ) {
                setStatus( alttexterBulk.i18n.approveEmpty, 'error' );
                return;
            }
            approveIds( items );
        } else if ( action === 'discard' ) {
            discardIds( ids );
        }
    } );

    $( document ).on( 'input', '.alttexter-suggestion-field', function () {
        toggleApproveButton( $( this ) );
    } );

    $( document ).on( 'click', '.alttexter-approve-row', function () {
        var id = parseInt( $( this ).data( 'attachment-id' ), 10 );
        var text = fieldForId( id ).val();
        if ( $.trim( text ) === '' ) {
            setStatus( alttexterBulk.i18n.approveEmpty, 'error' );
            return;
        }
        approveIds( [ { id: id, text: text } ] );
    } );

    $( document ).on( 'click', '.alttexter-discard-row', function () {
        discardIds( [ parseInt( $( this ).data( 'attachment-id' ), 10 ) ] );
    } );

    $autoApply.on( 'change', function () {
        updateIntro();
        $.ajax( {
            url: alttexterBulk.ajaxUrl,
            method: 'POST',
            dataType: 'json',
            data: {
                action: 'alttexter_review_auto_apply',
                security: alttexterBulk.nonce,
                enabled: $( this ).is( ':checked' ) ? 1 : 0
            }
        } );
    } );

    updateIntro();
}( jQuery ) );
