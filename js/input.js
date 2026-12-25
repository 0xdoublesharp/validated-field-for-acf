(function ($) {
    'use strict';
    var textTypes = ['text', 'email', 'url', 'tel', 'number', 'password'];

    // ACF re-enables inputs when conditional logic shows a field, but skips those another lock holds.
    function lock($input) {
        if ($input.attr('name')) acf.disable($input, 'vf_readonly');
        else $input.prop('disabled', true);
    }

    // A disabled input is not submitted, so hidden inputs carry its current value.
    function submitCopies($input, hidden) {
        var name = $input.attr('name'), values = $input.val(), $after = $input;
        if (!name || ($input.is(':checkbox,:radio') && !$input.prop('checked'))) return;
        $.each(Array.isArray(values) ? values : [values], function (_, value) {
            $after = $('<input>', {type: 'hidden', name: name, value: value, 'data-vf-copy': ''}).insertAfter($after);
            if (hidden) acf.disable($after, 'conditional_logic');
        });
    }

    function initializeReadonly($field) {
        if (!$field.data('vfReadonlyCapture')) {
            $field.data('vfReadonlyCapture', true);
            // A duplicated row brings the copies made for the original.
            $field.find('[data-vf-copy]').remove();
            $field[0].addEventListener('click', function (event) {
                if ($(event.target).closest('a,button,.acf-actions,.acf-rel-item').length) {
                    event.preventDefault(); event.stopImmediatePropagation();
                }
            }, true);
        }
        var hidden = $field.closest('.acf-hidden').length > 0;
        $field.find(':input').not('[type="hidden"]').each(function () {
            var $input = $(this);
            if ($input.data('vfReadonly')) return;
            $input.data('vfReadonly', true);
            // Pickers and searches have an unnamed input that would still change the hidden value.
            if ($input.is('textarea') || ($input.is('input[name]') && textTypes.indexOf(this.type) !== -1)) {
                $input.prop('readonly', true);
                return;
            }
            submitCopies($input, hidden);
            lock($input);
        });
    }

    function initializeMask($field, mask) {
        $field.find('input[type="text"], input[type="email"], input[type="url"], input[type="tel"]').each(function () {
            var $input = $(this);
            if ($input.data('vfMask') === mask) return;
            // Browsers do not expose the caret of an email input, which the mask needs.
            if (this.type === 'email') $input.attr({type: 'text', inputmode: 'email'});
            $input.mask(mask, {
                placeholder: $field.attr('data-vf-placeholder') || '_',
                autoclear: $field.attr('data-vf-autoclear') === '1'
            });
            $input.data('vfMask', mask);
        });
    }

    function initialize($scope) {
        $scope = $($scope || document);
        $scope.find('[data-vf="1"]').addBack('[data-vf="1"]').each(function () {
            var $field = $(this), mask = $field.attr('data-vf-mask');
            if ($field.closest('.acf-clone').length) return;
            if ($field.attr('data-vf-readonly') === '1') initializeReadonly($field);
            else if (mask && $.fn.mask) initializeMask($field, mask);
        });
    }
    if (window.acf) {
        acf.addAction('ready', initialize);
        acf.addAction('append', initialize);
        acf.addAction('new_field', function (field) { initialize(field.$el); });
        acf.addFilter('wysiwyg_tinymce_settings', function (settings, id, field) {
            if (field.$el.closest('[data-vf="1"][data-vf-readonly="1"]').length) settings.readonly = true;
            return settings;
        });
    }
})(jQuery);
