<?php
/**
 * Plugin Name: Child Sponsorship Manager
 * Description: مدیریت سرپرستی کودکان روی ووکامرس (تعهد ماهانه، پیگیری، پیامک صف‌دار، داشبورد کاربر)
 * Author: AmirparsaBarghamadi
 * Version: 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! class_exists( 'CS_Sponsorship_Plugin' ) ) :

class CS_Sponsorship_Plugin {

    private static $instance = null;
    public static $pledge_table;
    public static $sms_table;

    public static function instance() {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        global $wpdb;
        self::$pledge_table = $wpdb->prefix . 'cs_sponsorship_pledges';
        self::$sms_table    = $wpdb->prefix . 'cs_sponsorship_sms_queue';

        // ---------------- Hooks اصلی ----------------

        // endpoint داخل My Account مثل /my-account/sponsorships
        add_action( 'init', [ $this, 'register_endpoints' ] );
        add_filter( 'woocommerce_account_menu_items', [ $this, 'add_account_menu_item' ] );
        add_action( 'woocommerce_account_sponsorships_endpoint', [ $this, 'render_account_sponsorships_endpoint' ] );

        // استایل و JS
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_assets' ] );

        // هندل اکشن‌های pay / cancel روی فرانت
        add_action( 'template_redirect', [ $this, 'handle_front_actions' ] );

        // تنظیم قیمت آیتم‌های سبد برای پرداخت تعهد
        add_action( 'woocommerce_before_calculate_totals', [ $this, 'force_pledge_amount_in_cart' ], 10, 1 );
        // انتقال متای pledge به آیتم‌های سفارش
        add_action( 'woocommerce_checkout_create_order_line_item', [ $this, 'add_pledge_meta_to_order_items' ], 10, 4 );

        // متاباکس محصول کودک
        add_action( 'add_meta_boxes', [ $this, 'add_product_meta_box' ] );
        add_action( 'save_post_product', [ $this, 'save_product_meta' ], 10, 2 );

        // باکس سرپرستی روی صفحه محصول و شورت‌کد آن
        add_action( 'woocommerce_single_product_summary', [ $this, 'render_product_sponsorship_box' ], 35 );
        add_shortcode( 'charity_sponsorship_box', [ $this, 'shortcode_product_sponsorship_box' ] );

        // صفحات ادمین و تنظیمات
        add_action( 'admin_menu', [ $this, 'register_admin_pages' ] );
        add_action( 'admin_init', [ $this, 'register_settings' ] );

        // وقتی وضعیت سفارش عوض می‌شود، بررسی کن که آیا برای اولین بار paid شده یا نه
        add_action( 'woocommerce_order_status_changed', [ $this, 'handle_order_status_changed' ], 10, 4 );


        // شورت‌کدها
        add_shortcode( 'charity_sponsorship_dashboard', [ $this, 'shortcode_dashboard' ] );
        add_shortcode( 'charity_sponsorship_payments_history', [ $this, 'shortcode_payments_history' ] );
        add_shortcode( 'charity_sponsorships_account', [ $this, 'shortcode_account_sponsorships' ] );

        // کران‌جاب‌ها
        add_action( 'cs_sp_daily_events', [ __CLASS__, 'cron_daily_events' ] );
        add_action( 'cs_sp_process_sms_queue', [ __CLASS__, 'cron_process_sms_queue' ] );
    }

    /*-----------------------------------------
     *  Activation / Deactivation
     *----------------------------------------*/

    public static function activate() {
        global $wpdb;

        self::$pledge_table = $wpdb->prefix . 'cs_sponsorship_pledges';
        self::$sms_table    = $wpdb->prefix . 'cs_sponsorship_sms_queue';

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset_collate = $wpdb->get_charset_collate();

        $sql1 = "CREATE TABLE IF NOT EXISTS " . self::$pledge_table . " (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            product_id BIGINT UNSIGNED NOT NULL,
            amount BIGINT NOT NULL,
            billing_day TINYINT NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            created_at DATETIME NOT NULL,
            cancelled_at DATETIME NULL,
            last_payment_at DATETIME NULL,
            last_payment_amount BIGINT DEFAULT 0,
            total_paid BIGINT DEFAULT 0,
            meta LONGTEXT NULL,
            PRIMARY KEY (id),
            KEY user_product_status (user_id, product_id, status),
            KEY product_id (product_id),
            KEY user_id (user_id)
        ) $charset_collate;";

        $sql2 = "CREATE TABLE IF NOT EXISTS " . self::$sms_table . " (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            pledge_id BIGINT UNSIGNED NOT NULL,
            mobile VARCHAR(50) NOT NULL,
            type VARCHAR(30) NOT NULL,
            message TEXT NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            created_at DATETIME NOT NULL,
            send_after DATETIME NOT NULL,
            sent_at DATETIME NULL,
            fail_reason TEXT NULL,
            tries TINYINT NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            KEY status_send (status, send_after),
            KEY pledge_type (pledge_id, type)
        ) $charset_collate;";

        dbDelta( $sql1 );
        dbDelta( $sql2 );

        // Cron events
        if ( ! wp_next_scheduled( 'cs_sp_daily_events' ) ) {
            wp_schedule_event( time() + 3600, 'daily', 'cs_sp_daily_events' );
        }
        if ( ! wp_next_scheduled( 'cs_sp_process_sms_queue' ) ) {
            wp_schedule_event( time() + 600, 'every_five_minutes', 'cs_sp_process_sms_queue' );
        }
    }

    public static function deactivate() {
        wp_clear_scheduled_hook( 'cs_sp_daily_events' );
        wp_clear_scheduled_hook( 'cs_sp_process_sms_queue' );
    }

    /*-----------------------------------------
     *  Schedules
     *----------------------------------------*/

    public static function add_custom_cron_schedules( $schedules ) {
        if ( ! isset( $schedules['every_five_minutes'] ) ) {
            $schedules['every_five_minutes'] = [
                'interval' => 300,
                'display'  => 'Every 5 Minutes',
            ];
        }
        return $schedules;
    }

    /*-----------------------------------------
     *  Options helper
     *----------------------------------------*/

    public static function get_options() {
        $defaults = [
            'enable_global'                 => 1,
            'min_amount'                    => 10000,
            'amount_step'                   => 10000,
            'default_amount'                => 50000,
            'suggested_amounts'             => '50000,100000,200000',
            'followup_grace_days'           => 5,
            'sms_reminder_days'             => 3,
            'show_period_status_dashboard'  => 1,
            'phone_prefix'                  => '0',

            // متن شرایط فرم (آکاردئون) – پیش‌فرض خالی، از تنظیمات پر می‌کنی
            'terms_text'                    => '',

            'sms_new_enabled'               => 1,
            'sms_due_enabled'               => 1,
            'sms_reminder_enabled'          => 1,
            'sms_gateway'                   => '0098sms',
            'sms_username'                  => '',
            'sms_password'                  => '',
            'sms_from'                      => '',
            'sms_rate_limit_hour'           => 0,
            'sms_rate_limit_day'            => 0,
            'sms_min_interval_ms'           => 0,
            'sms_send_from_hour'            => '09:00',
            'sms_send_to_hour'              => '21:00',
            'sms_template_new'              => 'نیکوکار گرامی [name]، تعهد شما برای [child_name] با مبلغ [pledge_amount] تومان ثبت شد. مهلت پرداخت این دوره تا [due_date] است.',
            'sms_template_due'              => 'نیکوکار گرامی [name]، امروز روز پرداخت تعهد شما برای [child_name] است. مبلغ تعهد: [pledge_amount] تومان.',
            'sms_template_reminder'         => 'نیکوکار گرامی [name]، [remaining_days] روز تا مهلت پرداخت تعهد شما برای [child_name] باقی مانده است. مهلت تا [due_date].',
        ];

        $opts = get_option( 'cs_sp_options', [] );
        if ( ! is_array( $opts ) ) {
            $opts = [];
        }
        return array_merge( $defaults, $opts );
    }
    
    public static function get_account_url() {
    // این‌جا آدرس برگه‌ای که خودت ساختی رو بگذار
        $custom = 'https://banihashemrazavi.com/my-sponsorships/';
        return $custom;
    }


    /*-----------------------------------------
     *  Assets
     *----------------------------------------*/

    public function enqueue_assets() {
        $url = plugin_dir_url( __FILE__ );
        wp_enqueue_style(
            'cs-sp-style',
            $url . 'assets/css/child-sponsorship.css',
            [],
            '1.0.0'
        );
        wp_enqueue_script(
            'cs-sp-script',
            $url . 'assets/js/child-sponsorship.js',
            [ 'jquery' ],
            '1.0.0',
            true
        );
    }

    /*-----------------------------------------
     *  Endpoints / Account menu
     *----------------------------------------*/

    public function register_endpoints() {
        // /my-account/sponsorships
        add_rewrite_endpoint( 'sponsorships', EP_ROOT | EP_PAGES );
    }

    public function add_account_menu_item( $items ) {
        $new = [];
        foreach ( $items as $key => $label ) {
            $new[ $key ] = $label;
            if ( 'dashboard' === $key ) {
                $new['sponsorships'] = 'کودکان تحت سرپرستی';
            }
        }
        return $new;
    }

    public function render_account_sponsorships_endpoint() {
        echo $this->render_dashboard_content();
    }

    /**
     * شورت‌کد صفحه حساب سرپرستی
     * [charity_sponsorships_account]
     */
    public function shortcode_account_sponsorships( $atts = [] ) {

        if ( ! is_user_logged_in() ) {
            $login_url = wc_get_page_permalink( 'myaccount' );

            return '<div class="cs-sp-msg cs-sp-msg-warning">
                        برای مشاهده تعهدهای سرپرستی، لطفاً ابتدا
                        <a href="' . esc_url( $login_url ) . '">وارد حساب کاربری شوید</a>.
                    </div>';
        }

        return $this->render_dashboard_content();
    }

    public function shortcode_dashboard() {
        if ( ! is_user_logged_in() ) {
            return '<p class="cs-sp-notice">برای مشاهده کودکان تحت سرپرستی، ابتدا وارد شوید.</p>';
        }
        return $this->render_dashboard_content();
    }

    /*-----------------------------------------
     *  Front actions: pay / cancel
     *----------------------------------------*/

    public function handle_front_actions() {
        if ( is_admin() ) {
            return;
        }

        if ( empty( $_GET['cs_sp_action'] ) ) {
            return;
        }

        $action = sanitize_text_field( wp_unslash( $_GET['cs_sp_action'] ) );

        if ( $action === 'pay' ) {
            $this->handle_pay_action();
        } elseif ( $action === 'cancel' ) {
            $this->handle_cancel_action();
        }
    }

    private function handle_pay_action() {
        if ( ! function_exists( 'WC' ) ) {
            return;
        }

        if ( ! is_user_logged_in() ) {
            if ( function_exists( 'wc_add_notice' ) ) {
                wc_add_notice( 'برای پرداخت تعهد، ابتدا وارد حساب شوید.', 'error' );
            }
            wp_safe_redirect( wc_get_page_permalink( 'myaccount' ) );
            exit;
        }

        $pledge_id = isset( $_GET['cs_sp_pledge_id'] ) ? absint( $_GET['cs_sp_pledge_id'] ) : 0;
        if ( ! $pledge_id ) {
            return;
        }

        global $wpdb;
        $table  = self::$pledge_table;
        $pledge = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE id = %d AND status = 'active'",
                $pledge_id
            )
        );

        if ( ! $pledge ) {
            if ( function_exists( 'wc_add_notice' ) ) {
                wc_add_notice( 'تعهد یافت نشد.', 'error' );
            }
            wp_safe_redirect( self::get_account_url() );
            exit;
        }

        if ( (int) $pledge->user_id !== get_current_user_id() ) {
            if ( function_exists( 'wc_add_notice' ) ) {
                wc_add_notice( 'این تعهد متعلق به حساب کاربری شما نیست.', 'error' );
            }
            wp_safe_redirect( self::get_account_url() );
            exit;
        }

        $product = wc_get_product( $pledge->product_id );
        if ( ! $product ) {
            if ( function_exists( 'wc_add_notice' ) ) {
                wc_add_notice( 'کودک مربوط به این تعهد در دسترس نیست.', 'error' );
            }
            wp_safe_redirect( self::get_account_url() );
            exit;
        }

        // سبد را خالی می‌کنیم تا پرداخت این دوره شفاف باشد
        WC()->cart->empty_cart();

        $amount = (float) $pledge->amount;

        $cart_item_data = [
            'cs_sp_pledge_id' => $pledge->id,
            'cs_sp_amount'    => $amount,
        ];

        $cart_key = WC()->cart->add_to_cart( $product->get_id(), 1, 0, [], $cart_item_data );

        if ( ! $cart_key ) {
            if ( function_exists( 'wc_add_notice' ) ) {
                wc_add_notice( 'افزودن آیتم پرداخت این دوره به سبد خرید ناموفق بود.', 'error' );
            }
            wp_safe_redirect( self::get_account_url() );
            exit;
        }

        wp_safe_redirect( wc_get_checkout_url() );
        exit;
    }

    private function handle_cancel_action() {

    // کاربر حتماً باید لاگین باشد
    if ( ! is_user_logged_in() ) {

        // فقط ریدایرکت؛ از wc_add_notice استفاده نمی‌کنیم
        $redirect_url = method_exists( __CLASS__, 'get_account_url' )
            ? self::get_account_url()
            : home_url( '/' );

        wp_safe_redirect( $redirect_url );
        exit;
    }

    // گرفتن ID تعهد از URL
    $pledge_id = isset( $_GET['cs_sp_pledge_id'] ) ? absint( $_GET['cs_sp_pledge_id'] ) : 0;
    if ( ! $pledge_id ) {
        $redirect_url = method_exists( __CLASS__, 'get_account_url' )
            ? self::get_account_url()
            : home_url( '/' );

        wp_safe_redirect( $redirect_url );
        exit;
    }

    // چک نانس
    $nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
    if ( ! wp_verify_nonce( $nonce, 'cs_sp_cancel_pledge_' . $pledge_id ) ) {

        // نانس غلط → پیام خطا روی صفحه سرپرستی
        $redirect_url = method_exists( __CLASS__, 'get_account_url' )
            ? self::get_account_url()
            : home_url( '/' );

        $redirect_url = add_query_arg( 'cs_sp_msg', 'cancel_invalid', $redirect_url );
        wp_safe_redirect( $redirect_url );
        exit;
    }

    // پیدا کردن رکورد تعهد
    global $wpdb;
    $table  = self::$pledge_table;

    $pledge = $wpdb->get_row(
        $wpdb->prepare(
            "SELECT * FROM {$table} WHERE id = %d",
            $pledge_id
        )
    );

    if ( ! $pledge ) {
        $redirect_url = method_exists( __CLASS__, 'get_account_url' )
            ? self::get_account_url()
            : home_url( '/' );

        $redirect_url = add_query_arg( 'cs_sp_msg', 'cancel_not_found', $redirect_url );
        wp_safe_redirect( $redirect_url );
        exit;
    }

    // چک اینکه این تعهد برای همین کاربر است
    if ( (int) $pledge->user_id !== get_current_user_id() ) {

        $redirect_url = method_exists( __CLASS__, 'get_account_url' )
            ? self::get_account_url()
            : home_url( '/' );

        $redirect_url = add_query_arg( 'cs_sp_msg', 'cancel_forbidden', $redirect_url );
        wp_safe_redirect( $redirect_url );
        exit;
    }

    // آپدیت وضعیت به cancelled
    $updated = $wpdb->update(
        $table,
        array(
            'status'       => 'cancelled',
            'cancelled_at' => current_time( 'mysql' ),
        ),
        array( 'id' => $pledge_id ),
        array( '%s', '%s' ),
        array( '%d' )
    );

    // ساختن URL برگشت به صفحه سرپرستی + کد پیام
    $redirect_url = method_exists( __CLASS__, 'get_account_url' )
        ? self::get_account_url()
        : home_url( '/' );

    if ( false === $updated ) {
        $redirect_url = add_query_arg( 'cs_sp_msg', 'cancel_error', $redirect_url );
    } else {
        $redirect_url = add_query_arg( 'cs_sp_msg', 'cancel_ok', $redirect_url );
    }

    wp_safe_redirect( $redirect_url );
    exit;
}


    

    /**
     * قیمت آیتم‌های پرداخت تعهد را به مبلغ تعهد ست می‌کند
     */
    public function force_pledge_amount_in_cart( $cart ) {
        if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
            return;
        }
        if ( ! $cart instanceof WC_Cart ) {
            return;
        }

        foreach ( $cart->get_cart() as $cart_item_key => $cart_item ) {
            if ( isset( $cart_item['cs_sp_amount'] ) && isset( $cart_item['data'] ) && $cart_item['data'] instanceof WC_Product ) {
                $price = (float) $cart_item['cs_sp_amount'];
                $cart_item['data']->set_price( $price );
            }
        }
    }

    /**
     * انتقال متای pledge به آیتم‌های سفارش
     */
    public function add_pledge_meta_to_order_items( $item, $cart_item_key, $values, $order ) {
        if ( isset( $values['cs_sp_pledge_id'] ) ) {
            $item->add_meta_data( 'cs_sp_pledge_id', (int) $values['cs_sp_pledge_id'], true );
        }
        if ( isset( $values['cs_sp_amount'] ) ) {
            $item->add_meta_data( 'cs_sp_amount', (float) $values['cs_sp_amount'], true );
        }
    }

    /*-----------------------------------------
     *  داشبورد کاربر
     *----------------------------------------*/

    private function render_dashboard_content() {
        $user_id = get_current_user_id();
        if ( ! $user_id ) {
            return '<p class="cs-sp-notice">لطفاً ابتدا وارد شوید.</p>';
        }

        global $wpdb;
        $table = self::$pledge_table;

        $child_id = isset( $_GET['child_id'] ) ? intval( $_GET['child_id'] ) : 0;

        if ( $child_id > 0 ) {
            return $this->render_pledge_form_for_child( $user_id, $child_id );
        }

        $pledges = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE user_id = %d AND status = 'active' ORDER BY created_at DESC",
                $user_id
            )
        );

                $opts = self::get_options();

        // کد پیام عملیات (لغو تعهد و ... ، از URL می‌آید)
        $msg_code = isset( $_GET['cs_sp_msg'] ) ? sanitize_key( $_GET['cs_sp_msg'] ) : '';

        ob_start();
        ?>
        <div class="cs-sp-dashboard">

            <?php
            if ( $msg_code ) {
                echo '<div class="cs-sp-account-notice cs-sp-account-notice--' . esc_attr( $msg_code ) . '">';

                switch ( $msg_code ) {
                    case 'cancel_ok':
                        echo 'تعهد با موفقیت لغو شد.';
                        break;

                    case 'cancel_error':
                        echo 'در لغو تعهد خطایی رخ داد. لطفاً دوباره تلاش کنید.';
                        break;

                    case 'cancel_invalid':
                        echo 'درخواست لغو تعهد معتبر نبود.';
                        break;

                    case 'cancel_not_found':
                        echo 'تعهد مورد نظر یافت نشد.';
                        break;

                    case 'cancel_forbidden':
                        echo 'شما مجاز به لغو این تعهد نیستید.';
                        break;
                }

                echo '</div>';
            }
            ?>
            <h2>کودکان تحت سرپرستی شما</h2>
            <?php if ( empty( $pledges ) ) : ?>
                <p>در حال حاضر هیچ کودکی را تحت سرپرستی ندارید.</p>
            <?php else : ?>
                <div class="cs-sp-cards">
                    <?php foreach ( $pledges as $pledge ) :
                        $product = wc_get_product( $pledge->product_id );
                        if ( ! $product ) continue;

                        $due_info   = $this->get_due_info_for_pledge( $pledge, $opts );
                        $is_paid    = $this->is_pledge_paid_this_period( $pledge, $due_info, $opts );
                        $user       = get_userdata( $pledge->user_id );
                        $username   = $user ? $user->display_name : 'نیکوکار گرامی';
                        $join_date  = $this->format_jalali_from_mysql( $pledge->created_at );
                        $last_pay   = $pledge->last_payment_at ? $this->format_jalali_from_mysql( $pledge->last_payment_at ) : '-';
                        $last_amt   = $pledge->last_payment_amount ? number_format( $pledge->last_payment_amount ) . ' تومان' : '-';
                        $total_paid = $pledge->total_paid ? number_format( $pledge->total_paid ) . ' تومان' : '0 تومان';
                        $current_period_paid = $due_info ? $this->get_current_period_paid_amount( $pledge, $due_info ) : 0;
                        $current_period_paid_label = $current_period_paid ? number_format( $current_period_paid ) . ' تومان' : '0 تومان';
                        ?>
                        <div class="cs-sp-card">
                            <div class="cs-sp-card-header">
                                <div class="cs-sp-card-image">
                                    <?php echo $product->get_image( 'thumbnail' ); ?>
                                </div>
                                <div class="cs-sp-card-title">
                                    <h3><?php echo esc_html( $product->get_name() ); ?></h3>
                                    <p class="cs-sp-card-intro">
                                        نیکوکار گرامی <?php echo esc_html( $username ); ?>،<br>
                                        زمان پرداخت شما روز <?php echo intval( $pledge->billing_day ); ?> هر ماه است و
                                        مبلغ تعهد شما <?php echo number_format( $pledge->amount ); ?> تومان می‌باشد.
                                    </p>
                                </div>
                            </div>

                            <div class="cs-sp-card-body">
                                <div class="cs-sp-info-row">
                                    <span>تاریخ عضویت در طرح:</span>
                                    <strong><?php echo esc_html( $join_date ); ?></strong>
                                </div>
                                <div class="cs-sp-info-row">
                                    <span>تاریخ آخرین پرداخت:</span>
                                    <strong><?php echo esc_html( $last_pay ); ?></strong>
                                </div>
                                <div class="cs-sp-info-row">
                                    <span>مبلغ آخرین پرداخت:</span>
                                    <strong><?php echo esc_html( $last_amt ); ?></strong>
                                </div>
                                <div class="cs-sp-info-row">
                                    <span>جمع پرداختی‌های این دوره:</span>
                                    <strong><?php echo esc_html( $current_period_paid_label ); ?></strong>
                                </div>

                                <?php if ( ! empty( $opts['show_period_status_dashboard'] ) && $due_info ) : ?>
                                    <div class="cs-sp-period-status">
                                        <?php
                                        if ( $is_paid ) {
                                            echo '<p class="cs-sp-status-paid">پرداخت این دوره انجام شده است.</p>';
                                        } else {
                                            $due_label = $this->format_jalali_from_timestamp( $due_info['due_ts'] );
                                            $remain    = intval( $due_info['remaining_days'] );
                                            if ( $remain < 0 ) {
                                                echo '<p class="cs-sp-status-missed">این دوره بدون پرداخت به پایان رسیده است. از ماه جدید دوباره محاسبه می‌شود.</p>';
                                            } else {
                                                echo '<p class="cs-sp-status-unpaid">تعهد این دوره هنوز پرداخت نشده است. مهلت تا <strong>' . esc_html( $due_label ) . '</strong> (';
                                                echo $remain === 0 ? 'امروز' : ( $remain . ' روز باقی مانده' );
                                                echo ').</p>';
                                            }
                                        }
                                        ?>
                                    </div>
                                <?php endif; ?>
                            </div>

                            <div class="cs-sp-card-actions">
                                <?php
                                $pay_url = add_query_arg(
                                    [
                                        'cs_sp_action'    => 'pay',
                                        'cs_sp_pledge_id' => $pledge->id,
                                    ],
                                    wc_get_checkout_url()
                                );
                                ?>
                                <a class="button cs-sp-btn-primary" href="<?php echo esc_url( $pay_url ); ?>">
                                    پرداخت این دوره
                                </a>

                                <?php
                                $cancel_url = wp_nonce_url(
                                    add_query_arg(
                                        [
                                            'cs_sp_action'    => 'cancel',
                                            'cs_sp_pledge_id' => $pledge->id,
                                        ],
                                        self::get_account_url()
                                    ),
                                    'cs_sp_cancel_pledge_' . $pledge->id
                                );
                                ?>
                                <a class="button cs-sp-btn-secondary" href="<?php echo esc_url( $cancel_url ); ?>">
                                    لغو تعهد
                                </a>
                            </div>

                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
        <?php

        $this->maybe_render_random_children();

        return ob_get_clean();
    }

    private function render_pledge_form_for_child( $user_id, $product_id ) {
        $product = wc_get_product( $product_id );
        if ( ! $product ) {
            return '<p class="cs-sp-notice">کودک مورد نظر یافت نشد.</p>';
        }

        global $wpdb;
        $table = self::$pledge_table;

        $existing = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE user_id = %d AND product_id = %d AND status = 'active' LIMIT 1",
                $user_id,
                $product_id
            )
        );

        if ( $existing ) {
            $url = self::get_account_url();
            return '<p class="cs-sp-notice">شما قبلاً این کودک را به سرپرستی گرفته‌اید. <a href="' . esc_url( $url ) . '">مشاهده کودکان تحت سرپرستی</a></p>';
        }

        $opts       = self::get_options();
        $terms_text = isset( $opts['terms_text'] ) ? trim( $opts['terms_text'] ) : '';

        if ( isset( $_POST['cs_sp_pledge_nonce'] ) && wp_verify_nonce( $_POST['cs_sp_pledge_nonce'], 'cs_sp_pledge_' . $product_id ) ) {
            $amount      = isset( $_POST['cs_sp_amount'] ) ? intval( str_replace( ',', '', $_POST['cs_sp_amount'] ) ) : 0;
            $billing_day = isset( $_POST['cs_sp_billing_day'] ) ? intval( $_POST['cs_sp_billing_day'] ) : 0;
            $agree       = ! empty( $_POST['cs_sp_agree'] );

            $errors = [];

            if ( $amount < intval( $opts['min_amount'] ) ) {
                $errors[] = 'مبلغ تعهد کمتر از حداقل مجاز است.';
            }

            if ( $billing_day < 1 || $billing_day > 29 ) {
                $errors[] = 'روز تعهد باید بین ۱ تا ۲۹ باشد.';
            }

            if ( ! $agree ) {
                $errors[] = 'برای ثبت تعهد لازم است شرایط را بپذیرید.';
            }

            if ( empty( $errors ) ) {
                $now = current_time( 'mysql' );
                $wpdb->insert(
                    $table,
                    [
                        'user_id'       => $user_id,
                        'product_id'    => $product_id,
                        'amount'        => $amount,
                        'billing_day'   => $billing_day,
                        'status'        => 'active',
                        'created_at'    => $now,
                        'last_payment_at'       => null,
                        'last_payment_amount'   => 0,
                        'total_paid'            => 0,
                        'meta'                  => maybe_serialize( [] ),
                    ],
                    [
                        '%d','%d','%d','%d','%s','%s','%s','%d','%d','%s'
                    ]
                );

                $pledge_id = $wpdb->insert_id;
                $pledge    = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $pledge_id ) );
                $due_info  = $this->get_due_info_for_pledge( $pledge, $opts );

                if ( ! empty( $opts['sms_new_enabled'] ) ) {
                    self::queue_sms_event( 'new', $pledge, $due_info, $opts );
                }

                $url = self::get_account_url();
                return '<p class="cs-sp-notice cs-sp-notice-success">تعهد شما با موفقیت ثبت شد. <a href="' . esc_url( $url ) . '">مشاهده کودکان تحت سرپرستی</a></p>';
            } else {
                echo '<div class="cs-sp-errors">';
                foreach ( $errors as $err ) {
                    echo '<p>' . esc_html( $err ) . '</p>';
                }
                echo '</div>';
            }
        }

        $default_amount = intval( $opts['default_amount'] );
        $suggested      = array_filter( array_map( 'trim', explode( ',', $opts['suggested_amounts'] ) ) );
        $today_ts       = current_time( 'timestamp' );
        list( $jy, $jm, $jd ) = $this->gregorian_to_jalali( date( 'Y', $today_ts ), date( 'm', $today_ts ), date( 'd', $today_ts ) );
        $default_day = ( $jd >= 1 && $jd <= 29 ) ? $jd : 29;

        ob_start();
        ?>
        <div class="cs-sp-pledge-form-wrapper">
            <div class="cs-sp-pledge-header">
                <div class="cs-sp-card-image">
                    <?php echo $product->get_image( 'medium' ); ?>
                </div>
                <div class="cs-sp-card-title">
                    <h2>سرپرستی <?php echo esc_html( $product->get_name() ); ?></h2>
                    <p><?php echo wp_kses_post( $product->get_short_description() ); ?></p>
                </div>
            </div>

            <form method="post" class="cs-sp-pledge-form">
                <?php wp_nonce_field( 'cs_sp_pledge_' . $product_id, 'cs_sp_pledge_nonce' ); ?>

                <div class="cs-sp-form-row">
                    <label for="cs_sp_amount">مبلغ تعهد (تومان)</label>
                    <div class="cs-sp-number-input cs-sp-number-input--amount">
                        <button type="button" class="cs-sp-btn-minus" data-target="cs_sp_amount">-</button>
                        <input type="text" id="cs_sp_amount" name="cs_sp_amount"
                               value="<?php echo esc_attr( $default_amount ); ?>"
                               data-step="<?php echo intval( $opts['amount_step'] ); ?>"
                               data-min="<?php echo intval( $opts['min_amount'] ); ?>"
                               autocomplete="off">
                        <span class="cs-sp-input-suffix">تومان</span>
                        <button type="button" class="cs-sp-btn-plus" data-target="cs_sp_amount">+</button>
                    </div>
                    <small>حداقل مبلغ تعهد: <?php echo number_format( $opts['min_amount'] ); ?> تومان</small>
                    <?php if ( ! empty( $suggested ) ) : ?>
                        <div class="cs-sp-suggested">
                            <span>مبالغ پیشنهادی:</span>
                            <?php foreach ( $suggested as $s ) :
                                $s_val = intval( $s );
                                if ( $s_val <= 0 ) continue;
                                ?>
                                <button type="button" class="cs-sp-suggested-btn" data-value="<?php echo esc_attr( $s_val ); ?>">
                                    <?php echo number_format( $s_val ); ?>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="cs-sp-form-row">
                    <label for="cs_sp_billing_day">تاریخ پرداخت حمایت در ماه بعد</label>
                    <div class="cs-sp-number-input cs-sp-number-input--day">
                        <button type="button" class="cs-sp-btn-minus" data-target="cs_sp_billing_day">-</button>
                        <input type="number" id="cs_sp_billing_day" name="cs_sp_billing_day"
                               value="<?php echo esc_attr( $default_day ); ?>" min="1" max="29"
                               data-suffix="هر ماه">
                        <span class="cs-sp-input-suffix">هر ماه</span>
                        <button type="button" class="cs-sp-btn-plus" data-target="cs_sp_billing_day">+</button>
                    </div>
                </div>

                <div class="cs-sp-form-row cs-sp-terms">
                    <label>
                        <input type="checkbox" name="cs_sp_agree" value="1">
                        شرایط و ضوابط طرح سرپرستی را می‌پذیرم.
                    </label>
                    <div class="cs-sp-terms-accordion">
                        <button type="button" class="cs-sp-accordion-toggle">مشاهده شرایط</button>
                        <div class="cs-sp-accordion-content">
                            <?php if ( $terms_text !== '' ) : ?>
                                <p><?php echo wp_kses_post( nl2br( $terms_text ) ); ?></p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <div class="cs-sp-form-actions">
                    <button type="submit" class="button cs-sp-btn-primary">ثبت تعهد</button>
                </div>
            </form>
        </div>
        <?php
        return ob_get_clean();
    }

    private function maybe_render_random_children() {
        if ( ! function_exists( 'wc_get_products' ) ) {
            return;
        }

        $args = [
            'status'  => 'publish',
            'limit'   => 4,
            'orderby' => 'rand',
            'meta_key'   => '_cs_sp_is_child',
            'meta_value' => 'yes',
        ];
        $products = wc_get_products( $args );
        if ( empty( $products ) ) {
            return;
        }

        echo '<div class="cs-sp-random-children">';
        echo '<h3>کودکان دیگر نیازمند حمایت</h3>';
        echo '<div class="cs-sp-cards">';
        foreach ( $products as $product ) {
            echo '<div class="cs-sp-card">';
            echo '<div class="cs-sp-card-image">' . $product->get_image( 'woocommerce_thumbnail' ) . '</div>';
            echo '<div class="cs-sp-card-body">';
            echo '<h4>' . esc_html( $product->get_name() ) . '</h4>';
            echo '<p>' . wp_kses_post( wp_trim_words( $product->get_short_description(), 20 ) ) . '</p>';
            echo '<a class="button cs-sp-btn-primary" href="' . esc_url( get_permalink( $product->get_id() ) ) . '">مشاهده کودک</a>';
            echo '</div></div>';
        }
        echo '</div></div>';
    }

    /*-----------------------------------------
     *  Product meta box (ادمین هر کودک)
     *----------------------------------------*/

    public function add_product_meta_box() {
        add_meta_box(
            'cs_sp_child_sponsorship',
            'سرپرستی این کودک',
            [ $this, 'render_product_meta_box' ],
            'product',
            'normal',
            'default'
        );
    }

    public function render_product_meta_box( $post ) {
        wp_nonce_field( 'cs_sp_save_product_meta_' . $post->ID, 'cs_sp_product_nonce' );
        $is_child = get_post_meta( $post->ID, '_cs_sp_is_child', true ) === 'yes';

        ?>
        <p>
            <label>
                <input type="checkbox" name="cs_sp_is_child" value="yes" <?php checked( $is_child ); ?>>
                این محصول به عنوان کودک قابل سرپرستی فعال باشد.
            </label>
        </p>
        <hr>
        <?php

        if ( ! $is_child ) {
            echo '<p>برای مشاهده لیست خیرین این کودک، ابتدا تیک بالا را فعال و ذخیره کنید.</p>';
            return;
        }

        global $wpdb;
        $table = self::$pledge_table;

        $pledges = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE product_id = %d AND status = 'active' ORDER BY created_at DESC",
                $post->ID
            )
        );

        echo '<h4>لیست تعهدهای فعال برای این کودک</h4>';

        if ( empty( $pledges ) ) {
            echo '<p>در حال حاضر هیچ خیّری برای این کودک تعهد فعال ندارد.</p>';
        } else {
            echo '<table class="widefat striped">';
            echo '<thead><tr>';
            echo '<th>خیّر</th>';
            echo '<th>شماره همراه</th>';
            echo '<th>تاریخ تعهد</th>';
            echo '<th>مبلغ تعهد</th>';
            echo '<th>آخرین پرداخت</th>';
            echo '<th>مبلغ آخرین پرداخت</th>';
            echo '<th>جمع کل پرداختی</th>';
            echo '</tr></thead><tbody>';

            foreach ( $pledges as $p ) {
                $user   = get_userdata( $p->user_id );
                $name   = $user ? $user->display_name : 'کاربر #' . $p->user_id;
                $mobile = $this->get_user_mobile( $p->user_id );
                $created_at = $this->format_jalali_from_mysql( $p->created_at );
                $last_pay   = $p->last_payment_at ? $this->format_jalali_from_mysql( $p->last_payment_at ) : '-';
                $last_amt   = $p->last_payment_amount ? number_format( $p->last_payment_amount ) . ' تومان' : '-';
                $total_paid = $p->total_paid ? number_format( $p->total_paid ) . ' تومان' : '0 تومان';

                echo '<tr>';
                echo '<td>' . esc_html( $name ) . '</td>';
                echo '<td>' . esc_html( $mobile ?: '-' ) . '</td>';
                echo '<td>' . esc_html( $created_at ) . '</td>';
                echo '<td>' . number_format( $p->amount ) . ' تومان</td>';
                echo '<td>' . esc_html( $last_pay ) . '</td>';
                echo '<td>' . esc_html( $last_amt ) . '</td>';
                echo '<td>' . esc_html( $total_paid ) . '</td>';
                echo '</tr>';
            }

            echo '</tbody></table>';
        }

        ?>
        <h4>افزودن تعهد دستی برای این کودک</h4>
        <p>برای افزودن خیّر جدید، ابتدا مطمئن شوید کاربر در سیستم ثبت‌نام کرده و شماره موبایلش ذخیره شده است.</p>
        <table class="form-table">
            <tr>
                <th><label for="cs_sp_admin_mobile">شماره همراه (بدون فاصله)</label></th>
                <td><input type="text" name="cs_sp_admin_mobile" id="cs_sp_admin_mobile" value="" class="regular-text"></td>
            </tr>
            <tr>
                <th><label for="cs_sp_admin_amount">مبلغ تعهد (تومان)</label></th>
                <td><input type="number" name="cs_sp_admin_amount" id="cs_sp_admin_amount" value="" class="regular-text"></td>
            </tr>
            <tr>
                <th><label for="cs_sp_admin_billing_day">روز پرداخت (۱ تا ۲۹)</label></th>
                <td><input type="number" name="cs_sp_admin_billing_day" id="cs_sp_admin_billing_day" min="1" max="29" value=""></td>
            </tr>
        </table>
        <p>
            <button type="submit" name="cs_sp_admin_add_pledge" value="1" class="button button-primary">
                افزودن تعهد
            </button>
        </p>
        <?php
    }

    public function save_product_meta( $post_id, $post ) {
        if ( ! isset( $_POST['cs_sp_product_nonce'] ) ||
             ! wp_verify_nonce( $_POST['cs_sp_product_nonce'], 'cs_sp_save_product_meta_' . $post_id ) ) {
            return;
        }

        $is_child = isset( $_POST['cs_sp_is_child'] ) && $_POST['cs_sp_is_child'] === 'yes';
        update_post_meta( $post_id, '_cs_sp_is_child', $is_child ? 'yes' : 'no' );

        if ( isset( $_POST['cs_sp_admin_add_pledge'] ) ) {
            $mobile      = isset( $_POST['cs_sp_admin_mobile'] ) ? trim( $_POST['cs_sp_admin_mobile'] ) : '';
            $amount      = isset( $_POST['cs_sp_admin_amount'] ) ? intval( $_POST['cs_sp_admin_amount'] ) : 0;
            $billing_day = isset( $_POST['cs_sp_admin_billing_day'] ) ? intval( $_POST['cs_sp_admin_billing_day'] ) : 0;

            if ( $mobile && $amount > 0 && $billing_day >= 1 && $billing_day <= 29 ) {
                $user_id = $this->find_user_by_mobile( $mobile );
                if ( ! $user_id ) {
                    add_filter( 'redirect_post_location', function( $location ) {
                        return add_query_arg( 'cs_sp_admin_notice', 'no_user_for_mobile', $location );
                    } );
                } else {
                    global $wpdb;
                    $opts  = self::get_options();
                    $table = self::$pledge_table;

                    $existing = $wpdb->get_var(
                        $wpdb->prepare(
                            "SELECT id FROM {$table} WHERE user_id = %d AND product_id = %d AND status = 'active'",
                            $user_id,
                            $post_id
                        )
                    );
                    if ( $existing ) {
                        add_filter( 'redirect_post_location', function( $location ) {
                            return add_query_arg( 'cs_sp_admin_notice', 'already_exists', $location );
                        } );
                    } else {
                        $now = current_time( 'mysql' );
                        $wpdb->insert(
                            $table,
                            [
                                'user_id'       => $user_id,
                                'product_id'    => $post_id,
                                'amount'        => $amount,
                                'billing_day'   => $billing_day,
                                'status'        => 'active',
                                'created_at'    => $now,
                                'last_payment_at'       => null,
                                'last_payment_amount'   => 0,
                                'total_paid'            => 0,
                                'meta'                  => maybe_serialize( [] ),
                            ]
                        );
                        $pledge_id = $wpdb->insert_id;
                        $pledge    = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $pledge_id ) );
                        $due_info  = $this->get_due_info_for_pledge( $pledge, $opts );
                        if ( ! empty( $opts['sms_new_enabled'] ) ) {
                            self::queue_sms_event( 'new', $pledge, $due_info, $opts );
                        }
                        add_filter( 'redirect_post_location', function( $location ) {
                            return add_query_arg( 'cs_sp_admin_notice', 'added', $location );
                        } );
                    }
                }
            }
        }
    }

    /*-----------------------------------------
     *  Product page button + شورت‌کد
     *----------------------------------------*/

    public function shortcode_product_sponsorship_box( $atts = [] ) {
        if ( function_exists( 'is_product' ) && ! is_product() ) {
            return '';
        }

        if ( ! method_exists( $this, 'render_product_sponsorship_box' ) ) {
            return '';
        }

        ob_start();
        $this->render_product_sponsorship_box();
        return ob_get_clean();
    }

    public function render_product_sponsorship_box() {
        global $product;
        if ( ! $product instanceof WC_Product ) {
            return;
        }

        $is_child = get_post_meta( $product->get_id(), '_cs_sp_is_child', true ) === 'yes';
        if ( ! $is_child ) {
            return;
        }

        // آدرس پایه داشبورد سرپرستی در My Account
        $base_url = self::get_account_url();
        $child_id = $product->get_id();

        // اگر کاربر لاگین است، چک کنیم آیا سرپرست این کودک هست یا نه
        if ( is_user_logged_in() ) {
            global $wpdb;
            $table   = self::$pledge_table;
            $user_id = get_current_user_id();

            $has = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT id FROM {$table} WHERE user_id = %d AND product_id = %d AND status = 'active' LIMIT 1",
                    $user_id,
                    $child_id
                )
            );

            if ( $has ) {
                // کاربر الان سرپرست این کودک است
                echo '<div class="cs-sp-product-box cs-sp-product-box-active">';
                echo '<p>شما سرپرست این کودک هستید.</p>';
                echo '<a class="button cs-sp-btn-primary" href="' . esc_url( $base_url ) . '">مشاهده وضعیت سرپرستی</a>';
                echo '</div>';
                return;
            }
        }

        // حالت عادی: هنوز سرپرستی این کودک را نگرفته (یا لاگین نیست)
        $url = add_query_arg( 'child_id', $child_id, $base_url );

        echo '<div class="cs-sp-product-box">';
        echo '<a class="button cs-sp-btn-primary" href="' . esc_url( $url ) . '">سرپرستی کودک</a>';
        echo '<p class="cs-sp-product-hint">با سرپرستی، تعهد ماهانه برای حمایت از این کودک ثبت می‌کنید.</p>';
        echo '</div>';
    }
    /*-----------------------------------------
     *  Settings / Admin pages
     *----------------------------------------*/

    public function register_admin_pages() {
        $hook = add_menu_page(
            'سرپرستی کودکان',
            'سرپرستی کودکان',
            'manage_woocommerce',
            'cs_sp_settings',
            [ $this, 'render_settings_page' ],
            'dashicons-heart',
            56
        );

        add_submenu_page(
            'cs_sp_settings',
            'پیگیری تعهدها',
            'پیگیری تعهدها',
            'manage_woocommerce',
            'cs_sp_followups',
            [ $this, 'render_followups_page' ]
        );

        add_submenu_page(
            'cs_sp_settings',
            'حامیان',
            'حامیان',
            'manage_woocommerce',
            'cs_sp_supporters',
            [ $this, 'render_supporters_page' ]
        );

        add_action( "load-$hook", [ $this, 'maybe_admin_notices' ] );
    }

    public function maybe_admin_notices() {
        if ( isset( $_GET['cs_sp_admin_notice'] ) ) {
            $code = sanitize_text_field( $_GET['cs_sp_admin_notice'] );
            if ( $code === 'no_user_for_mobile' ) {
                add_action( 'admin_notices', function() {
                    echo '<div class="notice notice-error"><p>کاربری با این شماره موبایل یافت نشد. ابتدا کاربر را ایجاد و شماره را ثبت کنید.</p></div>';
                } );
            } elseif ( $code === 'already_exists' ) {
                add_action( 'admin_notices', function() {
                    echo '<div class="notice notice-warning"><p>برای این کودک و این شماره موبایل قبلاً تعهد فعال وجود دارد.</p></div>';
                } );
            } elseif ( $code === 'added' ) {
                add_action( 'admin_notices', function() {
                    echo '<div class="notice notice-success"><p>تعهد جدید برای این کودک ثبت شد.</p></div>';
                } );
            }
        }
    }

    public function register_settings() {
        register_setting( 'cs_sp_settings_group', 'cs_sp_options' );

        // بخش تنظیمات کلی
        add_settings_section(
            'cs_sp_general',
            'تنظیمات کلی',
            '__return_false',
            'cs_sp_settings'
        );

        add_settings_field(
            'enable_global',
            'فعال بودن سیستم سرپرستی',
            [ $this, 'field_checkbox' ],
            'cs_sp_settings',
            'cs_sp_general',
            [ 'label_for' => 'enable_global', 'option_key' => 'enable_global' ]
        );

        add_settings_field(
            'min_amount',
            'حداقل مبلغ تعهد (تومان)',
            [ $this, 'field_text' ],
            'cs_sp_settings',
            'cs_sp_general',
            [ 'label_for' => 'min_amount', 'option_key' => 'min_amount' ]
        );

        add_settings_field(
            'amount_step',
            'گام تغییر مبلغ با دکمه‌های + و - (تومان)',
            [ $this, 'field_text' ],
            'cs_sp_settings',
            'cs_sp_general',
            [ 'label_for' => 'amount_step', 'option_key' => 'amount_step' ]
        );

        add_settings_field(
            'default_amount',
            'مبلغ پیشنهادی پیش‌فرض (تومان)',
            [ $this, 'field_text' ],
            'cs_sp_settings',
            'cs_sp_general',
            [ 'label_for' => 'default_amount', 'option_key' => 'default_amount' ]
        );

        add_settings_field(
            'suggested_amounts',
            'لیست مبالغ پیشنهادی (با کاما جدا کنید)',
            [ $this, 'field_text' ],
            'cs_sp_settings',
            'cs_sp_general',
            [ 'label_for' => 'suggested_amounts', 'option_key' => 'suggested_amounts' ]
        );

        add_settings_field(
            'followup_grace_days',
            'تعداد روزهای مهلت قبل از سررسید (برای پیگیری/مهلت)',
            [ $this, 'field_text' ],
            'cs_sp_settings',
            'cs_sp_general',
            [ 'label_for' => 'followup_grace_days', 'option_key' => 'followup_grace_days' ]
        );

        add_settings_field(
            'sms_reminder_days',
            'چند روز مانده به سررسید پیامک پیگیری ارسال شود؟',
            [ $this, 'field_text' ],
            'cs_sp_settings',
            'cs_sp_general',
            [ 'label_for' => 'sms_reminder_days', 'option_key' => 'sms_reminder_days' ]
        );

        add_settings_field(
            'show_period_status_dashboard',
            'نمایش وضعیت این دوره در داشبورد کاربر',
            [ $this, 'field_checkbox' ],
            'cs_sp_settings',
            'cs_sp_general',
            [ 'label_for' => 'show_period_status_dashboard', 'option_key' => 'show_period_status_dashboard' ]
        );

        // متن شرایط فرم (آکاردئون)
        add_settings_field(
            'terms_text',
            'متن شرایط و ضوابط فرم سرپرستی',
            [ $this, 'field_textarea' ],
            'cs_sp_settings',
            'cs_sp_general',
            [ 'label_for' => 'terms_text', 'option_key' => 'terms_text' ]
        );

        // بخش تنظیمات موبایل/پیامک
        add_settings_section(
            'cs_sp_phone_sms',
            'تنظیمات شماره موبایل و پیامک',
            '__return_false',
            'cs_sp_settings'
        );

        add_settings_field(
            'phone_prefix',
            'پیشوند شماره موبایل برای ارسال (مثلاً 0 یا 0098)',
            [ $this, 'field_text' ],
            'cs_sp_settings',
            'cs_sp_phone_sms',
            [ 'label_for' => 'phone_prefix', 'option_key' => 'phone_prefix' ]
        );

        add_settings_field(
            'sms_gateway',
            'کد گیت‌وی (نام فایل در پوشه gateways، مثلاً 0098sms)',
            [ $this, 'field_text' ],
            'cs_sp_settings',
            'cs_sp_phone_sms',
            [ 'label_for' => 'sms_gateway', 'option_key' => 'sms_gateway' ]
        );

        add_settings_field(
            'sms_username',
            'نام کاربری پنل پیامک',
            [ $this, 'field_text' ],
            'cs_sp_settings',
            'cs_sp_phone_sms',
            [ 'label_for' => 'sms_username', 'option_key' => 'sms_username' ]
        );

        add_settings_field(
            'sms_password',
            'رمز پنل پیامک',
            [ $this, 'field_password' ],
            'cs_sp_settings',
            'cs_sp_phone_sms',
            [ 'label_for' => 'sms_password', 'option_key' => 'sms_password' ]
        );

        add_settings_field(
            'sms_from',
            'شماره ارسال‌کننده (فرستنده)',
            [ $this, 'field_text' ],
            'cs_sp_settings',
            'cs_sp_phone_sms',
            [ 'label_for' => 'sms_from', 'option_key' => 'sms_from' ]
        );

        add_settings_field(
            'sms_new_enabled',
            'ارسال پیامک هنگام ثبت تعهد جدید',
            [ $this, 'field_checkbox' ],
            'cs_sp_settings',
            'cs_sp_phone_sms',
            [ 'label_for' => 'sms_new_enabled', 'option_key' => 'sms_new_enabled' ]
        );

        add_settings_field(
            'sms_due_enabled',
            'ارسال پیامک در روز سررسید',
            [ $this, 'field_checkbox' ],
            'cs_sp_settings',
            'cs_sp_phone_sms',
            [ 'label_for' => 'sms_due_enabled', 'option_key' => 'sms_due_enabled' ]
        );

        add_settings_field(
            'sms_reminder_enabled',
            'ارسال پیامک پیگیری (Y روز مانده)',
            [ $this, 'field_checkbox' ],
            'cs_sp_settings',
            'cs_sp_phone_sms',
            [ 'label_for' => 'sms_reminder_enabled', 'option_key' => 'sms_reminder_enabled' ]
        );

        add_settings_field(
            'sms_rate_limit_hour',
            'حداکثر تعداد SMS در هر ساعت (۰ = بدون محدودیت)',
            [ $this, 'field_text' ],
            'cs_sp_settings',
            'cs_sp_phone_sms',
            [ 'label_for' => 'sms_rate_limit_hour', 'option_key' => 'sms_rate_limit_hour' ]
        );

        add_settings_field(
            'sms_rate_limit_day',
            'حداکثر تعداد SMS در هر روز (۰ = بدون محدودیت)',
            [ $this, 'field_text' ],
            'cs_sp_settings',
            'cs_sp_phone_sms',
            [ 'label_for' => 'sms_rate_limit_day', 'option_key' => 'sms_rate_limit_day' ]
        );

        add_settings_field(
            'sms_min_interval_ms',
            'حداقل فاصله بین دو ارسال (میلی‌ثانیه، ۰ = بدون محدودیت)',
            [ $this, 'field_text' ],
            'cs_sp_settings',
            'cs_sp_phone_sms',
            [ 'label_for' => 'sms_min_interval_ms', 'option_key' => 'sms_min_interval_ms' ]
        );

        add_settings_field(
            'sms_send_from_hour',
            'ساعت شروع مجاز ارسال (HH:MM)',
            [ $this, 'field_text' ],
            'cs_sp_settings',
            'cs_sp_phone_sms',
            [ 'label_for' => 'sms_send_from_hour', 'option_key' => 'sms_send_from_hour' ]
        );

        add_settings_field(
            'sms_send_to_hour',
            'ساعت پایان مجاز ارسال (HH:MM)',
            [ $this, 'field_text' ],
            'cs_sp_settings',
            'cs_sp_phone_sms',
            [ 'label_for' => 'sms_send_to_hour', 'option_key' => 'sms_send_to_hour' ]
        );

        add_settings_field(
            'sms_template_new',
            'متن پیامک تعهد جدید',
            [ $this, 'field_textarea' ],
            'cs_sp_settings',
            'cs_sp_phone_sms',
            [ 'label_for' => 'sms_template_new', 'option_key' => 'sms_template_new' ]
        );

        add_settings_field(
            'sms_template_due',
            'متن پیامک روز سررسید',
            [ $this, 'field_textarea' ],
            'cs_sp_settings',
            'cs_sp_phone_sms',
            [ 'label_for' => 'sms_template_due', 'option_key' => 'sms_template_due' ]
        );

        add_settings_field(
            'sms_template_reminder',
            'متن پیامک پیگیری',
            [ $this, 'field_textarea' ],
            'cs_sp_settings',
            'cs_sp_phone_sms',
            [ 'label_for' => 'sms_template_reminder', 'option_key' => 'sms_template_reminder' ]
        );
    }

    public function field_checkbox( $args ) {
        $opts = self::get_options();
        $key  = $args['option_key'];
        $val  = ! empty( $opts[ $key ] );
        ?>
        <label>
            <input type="checkbox" id="<?php echo esc_attr( $key ); ?>" name="cs_sp_options[<?php echo esc_attr( $key ); ?>]" value="1" <?php checked( $val ); ?>>
        </label>
        <?php
    }

    public function field_text( $args ) {
        $opts = self::get_options();
        $key  = $args['option_key'];
        $val  = isset( $opts[ $key ] ) ? $opts[ $key ] : '';
        ?>
        <input type="text" id="<?php echo esc_attr( $key ); ?>" name="cs_sp_options[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $val ); ?>" class="regular-text">
        <?php
    }

    public function field_password( $args ) {
        $opts = self::get_options();
        $key  = $args['option_key'];
        $val  = isset( $opts[ $key ] ) ? $opts[ $key ] : '';
        ?>
        <input type="password" id="<?php echo esc_attr( $key ); ?>" name="cs_sp_options[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $val ); ?>" class="regular-text">
        <?php
    }

    public function field_textarea( $args ) {
        $opts = self::get_options();
        $key  = $args['option_key'];
        $val  = isset( $opts[ $key ] ) ? $opts[ $key ] : '';
        ?>
        <textarea id="<?php echo esc_attr( $key ); ?>" name="cs_sp_options[<?php echo esc_attr( $key ); ?>]" rows="4" cols="50" class="large-text"><?php echo esc_textarea( $val ); ?></textarea>
        <p class="description">می‌توانید از شورت‌کدهای [name], [mobile], [child_name], [child_link], [pledge_amount], [remaining_days], [due_date] استفاده کنید.</p>
        <?php
    }

    public function render_settings_page() {
        ?>
        <div class="wrap">
            <h1>تنظیمات سرپرستی کودکان</h1>
            <form method="post" action="options.php">
                <?php
                settings_fields( 'cs_sp_settings_group' );
                do_settings_sections( 'cs_sp_settings' );
                submit_button();
                ?>
            </form>
        </div>
        <?php
    }

    /*-----------------------------------------
     *  صفحه پیگیری (Followups)
     *----------------------------------------*/

    public function render_followups_page() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        wp_die( 'دسترسی ندارید.' );
    }

    global $wpdb;
    $table = self::$pledge_table;
    $opts  = self::get_options();

    // --- اکشن لغو تعهد توسط ادمین ---
    if ( isset( $_GET['cs_sp_cancel_pledge'], $_GET['_wpnonce'] ) ) {
        $pledge_id = intval( $_GET['cs_sp_cancel_pledge'] );

        if ( $pledge_id > 0 && wp_verify_nonce( $_GET['_wpnonce'], 'cs_sp_cancel_pledge_admin_' . $pledge_id ) ) {

            $updated = $wpdb->update(
                $table,
                array(
                    'status'       => 'cancelled',
                    'cancelled_at' => current_time( 'mysql' ),
                ),
                array( 'id' => $pledge_id ),
                array( '%s', '%s' ),
                array( '%d' )
            );

            if ( $updated !== false ) {
                add_action( 'admin_notices', function() {
                    echo '<div class="notice notice-success"><p>تعهد با موفقیت لغو شد.</p></div>';
                } );
            } else {
                add_action( 'admin_notices', function() {
                    echo '<div class="notice notice-error"><p>خطا در لغو تعهد. دوباره تلاش کنید.</p></div>';
                } );
            }

        } else {
            add_action( 'admin_notices', function() {
                echo '<div class="notice notice-error"><p>درخواست لغو تعهد معتبر نیست.</p></div>';
            } );
        }
    }
    // --- پایان اکشن لغو تعهد ---

    $paged    = isset( $_GET['paged'] ) ? max( 1, intval( $_GET['paged'] ) ) : 1;
    $per_page = 20;
    $offset   = ( $paged - 1 ) * $per_page;

    $total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status = 'active'" );
    $pledges = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT * FROM {$table} WHERE status = 'active' ORDER BY created_at DESC LIMIT %d OFFSET %d",
            $per_page,
            $offset
        )
    );

    echo '<div class="wrap"><h1>پیگیری تعهدها</h1>';

    if ( empty( $pledges ) ) {
        echo '<p>هیچ تعهد فعالی یافت نشد.</p></div>';
        return;
    }

    echo '<table class="widefat striped">';
    echo '<thead><tr>';
    echo '<th>خیّر</th>';
    echo '<th>موبایل</th>';
    echo '<th>کودک</th>';
    echo '<th>مبلغ تعهد</th>';
    echo '<th>تاریخ سررسید این ماه</th>';
    echo '<th>روزهای باقی‌مانده</th>';
    echo '<th>آخرین پرداخت</th>';
    echo '<th>مبلغ باقی‌مانده این دوره</th>';
    echo '<th>وضعیت این دوره</th>';
    echo '<th>عملیات</th>';
    echo '</tr></thead><tbody>';

    foreach ( $pledges as $p ) {
        $user   = get_userdata( $p->user_id );
        $name   = $user ? $user->display_name : 'کاربر #' . $p->user_id;
        $mobile = $this->get_user_mobile( $p->user_id );
        $product = wc_get_product( $p->product_id );
        if ( ! $product ) continue;

        $due_info = $this->get_due_info_for_pledge( $p, $opts );
        $is_paid  = $this->is_pledge_paid_this_period( $p, $due_info, $opts );

        $due_label = $due_info ? $this->format_jalali_from_timestamp( $due_info['due_ts'] ) : '-';
        $remaining = $due_info ? intval( $due_info['remaining_days'] ) : 0;
        $last_pay  = $p->last_payment_at ? $this->format_jalali_from_mysql( $p->last_payment_at ) : '-';
        $current_period_paid = $due_info ? $this->get_current_period_paid_amount( $p, $due_info ) : 0;
        $remaining_amount    = max( 0, (int) $p->amount - (int) $current_period_paid );


        if ( $is_paid ) {
    $status = 'پرداخت کامل شده';
} else {
    if ( $current_period_paid > 0 ) {
        $status = 'بخشی پرداخت شده';
    } else {
        if ( $due_info && $remaining > 0 && $remaining <= intval( $opts['followup_grace_days'] ) ) {
            $status = 'پیگیری';
        } elseif ( $due_info && $remaining < 0 ) {
            $status = 'پرداخت نشده (ماه تمام شده)';
        } else {
            $status = 'پرداخت نشده';
        }
    }
}


        // لینک لغو تعهد
        $cancel_url = wp_nonce_url(
            add_query_arg(
                array(
                    'page'                => 'cs_sp_followups',
                    'cs_sp_cancel_pledge' => $p->id,
                ),
                admin_url( 'admin.php' )
            ),
            'cs_sp_cancel_pledge_admin_' . $p->id
        );

        echo '<tr>';
        echo '<td>' . esc_html( $name ) . '</td>';
        echo '<td>' . esc_html( $mobile ?: '-' ) . '</td>';
        echo '<td>' . esc_html( $product->get_name() ) . '</td>';
        echo '<td>' . number_format( $p->amount ) . ' تومان</td>';
        echo '<td>' . esc_html( $due_label ) . '</td>';
        echo '<td>' . ( $due_info ? esc_html( $remaining ) : '-' ) . '</td>';
        echo '<td>' . esc_html( $last_pay ) . '</td>';
        echo '<td>' . ( $remaining_amount ? number_format( $remaining_amount ) . ' تومان' : '-' ) . '</td>';
        echo '<td>' . esc_html( $status ) . '</td>';
        echo '<td><a class="button button-secondary" href="' . esc_url( $cancel_url ) . '" onclick="return confirm(\'آیا از لغو این تعهد مطمئن هستید؟\');">لغو تعهد</a></td>';
        echo '</tr>';
    }

    echo '</tbody></table>';

    // صفحه‌بندی
    $total_pages = ceil( $total / $per_page );
    if ( $total_pages > 1 ) {
        echo '<div class="tablenav"><div class="tablenav-pages">';
        echo paginate_links( array(
            'base'      => add_query_arg( 'paged', '%#%' ),
            'format'    => '',
            'prev_text' => '&laquo;',
            'next_text' => '&raquo;',
            'total'     => $total_pages,
            'current'   => $paged,
        ) );
        echo '</div></div>';
    }

    echo '</div>';
}

    /*-----------------------------------------
     *  صفحه حامیان
     *----------------------------------------*/

    public function render_supporters_page() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( 'دسترسی ندارید.' );
        }

        global $wpdb;
        $table = self::$pledge_table;

        $supporter_id = isset( $_GET['supporter_id'] ) ? intval( $_GET['supporter_id'] ) : 0;

        echo '<div class="wrap"><h1>حامیان</h1>';

        if ( $supporter_id ) {
            $user = get_userdata( $supporter_id );
            if ( ! $user ) {
                echo '<p>کاربر یافت نشد.</p></div>';
                return;
            }

            $pledges = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT * FROM {$table} WHERE user_id = %d AND status = 'active' ORDER BY created_at DESC",
                    $supporter_id
                )
            );

            $mobile = $this->get_user_mobile( $supporter_id );

            echo '<h2>' . esc_html( $user->display_name ) . ' - ' . esc_html( $mobile ?: '' ) . '</h2>';

            if ( empty( $pledges ) ) {
                echo '<p>این حامی در حال حاضر تعهد فعالی ندارد.</p></div>';
                return;
            }

            echo '<table class="widefat striped">';
            echo '<thead><tr>';
            echo '<th>کودک</th>';
            echo '<th>مبلغ تعهد</th>';
            echo '<th>روز ماه</th>';
            echo '<th>تاریخ تعهد</th>';
            echo '<th>آخرین پرداخت</th>';
            echo '<th>مبلغ آخرین پرداخت</th>';
            echo '<th>کل پرداختی</th>';
            echo '</tr></thead><tbody>';

            foreach ( $pledges as $p ) {
                $product = wc_get_product( $p->product_id );
                if ( ! $product ) continue;

                $created = $this->format_jalali_from_mysql( $p->created_at );
                $last    = $p->last_payment_at ? $this->format_jalali_from_mysql( $p->last_payment_at ) : '-';
                $last_amt= $p->last_payment_amount ? number_format( $p->last_payment_amount ) . ' تومان' : '-';
                $total   = $p->total_paid ? number_format( $p->total_paid ) . ' تومان' : '0 تومان';

                echo '<tr>';
                echo '<td>' . esc_html( $product->get_name() ) . '</td>';
                echo '<td>' . number_format( $p->amount ) . ' تومان</td>';
                echo '<td>' . intval( $p->billing_day ) . '</td>';
                echo '<td>' . esc_html( $created ) . '</td>';
                echo '<td>' . esc_html( $last ) . '</td>';
                echo '<td>' . esc_html( $last_amt ) . '</td>';
                echo '<td>' . esc_html( $total ) . '</td>';
                echo '</tr>';
            }

            echo '</tbody></table>';
            echo '</div>';
            return;
        }

        $paged    = isset( $_GET['paged'] ) ? max( 1, intval( $_GET['paged'] ) ) : 1;
        $per_page = 20;
        $offset   = ( $paged - 1 ) * $per_page;

        $total = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT user_id) FROM {$table} WHERE status = 'active'" );

        $user_ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT DISTINCT user_id FROM {$table} WHERE status = 'active' ORDER BY user_id ASC LIMIT %d OFFSET %d",
                $per_page,
                $offset
            )
        );

        if ( empty( $user_ids ) ) {
            echo '<p>هیچ حامی فعالی یافت نشد.</p></div>';
            return;
        }

        echo '<table class="widefat striped">';
        echo '<thead><tr>';
        echo '<th>حامی</th>';
        echo '<th>موبایل</th>';
        echo '<th>تعداد کودکان تحت سرپرستی</th>';
        echo '<th>جمع کل تعهد ماهانه</th>';
        echo '<th>جمع کل پرداختی تاکنون</th>';
        echo '<th>نمایش جزئیات</th>';
        echo '</tr></thead><tbody>';

        foreach ( $user_ids as $uid ) {
            $user = get_userdata( $uid );
            if ( ! $user ) continue;

            $mobile = $this->get_user_mobile( $uid );
            $stats  = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT COUNT(*) AS cnt, SUM(amount) AS sum_amount, SUM(total_paid) AS sum_paid
                     FROM {$table}
                     WHERE user_id = %d AND status = 'active'",
                    $uid
                )
            );

            echo '<tr>';
            echo '<td>' . esc_html( $user->display_name ) . '</td>';
            echo '<td>' . esc_html( $mobile ?: '-' ) . '</td>';
            echo '<td>' . intval( $stats->cnt ) . '</td>';
            echo '<td>' . ( $stats->sum_amount ? number_format( $stats->sum_amount ) . ' تومان' : '0 تومان' ) . '</td>';
            echo '<td>' . ( $stats->sum_paid ? number_format( $stats->sum_paid ) . ' تومان' : '0 تومان' ) . '</td>';
            echo '<td><a class="button" href="' . esc_url( add_query_arg( 'supporter_id', $uid ) ) . '">جزئیات</a></td>';
            echo '</tr>';
        }

        echo '</tbody></table>';

        $total_pages = ceil( $total / $per_page );
        if ( $total_pages > 1 ) {
            echo '<div class="tablenav"><div class="tablenav-pages">';
            echo paginate_links( [
                'base'      => add_query_arg( 'paged', '%#%' ),
                'format'    => '',
                'prev_text' => '&laquo;',
                'next_text' => '&raquo;',
                'total'     => $total_pages,
                'current'   => $paged,
            ] );
            echo '</div></div>';
        }

        echo '</div>';
    }

    /*-----------------------------------------
     *  WooCommerce: سفارش کامل شد
     *----------------------------------------*/
    public function handle_order_status_changed( $order_id, $old_status, $new_status, $order ) {

        // فقط وقتی برای اولین بار وارد یکی از حالت‌های «پرداخت‌شده» می‌شود
        if ( ! in_array( $new_status, [ 'processing', 'completed' ], true ) ) {
            return;
        }

        // اگر قبلاً همین سفارش در حالت paid بوده، دوباره حسابش نکن
        if ( in_array( $old_status, [ 'processing', 'completed' ], true ) ) {
            return;
        }

        // همین متدی که از قبل داشتیم، کار آپدیت تعهدها را انجام می‌دهد
        $this->handle_order_completed( $order_id );
        }


    public function handle_order_completed( $order_id ) {
        if ( ! function_exists( 'wc_get_order' ) ) return;

        $order = wc_get_order( $order_id );
        if ( ! $order ) return;

        $user_id = $order->get_user_id();
        if ( ! $user_id ) return;

        global $wpdb;
        $table = self::$pledge_table;

        foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
            $product_id = $item->get_product_id();
            if ( ! $product_id ) continue;

            $is_child = get_post_meta( $product_id, '_cs_sp_is_child', true ) === 'yes';
            if ( ! $is_child ) continue;

            $pledge = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT * FROM {$table} WHERE user_id = %d AND product_id = %d AND status = 'active' LIMIT 1",
                    $user_id,
                    $product_id
                )
            );
            if ( ! $pledge ) continue;

            $amount = (float) $item->get_total();
            $now    = current_time( 'mysql' );

            $wpdb->update(
                $table,
                [
                    'last_payment_at'     => $now,
                    'last_payment_amount' => $amount,
                    'total_paid'          => $pledge->total_paid + $amount,
                ],
                [ 'id' => $pledge->id ],
                [ '%s', '%f', '%f' ],
                [ '%d' ]
            );
        }
    }

    /*-----------------------------------------
     *  Shortcode: تاریخچه پرداخت‌ها
     *----------------------------------------*/

    public function shortcode_payments_history() {
        if ( ! is_user_logged_in() ) {
            return '<p class="cs-sp-notice">برای مشاهده سوابق پرداخت، ابتدا وارد شوید.</p>';
        }

        if ( ! function_exists( 'wc_get_orders' ) ) {
            return '<p>ووکامرس در دسترس نیست.</p>';
        }

        $user_id = get_current_user_id();
        $paged   = isset( $_GET['cs_sp_ph_paged'] ) ? max( 1, intval( $_GET['cs_sp_ph_paged'] ) ) : 1;
        $per_page= 10;

        $args = [
            'customer_id' => $user_id,
            'status'      => [ 'completed', 'processing' ],
            'paginate'    => true,
            'page'        => $paged,
            'limit'       => $per_page,
            'orderby'     => 'date',
            'order'       => 'DESC',
        ];

        $results = wc_get_orders( $args );
        $orders  = $results->orders;
        $total   = $results->total;
        $total_pages = ceil( $total / $per_page );

        ob_start();
        ?>
        <div class="cs-sp-payments-history">
            <h2>سوابق پرداخت شما</h2>
            <?php if ( empty( $orders ) ) : ?>
                <p>تا کنون پرداختی ثبت نشده است.</p>
            <?php else : ?>
                <div class="cs-sp-ph-list">
                    <?php foreach ( $orders as $order ) :
                        /** @var WC_Order $order */
                        $date_ts = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : current_time( 'timestamp' );
                        $date_label = $this->format_jalali_from_timestamp( $date_ts );
                        $total_amt  = $order->get_total();
                        $status     = wc_get_order_status_name( $order->get_status() );
                        $items      = $order->get_items( 'line_item' );
                        ?>
                        <div class="cs-sp-ph-item">
                            <div class="cs-sp-ph-header">
                                <div>
                                    <span class="cs-sp-ph-label">شماره سفارش:</span>
                                    <strong>#<?php echo esc_html( $order->get_id() ); ?></strong>
                                </div>
                                <div>
                                    <span class="cs-sp-ph-label">تاریخ:</span>
                                    <strong><?php echo esc_html( $date_label ); ?></strong>
                                </div>
                            </div>
                            <div class="cs-sp-ph-body">
                                <div class="cs-sp-ph-row">
                                    <span class="cs-sp-ph-label">وضعیت:</span>
                                    <span><?php echo esc_html( $status ); ?></span>
                                </div>
                                <div class="cs-sp-ph-row">
                                    <span class="cs-sp-ph-label">مبلغ کل:</span>
                                    <span><?php echo number_format( $total_amt ); ?> تومان</span>
                                </div>
                                <div class="cs-sp-ph-items">
                                    <?php foreach ( $items as $item ) :
                                        $product = $item->get_product();
                                        ?>
                                        <div class="cs-sp-ph-item-row">
                                            <span><?php echo esc_html( $product ? $product->get_name() : $item->get_name() ); ?></span>
                                            <span>x<?php echo intval( $item->get_quantity() ); ?></span>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php if ( $total_pages > 1 ) : ?>
                    <div class="cs-sp-ph-paging">
                        <?php
                        echo paginate_links( [
                            'base'      => add_query_arg( 'cs_sp_ph_paged', '%#%' ),
                            'format'    => '',
                            'prev_text' => '&laquo;',
                            'next_text' => '&raquo;',
                            'total'     => $total_pages,
                            'current'   => $paged,
                        ] );
                        ?>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    /*-----------------------------------------
     *  محاسبه سررسید / وضعیت
     *----------------------------------------*/

    private function get_due_info_for_pledge( $pledge, $opts ) {
    $billing_day = intval( $pledge->billing_day );
    if ( $billing_day < 1 || $billing_day > 29 ) {
        return null;
    }

    // امروز (میلادی + شمسی)
    $now_ts = current_time( 'timestamp' );
    $gy  = (int) date( 'Y', $now_ts );
    $gm  = (int) date( 'm', $now_ts );
    $gd  = (int) date( 'd', $now_ts );
    list( $jy_now, $jm_now, $jd_now ) = $this->gregorian_to_jalali( $gy, $gm, $gd );

    // تاریخ ایجاد تعهد
    $created_ts = strtotime( $pledge->created_at );
    if ( ! $created_ts ) {
        $created_ts = $now_ts;
    }
    $cgy = (int) date( 'Y', $created_ts );
    $cgm = (int) date( 'm', $created_ts );
    $cgd = (int) date( 'd', $created_ts );
    list( $jy_c, $jm_c, $jd_c ) = $this->gregorian_to_jalali( $cgy, $cgm, $cgd );

    // تعداد روزهای ماه‌های شمسی
    $j_days_in_month = [31,31,31,31,31,31,30,30,30,30,30,29];

    // --- محاسبه اولین سررسید (D0) بر اساس تاریخ ایجاد تعهد ---

    if ( $billing_day == 1 ) {
        // اگر روز پرداخت ۱ باشد، سررسید = آخر همان ماه ایجاد تعهد
        $due_y = $jy_c;
        $due_m = $jm_c;
        $due_d = $j_days_in_month[ $due_m - 1 ];
    } else {
        // برای بقیه روزها: سررسید اول = (ماه بعد از ایجاد) / (روز پرداخت - ۱)
        $due_y = $jy_c;
        $due_m = $jm_c + 1;
        if ( $due_m > 12 ) {
            $due_m = 1;
            $due_y++;
        }
        $due_d = $billing_day - 1;
    }

    // حالا می‌خواهیم ببینیم چند ماه از ایجاد تعهد گذشته
    // تا برسیم به سررسیدی که >= امروز است (دوره فعلی)
    $prev_due_y = null;
    $prev_due_m = null;
    $prev_due_d = null;

    while (
        $jy_now > $due_y ||
        ( $jy_now == $due_y && $jm_now > $due_m ) ||
        ( $jy_now == $due_y && $jm_now == $due_m && $jd_now > $due_d )
    ) {
        // امروز بعد از این سررسید است → می‌رویم سراغ سررسید بعدی
        $prev_due_y = $due_y;
        $prev_due_m = $due_m;
        $prev_due_d = $due_d;

        // سررسید بعدی = یک ماه بعد
        if ( $billing_day == 1 ) {
            // آخر ماه بعد
            $due_m++;
            if ( $due_m > 12 ) {
                $due_m = 1;
                $due_y++;
            }
            $due_d = $j_days_in_month[ $due_m - 1 ];
        } else {
            // (ماه + ۱ ، روز = billing_day - ۱)
            $due_m++;
            if ( $due_m > 12 ) {
                $due_m = 1;
                $due_y++;
            }
            $due_d = $billing_day - 1;
        }
    }

    // --- شروع دوره فعلی ---

    if ( $prev_due_y === null ) {
        // هنوز به اولین سررسید نرسیده‌ایم → دوره‌ی اول
        // شروع دوره = تاریخ ایجاد تعهد
        $start_y = $jy_c;
        $start_m = $jm_c;
        $start_d = $jd_c;
    } else {
        // دوره‌های بعدی: شروع دوره = یک روز بعد از سررسید قبلی
        $start_y = $prev_due_y;
        $start_m = $prev_due_m;
        $start_d = $prev_due_d + 1;

        if ( $start_d > $j_days_in_month[ $start_m - 1 ] ) {
            $start_d = 1;
            $start_m++;
            if ( $start_m > 12 ) {
                $start_m = 1;
                $start_y++;
            }
        }
    }

    // تبدیل شروع و سررسید به میلادی و timestamp
    list( $due_gy, $due_gm, $due_gd ) = $this->jalali_to_gregorian( $due_y, $due_m, $due_d );
    $due_ts = mktime( 0, 0, 0, $due_gm, $due_gd, $due_gy );

    list( $start_gy, $start_gm, $start_gd ) = $this->jalali_to_gregorian( $start_y, $start_m, $start_d );
    $start_ts = mktime( 0, 0, 0, $start_gm, $start_gd, $start_gy );

    // چند روز تا سررسید باقی مانده؟
    $today_mid  = mktime( 0, 0, 0, $gm, $gd, $gy );
    $remaining  = floor( ( $due_ts - $today_mid ) / DAY_IN_SECONDS );

    $period_key = sprintf( '%04d-%02d', $due_y, $due_m );

    return [
        'due_ts'         => $due_ts,      // سررسید این دوره
        'start_ts'       => $start_ts,    // شروع این دوره (ملاک پرداخت)
        'remaining_days' => $remaining,
        'period_key'     => $period_key,
        'due_jy'         => $due_y,
        'due_jm'         => $due_m,
        'due_jd'         => $due_d,
    ];
}


    private function is_pledge_paid_this_period( $pledge, $due_info, $opts ) {
    if ( ! $due_info ) {
        return false;
    }

    $paid_in_period = $this->get_current_period_paid_amount( $pledge, $due_info );
    $required       = (int) $pledge->amount;

    return ( $paid_in_period >= $required );
}


private function get_current_period_paid_amount( $pledge, $due_info ) {
    // اگر ووکامرس یا اطلاعات سررسید در دسترس نیست
    if ( ! function_exists( 'wc_get_orders' ) || ! $due_info ) {
        return 0;
    }

    // شروع و پایان دوره فعلی از خروجی get_due_info_for_pledge
    $period_start = isset( $due_info['start_ts'] ) ? (int) $due_info['start_ts'] : 0;
    $period_end   = isset( $due_info['due_ts'] ) ? (int) $due_info['due_ts'] + DAY_IN_SECONDS - 1 : 0;

    if ( ! $period_start || ! $period_end ) {
        return 0;
    }

    // اگر تعهد بعد از شروع دوره ثبت شده باشد، شروع دوره را می‌بریم روی زمان ایجاد تعهد
    if ( ! empty( $pledge->created_at ) ) {
        $created_ts = strtotime( $pledge->created_at );
        if ( $created_ts && $created_ts > $period_start ) {
            $period_start = $created_ts;
        }
    }

    // همه سفارش‌های این کاربر که واقعاً پرداخت شده‌اند
    $args = [
        'customer_id' => (int) $pledge->user_id,
        'status'      => [ 'processing', 'completed' ],
        'limit'       => -1,
        'orderby'     => 'date',
        'order'       => 'ASC',
    ];
    $orders = wc_get_orders( $args );

    $sum = 0;

    if ( ! empty( $orders ) ) {
        foreach ( $orders as $order ) {
            $created = $order->get_date_created();
            if ( ! $created ) {
                continue;
            }

            $order_ts = $created->getTimestamp();

            // فقط سفارش‌هایی که داخل بازه‌ی این دوره هستند
            if ( $order_ts < $period_start || $order_ts > $period_end ) {
                continue;
            }

            foreach ( $order->get_items( 'line_item' ) as $item ) {
                $product_id = $item->get_product_id();
                if ( (int) $product_id !== (int) $pledge->product_id ) {
                    continue;
                }

                // اگر متای pledge_id وجود داشت و به این تعهد نمی‌خورد، نادیده بگیر
                $meta_pledge_id = $item->get_meta( 'cs_sp_pledge_id', true );
                if ( $meta_pledge_id && (int) $meta_pledge_id !== (int) $pledge->id ) {
                    continue;
                }

                // مبلغ واقعی این آیتم در این دوره
                $sum += (float) $item->get_total();
            }
        }
    }

    // --- Fallback برای تعهدهای قدیمی ---
    // اگر از روی سفارش‌ها هیچ مبلغی پیدا نشد،
    // ولی تاریخ آخرین پرداخت داخل همین دوره است، از last_payment_amount استفاده کن.
    if ( $sum <= 0 && ! empty( $pledge->last_payment_at ) ) {
        $last_ts = strtotime( $pledge->last_payment_at );
        if ( $last_ts && $last_ts >= $period_start && $last_ts <= $period_end ) {
            $sum = (float) $pledge->last_payment_amount;
        }
    }

    // منفی برنگردون
    return max( 0, (int) round( $sum ) );
}





    /*-----------------------------------------
     *  SMS: cron و صف
     *----------------------------------------*/

    public static function cron_daily_events() {
        global $wpdb;
        $opts = self::get_options();
        $table = self::$pledge_table;

        $pledges = $wpdb->get_results(
            "SELECT * FROM {$table} WHERE status = 'active'"
        );

        foreach ( $pledges as $p ) {
            $due_info = self::instance()->get_due_info_for_pledge( $p, $opts );
            if ( ! $due_info ) continue;

            $is_paid = self::instance()->is_pledge_paid_this_period( $p, $due_info, $opts );

            $meta = $p->meta ? maybe_unserialize( $p->meta ) : [];
            if ( ! is_array( $meta ) ) $meta = [];

            $period_key = $due_info['period_key'];

            // Reminder
            $rem_days = intval( $opts['sms_reminder_days'] );
            if ( ! $is_paid && ! empty( $opts['sms_reminder_enabled'] ) && $rem_days >= 0 ) {
                if ( intval( $due_info['remaining_days'] ) === $rem_days ) {
                    $last_period = isset( $meta['last_reminder_sms_period'] ) ? $meta['last_reminder_sms_period'] : '';
                    if ( $last_period !== $period_key ) {
                        self::queue_sms_event( 'reminder', $p, $due_info, $opts );
                        $meta['last_reminder_sms_period'] = $period_key;
                    }
                }
            }

            // Due day
            if ( ! $is_paid && ! empty( $opts['sms_due_enabled'] ) ) {
                if ( intval( $due_info['remaining_days'] ) === 0 ) {
                    $last_due_period = isset( $meta['last_due_sms_period'] ) ? $meta['last_due_sms_period'] : '';
                    if ( $last_due_period !== $period_key ) {
                        self::queue_sms_event( 'due', $p, $due_info, $opts );
                        $meta['last_due_sms_period'] = $period_key;
                    }
                }
            }

            $wpdb->update(
                $table,
                [ 'meta' => maybe_serialize( $meta ) ],
                [ 'id'   => $p->id ],
                [ '%s' ],
                [ '%d' ]
            );
        }
    }

    public static function queue_sms_event( $type, $pledge, $due_info, $opts ) {
        global $wpdb;
        $sms_table = self::$sms_table;

        $user = get_userdata( $pledge->user_id );
        if ( ! $user ) return;

        $product = wc_get_product( $pledge->product_id );
        if ( ! $product ) return;

        $mobile_raw = self::instance()->get_user_mobile( $pledge->user_id );
        if ( ! $mobile_raw ) return;

        $prefix = isset( $opts['phone_prefix'] ) ? trim( $opts['phone_prefix'] ) : '';
        $mobile = $prefix . $mobile_raw;

        if ( $type === 'new' ) {
            $template = $opts['sms_template_new'];
            $type_key = 'new_pledge';
        } elseif ( $type === 'due' ) {
            $template = $opts['sms_template_due'];
            $type_key = 'due_day';
        } else {
            $template = $opts['sms_template_reminder'];
            $type_key = 'reminder';
        }

        $remaining_days = $due_info ? intval( $due_info['remaining_days'] ) : 0;
        $due_label      = $due_info ? self::instance()->format_jalali_from_timestamp( $due_info['due_ts'] ) : '';

        $data = [
            'name'           => $user->display_name,
            'mobile'         => $mobile,
            'child_name'     => $product->get_name(),
            'child_link'     => get_permalink( $product->get_id() ),
            'pledge_amount'  => number_format( $pledge->amount ),
            'remaining_days' => $remaining_days,
            'due_date'       => $due_label,
        ];

        $message = self::instance()->build_sms_message( $template, $data );

        $now = current_time( 'mysql' );
        $wpdb->insert(
            $sms_table,
            [
                'user_id'   => $pledge->user_id,
                'pledge_id' => $pledge->id,
                'mobile'    => $mobile,
                'type'      => $type_key,
                'message'   => $message,
                'status'    => 'pending',
                'created_at'=> $now,
                'send_after'=> $now,
                'tries'     => 0,
            ],
            [ '%d','%d','%s','%s','%s','%s','%s','%d' ]
        );
    }

    private function build_sms_message( $template, $data ) {
        $replacements = [
            '[name]'           => isset( $data['name'] ) ? $data['name'] : '',
            '[mobile]'         => isset( $data['mobile'] ) ? $data['mobile'] : '',
            '[child_name]'     => isset( $data['child_name'] ) ? $data['child_name'] : '',
            '[child_link]'     => isset( $data['child_link'] ) ? $data['child_link'] : '',
            '[pledge_amount]'  => isset( $data['pledge_amount'] ) ? $data['pledge_amount'] : '',
            '[remaining_days]' => isset( $data['remaining_days'] ) ? $data['remaining_days'] : '',
            '[due_date]'       => isset( $data['due_date'] ) ? $data['due_date'] : '',
        ];
        return strtr( $template, $replacements );
    }

    public static function cron_process_sms_queue() {
        global $wpdb;
        $opts = self::get_options();
        $sms_table = self::$sms_table;

        $now_ts = current_time( 'timestamp' );
        $now_mysql = current_time( 'mysql' );

        $limit_hour = intval( $opts['sms_rate_limit_hour'] );
        $limit_day  = intval( $opts['sms_rate_limit_day'] );

        if ( $limit_hour > 0 ) {
            $count_hour = (int) $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM {$sms_table} WHERE status = 'sent' AND sent_at >= DATE_SUB(%s, INTERVAL 1 HOUR)",
                    $now_mysql
                )
            );
            if ( $count_hour >= $limit_hour ) {
                return;
            }
        }

        if ( $limit_day > 0 ) {
            $count_day = (int) $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM {$sms_table} WHERE status = 'sent' AND sent_at >= DATE_SUB(%s, INTERVAL 1 DAY)",
                    $now_mysql
                )
            );
            if ( $count_day >= $limit_day ) {
                return;
            }
        }

        list( $from_h, $from_m ) = self::parse_time_to_hm( $opts['sms_send_from_hour'] );
        list( $to_h, $to_m )     = self::parse_time_to_hm( $opts['sms_send_to_hour'] );
        $current_h = (int) date( 'H', $now_ts );
        $current_m = (int) date( 'i', $now_ts );
        $current_minutes = $current_h * 60 + $current_m;
        $from_minutes    = $from_h * 60 + $from_m;
        $to_minutes      = $to_h * 60 + $to_m;

        $inside_window = ( $current_minutes >= $from_minutes && $current_minutes <= $to_minutes );

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$sms_table} WHERE status = 'pending' AND send_after <= %s ORDER BY id ASC LIMIT 20",
                $now_mysql
            )
        );

        if ( empty( $rows ) ) {
            return;
        }

        $min_interval_ms = intval( $opts['sms_min_interval_ms'] );
        $last_sent_ts    = null;
        if ( $min_interval_ms > 0 ) {
            $last_sent_ts = strtotime(
                (string) $wpdb->get_var(
                    "SELECT MAX(sent_at) FROM {$sms_table} WHERE status = 'sent'"
                )
            );
        }

        foreach ( $rows as $row ) {
            if ( ! $inside_window ) {
                $next_ts = mktime( $from_h, $from_m, 0, date( 'm', $now_ts ), date( 'd', $now_ts ) + 1, date( 'Y', $now_ts ) );
                $wpdb->update(
                    $sms_table,
                    [ 'send_after' => date( 'Y-m-d H:i:s', $next_ts ) ],
                    [ 'id'         => $row->id ],
                    [ '%s' ],
                    [ '%d' ]
                );
                continue;
            }

            if ( $min_interval_ms > 0 && $last_sent_ts ) {
                $diff_ms = ( $now_ts - $last_sent_ts ) * 1000;
                if ( $diff_ms < $min_interval_ms ) {
                    return;
                }
            }

            $success = self::send_sms( $row->mobile, $row->message, $opts, $error );

            if ( $success ) {
                $wpdb->update(
                    $sms_table,
                    [
                        'status'   => 'sent',
                        'sent_at'  => $now_mysql,
                        'tries'    => $row->tries + 1,
                        'fail_reason' => '',
                    ],
                    [ 'id' => $row->id ],
                    [ '%s','%s','%d','%s' ],
                    [ '%d' ]
                );
                $last_sent_ts = $now_ts;
            } else {
                $wpdb->update(
                    $sms_table,
                    [
                        'status'   => 'failed',
                        'sent_at'  => $now_mysql,
                        'tries'    => $row->tries + 1,
                        'fail_reason' => $error,
                    ],
                    [ 'id' => $row->id ],
                    [ '%s','%s','%d','%s' ],
                    [ '%d' ]
                );
            }
        }
    }

    private static function parse_time_to_hm( $str ) {
        $str = trim( (string) $str );
        if ( ! preg_match( '/^(\d{1,2}):(\d{1,2})$/', $str, $m ) ) {
            return [ 0, 0 ];
        }
        $h = max( 0, min( 23, intval( $m[1] ) ) );
        $n = max( 0, min( 59, intval( $m[2] ) ) );
        return [ $h, $n ];
    }

    private static function send_sms( $to, $message, $opts, &$error ) {
        $error = '';

        $gateway_code = trim( $opts['sms_gateway'] );
        $username     = trim( $opts['sms_username'] );
        $password     = trim( $opts['sms_password'] );
        $from         = trim( $opts['sms_from'] );

        if ( ! $gateway_code || ! $username || ! $password || ! $from ) {
            $error = 'تنظیمات پیامک کامل نیست.';
            return false;
        }

        $gateway_file  = plugin_dir_path( __FILE__ ) . 'includes/gateways/' . $gateway_code . '.php';
        $gateway_class = 'GFHANNANSMS_Pro_' . strtoupper( $gateway_code );

        if ( file_exists( $gateway_file ) ) {
            include_once $gateway_file;
        }

        if ( ! class_exists( $gateway_class ) ) {
            $error = 'کلاس گیت‌وی پیامک یافت نشد: ' . $gateway_class;
            return false;
        }

        if ( ! method_exists( $gateway_class, 'process' ) ) {
            $error = 'متد process در گیت‌وی پیامک وجود ندارد.';
            return false;
        }

        $options = [
            'username' => $username,
            'password' => $password,
        ];

        try {
            $res = $gateway_class::process( $options, 'send', $from, $to, $message );
            if ( $res === false || $res === null ) {
                $error = 'عدم موفقیت در ارسال (پاسخ نامعتبر).';
                return false;
            }
        } catch ( Exception $e ) {
            $error = 'استثنا در ارسال پیامک: ' . $e->getMessage();
            return false;
        }

        return true;
    }

    /*-----------------------------------------
     *  موبایل کاربر (smart_login + ووکامرس)
     *----------------------------------------*/

    private function get_user_mobile( $user_id ) {
        global $wpdb;

        // ۱) تلاش از جدول smart_login (اگر وجود داشته باشد)
        $table = $wpdb->prefix . 'kamangir_smart_login_users';
        if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table ) ) === $table ) {
            $mobile = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT mobile FROM {$table} WHERE user_id = %d LIMIT 1",
                    $user_id
                )
            );
            if ( $mobile ) {
                return preg_replace( '/\D+/', '', $mobile );
            }
        }

        // ۲) تلاش از user_meta (billing_phone)
        $mobile = get_user_meta( $user_id, 'billing_phone', true );
        if ( $mobile ) {
            return preg_replace( '/\D+/', '', $mobile );
        }

        return '';
    }

    private function find_user_by_mobile( $mobile_input ) {
        global $wpdb;

        $normalized = preg_replace( '/\D+/', '', $mobile_input );

        $table = $wpdb->prefix . 'kamangir_smart_login_users';
        if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table ) ) === $table ) {
            $user_id = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT user_id FROM {$table} WHERE REPLACE(mobile, ' ', '') LIKE %s LIMIT 1",
                    $normalized
                )
            );
            if ( $user_id ) {
                return intval( $user_id );
            }
        }

        $user_id = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT user_id FROM {$wpdb->usermeta}
                 WHERE meta_key = 'billing_phone' AND REPLACE(meta_value, ' ', '') LIKE %s LIMIT 1",
                $normalized
            )
        );
        if ( $user_id ) {
            return intval( $user_id );
        }

        return 0;
    }

    /*-----------------------------------------
     *  تاریخ شمسی
     *----------------------------------------*/

    private function format_jalali_from_mysql( $mysql_date ) {
        if ( ! $mysql_date ) return '';
        $ts = strtotime( $mysql_date );
        return $this->format_jalali_from_timestamp( $ts );
    }

    private function format_jalali_from_timestamp( $ts ) {
        $gy = (int) date( 'Y', $ts );
        $gm = (int) date( 'm', $ts );
        $gd = (int) date( 'd', $ts );

        list( $jy, $jm, $jd ) = $this->gregorian_to_jalali( $gy, $gm, $gd );
        return sprintf( '%04d/%02d/%02d', $jy, $jm, $jd );
    }

    // الگوریتم تبدیل میلادی به جلالی
    private function gregorian_to_jalali( $g_y, $g_m, $g_d ) {
        $g_y = (int) $g_y;
        $g_m = (int) $g_m;
        $g_d = (int) $g_d;

        $g_days_in_month = [31,28,31,30,31,30,31,31,30,31,30,31];
        $j_days_in_month = [31,31,31,31,31,31,30,30,30,30,30,29];

        $gy = $g_y - 1600;
        $gm = $g_m - 1;
        $gd = $g_d - 1;

        $g_day_no = 365 * $gy + (int)(($gy + 3) / 4) - (int)(($gy + 99) / 100) + (int)(($gy + 399) / 400);
        for ( $i = 0; $i < $gm; ++$i ) {
            $g_day_no += $g_days_in_month[$i];
        }
        if ( $gm > 1 && ( ( $gy % 4 == 0 && $gy % 100 != 0 ) || ( $gy % 400 == 0 ) ) ) {
            $g_day_no++;
        }
        $g_day_no += $gd;

        $j_day_no = $g_day_no - 79;

        $j_np = (int)( $j_day_no / 12053 );
        $j_day_no = $j_day_no % 12053;

        $jy = 979 + 33 * $j_np + 4 * (int)( $j_day_no / 1461 );
        $j_day_no %= 1461;

        if ( $j_day_no >= 366 ) {
            $jy += (int)( ( $j_day_no - 1 ) / 365 );
            $j_day_no = ( $j_day_no - 1 ) % 365;
        }

        for ( $i = 0; $i < 11 && $j_day_no >= $j_days_in_month[$i]; ++$i ) {
            $j_day_no -= $j_days_in_month[$i];
        }
        $jm = $i + 1;
        $jd = $j_day_no + 1;

        return [ $jy, $jm, $jd ];
    }

    // جلالی به میلادی
    private function jalali_to_gregorian( $j_y, $j_m, $j_d ) {
        $j_y = (int) $j_y;
        $j_m = (int) $j_m;
        $j_d = (int) $j_d;

        $g_days_in_month = [31,28,31,30,31,30,31,31,30,31,30,31];
        $j_days_in_month = [31,31,31,31,31,31,30,30,30,30,30,29];

        $jy = $j_y - 979;
        $jm = $j_m - 1;
        $jd = $j_d - 1;

        $j_day_no = 365 * $jy + (int)( $jy / 33 ) * 8 + (int)( ( $jy % 33 + 3 ) / 4 );
        for ( $i = 0; $i < $jm; ++$i ) {
            $j_day_no += $j_days_in_month[$i];
        }
        $j_day_no += $jd;

        $g_day_no = $j_day_no + 79;

        $gy = 1600 + 400 * (int)( $g_day_no / 146097 );
        $g_day_no %= 146097;

        $leap = true;
        if ( $g_day_no >= 36525 ) {
            $g_day_no--;
            $gy += 100 * (int)( $g_day_no / 36524 );
            $g_day_no %= 36524;

            if ( $g_day_no >= 365 ) {
                $g_day_no++;
            } else {
                $leap = false;
            }
        }

        $gy += 4 * (int)( $g_day_no / 1461 );
        $g_day_no %= 1461;

        if ( $g_day_no >= 366 ) {
            $leap = false;
            $g_day_no--;
            $gy += (int)( $g_day_no / 365 );
            $g_day_no %= 365;
        }

        for ( $i = 0; $g_day_no >= $g_days_in_month[$i] + ( ( $i == 1 && $leap ) ? 1 : 0 ); $i++ ) {
            $g_day_no -= $g_days_in_month[$i] + ( ( $i == 1 && $leap ) ? 1 : 0 );
        }
        $gm = $i + 1;
        $gd = $g_day_no + 1;

        return [ $gy, $gm, $gd ];
    }
}

/*-----------------------------------------
 *  Bootstrap
 *----------------------------------------*/

add_action( 'plugins_loaded', function() {
    CS_Sponsorship_Plugin::instance();
} );

register_activation_hook( __FILE__, [ 'CS_Sponsorship_Plugin', 'activate' ] );
register_deactivation_hook( __FILE__, [ 'CS_Sponsorship_Plugin', 'deactivate' ] );

// مخفی‌کردن متای اختصاصی افزونه از صفحه جزئیات سفارش و ایمیل‌ها
add_filter( 'woocommerce_hidden_order_itemmeta', function( $hidden ) {
    $hidden[] = 'cs_sp_pledge_id';
    $hidden[] = 'cs_sp_amount';
    return $hidden;
} );

// Cron schedule
add_filter( 'cron_schedules', [ 'CS_Sponsorship_Plugin', 'add_custom_cron_schedules' ] );

endif;
