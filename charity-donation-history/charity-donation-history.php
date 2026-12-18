<?php
/**
 * Plugin Name: Charity Donation History
 * Description: نمایش سوابق کمک‌ها از Gravity Forms و WooCommerce برای هر کاربر، بدون تغییر در دیتابیس آن‌ها.
 * Version: 1.1.0
 * Author: AmirparsaBarghamadi
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'CDH_OPTION_NAME', 'cdh_history_settings' );

/**
 * مقدار پیش‌فرض تنظیمات
 */
function cdh_get_default_settings() {
    return array(
        'forms'          => array(), // form_id => [enabled, title_mode, field_id, static_title]
        'include_wc'     => 0,
        'items_per_page' => 10,
    );
}

/**
 * گرفتن تنظیمات با مرج پیش‌فرض
 */
function cdh_get_settings() {
    $saved    = get_option( CDH_OPTION_NAME, array() );
    $defaults = cdh_get_default_settings();
    return wp_parse_args( $saved, $defaults );
}

/*--------------------------------------------------------------
# ۱. منوی ادمین: سوابق کمک‌ها / حامیان / تنظیمات
--------------------------------------------------------------*/

add_action( 'admin_menu', 'cdh_register_admin_menu' );
function cdh_register_admin_menu() {

    // صفحه اصلی منو: حامیان
    add_menu_page(
        'سوابق کمک‌ها',
        'سوابق کمک‌ها',
        'manage_options',
        'cdh-supporters',
        'cdh_render_supporters_page',
        'dashicons-heart',
        56
    );

    // زیرمنو: حامیان (همان صفحه اصلی)
    add_submenu_page(
        'cdh-supporters',
        'حامیان',
        'حامیان',
        'manage_options',
        'cdh-supporters',
        'cdh_render_supporters_page'
    );

    // زیرمنو: تنظیمات
    add_submenu_page(
        'cdh-supporters',
        'تنظیمات سوابق کمک‌ها',
        'تنظیمات',
        'manage_options',
        'cdh-history-settings',
        'cdh_render_settings_page'
    );

    // صفحه مخفی: جزئیات یک حامی
    add_submenu_page(
        null,
        'جزئیات حامی',
        'جزئیات حامی',
        'manage_options',
        'cdh-supporter-details',
        'cdh_render_supporter_details_page'
    );
}

/* تنظیمات ثبت‌شدن در DB */
add_action( 'admin_init', 'cdh_register_settings' );
function cdh_register_settings() {
    register_setting( 'cdh_history_settings_group', CDH_OPTION_NAME );
}

/**
 * صفحه تنظیمات
 */
function cdh_render_settings_page() {
    if ( ! current_user_can( 'manage_options' ) ) {
        return;
    }

    $settings = cdh_get_settings();
    ?>
    <div class="wrap">
        <h1>تنظیمات سوابق کمک‌ها</h1>

        <?php if ( ! class_exists( 'GFAPI' ) ) : ?>
            <div class="notice notice-warning">
                <p>افزونه Gravity Forms فعال نیست. بخش سوابق فرم‌ها کار نخواهد کرد.</p>
            </div>
        <?php endif; ?>

        <?php if ( ! class_exists( 'WooCommerce' ) ) : ?>
            <div class="notice notice-warning">
                <p>افزونه WooCommerce فعال نیست. بخش سوابق ووکامرس کار نخواهد کرد.</p>
            </div>
        <?php endif; ?>

        <form method="post" action="options.php">
            <?php
            settings_fields( 'cdh_history_settings_group' );
            ?>

            <h2>فرم‌های Gravity Forms</h2>
            <p>برای هر فرم، مشخص کنید آیا در سوابق نمایش داده شود و عنوان کمک از کجا خوانده شود.</p>

            <table class="widefat striped">
                <thead>
                <tr>
                    <th>فعال</th>
                    <th>ID فرم</th>
                    <th>نام فرم</th>
                    <th>نوع عنوان کمک</th>
                    <th>ID فیلد عنوان کمک (در صورت انتخاب از فیلد)</th>
                    <th>عنوان ثابت (در صورت عدم وجود فیلد)</th>
                </tr>
                </thead>
                <tbody>
                <?php
                if ( class_exists( 'GFAPI' ) ) {
                    $forms = GFAPI::get_forms();
                    if ( ! empty( $forms ) ) {
                        foreach ( $forms as $form ) {
                            $fid   = (int) $form['id'];
                            $fname = esc_html( $form['title'] );

                            $form_settings = isset( $settings['forms'][ $fid ] ) ? $settings['forms'][ $fid ] : array();
                            $enabled       = ! empty( $form_settings['enabled'] );
                            $title_mode    = isset( $form_settings['title_mode'] ) ? $form_settings['title_mode'] : 'field';
                            $field_id      = isset( $form_settings['field_id'] ) ? $form_settings['field_id'] : '';
                            $static_title  = isset( $form_settings['static_title'] ) ? $form_settings['static_title'] : '';
                            ?>
                            <tr>
                                <td>
                                    <input type="checkbox"
                                           name="<?php echo CDH_OPTION_NAME; ?>[forms][<?php echo $fid; ?>][enabled]"
                                           value="1"
                                        <?php checked( $enabled ); ?> >
                                </td>
                                <td><?php echo $fid; ?></td>
                                <td><?php echo $fname; ?></td>
                                <td>
                                    <select name="<?php echo CDH_OPTION_NAME; ?>[forms][<?php echo $fid; ?>][title_mode]">
                                        <option value="field" <?php selected( $title_mode, 'field' ); ?>>از فیلد فرم</option>
                                        <option value="static" <?php selected( $title_mode, 'static' ); ?>>عنوان ثابت</option>
                                    </select>
                                </td>
                                <td>
                                    <input type="text"
                                           name="<?php echo CDH_OPTION_NAME; ?>[forms][<?php echo $fid; ?>][field_id]"
                                           value="<?php echo esc_attr( $field_id ); ?>"
                                           style="width:80px;text-align:center;">
                                </td>
                                <td>
                                    <input type="text"
                                           name="<?php echo CDH_OPTION_NAME; ?>[forms][<?php echo $fid; ?>][static_title]"
                                           value="<?php echo esc_attr( $static_title ); ?>"
                                           style="width:100%;">
                                </td>
                            </tr>
                            <?php
                        }
                    } else {
                        echo '<tr><td colspan="6">فرمی یافت نشد.</td></tr>';
                    }
                } else {
                    echo '<tr><td colspan="6">Gravity Forms در دسترس نیست.</td></tr>';
                }
                ?>
                </tbody>
            </table>

            <h2 style="margin-top:30px;">سوابق ووکامرس</h2>
            <label>
                <input type="checkbox"
                       name="<?php echo CDH_OPTION_NAME; ?>[include_wc]"
                       value="1" <?php checked( ! empty( $settings['include_wc'] ) ); ?> >
                نمایش سوابق سفارش‌های ووکامرس در جدول سوابق کمک‌ها
            </label>

            <p style="margin-top:20px;">
                <label>تعداد ردیف در هر صفحه (فرانت و ادمین جزئیات):
                    <input type="number"
                           name="<?php echo CDH_OPTION_NAME; ?>[items_per_page]"
                           value="<?php echo isset( $settings['items_per_page'] ) ? (int) $settings['items_per_page'] : 10; ?>"
                           min="1" max="100">
                </label>
            </p>

            <?php submit_button(); ?>
        </form>

        <p style="margin-top:30px;">
            برای نمایش سوابق در پنل کاربر، شورت‌کد زیر را در برگه حساب کاربری (یا هر برگه‌ای) قرار دهید:<br>
            <code>[charity_donation_history]</code>
        </p>
    </div>
    <?php
}

/*--------------------------------------------------------------
# ۲. خواندن سوابق از GF و WC
--------------------------------------------------------------*/

/**
 * ترجمه وضعیت پرداخت گرویتی
 */
function cdh_translate_gf_status( $status ) {
    switch ( $status ) {
        case 'Paid':
            return 'پرداخت موفق';
        case 'Failed':
            return 'پرداخت ناموفق';
        case 'Cancelled':
            return 'انصراف از پرداخت';
        case 'Processing':
        case 'Pending':
            return 'در انتظار پرداخت';
        default:
            return $status;
    }
}

/**
 * ترجمه وضعیت سفارش ووکامرس
 */
function cdh_translate_wc_status( $order_status ) {
    // status مثل completed, processing, pending, cancelled, failed, refunded ...
    switch ( $order_status ) {
        case 'completed':
        case 'processing':
            return 'پرداخت موفق';
        case 'pending':
        case 'on-hold':
            return 'در انتظار پرداخت';
        case 'cancelled':
        case 'refunded':
            return 'انصراف از پرداخت';
        case 'failed':
            return 'پرداخت ناموفق';
        default:
            return $order_status;
    }
}

/**
 * تولید عنوان کمک برای یک entry گرویتی
 */
function cdh_get_gf_donation_title( $form, $entry, $form_settings ) {
    $mode       = isset( $form_settings['title_mode'] ) ? $form_settings['title_mode'] : 'field';
    $field_id   = isset( $form_settings['field_id'] ) ? trim( $form_settings['field_id'] ) : '';
    $static     = isset( $form_settings['static_title'] ) ? trim( $form_settings['static_title'] ) : '';
    $form_title = isset( $form['title'] ) ? $form['title'] : '';

    // ۱) حالت استفاده از فیلد فرم
    if ( $mode === 'field' && $field_id !== '' ) {
        $value = rgar( $entry, $field_id );
        if ( $value !== '' ) {

            // اگر مقدار عددی بود و پستی با این ID وجود داشت، عنوان پست را به عنوان «عنوان کمک» برگردان
            if ( is_numeric( $value ) ) {
                $post = get_post( (int) $value );
                if ( $post && $post->post_status !== 'trash' ) {
                    return get_the_title( $post );
                }
            }

            // در غیر اینصورت همان مقدار خام فیلد را استفاده کن
            return $value;
        }
    }

    // ۲) اگر حالت عنوان ثابت انتخاب شده بود
    if ( $static !== '' ) {
        return $static;
    }

    // ۳) آخرین راه‌حل: خود عنوان فرم
    return $form_title;
}

/**
 * خواندن سوابق از Gravity Forms
 */
function cdh_get_gf_records_for_user( $user_id, $settings ) {
    $records = array();

    if ( ! class_exists( 'GFAPI' ) ) {
        return $records;
    }

    if ( empty( $settings['forms'] ) ) {
        return $records;
    }

    foreach ( $settings['forms'] as $form_id => $form_settings ) {
        if ( empty( $form_settings['enabled'] ) ) {
            continue;
        }

        $form = GFAPI::get_form( $form_id );
        if ( ! $form ) {
            continue;
        }

        $search_criteria = array(
            'field_filters' => array(
                array(
                    'key'   => 'created_by',
                    'value' => $user_id,
                ),
            ),
        );

        $entries = GFAPI::get_entries( $form_id, $search_criteria );
        if ( is_wp_error( $entries ) || empty( $entries ) ) {
            continue;
        }

        foreach ( $entries as $entry ) {
            $title  = cdh_get_gf_donation_title( $form, $entry, $form_settings );
            $amount = isset( $entry['payment_amount'] ) ? floatval( $entry['payment_amount'] ) : 0;
            $status = isset( $entry['payment_status'] ) ? cdh_translate_gf_status( $entry['payment_status'] ) : '';
            $ts     = strtotime( $entry['date_created'] );

            $records[] = array(
                'source'       => 'gf',
                'title'        => $title,
                'date_ts'      => $ts,
                'date_display' => date_i18n( 'Y-m-d H:i', $ts ),
                'amount'       => $amount,
                'status'       => $status,
            );
        }
    }

    return $records;
}

/**
 * خواندن سوابق از WooCommerce (هر آیتم سفارش یک ردیف)
 */
function cdh_get_wc_records_for_user( $user_id, $settings ) {
    $records = array();

    if ( empty( $settings['include_wc'] ) || ! class_exists( 'WooCommerce' ) ) {
        return $records;
    }

    // تمام سفارش‌های کاربر
    $orders = wc_get_orders(
        array(
            'customer_id' => $user_id,
            'limit'       => -1,
            'orderby'     => 'date',
            'order'       => 'DESC',
        )
    );

    if ( empty( $orders ) ) {
        return $records;
    }

    foreach ( $orders as $order ) {
        /** @var WC_Order $order */
        $order_status = cdh_translate_wc_status( $order->get_status() );
        $date_created = $order->get_date_created();
        if ( ! $date_created ) {
            continue;
        }
        $ts = $date_created->getTimestamp();

        foreach ( $order->get_items() as $item ) {
            /** @var WC_Order_Item_Product $item */
            $title  = $item->get_name();
            $amount = floatval( $item->get_total() ); // قیمت این محصول در سفارش

            $records[] = array(
                'source'       => 'wc',
                'title'        => $title,
                'date_ts'      => $ts,
                'date_display' => date_i18n( 'Y-m-d H:i', $ts ),
                'amount'       => $amount,
                'status'       => $order_status,
            );
        }
    }

    return $records;
}

/**
 * ترکیب سوابق GF و WC برای یک user_id دلخواه
 */
function cdh_get_all_records_for_user_id( $user_id ) {
    $user_id = (int) $user_id;
    if ( $user_id <= 0 ) {
        return array();
    }

    $settings   = cdh_get_settings();
    $gf_records = cdh_get_gf_records_for_user( $user_id, $settings );
    $wc_records = cdh_get_wc_records_for_user( $user_id, $settings );

    $all = array_merge( $gf_records, $wc_records );

    // مرتب‌سازی بر اساس تاریخ (جدیدتر اول)
    usort(
        $all,
        function ( $a, $b ) {
            if ( $a['date_ts'] === $b['date_ts'] ) {
                return 0;
            }
            return ( $a['date_ts'] > $b['date_ts'] ) ? -1 : 1;
        }
    );

    return $all;
}

/**
 * ترکیب سوابق GF و WC برای کاربر جاری
 */
function cdh_get_all_records_for_current_user() {
    if ( ! is_user_logged_in() ) {
        return array();
    }
    return cdh_get_all_records_for_user_id( get_current_user_id() );
}

/*--------------------------------------------------------------
# ۳. رندر جدول و صفحه‌بندی
--------------------------------------------------------------*/

/**
 * فرمت مبلغ به صورت سه‌رقمی
 */
function cdh_format_amount( $amount ) {
    $amount = floatval( $amount );
    return number_format( $amount, 0 );
}

/**
 * رندر جدول سوابق
 */
function cdh_render_history_table( $records ) {
    ob_start();
    ?>
    <div class="responsive-table cdh-table-wrapper">
        <table class="custom-table cdh-table">
            <tr class="table-header">
                <th>عنوان کمک</th>
                <th>تاریخ</th>
                <th>مبلغ (تومان)</th>
                <th>وضعیت</th>
            </tr>
            <?php foreach ( $records as $row ) : ?>
                <tr>
                    <td data-label="عنوان کمک"><?php echo esc_html( $row['title'] ); ?></td>
                    <td data-label="تاریخ"><?php echo esc_html( $row['date_display'] ); ?></td>
                    <td data-label="مبلغ (تومان)" dir="ltr"><?php echo esc_html( cdh_format_amount( $row['amount'] ) ); ?></td>
                    <td data-label="وضعیت"><?php echo esc_html( $row['status'] ); ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
    </div>
    <?php
    return ob_get_clean();
}

/**
 * رندر صفحه‌بندی
 */
function cdh_render_pagination( $total_pages, $current_page ) {
    if ( $total_pages <= 1 ) {
        return '';
    }

    ob_start();
    ?>
    <div class="pagination cdh-pagination">
        <?php if ( $current_page > 1 ) : ?>
            <a href="#" data-page="<?php echo $current_page - 1; ?>">قبلی</a>
        <?php endif; ?>

        <?php for ( $i = 1; $i <= $total_pages; $i++ ) : ?>
            <?php $active = ( $i === $current_page ) ? 'active' : ''; ?>
            <a href="#" data-page="<?php echo $i; ?>" class="page-num <?php echo $active; ?>"><?php echo $i; ?></a>
        <?php endfor; ?>

        <?php if ( $current_page < $total_pages ) : ?>
            <a href="#" data-page="<?php echo $current_page + 1; ?>">بعدی</a>
        <?php endif; ?>
    </div>
    <?php
    return ob_get_clean();
}

/*--------------------------------------------------------------
# ۴. شورت‌کد اصلی (فرانت کاربر)
--------------------------------------------------------------*/

add_shortcode( 'charity_donation_history', 'cdh_history_shortcode' );
function cdh_history_shortcode() {
    if ( ! is_user_logged_in() ) {
        return '<p>برای مشاهده سوابق کمک‌ها، لطفاً وارد شوید.</p>';
    }

    $settings       = cdh_get_settings();
    $items_per_page = ! empty( $settings['items_per_page'] ) ? (int) $settings['items_per_page'] : 10;
    $all_records    = cdh_get_all_records_for_current_user();

    $total_items  = count( $all_records );
    $total_pages  = ( $items_per_page > 0 ) ? (int) ceil( $total_items / $items_per_page ) : 1;
    $current_page = 1;

    $slice = array_slice( $all_records, 0, $items_per_page );

    $html = '<div id="cdh-history-wrapper">';
    if ( $total_items === 0 ) {
        $html .= '<p>هنوز هیچ کمکی برای این حساب ثبت نشده است.</p>';
    } else {
        $html .= cdh_render_history_table( $slice );
        $html .= cdh_render_pagination( $total_pages, $current_page );
    }
    $html .= '</div>';

    return $html;
}

/*--------------------------------------------------------------
# ۵. AJAX برای صفحه‌بندی در فرانت
--------------------------------------------------------------*/

add_action( 'wp_ajax_cdh_load_history', 'cdh_ajax_load_history' );
add_action( 'wp_ajax_nopriv_cdh_load_history', 'cdh_ajax_load_history' );

function cdh_ajax_load_history() {
    if ( ! is_user_logged_in() ) {
        wp_send_json_error( 'ابتدا وارد حساب کاربری شوید.' );
    }

    $settings       = cdh_get_settings();
    $items_per_page = ! empty( $settings['items_per_page'] ) ? (int) $settings['items_per_page'] : 10;
    $page           = isset( $_POST['page'] ) ? (int) $_POST['page'] : 1;
    if ( $page < 1 ) {
        $page = 1;
    }

    $all_records = cdh_get_all_records_for_current_user();
    $total_items = count( $all_records );
    $total_pages = ( $items_per_page > 0 ) ? (int) ceil( $total_items / $items_per_page ) : 1;

    if ( $page > $total_pages ) {
        $page = $total_pages;
    }

    $start = ( $page - 1 ) * $items_per_page;
    $slice = array_slice( $all_records, $start, $items_per_page );

    ob_start();
    echo cdh_render_history_table( $slice );
    echo cdh_render_pagination( $total_pages, $page );
    $html = ob_get_clean();

    wp_send_json_success( $html );
}

/*--------------------------------------------------------------
# ۶. صفحه «حامیان» در ادمین
--------------------------------------------------------------*/

function cdh_render_supporters_page() {
    if ( ! current_user_can( 'manage_options' ) ) {
        return;
    }

    $users = get_users(
        array(
            'number' => -1,
            'fields' => array( 'ID', 'user_login', 'user_email', 'display_name' ),
            'orderby' => 'ID',
            'order'   => 'ASC',
        )
    );

    ?>
    <div class="wrap">
        <h1>حامیان خیریه</h1>
        <p>در این لیست فقط کاربرانی نمایش داده می‌شوند که حداقل یک رکورد کمک (فرم یا ووکامرس) دارند.</p>

        <table class="widefat striped">
            <thead>
            <tr>
                <th>ردیف</th>
                <th>نام و نام خانوادگی</th>
                <th>نام کاربری</th>
                <th>ایمیل</th>
                <th>شماره تماس</th>
                <th>تعداد کمک‌ها</th>
                <th>عملیات</th>
            </tr>
            </thead>
            <tbody>
            <?php
            if ( empty( $users ) ) {
                echo '<tr><td colspan="7">کاربری یافت نشد.</td></tr>';
            } else {
                $index = 0;
                foreach ( $users as $user ) {
                    $records = cdh_get_all_records_for_user_id( $user->ID );
                    $count   = count( $records );

                    if ( $count === 0 ) {
                        continue; // فقط حامیان واقعی
                    }

                    $index++;

                    $phone = get_user_meta( $user->ID, 'billing_phone', true );
                    ?>
                    <tr>
                        <td><?php echo esc_html( $index ); ?></td>
                        <td><?php echo esc_html( $user->display_name ); ?></td>
                        <td><?php echo esc_html( $user->user_login ); ?></td>
                        <td><?php echo esc_html( $user->user_email ); ?></td>
                        <td><?php echo esc_html( $phone ); ?></td>
                        <td><?php echo esc_html( $count ); ?></td>
                        <td>
                            <a class="button button-primary"
                               href="<?php echo esc_url( admin_url( 'admin.php?page=cdh-supporter-details&user_id=' . $user->ID ) ); ?>">
                                نمایش جزئیات
                            </a>
                        </td>
                    </tr>
                    <?php
                }

                if ( $index === 0 ) {
                    echo '<tr><td colspan="7">هیچ حامی‌ای با سابقه کمک در سیستم ثبت نشده است.</td></tr>';
                }
            }
            ?>
            </tbody>
        </table>
    </div>
    <?php
}

/**
 * صفحه جزئیات یک حامی در ادمین
 */
function cdh_render_supporter_details_page() {
    if ( ! current_user_can( 'manage_options' ) ) {
        return;
    }

    $user_id = isset( $_GET['user_id'] ) ? (int) $_GET['user_id'] : 0;
    if ( $user_id <= 0 ) {
        echo '<div class="wrap"><h1>جزئیات حامی</h1><p>کاربر معتبر انتخاب نشده است.</p></div>';
        return;
    }

    $user = get_user_by( 'id', $user_id );
    if ( ! $user ) {
        echo '<div class="wrap"><h1>جزئیات حامی</h1><p>کاربر یافت نشد.</p></div>';
        return;
    }

    $settings       = cdh_get_settings();
    $items_per_page = ! empty( $settings['items_per_page'] ) ? (int) $settings['items_per_page'] : 10;

    $records = cdh_get_all_records_for_user_id( $user_id );
    $total   = count( $records );

    // صفحه فعلی (برای ادمین هم یک صفحه‌بندی ساده سمت سرور)
    $page = isset( $_GET['paged'] ) ? (int) $_GET['paged'] : 1;
    if ( $page < 1 ) {
        $page = 1;
    }
    $total_pages = ( $items_per_page > 0 ) ? (int) ceil( $total / $items_per_page ) : 1;
    if ( $page > $total_pages ) {
        $page = $total_pages;
    }
    $start = ( $page - 1 ) * $items_per_page;
    $slice = array_slice( $records, $start, $items_per_page );

    ?>
    <div class="wrap">
        <h1>جزئیات کمک‌های حامی: <?php echo esc_html( $user->display_name ); ?></h1>
        <p>
            <a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=cdh-supporters' ) ); ?>">بازگشت به لیست حامیان</a>
        </p>

        <?php
        if ( $total === 0 ) {
            echo '<p>هنوز هیچ کمکی برای این کاربر ثبت نشده است.</p>';
        } else {
            echo '<p>مجموع رکوردها: ' . esc_html( $total ) . '</p>';
            echo cdh_render_history_table( $slice );

            // صفحه‌بندی ساده برای ادمین (بدون AJAX)
            if ( $total_pages > 1 ) {
                echo '<div class="tablenav"><div class="tablenav-pages">';
                for ( $i = 1; $i <= $total_pages; $i++ ) {
                    $class = ( $i === $page ) ? ' class="page-numbers current"' : ' class="page-numbers"';
                    $url   = add_query_arg(
                        array(
                            'page'    => 'cdh-supporter-details',
                            'user_id' => $user_id,
                            'paged'   => $i,
                        ),
                        admin_url( 'admin.php' )
                    );
                    echo '<a' . $class . ' href="' . esc_url( $url ) . '">' . $i . '</a> ';
                }
                echo '</div></div>';
            }
        }
        ?>
    </div>
    <?php
}

/*--------------------------------------------------------------
# ۷. اسکریپت صفحه‌بندی و استایل جدول (فرانت)
--------------------------------------------------------------*/

add_action( 'wp_footer', 'cdh_enqueue_scripts' );
function cdh_enqueue_scripts() {
    ?>
    <script>
        jQuery(document).ready(function($) {
            $(document).on('click', '.cdh-pagination a', function(e) {
                e.preventDefault();

                var page = $(this).data('page');
                if (!page) return;

                $.ajax({
                    url: '<?php echo admin_url( 'admin-ajax.php' ); ?>',
                    type: 'POST',
                    data: {
                        action: 'cdh_load_history',
                        page: page
                    },
                    beforeSend: function () {
                        $('#cdh-history-wrapper').css('opacity', '0.5');
                    },
                    success: function(response) {
                        if (response.success) {
                            $('#cdh-history-wrapper').html(response.data);
                            $('#cdh-history-wrapper').css('opacity', '1');
                        } else {
                            alert(response.data || 'خطایی رخ داده است.');
                        }
                    }
                });
            });
        });
    </script>
    <?php
}

add_action( 'wp_head', 'cdh_custom_styles' );
function cdh_custom_styles() {
    ?>
    <style>
        .cdh-table-wrapper {
            width: 100%;
            overflow-x: auto;
        }
        .cdh-table {
            width: 100%;
            border-collapse: collapse;
            direction: rtl;
            text-align: right;
        }
        .cdh-table th,
        .cdh-table td {
            padding: 12px 15px;
            border: 1px solid #ddd;
        }
        .cdh-table th {
            background-color: #f4f4f4;
        }
        .cdh-table tr:nth-child(even) {
            background-color: #f9f9f9;
        }
        .cdh-table tr:hover {
            background-color: #eee;
        }

        @media (max-width: 600px) {
            .cdh-table,
            .cdh-table thead,
            .cdh-table tbody,
            .cdh-table th,
            .cdh-table td,
            .cdh-table tr {
                display: block;
            }
            .cdh-table tr.table-header {
                display: none;
            }
            .cdh-table tr {
                margin-bottom: 15px;
                border: 1px solid #ddd;
                border-radius: 5px;
                padding: 10px;
                background: #fff;
            }
            .cdh-table td {
                border: none;
                position: relative;
                padding-right: 50%;
            }
            .cdh-table td:before {
                content: attr(data-label);
                position: absolute;
                right: 0;
                width: 50%;
                padding-right: 15px;
                font-weight: bold;
                background-color: #f9f9f9;
            }
        }

        .cdh-pagination {
            display: flex;
            justify-content: center;
            margin-top: 20px;
        }
        .cdh-pagination a {
            margin: 0 5px;
            padding: 8px 16px;
            text-decoration: none;
            background-color: #0073aa;
            color: #fff;
            border-radius: 5px;
        }
        .cdh-pagination a:hover,
        .cdh-pagination a.active {
            background-color: #005177;
        }
    </style>
    <?php
}
