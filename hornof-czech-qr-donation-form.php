<?php
/*
Plugin Name: Hornof Czech QR Donation Form
Plugin URI: https://github.com/adamhornofmedia/QR-Darovaci-Formular/tree/main
Description: Donation form that creates Czech QR payment codes (QR Platba).
Version: 2.2.1
Author: Adam Hornof
Author URI: https://hornof.dev
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Text Domain: hornof-czech-qr-donation-form
Domain Path: /languages
Requires at least: 5.3
Requires PHP: 7.4
*/

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'QRDF_VERSION', '2.2.1' );

// Přidání odkazu "Nastavení" do seznamu pluginů
add_filter('plugin_action_links_' . plugin_basename(__FILE__), function($links) {
    $settings_link = '<a href="' . admin_url('admin.php?page=qr-darovaci-formular') . '">' . esc_html__('Settings', 'hornof-czech-qr-donation-form') . '</a>';
    array_unshift($links, $settings_link);
    return $links;
});

class QR_Darovaci_Formular {

    private $option_name = 'qr_darovaci_formular_accounts';

    public function __construct() {
        add_action('admin_menu', [$this, 'add_admin_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('init', [$this, 'register_assets']);
        add_shortcode('qr_darovaci_formular', [$this, 'shortcode']);
        add_action('admin_post_qrdf_add_account', [$this, 'handle_add_account']);
        add_action('admin_post_qrdf_delete_account', [$this, 'handle_delete_account']);
    }

    public function add_admin_menu() {
        add_menu_page(
            esc_html__('QR Donation Form', 'hornof-czech-qr-donation-form'),
            esc_html__('QR Donation Form', 'hornof-czech-qr-donation-form'),
            'manage_options',
            'qr-darovaci-formular',
            [$this, 'settings_page'],
            'dashicons-money-alt',
            30
        );
    }

    public function register_settings() {
        register_setting('qr_darovaci_formular_group', $this->option_name, [
            'sanitize_callback' => [$this, 'sanitize_accounts'],
        ]);
    }

    public function sanitize_accounts($input) {
        if (!is_array($input)) return [];
        $sanitized = [];
        foreach ($input as $acc) {
            if (!isset($acc['name'], $acc['account'], $acc['bank_code'], $acc['notes']) || !is_array($acc['notes'])) continue;
            $sanitized[] = [
                'name'      => sanitize_text_field($acc['name']),
                'account'   => preg_replace('/[^0-9]/', '', $acc['account']),
                'prefix'    => preg_replace('/[^0-9]/', '', $acc['prefix'] ?? ''),
                'bank_code' => preg_replace('/[^0-9]/', '', $acc['bank_code']),
                'notes'     => array_values(array_filter(array_map('sanitize_text_field', $acc['notes']))),
            ];
        }
        return $sanitized;
    }

    public function get_accounts() {
        $accounts = get_option($this->option_name, []);
        if (!is_array($accounts)) $accounts = [];
        return $accounts;
    }

    /** Kontrolní součet mod 11, který musí splnit předčíslí i základní číslo českého účtu. */
    private static function mod11_ok($number) {
        $weights = [1, 2, 4, 8, 5, 10, 9, 7, 3, 6];
        $sum = 0;
        foreach (str_split(strrev($number)) as $i => $digit) {
            $sum += (int) $digit * $weights[$i];
        }
        return $sum % 11 === 0;
    }

    /** Vrátí chybu v údajích účtu, nebo prázdný řetězec. */
    public static function account_error($prefix, $account, $bank_code) {
        if (!preg_match('/^[0-9]{2,10}$/', $account)) {
            return __('The account number must have 2 to 10 digits. The prefix and bank code belong in their own fields.', 'hornof-czech-qr-donation-form');
        }
        if (!preg_match('/^[0-9]{0,6}$/', $prefix)) {
            return __('The account prefix can have at most 6 digits.', 'hornof-czech-qr-donation-form');
        }
        if (!preg_match('/^[0-9]{4}$/', $bank_code)) {
            return __('The bank code must have exactly 4 digits.', 'hornof-czech-qr-donation-form');
        }
        if ((int) $account === 0 || !self::mod11_ok($account) || ($prefix !== '' && !self::mod11_ok($prefix))) {
            return __('The account number or prefix has an invalid checksum. Please check for typos.', 'hornof-czech-qr-donation-form');
        }
        return '';
    }

    /** Převod na CZ IBAN (ISO 7064 mod 97). Při chybné délce údajů vrátí prázdný řetězec. */
    public static function iban($prefix, $account, $bank_code) {
        if (!preg_match('/^[0-9]{2,10}$/', $account) || !preg_match('/^[0-9]{0,6}$/', $prefix) || !preg_match('/^[0-9]{4}$/', $bank_code)) {
            return '';
        }
        $bban = $bank_code . str_pad($prefix, 6, '0', STR_PAD_LEFT) . str_pad($account, 10, '0', STR_PAD_LEFT);
        $rest = 0;
        foreach (str_split($bban . '123500') as $digit) {
            $rest = ($rest * 10 + (int) $digit) % 97;
        }
        return 'CZ' . str_pad((string) (98 - $rest), 2, '0', STR_PAD_LEFT) . $bban;
    }

    /** Uloží hlášku a vrátí správce na stránku nastavení. */
    private function redirect_with_notice($message, $type) {
        add_settings_error($this->option_name, 'qrdf_notice', $message, $type);
        set_transient('settings_errors', get_settings_errors(), 30);
        wp_safe_redirect(admin_url('admin.php?page=qr-darovaci-formular&settings-updated=true'));
        exit;
    }

    public function settings_page() {
        if (!current_user_can('manage_options')) return;

        $accounts = $this->get_accounts();
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('QR Donation Form – Settings', 'hornof-czech-qr-donation-form'); ?></h1>
            <?php settings_errors($this->option_name); ?>

            <div style="background:#fff;border:1px solid #c3c4c7;border-left:4px solid #2271b1;padding:16px 20px;margin:20px 0;max-width:800px;">
                <h2 style="margin-top:0;"><?php esc_html_e('How to use', 'hornof-czech-qr-donation-form'); ?></h2>

                <h3><?php esc_html_e('1. Add a bank account', 'hornof-czech-qr-donation-form'); ?></h3>
                <p><?php esc_html_e('Fill in the "Add a new account" section below:', 'hornof-czech-qr-donation-form'); ?></p>
                <ul style="list-style:disc;margin-left:1.5em;">
                    <li><strong><?php esc_html_e('Account name', 'hornof-czech-qr-donation-form'); ?></strong> – <?php esc_html_e('shown to visitors in the form (e.g. "Main fundraiser").', 'hornof-czech-qr-donation-form'); ?></li>
                    <li><strong><?php esc_html_e('Account number', 'hornof-czech-qr-donation-form'); ?></strong> – <?php esc_html_e('digits only, without the slash (e.g. 55552005).', 'hornof-czech-qr-donation-form'); ?></li>
                    <li><strong><?php esc_html_e('Account prefix', 'hornof-czech-qr-donation-form'); ?></strong> – <?php esc_html_e('optional, the part before the dash (e.g. 19).', 'hornof-czech-qr-donation-form'); ?></li>
                    <li><strong><?php esc_html_e('Bank code', 'hornof-czech-qr-donation-form'); ?></strong> – <?php esc_html_e('four-digit Czech bank code (e.g. 2010 for Fio banka).', 'hornof-czech-qr-donation-form'); ?></li>
                    <li><strong><?php esc_html_e('Messages', 'hornof-czech-qr-donation-form'); ?></strong> – <?php esc_html_e('predefined payment messages, one per line. Optional: without them, the donor\'s name is used as the message.', 'hornof-czech-qr-donation-form'); ?>
                        <?php esc_html_e('A message can contain the placeholder', 'hornof-czech-qr-donation-form'); ?> <code>{{name}}</code>, <?php esc_html_e('which is replaced with the name the donor enters in the form (e.g. "Donation – {{name}}").', 'hornof-czech-qr-donation-form'); ?></li>
                </ul>

                <h3><?php esc_html_e('2. Add the form to a page', 'hornof-czech-qr-donation-form'); ?></h3>
                <p><?php esc_html_e('Insert this shortcode into any page or post:', 'hornof-czech-qr-donation-form'); ?></p>
                <pre style="background:#f0f0f1;padding:10px 14px;border-radius:3px;display:inline-block;">[qr_darovaci_formular]</pre>
                <p style="margin-top:10px;"><?php esc_html_e('To show only one account, use the parameter', 'hornof-czech-qr-donation-form'); ?> <code>account</code> <?php esc_html_e('with its position (counted from 0):', 'hornof-czech-qr-donation-form'); ?></p>
                <pre style="background:#f0f0f1;padding:10px 14px;border-radius:3px;display:inline-block;">[qr_darovaci_formular account=0]</pre>

                <h3><?php esc_html_e('3. How the form works', 'hornof-czech-qr-donation-form'); ?></h3>
                <ol style="list-style:decimal;margin-left:1.5em;">
                    <li><?php esc_html_e('The donor picks a bank account (if there are several).', 'hornof-czech-qr-donation-form'); ?></li>
                    <li><?php esc_html_e('They pick a predefined message (if any are set).', 'hornof-czech-qr-donation-form'); ?></li>
                    <li><?php esc_html_e('They enter their full name.', 'hornof-czech-qr-donation-form'); ?></li>
                    <li><?php esc_html_e('They enter the amount in CZK.', 'hornof-czech-qr-donation-form'); ?></li>
                    <li><?php esc_html_e('They press the button and get a Czech QR Platba (SPD) code to scan in a mobile banking app.', 'hornof-czech-qr-donation-form'); ?></li>
                </ol>
            </div>

            <h2><?php esc_html_e('Accounts', 'hornof-czech-qr-donation-form'); ?></h2>

            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr>
                        <th><?php echo esc_html__('Account name', 'hornof-czech-qr-donation-form'); ?></th>
                        <th><?php echo esc_html__('Account number', 'hornof-czech-qr-donation-form'); ?></th>
                        <th><?php echo esc_html__('Prefix', 'hornof-czech-qr-donation-form'); ?></th>
                        <th><?php echo esc_html__('Bank code', 'hornof-czech-qr-donation-form'); ?></th>
                        <th><?php echo esc_html__('Messages', 'hornof-czech-qr-donation-form'); ?></th>
                        <th><?php echo esc_html__('Actions', 'hornof-czech-qr-donation-form'); ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($accounts)) : ?>
                    <tr><td colspan="6"><?php echo esc_html__('No accounts have been added.', 'hornof-czech-qr-donation-form'); ?></td></tr>
                <?php else: ?>
                    <?php foreach ($accounts as $key => $acc) : ?>
                    <tr>
                        <td><?php echo esc_html($acc['name']); ?></td>
                        <td>
                            <?php echo esc_html($acc['account']); ?>
                            <?php $error = self::account_error((string) ($acc['prefix'] ?? ''), (string) $acc['account'], (string) $acc['bank_code']); ?>
                            <?php if ($error) : ?><p style="color:#b32d2e;"><?php echo esc_html($error); ?></p><?php endif; ?>
                        </td>
                        <td><?php echo esc_html($acc['prefix'] ?? ''); ?></td>
                        <td><?php echo esc_html($acc['bank_code']); ?></td>
                        <td><pre style="white-space: pre-wrap;"><?php echo esc_html(implode("\n", $acc['notes'] ?? [])); ?></pre></td>
                        <td>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline;">
                                <?php wp_nonce_field('qrdf_delete_account_' . $key); ?>
                                <input type="hidden" name="action" value="qrdf_delete_account">
                                <input type="hidden" name="key" value="<?php echo esc_attr($key); ?>">
                                <input type="submit" class="button button-link-delete" value="<?php esc_attr_e('Delete', 'hornof-czech-qr-donation-form'); ?>" onclick="return confirm('<?php echo esc_js(__('Do you really want to delete this account?', 'hornof-czech-qr-donation-form')); ?>');">
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>

            <h2><?php esc_html_e('Add a new account', 'hornof-czech-qr-donation-form'); ?></h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('qrdf_add_account'); ?>
                <input type="hidden" name="action" value="qrdf_add_account">
                <table class="form-table">
                    <tr>
                        <th><label for="name"><?php esc_html_e('Account name', 'hornof-czech-qr-donation-form'); ?></label></th>
                        <td><input name="name" type="text" id="name" required class="regular-text"></td>
                    </tr>
                    <tr>
                        <th><label for="account"><?php esc_html_e('Account number (without the slash)', 'hornof-czech-qr-donation-form'); ?></label></th>
                        <td><input name="account" type="text" id="account" required inputmode="numeric" pattern="[0-9 ]{2,14}" class="regular-text" placeholder="<?php echo esc_attr('55552005'); ?>"></td>
                    </tr>
                    <tr>
                        <th><label for="prefix"><?php esc_html_e('Account prefix (optional)', 'hornof-czech-qr-donation-form'); ?></label></th>
                        <td><input name="prefix" type="text" id="prefix" inputmode="numeric" pattern="[0-9 ]{0,8}" class="regular-text" placeholder="<?php echo esc_attr('19'); ?>"></td>
                    </tr>
                    <tr>
                        <th><label for="bank_code"><?php esc_html_e('Bank code', 'hornof-czech-qr-donation-form'); ?></label></th>
                        <td><input name="bank_code" type="text" id="bank_code" required inputmode="numeric" pattern="[0-9]{4}" class="regular-text" placeholder="<?php echo esc_attr('2010'); ?>"></td>
                    </tr>
                    <tr>
                        <th><label for="notes"><?php esc_html_e('Messages (one per line, use', 'hornof-czech-qr-donation-form'); ?> <code>{{name}}</code> <?php esc_html_e('for the donor\'s name)', 'hornof-czech-qr-donation-form'); ?></label></th>
                        <td><textarea name="notes" id="notes" rows="5" class="large-text"></textarea></td>
                    </tr>
                </table>
                <?php submit_button(esc_html__('Add account', 'hornof-czech-qr-donation-form')); ?>
            </form>

            <hr>
            <h2>🫶 <?php esc_html_e('Credits', 'hornof-czech-qr-donation-form'); ?></h2>
            <p><?php echo wp_kses(
                __('This plugin includes <a href="https://github.com/davidshimjs/qrcodejs" target="_blank" rel="noopener noreferrer">qrcode.js by davidshimjs</a>.', 'hornof-czech-qr-donation-form'),
                ['a' => ['href' => [], 'target' => [], 'rel' => []]]
            ); ?></p>
        </div>
        <?php
    }

    public function handle_add_account() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to do this.', 'hornof-czech-qr-donation-form'));
        }
        check_admin_referer('qrdf_add_account');

        // Mezery odstraníme, jiné znaky ne: z "19-123/0800" by jinak tiše vzniklo číslo cizího účtu.
        $field = static function ($key) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce ověřuje check_admin_referer() výše.
            return isset($_POST[$key]) ? sanitize_text_field(wp_unslash($_POST[$key])) : '';
        };
        $name      = $field('name');
        $account   = preg_replace('/\s+/', '', $field('account'));
        $prefix    = preg_replace('/\s+/', '', $field('prefix'));
        $bank_code = preg_replace('/\s+/', '', $field('bank_code'));
        $notes_raw = isset($_POST['notes']) ? sanitize_textarea_field(wp_unslash($_POST['notes'])) : '';
        $notes     = array_values(array_filter(array_map('trim', explode("\n", $notes_raw)), 'strlen'));

        $error = $name === '' ? __('Please enter an account name.', 'hornof-czech-qr-donation-form') : self::account_error($prefix, $account, $bank_code);
        if ($error) {
            $this->redirect_with_notice($error, 'error');
        }

        $accounts   = $this->get_accounts();
        $accounts[] = [
            'name'      => $name,
            'account'   => $account,
            'prefix'    => $prefix,
            'bank_code' => $bank_code,
            'notes'     => $notes,
        ];
        update_option($this->option_name, $accounts);
        $this->redirect_with_notice(__('Account added.', 'hornof-czech-qr-donation-form'), 'success');
    }

    public function handle_delete_account() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to do this.', 'hornof-czech-qr-donation-form'));
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- klíč je součástí nonce ověřeného na dalším řádku.
        $key = isset($_POST['key']) ? absint($_POST['key']) : -1;
        check_admin_referer('qrdf_delete_account_' . $key);

        $accounts = $this->get_accounts();
        if (!isset($accounts[$key])) {
            $this->redirect_with_notice(__('Account not found.', 'hornof-czech-qr-donation-form'), 'error');
        }
        unset($accounts[$key]);
        update_option($this->option_name, array_values($accounts));
        $this->redirect_with_notice(__('Account deleted.', 'hornof-czech-qr-donation-form'), 'success');
    }

    public function register_assets() {
        $url = plugin_dir_url(__FILE__);
        wp_register_style('qrdf-form', $url . 'css/form.css', [], QRDF_VERSION);
        wp_register_script('qrdf-qrcode', $url . 'js/qrcode.min.js', [], '1.0.0', true);
        wp_register_script('qrdf-form', $url . 'js/form.js', ['qrdf-qrcode'], QRDF_VERSION, true);
        wp_localize_script('qrdf-form', 'qrdfTexts', [
            'scan'    => __('Scan the QR code in your banking app:', 'hornof-czech-qr-donation-form'),
            'message' => __('Message:', 'hornof-czech-qr-donation-form'),
            'error'   => __('The QR code could not be created.', 'hornof-czech-qr-donation-form'),
        ]);
    }

    public function shortcode($atts) {
        $atts     = shortcode_atts(['account' => '', 'ucet' => ''], $atts, 'qr_darovaci_formular');
        $accounts = $this->get_accounts();
        $selected = (string) ($atts['account'] !== '' ? $atts['account'] : $atts['ucet']);
        if ($selected !== '') {
            $accounts = ctype_digit($selected) && isset($accounts[(int) $selected]) ? [$accounts[(int) $selected]] : [];
        }

        $public = [];
        foreach ($accounts as $acc) {
            $iban = self::iban((string) ($acc['prefix'] ?? ''), (string) $acc['account'], (string) $acc['bank_code']);
            if ($iban) {
                $public[] = ['name' => $acc['name'], 'iban' => $iban, 'notes' => array_values($acc['notes'] ?? [])];
            }
        }
        if (!$public) {
            return '<p>' . esc_html__('The donation form has not been set up yet. Please contact the site administrator.', 'hornof-czech-qr-donation-form') . '</p>';
        }

        wp_enqueue_style('qrdf-form');
        wp_enqueue_script('qrdf-form');
        $single = count($public) === 1;

        ob_start();
        ?>
        <div class="qrdf" data-accounts="<?php echo esc_attr(wp_json_encode($public)); ?>">
            <form class="qrdf-form">
                <select class="qrdf-account" required aria-label="<?php esc_attr_e('Account', 'hornof-czech-qr-donation-form'); ?>"<?php echo $single ? ' hidden' : ''; ?>>
                    <?php if (!$single) : ?>
                        <option value="" disabled selected><?php esc_html_e('Choose an account', 'hornof-czech-qr-donation-form'); ?></option>
                    <?php endif; ?>
                    <?php foreach ($public as $key => $acc) : ?>
                        <option value="<?php echo esc_attr($key); ?>"><?php echo esc_html($acc['name']); ?></option>
                    <?php endforeach; ?>
                </select>
                <select class="qrdf-note" required disabled aria-label="<?php esc_attr_e('Message', 'hornof-czech-qr-donation-form'); ?>">
                    <option value="" disabled selected><?php esc_html_e('Choose a message', 'hornof-czech-qr-donation-form'); ?></option>
                </select>
                <input type="text" class="qrdf-name" required autocomplete="name" aria-label="<?php esc_attr_e('Full name', 'hornof-czech-qr-donation-form'); ?>" placeholder="<?php esc_attr_e('Full name', 'hornof-czech-qr-donation-form'); ?>">
                <input type="number" class="qrdf-amount" required min="1" max="9999999" aria-label="<?php esc_attr_e('Amount (CZK)', 'hornof-czech-qr-donation-form'); ?>" placeholder="<?php esc_attr_e('Amount (CZK)', 'hornof-czech-qr-donation-form'); ?>">
                <button type="submit"><?php esc_html_e('Generate QR code', 'hornof-czech-qr-donation-form'); ?></button>
            </form>
            <div class="qrdf-output" aria-live="polite"></div>
        </div>
        <?php
        return ob_get_clean();
    }
}

new QR_Darovaci_Formular();
