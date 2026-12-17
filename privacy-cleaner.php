<?php
/**
 * WooCommerce Personal Data Cleaner (Privacy Cleaner)
 * Automates customer PII scrubbing with encrypted off-site backups (Email, Google Sheets,
 * Discord, Telegram), safe backup-before-scrub gating, and manual/cron controls.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// -----------------------------------------------------------------------------
// 1. INITIALIZATION & SETTINGS
// -----------------------------------------------------------------------------
add_action( 'admin_menu', 'clean_add_menu' );
function clean_add_menu() {
    add_management_page(
        'Info To Clean',
        'Privacy Cleaner',
        'manage_woocommerce',
        'cleaner-settings',
        'clean_ui_settings_page'
    );
}

add_filter( 'option_page_capability_clean_group', 'clean_settings_capability' );
function clean_settings_capability() {
    return 'manage_woocommerce';
}

add_action( 'admin_init', 'clean_register_settings' );
function clean_register_settings() {
    register_setting( 'clean_group', 'clean_statuses', [ 'sanitize_callback' => 'clean_sanitize_statuses' ] );
    register_setting( 'clean_group', 'clean_interval', [ 'sanitize_callback' => 'clean_sanitize_interval' ] );
    register_setting( 'clean_group', 'clean_order_age', [ 'sanitize_callback' => 'absint' ] );

    // Fields
    register_setting( 'clean_group', 'clean_remove_names', [ 'sanitize_callback' => 'clean_sanitize_checkbox' ] );
    register_setting( 'clean_group', 'clean_remove_addresses', [ 'sanitize_callback' => 'clean_sanitize_checkbox' ] );
    register_setting( 'clean_group', 'clean_remove_phone', [ 'sanitize_callback' => 'clean_sanitize_checkbox' ] );
    register_setting( 'clean_group', 'clean_remove_email', [ 'sanitize_callback' => 'clean_sanitize_checkbox' ] );
    register_setting( 'clean_group', 'clean_remove_company', [ 'sanitize_callback' => 'clean_sanitize_checkbox' ] );
    register_setting( 'clean_group', 'clean_drop_ips', [ 'sanitize_callback' => 'clean_sanitize_checkbox' ] );
    register_setting( 'clean_group', 'clean_remove_notes', [ 'sanitize_callback' => 'clean_sanitize_checkbox' ] );

    // Backups
    register_setting( 'clean_group', 'clean_backup_email', [ 'sanitize_callback' => 'clean_sanitize_email_setting' ] );
    register_setting( 'clean_group', 'clean_backup_webhook', [ 'sanitize_callback' => 'clean_sanitize_url_setting' ] );
    register_setting( 'clean_group', 'clean_backup_discord', [ 'sanitize_callback' => 'clean_sanitize_url_setting' ] );
    register_setting( 'clean_group', 'clean_backup_telegram_token', [ 'sanitize_callback' => 'clean_sanitize_telegram_token' ] );
    register_setting( 'clean_group', 'clean_backup_telegram_chat', [ 'sanitize_callback' => 'sanitize_text_field' ] );
    register_setting( 'clean_group', 'clean_backup_zip_password', [ 'sanitize_callback' => 'clean_sanitize_zip_password' ] );
}

function clean_sanitize_checkbox( $value ) {
    return ( $value === 'yes' || $value === '1' || $value === true ) ? 'yes' : 'no';
}

function clean_sanitize_statuses( $value ) {
    if ( ! is_array( $value ) ) {
        return [];
    }
    $clean = [];
    foreach ( $value as $slug ) {
        $key = sanitize_key( str_replace( 'wc-', '', (string) $slug ) );
        if ( $key !== '' ) {
            $clean[] = $key;
        }
    }
    return array_values( array_unique( $clean ) );
}

function clean_sanitize_interval( $value ) {
    $value = sanitize_key( (string) $value );
    return in_array( $value, [ 'daily', 'weekly', 'disabled' ], true ) ? $value : 'weekly';
}

function clean_sanitize_email_setting( $value ) {
    $value = trim( (string) $value );
    if ( $value === '' ) {
        return '';
    }
    $email = sanitize_email( $value );
    if ( ! is_email( $email ) ) {
        add_settings_error( 'clean_backup_email', 'invalid_email', 'Email Backup must be a valid email address.', 'error' );
        return get_option( 'clean_backup_email', '' );
    }
    return $email;
}

function clean_sanitize_url_setting( $value ) {
    $value = trim( (string) $value );
    if ( $value === '' ) {
        return '';
    }
    if ( ! wp_http_validate_url( $value ) ) {
        add_settings_error( 'clean_group', 'invalid_url', 'One of the webhook URLs is invalid and was ignored.', 'error' );
        return '';
    }
    return esc_url_raw( $value );
}

function clean_sanitize_telegram_token( $value ) {
    return preg_replace( '/[^a-zA-Z0-9:_-]/', '', trim( (string) $value ) );
}

function clean_sanitize_zip_password( $value ) {
    $value = str_replace( [ "\r", "\n", "\0" ], '', (string) $value );
    if ( $value === '' ) {
        return '';
    }
    if ( strlen( $value ) < 20 ) {
        add_settings_error(
            'clean_backup_zip_password',
            'zip_pass_too_short',
            'Archive encryption password must be at least 20 characters (or left blank). Previous value kept.',
            'error'
        );
        return get_option( 'clean_backup_zip_password', '' );
    }
    return $value;
}

add_action( 'admin_footer', 'clean_add_orders_page_shortcut' );
function clean_add_orders_page_shortcut() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        return;
    }
    $screen = get_current_screen();
    if ( $screen && ( $screen->id === 'edit-shop_order' || $screen->id === 'woocommerce_page_wc-orders' ) ) {
        $target_url = esc_url( admin_url( 'tools.php?page=cleaner-settings' ) );
        ?>
        <script type="text/javascript">
            document.addEventListener("DOMContentLoaded", function() {
                var headerWrap = document.querySelector('.wrap h1');
                if (headerWrap) {
                    var shortcutBtn = document.createElement('a');
                    shortcutBtn.href = '<?php echo $target_url; ?>';
                    shortcutBtn.className = 'page-title-action';
                    shortcutBtn.style.cssText = 'background: #141414; color: #a855f7; border: 1px solid #a855f7; box-shadow: 0 0 5px rgba(168, 85, 247, 0.3); margin-left:10px; padding: 4px 8px; border-radius: 4px; text-decoration: none;';
                    shortcutBtn.textContent = '🛡️ Privacy Scrubber';
                    headerWrap.parentNode.insertBefore(shortcutBtn, headerWrap.nextSibling);
                }
            });
        </script>
        <?php
    }
}

// -----------------------------------------------------------------------------
// 2. DARK UI SETTINGS DASHBOARD
// -----------------------------------------------------------------------------
function clean_render_run_notice( $title, $report, $accent_color ) {
    $has_errors   = ! empty( $report['errors'] );
    $border_color = $has_errors ? '#ef4444' : $accent_color;
    $notice_class = $has_errors ? 'notice-warning' : 'notice-success';

    $html  = '<div class="notice ' . esc_attr( $notice_class ) . ' is-dismissible" style="background: #1a1a1a; border-left-color: ' . esc_attr( $border_color ) . '; color: #fff; padding: 12px 15px;">';
    $html .= '<p style="margin: 0 0 6px 0;"><strong>' . esc_html( $title ) . '</strong></p>';

    if ( ! empty( $report['summary'] ) ) {
        $html .= '<p style="margin: 0 0 6px 0; color: #d4d4d4;">' . esc_html( $report['summary'] ) . '</p>';
    }

    if ( ! empty( $report['details'] ) ) {
        $html .= '<ul style="margin: 4px 0 0 18px; list-style: disc; color: #10b981;">';
        foreach ( $report['details'] as $line ) {
            $html .= '<li>' . esc_html( $line ) . '</li>';
        }
        $html .= '</ul>';
    }

    if ( $has_errors ) {
        $html .= '<ul style="margin: 6px 0 0 18px; list-style: disc; color: #f87171;">';
        foreach ( $report['errors'] as $err ) {
            $html .= '<li>' . esc_html( $err ) . '</li>';
        }
        $html .= '</ul>';
    }

    $html .= '</div>';
    return $html;
}

function clean_ui_settings_page() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        wp_die( esc_html__( 'You do not have permission to access this page.' ) );
    }

    $action_notice = '';

    // Nonce-protected reset for First Run button
    if ( isset( $_GET['reset_first_run'] ) && check_admin_referer( 'clean_reset_first_run' ) ) {
        delete_option( 'clean_first_run_executed' );
        $action_notice = '<div class="notice notice-info is-dismissible" style="background: #1a1a1a; border-left-color: #0ea5e9; color: #fff;"><p>First Run button unhidden.</p></div>';
    }

    if ( isset( $_POST['clean_manual_trigger'] ) && check_admin_referer( 'clean_run_now_nonce' ) ) {
        $report        = clean_purge_engine( true, 500 );
        $action_notice = clean_render_run_notice( 'Purge & Backup finished.', $report, '#a855f7' );
    } elseif ( isset( $_POST['clean_manual_backup_trigger'] ) && check_admin_referer( 'clean_run_now_nonce' ) ) {
        $report        = clean_purge_engine( false, 500 );
        $action_notice = clean_render_run_notice( 'Backup-Only (500 limit) finished. No data was deleted.', $report, '#3b82f6' );
    } elseif ( isset( $_POST['clean_manual_backup_all'] ) && check_admin_referer( 'clean_run_now_nonce' ) ) {
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( 0 );
        }
        $report = clean_purge_engine( false, -1 );
        if ( empty( $report['errors'] ) ) {
            update_option( 'clean_first_run_executed', 'yes' );
        }
        $action_notice = clean_render_run_notice( 'First Run (All Orders) Backup finished. No data was deleted.', $report, '#0ea5e9' );
    } elseif ( isset( $_POST['clean_test_integrations'] ) && check_admin_referer( 'clean_run_now_nonce' ) ) {
        $report        = clean_run_test_integrations();
        $action_notice = clean_render_run_notice( 'Integration Test Results:', $report, '#10b981' );
    }

    $current_statuses = get_option( 'clean_statuses', [ 'completed' ] );
    if ( ! is_array( $current_statuses ) ) {
        $current_statuses = [];
    }

    $interval          = get_option( 'clean_interval', 'weekly' );
    $order_age         = get_option( 'clean_order_age', '30' );
    $remove_names      = get_option( 'clean_remove_names', 'yes' );
    $remove_addresses  = get_option( 'clean_remove_addresses', 'yes' );
    $remove_phone      = get_option( 'clean_remove_phone', 'yes' );
    $remove_email      = get_option( 'clean_remove_email', 'no' );
    $remove_company    = get_option( 'clean_remove_company', 'yes' );
    $remove_notes      = get_option( 'clean_remove_notes', 'no' );
    $drop_ips          = get_option( 'clean_drop_ips', 'yes' );
    $backup_email      = get_option( 'clean_backup_email', '' );
    $backup_webhook    = get_option( 'clean_backup_webhook', '' );
    $backup_discord    = get_option( 'clean_backup_discord', '' );
    $backup_tele_token = get_option( 'clean_backup_telegram_token', '' );
    $backup_tele_chat  = get_option( 'clean_backup_telegram_chat', '' );
    $zip_pass          = get_option( 'clean_backup_zip_password', '' );
    $wc_statuses       = function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : [];
    $reset_url         = wp_nonce_url( admin_url( 'tools.php?page=cleaner-settings&reset_first_run=1' ), 'clean_reset_first_run' );
    ?>

    <style>
        .clean-dark-wrap { background-color: #121212; color: #e0e0e0; padding: 30px; border-radius: 10px; box-shadow: 0 8px 15px rgba(0,0,0,0.4); max-width: 850px; margin-top: 20px; font-family: sans-serif; }
        .clean-dark-wrap h1 { color: #ffffff; font-size: 24px; font-weight: 600; margin-bottom: 5px; }
        .clean-dark-wrap h2 { color: #a855f7; font-weight: 500; border-bottom: 1px solid #333; padding-bottom: 10px; margin-bottom: 20px; margin-top: 30px; }
        .clean-dark-wrap .form-table th { color: #b3b3b3; font-weight: 600; }
        .clean-dark-wrap .description { color: #888; font-style: italic; }
        .clean-dark-wrap input[type="text"], .clean-dark-wrap input[type="number"], .clean-dark-wrap input[type="password"], .clean-dark-wrap input[type="email"], .clean-dark-wrap select, .clean-dark-wrap input[type="checkbox"] { background-color: #1e1e1e; color: #fff; border: 1px solid #444; border-radius: 4px; }
        .clean-dark-wrap input[type="text"], .clean-dark-wrap input[type="password"], .clean-dark-wrap input[type="email"] { width: 100%; max-width: 400px; padding: 5px; }
        .clean-dark-wrap input[type="checkbox"]:checked { background-color: #a855f7; border-color: #a855f7; }
        .clean-dark-wrap input[type="checkbox"]:checked::before { filter: invert(1); }
        .clean-btn-primary { background: #a855f7 !important; border-color: #9333ea !important; color: #fff !important; text-shadow: none !important; box-shadow: 0 2px 4px rgba(168, 85, 247, 0.4) !important; padding: 5px 20px !important; border-radius: 5px !important; }
        .clean-btn-secondary { background: #3b82f6 !important; border-color: #2563eb !important; color: #fff !important; text-shadow: none !important; box-shadow: 0 2px 4px rgba(59, 130, 246, 0.4) !important; padding: 5px 20px !important; border-radius: 5px !important; }
        .clean-btn-success { background: #10b981 !important; border-color: #059669 !important; color: #fff !important; text-shadow: none !important; box-shadow: 0 2px 4px rgba(16, 185, 129, 0.4) !important; padding: 5px 20px !important; border-radius: 5px !important; }
        .clean-card-dark { background: #1a1a1a; border: 1px solid #333; border-radius: 8px; padding: 25px; margin-top: 30px; }
        .clean-btn-danger { background: transparent !important; border: 1px solid #ef4444 !important; color: #ef4444 !important; border-radius: 5px !important; }
        .clean-btn-danger:hover { background: #ef4444 !important; color: #fff !important; }
        .clean-dark-wrap .notice { background: #1a1a1a; color: #fff; }
    </style>

    <script>
        function generateSecurePassword() {
            const chars = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789";
            const length = 24;
            const maxValid = Math.floor(0x100000000 / chars.length) * chars.length;
            let password = "";
            const buf = new Uint32Array(1);
            while (password.length < length) {
                window.crypto.getRandomValues(buf);
                if (buf[0] < maxValid) {
                    password += chars[buf[0] % chars.length];
                }
            }
            const passField = document.getElementById('clean_zip_pass');
            passField.value = password;
            passField.type = 'text';
        }

        function toggleField(fieldId) {
            const field = document.getElementById(fieldId);
            field.type = field.type === 'password' ? 'text' : 'password';
        }
    </script>

    <div class="wrap">
        <div class="clean-dark-wrap">
            <h1>🛡️ Personal Data Cleaner</h1>
            <p style="color:#aaa; margin-top:0;">Automates Personal data removal while retaining encrypted off-site records.</p>
            <?php settings_errors(); ?>
            <?php echo $action_notice; ?>

            <form method="post" action="options.php">
                <?php settings_fields( 'clean_group' ); ?>

                <h2>1. Secure Off-Site Backup</h2>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="clean_backup_email">Email Backup</label></th>
                        <td>
                            <input type="email" id="clean_backup_email" name="clean_backup_email" value="<?php echo esc_attr( $backup_email ); ?>" placeholder="admin@yoursite.com" />
                            <p class="description">Sends the ZIP archive to this email address.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="clean_gs_webhook">Google Sheets Webhook URL</label></th>
                        <td>
                            <div style="display: flex; gap: 8px; align-items: center; max-width: 450px;">
                                <input type="password" id="clean_gs_webhook" name="clean_backup_webhook" value="<?php echo esc_attr( $backup_webhook ); ?>" autocomplete="new-password" placeholder="https://script.google.com/macros/s/.../exec" />
                                <button type="button" onclick="toggleField('clean_gs_webhook')" style="background: transparent; border: none; font-size: 18px; cursor: pointer; color: #aaa;" title="Show/Hide">👁️</button>
                            </div>
                            <p class="description">Secure POST endpoint. Safely appends rows to a spreadsheet.</p>

                            <details style="margin-top: 12px; background: #1a1a1a; padding: 12px; border-radius: 6px; border: 1px solid #333;">
                                <summary style="cursor: pointer; color: #a855f7; font-weight: 600; outline: none; user-select: none;">👉 How to setup the Google Sheets Webhook</summary>
                                <div style="margin-top: 12px; font-size: 13px; color: #ccc;">
                                    <ol style="margin-left: 20px; margin-bottom: 12px; padding-left: 0;">
                                        <li style="margin-bottom: 4px;">Go to Google Drive and create a new blank Google Sheet.</li>
                                        <li style="margin-bottom: 4px;">In the top menu, click <strong>Extensions &gt; Apps Script</strong>.</li>
                                        <li style="margin-bottom: 4px;">Delete the default code and paste the script below into the editor.</li>
                                        <li style="margin-bottom: 4px;">Click <strong>Deploy &gt; New deployment</strong> in the top right.</li>
                                        <li style="margin-bottom: 4px;">Click the gear icon next to "Select type" and choose <strong>Web app</strong>.</li>
                                        <li style="margin-bottom: 4px;">Set "Execute as" to <strong>Me</strong> and "Who has access" to <strong>Anyone</strong>.</li>
                                        <li style="margin-bottom: 4px;">Click <strong>Deploy</strong>, authorize the permissions, and copy the <strong>Web App URL</strong> into the field above.</li>
                                    </ol>
                                    <textarea readonly style="width: 100%; height: 210px; background: #121212; color: #a855f7; border: 1px solid #444; border-radius: 4px; padding: 10px; font-family: monospace; font-size: 12px; resize: vertical;" onclick="this.select();">
function doPost(e) {
  var lock = LockService.getScriptLock();
  lock.waitLock(30000);
  try {
    var sheet = SpreadsheetApp.getActiveSpreadsheet().getActiveSheet();
    var data = JSON.parse(e.postData.contents);
    if (sheet.getLastRow() === 0) {
      sheet.appendRow(["Order ID", "Date", "First Name", "Last Name", "Email", "Phone", "Address", "City", "State", "Zip", "Total"]);
    }
    if (Array.isArray(data) && data.length > 0) {
      var rows = data.map(function(o) {
        return [o.id, o.date, o.first_name, o.last_name, o.email, o.phone, o.address, o.city, o.state, o.postcode, o.total];
      });
      sheet.getRange(sheet.getLastRow() + 1, 1, rows.length, rows[0].length).setValues(rows);
    }
    return ContentService.createTextOutput(JSON.stringify({"status": "success"})).setMimeType(ContentService.MimeType.JSON);
  } catch (error) {
    return ContentService.createTextOutput(JSON.stringify({"status": "error", "message": error.toString()})).setMimeType(ContentService.MimeType.JSON);
  } finally {
    lock.releaseLock();
  }
}
                                    </textarea>
                                </div>
                            </details>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="clean_discord_webhook">Discord Webhook Alerts</label></th>
                        <td>
                            <p style="color: #ef4444; font-weight: bold; margin-top: 0; margin-bottom: 5px;">⚠️ WARNING: Ensure this webhook points to a strictly PRIVATE channel.</p>
                            <div style="display: flex; gap: 8px; align-items: center; max-width: 450px;">
                                <input type="password" id="clean_discord_webhook" name="clean_backup_discord" value="<?php echo esc_attr( $backup_discord ); ?>" autocomplete="new-password" placeholder="https://discord.com/api/webhooks/..." />
                                <button type="button" onclick="toggleField('clean_discord_webhook')" style="background: transparent; border: none; font-size: 18px; cursor: pointer; color: #aaa;" title="Show/Hide">👁️</button>
                            </div>
                            <p class="description">Uploads the ZIP archive directly to your Discord channel.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="clean_tele_token">Telegram Bot Alerts</label></th>
                        <td>
                            <div style="display: flex; gap: 8px; align-items: center; max-width: 450px; margin-bottom: 8px;">
                                <input type="password" id="clean_tele_token" name="clean_backup_telegram_token" value="<?php echo esc_attr( $backup_tele_token ); ?>" autocomplete="new-password" placeholder="Bot Token (e.g., 123456:ABCdef...)" />
                                <button type="button" onclick="toggleField('clean_tele_token')" style="background: transparent; border: none; font-size: 18px; cursor: pointer; color: #aaa;" title="Show/Hide">👁️</button>
                            </div>
                            <div style="display: flex; gap: 8px; align-items: center; max-width: 450px;">
                                <input type="password" id="clean_tele_chat" name="clean_backup_telegram_chat" value="<?php echo esc_attr( $backup_tele_chat ); ?>" autocomplete="new-password" placeholder="Chat ID (e.g., -1001234567)" />
                                <button type="button" onclick="toggleField('clean_tele_chat')" style="background: transparent; border: none; font-size: 18px; cursor: pointer; color: #aaa;" title="Show/Hide">👁️</button>
                            </div>
                            <p class="description">Uploads the ZIP archive directly to a private Telegram chat.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="clean_zip_pass">Archive Encryption (AES-256)</label></th>
                        <td>
                            <div style="display: flex; gap: 8px; align-items: center; max-width: 450px;">
                                <input type="password" id="clean_zip_pass" name="clean_backup_zip_password" value="<?php echo esc_attr( $zip_pass ); ?>" autocomplete="new-password" placeholder="Leave blank for no password..." minlength="20" />
                                <button type="button" onclick="generateSecurePassword()" style="background: #1a1a1a; color: #a855f7; border: 1px solid #a855f7; padding: 4px 12px; border-radius: 4px; cursor: pointer; font-weight: 600; transition: all 0.2s ease;">Generate</button>
                                <button type="button" onclick="toggleField('clean_zip_pass')" style="background: transparent; border: none; font-size: 18px; cursor: pointer; color: #aaa;" title="Show/Hide">👁️</button>
                            </div>
                            <p class="description" style="color: #a855f7; margin-top: 8px;">
                                Must be at least <strong>20 characters</strong> long. If set, unencrypted fallback is blocked for safety.
                            </p>
                        </td>
                    </tr>
                </table>

                <h2>2. Data Cleaning Selection</h2>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row">Target Data Fields</th>
                        <td>
                            <label style="display:block; margin-bottom: 8px; cursor:pointer;"><input type="checkbox" name="clean_remove_names" value="yes" <?php checked( $remove_names, 'yes' ); ?> /> <strong>Names:</strong> First &amp; Last Names.</label>
                            <label style="display:block; margin-bottom: 8px; cursor:pointer;"><input type="checkbox" name="clean_remove_addresses" value="yes" <?php checked( $remove_addresses, 'yes' ); ?> /> <strong>Addresses:</strong> Street, City, State, &amp; ZIP.</label>
                            <label style="display:block; margin-bottom: 8px; cursor:pointer;"><input type="checkbox" name="clean_remove_phone" value="yes" <?php checked( $remove_phone, 'yes' ); ?> /> <strong>Phone:</strong> Billing &amp; shipping phone numbers.</label>
                            <label style="display:block; margin-bottom: 8px; cursor:pointer;"><input type="checkbox" name="clean_remove_email" value="yes" <?php checked( $remove_email, 'yes' ); ?> /> <strong>Email:</strong> Customer email (Warning: breaks review verification).</label>
                            <label style="display:block; margin-bottom: 8px; cursor:pointer;"><input type="checkbox" name="clean_remove_company" value="yes" <?php checked( $remove_company, 'yes' ); ?> /> <strong>Company:</strong> Business names.</label>
                            <label style="display:block; margin-bottom: 8px; cursor:pointer;"><input type="checkbox" name="clean_remove_notes" value="yes" <?php checked( $remove_notes, 'yes' ); ?> /> <strong>Notes:</strong> Customer checkout notes &amp; order notes.</label>
                            <label style="display:block; margin-bottom: 8px; cursor:pointer;"><input type="checkbox" name="clean_drop_ips" value="yes" <?php checked( $drop_ips, 'yes' ); ?> /> <strong>Network:</strong> Clean IPs &amp; user-agent tags.</label>
                        </td>
                    </tr>
                </table>

                <h2>3. Automation &amp; Target Rules</h2>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row">Target Order Statuses</th>
                        <td>
                            <fieldset>
                                <?php foreach ( $wc_statuses as $status_key => $status_label ) :
                                    $clean_key = str_replace( 'wc-', '', $status_key );
                                    $checked   = in_array( $clean_key, $current_statuses, true ) ? 'checked="checked"' : '';
                                ?>
                                    <label style="display:block; margin-bottom: 8px; cursor:pointer;">
                                        <input type="checkbox" name="clean_statuses[]" value="<?php echo esc_attr( $clean_key ); ?>" <?php echo $checked; ?> /> <?php echo esc_html( $status_label ); ?>
                                    </label>
                                <?php endforeach; ?>
                            </fieldset>
                            <p class="description">Applies to both scheduled runs and manual buttons below.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="clean_order_age">Retention Period (Days)</label></th>
                        <td>
                            <input type="number" id="clean_order_age" name="clean_order_age" value="<?php echo esc_attr( $order_age ); ?>" min="0" style="width: 80px; padding: 5px;" />
                            <p class="description">Only target orders that are strictly older than this many days (0 = all ages).</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="clean_interval">Execution Schedule</label></th>
                        <td>
                            <select name="clean_interval" id="clean_interval">
                                <option value="daily" <?php selected( $interval, 'daily' ); ?>>Run Daily</option>
                                <option value="weekly" <?php selected( $interval, 'weekly' ); ?>>Run Weekly</option>
                                <option value="disabled" <?php selected( $interval, 'disabled' ); ?>>Disabled (Manual Only)</option>
                            </select>
                            <?php
                            $next_run = wp_next_scheduled( 'clean_cron_hook' );
                            if ( $interval !== 'disabled' && $next_run ) {
                                echo '<p class="description">Next scheduled run: ' . esc_html( wp_date( 'Y-m-d H:i:s T', $next_run ) ) . '</p>';
                            } else {
                                echo '<p class="description">Automatic background scheduling is disabled. Manual triggers still work.</p>';
                            }
                            ?>
                        </td>
                    </tr>
                </table>

                <p class="submit"><?php submit_button( 'Save Configuration', 'clean-btn-primary', 'submit', false ); ?></p>
            </form>

            <div class="clean-card-dark">
                <h2 style="color: #ef4444; border-bottom-color: #440000; margin-top:0;">Manual Override Engine</h2>
                <p>Execute scripts manually. Processes up to 500 un-scrubbed orders per click (unless First Run is used). If any configured backup fails, un-backed-up orders will <strong>not</strong> be scrubbed.</p>
                <form method="post" action="" style="display: flex; gap: 15px; margin-top: 15px; flex-wrap: wrap;">
                    <?php wp_nonce_field( 'clean_run_now_nonce' ); ?>
                    <input type="submit" name="clean_test_integrations" class="button clean-btn-success" value="Test API Connections" onclick="return confirm('This will send a fake test order to all configured backups (Sheets, Discord, etc) to verify your credentials. Proceed?');" />
                    <input type="submit" name="clean_manual_backup_trigger" class="button clean-btn-secondary" value="Backup Only (500 limit)" onclick="return confirm('This will generate and send a backup of up to 500 unscrubbed orders without deleting any data. Proceed?');" />
                    <?php if ( get_option( 'clean_first_run_executed', 'no' ) !== 'yes' ) : ?>
                        <input type="submit" name="clean_manual_backup_all" class="button clean-btn-secondary" style="background: #0ea5e9 !important; border-color: #0284c7 !important;" value="First Run: Backup ALL Orders" onclick="return confirm('WARNING: This bypasses the 500 limit and grabs ALL unscrubbed orders matching your criteria. It may take a minute to process on large stores. Proceed?');" />
                    <?php endif; ?>
                    <input type="submit" name="clean_manual_trigger" class="button clean-btn-danger" value="Execute System Purge Now" onclick="return confirm('Warning: This alters the database and permanently scrubs data after backup succeeds. Proceed?');" />
                </form>
                <?php if ( get_option( 'clean_first_run_executed', 'no' ) === 'yes' ) : ?>
                    <p style="font-size: 11px; color: #777; margin-top: 15px;">First run completed. <a href="<?php echo esc_url( $reset_url ); ?>" style="color: #777; text-decoration: underline;">Unhide the First Run button.</a></p>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php
}

// -----------------------------------------------------------------------------
// 3. CRON SCHEDULING
// -----------------------------------------------------------------------------
add_action( 'update_option_clean_interval', 'clean_reschedule_cron', 10, 2 );
function clean_reschedule_cron( $old_value, $new_value ) {
    wp_clear_scheduled_hook( 'clean_cron_hook' );
    if ( $new_value !== 'disabled' ) {
        // Delay first run by 1 hour so saving settings never triggers an immediate surprise scrub
        wp_schedule_event( time() + HOUR_IN_SECONDS, $new_value, 'clean_cron_hook' );
    }
}

add_action( 'init', 'clean_snippet_cron_setup' );
function clean_snippet_cron_setup() {
    $interval = get_option( 'clean_interval', 'weekly' );
    if ( $interval !== 'disabled' && ! wp_next_scheduled( 'clean_cron_hook' ) ) {
        wp_schedule_event( time() + HOUR_IN_SECONDS, $interval, 'clean_cron_hook' );
    }
}

add_action( 'clean_cron_hook', 'clean_purge_engine' );

// -----------------------------------------------------------------------------
// 4. SHARED HELPERS (TEMP DIR, LOGGING, ARCHIVE, DISPATCH, SCRUBBING)
// -----------------------------------------------------------------------------
function clean_log_error( $message ) {
    if ( function_exists( 'wc_get_logger' ) ) {
        wc_get_logger()->error( $message, [ 'source' => 'cw-privacy-cleaner' ] );
    }
}

function clean_get_private_temp_dir() {
    $sys_tmp = sys_get_temp_dir();
    if ( ! empty( $sys_tmp ) && is_dir( $sys_tmp ) && wp_is_writable( $sys_tmp ) ) {
        return trailingslashit( $sys_tmp );
    }

    // Fallback to a locked-down subdirectory inside uploads
    $upload_dir  = wp_upload_dir();
    $private_dir = trailingslashit( $upload_dir['basedir'] ) . 'cw-privacy-tmp/';
    if ( ! is_dir( $private_dir ) ) {
        wp_mkdir_p( $private_dir );
    }

    $htaccess = $private_dir . '.htaccess';
    if ( ! file_exists( $htaccess ) ) {
        @file_put_contents( $htaccess, "Order deny,allow\nDeny from all\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n" );
    }
    $index = $private_dir . 'index.php';
    if ( ! file_exists( $index ) ) {
        @file_put_contents( $index, "<?php // Silence is golden.\n" );
    }
    $web_config = $private_dir . 'web.config';
    if ( ! file_exists( $web_config ) ) {
        @file_put_contents( $web_config, "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n" );
    }

    return wp_is_writable( $private_dir ) ? $private_dir : new WP_Error( 'tmp_unwritable', 'Could not locate a writable temporary directory for backups.' );
}

function clean_neutralize_spreadsheet_cell( $value ) {
    $str = (string) $value;
    if ( $str !== '' && ! is_numeric( $str ) && preg_match( '/^[=+\-@\t\r]/', $str ) ) {
        return "'" . $str;
    }
    return $str;
}

function clean_is_order_backed_up( $order ) {
    return ( $order->get_meta( '_info_backed_up' ) === 'yes' || $order->get_meta( 'info_backed_up' ) === 'yes' );
}

function clean_get_backup_config() {
    return [
        'email'      => get_option( 'clean_backup_email', '' ),
        'webhook'    => get_option( 'clean_backup_webhook', '' ),
        'discord'    => get_option( 'clean_backup_discord', '' ),
        'tele_token' => get_option( 'clean_backup_telegram_token', '' ),
        'tele_chat'  => get_option( 'clean_backup_telegram_chat', '' ),
        'zip_pass'   => get_option( 'clean_backup_zip_password', '' ),
    ];
}

function clean_get_scrub_config() {
    return [
        'remove_names'     => get_option( 'clean_remove_names', 'yes' ),
        'remove_addresses' => get_option( 'clean_remove_addresses', 'yes' ),
        'remove_phone'     => get_option( 'clean_remove_phone', 'yes' ),
        'remove_email'     => get_option( 'clean_remove_email', 'no' ),
        'remove_company'   => get_option( 'clean_remove_company', 'yes' ),
        'remove_notes'     => get_option( 'clean_remove_notes', 'no' ),
        'drop_ips'         => get_option( 'clean_drop_ips', 'yes' ),
    ];
}

function clean_scrub_single_order( $order, $scrub_cfg ) {
    if ( $scrub_cfg['remove_names'] === 'yes' ) {
        $order->set_billing_first_name( 'Removed' );
        $order->set_billing_last_name( 'Removed' );
        $order->set_shipping_first_name( 'Removed' );
        $order->set_shipping_last_name( 'Removed' );
    }
    if ( $scrub_cfg['remove_company'] === 'yes' ) {
        $order->set_billing_company( '' );
        $order->set_shipping_company( '' );
    }
    if ( $scrub_cfg['remove_addresses'] === 'yes' ) {
        $order->set_billing_address_1( 'Removed' );
        $order->set_billing_address_2( '' );
        $order->set_billing_city( 'Removed' );
        $order->set_billing_state( '' );
        $order->set_billing_postcode( '' );
        $order->set_shipping_address_1( 'Removed' );
        $order->set_shipping_address_2( '' );
        $order->set_shipping_city( 'Removed' );
        $order->set_shipping_state( '' );
        $order->set_shipping_postcode( '' );
    }
    if ( $scrub_cfg['remove_phone'] === 'yes' ) {
        $order->set_billing_phone( '' );
        if ( method_exists( $order, 'set_shipping_phone' ) ) {
            $order->set_shipping_phone( '' );
        }
    }
    if ( $scrub_cfg['remove_email'] === 'yes' ) {
        $order->set_billing_email( 'removed@domain.local' );
    }
    if ( $scrub_cfg['drop_ips'] === 'yes' ) {
        $order->set_customer_ip_address( '0.0.0.0' );
        $order->set_customer_user_agent( 'Removed' );
    }
    if ( $scrub_cfg['remove_notes'] === 'yes' ) {
        $order->set_customer_note( '' );
        $notes = wc_get_order_notes( [ 'order_id' => $order->get_id() ] );
        foreach ( $notes as $note ) {
            wc_delete_order_note( $note->id );
        }
    }

    $order->update_meta_data( '_info_cleaned', 'yes' );
}

function clean_build_archive_from_csv( $csv_path, $zip_path, $zip_pass ) {
    $requires_encryption = ( $zip_pass !== '' );

    if ( ! class_exists( 'ZipArchive' ) ) {
        if ( $requires_encryption ) {
            return new WP_Error( 'zip_missing', 'PHP ZipArchive extension is not available; aborted instead of sending unencrypted PII.' );
        }
        return [ 'path' => $csv_path, 'mime' => 'text/csv' ];
    }

    if ( $requires_encryption && ( strlen( $zip_pass ) < 20 || ! defined( 'ZipArchive::EM_AES_256' ) ) ) {
        return new WP_Error( 'aes_unsupported', 'AES-256 ZIP encryption is unavailable or password is under 20 characters; aborted for safety.' );
    }

    $zip = new ZipArchive();
    if ( $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) !== true ) {
        return new WP_Error( 'zip_open_failed', 'Failed to create backup ZIP archive.' );
    }

    $entry_name = basename( $csv_path );
    if ( ! $zip->addFile( $csv_path, $entry_name ) ) {
        $zip->close();
        return new WP_Error( 'zip_add_failed', 'Failed to add CSV file to ZIP archive.' );
    }

    if ( $requires_encryption ) {
        if ( ! $zip->setEncryptionName( $entry_name, ZipArchive::EM_AES_256, $zip_pass ) ) {
            $zip->close();
            return new WP_Error( 'zip_encrypt_failed', 'Failed to apply AES-256 encryption to ZIP archive; aborted for safety.' );
        }
    }

    if ( ! $zip->close() || ! file_exists( $zip_path ) ) {
        return new WP_Error( 'zip_close_failed', 'Failed to finalize backup ZIP archive.' );
    }

    @chmod( $zip_path, 0600 );
    return [ 'path' => $zip_path, 'mime' => 'application/zip' ];
}

function clean_send_sheets_batch( $webhook_url, $rows ) {
    $response = wp_remote_post( $webhook_url, [
        'headers' => [ 'Content-Type' => 'application/json' ],
        'body'    => wp_json_encode( $rows ),
        'timeout' => 25,
    ] );

    if ( is_wp_error( $response ) ) {
        return new WP_Error( 'sheets_http', 'Google Sheets failed: ' . $response->get_error_message() );
    }

    $code = (int) wp_remote_retrieve_response_code( $response );
    $body = wp_remote_retrieve_body( $response );
    $json = json_decode( $body, true );

    if ( $code < 200 || $code >= 300 ) {
        return new WP_Error( 'sheets_status', sprintf( 'Google Sheets returned HTTP %d.', $code ) );
    }
    if ( is_array( $json ) && isset( $json['status'] ) && $json['status'] !== 'success' ) {
        $msg = isset( $json['message'] ) ? $json['message'] : 'Unknown script error';
        return new WP_Error( 'sheets_script', 'Google Sheets Apps Script error: ' . $msg );
    }

    return true;
}

function clean_build_multipart_body( $boundary, $fields, $file_field, $file_path, $file_mime ) {
    $file_bytes = @file_get_contents( $file_path );
    if ( $file_bytes === false ) {
        return new WP_Error( 'file_read_failed', 'Could not read temporary backup archive.' );
    }

    $payload = '';
    foreach ( $fields as $name => $value ) {
        $payload .= "--{$boundary}\r\n";
        $payload .= 'Content-Disposition: form-data; name="' . $name . "\"\r\n\r\n";
        $payload .= $value . "\r\n";
    }

    $payload .= "--{$boundary}\r\n";
    $payload .= 'Content-Disposition: form-data; name="' . $file_field . '"; filename="' . basename( $file_path ) . "\"\r\n";
    $payload .= "Content-Type: {$file_mime}\r\n\r\n";
    $payload .= $file_bytes . "\r\n";
    $payload .= "--{$boundary}--\r\n";

    return $payload;
}

function clean_dispatch_file_backups( $cfg, $export_file, $export_mime, $action_word ) {
    $details = [];
    $errors  = [];

    // 1. Email
    if ( is_email( $cfg['email'] ) ) {
        $subject = ! empty( $cfg['zip_pass'] ) ? 'Encrypted Data Backup: WooCommerce' : 'Data Backup: WooCommerce';
        $sent    = wp_mail(
            $cfg['email'],
            $subject,
            "Attached is the backup archive for the orders {$action_word} today.",
            '',
            [ $export_file ]
        );
        if ( $sent ) {
            $details[] = 'Email: Backup sent to ' . $cfg['email'];
        } else {
            $errors[] = 'Email: wp_mail() failed to send to ' . $cfg['email'];
        }
    }

    // 2. Discord
    if ( ! empty( $cfg['discord'] ) ) {
        $boundary = wp_generate_password( 24, false, false );
        $body     = clean_build_multipart_body(
            $boundary,
            [ 'payload_json' => wp_json_encode( [ 'content' => "🛡️ **Data Cleaner**\nOrders {$action_word}. Archive attached." ] ) ],
            'files[0]',
            $export_file,
            $export_mime
        );

        if ( is_wp_error( $body ) ) {
            $errors[] = 'Discord: ' . $body->get_error_message();
        } else {
            $res = wp_remote_post( $cfg['discord'], [
                'headers' => [ 'Content-Type' => 'multipart/form-data; boundary=' . $boundary ],
                'body'    => $body,
                'timeout' => 30,
            ] );
            if ( is_wp_error( $res ) ) {
                $errors[] = 'Discord: ' . $res->get_error_message();
            } else {
                $code = (int) wp_remote_retrieve_response_code( $res );
                if ( $code >= 200 && $code < 300 ) {
                    $details[] = 'Discord: Archive uploaded successfully.';
                } else {
                    $errors[] = sprintf( 'Discord: HTTP %d (%s)', $code, wp_strip_all_tags( substr( wp_remote_retrieve_body( $res ), 0, 180 ) ) );
                }
            }
        }
    }

    // 3. Telegram
    if ( ! empty( $cfg['tele_token'] ) && ! empty( $cfg['tele_chat'] ) ) {
        $token    = clean_sanitize_telegram_token( $cfg['tele_token'] );
        $boundary = wp_generate_password( 24, false, false );
        $body     = clean_build_multipart_body(
            $boundary,
            [
                'chat_id' => $cfg['tele_chat'],
                'caption' => "🛡️ Data Cleaner executed.\nOrders {$action_word}.",
            ],
            'document',
            $export_file,
            $export_mime
        );

        if ( is_wp_error( $body ) ) {
            $errors[] = 'Telegram: ' . $body->get_error_message();
        } else {
            $res = wp_remote_post( "https://api.telegram.org/bot{$token}/sendDocument", [
                'headers' => [ 'Content-Type' => 'multipart/form-data; boundary=' . $boundary ],
                'body'    => $body,
                'timeout' => 30,
            ] );
            if ( is_wp_error( $res ) ) {
                $errors[] = 'Telegram: ' . $res->get_error_message();
            } else {
                $code = (int) wp_remote_retrieve_response_code( $res );
                $json = json_decode( wp_remote_retrieve_body( $res ), true );
                if ( $code >= 200 && $code < 300 && ! empty( $json['ok'] ) ) {
                    $details[] = 'Telegram: Archive uploaded successfully.';
                } else {
                    $desc     = isset( $json['description'] ) ? $json['description'] : 'HTTP ' . $code;
                    $errors[] = 'Telegram: ' . $desc;
                }
            }
        }
    }

    return [ 'details' => $details, 'errors' => $errors ];
}

// -----------------------------------------------------------------------------
// 5. BATCH OPTIMIZED ENGINE (BACKUP FIRST, THEN SCRUB)
// -----------------------------------------------------------------------------
function clean_purge_engine( $do_scrub = true, $limit = 500 ) {
    $report = [
        'summary' => '',
        'details' => [],
        'errors'  => [],
    ];

    if ( ! function_exists( 'wc_get_orders' ) ) {
        $report['errors'][] = 'WooCommerce is not active.';
        return $report;
    }

    if ( ! is_bool( $do_scrub ) ) {
        $do_scrub = true;
    }
    $limit = is_numeric( $limit ) ? (int) $limit : 500;

    // Prevent concurrent runs (cron + manual double-click)
    if ( get_transient( 'clean_engine_lock' ) ) {
        $report['errors'][] = 'Another Privacy Cleaner run is already in progress. Try again in a moment.';
        return $report;
    }
    set_transient( 'clean_engine_lock', 1, 10 * MINUTE_IN_SECONDS );

    $csv_path = '';
    $zip_path = '';
    $file     = null;

    try {
        $target_statuses = get_option( 'clean_statuses', [ 'completed' ] );
        $order_age       = absint( get_option( 'clean_order_age', '30' ) );

        if ( empty( $target_statuses ) || ! is_array( $target_statuses ) ) {
            $report['summary'] = 'No target order statuses configured. Nothing processed.';
            return $report;
        }

        $formatted_statuses = array_map( function ( $status ) {
            return strpos( $status, 'wc-' ) === 0 ? $status : 'wc-' . $status;
        }, $target_statuses );

        $backup_cfg = clean_get_backup_config();
        $scrub_cfg  = clean_get_scrub_config();

        $needs_file = (
            is_email( $backup_cfg['email'] ) ||
            ! empty( $backup_cfg['discord'] ) ||
            ( ! empty( $backup_cfg['tele_token'] ) && ! empty( $backup_cfg['tele_chat'] ) )
        );
        $has_sheets = ! empty( $backup_cfg['webhook'] );

        if ( $needs_file ) {
            $tmp_dir = clean_get_private_temp_dir();
            if ( is_wp_error( $tmp_dir ) ) {
                $report['errors'][] = $tmp_dir->get_error_message();
                clean_log_error( $tmp_dir->get_error_message() );
                return $report;
            }

            $rand      = wp_generate_password( 16, false, false );
            $base_name = 'backup_orders_' . gmdate( 'Ymd_His' ) . '_' . $rand;
            $csv_path  = $tmp_dir . $base_name . '.csv';
            $zip_path  = $tmp_dir . $base_name . '.zip';

            $file = @fopen( $csv_path, 'w' );
            if ( ! $file ) {
                $msg                = 'Could not open temporary CSV file for writing.';
                $report['errors'][] = $msg;
                clean_log_error( $msg );
                return $report;
            }
            @chmod( $csv_path, 0600 );
            fputcsv( $file, [ 'Order ID', 'Date', 'First Name', 'Last Name', 'Email', 'Phone', 'Address', 'City', 'State', 'Zip', 'Total' ] );
        }

        $orders_needing_backup   = [];
        $orders_already_backed   = [];
        $sheets_errors           = [];
        $sheets_rows_sent        = 0;
        $eligible_found          = 0;
        $offset                  = 0;
        $chunk_size              = 100;

        // PHASE 1: Read eligible orders (no DB mutations yet so pagination never drifts)
        while ( true ) {
            $args = [
                'type'       => 'shop_order',
                'status'     => $formatted_statuses,
                'limit'      => $chunk_size,
                'offset'     => $offset,
                'return'     => 'ids',
                'orderby'    => 'date',
                'order'      => 'ASC',
                'meta_query' => [
                    'relation' => 'OR',
                    [ 'key' => '_info_cleaned', 'compare' => 'NOT EXISTS' ],
                    [ 'key' => '_info_cleaned', 'value' => 'yes', 'compare' => '!=' ],
                ],
            ];

            if ( $order_age > 0 ) {
                $args['date_created'] = '<' . ( time() - ( $order_age * DAY_IN_SECONDS ) );
            }

            $orders = wc_get_orders( $args );
            if ( empty( $orders ) ) {
                break;
            }

            $sheets_chunk = [];

            foreach ( $orders as $order_id ) {
                if ( $limit !== -1 && $eligible_found >= $limit ) {
                    break 2;
                }

                $order = wc_get_order( $order_id );
                if ( ! $order || $order->get_type() !== 'shop_order' || $order->get_meta( '_info_cleaned' ) === 'yes' ) {
                    continue;
                }

                $is_backed_up = clean_is_order_backed_up( $order );

                if ( ! $is_backed_up ) {
                    $raw_phone = $order->get_billing_phone();
                    $row_data  = [
                        'id'         => clean_neutralize_spreadsheet_cell( $order->get_order_number() ),
                        'date'       => $order->get_date_created() ? $order->get_date_created()->date( 'Y-m-d H:i:s' ) : '',
                        'first_name' => clean_neutralize_spreadsheet_cell( $order->get_billing_first_name() ),
                        'last_name'  => clean_neutralize_spreadsheet_cell( $order->get_billing_last_name() ),
                        'email'      => clean_neutralize_spreadsheet_cell( $order->get_billing_email() ),
                        'phone'      => $raw_phone !== '' ? "'" . ltrim( $raw_phone, "'" ) : '',
                        'address'    => clean_neutralize_spreadsheet_cell( trim( $order->get_billing_address_1() . ' ' . $order->get_billing_address_2() ) ),
                        'city'       => clean_neutralize_spreadsheet_cell( $order->get_billing_city() ),
                        'state'      => clean_neutralize_spreadsheet_cell( $order->get_billing_state() ),
                        'postcode'   => clean_neutralize_spreadsheet_cell( $order->get_billing_postcode() ),
                        'total'      => $order->get_total(),
                    ];

                    if ( $has_sheets ) {
                        $sheets_chunk[] = $row_data;
                    }
                    if ( $needs_file && $file ) {
                        fputcsv( $file, $row_data );
                    }

                    $orders_needing_backup[] = (int) $order_id;
                    $eligible_found++;
                } elseif ( $do_scrub ) {
                    $orders_already_backed[] = (int) $order_id;
                    $eligible_found++;
                }

                unset( $order );
            }

            if ( $has_sheets && ! empty( $sheets_chunk ) ) {
                $sheets_res = clean_send_sheets_batch( $backup_cfg['webhook'], $sheets_chunk );
                if ( is_wp_error( $sheets_res ) ) {
                    $sheets_errors[] = $sheets_res->get_error_message();
                    clean_log_error( $sheets_res->get_error_message() );
                } else {
                    $sheets_rows_sent += count( $sheets_chunk );
                }
            }

            if ( count( $orders ) < $chunk_size ) {
                break;
            }

            $offset += $chunk_size;
            usleep( 250000 );
            if ( function_exists( 'wc_free_memory' ) ) {
                wc_free_memory();
            }
        }

        if ( $file ) {
            fclose( $file );
            $file = null;
        }

        if ( $has_sheets && $sheets_rows_sent > 0 ) {
            $report['details'][] = sprintf( 'Google Sheets: Sent %d order row(s).', $sheets_rows_sent );
        }
        if ( ! empty( $sheets_errors ) ) {
            $report['errors'] = array_merge( $report['errors'], $sheets_errors );
        }

        // PHASE 2: Build archive and dispatch file-based backups BEFORE mutating any order
        $backup_count  = count( $orders_needing_backup );
        $backup_failed = ! empty( $sheets_errors );

        if ( $backup_count > 0 && $needs_file ) {
            $archive = clean_build_archive_from_csv( $csv_path, $zip_path, $backup_cfg['zip_pass'] );
            if ( is_wp_error( $archive ) ) {
                $backup_failed      = true;
                $report['errors'][] = $archive->get_error_message();
                clean_log_error( $archive->get_error_message() );
            } else {
                $planned_scrub = $do_scrub ? ( $backup_count + count( $orders_already_backed ) ) : 0;
                $action_word   = $do_scrub
                    ? "scrubbed ({$planned_scrub}) and backed up ({$backup_count})"
                    : "backed up ({$backup_count} retained)";

                $dispatch          = clean_dispatch_file_backups( $backup_cfg, $archive['path'], $archive['mime'], $action_word );
                $report['details'] = array_merge( $report['details'], $dispatch['details'] );
                if ( ! empty( $dispatch['errors'] ) ) {
                    $backup_failed    = true;
                    $report['errors'] = array_merge( $report['errors'], $dispatch['errors'] );
                    foreach ( $dispatch['errors'] as $err ) {
                        clean_log_error( $err );
                    }
                }
            }
        }

        // PHASE 3: Persist backup flags & scrub orders ONLY if backups succeeded
        $total_marked_backed_up = 0;
        $total_scrubbed         = 0;

        if ( $backup_count > 0 ) {
            if ( ! $backup_failed ) {
                foreach ( $orders_needing_backup as $order_id ) {
                    $order = wc_get_order( $order_id );
                    if ( ! $order ) {
                        continue;
                    }
                    $order->update_meta_data( '_info_backed_up', 'yes' );
                    $total_marked_backed_up++;

                    if ( $do_scrub ) {
                        clean_scrub_single_order( $order, $scrub_cfg );
                        $total_scrubbed++;
                    }

                    $order->save();
                    unset( $order );
                }
            } elseif ( $do_scrub ) {
                $report['errors'][] = sprintf(
                    'Safety halt: %d un-backed-up order(s) were NOT scrubbed because one or more backup destinations failed.',
                    $backup_count
                );
            }
        }

        // Orders already backed up in a prior run can always be scrubbed safely
        if ( $do_scrub && ! empty( $orders_already_backed ) ) {
            foreach ( $orders_already_backed as $order_id ) {
                $order = wc_get_order( $order_id );
                if ( ! $order ) {
                    continue;
                }
                clean_scrub_single_order( $order, $scrub_cfg );
                $order->save();
                $total_scrubbed++;
                unset( $order );
            }
        }

        // Text-only notification when scrubbing previously backed-up orders with no new archive
        if ( $total_marked_backed_up === 0 && $total_scrubbed > 0 ) {
            if ( ! empty( $backup_cfg['discord'] ) ) {
                wp_remote_post( $backup_cfg['discord'], [
                    'headers' => [ 'Content-Type' => 'application/json' ],
                    'body'    => wp_json_encode( [ 'content' => "🛡️ **Data Cleaner**\n`{$total_scrubbed}` previously archived orders were permanently scrubbed today." ] ),
                    'timeout' => 15,
                ] );
            }
            if ( ! empty( $backup_cfg['tele_token'] ) && ! empty( $backup_cfg['tele_chat'] ) ) {
                $token = clean_sanitize_telegram_token( $backup_cfg['tele_token'] );
                wp_remote_post( "https://api.telegram.org/bot{$token}/sendMessage", [
                    'headers' => [ 'Content-Type' => 'application/json' ],
                    'body'    => wp_json_encode( [
                        'chat_id' => $backup_cfg['tele_chat'],
                        'text'    => "🛡️ Data Cleaner executed.\n{$total_scrubbed} previously archived orders were permanently scrubbed.",
                    ] ),
                    'timeout' => 15,
                ] );
            }
        }

        if ( $total_marked_backed_up === 0 && $total_scrubbed === 0 && empty( $report['errors'] ) ) {
            $report['summary'] = 'No eligible orders matched your current status and retention settings.';
        } else {
            $report['summary'] = sprintf(
                'Backed up: %d order(s) | Scrubbed: %d order(s).',
                $total_marked_backed_up,
                $total_scrubbed
            );
        }
    } finally {
        if ( $file ) {
            @fclose( $file );
        }
        if ( $csv_path && file_exists( $csv_path ) ) {
            @unlink( $csv_path );
        }
        if ( $zip_path && file_exists( $zip_path ) ) {
            @unlink( $zip_path );
        }
        delete_transient( 'clean_engine_lock' );
    }

    return $report;
}

// -----------------------------------------------------------------------------
// 6. TEST API CONNECTIONS FUNCTION
// -----------------------------------------------------------------------------
function clean_run_test_integrations() {
    $report     = [ 'summary' => '', 'details' => [], 'errors' => [] ];
    $backup_cfg = clean_get_backup_config();

    $has_sheets = ! empty( $backup_cfg['webhook'] );
    $needs_file = (
        is_email( $backup_cfg['email'] ) ||
        ! empty( $backup_cfg['discord'] ) ||
        ( ! empty( $backup_cfg['tele_token'] ) && ! empty( $backup_cfg['tele_chat'] ) )
    );

    if ( ! $has_sheets && ! $needs_file ) {
        $report['errors'][] = 'No backup destinations are configured yet. Save at least one above first.';
        return $report;
    }

    $backup_payload = [
        [
            'id'         => 'TEST-001',
            'date'       => current_time( 'mysql' ),
            'first_name' => 'John',
            'last_name'  => 'Doe',
            'email'      => 'john.doe@example.com',
            'phone'      => "'+1 (555) 0199",
            'address'    => '123 Privacy St',
            'city'       => 'Secureville',
            'state'      => 'CA',
            'postcode'   => '90210',
            'total'      => '99.99',
        ],
    ];

    if ( $has_sheets ) {
        $sheets_res = clean_send_sheets_batch( $backup_cfg['webhook'], $backup_payload );
        if ( is_wp_error( $sheets_res ) ) {
            $report['errors'][] = $sheets_res->get_error_message();
        } else {
            $report['details'][] = 'Google Sheets: Test row appended successfully.';
        }
    }

    if ( $needs_file ) {
        $csv_path = '';
        $zip_path = '';

        try {
            $tmp_dir = clean_get_private_temp_dir();
            if ( is_wp_error( $tmp_dir ) ) {
                $report['errors'][] = $tmp_dir->get_error_message();
                return $report;
            }

            $rand      = wp_generate_password( 16, false, false );
            $base_name = 'test_backup_orders_' . gmdate( 'Ymd_His' ) . '_' . $rand;
            $csv_path  = $tmp_dir . $base_name . '.csv';
            $zip_path  = $tmp_dir . $base_name . '.zip';

            $file = @fopen( $csv_path, 'w' );
            if ( ! $file ) {
                $report['errors'][] = 'Could not create temporary test CSV file.';
                return $report;
            }
            @chmod( $csv_path, 0600 );
            fputcsv( $file, [ 'Order ID', 'Date', 'First Name', 'Last Name', 'Email', 'Phone', 'Address', 'City', 'State', 'Zip', 'Total' ] );
            foreach ( $backup_payload as $row ) {
                fputcsv( $file, $row );
            }
            fclose( $file );

            $archive = clean_build_archive_from_csv( $csv_path, $zip_path, $backup_cfg['zip_pass'] );
            if ( is_wp_error( $archive ) ) {
                $report['errors'][] = $archive->get_error_message();
            } else {
                $dispatch          = clean_dispatch_file_backups( $backup_cfg, $archive['path'], $archive['mime'], 'TESTED (Dummy Data)' );
                $report['details'] = array_merge( $report['details'], $dispatch['details'] );
                $report['errors']  = array_merge( $report['errors'], $dispatch['errors'] );
            }
        } finally {
            if ( $csv_path && file_exists( $csv_path ) ) {
                @unlink( $csv_path );
            }
            if ( $zip_path && file_exists( $zip_path ) ) {
                @unlink( $zip_path );
            }
        }
    }

    $report['summary'] = empty( $report['errors'] )
        ? 'All configured backup channels succeeded.'
        : 'One or more backup channels reported an error.';

    return $report;
}

// -----------------------------------------------------------------------------
// 7. SINGLE ORDER UI (QUICK SCRUB ONLY)
// -----------------------------------------------------------------------------
add_filter( 'woocommerce_order_actions', 'clean_ui_manual_action', 10, 2 );
function clean_ui_manual_action( $actions, $order = null ) {
    global $theorder;
    if ( ! ( $order instanceof WC_Order ) && ( $theorder instanceof WC_Order ) ) {
        $order = $theorder;
    }

    $target_statuses = get_option( 'clean_statuses', [ 'completed' ] );
    if ( ! is_array( $target_statuses ) ) {
        $target_statuses = [];
    }

    if (
        $order instanceof WC_Order &&
        in_array( $order->get_status(), $target_statuses, true ) &&
        $order->get_meta( '_info_cleaned' ) !== 'yes'
    ) {
        $actions['clean_single_order_manual'] = 'Quick Scrub (No Backup)';
    }

    return $actions;
}

add_action( 'woocommerce_order_action_clean_single_order_manual', 'clean_process_single_manual' );
function clean_process_single_manual( $order ) {
    if ( ! current_user_can( 'manage_woocommerce' ) || ! ( $order instanceof WC_Order ) ) {
        return;
    }

    clean_scrub_single_order( $order, clean_get_scrub_config() );
    $order->add_order_note( 'Manual UI Override execution: Personal info cleaned (Bypassed backup).' );
    $order->save();
}