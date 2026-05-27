/* global caidelAdmin */
(function ($) {
    'use strict';

    $(function () {

        // --- Toggle: gray out dependent rows when search is disabled ---

        var $toggle = $('#caidel-enable-search');
        var $dependentRows = $('.caidel-search-dependent-row');

        if (!$dependentRows.length) {
            $dependentRows = $('.caidel-search-dependent').closest('tr').addClass('caidel-search-dependent-row');
        }

        $('.caidel-compact-row-id, .caidel-compact-row-height').closest('tr').addClass('caidel-compact-row');

        function applySearchDependentState(enabled) {
            $dependentRows.toggleClass('caidel-disabled', !enabled);
        }

        if ($toggle.length) {
            applySearchDependentState($toggle.is(':checked'));

            $toggle.on('change', function () {
                applySearchDependentState($(this).is(':checked'));
            });
        }

        // --- Per-card Save/Discard state ---

        var $settingsForm = $('form[action="options.php"]');

        function getFieldState($field) {
            if ($field.is(':checkbox') || $field.is(':radio')) {
                return $field.is(':checked') ? '1' : '0';
            }

            if ($field.is('select[multiple]')) {
                var selected = $field.val() || [];
                return selected.join('||');
            }

            return String($field.val());
        }

        function setFieldState($field, value) {
            if ($field.is(':checkbox') || $field.is(':radio')) {
                $field.prop('checked', value === '1');
                return;
            }

            if ($field.is('select[multiple]')) {
                $field.val(value ? value.split('||') : []);
                return;
            }

            $field.val(value);
        }

        function getTrackedFields($card) {
            return $card.find('input[name], select[name], textarea[name]').filter(function () {
                return !$(this).is(':button, :submit, :reset, [type="hidden"]');
            });
        }

        function refreshCardState($card) {
            var isDirty = false;
            var $fields = getTrackedFields($card);

            $fields.each(function () {
                var $field = $(this);
                var initial = $field.data('initialValue');
                if (initial !== getFieldState($field)) {
                    isDirty = true;
                    return false;
                }
                return undefined;
            });

            $card.find('.caidel-save-changes, .caidel-discard-changes').prop('disabled', !isDirty);
        }

        $('.caidel-editable-card').each(function () {
            var $card = $(this);
            var $fields = getTrackedFields($card);

            $fields.each(function () {
                var $field = $(this);
                $field.data('initialValue', getFieldState($field));
            });

            refreshCardState($card);
        });

        $(document).on('input change', '.caidel-editable-card input[name], .caidel-editable-card select[name], .caidel-editable-card textarea[name]', function () {
            var $card = $(this).closest('.caidel-editable-card');
            refreshCardState($card);
        });

        $(document).on('click', '.caidel-discard-changes', function (e) {
            e.preventDefault();
            var $card = $(this).closest('.caidel-editable-card');
            var $fields = getTrackedFields($card);

            $fields.each(function () {
                var $field = $(this);
                setFieldState($field, $field.data('initialValue'));
            });

            if ($toggle.length) {
                applySearchDependentState($toggle.is(':checked'));
            }

            refreshCardState($card);
        });

        $(document).on('click', '.caidel-save-changes', function (e) {
            e.preventDefault();

            var $button = $(this);
            if ($button.prop('disabled')) {
                return;
            }

            if ($settingsForm.length) {
                $settingsForm.trigger('submit');
            }
        });

        // --- CSV Export ---

        var $button = $('#caidel-export-button');
        var $status = $('#caidel-export-status');

        $button.on('click', function (e) {
            e.preventDefault();
            $status.text('Exporting...');
            $button.prop('disabled', true);

            var form = $('<form>', {
                method: 'POST',
                action: caidelAdmin.ajaxUrl,
            });

            form.append($('<input>', { type: 'hidden', name: 'action', value: 'caidel_export_csv' }));
            form.append($('<input>', { type: 'hidden', name: 'nonce', value: caidelAdmin.nonce }));

            $('body').append(form);
            form.submit();
            form.remove();

            $status.text('Export initiated. Check your downloads.');
            $button.prop('disabled', false);
        });

    });
})(jQuery);
