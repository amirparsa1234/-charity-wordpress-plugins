<?php
/**
 * Plugin Name: Charity Campaigns (Custom Crowdfunding)
 * Description: افزونه کمپین‌های خیریه با هدف مبلغی محدود/نامحدود، آمار کمک‌ها و اتصال به Gravity Forms.
 * Author: AmirparsaBarghamadi
 * Version: 1.3.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Charity_Campaigns_Plugin {

    private static $instance;
    private $donations_table;

    public static function instance() {
        if ( ! self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        global $wpdb;
        $this->donations_table = $wpdb->prefix . 'charity_donations';

        register_activation_hook( __FILE__, array( $this, 'activate' ) );

        add_action( 'init', array( $this, 'register_cpt' ) );
        add_action( 'add_meta_boxes', array( $this, 'add_meta_boxes' ) );
        add_action( 'save_post', array( $this, 'save_campaign_meta' ), 10, 2 );

        if ( is_admin() ) {
            add_action( 'admin_menu', array( $this, 'admin_menu' ) );
            add_action( 'admin_init', array( $this, 'register_settings' ) );
            add_action( 'admin_enqueue_scripts', array( $this, 'admin_enqueue_scripts' ) );
        }

        add_shortcode( 'charity_campaigns', array( $this, 'shortcode_campaigns' ) );
        add_shortcode( 'charity_campaigns_simple', array( $this, 'shortcode_campaigns_simple' ) );
        add_shortcode( 'charity_campaign_single', array( $this, 'shortcode_campaign_single' ) );

        add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_front_assets' ) );

        add_action( 'wp_ajax_charity_load_campaigns', array( $this, 'ajax_load_campaigns' ) );
        add_action( 'wp_ajax_nopriv_charity_load_campaigns', array( $this, 'ajax_load_campaigns' ) );

        if ( class_exists( 'GFForms' ) ) {
            add_action( 'gform_post_payment_completed', array( $this, 'gf_payment_completed' ), 10, 2 );
        }
    }

    public function activate() {
        $this->create_donations_table();
        $this->flush_rewrite();
    }

    private function flush_rewrite() {
        $this->register_cpt();
        flush_rewrite_rules();
    }

    private function create_donations_table() {
        global $wpdb;
        $table           = $this->donations_table;
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            campaign_id BIGINT(20) UNSIGNED NOT NULL,
            source VARCHAR(50) NOT NULL,
            gf_entry_id BIGINT(20) UNSIGNED NULL,
            amount BIGINT(20) NOT NULL DEFAULT 0,
            payer_name VARCHAR(190) NULL,
            payer_phone VARCHAR(50) NULL,
            payment_type VARCHAR(50) NULL,
            paid_at DATETIME NOT NULL,
            created_at DATETIME NOT NULL,
            note TEXT NULL,
            PRIMARY KEY  (id),
            KEY campaign_id (campaign_id),
            KEY gf_entry_id (gf_entry_id),
            KEY source (source)
        ) $charset_collate;";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );
    }

    /* ======================================================================
     * Post type و متاباکس‌ها
     * ==================================================================== */

    public function register_cpt() {
        $labels = array(
            'name'               => __( 'کمپین‌های خیریه', 'charity-campaigns' ),
            'singular_name'      => __( 'کمپین خیریه', 'charity-campaigns' ),
            'add_new'            => __( 'افزودن کمپین جدید', 'charity-campaigns' ),
            'add_new_item'       => __( 'افزودن کمپین جدید', 'charity-campaigns' ),
            'edit_item'          => __( 'ویرایش کمپین', 'charity-campaigns' ),
            'new_item'           => __( 'کمپین جدید', 'charity-campaigns' ),
            'view_item'          => __( 'نمایش کمپین', 'charity-campaigns' ),
            'search_items'       => __( 'جستجوی کمپین‌ها', 'charity-campaigns' ),
            'not_found'          => __( 'کمپینی پیدا نشد', 'charity-campaigns' ),
            'not_found_in_trash' => __( 'در زباله‌دان کمپینی نیست', 'charity-campaigns' ),
            'menu_name'          => __( 'کمپین‌ها', 'charity-campaigns' ),
        );

        $args = array(
            'labels'       => $labels,
            'public'       => true,
            'has_archive'  => false,
            'show_in_menu' => true,
            'menu_position'=> 25,
            'menu_icon'    => 'dashicons-heart',
            'supports'     => array( 'title', 'editor', 'thumbnail' ),
            'rewrite'      => array(
                'slug'       => 'support-project',
                'with_front' => false,
            ),
        );

        register_post_type( 'charity_campaign', $args );
    }

    public function add_meta_boxes() {
        add_meta_box(
            'charity_campaign_settings',
            __( 'تنظیمات کمپین', 'charity-campaigns' ),
            array( $this, 'render_campaign_settings_metabox' ),
            'charity_campaign',
            'normal',
            'high'
        );

        add_meta_box(
            'charity_campaign_offline',
            __( 'افزودن کمک دستی', 'charity-campaigns' ),
            array( $this, 'render_offline_donation_metabox' ),
            'charity_campaign',
            'side',
            'default'
        );

        add_meta_box(
            'charity_campaign_stats',
            __( 'آمار کمپین', 'charity-campaigns' ),
            array( $this, 'render_stats_metabox' ),
            'charity_campaign',
            'side',
            'default'
        );
    }

    public function render_campaign_settings_metabox( $post ) {
        wp_nonce_field( 'charity_campaign_save_meta', 'charity_campaign_meta_nonce' );

        $goal_type        = get_post_meta( $post->ID, '_charity_goal_type', true ) ?: 'limited';
        $goal_amount      = get_post_meta( $post->ID, '_charity_goal_amount', true );
        $time_type        = get_post_meta( $post->ID, '_charity_time_type', true ) ?: 'unlimited';
        $deadline         = get_post_meta( $post->ID, '_charity_deadline', true );
        $show_in_lists    = get_post_meta( $post->ID, '_charity_show_in_lists', true );
        $sort_order       = get_post_meta( $post->ID, '_charity_sort_order', true );
        $report           = get_post_meta( $post->ID, '_charity_report', true );
        $hide_supporters  = get_post_meta( $post->ID, '_charity_hide_supporters', true );
        ?>
        <style>
            .charity-field-row{margin-bottom:10px;}
            .charity-field-row label{display:inline-block;min-width:120px;}
            .rtl .charity-field-row label{text-align:right;}
        </style>

        <div class="charity-field-row">
            <label><?php _e( 'نوع هدف مبلغی', 'charity-campaigns' ); ?></label>
            <label><input type="radio" name="charity_goal_type" value="limited" <?php checked( $goal_type, 'limited' ); ?>> <?php _e( 'محدود', 'charity-campaigns' ); ?></label>
            <label><input type="radio" name="charity_goal_type" value="unlimited" <?php checked( $goal_type, 'unlimited' ); ?>> <?php _e( 'نامحدود', 'charity-campaigns' ); ?></label>
        </div>

        <div class="charity-field-row">
            <label for="charity_goal_amount"><?php _e( 'مبلغ هدف (تومان)', 'charity-campaigns' ); ?></label>
            <input type="number" name="charity_goal_amount" id="charity_goal_amount" value="<?php echo esc_attr( $goal_amount ); ?>" step="1" min="0">
            <p class="description"><?php _e( 'اگر نوع هدف نامحدود باشد، این مقدار نادیده گرفته می‌شود.', 'charity-campaigns' ); ?></p>
        </div>

        <hr>

        <div class="charity-field-row">
            <label><?php _e( 'نوع زمان', 'charity-campaigns' ); ?></label>
            <label><input type="radio" name="charity_time_type" value="unlimited" <?php checked( $time_type, 'unlimited' ); ?>> <?php _e( 'بدون محدودیت زمانی', 'charity-campaigns' ); ?></label>
            <label><input type="radio" name="charity_time_type" value="limited" <?php checked( $time_type, 'limited' ); ?>> <?php _e( 'دارای تاریخ پایان', 'charity-campaigns' ); ?></label>
        </div>

        <div class="charity-field-row">
            <label for="charity_deadline"><?php _e( 'تاریخ پایان (YYYY-MM-DD)', 'charity-campaigns' ); ?></label>
            <input type="text" name="charity_deadline" id="charity_deadline" value="<?php echo esc_attr( $deadline ); ?>" placeholder="2025-12-31">
        </div>

        <hr>

        <div class="charity-field-row">
            <label for="charity_show_in_lists"><?php _e( 'نمایش در لیست کمپین‌ها', 'charity-campaigns' ); ?></label>
            <input type="checkbox" name="charity_show_in_lists" id="charity_show_in_lists" value="1" <?php checked( $show_in_lists, '1' ); ?>>
        </div>

        <div class="charity-field-row">
            <label for="charity_sort_order"><?php _e( 'ترتیب نمایش (عددی)', 'charity-campaigns' ); ?></label>
            <input type="number" name="charity_sort_order" id="charity_sort_order" value="<?php echo esc_attr( $sort_order ); ?>">
        </div>

        <div class="charity-field-row">
            <label for="charity_hide_supporters"><?php _e( 'پنهان کردن تعداد حامیان', 'charity-campaigns' ); ?></label>
            <input type="checkbox" name="charity_hide_supporters" id="charity_hide_supporters" value="1" <?php checked( $hide_supporters, '1' ); ?>>
        </div>

        <hr>

        <div class="charity-field-row">
            <label for="charity_report"><?php _e( 'گزارش پروژه پس از اتمام', 'charity-campaigns' ); ?></label>
        </div>
        <textarea name="charity_report" id="charity_report" rows="5" style="width:100%;"><?php echo esc_textarea( $report ); ?></textarea>
        <?php
    }

    public function render_offline_donation_metabox( $post ) {
        wp_nonce_field( 'charity_offline_donation', 'charity_offline_donation_nonce' );
        ?>
        <p><?php _e( 'برای ثبت کمک‌هایی که به صورت کارت‌به‌کارت، نقدی و ... انجام شده‌اند.', 'charity-campaigns' ); ?></p>
        <p>
            <label for="charity_off_amount"><?php _e( 'مبلغ (تومان)', 'charity-campaigns' ); ?></label><br>
            <input type="number" name="charity_off_amount" id="charity_off_amount" min="0" step="1" style="width:100%;">
        </p>
        <p>
            <label for="charity_off_paid_at"><?php _e( 'تاریخ پرداخت (YYYY-MM-DD)', 'charity-campaigns' ); ?></label><br>
            <input type="text" name="charity_off_paid_at" id="charity_off_paid_at" placeholder="2025-11-28" style="width:100%;">
        </p>
        <p>
            <label for="charity_off_source"><?php _e( 'نوع پرداخت', 'charity-campaigns' ); ?></label><br>
            <select name="charity_off_source" id="charity_off_source" style="width:100%;">
                <option value="offline_card"><?php _e( 'کارت‌به‌کارت', 'charity-campaigns' ); ?></option>
                <option value="offline_cash"><?php _e( 'نقدی', 'charity-campaigns' ); ?></option>
                <option value="offline_other"><?php _e( 'سایر', 'charity-campaigns' ); ?></option>
            </select>
        </p>
        <p>
            <label for="charity_off_name"><?php _e( 'نام خیر (اختیاری)', 'charity-campaigns' ); ?></label><br>
            <input type="text" name="charity_off_name" id="charity_off_name" style="width:100%;">
        </p>
        <p>
            <label for="charity_off_phone"><?php _e( 'شماره تماس (اختیاری)', 'charity-campaigns' ); ?></label><br>
            <input type="text" name="charity_off_phone" id="charity_off_phone" style="width:100%;">
        </p>
        <p>
            <label for="charity_off_note"><?php _e( 'توضیح/شرح (اختیاری)', 'charity-campaigns' ); ?></label><br>
            <textarea name="charity_off_note" id="charity_off_note" rows="3" style="width:100%;"></textarea>
        </p>
        <p>
            <button type="submit" class="button button-primary" name="charity_off_submit" value="1">
                <?php _e( 'ثبت کمک دستی', 'charity-campaigns' ); ?>
            </button>
        </p>
        <?php
    }

    public function render_stats_metabox( $post ) {
        $stats       = $this->get_campaign_stats( $post->ID );
        $goal_type   = get_post_meta( $post->ID, '_charity_goal_type', true ) ?: 'limited';
        $goal_amount = (int) get_post_meta( $post->ID, '_charity_goal_amount', true );

        $total = isset( $stats['total'] ) ? (int) $stats['total'] : 0;
        $count = isset( $stats['count'] ) ? (int) $stats['count'] : 0;

        $percent = 0;
        if ( $goal_type === 'limited' && $goal_amount > 0 ) {
            $percent = min( 100, round( ( $total / $goal_amount ) * 100 ) );
        }

        $time_type = get_post_meta( $post->ID, '_charity_time_type', true ) ?: 'unlimited';
        $deadline  = get_post_meta( $post->ID, '_charity_deadline', true );

        $status = $this->calculate_campaign_status( $post->ID, $total, $goal_type, $goal_amount, $time_type, $deadline );
        ?>
        <p><strong><?php _e( 'جمع کمک‌ها:', 'charity-campaigns' ); ?></strong> <?php echo number_format( $total ); ?> <?php _e( 'تومان', 'charity-campaigns' ); ?></p>
        <p><strong><?php _e( 'تعداد کمک‌ها:', 'charity-campaigns' ); ?></strong> <?php echo (int) $count; ?></p>
        <?php if ( $goal_type === 'limited' && $goal_amount > 0 ) : ?>
            <p><strong><?php _e( 'درصد پیشرفت:', 'charity-campaigns' ); ?></strong> <?php echo $percent; ?>%</p>
        <?php else : ?>
            <p><strong><?php _e( 'نوع هدف:', 'charity-campaigns' ); ?></strong> <?php _e( 'نامحدود', 'charity-campaigns' ); ?></p>
        <?php endif; ?>
        <p><strong><?php _e( 'وضعیت کمپین:', 'charity-campaigns' ); ?></strong> <?php echo esc_html( $status ); ?></p>
        <?php
    }

    public function save_campaign_meta( $post_id, $post ) {
        if ( $post->post_type !== 'charity_campaign' ) {
            return;
        }

        // تنظیمات کمپین
        if ( isset( $_POST['charity_campaign_meta_nonce'] ) && wp_verify_nonce( $_POST['charity_campaign_meta_nonce'], 'charity_campaign_save_meta' ) ) {
            if ( ! current_user_can( 'edit_post', $post_id ) ) {
                return;
            }

            $goal_type = isset( $_POST['charity_goal_type'] ) && $_POST['charity_goal_type'] === 'unlimited' ? 'unlimited' : 'limited';
            update_post_meta( $post_id, '_charity_goal_type', $goal_type );

            $goal_amount = isset( $_POST['charity_goal_amount'] ) ? (int) $_POST['charity_goal_amount'] : 0;
            update_post_meta( $post_id, '_charity_goal_amount', $goal_amount );

            $time_type = isset( $_POST['charity_time_type'] ) && $_POST['charity_time_type'] === 'limited' ? 'limited' : 'unlimited';
            update_post_meta( $post_id, '_charity_time_type', $time_type );

            $deadline = isset( $_POST['charity_deadline'] ) ? sanitize_text_field( $_POST['charity_deadline'] ) : '';
            update_post_meta( $post_id, '_charity_deadline', $deadline );

            $show_in_lists = isset( $_POST['charity_show_in_lists'] ) ? '1' : '0';
            update_post_meta( $post_id, '_charity_show_in_lists', $show_in_lists );

            $sort_order = isset( $_POST['charity_sort_order'] ) ? (int) $_POST['charity_sort_order'] : 0;
            update_post_meta( $post_id, '_charity_sort_order', $sort_order );

            $report = isset( $_POST['charity_report'] ) ? wp_kses_post( $_POST['charity_report'] ) : '';
            update_post_meta( $post_id, '_charity_report', $report );

            $hide_supporters = isset( $_POST['charity_hide_supporters'] ) ? '1' : '0';
            update_post_meta( $post_id, '_charity_hide_supporters', $hide_supporters );
        }

        // کمک دستی
        if ( isset( $_POST['charity_off_submit'], $_POST['charity_off_amount'] ) && ! empty( $_POST['charity_off_amount'] ) ) {
            if ( ! isset( $_POST['charity_offline_donation_nonce'] ) || ! wp_verify_nonce( $_POST['charity_offline_donation_nonce'], 'charity_offline_donation' ) ) {
                return;
            }
            if ( ! current_user_can( 'edit_post', $post_id ) ) {
                return;
            }

            $amount = (int) $_POST['charity_off_amount'];
            if ( $amount <= 0 ) {
                return;
            }

            $paid_at = ! empty( $_POST['charity_off_paid_at'] ) ? sanitize_text_field( $_POST['charity_off_paid_at'] ) : current_time( 'mysql' );
            $source  = ! empty( $_POST['charity_off_source'] ) ? sanitize_text_field( $_POST['charity_off_source'] ) : 'offline_other';
            $name    = ! empty( $_POST['charity_off_name'] ) ? sanitize_text_field( $_POST['charity_off_name'] ) : '';
            $phone   = ! empty( $_POST['charity_off_phone'] ) ? sanitize_text_field( $_POST['charity_off_phone'] ) : '';
            $note    = ! empty( $_POST['charity_off_note'] ) ? sanitize_textarea_field( $_POST['charity_off_note'] ) : '';

            $this->add_donation(
                array(
                    'campaign_id'  => $post_id,
                    'source'       => $source,
                    'gf_entry_id'  => null,
                    'amount'       => $amount,
                    'payer_name'   => $name,
                    'payer_phone'  => $phone,
                    'payment_type' => $source,
                    'paid_at'      => $paid_at,
                    'note'         => $note,
                )
            );
        }
    }

    private function add_donation( $data ) {
        global $wpdb;
        $table = $this->donations_table;

        $defaults = array(
            'campaign_id'  => 0,
            'source'       => '',
            'gf_entry_id'  => null,
            'amount'       => 0,
            'payer_name'   => '',
            'payer_phone'  => '',
            'payment_type' => '',
            'paid_at'      => current_time( 'mysql' ),
            'note'         => '',
        );
        $data               = wp_parse_args( $data, $defaults );
        $data['created_at'] = current_time( 'mysql' );

        $wpdb->insert(
            $table,
            array(
                'campaign_id'  => (int) $data['campaign_id'],
                'source'       => $data['source'],
                'gf_entry_id'  => $data['gf_entry_id'],
                'amount'       => (int) round( $data['amount'] ),
                'payer_name'   => $data['payer_name'],
                'payer_phone'  => $data['payer_phone'],
                'payment_type' => $data['payment_type'],
                'paid_at'      => $data['paid_at'],
                'created_at'   => $data['created_at'],
                'note'         => $data['note'],
            ),
            array( '%d', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
        );
    }

    private function get_campaign_stats( $campaign_id ) {
        global $wpdb;
        $table = $this->donations_table;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT SUM(amount) AS total, COUNT(*) AS cnt FROM $table WHERE campaign_id = %d",
                $campaign_id
            ),
            ARRAY_A
        );

        return array(
            'total' => isset( $row['total'] ) ? (int) $row['total'] : 0,
            'count' => isset( $row['cnt'] ) ? (int) $row['cnt'] : 0,
        );
    }

    private function calculate_campaign_status( $campaign_id, $total, $goal_type, $goal_amount, $time_type, $deadline ) {
        $now         = current_time( 'mysql' );
        $now_ts      = strtotime( $now );
        $deadline_ts = $deadline ? strtotime( $deadline ) : null;

        $archived = get_post_meta( $campaign_id, '_charity_archived', true );
        if ( $archived === '1' ) {
            return __( 'آرشیو شده', 'charity-campaigns' );
        }

        if ( $goal_type === 'limited' && $goal_amount > 0 && $total >= $goal_amount ) {
            return __( 'تأمین شده', 'charity-campaigns' );
        }

        if ( $time_type === 'limited' && $deadline_ts && $deadline_ts < $now_ts ) {
            return __( 'منقضی شده', 'charity-campaigns' );
        }

        return __( 'فعال', 'charity-campaigns' );
    }

    private function format_jalali_date( $date_string ) {
        if ( empty( $date_string ) ) {
            return '';
        }

        $ts = strtotime( $date_string );
        if ( ! $ts ) {
            return $date_string;
        }

        if ( function_exists( 'jdate' ) ) {
            return jdate( 'Y/m/d', $ts );
        }

        if ( function_exists( 'parsidate' ) ) {
            return parsidate( 'Y/m/d', $ts );
        }

        return date_i18n( 'Y/m/d', $ts );
    }

    /* ======================================================================
     * Gravity Forms Integration
     * ==================================================================== */

    public function gf_payment_completed( $entry, $action ) {

        $form_id_option = (int) get_option( 'charity_gf_form_id' );
        if ( ! $form_id_option ) {
            return;
        }

        $entry_form_id = isset( $entry['form_id'] ) ? (int) $entry['form_id'] : 0;
        if ( $entry_form_id !== $form_id_option ) {
            return;
        }

        $status_raw      = isset( $action['payment_status'] ) ? strtolower( (string) $action['payment_status'] ) : '';
        $failed_statuses = array( 'failed', 'canceled', 'cancelled', 'refunded', 'reversed' );
        if ( $status_raw && in_array( $status_raw, $failed_statuses, true ) ) {
            return;
        }

        $campaign_field_id = get_option( 'charity_gf_field_campaign_id' );
        $amount_field_id   = get_option( 'charity_gf_field_amount_id' );

        if ( ! $campaign_field_id ) {
            return;
        }

        $campaign_field_id = (string) $campaign_field_id;
        $amount_field_id   = $amount_field_id ? (string) $amount_field_id : '';

        if ( function_exists( 'rgar' ) ) {
            $campaign_id = (int) rgar( $entry, $campaign_field_id );
        } else {
            $campaign_id = isset( $entry[ $campaign_field_id ] ) ? (int) $entry[ $campaign_field_id ] : 0;
        }

        if ( $campaign_id <= 0 ) {
            return;
        }

        // مبلغ
        if ( function_exists( 'rgar' ) ) {
            $amount = 0;
            if ( $amount_field_id ) {
                $amount = (float) rgar( $entry, $amount_field_id );
            }
            if ( $amount <= 0 && isset( $entry['payment_amount'] ) ) {
                $amount = (float) $entry['payment_amount'];
            }
            if ( $amount <= 0 && isset( $entry['payment_total'] ) ) {
                $amount = (float) $entry['payment_total'];
            }
        } else {
            $amount = $amount_field_id && isset( $entry[ $amount_field_id ] ) ? (float) $entry[ $amount_field_id ] : 0;
            if ( $amount <= 0 && isset( $entry['payment_amount'] ) ) {
                $amount = (float) $entry['payment_amount'];
            }
            if ( $amount <= 0 && isset( $entry['payment_total'] ) ) {
                $amount = (float) $entry['payment_total'];
            }
        }

        // واحد را تومان فرض می‌کنیم
        $amount = (int) round( $amount );

        if ( $amount <= 0 ) {
            return;
        }

        // نام و تلفن
        $name_field_id  = get_option( 'charity_gf_field_name_id' );
        $phone_field_id = get_option( 'charity_gf_field_phone_id' );

        if ( function_exists( 'rgar' ) ) {
            $name  = $name_field_id ? rgar( $entry, (string) $name_field_id ) : '';
            $phone = $phone_field_id ? rgar( $entry, (string) $phone_field_id ) : '';
        } else {
            $name  = $name_field_id && isset( $entry[ $name_field_id ] ) ? $entry[ $name_field_id ] : '';
            $phone = $phone_field_id && isset( $entry[ $phone_field_id ] ) ? $entry[ $phone_field_id ] : '';
        }

        $paid_at = ! empty( $action['payment_date'] ) ? $action['payment_date'] : current_time( 'mysql' );

        $this->add_donation(
            array(
                'campaign_id'  => $campaign_id,
                'source'       => 'online_gf',
                'gf_entry_id'  => isset( $entry['id'] ) ? (int) $entry['id'] : null,
                'amount'       => $amount,
                'payer_name'   => $name,
                'payer_phone'  => $phone,
                'payment_type' => 'gateway',
                'paid_at'      => $paid_at,
                'note'         => '',
            )
        );
    }

    /* ======================================================================
     * Settings page
     * ==================================================================== */

    public function admin_menu() {
        add_submenu_page(
            'edit.php?post_type=charity_campaign',
            __( 'تنظیمات کمپین‌ها', 'charity-campaigns' ),
            __( 'تنظیمات', 'charity-campaigns' ),
            'manage_options',
            'charity_campaign_settings',
            array( $this, 'render_settings_page' )
        );
    }

    public function register_settings() {
        register_setting( 'charity_campaign_settings_group', 'charity_gf_form_id' );
        register_setting( 'charity_campaign_settings_group', 'charity_gf_field_campaign_id' );
        register_setting( 'charity_campaign_settings_group', 'charity_gf_field_amount_id' );
        register_setting( 'charity_campaign_settings_group', 'charity_gf_field_name_id' );
        register_setting( 'charity_campaign_settings_group', 'charity_gf_field_phone_id' );
    }

    public function admin_enqueue_scripts( $hook ) {
        global $post;

        if ( ! isset( $post ) || $post->post_type !== 'charity_campaign' ) {
            return;
        }

        if ( $hook !== 'post-new.php' && $hook !== 'post.php' ) {
            return;
        }

        wp_enqueue_script( 'jquery-ui-datepicker' );

        wp_enqueue_style(
            'jquery-ui-datepicker-style',
            'https://code.jquery.com/ui/1.13.2/themes/base/jquery-ui.css',
            array(),
            '1.13.2'
        );

        $inline_js = <<<EOT
jQuery(function($){
    $('#charity_deadline, #charity_off_paid_at').datepicker({
        dateFormat: 'yy-mm-dd'
    });
});
EOT;
        wp_add_inline_script( 'jquery-ui-datepicker', $inline_js );
    }

    public function render_settings_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $gf_form_id     = get_option( 'charity_gf_form_id' );
        $field_campaign = get_option( 'charity_gf_field_campaign_id' );
        $field_amount   = get_option( 'charity_gf_field_amount_id' );
        $field_name     = get_option( 'charity_gf_field_name_id' );
        $field_phone    = get_option( 'charity_gf_field_phone_id' );
        ?>
        <div class="wrap">
            <h1><?php _e( 'تنظیمات افزونه کمپین‌های خیریه', 'charity-campaigns' ); ?></h1>
            <form method="post" action="options.php">
                <?php settings_fields( 'charity_campaign_settings_group' ); ?>
                <?php do_settings_sections( 'charity_campaign_settings_group' ); ?>

                <table class="form-table">
                    <tr>
                        <th scope="row"><?php _e( 'فرم Gravity Forms برای پرداخت', 'charity-campaigns' ); ?></th>
                        <td>
                            <?php
                            if ( class_exists( 'GFAPI' ) ) {
                                $forms = \GFAPI::get_forms();
                                ?>
                                <select name="charity_gf_form_id">
                                    <option value=""><?php _e( 'انتخاب کنید', 'charity-campaigns' ); ?></option>
                                    <?php foreach ( $forms as $form ) : ?>
                                        <option value="<?php echo esc_attr( $form['id'] ); ?>" <?php selected( $gf_form_id, $form['id'] ); ?>>
                                            <?php echo esc_html( $form['title'] ); ?> (ID: <?php echo (int) $form['id']; ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="description">
                                    <?php _e( 'همین فرم برای همه کمپین‌ها استفاده می‌شود.', 'charity-campaigns' ); ?>
                                </p>
                                <?php
                            } else {
                                echo '<p>' . __( 'Gravity Forms نصب/فعال نیست.', 'charity-campaigns' ) . '</p>';
                            }
                            ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php _e( 'ID فیلد کمپین (hidden)', 'charity-campaigns' ); ?></th>
                        <td>
                            <input type="text" name="charity_gf_field_campaign_id" value="<?php echo esc_attr( $field_campaign ); ?>">
                            <p class="description">
                                <?php _e( 'شماره فیلدی که ID کمپین در آن ذخیره می‌شود (مثلاً 5). این فیلد را در فرم به صورت hidden بساز.', 'charity-campaigns' ); ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php _e( 'ID فیلد مبلغ', 'charity-campaigns' ); ?></th>
                        <td>
                            <input type="text" name="charity_gf_field_amount_id" value="<?php echo esc_attr( $field_amount ); ?>">
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php _e( 'ID فیلد نام (اختیاری)', 'charity-campaigns' ); ?></th>
                        <td>
                            <input type="text" name="charity_gf_field_name_id" value="<?php echo esc_attr( $field_name ); ?>">
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php _e( 'ID فیلد موبایل (اختیاری)', 'charity-campaigns' ); ?></th>
                        <td>
                            <input type="text" name="charity_gf_field_phone_id" value="<?php echo esc_attr( $field_phone ); ?>">
                        </td>
                    </tr>
                </table>

                <?php submit_button(); ?>
            </form>
        </div>
        <?php
    }

    /* ======================================================================
     * Front-end assets
     * ==================================================================== */

    public function enqueue_front_assets() {
        wp_register_style(
            'charity_campaigns_css',
            plugins_url( 'assets/charity-campaigns.css', __FILE__ ),
            array(),
            '1.3.0'
        );
        wp_enqueue_style( 'charity_campaigns_css' );

        wp_register_script(
            'charity_campaigns_js',
            plugins_url( 'assets/charity-campaigns.js', __FILE__ ),
            array( 'jquery' ),
            '1.3.0',
            true
        );
        wp_localize_script(
            'charity_campaigns_js',
            'CharityCampaigns',
            array(
                'ajax_url' => admin_url( 'admin-ajax.php' ),
            )
        );
        wp_enqueue_script( 'charity_campaigns_js' );
    }

    /* ======================================================================
     * لیست کمپین‌ها (آرشیو با load more)
     * ==================================================================== */

    public function shortcode_campaigns( $atts ) {
        $atts = shortcode_atts(
            array(
                'per_page'   => 8,
                'order'      => 'recent',
            ),
            $atts,
            'charity_campaigns'
        );

        $page     = 1;
        $per_page = max( 1, (int) $atts['per_page'] );
        $order    = ( $atts['order'] === 'random' ) ? 'random' : 'recent';

        $html = $this->render_campaigns_grid(
            array(
                'page'           => $page,
                'per_page'       => $per_page,
                'with_wrapper'   => true,
                'enable_loadmore'=> true,
                'order'          => $order,
            )
        );

        return $html;
    }

    public function ajax_load_campaigns() {
        $page     = isset( $_POST['page'] ) ? (int) $_POST['page'] : 1;
        $per_page = isset( $_POST['per_page'] ) ? (int) $_POST['per_page'] : 8;

        $html = $this->render_campaigns_grid(
            array(
                'page'           => $page,
                'per_page'       => $per_page,
                'with_wrapper'   => false,
                'enable_loadmore'=> false,
                'order'          => 'recent',
            )
        );

        wp_send_json_success(
            array(
                'html' => $html,
            )
        );
    }

    private function render_campaigns_grid( $args ) {
        $defaults = array(
            'page'           => 1,
            'per_page'       => 8,
            'with_wrapper'   => true,
            'enable_loadmore'=> true,
            'order'          => 'recent',
        );
        $args = wp_parse_args( $args, $defaults );

        $page     = max( 1, (int) $args['page'] );
        $per_page = max( 1, (int) $args['per_page'] );
        $order    = $args['order'];

        $query_args = array(
            'post_type'      => 'charity_campaign',
            'post_status'    => 'publish',
            'posts_per_page' => $per_page,
            'paged'          => $page,
            'meta_query'     => array(
                array(
                    'key'   => '_charity_show_in_lists',
                    'value' => '1',
                ),
            ),
            'meta_key'       => '_charity_sort_order',
            'orderby'        => array(
                'meta_value_num' => 'ASC',
                'date'           => 'DESC',
            ),
        );

        if ( $order === 'random' ) {
            $query_args['orderby'] = 'rand';
        }

        $q = new WP_Query( $query_args );

        ob_start();

        if ( $args['with_wrapper'] ) {
            ?>
            <div class="charity-campaigns-grid-wrapper" data-per-page="<?php echo esc_attr( $per_page ); ?>">
            <?php
        }

        if ( $q->have_posts() ) {
            echo '<div class="charity-campaigns-grid">';
            while ( $q->have_posts() ) {
                $q->the_post();
                $this->render_campaign_card( get_the_ID() );
            }
            echo '</div>';

            if ( $args['with_wrapper'] && $args['enable_loadmore'] ) {
                if ( $page < $q->max_num_pages ) {
                    ?>
                    <div class="charity-campaigns-load-more-wrap">
                        <button class="charity-campaigns-load-more" data-next-page="<?php echo esc_attr( $page + 1 ); ?>">
                            <?php _e( 'مشاهده بیشتر', 'charity-campaigns' ); ?>
                        </button>
                    </div>
                    <?php
                }
            }
        } else {
            if ( $args['with_wrapper'] && 1 === $page ) {
                echo '<p>' . __( 'هیچ کمپین فعالی یافت نشد.', 'charity-campaigns' ) . '</p>';
            }
        }

        wp_reset_postdata();

        if ( $args['with_wrapper'] ) {
            echo '</div>';
        }

        return ob_get_clean();
    }

    private function render_campaign_card( $campaign_id ) {
        $stats = $this->get_campaign_stats( $campaign_id );
        $total = $stats['total'];
        $count = $stats['count'];

        $goal_type   = get_post_meta( $campaign_id, '_charity_goal_type', true ) ?: 'limited';
        $goal_amount = (int) get_post_meta( $campaign_id, '_charity_goal_amount', true );

        $time_type       = get_post_meta( $campaign_id, '_charity_time_type', true ) ?: 'unlimited';
        $deadline        = get_post_meta( $campaign_id, '_charity_deadline', true );
        $hide_supporters = get_post_meta( $campaign_id, '_charity_hide_supporters', true );

        $status_label = $this->calculate_campaign_status( $campaign_id, $total, $goal_type, $goal_amount, $time_type, $deadline );

        $percent       = null;
        $percent_pos   = null;
        $percent_label = null;

        if ( $goal_type === 'limited' && $goal_amount > 0 ) {
            $raw_percent   = ( $total / $goal_amount ) * 100;
            $clamped       = max( 0, min( 100, $raw_percent ) );
            $percent       = $clamped;
            $percent_pos   = max( 5, min( 95, $clamped ) );
            $percent_label = (int) round( $clamped );
        }

        $thumb = get_the_post_thumbnail_url( $campaign_id, 'medium' );
        ?>
        <div class="charity-campaign-card">
            <?php if ( $thumb ) : ?>
                <div class="charity-campaign-thumb">
                    <img src="<?php echo esc_url( $thumb ); ?>" alt="<?php echo esc_attr( get_the_title( $campaign_id ) ); ?>">
                </div>
            <?php endif; ?>

            <div class="charity-campaign-body">
                <h3 class="charity-campaign-title"><?php echo esc_html( get_the_title( $campaign_id ) ); ?></h3>

                <div class="charity-campaign-meta">
                    <?php
                    if ( $hide_supporters !== '1' ) {
                        printf(
                            '<span class="charity-campaign-supporters">%s</span>',
                            sprintf( __( 'حامیان: %d نفر', 'charity-campaigns' ), $count )
                        );
                    }
                    ?>
                </div>

                <?php if ( $percent !== null ) : ?>
                    <div class="charity-progress-wrapper">
                        <div class="charity-progress-track">
                            <span class="charity-progress-dots"></span>
                            <div class="charity-progress-fill" style="width: <?php echo esc_attr( $percent ); ?>%;"></div>
                        </div>
                        <div class="charity-progress-label" style="left: <?php echo esc_attr( $percent_pos ); ?>%;">
                            <?php echo esc_html( $percent_label ); ?>٪
                        </div>
                    </div>
                <?php endif; ?>

                <div class="charity-progress-text">
                    <?php if ( $goal_type === 'limited' && $goal_amount > 0 ) : ?>
                        <span><?php echo number_format( $total ); ?> / <?php echo number_format( $goal_amount ); ?> <?php _e( 'تومان', 'charity-campaigns' ); ?></span>
                    <?php else : ?>
                        <span><?php echo number_format( $total ); ?> <?php _e( 'تومان جمع‌آوری شده (بدون سقف)', 'charity-campaigns' ); ?></span>
                    <?php endif; ?>
                </div>

                <div class="charity-campaign-status">
                    <?php
                    $status_class = 'active';
                    if ( $status_label === __( 'تأمین شده', 'charity-campaigns' ) ) {
                        $status_class = 'complete';
                    } elseif ( $status_label === __( 'منقضی شده', 'charity-campaigns' ) ) {
                        $status_class = 'expired';
                    }
                    ?>
                    <span class="charity-status <?php echo esc_attr( $status_class ); ?>">
                        <?php echo esc_html( $status_label ); ?>
                    </span>
                </div>

                <div class="charity-campaign-actions">
                    <a href="<?php echo esc_url( get_permalink( $campaign_id ) ); ?>" class="charity-btn details">
                        <?php _e( 'جزئیات فراخوان', 'charity-campaigns' ); ?>
                    </a>
                    <a href="<?php echo esc_url( get_permalink( $campaign_id ) ); ?>#charity-campaign-form" class="charity-btn donate">
                        <?php _e( 'حمایت مستقیم', 'charity-campaigns' ); ?>
                    </a>
                </div>
            </div>
        </div>
        <?php
    }

    /* ======================================================================
     * شورت‌کد ساده برای “سایر کمپین‌ها”
     * ==================================================================== */

    public function shortcode_campaigns_simple( $atts ) {
        $atts = shortcode_atts(
            array(
                'count'      => 4,
                'order'      => 'recent',
                'show_ended' => 'yes',
            ),
            $atts,
            'charity_campaigns_simple'
        );

        $count      = max( 1, (int) $atts['count'] );
        $order      = ( $atts['order'] === 'random' ) ? 'random' : 'recent';
        $show_ended = ( $atts['show_ended'] === 'yes' );

        $query_args = array(
            'post_type'      => 'charity_campaign',
            'post_status'    => 'publish',
            'posts_per_page' => $count * 3,
            'meta_query'     => array(
                array(
                    'key'   => '_charity_show_in_lists',
                    'value' => '1',
                ),
            ),
        );

        if ( $order === 'random' ) {
            $query_args['orderby'] = 'rand';
        } else {
            $query_args['orderby'] = 'date';
            $query_args['order']   = 'DESC';
        }

        $q = new WP_Query( $query_args );

        ob_start();

        if ( $q->have_posts() ) {
            echo '<div class="charity-campaigns-grid charity-campaigns-grid-simple">';
            $printed = 0;
            while ( $q->have_posts() && $printed < $count ) {
                $q->the_post();
                $cid   = get_the_ID();

                $stats = $this->get_campaign_stats( $cid );
                $total = $stats['total'];

                $goal_type   = get_post_meta( $cid, '_charity_goal_type', true ) ?: 'limited';
                $goal_amount = (int) get_post_meta( $cid, '_charity_goal_amount', true );
                $time_type   = get_post_meta( $cid, '_charity_time_type', true ) ?: 'unlimited';
                $deadline    = get_post_meta( $cid, '_charity_deadline', true );

                $status_label = $this->calculate_campaign_status( $cid, $total, $goal_type, $goal_amount, $time_type, $deadline );

                if ( ! $show_ended && in_array( $status_label, array(
                    __( 'تأمین شده', 'charity-campaigns' ),
                    __( 'منقضی شده', 'charity-campaigns' ),
                    __( 'آرشیو شده', 'charity-campaigns' ),
                ), true ) ) {
                    continue;
                }

                $this->render_campaign_card( $cid );
                $printed++;
            }
            echo '</div>';
        }

        wp_reset_postdata();

        return ob_get_clean();
    }

    /* ======================================================================
     * صفحه تکی کمپین – شورت‌کد [charity_campaign_single]
     * ==================================================================== */

    public function shortcode_campaign_single( $atts ) {
        if ( ! is_singular( 'charity_campaign' ) ) {
            return '';
        }

        global $post;
        $campaign_id = $post->ID;

        $stats = $this->get_campaign_stats( $campaign_id );
        $total = $stats['total'];
        $count = $stats['count'];

        $goal_type   = get_post_meta( $campaign_id, '_charity_goal_type', true ) ?: 'limited';
        $goal_amount = (int) get_post_meta( $campaign_id, '_charity_goal_amount', true );

        $time_type       = get_post_meta( $campaign_id, '_charity_time_type', true ) ?: 'unlimited';
        $deadline        = get_post_meta( $campaign_id, '_charity_deadline', true );
        $is_unlimited    = ( $goal_type !== 'limited' || $goal_amount <= 0 );
        $has_deadline    = ( $time_type === 'limited' && ! empty( $deadline ) );
        $hide_supporters = get_post_meta( $campaign_id, '_charity_hide_supporters', true );
        $report          = get_post_meta( $campaign_id, '_charity_report', true );

        $status_label = $this->calculate_campaign_status( $campaign_id, $total, $goal_type, $goal_amount, $time_type, $deadline );

        $status_code = 'active';
        if ( $status_label === __( 'تأمین شده', 'charity-campaigns' ) ) {
            $status_code = 'completed';
        } elseif ( $status_label === __( 'منقضی شده', 'charity-campaigns' ) ) {
            $status_code = 'expired';
        } elseif ( $status_label === __( 'آرشیو شده', 'charity-campaigns' ) ) {
            $status_code = 'archived';
        }

        $percent          = null;
        $percent_pos      = null;
        $percent_label    = null;
        $remaining_amount = null;

        if ( ! $is_unlimited && $goal_amount > 0 ) {
            $raw_percent      = ( $total / $goal_amount ) * 100;
            $clamped          = max( 0, min( 100, $raw_percent ) );
            $percent          = $clamped;
            $percent_pos      = max( 5, min( 95, $clamped ) );
            $percent_label    = (int) round( $clamped );
            $remaining_amount = max( 0, $goal_amount - $total );
        }

        $total_fmt = number_format_i18n( $total ) . ' ' . __( 'تومان', 'charity-campaigns' );
        $goal_fmt  = $is_unlimited
            ? __( 'نامحدود ∞', 'charity-campaigns' )
            : number_format_i18n( $goal_amount ) . ' ' . __( 'تومان', 'charity-campaigns' );

        $register_date_raw = get_the_date( 'Y-m-d', $campaign_id );
        $register_date     = $this->format_jalali_date( $register_date_raw );
        $deadline_display  = $has_deadline ? $this->format_jalali_date( $deadline ) : '';

        $stats_boxes = array();

        $stats_boxes[] = array(
            'label' => __( 'زمان ثبت', 'charity-campaigns' ),
            'value' => $register_date,
        );

        if ( $hide_supporters !== '1' ) {
            $stats_boxes[] = array(
                'label' => __( 'حامیان', 'charity-campaigns' ),
                'value' => sprintf( '%d نفر', $count ),
            );
        }

        $stats_boxes[] = array(
            'label' => __( 'مبلغ هدف', 'charity-campaigns' ),
            'value' => $goal_fmt,
        );

        $stats_boxes[] = array(
            'label' => __( 'جمع‌آوری شده', 'charity-campaigns' ),
            'value' => $total_fmt,
        );

        if ( $remaining_amount !== null ) {
            $stats_boxes[] = array(
                'label' => __( 'مبلغ باقی‌مانده', 'charity-campaigns' ),
                'value' => number_format_i18n( $remaining_amount ) . ' ' . __( 'تومان', 'charity-campaigns' ),
            );
        }

        if ( $has_deadline ) {
            $stats_boxes[] = array(
                'label' => __( 'زمان پایان', 'charity-campaigns' ),
                'value' => $deadline_display,
            );
        }

        ob_start();
        ?>
        <div class="charity-campaign-single charity-status-<?php echo esc_attr( $status_code ); ?>">

            <div class="charity-campaign-header">

                <div class="charity-campaign-image">
                    <?php
                    if ( has_post_thumbnail( $campaign_id ) ) {
                        echo get_the_post_thumbnail( $campaign_id, 'large' );
                    }
                    ?>
                </div>

                <div class="charity-campaign-summary">

                    <?php if ( ! $is_unlimited ) : ?>
                        <div class="charity-campaign-status-strip">
                            <?php if ( 'completed' === $status_code ) : ?>
                                <span class="charity-status-badge charity-status-badge-done">
                                    <?php _e( 'سپاس از حمایت‌های شما!', 'charity-campaigns' ); ?>
                                </span>
                                <span class="charity-status-percent">۱۰۰٪</span>
                            <?php else : ?>
                                <span class="charity-status-badge charity-status-badge-active">
                                    <?php _e( 'تاکنون', 'charity-campaigns' ); ?>
                                </span>
                                <?php if ( $percent_label !== null ) : ?>
                                    <span class="charity-status-percent">
                                        <?php echo esc_html( $percent_label ); ?>٪
                                    </span>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <h1 class="charity-campaign-title">
                        <?php echo esc_html( get_the_title( $campaign_id ) ); ?>
                    </h1>

                    <div class="charity-campaign-stats">
                        <?php foreach ( $stats_boxes as $box ) : ?>
                            <div class="charity-campaign-stat-box">
                                <span class="charity-campaign-stat-label"><?php echo esc_html( $box['label'] ); ?></span>
                                <span class="charity-campaign-stat-value"><?php echo esc_html( $box['value'] ); ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <?php if ( $is_unlimited ) : ?>
                        <div class="charity-campaign-progress-wrapper charity-progress-wrapper-unlimited">
                            <div class="charity-progress-header">
                                <span class="charity-progress-header-left">
                                    <?php echo esc_html( $total_fmt ); ?>
                                </span>
                                <span class="charity-progress-header-right">
                                    <?php _e( 'تاکنون', 'charity-campaigns' ); ?>
                                </span>
                            </div>
                            <div class="charity-progress-track">
                                <span class="charity-progress-dots"></span>
                                <div class="charity-progress-fill" style="width:100%;"></div>
                            </div>
                        </div>
                    <?php elseif ( $percent !== null ) : ?>
                        <div class="charity-campaign-progress-wrapper">
                            <div class="charity-progress-track">
                                <span class="charity-progress-dots"></span>
                                <div class="charity-progress-fill" style="width: <?php echo esc_attr( $percent ); ?>%;"></div>
                            </div>
                            <div class="charity-progress-label" style="left: <?php echo esc_attr( $percent_pos ); ?>%;">
                                <?php echo esc_html( $percent_label ); ?>٪
                            </div>
                        </div>
                    <?php endif; ?>

                </div><!-- .charity-campaign-summary -->

            </div><!-- .charity-campaign-header -->

            <div class="charity-campaign-form-wrap" id="charity-campaign-form">
                <?php
                $gf_form_id = get_option( 'charity_gf_form_id' );
                if ( $gf_form_id && class_exists( 'GFForms' ) ) {
                    gravity_form(
                        $gf_form_id,
                        false,
                        false,
                        false,
                        array( 'campaign_id' => $campaign_id ),
                        true,
                        true
                    );
                } else {
                    echo '<p>' . esc_html__( 'فرم پرداخت تنظیم نشده است.', 'charity-campaigns' ) . '</p>';
                }
                ?>
            </div>

            <div class="charity-campaign-tabs">
                <ul class="charity-tabs-nav">
                    <li class="active"><a href="#charity-tab-desc"><?php _e( 'توضیحات', 'charity-campaigns' ); ?></a></li>
                    <?php if ( ! empty( $report ) ) : ?>
                        <li><a href="#charity-tab-report"><?php _e( 'گزارش پروژه', 'charity-campaigns' ); ?></a></li>
                    <?php endif; ?>
                </ul>
                <div class="charity-tabs-content">
                    <div id="charity-tab-desc" class="charity-tab-pane active">
                        <?php echo apply_filters( 'the_content', get_post_field( 'post_content', $campaign_id ) ); ?>
                    </div>
                    <?php if ( ! empty( $report ) ) : ?>
                        <div id="charity-tab-report" class="charity-tab-pane">
                            <?php echo wpautop( wp_kses_post( $report ) ); ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php
            $related_html = $this->render_related_campaigns( $campaign_id );
            if ( $related_html ) :
                ?>
                <div class="charity-related-campaigns">
                    <h2 class="charity-related-title"><?php _e( 'سایر فراخوان‌ها', 'charity-campaigns' ); ?></h2>
                    <?php echo $related_html; ?>
                </div>
            <?php endif; ?>

        </div>
        <?php

        return ob_get_clean();
    }

    private function render_related_campaigns( $current_id ) {
        $args = array(
            'post_type'      => 'charity_campaign',
            'post_status'    => 'publish',
            'posts_per_page' => 4,
            'post__not_in'   => array( $current_id ),
            'meta_query'     => array(
                array(
                    'key'   => '_charity_show_in_lists',
                    'value' => '1',
                ),
            ),
            'orderby'        => 'date',
            'order'          => 'DESC',
        );

        $q = new WP_Query( $args );
        if ( ! $q->have_posts() ) {
            return '';
        }

        ob_start();
        echo '<div class="charity-campaigns-grid charity-related-grid">';
        while ( $q->have_posts() ) {
            $q->the_post();
            $this->render_campaign_card( get_the_ID() );
        }
        echo '</div>';
        wp_reset_postdata();

        return ob_get_clean();
    }
}

/* ========================================================================
 * Bootstrap
 * ===================================================================== */

Charity_Campaigns_Plugin::instance();
