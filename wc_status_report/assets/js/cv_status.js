jQuery(document).ready(function ($) {

    function cvStatusData(extra) {
        return $.extend({
            nonce: cv_status.nonce
        }, extra || {});
    }

    $(document).on('click', '.button-cv_set-edit', function () {
        var rowKey = $(this).closest('.cv_set_email').data('key');
        $(this).val('Save');
        $(this).toggleClass('button-cv_set-save button-primary');
        $(this).closest('.cv_set_email').find('input[name=cv_email_' + rowKey + ']').prop('disabled', false);
    });

    $(document).on('click', '.button-cv_set-delete', function () {
        var rowKey = $(this).closest('.cv_set_email').data('key');
        $.ajax({
            url: cv_status.ajax_url,
            type: 'POST',
            dataType: 'json',
            data: cvStatusData({
                action: 'cv_delete_item',
                key: rowKey
            }),
            success: function (response) {
                if (response && response.success) {
                    $('.cv_set_email-' + rowKey).remove();
                }
            }
        });
    });

    $(document).on('click', '.button-cv_set-save', function () {
        var rowKey = $(this).closest('.cv_set_email').data('key');
        var this_obj = $(this);
        $.ajax({
            url: cv_status.ajax_url,
            type: 'POST',
            dataType: 'json',
            data: cvStatusData({
                action: 'cv_save_item',
                key: rowKey,
                value: $('input[name=cv_email_' + rowKey + ']').val()
            }),
            success: function (response) {
                if (response && response.success) {
                    this_obj.val('Edit');
                    this_obj.removeClass('button-cv_set-save').removeClass('button-primary');
                    this_obj.closest('.cv_set_email').find('input[type="text"]').prop('disabled', true);
                }
            }
        });
    });

    $(document).on('click', '.button-cv_add_new', function (e) {
        e.preventDefault();
        $.ajax({
            url: cv_status.ajax_url,
            type: 'POST',
            dataType: 'json',
            data: cvStatusData({
                action: 'cv_add_item',
                value: $('input[name=cv_email_add]').val()
            }),
            success: function (response) {
                if (response && response.success && response.data && response.data.html) {
                    $('input[name=cv_email_add]').val('');
                    $('.email_array').html(response.data.html);
                }
            }
        });
    });

});
