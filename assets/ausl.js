/**
 * AU Suburb & Postcode Lookup – v1.2.0
 * Fixed: no more reload loop after suburb selection
 */
(function ($) {
    'use strict';

    var FIELDS = {
        '#billing_postcode'       : '#billing_city',
        '#shipping_postcode'      : '#shipping_city',
        '#calc_shipping_postcode' : '#calc_shipping_city'
    };

    var debounceTimer = null;
    var isUpdating    = false;   // guard — prevents re-entry during WC redraw
    var state         = {};      // { pcFieldId: { postcode, suburbs, chosen } }

    // ── Init ──────────────────────────────────────────────────────────────
    function init() {
        var pcSelectors = Object.keys(FIELDS).join(', ');

        // Only fire on genuine user input — NOT on programmatic .val().trigger('change')
        $(document).on('input', pcSelectors, function () {
            if (isUpdating) return;
            var $pc = $(this);
            clearTimeout(debounceTimer);
            debounceTimer = setTimeout(function () { handlePostcode($pc); }, 600);
        });

        // After WC redraws the form (checkout update), restore dropdowns quietly
        $(document.body).on('updated_checkout', function () {
            if (isUpdating) return;
            restoreDropdowns();
        });
    }

    // ── Restore dropdowns after WC redraws ───────────────────────────────
    function restoreDropdowns() {
        $.each(state, function (pcId, s) {
            if (!s.suburbs || !s.suburbs.length) return;
            var suburbSel = FIELDS['#' + pcId];
            var $suburb   = $(suburbSel);
            var dropId    = 'ausl_dd_' + pcId;

            if (!$suburb.length || $('#' + dropId).length) return;

            buildDropdown($('#' + pcId), $suburb, dropId, s.postcode, s.suburbs, s.chosen);
        });
    }

    // ── Core handler ─────────────────────────────────────────────────────
    function handlePostcode($pc) {
        var postcode  = $.trim($pc.val());
        var pcId      = $pc.attr('id');
        var suburbSel = FIELDS['#' + pcId];
        var $suburb   = $(suburbSel);
        var dropId    = 'ausl_dd_' + pcId;

        // Clear everything if postcode is invalid or cleared
        if (!/^\d{4}$/.test(postcode)) {
            delete state[pcId];
            removeDropdown($suburb, dropId);
            return;
        }

        // Already showing the correct dropdown — nothing to do
        if (state[pcId] && state[pcId].postcode === postcode && $('#' + dropId).length) return;

        // New postcode — remove old dropdown and fetch
        removeDropdown($suburb, dropId);
        if (!$suburb.length) return;

        setStatus($suburb, AUSL.strings.searching, 'loading');

        $.ajax({
            url    : AUSL.ajaxUrl,
            method : 'POST',
            data   : { action: 'ausl_get_suburbs', nonce: AUSL.nonce, postcode: postcode },
            success: function (res) {
                clearStatus($suburb);
                if (res.success && res.data.suburbs.length) {
                    state[pcId] = { postcode: postcode, suburbs: res.data.suburbs, chosen: '' };
                    buildDropdown($pc, $suburb, dropId, postcode, res.data.suburbs, '');
                } else {
                    $suburb.removeClass('ausl-hidden');
                    setStatus($suburb, AUSL.strings.notFound, 'error');
                }
            },
            error: function () {
                clearStatus($suburb);
                $suburb.removeClass('ausl-hidden');
            }
        });
    }

    // ── Build dropdown ───────────────────────────────────────────────────
    function buildDropdown($pc, $suburb, dropId, postcode, suburbs, chosen) {
        var $sel = $('<select>', {
            id   : dropId,
            class: 'ausl-dropdown input-text'
        });

        $('<option>', { value: '', text: AUSL.strings.selectSuburb }).appendTo($sel);
        suburbs.forEach(function (s) {
            $('<option>', {
                value: s,
                text : titleCase(s)
            }).appendTo($sel);
        });

        $sel.insertAfter($suburb);
        $suburb.addClass('ausl-hidden');

        // Restore previously chosen value (after WC redraw)
        if (chosen) {
            $sel.val(chosen);
        } else if (suburbs.length === 1) {
            // Auto-select only suburb — but DON'T trigger WC update yet
            $sel.val(suburbs[0]);
            syncSuburbField($suburb, suburbs[0], $pc);
        }

        $sel.on('change', function () {
            var chosen = $(this).val();
            // Save chosen value so we can restore it after WC redraws
            var pcId = $pc.attr('id');
            if (state[pcId]) state[pcId].chosen = chosen;

            syncSuburbField($suburb, chosen, $pc);
        });
    }

    // ── Sync suburb field and trigger WC update ONCE ─────────────────────
    function syncSuburbField($suburb, value, $pc) {
        if (!value) return;

        isUpdating = true;

        // Set the hidden text field value directly — no events
        $suburb[0].value = value;

        // Trigger WC shipping recalc after a short delay, then release the guard
        setTimeout(function () {
            $('body').trigger('update_checkout');

            // For cart shipping calculator
            if ($pc && $pc.is('#calc_shipping_postcode')) {
                $('[name="calc_shipping"]').trigger('click');
            }

            // Release guard after WC has had time to finish its redraw cycle
            setTimeout(function () {
                isUpdating = false;
            }, 1500);
        }, 100);
    }

    // ── Remove dropdown, restore text field ──────────────────────────────
    function removeDropdown($suburb, dropId) {
        $('#' + dropId).remove();
        $suburb.removeClass('ausl-hidden');
        clearStatus($suburb);
    }

    // ── Status helpers ───────────────────────────────────────────────────
    function setStatus($f, msg, type) {
        clearStatus($f);
        $('<span>', {
            class: 'ausl-status ausl-status--' + type,
            text : msg
        }).insertAfter($f.next('.ausl-dropdown').length ? $f.next('.ausl-dropdown') : $f);
    }

    function clearStatus($f) {
        $f.closest('.form-row, p').find('.ausl-status').remove();
    }

    // ── Utility ──────────────────────────────────────────────────────────
    function titleCase(str) {
        return str.toLowerCase().replace(/\b\w/g, function (c) { return c.toUpperCase(); });
    }

    $(document).ready(init);

}(jQuery));
