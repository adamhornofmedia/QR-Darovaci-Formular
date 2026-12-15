<?php
/*
Plugin Name: QR Darovací Formulář
Plugin URI: https://github.com/adamhornofmedia/QR-Darovaci-Formular/tree/main
Description: Darovací formulář s QR platbou.
Version: 2.2.0
Author: Adam Hornof
Author URI: https://hornof.dev
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Text Domain: qr-darovaci-formular
Requires at least: 5.3
Requires PHP: 7.4
*/

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'QRDF_VERSION', '2.2.0' );

// Přidání odkazu "Nastavení" do seznamu pluginů
add_filter('plugin_action_links_' . plugin_basename(__FILE__), function($links) {
    $settings_link = '<a href="' . admin_url('admin.php?page=qr-darovaci-formular') . '">' . esc_html__('Nastavení', 'qr-darovaci-formular') . '</a>';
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
            esc_html__('QR Darovací Formulář', 'qr-darovaci-formular'),
            esc_html__('QR Darovací Formulář', 'qr-darovaci-formular'),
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
            return __('Číslo účtu musí mít 2 až 10 číslic. Předčíslí a kód banky patří do samostatných polí.', 'qr-darovaci-formular');
        }
        if (!preg_match('/^[0-9]{0,6}$/', $prefix)) {
            return __('Prefix účtu může mít nejvýše 6 číslic.', 'qr-darovaci-formular');
        }
        if (!preg_match('/^[0-9]{4}$/', $bank_code)) {
            return __('Kód banky musí mít přesně 4 číslice.', 'qr-darovaci-formular');
        }
        if ((int) $account === 0 || !self::mod11_ok($account) || ($prefix !== '' && !self::mod11_ok($prefix))) {
            return __('Číslo účtu nebo prefix nemá platný kontrolní součet. Zkontrolujte překlep.', 'qr-darovaci-formular');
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
            <h1><?php esc_html_e('QR Darovací Formulář – Nastavení', 'qr-darovaci-formular'); ?></h1>
            <?php settings_errors($this->option_name); ?>

            <div style="background:#fff;border:1px solid #c3c4c7;border-left:4px solid #2271b1;padding:16px 20px;margin:20px 0;max-width:800px;">
                <h2 style="margin-top:0;"><?php esc_html_e('Návod k použití', 'qr-darovaci-formular'); ?></h2>

                <h3><?php esc_html_e('1. Přidejte bankovní účet', 'qr-darovaci-formular'); ?></h3>
                <p><?php esc_html_e('V části „Přidat nový účet" níže vyplňte:', 'qr-darovaci-formular'); ?></p>
                <ul style="list-style:disc;margin-left:1.5em;">
                    <li><strong><?php esc_html_e('Jméno účtu', 'qr-darovaci-formular'); ?></strong> – <?php esc_html_e('zobrazí se návštěvníkům ve formuláři (např. „Hlavní sbírka").', 'qr-darovaci-formular'); ?></li>
                    <li><strong><?php esc_html_e('Číslo účtu', 'qr-darovaci-formular'); ?></strong> – <?php esc_html_e('pouze číslice, bez lomítka (např. 55552005).', 'qr-darovaci-formular'); ?></li>
                    <li><strong><?php esc_html_e('Prefix účtu', 'qr-darovaci-formular'); ?></strong> – <?php esc_html_e('nepovinné, předčíslí účtu (např. 19).', 'qr-darovaci-formular'); ?></li>
                    <li><strong><?php esc_html_e('Kód banky', 'qr-darovaci-formular'); ?></strong> – <?php esc_html_e('čtyřmístný kód banky (např. 2010 pro Fio banku).', 'qr-darovaci-formular'); ?></li>
                    <li><strong><?php esc_html_e('Poznámky', 'qr-darovaci-formular'); ?></strong> – <?php esc_html_e('předdefinované zprávy pro příjemce platby, každá na samostatném řádku. Nepovinné, bez nich se do zprávy vloží jméno dárce.', 'qr-darovaci-formular'); ?>
                        <?php esc_html_e('Šablona může obsahovat proměnnou', 'qr-darovaci-formular'); ?> <code>{{jmeno}}</code>, <?php esc_html_e('která bude automaticky nahrazena jménem, které dárce zadá do formuláře (např. „Dar – {{jmeno}}").', 'qr-darovaci-formular'); ?></li>
                </ul>

                <h3><?php esc_html_e('2. Vložte formulář na stránku', 'qr-darovaci-formular'); ?></h3>
                <p><?php esc_html_e('Na libovolné stránce nebo příspěvku vložte shortcode:', 'qr-darovaci-formular'); ?></p>
                <pre style="background:#f0f0f1;padding:10px 14px;border-radius:3px;display:inline-block;">[qr_darovaci_formular]</pre>
                <p style="margin-top:10px;"><?php esc_html_e('Chcete-li zobrazit jen konkrétní účet, použijte parametr', 'qr-darovaci-formular'); ?> <code>ucet</code> <?php esc_html_e('s pořadovým číslem (počítáno od 0):', 'qr-darovaci-formular'); ?></p>
                <pre style="background:#f0f0f1;padding:10px 14px;border-radius:3px;display:inline-block;">[qr_darovaci_formular ucet=0]</pre>

                <h3><?php esc_html_e('3. Jak formulář funguje na webu', 'qr-darovaci-formular'); ?></h3>
                <ol style="list-style:decimal;margin-left:1.5em;">
                    <li><?php esc_html_e('Dárce vybere bankovní účet (pokud je jich více).', 'qr-darovaci-formular'); ?></li>
                    <li><?php esc_html_e('Vybere předdefinovanou poznámku (pokud je nastavena).', 'qr-darovaci-formular'); ?></li>
                    <li><?php esc_html_e('Zadá své jméno a příjmení.', 'qr-darovaci-formular'); ?></li>
                    <li><?php esc_html_e('Zadá částku v Kč.', 'qr-darovaci-formular'); ?></li>
                    <li><?php esc_html_e('Stiskne tlačítko – plugin vygeneruje QR kód ve formátu Czech QR platba (SPD), který lze naskenovat v mobilní bankovní aplikaci.', 'qr-darovaci-formular'); ?></li>
                </ol>
            </div>

            <h2><?php esc_html_e('Seznam účtů', 'qr-darovaci-formular'); ?></h2>

            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr>
                        <th><?php echo esc_html__('Jméno účtu', 'qr-darovaci-formular'); ?></th>
                        <th><?php echo esc_html__('Číslo účtu', 'qr-darovaci-formular'); ?></th>
                        <th><?php echo esc_html__('Prefix', 'qr-darovaci-formular'); ?></th>
                        <th><?php echo esc_html__('Kód banky', 'qr-darovaci-formular'); ?></th>
                        <th><?php echo esc_html__('Poznámky', 'qr-darovaci-formular'); ?></th>
                        <th><?php echo esc_html__('Akce', 'qr-darovaci-formular'); ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($accounts)) : ?>
                    <tr><td colspan="6"><?php echo esc_html__('Žádné účty nejsou nastaveny.', 'qr-darovaci-formular'); ?></td></tr>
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
                                <input type="submit" class="button button-link-delete" value="<?php esc_attr_e('Smazat', 'qr-darovaci-formular'); ?>" onclick="return confirm('<?php echo esc_js(__('Opravdu chcete smazat tento účet?', 'qr-darovaci-formular')); ?>');">
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>

            <h2><?php esc_html_e('Přidat nový účet', 'qr-darovaci-formular'); ?></h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('qrdf_add_account'); ?>
                <input type="hidden" name="action" value="qrdf_add_account">
                <table class="form-table">
                    <tr>
                        <th><label for="name"><?php esc_html_e('Jméno účtu', 'qr-darovaci-formular'); ?></label></th>
                        <td><input name="name" type="text" id="name" required class="regular-text"></td>
                    </tr>
                    <tr>
                        <th><label for="account"><?php esc_html_e('Číslo účtu (bez lomítka)', 'qr-darovaci-formular'); ?></label></th>
                        <td><input name="account" type="text" id="account" required inputmode="numeric" pattern="[0-9 ]{2,14}" class="regular-text" placeholder="<?php echo esc_attr('55552005'); ?>"></td>
                    </tr>
                    <tr>
                        <th><label for="prefix"><?php esc_html_e('Prefix účtu (nepovinné)', 'qr-darovaci-formular'); ?></label></th>
                        <td><input name="prefix" type="text" id="prefix" inputmode="numeric" pattern="[0-9 ]{0,8}" class="regular-text" placeholder="<?php echo esc_attr('19'); ?>"></td>
                    </tr>
                    <tr>
                        <th><label for="bank_code"><?php esc_html_e('Kód banky', 'qr-darovaci-formular'); ?></label></th>
                        <td><input name="bank_code" type="text" id="bank_code" required inputmode="numeric" pattern="[0-9]{4}" class="regular-text" placeholder="<?php echo esc_attr('2010'); ?>"></td>
                    </tr>
                    <tr>
                        <th><label for="notes"><?php esc_html_e('Poznámky (jedna na řádek, použijte', 'qr-darovaci-formular'); ?> <code>{{jmeno}}</code> <?php esc_html_e('pro jméno dárce)', 'qr-darovaci-formular'); ?></label></th>
                        <td><textarea name="notes" id="notes" rows="5" class="large-text"></textarea></td>
                    </tr>
                </table>
                <?php submit_button(esc_html__('Přidat účet', 'qr-darovaci-formular')); ?>
            </form>

            <hr>
            <h2>🫶 <?php esc_html_e('Poděkování', 'qr-darovaci-formular'); ?></h2>
            <p><?php echo wp_kses(
                __('Plugin obsahuje <a href="https://github.com/davidshimjs/qrcodejs" target="_blank" rel="noopener noreferrer">qrcode.js od davidshimjs</a>.', 'qr-darovaci-formular'),
                ['a' => ['href' => [], 'target' => [], 'rel' => []]]
            ); ?></p>
        </div>
        <?php
    }

    public function handle_add_account() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Nemáte oprávnění.', 'qr-darovaci-formular'));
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

        $error = $name === '' ? __('Vyplňte jméno účtu.', 'qr-darovaci-formular') : self::account_error($prefix, $account, $bank_code);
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
        $this->redirect_with_notice(__('Účet byl přidán.', 'qr-darovaci-formular'), 'success');
    }

    public function handle_delete_account() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Nemáte oprávnění.', 'qr-darovaci-formular'));
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- klíč je součástí nonce ověřeného na dalším řádku.
        $key = isset($_POST['key']) ? absint($_POST['key']) : -1;
        check_admin_referer('qrdf_delete_account_' . $key);

        $accounts = $this->get_accounts();
        if (!isset($accounts[$key])) {
            $this->redirect_with_notice(__('Účet nebyl nalezen.', 'qr-darovaci-formular'), 'error');
        }
        unset($accounts[$key]);
        update_option($this->option_name, array_values($accounts));
        $this->redirect_with_notice(__('Účet byl smazán.', 'qr-darovaci-formular'), 'success');
    }

    public function register_assets() {
        $url = plugin_dir_url(__FILE__);
        wp_register_style('qrdf-form', $url . 'css/form.css', [], QRDF_VERSION);
        wp_register_script('qrdf-qrcode', $url . 'js/qrcode.min.js', [], '1.0.0', true);
        wp_register_script('qrdf-form', $url . 'js/form.js', ['qrdf-qrcode'], QRDF_VERSION, true);
        wp_localize_script('qrdf-form', 'qrdfTexts', [
            'scan'    => __('Naskenujte QR kód v bankovní aplikaci:', 'qr-darovaci-formular'),
            'message' => __('Zpráva:', 'qr-darovaci-formular'),
            'error'   => __('QR kód se nepodařilo vytvořit.', 'qr-darovaci-formular'),
        ]);
    }

    public function shortcode($atts) {
        $atts     = shortcode_atts(['ucet' => ''], $atts, 'qr_darovaci_formular');
        $accounts = $this->get_accounts();
        if ($atts['ucet'] !== '') {
            $accounts = ctype_digit((string) $atts['ucet']) && isset($accounts[(int) $atts['ucet']]) ? [$accounts[(int) $atts['ucet']]] : [];
        }

        $public = [];
        foreach ($accounts as $acc) {
            $iban = self::iban((string) ($acc['prefix'] ?? ''), (string) $acc['account'], (string) $acc['bank_code']);
            if ($iban) {
                $public[] = ['name' => $acc['name'], 'iban' => $iban, 'notes' => array_values($acc['notes'] ?? [])];
            }
        }
        if (!$public) {
            return '<p>' . esc_html__('Darovací formulář není zatím nastaven. Kontaktujte správce webu.', 'qr-darovaci-formular') . '</p>';
        }

        wp_enqueue_style('qrdf-form');
        wp_enqueue_script('qrdf-form');
        $single = count($public) === 1;

        ob_start();
        ?>
        <div class="qrdf" data-accounts="<?php echo esc_attr(wp_json_encode($public)); ?>">
            <form class="qrdf-form">
                <select class="qrdf-account" required aria-label="<?php esc_attr_e('Účet', 'qr-darovaci-formular'); ?>"<?php echo $single ? ' hidden' : ''; ?>>
                    <?php if (!$single) : ?>
                        <option value="" disabled selected><?php esc_html_e('Vyberte účet', 'qr-darovaci-formular'); ?></option>
                    <?php endif; ?>
                    <?php foreach ($public as $key => $acc) : ?>
                        <option value="<?php echo esc_attr($key); ?>"><?php echo esc_html($acc['name']); ?></option>
                    <?php endforeach; ?>
                </select>
                <select class="qrdf-note" required disabled aria-label="<?php esc_attr_e('Poznámka', 'qr-darovaci-formular'); ?>">
                    <option value="" disabled selected><?php esc_html_e('Vyberte poznámku', 'qr-darovaci-formular'); ?></option>
                </select>
                <input type="text" class="qrdf-name" required autocomplete="name" aria-label="<?php esc_attr_e('Jméno a příjmení', 'qr-darovaci-formular'); ?>" placeholder="<?php esc_attr_e('Jméno a příjmení', 'qr-darovaci-formular'); ?>">
                <input type="number" class="qrdf-amount" required min="1" max="9999999" aria-label="<?php esc_attr_e('Částka (Kč)', 'qr-darovaci-formular'); ?>" placeholder="<?php esc_attr_e('Částka (Kč)', 'qr-darovaci-formular'); ?>">
                <button type="submit"><?php esc_html_e('Vygenerovat QR kód', 'qr-darovaci-formular'); ?></button>
            </form>
            <div class="qrdf-output" aria-live="polite"></div>
        </div>
        <?php
        return ob_get_clean();
    }
}

new QR_Darovaci_Formular();
