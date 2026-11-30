/**
 * Media Library controls for single-image alt text generation.
 */
( function ( $ ) {
    'use strict';

    if ( typeof window.alttexterMedia === 'undefined' ) {
        return;
    }

    /**
     * @param {JQuery} $status
     * @param {string} message
     * @param {string} state error|success|busy
     */
    function setStatus( $status, message, state ) {
        if ( ! $status || ! $status.length ) {
            return;
        }
        $status.removeClass( 'is-error is-success is-busy' );
        if ( state ) {
            $status.addClass( 'is-' + state );
        }
        $status.text( message || '' );
    }

    function speak( message ) {
        if ( window.wp && wp.a11y && typeof wp.a11y.speak === 'function' ) {
            wp.a11y.speak( message );
        }
    }

    /**
     * @param {number} attachmentId
     * @return {JQuery.jqXHR}
     */
    function requestGeneration( attachmentId ) {
        return $.ajax( {
            url: alttexterMedia.ajaxUrl,
            method: 'POST',
            dataType: 'json',
            data: {
                action: 'alttexter_generate_single',
                security: alttexterMedia.nonce,
                attachment_id: attachmentId
            }
        } );
    }

    /**
     * @param {JQuery} $control
     * @param {JQuery} $status
     * @param {number} attachmentId
     * @param {function(string): void} onSuccess
     */
    function requestAlt( $control, $status, attachmentId, onSuccess ) {
        if ( ! attachmentId || $control.data( 'alttexterBusy' ) ) {
            return;
        }

        var originalText = $control.text();
        $control.data( 'alttexterBusy', true ).attr( 'aria-busy', 'true' ).addClass( 'is-busy' );
        if ( $control.is( 'button, input' ) ) {
            $control.prop( 'disabled', true );
        }
        $control.text( alttexterMedia.i18n.generating );
        setStatus( $status, alttexterMedia.i18n.generating, 'busy' );
        speak( alttexterMedia.i18n.generating );

        requestGeneration( attachmentId ).done( function ( response ) {
            var message = alttexterMedia.i18n.error;
            if ( response && response.data && response.data.message ) {
                message = response.data.message;
            }
            if ( ! response || ! response.success || ! response.data || ! response.data.alt_text ) {
                setStatus( $status, message, 'error' );
                speak( message );
                return;
            }

            setStatus( $status, response.data.alt_text, 'success' );
            speak( response.data.alt_text );
            if ( typeof onSuccess === 'function' ) {
                onSuccess( response.data.alt_text );
            }
        } ).fail( function ( xhr ) {
            var message = alttexterMedia.i18n.error;
            if ( xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message ) {
                message = xhr.responseJSON.data.message;
            }
            setStatus( $status, message, 'error' );
            speak( message );
        } ).always( function () {
            $control.data( 'alttexterBusy', false ).attr( 'aria-busy', 'false' ).removeClass( 'is-busy' ).text( originalText );
            if ( $control.is( 'button, input' ) ) {
                $control.prop( 'disabled', false );
            }
        } );
    }

    /**
     * Keep the backbone attachment and the sidebar input in sync.
     *
     * @param {object} view
     * @param {JQuery} $alt
     * @param {string} altText
     */
    function applyAltToView( view, $alt, altText ) {
        var $input = $alt.find( 'input, textarea' ).first();
        if ( view && view.model && typeof view.model.set === 'function' ) {
            view.model.set( 'alt', altText );
        }
        if ( $input.length ) {
            $input.val( altText ).trigger( 'change' );
        }
        var nonces = view && view.model && typeof view.model.get === 'function' ? view.model.get( 'nonces' ) : null;
        if ( view && view.model && nonces && nonces.update && typeof view.model.save === 'function' ) {
            view.model.save();
        }
    }

    /**
     * @param {object} view Media details view.
     */
    function injectIntoView( view ) {
        if ( ! view || ! view.model || typeof view.model.get !== 'function' ) {
            return;
        }
        if ( view.model.get( 'type' ) !== 'image' ) {
            return;
        }

        var $alt = view.$el.find( '.setting[data-setting="alt"]' ).first();
        if ( ! $alt.length || view.$el.find( '.alttexter-generate-wrap' ).length ) {
            return;
        }

        var attachmentId = parseInt( view.model.get( 'id' ), 10 );
        if ( ! attachmentId ) {
            return;
        }

        var $wrap = $( '<div>', { 'class': 'alttexter-generate-wrap' } );
        var $button = $( '<button>', {
            type: 'button',
            'class': 'button button-secondary alttexter-generate-alt',
            text: alttexterMedia.i18n.button
        } );
        var $status = $( '<p>', {
            'class': 'alttexter-status',
            'aria-live': 'polite'
        } );

        $wrap.append( $button, $status );

        // Sit under the alt control so size/alignment match the field column.
        var $control = $alt.find( 'textarea, input' ).first();
        if ( $control.length ) {
            $control.after( $wrap );
        } else {
            var $description = $alt.next( '.description' );
            if ( $description.length ) {
                $description.after( $wrap );
            } else {
                $alt.after( $wrap );
            }
        }

        if ( view.model.get( 'alttexterError' ) ) {
            setStatus( $status, view.model.get( 'alttexterError' ), 'error' );
        }

        $button.on( 'click', function ( event ) {
            event.preventDefault();
            requestAlt( $button, $status, attachmentId, function ( altText ) {
                applyAltToView( view, $alt, altText );
                if ( window.wp && wp.media && typeof wp.media.attachment === 'function' ) {
                    var cached = wp.media.attachment( attachmentId );
                    if ( cached && typeof cached.set === 'function' ) {
                        cached.set( 'alt', altText );
                    }
                }
            } );
        } );
    }

    /**
     * Patch a details view only when that prototype defines its own render.
     * Current WordPress renders the library sidebar through TwoColumn, which
     * does not call the base Details render.
     *
     * @param {Function} View Backbone view constructor.
     */
    function patchView( View ) {
        if ( ! View || ! View.prototype || ! Object.prototype.hasOwnProperty.call( View.prototype, 'render' ) ) {
            return;
        }
        if ( View.prototype.alttexterRenderPatched ) {
            return;
        }

        var original = View.prototype.render;
        View.prototype.render = function () {
            var result = original.apply( this, arguments );
            injectIntoView( this );
            return result;
        };
        View.prototype.alttexterRenderPatched = true;
    }

    function patchMediaViews() {
        if ( ! window.wp || ! wp.media || ! wp.media.view || ! wp.media.view.Attachment || ! wp.media.view.Attachment.Details ) {
            return;
        }

        var Details = wp.media.view.Attachment.Details;
        patchView( Details );
        if ( Details.TwoColumn ) {
            patchView( Details.TwoColumn );
        }
    }

    $( document ).on( 'click', '.alttexter-edit-generate', function ( event ) {
        event.preventDefault();
        var $button = $( this );
        var $wrap = $button.closest( '.alttexter-generate-wrap' );
        var attachmentId = parseInt( $button.data( 'attachmentId' ), 10 );
        requestAlt( $button, $wrap.find( '.alttexter-status' ), attachmentId, function ( altText ) {
            var $field = $( '#attachment_alt, textarea[name="_wp_attachment_image_alt"], input[name="_wp_attachment_image_alt"]' ).first();
            if ( $field.length ) {
                $field.val( altText ).trigger( 'change' );
            }
        } );
    } );

    $( document ).on( 'click', '.alttexter-generate-row', function ( event ) {
        event.preventDefault();
        var $button = $( this );
        var attachmentId = parseInt( $button.data( 'id' ), 10 );
        var $status = $button.siblings( '.alttexter-row-status' );
        if ( ! $status.length ) {
            $status = $( '<span>', {
                'class': 'alttexter-row-status alttexter-status',
                'aria-live': 'polite'
            } );
            $button.after( $status );
        }
        requestAlt( $button, $status, attachmentId );
    } );

    patchMediaViews();
}( jQuery ) );
