<?php
/**
 * Mobile app REST API, configuration sync, UA Project Manager ad blocks & UA Pay Box monetization bridge.
 */
if (!defined('ABSPATH')) {
    exit;
}

final class UA_Light_Alert_Mobile_API {
    const MOBILE_SETTINGS_KEY = 'ua_light_mobile_settings';
    const DEVICES_KEY         = 'ua_light_mobile_devices';
    const UAPM_PROJECT_SLUG   = 'ua-light-alert';
    const UAPM_DEFAULT_ID     = 18;
    const UPB_SERVICE_SLUG    = 'ua-light-alert';
    const REMOTE_MANAGER_URL  = 'https://uaserver.pp.ua';
    const DEFAULT_APK_URL     = 'https://github.com/portallcomua/UA-Light-Alert/releases/latest/download/ua-light-alert.apk';

    public function __construct() {
        add_action('rest_api_init', [$this, 'register_routes']);
        add_action('admin_init', [$this, 'handle_admin_actions']);
    }

    public static function default_mobile_settings() {
        return [
            'apk_download_url' => self::DEFAULT_APK_URL,
            'play_store_url'   => '',
        ];
    }

    public static function get_mobile_settings() {
        $raw = get_option(self::MOBILE_SETTINGS_KEY, []);
        $settings = wp_parse_args(is_array($raw) ? $raw : [], self::default_mobile_settings());
        if (empty($settings['apk_download_url'])) {
            $settings['apk_download_url'] = self::DEFAULT_APK_URL;
        }
        return [
            'apk_download_url' => esc_url_raw((string) $settings['apk_download_url']),
            'play_store_url'   => esc_url_raw((string) ($settings['play_store_url'] ?? '')),
        ];
    }

    public static function get_effective_app_install_url() {
        $mobile = self::get_mobile_settings();
        if (!empty($mobile['play_store_url'])) {
            return $mobile['play_store_url'];
        }
        if (!empty($mobile['apk_download_url'])) {
            return $mobile['apk_download_url'];
        }
        return self::DEFAULT_APK_URL;
    }

    public static function get_region_data_urls($region) {
        $region = sanitize_key((string) $region);
        $map = [
            'kyiv' => [
                'https://raw.githubusercontent.com/uapowerguardkit/outage-data-ua/main/data/kyiv.json',
            ],
            'kyiv-region' => [
                'https://raw.githubusercontent.com/uapowerguardkit/outage-data-ua/main/data/kyiv-region.json',
            ],
            'odesa' => [
                'https://raw.githubusercontent.com/uapowerguardkit/outage-data-ua/main/data/odesa.json',
            ],
            'dnipro' => [
                'https://raw.githubusercontent.com/uapowerguardkit/outage-data-ua/main/data/dnipro.json',
            ],
            'lviv' => [
                'https://raw.githubusercontent.com/yaroslav2901/OE_OUTAGE_DATA/main/data/Lvivoblenerho.json',
                'https://raw.githubusercontent.com/uapowerguardkit/outage-data-ua/main/data/lviv.json',
            ],
            'kharkiv' => [
                'https://raw.githubusercontent.com/yaroslav2901/OE_OUTAGE_DATA/main/data/Kharkivoblenerho.json',
                'https://raw.githubusercontent.com/uapowerguardkit/outage-data-ua/main/data/kharkiv.json',
            ],
        ];
        if (isset($map[$region])) {
            return $map[$region];
        }
        return [
            'https://raw.githubusercontent.com/uapowerguardkit/outage-data-ua/main/data/' . rawurlencode($region) . '.json',
        ];
    }

    public static function get_regions() {
        return [
            ['id' => 'kyiv', 'name' => 'Київ', 'data_url' => self::get_region_data_urls('kyiv')[0]],
            ['id' => 'kyiv-region', 'name' => 'Київська область', 'data_url' => self::get_region_data_urls('kyiv-region')[0]],
            ['id' => 'odesa', 'name' => 'Одеська область', 'data_url' => self::get_region_data_urls('odesa')[0]],
            ['id' => 'dnipro', 'name' => 'Дніпропетровська область', 'data_url' => self::get_region_data_urls('dnipro')[0]],
            ['id' => 'lviv', 'name' => 'Львівська область', 'data_url' => self::get_region_data_urls('lviv')[0]],
            ['id' => 'kharkiv', 'name' => 'Харківська область', 'data_url' => self::get_region_data_urls('kharkiv')[0]],
        ];
    }

    public function register_routes() {
        register_rest_route('ua-light-alert/v1', '/config', [
            'methods'             => 'GET',
            'callback'            => [$this, 'rest_get_config'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('ua-light-alert/v1', '/schedule', [
            'methods'             => 'GET',
            'callback'            => [$this, 'rest_get_schedule'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('ua-light-alert/v1', '/ads', [
            'methods'             => 'GET',
            'callback'            => [$this, 'rest_get_ads'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('ua-light-alert/v1', '/ads/track', [
            'methods'             => 'POST',
            'callback'            => [$this, 'rest_track_ad'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('ua-light-alert/v1', '/license/activate', [
            'methods'             => 'POST',
            'callback'            => [$this, 'rest_activate_license'],
            'permission_callback' => '__return_true',
        ]);
    }

    private static function call_rest_endpoint($method, $route, $query = [], $json_body = null) {
        if (function_exists('rest_get_server') && function_exists('rest_do_request')) {
            $server = rest_get_server();
            $routes = is_object($server) ? $server->get_routes() : [];
            $prefix = '/' . ltrim(explode('/', ltrim($route, '/'))[0] . '/' . (explode('/', ltrim($route, '/'))[1] ?? ''), '/');
            $has_local_namespace = false;
            foreach (array_keys((array) $routes) as $registered) {
                if (strpos($registered, $prefix) === 0) {
                    $has_local_namespace = true;
                    break;
                }
            }
            if ($has_local_namespace) {
                $request = new WP_REST_Request($method, $route);
                if (!empty($query)) {
                    $request->set_query_params($query);
                }
                if ($json_body !== null) {
                    $request->set_header('Content-Type', 'application/json');
                    $request->set_body(wp_json_encode($json_body));
                }
                $response = rest_do_request($request);
                if ($response instanceof WP_REST_Response && !$response->is_error()) {
                    $data = $response->get_data();
                    return is_array($data) ? $data : null;
                }
            }
        }

        $url = rtrim(self::REMOTE_MANAGER_URL, '/') . '/wp-json' . $route;
        if (!empty($query)) {
            $url = add_query_arg($query, $url);
        }
        $args = [
            'timeout' => 8,
            'headers' => [
                'Accept'     => 'application/json',
                'User-Agent' => 'UA-Light-Alert/4.9.3',
            ],
        ];
        if (strtoupper($method) === 'POST') {
            $args['headers']['Content-Type'] = 'application/json; charset=UTF-8';
            $args['body'] = wp_json_encode($json_body ?: []);
            $res = wp_remote_post($url, $args);
        } else {
            $res = wp_remote_get($url, $args);
        }

        if (is_wp_error($res)) {
            return null;
        }
        $code = (int) wp_remote_retrieve_response_code($res);
        if ($code < 200 || $code >= 300) {
            return null;
        }
        $decoded = json_decode(wp_remote_retrieve_body($res), true);
        return is_array($decoded) ? $decoded : null;
    }

    public static function get_uapm_project_id() {
        static $resolved = null;
        if ($resolved !== null) {
            return $resolved;
        }

        if (class_exists('UAPM_Projects') && method_exists('UAPM_Projects', 'get_by_slug')) {
            $project = UAPM_Projects::get_by_slug(self::UAPM_PROJECT_SLUG);
            if (is_object($project) && !empty($project->id)) {
                $resolved = (int) $project->id;
                return $resolved;
            }
            if (is_array($project) && !empty($project['id'])) {
                $resolved = (int) $project['id'];
                return $resolved;
            }
        }

        global $wpdb;
        if (isset($wpdb)) {
            $projects_table = $wpdb->prefix . 'uapm_projects';
            $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $projects_table));
            if ($exists === $projects_table) {
                $id = (int) $wpdb->get_var(
                    $wpdb->prepare("SELECT id FROM {$projects_table} WHERE slug = %s LIMIT 1", self::UAPM_PROJECT_SLUG)
                );
                if ($id > 0) {
                    $resolved = $id;
                    return $resolved;
                }
            }
        }

        $remote = self::call_rest_endpoint('GET', '/uapm/v1/projects/' . self::UAPM_PROJECT_SLUG);
        if (is_array($remote) && !empty($remote['project']['id'])) {
            $resolved = (int) $remote['project']['id'];
            return $resolved;
        }

        $resolved = self::UAPM_DEFAULT_ID;
        return $resolved;
    }

    public static function is_uapm_active_locally() {
        global $wpdb;
        if (class_exists('UAPM_Projects') || function_exists('\\UAPM\\PayBox\\upb_service_id')) {
            return true;
        }
        if (isset($wpdb)) {
            $table = $wpdb->prefix . 'uapm_ad_blocks';
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table) {
                return true;
            }
        }
        return false;
    }

    private static function build_ad_item($html, $name = '', $target_url = '', $image_url = '', $block_id = 0) {
        $clean_html = wp_kses_post((string) $html);
        $clean_image = esc_url_raw((string) $image_url);
        $clean_target = esc_url_raw((string) $target_url);

        if ($clean_html === '' && $clean_image !== '') {
            $img_tag = '<img src="' . esc_url($clean_image) . '" alt="' . esc_attr($name ?: 'Реклама') . '" style="max-width:100%;height:auto;border-radius:6px;">';
            $clean_html = $clean_target !== ''
                ? '<a href="' . esc_url($clean_target) . '" target="_blank" rel="noopener noreferrer">' . $img_tag . '</a>'
                : $img_tag;
        } elseif ($clean_html !== '' && $clean_target !== '' && stripos($clean_html, '<a ') === false) {
            $clean_html = '<a href="' . esc_url($clean_target) . '" target="_blank" rel="noopener noreferrer">' . $clean_html . '</a>';
        }

        $primary_url = $clean_target;
        if ($primary_url === '' && preg_match('/href=["\']([^"\']+)["\']/i', $clean_html, $m)) {
            $primary_url = esc_url_raw(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'));
        }

        $parsed_img = $clean_image;
        if ($parsed_img === '' && preg_match('/<img[^>]+src=["\']([^"\']+)["\']/i', $clean_html, $img_match)) {
            $parsed_img = esc_url_raw(html_entity_decode($img_match[1], ENT_QUOTES, 'UTF-8'));
        }

        $alt_text = '';
        if (preg_match('/<img[^>]+alt=["\']([^"\']*)["\']/i', $clean_html, $alt_match)) {
            $alt_text = trim(html_entity_decode($alt_match[1], ENT_QUOTES, 'UTF-8'));
        }

        $plain_text = trim(wp_strip_all_tags($clean_html));
        if ($clean_html === '' && $parsed_img === '' && $plain_text === '') {
            return null;
        }

        return [
            'block_id'    => (int) $block_id,
            'name'        => sanitize_text_field((string) ($name ?: $alt_text)),
            'html'        => $clean_html,
            'text'        => $plain_text,
            'image_url'   => $parsed_img,
            'alt'         => $alt_text,
            'primary_url' => $primary_url,
        ];
    }

    public static function get_uapm_ad_items() {
        $items = [];
        $project_id = self::get_uapm_project_id();
        $today = current_time('Y-m-d');

        // 1. Read directly from UA Project Manager table `wp_uapm_ad_blocks` (read-only).
        global $wpdb;
        if (isset($wpdb) && $project_id > 0) {
            $table = $wpdb->prefix . 'uapm_ad_blocks';
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table) {
                $rows = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT * FROM {$table} WHERE status = 'active' AND (start_date = '' OR start_date IS NULL OR start_date <= %s) AND (end_date = '' OR end_date IS NULL OR end_date >= %s) ORDER BY id DESC LIMIT 50",
                        $today,
                        $today
                    ),
                    ARRAY_A
                );
                foreach ((array) $rows as $row) {
                    $ids = json_decode((string) ($row['project_ids'] ?? ''), true);
                    if (!is_array($ids) || !in_array($project_id, array_map('intval', $ids), true)) {
                        continue;
                    }
                    $item = self::build_ad_item(
                        $row['banner_html'] ?? '',
                        $row['title'] ?? ($row['name'] ?? ''),
                        $row['target_url'] ?? '',
                        $row['banner_image'] ?? '',
                        absint($row['id'] ?? 0)
                    );
                    if ($item !== null) {
                        $items[] = $item;
                    }
                }
            }
        }

        // 2. Query UAPM REST endpoint `/uapm/v1/ad/ua-light-alert` when local table had no items.
        if (empty($items)) {
            $ad_resp = self::call_rest_endpoint('GET', '/uapm/v1/ad/' . self::UAPM_PROJECT_SLUG);
            if (is_array($ad_resp) && !empty($ad_resp['active']) && !empty($ad_resp['html'])) {
                $item = self::build_ad_item(
                    $ad_resp['html'],
                    $ad_resp['title'] ?? ($ad_resp['name'] ?? ''),
                    $ad_resp['target_url'] ?? ($ad_resp['url'] ?? ''),
                    $ad_resp['banner_image'] ?? ($ad_resp['image'] ?? ''),
                    absint($ad_resp['block_id'] ?? ($ad_resp['id'] ?? 0))
                );
                if ($item !== null) {
                    $items[] = $item;
                }
            }
        }

        // 3. Fallback to `/uapm/v1/project-config/ua-light-alert` banner if enabled there.
        if (empty($items)) {
            $cfg_resp = self::call_rest_endpoint('GET', '/uapm/v1/project-config/' . self::UAPM_PROJECT_SLUG);
            if (is_array($cfg_resp) && !empty($cfg_resp['advertising_available']) && !empty($cfg_resp['project_banner_html'])) {
                $item = self::build_ad_item($cfg_resp['project_banner_html'], 'Партнер', '', '', 0);
                if ($item !== null) {
                    $items[] = $item;
                }
            }
        }

        return $items;
    }

    public static function track_uapm_ad_event($type, $region = '', $group = '', $block_id = 0) {
        if (!in_array($type, ['impression', 'click'], true)) {
            return false;
        }
        self::call_rest_endpoint('POST', '/uapm/v1/event', [], [
            'project'    => self::UAPM_PROJECT_SLUG,
            'project_id' => self::get_uapm_project_id(),
            'event'      => $type === 'click' ? 'ad_click' : 'ad_impression',
            'type'       => $type,
            'block_id'   => absint($block_id),
            'region'     => sanitize_text_field((string) $region),
            'group'      => sanitize_text_field((string) $group),
        ]);
        return true;
    }

    public static function get_paybox_service() {
        $service = null;

        if (function_exists('\\UAPM\\PayBox\\upb_service_id') && class_exists('\\UAPM\\PayBox\\UPB_Services')) {
            $service_id = (int) call_user_func('\\UAPM\\PayBox\\upb_service_id', self::UPB_SERVICE_SLUG);
            if ($service_id > 0) {
                $raw = \UAPM\PayBox\UPB_Services::get($service_id);
                if (is_array($raw)) {
                    $service = $raw;
                }
            }
        }

        if ($service === null) {
            $resp = self::call_rest_endpoint('GET', '/upb/v1/service', ['service' => self::UPB_SERVICE_SLUG]);
            if (is_array($resp) && isset($resp['slug'])) {
                $service = $resp;
            }
        }

        if (!is_array($service)) {
            return [
                'id'              => 0,
                'slug'            => self::UPB_SERVICE_SLUG,
                'name'            => 'UA Light Alert',
                'enabled'         => false,
                'price_label'     => '',
                'payment_url'     => '',
                'checkout_url'    => '',
                'privat_enabled'  => false,
                'privat_url'      => '',
                'privat_details'  => '',
                'days'            => 30,
                'lifetime'        => false,
                'payment_mode'    => 'freemius',
                'connected'       => false,
            ];
        }

        $enabled = !empty($service['enabled']);
        $price_uah = isset($service['price_uah']) ? (float) $service['price_uah'] : 0;
        $price_usd = isset($service['price_usd']) ? (float) $service['price_usd'] : 0;
        $price_label = trim((string) ($service['price'] ?? ''));
        if ($price_label === '' && $price_uah > 0) {
            $price_label = number_format_i18n($price_uah, 0) . ' грн';
        } elseif ($price_label === '' && $price_usd > 0) {
            $price_label = '$' . rtrim(rtrim(number_format($price_usd, 2, '.', ''), '0'), '.');
        } elseif ($price_label === '') {
            $price_label = 'PRO-доступ';
        }

        $checkout_url = esc_url_raw((string) ($service['checkout_url'] ?? ($service['url'] ?? '')));
        $privat_enabled = !empty($service['privat_enabled']) || !empty($service['privat_konvert_enabled']);
        $privat_url = esc_url_raw((string) ($service['privat_url'] ?? ($service['privat_konvert_url'] ?? '')));
        $payment_url = $checkout_url !== '' ? $checkout_url : ($privat_enabled ? $privat_url : '');
        $days = isset($service['days']) ? max(1, min(3650, absint($service['days']))) : 30;

        return [
            'id'              => (int) ($service['id'] ?? 0),
            'slug'            => (string) ($service['slug'] ?? self::UPB_SERVICE_SLUG),
            'name'            => (string) ($service['name'] ?? 'UA Light Alert'),
            'enabled'         => $enabled,
            'price_label'     => $price_label,
            'payment_url'     => $payment_url,
            'checkout_url'    => $checkout_url,
            'privat_enabled'  => $privat_enabled,
            'privat_url'      => $privat_url,
            'privat_details'  => sanitize_textarea_field((string) ($service['privat_details'] ?? '')),
            'days'            => $days,
            'lifetime'        => !empty($service['lifetime']),
            'payment_mode'    => sanitize_key((string) ($service['payment_mode'] ?? 'freemius')),
            'connected'       => true,
        ];
    }

    private function check_paybox_entitlement($email_or_key, $device_id = '') {
        $identity = trim((string) $email_or_key);
        if ($identity === '') {
            return ['active' => false, 'code' => '', 'email' => '', 'message' => ''];
        }

        if (is_email($identity)) {
            $email = sanitize_email($identity);
            $status = self::call_rest_endpoint('GET', '/upb/v1/status', [
                'service' => self::UPB_SERVICE_SLUG,
                'email'   => $email,
            ]);
            if (is_array($status) && !empty($status['premium'])) {
                if ($device_id !== '') {
                    self::call_rest_endpoint('POST', '/upb/v1/device/register', [], [
                        'service'    => self::UPB_SERVICE_SLUG,
                        'device_id'  => $device_id,
                        'group_id'   => $device_id,
                        'email'      => $email,
                    ]);
                }
                return [
                    'active'  => true,
                    'code'    => $email,
                    'email'   => $email,
                    'message' => 'Оплату підтверджено через UA Pay Box!',
                ];
            }

            $lic_status = self::call_rest_endpoint('POST', '/upb/v1/license/status', [], [
                'service' => self::UPB_SERVICE_SLUG,
                'email'   => $email,
            ]);
            if (is_array($lic_status) && !empty($lic_status['valid'])) {
                if ($device_id !== '') {
                    self::call_rest_endpoint('POST', '/upb/v1/device/register', [], [
                        'service'   => self::UPB_SERVICE_SLUG,
                        'device_id' => $device_id,
                        'group_id'  => $device_id,
                        'email'     => $email,
                    ]);
                }
                return [
                    'active'  => true,
                    'code'    => $email,
                    'email'   => $email,
                    'message' => 'PRO-ліцензію підтверджено через UA Pay Box!',
                ];
            }

            return [
                'active'  => false,
                'code'    => '',
                'email'   => $email,
                'message' => 'Для цього email оплату в UA Pay Box ще не знайдено.',
            ];
        }

        $clean_key = $this->normalize_license_code($identity);
        if ($clean_key === '') {
            return ['active' => false, 'code' => '', 'email' => '', 'message' => 'Вкажіть коректний email або ключ ліцензії.'];
        }

        $validate = self::call_rest_endpoint('POST', '/uapm/v1/license/validate', [], [
            'project'     => self::UAPM_PROJECT_SLUG,
            'license_key' => $clean_key,
            'device_id'   => $device_id,
        ]);
        if (is_array($validate) && !empty($validate['valid'])) {
            return [
                'active'  => true,
                'code'    => $clean_key,
                'email'   => sanitize_email((string) ($validate['email'] ?? '')),
                'message' => 'Ліцензію активовано через UA Project Manager!',
            ];
        }

        return [
            'active'  => false,
            'code'    => '',
            'email'   => '',
            'message' => sanitize_text_field((string) ($validate['message'] ?? 'Ліцензію не знайдено в UA Project Manager / Pay Box.')),
        ];
    }

    private function normalize_device_id($raw) {
        $clean = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', (string) $raw));
        return substr($clean, 0, 64);
    }

    private function normalize_license_code($raw) {
        $clean = strtoupper(preg_replace('/[^A-Za-z0-9-]/', '', (string) $raw));
        return substr($clean, 0, 64);
    }

    private function evaluate_pro_status($device_id, $app_version = '') {
        $paybox = self::get_paybox_service();
        $now = time();

        $devices = get_option(self::DEVICES_KEY, []);
        if (!is_array($devices)) {
            $devices = [];
        }
        $device_key = $device_id !== '' ? hash('sha256', $device_id) : '';
        $device_record = ($device_key !== '' && isset($devices[$device_key]) && is_array($devices[$device_key]))
            ? $devices[$device_key]
            : [];

        if ($device_key !== '') {
            if (empty($device_record)) {
                $device_record = [
                    'device_id'    => $device_id,
                    'first_seen'   => $now,
                    'last_seen'    => $now,
                    'license_code' => '',
                    'email'        => '',
                    'app_version'  => $app_version,
                ];
            } else {
                $device_record['last_seen'] = $now;
                if ($app_version !== '') {
                    $device_record['app_version'] = $app_version;
                }
            }
            $devices[$device_key] = $device_record;
            if (count($devices) > 5000) {
                uasort($devices, function ($a, $b) {
                    return ($a['last_seen'] ?? 0) <=> ($b['last_seen'] ?? 0);
                });
                $devices = array_slice($devices, -4000, null, true);
            }
            update_option(self::DEVICES_KEY, $devices, false);
        }

        $trial_days = max(1, (int) ($paybox['days'] ?: 30));
        $payment_note = $paybox['privat_details'] !== ''
            ? $paybox['privat_details']
            : 'Після оплати через Послуги РейБокс введіть ваш email або ключ ліцензії нижче.';

        if (empty($paybox['enabled'])) {
            return [
                'monetization_enabled' => false,
                'has_pro_access'       => true,
                'status'               => 'free',
                'trial_days_total'     => $trial_days,
                'trial_days_left'      => $trial_days,
                'price_label'          => (string) $paybox['price_label'],
                'payment_url'          => (string) $paybox['payment_url'],
                'privat_url'           => (string) $paybox['privat_url'],
                'payment_note'         => $payment_note,
                'license_code'         => '',
            ];
        }

        $saved_identity = !empty($device_record['email'])
            ? (string) $device_record['email']
            : (string) ($device_record['license_code'] ?? '');
        if ($saved_identity !== '') {
            $check = $this->check_paybox_entitlement($saved_identity, $device_id);
            if (!empty($check['active'])) {
                return [
                    'monetization_enabled' => true,
                    'has_pro_access'       => true,
                    'status'               => 'licensed',
                    'trial_days_total'     => $trial_days,
                    'trial_days_left'      => $trial_days,
                    'price_label'          => (string) $paybox['price_label'],
                    'payment_url'          => (string) $paybox['payment_url'],
                    'privat_url'           => (string) $paybox['privat_url'],
                    'payment_note'         => $payment_note,
                    'license_code'         => $check['code'],
                ];
            }
        }

        $first_seen = !empty($device_record['first_seen']) ? (int) $device_record['first_seen'] : $now;
        $trial_seconds = $trial_days * DAY_IN_SECONDS;
        $remaining_seconds = ($first_seen + $trial_seconds) - $now;
        $days_left = max(0, (int) ceil($remaining_seconds / DAY_IN_SECONDS));
        $in_trial = $remaining_seconds > 0;

        return [
            'monetization_enabled' => true,
            'has_pro_access'       => $in_trial,
            'status'               => $in_trial ? 'trial' : 'expired',
            'trial_days_total'     => $trial_days,
            'trial_days_left'      => $days_left,
            'price_label'          => (string) $paybox['price_label'],
            'payment_url'          => (string) $paybox['payment_url'],
            'privat_url'           => (string) $paybox['privat_url'],
            'payment_note'         => $payment_note,
            'license_code'         => '',
        ];
    }

    public function rest_get_config(WP_REST_Request $request) {
        $device_id = $this->normalize_device_id($request->get_param('device_id'));
        $app_version = sanitize_text_field((string) $request->get_param('app_version'));

        $raw_settings = get_option('ua_light_settings', []);
        $raw_settings = is_array($raw_settings) ? $raw_settings : [];
        $defaults = [
            'notice_minutes' => 5,
            'alert_mode'     => 'both',
            'sound_url'      => '',
            'sound_off_url'  => '',
            'sound_on_url'   => '',
            'voice_enabled'  => 1,
            'voice_gender'   => 'female',
            'voice_rate'     => 0.95,
            'voice_pitch'    => 1.0,
            'voice_text_off' => 'Увага! За графіком очікується відключення електроенергії.',
            'voice_text_on'  => 'Увага! За графіком очікується відновлення електропостачання.',
            'voice_volume'   => 80,
            'sound_volume'   => 80,
            'alert_repeat'   => 0,
            'quiet_start'    => '',
            'quiet_end'      => '',
        ];
        $settings = wp_parse_args($raw_settings, $defaults);
        if (empty($raw_settings['alert_mode'])) {
            $settings['alert_mode'] = !empty($settings['voice_enabled']) ? 'both' : 'audio';
        }
        if (empty($settings['sound_off_url']) && !empty($settings['sound_url'])) {
            $settings['sound_off_url'] = $settings['sound_url'];
        }
        if (empty($settings['sound_on_url']) && !empty($settings['sound_url'])) {
            $settings['sound_on_url'] = $settings['sound_url'];
        }

        $plugin_data = get_file_data(dirname(__DIR__) . '/ua-light-alert.php', ['Version' => 'Version']);
        $schedule_page = get_page_by_path('svitlo');
        $schedule_url = $schedule_page ? get_permalink($schedule_page) : (get_option('ua_light_schedule_page_url', '') ?: home_url('/'));
        $share_config = class_exists('UA_Light_Alert')
            ? UA_Light_Alert::get_effective_share_config()
            : [
                'url'         => $schedule_url,
                'title'       => 'Графік відключень світла та звукові сповіщення',
                'site_name'   => 'Графік відключень',
                'description' => 'Актуальний графік відключень електроенергії, зворотний таймер та голосові й звукові сповіщення про зміни.',
                'image_url'   => '',
            ];

        return new WP_REST_Response([
            'plugin_version' => $plugin_data['Version'] ?? '4.9.3',
            'site_name'      => 'Графік відключень',
            'schedule_url'   => $schedule_url,
            'share'          => [
                'url'         => (string) $share_config['url'],
                'title'       => (string) $share_config['title'],
                'site_name'   => (string) $share_config['site_name'],
                'description' => (string) $share_config['description'],
                'image_url'   => (string) $share_config['image_url'],
            ],
            'regions'        => self::get_regions(),
            'settings'       => [
                'notice_minutes' => (int) $settings['notice_minutes'],
                'alert_mode'     => (string) $settings['alert_mode'],
                'sound_off_url'  => (string) $settings['sound_off_url'],
                'sound_on_url'   => (string) $settings['sound_on_url'],
                'voice_enabled'  => !empty($settings['voice_enabled']),
                'voice_gender'   => (string) $settings['voice_gender'],
                'voice_rate'     => (float) $settings['voice_rate'],
                'voice_pitch'    => (float) $settings['voice_pitch'],
                'voice_text_off' => (string) $settings['voice_text_off'],
                'voice_text_on'  => (string) $settings['voice_text_on'],
                'voice_volume'   => (int) $settings['voice_volume'],
                'sound_volume'   => (int) $settings['sound_volume'],
                'alert_repeat'   => (int) $settings['alert_repeat'],
                'quiet_start'    => (string) $settings['quiet_start'],
                'quiet_end'      => (string) $settings['quiet_end'],
            ],
            'pro'            => $this->evaluate_pro_status($device_id, $app_version),
        ], 200);
    }

    public function rest_get_schedule(WP_REST_Request $request) {
        $region = sanitize_key((string) $request->get_param('region'));
        if ($region === '') {
            return new WP_REST_Response(['message' => 'Не вказано область.'], 400);
        }

        $cache_key = 'ua_light_schedule_' . md5($region);
        $cached = get_transient($cache_key);
        if (is_array($cached) && !empty($cached['fact']['data'])) {
            return new WP_REST_Response($cached, 200);
        }

        foreach (self::get_region_data_urls($region) as $url) {
            $response = wp_remote_get($url, [
                'timeout' => 12,
                'headers' => ['User-Agent' => 'UA-Light-Alert'],
            ]);
            if (is_wp_error($response) || 200 !== (int) wp_remote_retrieve_response_code($response)) {
                continue;
            }
            $data = json_decode(wp_remote_retrieve_body($response), true);
            if (is_array($data) && !empty($data['fact']['data']) && is_array($data['fact']['data'])) {
                set_transient($cache_key, $data, 45);
                return new WP_REST_Response($data, 200);
            }
        }

        return new WP_REST_Response(['message' => 'Не вдалося завантажити графік для обраної області.'], 502);
    }

    public function rest_activate_license(WP_REST_Request $request) {
        $body = $request->get_json_params();
        $device_id = $this->normalize_device_id($body['device_id'] ?? '');
        $identity = trim(sanitize_text_field((string) ($body['code'] ?? ($body['email'] ?? ''))));

        if ($device_id === '' || $identity === '') {
            return new WP_REST_Response([
                'success' => false,
                'message' => 'Вкажіть email оплати або ключ ліцензії.',
            ], 400);
        }

        $check = $this->check_paybox_entitlement($identity, $device_id);
        if (empty($check['active'])) {
            return new WP_REST_Response([
                'success' => false,
                'message' => $check['message'] ?: 'Оплату або ключ не знайдено в UA Pay Box.',
            ], 404);
        }

        $devices = get_option(self::DEVICES_KEY, []);
        if (!is_array($devices)) {
            $devices = [];
        }
        $key = hash('sha256', $device_id);
        if (!isset($devices[$key]) || !is_array($devices[$key])) {
            $devices[$key] = [
                'device_id'  => $device_id,
                'first_seen' => time(),
                'last_seen'  => time(),
            ];
        }
        $devices[$key]['email'] = $check['email'];
        $devices[$key]['license_code'] = $check['code'];
        $devices[$key]['last_seen'] = time();
        update_option(self::DEVICES_KEY, $devices, false);

        return new WP_REST_Response([
            'success' => true,
            'message' => $check['message'] ?: 'Pro-функції активовано!',
            'pro'     => $this->evaluate_pro_status($device_id),
        ], 200);
    }

    public function rest_get_ads(WP_REST_Request $request) {
        return new WP_REST_Response([
            'ads' => self::get_uapm_ad_items(),
        ], 200);
    }

    public function rest_track_ad(WP_REST_Request $request) {
        $body = $request->get_json_params();
        $type = sanitize_key($body['type'] ?? '');
        $region = sanitize_text_field($body['region'] ?? '');
        $group = sanitize_text_field($body['group'] ?? '');
        $block_id = absint($body['block_id'] ?? 0);

        if (!in_array($type, ['impression', 'click'], true)) {
            return new WP_REST_Response(['success' => false], 400);
        }

        self::track_uapm_ad_event($type, $region, $group, $block_id);
        return new WP_REST_Response(['success' => true], 200);
    }

    public function handle_admin_actions() {
        if (!current_user_can('manage_options')) {
            return;
        }

        if (isset($_POST['ua_save_mobile_settings'])) {
            check_admin_referer('ua_mobile_settings_action');

            $apk_url = esc_url_raw(trim((string) wp_unslash($_POST['apk_download_url'] ?? '')));
            if ($apk_url === '') {
                $apk_url = self::DEFAULT_APK_URL;
            }
            $mobile_settings = [
                'apk_download_url' => $apk_url,
                'play_store_url'   => esc_url_raw(trim((string) wp_unslash($_POST['play_store_url'] ?? ''))),
            ];
            update_option(self::MOBILE_SETTINGS_KEY, $mobile_settings, false);

            wp_safe_redirect(admin_url('admin.php?page=ua-light-alert&msg=mobile_saved'));
            exit;
        }
    }

    public static function render_admin_section() {
        $mobile = self::get_mobile_settings();
        $devices = get_option(self::DEVICES_KEY, []);
        $device_count = is_array($devices) ? count($devices) : 0;
        $project_id = self::get_uapm_project_id();
        $ad_items = self::get_uapm_ad_items();
        $paybox = self::get_paybox_service();
        $ad_blocks_url = admin_url('admin.php?page=uapm-ad-blocks');
        $paybox_url = admin_url('admin.php?page=uapm-paybox-services');
        ?>
        <div style="background:#fff;padding:20px;border:1px solid #ccd0d4;margin:20px 0;">
            <h2>📱 Android-додаток («Встановити додаток»)</h2>
            <p class="description">
                Android-додаток підтягує налаштування сповіщень, рекламу та статус монетизації з
                <code><?php echo esc_html(rest_url('ua-light-alert/v1/config')); ?></code>.
                Зафіксовано пристроїв: <strong><?php echo absint($device_count); ?></strong>.
            </p>

            <form method="post">
                <?php wp_nonce_field('ua_mobile_settings_action'); ?>
                <table class="form-table">
                    <tr>
                        <th scope="row">Посилання на APK для кнопки «Встановити додаток»</th>
                        <td>
                            <input type="url" name="apk_download_url" class="large-text"
                                value="<?php echo esc_attr($mobile['apk_download_url']); ?>"
                                placeholder="<?php echo esc_attr(self::DEFAULT_APK_URL); ?>">
                            <p class="description">Використовується кнопкою <strong>«Встановити додаток»</strong> на сторінці графіка (якщо нижче не вказано посилання в Google Play).</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Посилання у Google Play (опційно)</th>
                        <td>
                            <input type="url" name="play_store_url" class="large-text"
                                value="<?php echo esc_attr($mobile['play_store_url']); ?>"
                                placeholder="https://play.google.com/store/apps/details?id=ua.pp.uaserver.lightalert">
                            <p class="description">Коли додаток буде опубліковано в Google Play, вставте це посилання сюди — кнопка «Встановити додаток» автоматично вестиме в Google Play.</p>
                        </td>
                    </tr>
                </table>
                <?php submit_button('Зберегти посилання додатка', 'primary', 'ua_save_mobile_settings'); ?>
            </form>
        </div>

        <div style="background:#fff;padding:20px;border:1px solid #ccd0d4;margin:20px 0;">
            <h2>🔗 Реклама та монетизація (UA Project Manager + РейБокс)</h2>
            <p class="description">
                Окреме керування рекламою та монетизацією перенесено в <strong>UA Project Manager</strong> (проєкт <code><?php echo esc_html(self::UAPM_PROJECT_SLUG); ?></code>, ID: <code><?php echo absint($project_id); ?></code>).
            </p>

            <table class="widefat striped" style="margin-top:12px;">
                <tbody>
                    <tr>
                        <td style="width:240px;"><strong>📢 Реклама (Рекламні блоки)</strong></td>
                        <td>
                            <?php if (!empty($ad_items)) : ?>
                                <span style="color:#155724;font-weight:600;">✔ Підключено · знайдено активних блоків: <?php echo absint(count($ad_items)); ?></span>
                            <?php else : ?>
                                <span style="color:#666;">Підключено до «Рекламні блоки» (зараз активних банерів для проєкту <code><?php echo esc_html(self::UAPM_PROJECT_SLUG); ?></code> немає)</span>
                            <?php endif; ?>
                            <div style="margin-top:6px;">
                                <a href="<?php echo esc_url($ad_blocks_url); ?>" class="button button-secondary">Налаштувати в «Рекламні блоки» →</a>
                            </div>
                        </td>
                    </tr>
                    <tr>
                        <td><strong>💰 Монетизація (Послуги РейБокс)</strong></td>
                        <td>
                            <?php if (!empty($paybox['enabled'])) : ?>
                                <span style="color:#155724;font-weight:600;">
                                    ✔ Увімкнено · Послуга #<?php echo absint($paybox['id']); ?> (<?php echo esc_html($paybox['price_label']); ?> · тріал <?php echo absint($paybox['days']); ?> дн.)
                                </span>
                            <?php elseif (!empty($paybox['connected'])) : ?>
                                <span style="color:#666;">
                                    Підключено (Послуга #<?php echo absint($paybox['id']); ?> зараз вимкнена в РейБокс — додаток безкоштовний)
                                </span>
                            <?php else : ?>
                                <span style="color:#b32d2e;">Послугу <code><?php echo esc_html(self::UPB_SERVICE_SLUG); ?></code> не знайдено в РейБокс</span>
                            <?php endif; ?>
                            <div style="margin-top:6px;">
                                <a href="<?php echo esc_url($paybox_url); ?>" class="button button-secondary">Налаштувати в «Послуги РейБокс» →</a>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <?php
    }
}
