<?php
/**
 * Plugin Name: Webbook Access Pro
 * Description: Sistema completo de controle de acesso a webbooks com interface moderna
 * Version: 2.3.0
 * Author: Feb Digital
 */

if (!defined('ABSPATH')) exit;

// CONSTANTS
define('WBA_VERSION', '2.3.0');
define('WBA_EXPIRING_DAYS', 3);
define('WBA_DEFAULT_PLAN', '6m');
define('WBA_LOGIN_PAGE_SLUG', 'login-de-acesso');

// ACTIVATION & DATABASE
register_activation_hook(__FILE__, 'wba_activate_plugin');
function wba_activate_plugin() {
    global $wpdb;
    $charset = $wpdb->get_charset_collate();
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    $table_access = $wpdb->prefix . 'webbook_access';
    $sql = "CREATE TABLE IF NOT EXISTS $table_access (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        user_id BIGINT UNSIGNED NOT NULL,
        page_id BIGINT UNSIGNED NOT NULL,
        active TINYINT(1) NOT NULL DEFAULT 1,
        expires_at DATETIME NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        last_accessed DATETIME NULL,
        access_count INT DEFAULT 0,
        purchase_date DATETIME DEFAULT CURRENT_TIMESTAMP,
        purchase_price DECIMAL(10,2) NULL,
        PRIMARY KEY (id),
        KEY user_page (user_id, page_id),
        KEY expires (expires_at),
        KEY purchase (purchase_date)
    ) $charset;";
    dbDelta($sql);

    $existing_cols = $wpdb->get_col("SHOW COLUMNS FROM $table_access");
    if (!in_array('purchase_date', $existing_cols)) {
        $wpdb->query("ALTER TABLE $table_access ADD COLUMN purchase_date DATETIME DEFAULT CURRENT_TIMESTAMP");
    }
    if (!in_array('purchase_price', $existing_cols)) {
        $wpdb->query("ALTER TABLE $table_access ADD COLUMN purchase_price DECIMAL(10,2) NULL");
    }
}

// CRON JOBS
add_action('init', function() {
    if (!wp_next_scheduled('wba_cron_expire')) {
        wp_schedule_event(time(), 'hourly', 'wba_cron_expire');
    }
});

add_action('wba_cron_expire', function() {
    global $wpdb;
    $table = $wpdb->prefix . 'webbook_access';
    $wpdb->query($wpdb->prepare(
        "UPDATE $table SET active = 0 WHERE active = 1 AND expires_at IS NOT NULL AND expires_at < %s",
        current_time('mysql')
    ));
});

// HELPER FUNCTIONS
function wba_user_has_access($user_id, $page_id) {
    global $wpdb;
    $table = $wpdb->prefix . 'webbook_access';

    $row = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM $table WHERE user_id = %d AND page_id = %d",
        $user_id, $page_id
    ));

    if (!$row) return false;
    if (!$row->active) return false;

    if ($row->expires_at && strtotime($row->expires_at) < current_time('timestamp')) {
        return false;
    }

    $wpdb->query($wpdb->prepare(
        "UPDATE $table SET last_accessed = %s, access_count = access_count + 1 WHERE id = %d",
        current_time('mysql'), $row->id
    ));

    return true;
}

function wba_get_active_pages_for_user($user_id) {
    global $wpdb;
    $table = $wpdb->prefix . 'webbook_access';

    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT DISTINCT page_id FROM $table WHERE user_id = %d AND active = 1",
        $user_id
    ));

    if (!$rows) return [];

    $ids = array_map(function($r) { return (int)$r->page_id; }, $rows);

    $posts = get_posts([
        'post_type' => 'page',
        'post__in' => $ids,
        'orderby' => 'title',
        'order' => 'ASC',
        'posts_per_page' => -1,
        'post_status' => ['publish', 'draft']
    ]);

    return array_map(function($p) { return $p->ID; }, $posts);
}

function wba_generate_username($name, $email) {
    $base = trim($name) ?: preg_replace('/@.*$/', '', $email);
    $base = remove_accents($base);
    $base = preg_replace('/[^a-zA-Z0-9\.\_\- ]+/', '', $base);
    $base = trim(preg_replace('/[\s\.\_]+/', '-', $base), '-');
    $base = strtolower($base);

    if ($base === '') $base = 'user';

    $login = $base;
    $i = 2;
    while (username_exists($login)) {
        $login = $base . $i;
        $i++;
    }

    return $login;
}

function wba_expire_from_plan($plan) {
    $plans = [
        '10d' => 10,
        '1m' => 30,
        '3m' => 90,
        '6m' => 180,
        '12m' => 365
    ];

    $days = isset($plans[$plan]) ? $plans[$plan] : $plans[WBA_DEFAULT_PLAN];
    return date('Y-m-d H:i:s', strtotime("+{$days} days"));
}

function wba_get_login_page_url($args = []) {
    $page = get_page_by_path(WBA_LOGIN_PAGE_SLUG);
    if ($page) {
        return add_query_arg($args, get_permalink($page));
    }
    return wp_login_url();
}

function wb_user_has_access($user_id, $page_id) { return wba_user_has_access($user_id, $page_id); }
function wb_get_active_pages_for_user($user_id) { return wba_get_active_pages_for_user($user_id); }
function wb_generate_username($name, $email) { return wba_generate_username($name, $email); }
function wb_expire_from_plan($plan) { return wba_expire_from_plan($plan); }
function wb_get_login_page_url($args = []) { return wba_get_login_page_url($args); }

// CORREÇÃO CRÍTICA: Allow login with email - SEM criar loop infinito
add_filter('authenticate', function($user, $username, $password) {
    // Se já temos um WP_User, retornar
    if (is_a($user, 'WP_User')) {
        return $user;
    }
    
    // Se credenciais vazias, retornar (deixar WordPress handle)
    if (empty($username) || empty($password)) {
        return $user;
    }
    
    // Buscar usuário por email ou username
    $user_obj = null;
    if (is_email($username)) {
        $user_obj = get_user_by('email', $username);
    } else {
        $user_obj = get_user_by('login', $username);
    }
    
    // Se usuário não encontrado
    if (!$user_obj) {
        return new WP_Error(
            'invalid_username',
            __('<strong>ERRO</strong>: E-mail ou usuário não encontrado.')
        );
    }
    
    // Verificar senha usando wp_check_password (NÃO chamar wp_authenticate_username_password!)
    if (!wp_check_password($password, $user_obj->user_pass, $user_obj->ID)) {
        return new WP_Error(
            'incorrect_password',
            __('<strong>ERRO</strong>: Senha incorreta.')
        );
    }
    
    // Sucesso - retornar o usuário
    return $user_obj;
}, 20, 3);


// EMAIL CUSTOMIZATION
add_filter('wp_new_user_notification_email', function($email, $user, $blogname) {
    $key = get_password_reset_key($user);
    $reset_url = wba_get_login_page_url(['action' => 'rp', 'key' => $key, 'login' => rawurlencode($user->user_login)]);
    
    $email['subject'] = 'i2 Advogado | Bem-vindo';
    $email['message'] = sprintf(
        "Olá %s,\n\n" .
        "Bem-vindo(a) ao i2 Advogado!\n\n" .
        "Para criar ou redefinir a sua senha de acesso, use o link seguro abaixo:\n\n" .
        "%s\n\n" .
        "Se não solicitou agora, provavelmente você acabou de ser cadastrado(a).\n" .
        "Esse link é temporário e expira por segurança.\n\n" .
        "Caso tenha alguma dúvida, envie um e-mail para atendimento@i2advogado.com\n\n" .
        "Bons estudos e ótimos negócios,\n" .
        "Equipe i2 Advogado",
        $user->display_name,
        $reset_url
    );
    
    return $email;
}, 10, 3);

add_filter('retrieve_password_message', function($message, $key, $user_login, $user_data) {
    $reset_url = wba_get_login_page_url(['action' => 'rp', 'key' => $key, 'login' => rawurlencode($user_login)]);
    
    $message = sprintf(
        "Olá %s,\n\n" .
        "Bem-vindo(a) ao i2 Advogado!\n\n" .
        "Para criar ou redefinir a sua senha de acesso, use o link seguro abaixo:\n\n" .
        "%s\n\n" .
        "Se não solicitou agora, provavelmente você acabou de ser cadastrado(a).\n" .
        "Esse link é temporário e expira por segurança.\n\n" .
        "Caso tenha alguma dúvida, envie um e-mail para atendimento@i2advogado.com\n\n" .
        "Bons estudos e ótimos negócios,\n" .
        "Equipe i2 Advogado",
        $user_data->display_name,
        $reset_url
    );
    
    return $message;
}, 10, 4);

add_filter('retrieve_password_title', function($title) {
    return 'i2 Advogado | Redefinição de senha';
}, 10, 1);

add_action('after_password_reset', function($user, $new_pass) {
    // Limpar cache de senha
    wp_cache_delete($user->ID, 'users');
    wp_cache_delete($user->user_login, 'userlogins');
    
    // Garantir que a senha foi atualizada
    clean_user_cache($user);
}, 10, 2);

add_filter('lostpassword_redirect', function() {
    return wba_get_login_page_url(['reset' => 'true']);
});

add_filter('login_url', function($login_url, $redirect, $force_reauth) {
    if (strpos($login_url, 'action=rp') !== false || strpos($login_url, 'action=resetpass') !== false) {
        return $login_url;
    }
    return wba_get_login_page_url();
}, 10, 3);

// FRONTEND STYLES
add_action('wp_head', function() {
    ?>
    <style>
    /* Premium Design System */
    .wba-container {
        max-width: 1200px;
        margin: 0 auto;
        padding: 20px;
    }

    .wba-card {
        background: #ffffff;
        border-radius: 20px;
        box-shadow: 0 10px 40px rgba(0,0,0,0.06);
        padding: 40px;
        margin-bottom: 24px;
        position: relative;
        overflow: hidden;
    }

    .wba-card::before {
        content: '';
        position: absolute;
        top: 0;
        right: 0;
        width: 200px;
        height: 200px;
        background: linear-gradient(135deg, rgba(139,92,246,0.1) 0%, rgba(59,130,246,0.1) 100%);
        border-radius: 50%;
        transform: translate(50px, -50px);
    }

    .wba-card-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        margin-bottom: 32px;
        position: relative;
        z-index: 1;
    }

    .wba-card-title {
        font-size: 28px;
        font-weight: 700;
        color: #1e293b;
        margin: 0;
        letter-spacing: -0.025em;
    }

    .wba-form {
        display: flex;
        flex-direction: column;
        gap: 24px;
    }

    .wba-form-group {
        display: flex;
        flex-direction: column;
        gap: 10px;
    }

    .wba-form-label {
        font-weight: 600;
        color: #475569;
        font-size: 14px;
        letter-spacing: 0.025em;
    }

    .wba-form-input,
    .wba-form-select {
        padding: 14px 18px;
        border: 2px solid #e2e8f0;
        border-radius: 12px;
        font-size: 16px;
        transition: all 0.3s ease;
        background: #f8fafc;
    }

    .wba-form-input:focus,
    .wba-form-select:focus {
        outline: none;
        border-color: #6366f1;
        background: #ffffff;
        box-shadow: 0 0 0 4px rgba(99,102,241,0.1);
    }

    .wba-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
        padding: 14px 28px;
        border-radius: 12px;
        font-weight: 600;
        font-size: 16px;
        text-decoration: none;
        border: none;
        cursor: pointer;
        transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        letter-spacing: 0.025em;
    }

    .wba-btn-primary {
        background: linear-gradient(135deg, #6366f1 0%, #8b5cf6 100%);
        color: white;
        box-shadow: 0 4px 14px rgba(99,102,241,0.25);
    }

    .wba-btn-primary:hover {
        transform: translateY(-2px);
        box-shadow: 0 12px 24px rgba(99,102,241,0.35);
    }

    .wba-btn-secondary {
        background: #f1f5f9;
        color: #475569;
        border: 2px solid transparent;
    }

    .wba-btn-secondary:hover {
        background: #e2e8f0;
        border-color: #cbd5e1;
    }

    .wba-badge {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        padding: 6px 14px;
        border-radius: 24px;
        font-size: 12px;
        font-weight: 600;
        letter-spacing: 0.025em;
    }

    .wba-badge-success {
        background: #d1fae5;
        color: #065f46;
    }

    .wba-badge-warning {
        background: #fed7aa;
        color: #7c2d12;
    }

    .wba-badge-danger {
        background: #fecaca;
        color: #7f1d1d;
    }

    .wba-badge-info {
        background: #e0e7ff;
        color: #3730a3;
    }

    .wba-alert {
        display: flex;
        align-items: flex-start;
        gap: 12px;
        padding: 16px 20px;
        border-radius: 14px;
        margin-bottom: 20px;
        border: 1px solid;
        backdrop-filter: blur(10px);
    }

    .wba-alert-success {
        background: rgba(209,250,229,0.5);
        border-color: #a7f3d0;
        color: #065f46;
    }

    .wba-alert-warning {
        background: rgba(254,215,170,0.5);
        border-color: #fed7aa;
        color: #7c2d12;
    }

    .wba-alert-danger {
        background: rgba(254,202,202,0.5);
        border-color: #fecaca;
        color: #7f1d1d;
    }

    .wba-webbook-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
        gap: 24px;
        margin-top: 32px;
    }

    .wba-webbook-item {
        background: #ffffff;
        border: 2px solid #f1f5f9;
        border-radius: 16px;
        padding: 24px;
        transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        text-decoration: none;
        color: inherit;
        display: block;
        position: relative;
        overflow: hidden;
    }

    .wba-webbook-item::before {
        content: '';
        position: absolute;
        top: 0;
        left: 0;
        right: 0;
        height: 4px;
        background: linear-gradient(90deg, #6366f1 0%, #8b5cf6 100%);
        transform: scaleX(0);
        transition: transform 0.3s ease;
        transform-origin: left;
    }

    .wba-webbook-item:hover {
        border-color: #e0e7ff;
        box-shadow: 0 10px 40px rgba(99,102,241,0.12);
        transform: translateY(-4px);
    }

    .wba-webbook-item:hover::before {
        transform: scaleX(1);
    }

    .wba-webbook-item-title {
        font-size: 20px;
        font-weight: 600;
        color: #1e293b;
        margin-bottom: 16px;
        letter-spacing: -0.025em;
    }

    .wba-webbook-item-meta {
        display: flex;
        flex-direction: column;
        gap: 10px;
        color: #64748b;
        font-size: 14px;
    }

    /* Webbook switcher widget */
    .wba-webbook-switcher {
        position: relative;
        display: inline-block;
    }

    .wba-switcher-button {
        display: flex;
        align-items: center;
        gap: 8px;
        padding: 10px 16px;
        background: #f8fafc;
        border: 2px solid #e2e8f0;
        border-radius: 10px;
        cursor: pointer;
        font-size: 14px;
        font-weight: 600;
        color: #475569;
        transition: all 0.3s ease;
    }

    .wba-switcher-button:hover {
        background: #f1f5f9;
        border-color: #cbd5e1;
    }

    .wba-switcher-dropdown {
        position: absolute;
        top: calc(100% + 8px);
        left: 0;
        background: white;
        border: 2px solid #e2e8f0;
        border-radius: 12px;
        box-shadow: 0 10px 40px rgba(0,0,0,0.1);
        min-width: 280px;
        max-height: 400px;
        overflow-y: auto;
        z-index: 9999;
        display: none;
    }

    .wba-switcher-dropdown.active {
        display: block;
    }

    .wba-switcher-item {
        display: block;
        padding: 12px 16px;
        color: #1e293b;
        text-decoration: none;
        transition: all 0.2s ease;
        border-bottom: 1px solid #f1f5f9;
    }

    .wba-switcher-item:last-child {
        border-bottom: none;
    }

    .wba-switcher-item:hover {
        background: #f8fafc;
        color: #6366f1;
    }

    @media (max-width: 768px) {
        .wba-card {
            padding: 24px;
        }

        .wba-webbook-grid {
            grid-template-columns: 1fr;
        }

        .wba-card-header {
            flex-direction: column;
            align-items: start;
            gap: 16px;
        }
    }
    </style>
    <?php
});

// ADMIN STYLES
add_action('admin_head', function() {
    ?>
    <style>
    .wba-admin-wrap {
        margin: 20px 20px 20px 0;
    }

    .wba-admin-header {
        background: white;
        padding: 24px 32px;
        border-radius: 12px;
        box-shadow: 0 2px 8px rgba(0,0,0,0.04);
        margin-bottom: 24px;
    }

    .wba-admin-title {
        font-size: 28px;
        font-weight: 700;
        margin: 0 0 8px 0;
        color: #1e293b;
    }

    .wba-stats-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
        gap: 20px;
        margin-bottom: 32px;
    }

    .wba-stat-card {
        background: white;
        padding: 24px;
        border-radius: 12px;
        box-shadow: 0 2px 8px rgba(0,0,0,0.04);
        border-left: 4px solid #6366f1;
    }

    .wba-stat-card.warning {
        border-left-color: #f59e0b;
    }

    .wba-stat-card.danger {
        border-left-color: #ef4444;
    }

    .wba-stat-value {
        font-size: 36px;
        font-weight: 700;
        color: #1e293b;
        letter-spacing: -0.025em;
    }

    .wba-stat-label {
        color: #64748b;
        font-size: 14px;
        margin-top: 4px;
    }

    .wba-filter-bar {
        background: white;
        padding: 24px;
        border-radius: 12px;
        box-shadow: 0 2px 8px rgba(0,0,0,0.04);
        margin-bottom: 24px;
    }

    .wba-filter-bar form {
        display: flex;
        gap: 16px;
        flex-wrap: wrap;
        align-items: end;
    }

    .wba-filter-group {
        display: flex;
        flex-direction: column;
        gap: 6px;
    }

    .wba-filter-label {
        font-size: 13px;
        font-weight: 600;
        color: #64748b;
        text-transform: uppercase;
        letter-spacing: 0.05em;
    }

    .wba-filter-bar input[type="text"],
    .wba-filter-bar input[type="email"],
    .wba-filter-bar input[type="date"],
    .wba-filter-bar select {
        padding: 8px 12px;
        border: 2px solid #e2e8f0;
        border-radius: 8px;
        font-size: 14px;
        min-width: 200px;
    }

    .wba-filter-bar input[type="text"]:focus,
    .wba-filter-bar input[type="email"]:focus,
    .wba-filter-bar input[type="date"]:focus,
    .wba-filter-bar select:focus {
        border-color: #6366f1;
        outline: none;
    }

    .wba-table-wrap {
        background: white;
        border-radius: 12px;
        box-shadow: 0 2px 8px rgba(0,0,0,0.04);
        overflow: hidden;
    }

    .wba-table {
        width: 100%;
        border-collapse: collapse;
    }

    .wba-table th {
        background: #f8fafc;
        padding: 16px;
        text-align: left;
        font-weight: 600;
        font-size: 13px;
        color: #475569;
        text-transform: uppercase;
        letter-spacing: 0.05em;
        border-bottom: 2px solid #e2e8f0;
    }

    .wba-table td {
        padding: 16px;
        border-bottom: 1px solid #f1f5f9;
        color: #1e293b;
    }

    .wba-table tbody tr:hover {
        background: #fafbfc;
    }

    .wba-table-actions {
        display: flex;
        gap: 8px;
    }

    .wba-badge {
        display: inline-block;
        padding: 4px 10px;
        border-radius: 16px;
        font-size: 11px;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.025em;
    }

    .wba-badge.green {
        background: #d1fae5;
        color: #065f46;
    }

    .wba-badge.yellow {
        background: #fed7aa;
        color: #7c2d12;
    }

    .wba-badge.red {
        background: #fecaca;
        color: #7f1d1d;
    }

    .button {
        border-radius: 8px;
        font-weight: 600;
    }

    .button-primary {
        background: #6366f1;
        border-color: #6366f1;
    }

    .button-primary:hover {
        background: #4f46e5;
        border-color: #4f46e5;
    }
    </style>
    <?php
});

// SHORTCODES

// [webbook_login] - Login Form
add_shortcode('webbook_login', function() {
    ob_start();

    // CORREÇÃO CRÍTICA: Processar login ANTES de verificar se está logado
    if (isset($_POST['log']) && isset($_POST['pwd']) && !empty($_POST['log']) && !empty($_POST['pwd'])) {
        $credentials = [
            'user_login'    => sanitize_text_field($_POST['log']),
            'user_password' => $_POST['pwd'],
            'remember'      => isset($_POST['rememberme']) ? true : false
        ];
        
        $user = wp_signon($credentials, is_ssl());
        
        if (is_wp_error($user)) {
            // Login falhou - redirecionar com erro
            $redirect_url = add_query_arg(['login' => 'failed'], get_permalink());
            wp_safe_redirect($redirect_url);
            exit;
        } else {
            // Login com sucesso - redirecionar para página atual (mostrará dashboard)
            wp_safe_redirect(get_permalink());
            exit;
        }
    }

    // Handle password reset
    if (isset($_GET['action']) && $_GET['action'] === 'rp' && isset($_GET['key']) && isset($_GET['login'])) {
        $key = sanitize_text_field($_GET['key']);
        $login = sanitize_text_field($_GET['login']);
        
        if (isset($_POST['pass1']) && isset($_POST['pass2'])) {
            $user = check_password_reset_key($key, $login);
            
            if (!is_wp_error($user)) {
                if ($_POST['pass1'] === $_POST['pass2'] && !empty($_POST['pass1'])) {
                    // Reset password usando função nativa do WordPress
                    wp_set_password($_POST['pass1'], $user->ID);
                    
                    // Trigger WordPress action
                    do_action('after_password_reset', $user, $_POST['pass1']);
                    
                    // Limpar todas as sessões do usuário
                    $sessions = WP_Session_Tokens::get_instance($user->ID);
                    $sessions->destroy_all();
                    
                    // Limpar cache do usuário
                    wp_cache_delete($user->ID, 'users');
                    wp_cache_delete($user->user_login, 'userlogins');
                    clean_user_cache($user);
                    
                    wp_safe_redirect(wba_get_login_page_url(['password' => 'changed']));
                    exit;
                } else {
                    $error = 'passwords_mismatch';
                }
            } else {
                wp_safe_redirect(wba_get_login_page_url(['error' => 'invalidkey']));
                exit;
            }
        }
        
        $user = check_password_reset_key($key, $login);
        
        if (is_wp_error($user)) {
            ?>
            <div class="wba-container">
                <div class="wba-card" style="max-width: 480px; margin: 0 auto;">
                    <h2 class="wba-card-title" style="text-align: center; margin-bottom: 32px;">❌ Link Inválido</h2>
                    <div class="wba-alert wba-alert-danger">
                        <span>⚠️</span>
                        <div>Este link de redefinição de senha expirou ou é inválido. Por favor, solicite um novo link.</div>
                    </div>
                    <div style="text-align: center; margin-top: 20px;">
                        <a href="<?php echo wp_lostpassword_url(); ?>" class="wba-btn wba-btn-primary">
                            Solicitar Novo Link
                        </a>
                    </div>
                </div>
            </div>
            <?php
            return ob_get_clean();
        }
        
        ?>
        <div class="wba-container">
            <div class="wba-card" style="max-width: 480px; margin: 0 auto;">
                <h2 class="wba-card-title" style="text-align: center; margin-bottom: 32px;">🔑 Nova Senha</h2>
                
                <?php if (isset($error) && $error === 'passwords_mismatch'): ?>
                    <div class="wba-alert wba-alert-danger">
                        <span>❌</span> As senhas não coincidem. Por favor, tente novamente.
                    </div>
                <?php endif; ?>
                
                <form method="post" class="wba-form">
                    <div class="wba-form-group">
                        <label class="wba-form-label">Nova Senha</label>
                        <input type="password" name="pass1" class="wba-form-input" required minlength="6" autocomplete="new-password">
                        <small style="color: #64748b;">Mínimo 6 caracteres</small>
                    </div>

                    <div class="wba-form-group">
                        <label class="wba-form-label">Confirmar Senha</label>
                        <input type="password" name="pass2" class="wba-form-input" required minlength="6" autocomplete="new-password">
                    </div>

                    <button type="submit" class="wba-btn wba-btn-primary" style="width: 100%;">
                        Salvar Senha
                    </button>
                </form>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

    if (is_user_logged_in()) {
        $user = wp_get_current_user();
        global $wpdb;
        $table = $wpdb->prefix . 'webbook_access';

        $accesses = $wpdb->get_results($wpdb->prepare(
            "SELECT a.*, p.post_title, p.post_status
             FROM $table a
             LEFT JOIN {$wpdb->posts} p ON p.ID = a.page_id
             WHERE a.user_id = %d AND a.active = 1
             ORDER BY p.post_title ASC",
            $user->ID
        ));
        ?>
        <div class="wba-container">
            <div class="wba-card">
                <div class="wba-card-header">
                    <h2 class="wba-card-title">👋 Olá, <?php echo esc_html($user->display_name); ?>!</h2>
                    <div style="display: flex; gap: 12px;">
                        <?php echo do_shortcode('[webbook_switcher]'); ?>
                        <?php echo do_shortcode('[webbook_logout]'); ?>
                    </div>
                </div>

                <?php if ($accesses): ?>
                    <h3 style="font-size: 20px; font-weight: 600; color: #1e293b; margin-bottom: 20px;">📚 Seus Webbooks</h3>
                    <div class="wba-webbook-grid">
                        <?php foreach ($accesses as $access): 
                            $expires = $access->expires_at ? strtotime($access->expires_at) : 0;
                            $now = current_time('timestamp');
                            $days_left = $expires ? ceil(($expires - $now) / DAY_IN_SECONDS) : 0;
                            ?>
                            <a href="<?php echo get_permalink($access->page_id); ?>" class="wba-webbook-item">
                                <div class="wba-webbook-item-title">
                                    <?php echo esc_html($access->post_title ?: 'Sem título'); ?>
                                </div>
                                <div class="wba-webbook-item-meta">
                                    <?php if ($expires): ?>
                                        <?php if ($days_left > 0 && $days_left <= WBA_EXPIRING_DAYS): ?>
                                            <span class="wba-badge wba-badge-warning">
                                                ⏰ <?php echo $days_left; ?> dias restantes
                                            </span>
                                        <?php elseif ($days_left > 0): ?>
                                            <span class="wba-badge wba-badge-success">
                                                ✅ Ativo até <?php echo date_i18n('d/m/Y', $expires); ?>
                                            </span>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="wba-badge wba-badge-info">
                                            ∞ Sem prazo de expiração
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="wba-alert wba-alert-warning">
                        <span>⚠️</span>
                        <div>Você ainda não tem acesso a nenhum webbook.</div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <?php
    } else {
        // FORMULÁRIO DE LOGIN CORRIGIDO
        ?>
        <div class="wba-container">
            <div class="wba-card" style="max-width: 480px; margin: 0 auto;">
                <h2 class="wba-card-title" style="text-align: center; margin-bottom: 32px;">🔐 Login</h2>

                <?php if (isset($_GET['login']) && $_GET['login'] === 'failed'): ?>
                    <div class="wba-alert wba-alert-danger">
                        <span>❌</span> E-mail ou senha incorretos.
                    </div>
                <?php endif; ?>

                <?php if (isset($_GET['loggedout']) && $_GET['loggedout'] === 'true'): ?>
                    <div class="wba-alert wba-alert-success">
                        <span>✅</span> Você saiu com sucesso.
                    </div>
                <?php endif; ?>

                <?php if (isset($_GET['password']) && $_GET['password'] === 'changed'): ?>
                    <div class="wba-alert wba-alert-success">
                        <span>✅</span> Senha criada com sucesso! Faça login com seu e-mail e nova senha.
                    </div>
                <?php endif; ?>

                <?php if (isset($_GET['reset']) && $_GET['reset'] === 'true'): ?>
                    <div class="wba-alert wba-alert-success">
                        <span>✅</span> Link de redefinição enviado! Verifique seu e-mail.
                    </div>
                <?php endif; ?>

                <form method="post" class="wba-form">
                    <div class="wba-form-group">
                        <label class="wba-form-label">E-mail</label>
                        <input type="text" name="log" class="wba-form-input" required autocomplete="username">
                    </div>

                    <div class="wba-form-group">
                        <label class="wba-form-label">Senha</label>
                        <input type="password" name="pwd" class="wba-form-input" required autocomplete="current-password">
                    </div>

                    <button type="submit" class="wba-btn wba-btn-primary" style="width: 100%;">
                        Entrar
                    </button>

                    <div style="text-align: center;">
                        <a href="<?php echo wp_lostpassword_url(); ?>" style="color: #6366f1; font-weight: 500;">Esqueci minha senha</a>
                    </div>
                </form>
            </div>
        </div>
        <?php
    }

    return ob_get_clean();
});

// [webbook_switcher] - Webbook Switcher
add_shortcode('webbook_switcher', function() {
    if (!is_user_logged_in()) return '';

    $user_id = get_current_user_id();
    $pages = wba_get_active_pages_for_user($user_id);

    if (count($pages) < 2) return '';

    ob_start();
    ?>
    <div class="wba-webbook-switcher">
        <button class="wba-switcher-button" onclick="toggleSwitcher(this)">
            📚 Seus Webbooks
            <svg width="12" height="12" viewBox="0 0 12 12" fill="currentColor">
                <path d="M2 4L6 8L10 4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
            </svg>
        </button>
        <div class="wba-switcher-dropdown">
            <?php foreach ($pages as $page_id): 
                $page = get_post($page_id);
                if ($page):
            ?>
                <a href="<?php echo get_permalink($page_id); ?>" class="wba-switcher-item">
                    <?php echo esc_html($page->post_title); ?>
                </a>
            <?php 
                endif;
            endforeach; 
            ?>
        </div>
    </div>

    <script>
    function toggleSwitcher(button) {
        const dropdown = button.nextElementSibling;
        dropdown.classList.toggle('active');

        // Close on click outside
        document.addEventListener('click', function closeDropdown(e) {
            if (!button.parentElement.contains(e.target)) {
                dropdown.classList.remove('active');
                document.removeEventListener('click', closeDropdown);
            }
        });
    }
    </script>
    <?php
    return ob_get_clean();
});

// [webbook_logout] - Logout Button
add_shortcode('webbook_logout', function() {
    if (!is_user_logged_in()) return '';

    $logout_url = add_query_arg('loggedout', 'true', wba_get_login_page_url());
    $logout_url = wp_logout_url($logout_url);

    return '<a href="' . esc_url($logout_url) . '" class="wba-btn wba-btn-secondary">
        <svg width="16" height="16" viewBox="0 0 16 16" fill="currentColor">
            <path d="M6 12.5V13.5C6 14.328 5.328 15 4.5 15H2.5C1.672 15 1 14.328 1 13.5V2.5C1 1.672 1.672 1 2.5 1H4.5C5.328 1 6 1.672 6 2.5V3.5C6 3.776 5.776 4 5.5 4C5.224 4 5 3.776 5 3.5V2.5C5 2.224 4.776 2 4.5 2H2.5C2.224 2 2 2.224 2 2.5V13.5C2 13.776 2.224 14 2.5 14H4.5C4.776 14 5 13.776 5 13.5V12.5C5 12.224 5.224 12 5.5 12C5.776 12 6 12.224 6 12.5ZM11.854 8.354L14.354 5.854C14.549 5.658 14.549 5.342 14.354 5.146L11.854 2.646C11.658 2.451 11.342 2.451 11.146 2.646C10.951 2.842 10.951 3.158 11.146 3.354L12.793 5H5.5C5.224 5 5 5.224 5 5.5C5 5.776 5.224 6 5.5 6H12.793L11.146 7.646C10.951 7.842 10.951 8.158 11.146 8.354C11.342 8.549 11.658 8.549 11.854 8.354Z"/>
        </svg>
        Sair
    </a>';
});

// [webbook_lock] - Content Protection
add_shortcode('webbook_lock', function($atts, $content = '') {
    if (!is_user_logged_in()) {
        return '<div class="wba-alert wba-alert-warning">
            <span>🔒</span>
            <div>Faça login para acessar este conteúdo.</div>
        </div>';
    }

    $user_id = get_current_user_id();
    $page_id = get_the_ID();

    if (!wba_user_has_access($user_id, $page_id)) {
        return '<div class="wba-alert wba-alert-danger">
            <span>⛔</span>
            <div>Você não tem permissão para acessar este conteúdo.</div>
        </div>';
    }

    return do_shortcode($content);
});

// ADMIN MENU
add_action('admin_menu', function() {
    add_menu_page(
        'Webbook Access',
        'Webbook Access',
        'manage_options',
        'wba-dashboard',
        'wba_dashboard_page',
        'dashicons-book',
        30
    );

    add_submenu_page(
        'wba-dashboard',
        'Dashboard',
        'Dashboard',
        'manage_options',
        'wba-dashboard',
        'wba_dashboard_page'
    );

    add_submenu_page(
        'wba-dashboard',
        'Gerenciar Acessos',
        'Acessos',
        'manage_options',
        'wba-access',
        'wba_access_page'
    );

    add_submenu_page(
        'wba-dashboard',
        'Usuários',
        'Usuários',
        'manage_options',
        'wba-users',
        'wba_users_page'
    );

    add_submenu_page(
        'wba-dashboard',
        'Histórico de Compras',
        'Histórico',
        'manage_options',
        'wba-history',
        'wba_history_page'
    );
});

// DASHBOARD PAGE
function wba_dashboard_page() {
    global $wpdb;
    $table = $wpdb->prefix . 'webbook_access';

    // Stats
    $total_users = $wpdb->get_var("SELECT COUNT(DISTINCT user_id) FROM $table");
    $active = $wpdb->get_var("SELECT COUNT(*) FROM $table WHERE active = 1");
    $expiring = $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM $table WHERE active = 1 AND expires_at BETWEEN NOW() AND DATE_ADD(NOW(), INTERVAL %d DAY)",
        WBA_EXPIRING_DAYS
    ));
    $expired = $wpdb->get_var("SELECT COUNT(*) FROM $table WHERE active = 0");

    // Revenue
    $total_revenue = $wpdb->get_var("SELECT SUM(purchase_price) FROM $table WHERE purchase_price > 0");
    ?>
    <div class="wrap wba-admin-wrap">
        <div class="wba-admin-header">
            <h1 class="wba-admin-title">📊 Dashboard - Webbook Access</h1>
            <p style="color: #64748b;">Visão geral do sistema</p>
        </div>

        <div class="wba-stats-grid">
            <div class="wba-stat-card">
                <div class="wba-stat-value"><?php echo $total_users; ?></div>
                <div class="wba-stat-label">Usuários Totais</div>
            </div>

            <div class="wba-stat-card">
                <div class="wba-stat-value"><?php echo $active; ?></div>
                <div class="wba-stat-label">Acessos Ativos</div>
            </div>

            <div class="wba-stat-card warning">
                <div class="wba-stat-value"><?php echo $expiring; ?></div>
                <div class="wba-stat-label">Expirando em Breve</div>
            </div>

            <div class="wba-stat-card danger">
                <div class="wba-stat-value"><?php echo $expired; ?></div>
                <div class="wba-stat-label">Expirados</div>
            </div>
        </div>

        <?php if ($total_revenue): ?>
        <div class="wba-admin-header" style="margin-top: 24px;">
            <h2 style="font-size: 20px; font-weight: 600; color: #1e293b;">💰 Receita Total</h2>
            <p style="font-size: 32px; font-weight: 700; color: #059669; margin: 12px 0;">
                R$ <?php echo number_format($total_revenue, 2, ',', '.'); ?>
            </p>
        </div>
        <?php endif; ?>
    </div>
    <?php
}

// ACCESS MANAGEMENT PAGE
function wba_access_page() {
    global $wpdb;
    $table = $wpdb->prefix . 'webbook_access';

    // Handle actions
    if (isset($_GET['action']) && isset($_GET['id']) && wp_verify_nonce($_GET['_wpnonce'], 'wba_action')) {
        $id = intval($_GET['id']);

        if ($_GET['action'] === 'toggle') {
            $current = $wpdb->get_var($wpdb->prepare("SELECT active FROM $table WHERE id = %d", $id));
            $new_status = $current ? 0 : 1;
            $wpdb->update($table, ['active' => $new_status], ['id' => $id]);
            echo '<div class="notice notice-success"><p>✅ Status atualizado!</p></div>';
        }

        if ($_GET['action'] === 'extend') {
            $wpdb->query($wpdb->prepare(
                "UPDATE $table SET expires_at = DATE_ADD(IFNULL(expires_at, NOW()), INTERVAL 6 MONTH) WHERE id = %d",
                $id
            ));
            echo '<div class="notice notice-success"><p>✅ Prazo estendido por 6 meses!</p></div>';
        }

        if ($_GET['action'] === 'delete') {
            $wpdb->delete($table, ['id' => $id]);
            echo '<div class="notice notice-success"><p>✅ Acesso removido!</p></div>';
        }
    }

    // Handle new access
    if (isset($_POST['add_access']) && wp_verify_nonce($_POST['_wpnonce'], 'add_access')) {
        $user_id = intval($_POST['user_id']);
        $page_id = intval($_POST['page_id']);
        $plan = sanitize_text_field($_POST['plan']);
        $price = floatval($_POST['price']);

        if ($user_id && $page_id) {
            // Check if access already exists
            $exists = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM $table WHERE user_id = %d AND page_id = %d",
                $user_id, $page_id
            ));

            if ($exists) {
                // Update existing
                $wpdb->update(
                    $table,
                    [
                        'active' => 1,
                        'expires_at' => wba_expire_from_plan($plan),
                        'purchase_price' => $price
                    ],
                    ['id' => $exists]
                );
            } else {
                // Insert new
                $wpdb->insert(
                    $table,
                    [
                        'user_id' => $user_id,
                        'page_id' => $page_id,
                        'active' => 1,
                        'expires_at' => wba_expire_from_plan($plan),
                        'purchase_price' => $price,
                        'purchase_date' => current_time('mysql')
                    ]
                );
            }
            echo '<div class="notice notice-success"><p>✅ Acesso adicionado com sucesso!</p></div>';
        }
    }

    // Get filters
    $search = isset($_GET['s']) ? sanitize_text_field($_GET['s']) : '';
    $filter_status = isset($_GET['status']) ? sanitize_text_field($_GET['status']) : '';
    $filter_page = isset($_GET['filter_page']) ? intval($_GET['filter_page']) : 0;

    // Build query
    $where = "WHERE 1=1";
    $params = [];

    if ($search) {
        $where .= " AND (u.user_email LIKE %s OR u.display_name LIKE %s OR p.post_title LIKE %s)";
        $like = '%' . $wpdb->esc_like($search) . '%';
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }

    if ($filter_status === 'active') {
        $where .= " AND a.active = 1 AND (a.expires_at IS NULL OR a.expires_at > NOW())";
    } elseif ($filter_status === 'expired') {
        $where .= " AND (a.active = 0 OR (a.expires_at IS NOT NULL AND a.expires_at < NOW()))";
    }

    if ($filter_page) {
        $where .= " AND a.page_id = %d";
        $params[] = $filter_page;
    }

    // Get data
    $query = "SELECT a.*, u.user_email, u.display_name, p.post_title, p.post_status
              FROM $table a
              LEFT JOIN {$wpdb->users} u ON u.ID = a.user_id
              LEFT JOIN {$wpdb->posts} p ON p.ID = a.page_id
              $where
              ORDER BY a.id DESC";

    if ($params) {
        $query = $wpdb->prepare($query, $params);
    }

    $results = $wpdb->get_results($query);

    ?>
    <div class="wrap wba-admin-wrap">
        <div class="wba-admin-header">
            <h1 class="wba-admin-title">🔑 Gerenciar Acessos</h1>
            <div style="margin-top: 16px;">
                <a href="<?php echo admin_url('admin.php?wba_export=1'); ?>" class="button button-secondary">
                    📥 Exportar CSV
                </a>
            </div>
        </div>

        <!-- Add New Access Form -->
        <div class="wba-filter-bar">
            <h3 style="margin: 0 0 16px 0; font-size: 18px; font-weight: 600;">Adicionar Novo Acesso</h3>
            <form method="post">
                <?php wp_nonce_field('add_access'); ?>

                <div class="wba-filter-group">
                    <label class="wba-filter-label">Usuário</label>
                    <select name="user_id" required>
                        <option value="">Selecione...</option>
                        <?php
                        $users = get_users(['orderby' => 'display_name']);
                        foreach ($users as $user) {
                            echo '<option value="' . $user->ID . '">' . 
                                 esc_html($user->display_name . ' (' . $user->user_email . ')') . 
                                 '</option>';
                        }
                        ?>
                    </select>
                </div>

                <div class="wba-filter-group">
                    <label class="wba-filter-label">Página/Webbook</label>
                    <select name="page_id" required>
                        <option value="">Selecione...</option>
                        <?php
                        $pages = get_pages(['sort_column' => 'post_title']);
                        foreach ($pages as $page) {
                            echo '<option value="' . $page->ID . '">' . 
                                 esc_html($page->post_title) . 
                                 '</option>';
                        }
                        ?>
                    </select>
                </div>

                <div class="wba-filter-group">
                    <label class="wba-filter-label">Plano</label>
                    <select name="plan">
                        <option value="10d">10 Dias</option>
                        <option value="1m">1 Mês</option>
                        <option value="3m">3 Meses</option>
                        <option value="6m" selected>6 Meses</option>
                        <option value="12m">1 Ano</option>
                    </select>
                </div>

                <div class="wba-filter-group">
                    <label class="wba-filter-label">Valor (R$)</label>
                    <input type="number" name="price" step="0.01" min="0" placeholder="0,00">
                </div>

                <div class="wba-filter-group" style="align-self: flex-end;">
                    <button type="submit" name="add_access" class="button button-primary">
                        ➕ Adicionar Acesso
                    </button>
                </div>
            </form>
        </div>

        <!-- Filter Bar -->
        <div class="wba-filter-bar">
            <h3 style="margin: 0 0 16px 0; font-size: 18px; font-weight: 600;">Filtros de Busca</h3>
            <form method="get">
                <input type="hidden" name="page" value="wba-access">

                <div class="wba-filter-group">
                    <label class="wba-filter-label">Buscar</label>
                    <input type="text" name="s" value="<?php echo esc_attr($search); ?>" 
                           placeholder="Nome, e-mail ou página...">
                </div>

                <div class="wba-filter-group">
                    <label class="wba-filter-label">Status</label>
                    <select name="status">
                        <option value="">Todos</option>
                        <option value="active" <?php selected($filter_status, 'active'); ?>>Ativos</option>
                        <option value="expired" <?php selected($filter_status, 'expired'); ?>>Expirados</option>
                    </select>
                </div>

                <div class="wba-filter-group">
                    <label class="wba-filter-label">Webbook</label>
                    <select name="filter_page">
                        <option value="">Todos</option>
                        <?php
                        $pages = get_pages(['sort_column' => 'post_title']);
                        foreach ($pages as $page) {
                            echo '<option value="' . $page->ID . '" ' . selected($filter_page, $page->ID, false) . '>' . 
                                 esc_html($page->post_title) . 
                                 '</option>';
                        }
                        ?>
                    </select>
                </div>

                <div class="wba-filter-group" style="align-self: flex-end;">
                    <button type="submit" class="button">Filtrar</button>
                    <a href="?page=wba-access" class="button">Limpar</a>
                </div>
            </form>
        </div>

        <!-- Table -->
        <div class="wba-table-wrap">
            <table class="wba-table">
                <thead>
                    <tr>
                        <th>Usuário</th>
                        <th>E-mail</th>
                        <th>Página</th>
                        <th>Status</th>
                        <th>Valor</th>
                        <th>Comprado</th>
                        <th>Expira</th>
                        <th>Último Acesso</th>
                        <th>Ações</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($results): ?>
                        <?php foreach ($results as $row): 
                            $now = current_time('timestamp');
                            $expires = $row->expires_at ? strtotime($row->expires_at) : 0;
                            $is_expired = $expires && $expires < $now;

                            if (!$row->active || $is_expired) {
                                $status = '<span class="wba-badge red">Expirado</span>';
                            } elseif ($expires && ($expires - $now) < (WBA_EXPIRING_DAYS * DAY_IN_SECONDS)) {
                                $status = '<span class="wba-badge yellow">Expirando</span>';
                            } else {
                                $status = '<span class="wba-badge green">Ativo</span>';
                            }
                            ?>
                            <tr>
                                <td><strong><?php echo esc_html($row->display_name ?: 'Usuário #' . $row->user_id); ?></strong></td>
                                <td><?php echo esc_html($row->user_email); ?></td>
                                <td><?php echo esc_html($row->post_title ?: 'Página #' . $row->page_id); ?></td>
                                <td><?php echo $status; ?></td>
                                <td>
                                    <?php if ($row->purchase_price > 0): ?>
                                        R$ <?php echo number_format($row->purchase_price, 2, ',', '.'); ?>
                                    <?php else: ?>
                                        -
                                    <?php endif; ?>
                                </td>
                                <td><?php echo $row->purchase_date ? date_i18n('d/m/Y', strtotime($row->purchase_date)) : '-'; ?></td>
                                <td><?php echo $expires ? date_i18n('d/m/Y', $expires) : 'Sem prazo'; ?></td>
                                <td>
                                    <?php echo $row->last_accessed ? date_i18n('d/m/Y H:i', strtotime($row->last_accessed)) : 'Nunca'; ?>
                                    <?php if ($row->access_count > 0): ?>
                                        <br><small style="color: #64748b;"><?php echo $row->access_count; ?> acessos</small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="wba-table-actions">
                                        <a href="<?php echo wp_nonce_url(admin_url('admin.php?page=wba-access&action=toggle&id=' . $row->id), 'wba_action'); ?>" 
                                           class="button button-small">
                                            <?php echo $row->active ? '⏸️ Desativar' : '▶️ Ativar'; ?>
                                        </a>
                                        <a href="<?php echo wp_nonce_url(admin_url('admin.php?page=wba-access&action=extend&id=' . $row->id), 'wba_action'); ?>" 
                                           class="button button-small">
                                            ⏰ +6 meses
                                        </a>
                                        <a href="<?php echo wp_nonce_url(admin_url('admin.php?page=wba-access&action=delete&id=' . $row->id), 'wba_action'); ?>" 
                                           class="button button-small"
                                           onclick="return confirm('Tem certeza que deseja remover este acesso?')">
                                            🗑️ Remover
                                        </a>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="9" style="text-align: center; padding: 40px;">
                                Nenhum acesso encontrado.
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php
}

// USERS PAGE
function wba_users_page() {
    global $wpdb;
    $table = $wpdb->prefix . 'webbook_access';

    // Handle user deletion
    if (isset($_GET['action']) && $_GET['action'] === 'delete_user' && isset($_GET['user_id']) && wp_verify_nonce($_GET['_wpnonce'], 'delete_user')) {
        $user_id = intval($_GET['user_id']);
        if ($user_id && $user_id != get_current_user_id()) {
            // Remove all access
            $wpdb->delete($table, ['user_id' => $user_id]);
            // Delete user
            wp_delete_user($user_id);
            echo '<div class="notice notice-success"><p>✅ Usuário removido com sucesso!</p></div>';
        }
    }

    // Handle user creation
    if (isset($_POST['create_user']) && wp_verify_nonce($_POST['_wpnonce'], 'create_user')) {
        $name = sanitize_text_field($_POST['name']);
        $email = sanitize_email($_POST['email']);
        $cpf = sanitize_text_field($_POST['cpf']);
        $password = $_POST['password'] ?: wp_generate_password();

        if ($email && !email_exists($email)) {
            $username = wba_generate_username($name, $email);

            $user_id = wp_create_user($username, $password, $email);

            if (!is_wp_error($user_id)) {
                wp_update_user([
                    'ID' => $user_id,
                    'display_name' => $name,
                    'first_name' => explode(' ', $name)[0],
                    'last_name' => implode(' ', array_slice(explode(' ', $name), 1))
                ]);

                if ($cpf) {
                    update_user_meta($user_id, 'cpf', $cpf);
                }

                // Send password reset email
                wp_new_user_notification($user_id, null, 'user');

                echo '<div class="notice notice-success"><p>✅ Usuário criado com sucesso! E-mail de boas-vindas enviado.</p></div>';
            } else {
                echo '<div class="notice notice-error"><p>❌ Erro ao criar usuário: ' . $user_id->get_error_message() . '</p></div>';
            }
        } else {
            echo '<div class="notice notice-error"><p>❌ E-mail inválido ou já existe!</p></div>';
        }
    }

    // Search filter
    $search = isset($_GET['s']) ? sanitize_text_field($_GET['s']) : '';

    // Get users with access info
    $query = "
        SELECT u.ID, u.user_email, u.display_name, u.user_registered,
               COUNT(DISTINCT a.page_id) as total_pages,
               SUM(CASE WHEN a.active = 1 THEN 1 ELSE 0 END) as active_count,
               SUM(a.purchase_price) as total_spent
        FROM {$wpdb->users} u
        LEFT JOIN $table a ON a.user_id = u.ID
    ";

    if ($search) {
        $query .= $wpdb->prepare(" WHERE u.user_email LIKE %s OR u.display_name LIKE %s", 
            '%' . $wpdb->esc_like($search) . '%',
            '%' . $wpdb->esc_like($search) . '%'
        );
    }

    $query .= " GROUP BY u.ID ORDER BY u.display_name ASC";

    $users = $wpdb->get_results($query);

    ?>
    <div class="wrap wba-admin-wrap">
        <div class="wba-admin-header">
            <h1 class="wba-admin-title">👥 Gerenciar Usuários</h1>
        </div>

        <!-- Create User Form -->
        <div class="wba-filter-bar">
            <h3 style="margin: 0 0 16px 0; font-size: 18px; font-weight: 600;">Criar Novo Usuário</h3>
            <form method="post">
                <?php wp_nonce_field('create_user'); ?>

                <div class="wba-filter-group">
                    <label class="wba-filter-label">CPF</label>
                    <input type="text" name="cpf" placeholder="000.000.000-00">
                </div>

                <div class="wba-filter-group">
                    <label class="wba-filter-label">Nome</label>
                    <input type="text" name="name" required>
                </div>

                <div class="wba-filter-group">
                    <label class="wba-filter-label">E-mail</label>
                    <input type="email" name="email" required>
                </div>

                <div class="wba-filter-group">
                    <label class="wba-filter-label">Senha</label>
                    <input type="text" name="password" placeholder="Deixe em branco para gerar">
                </div>

                <div class="wba-filter-group" style="align-self: flex-end;">
                    <button type="submit" name="create_user" class="button button-primary">
                        ➕ Criar Usuário
                    </button>
                </div>
            </form>
        </div>

        <!-- Search Form -->
        <div class="wba-filter-bar">
            <form method="get">
                <input type="hidden" name="page" value="wba-users">

                <div class="wba-filter-group" style="flex: 1;">
                    <label class="wba-filter-label">Buscar Usuário</label>
                    <input type="text" name="s" value="<?php echo esc_attr($search); ?>" 
                           placeholder="Nome ou e-mail..." style="width: 100%;">
                </div>

                <div class="wba-filter-group" style="align-self: flex-end;">
                    <button type="submit" class="button">🔍 Buscar</button>
                    <?php if ($search): ?>
                        <a href="?page=wba-users" class="button">Limpar</a>
                    <?php endif; ?>
                </div>
            </form>
        </div>

        <!-- Users Table -->
        <div class="wba-table-wrap">
            <table class="wba-table">
                <thead>
                    <tr>
                        <th>Nome</th>
                        <th>E-mail</th>
                        <th>CPF</th>
                        <th>Cadastrado</th>
                        <th>Total Gasto</th>
                        <th>Webbooks</th>
                        <th>Ativos</th>
                        <th>Ações</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($users as $user): 
                        $cpf = get_user_meta($user->ID, 'cpf', true);
                        ?>
                        <tr>
                            <td><strong><?php echo esc_html($user->display_name ?: 'Usuário #' . $user->ID); ?></strong></td>
                            <td><?php echo esc_html($user->user_email); ?></td>
                            <td><?php echo esc_html($cpf ?: '-'); ?></td>
                            <td><?php echo date_i18n('d/m/Y', strtotime($user->user_registered)); ?></td>
                            <td>
                                <?php if ($user->total_spent > 0): ?>
                                    <strong style="color: #059669;">R$ <?php echo number_format($user->total_spent, 2, ',', '.'); ?></strong>
                                <?php else: ?>
                                    -
                                <?php endif; ?>
                            </td>
                            <td style="text-align: center;"><?php echo intval($user->total_pages); ?></td>
                            <td style="text-align: center;">
                                <?php if ($user->active_count > 0): ?>
                                    <span class="wba-badge green"><?php echo intval($user->active_count); ?></span>
                                <?php else: ?>
                                    <span class="wba-badge">0</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="wba-table-actions">
                                    <a href="<?php echo admin_url('admin.php?page=wba-access&s=' . urlencode($user->user_email)); ?>" 
                                       class="button button-small">
                                        📋 Acessos
                                    </a>
                                    <a href="<?php echo admin_url('user-edit.php?user_id=' . $user->ID); ?>" 
                                       class="button button-small">
                                        ✏️ Editar
                                    </a>
                                    <?php if ($user->ID != get_current_user_id()): ?>
                                    <a href="<?php echo wp_nonce_url(admin_url('admin.php?page=wba-users&action=delete_user&user_id=' . $user->ID), 'delete_user'); ?>" 
                                       class="button button-small"
                                       onclick="return confirm('ATENÇÃO: Isso vai excluir permanentemente o usuário e todos seus acessos. Deseja continuar?')">
                                        🗑️ Excluir
                                    </a>
                                    <?php endif; ?>
                                    <button class="button button-small" onclick="showUserPages(<?php echo $user->ID; ?>)">
                                        📚 Webbooks
                                    </button>
                                </div>
                            </td>
                        </tr>

                        <!-- Hidden row for user pages -->
                        <tr id="user-pages-<?php echo $user->ID; ?>" style="display: none;">
                            <td colspan="8" style="background: #f8fafc; padding: 24px;">
                                <?php
                                $user_pages = $wpdb->get_results($wpdb->prepare(
                                    "SELECT a.*, p.post_title
                                     FROM $table a
                                     LEFT JOIN {$wpdb->posts} p ON p.ID = a.page_id
                                     WHERE a.user_id = %d
                                     ORDER BY p.post_title ASC",
                                    $user->ID
                                ));

                                if ($user_pages):
                                ?>
                                    <h4 style="margin: 0 0 16px 0;">📚 Webbooks do usuário:</h4>
                                    <div style="display: grid; gap: 8px;">
                                        <?php foreach ($user_pages as $page): 
                                            $status = $page->active ? '✅' : '❌';
                                            $expires = $page->expires_at ? date_i18n('d/m/Y', strtotime($page->expires_at)) : 'Sem prazo';
                                            $price = $page->purchase_price > 0 ? 'R$ ' . number_format($page->purchase_price, 2, ',', '.') : 'Grátis';
                                            ?>
                                            <div style="background: white; padding: 12px; border-radius: 8px; border: 1px solid #e2e8f0;">
                                                <strong><?php echo esc_html($page->post_title ?: 'Página #' . $page->page_id); ?></strong>
                                                <span style="margin-left: 8px;"><?php echo $status; ?></span>
                                                <br>
                                                <small style="color: #64748b;">
                                                    Expira: <?php echo $expires; ?> • 
                                                    Valor: <?php echo $price; ?> • 
                                                    Comprado: <?php echo date_i18n('d/m/Y', strtotime($page->purchase_date)); ?>
                                                </small>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php else: ?>
                                    <p style="color: #64748b;">Este usuário não tem acesso a nenhum webbook.</p>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <script>
    function showUserPages(userId) {
        var row = document.getElementById('user-pages-' + userId);
        if (row.style.display === 'none') {
            // Close all other rows
            document.querySelectorAll('[id^="user-pages-"]').forEach(function(el) {
                el.style.display = 'none';
            });
            row.style.display = 'table-row';
        } else {
            row.style.display = 'none';
        }
    }
    </script>
    <?php
}

// PURCHASE HISTORY PAGE
function wba_history_page() {
    global $wpdb;
    $table = $wpdb->prefix . 'webbook_access';

    // Date filters
    $start_date = isset($_GET['start_date']) ? sanitize_text_field($_GET['start_date']) : date('Y-m-01');
    $end_date = isset($_GET['end_date']) ? sanitize_text_field($_GET['end_date']) : date('Y-m-d');

    // Get purchases
    $purchases = $wpdb->get_results($wpdb->prepare(
        "SELECT a.*, u.user_email, u.display_name, p.post_title
         FROM $table a
         LEFT JOIN {$wpdb->users} u ON u.ID = a.user_id
         LEFT JOIN {$wpdb->posts} p ON p.ID = a.page_id
         WHERE a.purchase_date BETWEEN %s AND %s
         AND a.purchase_price > 0
         ORDER BY a.purchase_date DESC",
        $start_date . ' 00:00:00',
        $end_date . ' 23:59:59'
    ));

    // Calculate totals
    $total_revenue = 0;
    foreach ($purchases as $purchase) {
        $total_revenue += $purchase->purchase_price;
    }

    ?>
    <div class="wrap wba-admin-wrap">
        <div class="wba-admin-header">
            <h1 class="wba-admin-title">📈 Histórico de Compras</h1>
            <p style="color: #64748b;">Acompanhe todas as vendas de webbooks</p>
        </div>

        <!-- Stats -->
        <div class="wba-stats-grid" style="grid-template-columns: repeat(3, 1fr);">
            <div class="wba-stat-card">
                <div class="wba-stat-value"><?php echo count($purchases); ?></div>
                <div class="wba-stat-label">Total de Vendas</div>
            </div>

            <div class="wba-stat-card">
                <div class="wba-stat-value">R$ <?php echo number_format($total_revenue, 2, ',', '.'); ?></div>
                <div class="wba-stat-label">Receita Total</div>
            </div>

            <div class="wba-stat-card">
                <div class="wba-stat-value">
                    R$ <?php echo $purchases ? number_format($total_revenue / count($purchases), 2, ',', '.') : '0,00'; ?>
                </div>
                <div class="wba-stat-label">Ticket Médio</div>
            </div>
        </div>

        <!-- Filters -->
        <div class="wba-filter-bar">
            <h3 style="margin: 0 0 16px 0; font-size: 18px; font-weight: 600;">Filtrar por Período</h3>
            <form method="get">
                <input type="hidden" name="page" value="wba-history">

                <div class="wba-filter-group">
                    <label class="wba-filter-label">Data Inicial</label>
                    <input type="date" name="start_date" value="<?php echo esc_attr($start_date); ?>">
                </div>

                <div class="wba-filter-group">
                    <label class="wba-filter-label">Data Final</label>
                    <input type="date" name="end_date" value="<?php echo esc_attr($end_date); ?>">
                </div>

                <div class="wba-filter-group" style="align-self: flex-end;">
                    <button type="submit" class="button button-primary">Filtrar</button>
                    <a href="?page=wba-history" class="button">Este Mês</a>
                </div>
            </form>
        </div>

        <!-- Table -->
        <div class="wba-table-wrap">
            <table class="wba-table">
                <thead>
                    <tr>
                        <th>Data</th>
                        <th>Horário</th>
                        <th>Cliente</th>
                        <th>E-mail</th>
                        <th>Webbook</th>
                        <th>Valor</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($purchases): ?>
                        <?php foreach ($purchases as $purchase): 
                            $purchase_date = strtotime($purchase->purchase_date);
                            ?>
                            <tr>
                                <td><strong><?php echo date_i18n('d/m/Y', $purchase_date); ?></strong></td>
                                <td><?php echo date_i18n('H:i', $purchase_date); ?></td>
                                <td><?php echo esc_html($purchase->display_name ?: 'Usuário #' . $purchase->user_id); ?></td>
                                <td><?php echo esc_html($purchase->user_email); ?></td>
                                <td><?php echo esc_html($purchase->post_title ?: 'Página #' . $purchase->page_id); ?></td>
                                <td><strong style="color: #059669;">R$ <?php echo number_format($purchase->purchase_price, 2, ',', '.'); ?></strong></td>
                                <td>
                                    <?php if ($purchase->active): ?>
                                        <span class="wba-badge green">Ativo</span>
                                    <?php else: ?>
                                        <span class="wba-badge red">Inativo</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="7" style="text-align: center; padding: 40px;">
                                Nenhuma compra encontrada neste período.
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php
}

// Export CSV
add_action('admin_init', function() {
    if (isset($_GET['wba_export']) && current_user_can('manage_options')) {
        global $wpdb;
        $table = $wpdb->prefix . 'webbook_access';

        $data = $wpdb->get_results("
            SELECT a.*, u.user_email, u.display_name, p.post_title
            FROM $table a
            LEFT JOIN {$wpdb->users} u ON u.ID = a.user_id
            LEFT JOIN {$wpdb->posts} p ON p.ID = a.page_id
            ORDER BY a.id DESC
        ");

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=webbook-access-' . date('Y-m-d') . '.csv');

        $output = fopen('php://output', 'w');
        fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF)); // UTF-8 BOM

        fputcsv($output, ['Nome', 'E-mail', 'Página', 'Status', 'Valor', 'Data Compra', 'Expira', 'Último Acesso', 'Total Acessos']);

        foreach ($data as $row) {
            $status = $row->active ? 'Ativo' : 'Inativo';
            fputcsv($output, [
                $row->display_name,
                $row->user_email,
                $row->post_title,
                $status,
                $row->purchase_price > 0 ? 'R$ ' . number_format($row->purchase_price, 2, ',', '.') : '-',
                $row->purchase_date ? date_i18n('d/m/Y H:i', strtotime($row->purchase_date)) : '-',
                $row->expires_at ? date_i18n('d/m/Y', strtotime($row->expires_at)) : 'Sem prazo',
                $row->last_accessed ? date_i18n('d/m/Y H:i', strtotime($row->last_accessed)) : 'Nunca',
                $row->access_count
            ]);
        }

        fclose($output);
        exit;
    }
});

?>?>
