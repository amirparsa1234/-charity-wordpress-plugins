jQuery(function ($) {
    'use strict';

    /**
     * کمک‌تابع‌ها برای مبلغ
     */
    function csSpCleanAmount(str) {
        var n = parseInt(String(str).replace(/,/g, ''), 10);
        return isNaN(n) ? 0 : n;
    }

    function csSpFormatAmount(val) {
        val = csSpCleanAmount(val);
        if (val <= 0) return '';
        return val.toString().replace(/\B(?=(\d{3})+(?!\d))/g, ",");
    }

    /**
     * دکمه‌های + و - برای مبلغ و روز
     */
    $('.cs-sp-btn-plus, .cs-sp-btn-minus').on('click', function () {
        var targetId = $(this).data('target');
        var $input   = $('#' + targetId);
        if (!$input.length) return;

        var raw = $input.val();
        var val = parseInt(String(raw).replace(/,/g, ''), 10) || 0;

        // مبلغ تعهد
        if (targetId === 'cs_sp_amount') {
            var step = parseInt($input.data('step') || 10000, 10);
            var min  = parseInt($input.data('min')  || 0,     10);

            if ($(this).hasClass('cs-sp-btn-plus')) {
                val += step;
            } else {
                val -= step;
            }
            if (val < min) val = min;

            $input.val(csSpFormatAmount(val));

        // روز پرداخت (۱ تا ۲۹)
        } else if (targetId === 'cs_sp_billing_day') {
            if ($(this).hasClass('cs-sp-btn-plus')) {
                val++;
            } else {
                val--;
            }
            if (val < 1)  val = 1;
            if (val > 29) val = 29;
            $input.val(val);
        }
    });

    /**
     * مبالغ پیشنهادی
     */
    $('.cs-sp-suggested-btn').on('click', function () {
        var val = parseInt($(this).data('value'), 10) || 0;
        if (val > 0) {
            $('#cs_sp_amount').val(csSpFormatAmount(val));
        }
    });

    /**
     * فرمت سه‌رقمی مبلغ در حین تایپ / بعد از خروج فوکوس
     */
    $('#cs_sp_amount').on('blur input', function () {
        var raw = $(this).val();
        var val = csSpCleanAmount(raw);
        if (val > 0) {
            $(this).val(csSpFormatAmount(val));
        } else {
            $(this).val('');
        }
    });

    /**
     * محدود کردن روز پرداخت بین ۱ تا ۲۹ در تغییر مستقیم کاربر
     */
    $('#cs_sp_billing_day').on('change blur', function () {
        var v = parseInt($(this).val(), 10) || 1;
        if (v < 1)  v = 1;
        if (v > 29) v = 29;
        $(this).val(v);
    });

    /**
     * آکاردئون شرایط
     * پیش‌فرض بسته است (CSS: display:none)
     */
    $('.cs-sp-accordion-toggle').on('click', function () {
        var $content = $(this)
            .closest('.cs-sp-terms-accordion')
            .find('.cs-sp-accordion-content');

        $content.slideToggle(200);
    });

});
