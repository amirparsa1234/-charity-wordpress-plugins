(function($){
    "use strict";

    // ----- Load more برای گرید آرشیو -----
    $(document).on('click', '.charity-campaigns-load-more', function(e){
        e.preventDefault();

        var $btn     = $(this);
        var nextPage = parseInt($btn.data('next-page'), 10);
        var $wrapper = $btn.closest('.charity-campaigns-grid-wrapper');
        var perPage  = parseInt($wrapper.data('per-page'), 10) || 8;

        if (!window.CharityCampaigns || !CharityCampaigns.ajax_url) {
            return;
        }

        $btn.prop('disabled', true);

        $.post(
            CharityCampaigns.ajax_url,
            {
                action: 'charity_load_campaigns',
                page:   nextPage,
                per_page: perPage
            }
        ).done(function(resp){
            if (resp && resp.success && resp.data && resp.data.html) {
                var $temp   = $('<div>').html(resp.data.html);
                var $newBox = $temp.find('.charity-campaigns-grid').children();

                if ($newBox.length) {
                    $wrapper.find('.charity-campaigns-grid').append($newBox);
                    $btn.data('next-page', nextPage + 1);
                    $btn.prop('disabled', false);
                } else {
                    $btn.remove();
                }
            } else {
                $btn.remove();
            }
        }).fail(function(){
            $btn.prop('disabled', false);
        });
    });

    // ----- تب‌های توضیحات / گزارش -----
    $(document).on('click', '.charity-tabs-nav a', function(e){
        e.preventDefault();

        var $link   = $(this);
        var target  = $link.attr('href');
        var $tabs   = $link.closest('.charity-campaign-tabs');

        $tabs.find('.charity-tabs-nav li').removeClass('active');
        $link.parent('li').addClass('active');

        $tabs.find('.charity-tab-pane').removeClass('active');
        if (target && target.charAt(0) === '#') {
            $tabs.find(target).addClass('active');
        }
    });

    // ----- اسکرول نرم به فرم حمایت -----
    $(document).on('click', 'a[href*="#charity-campaign-form"]', function(e){
        var href = $(this).attr('href');

        if (href && (href.indexOf('#') === 0 || href.indexOf(window.location.pathname + '#') !== -1)) {
            e.preventDefault();
            var $target = $('#charity-campaign-form');
            if ($target.length) {
                $('html, body').animate({
                    scrollTop: $target.offset().top - 80
                }, 500);
            }
        }
    });

})(jQuery);
