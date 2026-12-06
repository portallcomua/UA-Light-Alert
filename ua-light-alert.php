<?php
/**
 * Plugin Name: UA Light Alert
 * Description: Графіки відключень та сповіщення про зміни електропостачання (реклама і монетизація через UA Project Manager).
 * Version: 4.9.3
 * Plugin URI: https://uaserver.pp.ua/svitlo/
 * Update URI: https://github.com/portallcomua/UA-Light-Alert
 * Author: UAServer
 * Author URI: https://uaserver.pp.ua/
 * Text Domain: ua-light-alert
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once plugin_dir_path(__FILE__) . 'includes/class-ua-light-alert-push.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-ua-light-alert-mobile-api.php';

final class UA_Light_Alert {

    private $settings_key = 'ua_light_settings';

    public function __construct() {
        add_shortcode('ua_light_schedule', [$this, 'render_frontend']);
        // Friendly Ukrainian alias; the legacy shortcode remains fully supported.
        add_shortcode('grafik_svitla', [$this, 'render_frontend']);

        add_action('admin_menu', [$this, 'add_admin_menu'], 99);
        add_filter('plugin_action_links_' . plugin_basename(__FILE__), [$this, 'add_plugin_action_links']);
        add_action('admin_init', [$this, 'handle_admin_actions']);
        add_action('wp_head', [$this, 'print_pwa_manifest']);
        add_action('wp_head', [$this, 'print_social_meta'], 20);
        add_action('template_redirect', [$this, 'serve_pwa_resources']);

        // Override Yoast SEO / OpenGraph tags on the schedule/share page so social cards never fall back to host branding.
        add_filter('wpseo_title', [$this, 'filter_wpseo_title'], 99);
        add_filter('wpseo_metadesc', [$this, 'filter_wpseo_description'], 99);
        add_filter('wpseo_opengraph_title', [$this, 'filter_wpseo_title'], 99);
        add_filter('wpseo_opengraph_desc', [$this, 'filter_wpseo_description'], 99);
        add_filter('wpseo_opengraph_site_name', [$this, 'filter_wpseo_site_name'], 99);
        add_filter('wpseo_opengraph_url', [$this, 'filter_wpseo_url'], 99);
        add_filter('wpseo_opengraph_image', [$this, 'filter_wpseo_image'], 99);
        add_filter('wpseo_add_opengraph_images', [$this, 'add_wpseo_opengraph_images'], 99);
        add_filter('wpseo_twitter_title', [$this, 'filter_wpseo_title'], 99);
        add_filter('wpseo_twitter_description', [$this, 'filter_wpseo_description'], 99);
        add_filter('wpseo_twitter_image', [$this, 'filter_wpseo_image'], 99);

        add_action('wp_ajax_ua_track_ad', [$this, 'track_ad_click']);
        add_action('wp_ajax_nopriv_ua_track_ad', [$this, 'track_ad_click']);

        add_action('wp_ajax_ua_get_ads', 'ua_light_get_ads');
        add_action('wp_ajax_nopriv_ua_get_ads', 'ua_light_get_ads');

        add_action('wp_ajax_ua_upload_voice_audio', [$this, 'ajax_upload_voice_audio']);
    }

    public static function get_plugin_version() {
        static $version = null;
        if ($version === null) {
            if (!function_exists('get_file_data')) {
                require_once ABSPATH . 'wp-includes/functions.php';
            }
            $data = get_file_data(__FILE__, ['Version' => 'Version']);
            $version = !empty($data['Version']) ? $data['Version'] : '4.9.3';
        }
        return $version;
    }


    public function print_pwa_manifest() {
        // Keep one stable manifest URL across page loads.
        $manifest_url = add_query_arg(['ua_light_manifest' => '1'], home_url('/'));
        $sw_url = add_query_arg(['ua_light_sw' => '1'], home_url('/'));
        $sw_scope = home_url('/');
        $apple_icon_url = plugin_dir_url(__FILE__) . 'assets/icons/ua-light-alert-icon-180.png';

        echo '<link rel="manifest" href="' . esc_url($manifest_url) . '">' . "\n";
        echo '<link rel="apple-touch-icon" sizes="180x180" href="' . esc_url($apple_icon_url) . '">' . "\n";
        echo '<meta name="mobile-web-app-capable" content="yes">' . "\n";
        echo '<meta name="apple-mobile-web-app-capable" content="yes">' . "\n";
        echo '<meta name="apple-mobile-web-app-title" content="Графік світла">' . "\n";
        echo '<meta name="apple-mobile-web-app-status-bar-style" content="default">' . "\n";
        echo '<meta name="application-name" content="Графік світла">' . "\n";
        echo '<meta name="theme-color" content="#ff6b00">' . "\n";
        echo '<script>'
            . '(function(){'
            . 'var k="ua_light_pwa_installed_v1";'
            . 'window.uaDeferredInstallPrompt=null;'
            . 'window.addEventListener("beforeinstallprompt",function(e){'
            . 'e.preventDefault();'
            . 'window.uaDeferredInstallPrompt=e;'
            . 'try{localStorage.removeItem(k);}catch(err){}'
            . 'window.dispatchEvent(new Event("ua-install-ready"));'
            . '});'
            . 'window.addEventListener("appinstalled",function(){'
            . 'window.uaDeferredInstallPrompt=null;'
            . 'try{localStorage.setItem(k,"1");}catch(err){}'
            . 'window.dispatchEvent(new Event("ua-app-installed"));'
            . '});'
            . 'if("serviceWorker" in navigator){'
            . 'window.uaSwRegPromise=navigator.serviceWorker.register(' . wp_json_encode($sw_url) . ',{scope:' . wp_json_encode($sw_scope) . '}).catch(function(){return null;});'
            . '}'
            . '})();'
            . '</script>' . "\n";
    }

    public function serve_pwa_resources() {
        if (isset($_GET['ua_light_manifest'])) {
            // Use one canonical launch URL and one stable app identity.
            $schedule_page = get_page_by_path('svitlo');
            if ($schedule_page) {
                $start_url = get_permalink($schedule_page);
            } else {
                $saved_schedule_url = get_option('ua_light_schedule_page_url', '');
                $start_url = $saved_schedule_url ? $saved_schedule_url : home_url('/');
            }
            $app_id = home_url('/?ua-light-alert-app=1');

            // Serve static PNG icons directly from plugin assets so caches or
            // security plugins never rewrite them to HTML.
            $icon_base_url = plugin_dir_url(__FILE__) . 'assets/icons/';
            $icons = [
                ['src' => $icon_base_url . 'ua-light-alert-icon-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => $icon_base_url . 'ua-light-alert-icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => $icon_base_url . 'ua-light-alert-icon-maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
            ];
            $manifest = [
                'name' => 'Графік світла',
                'short_name' => 'Світло UA',
                'lang' => 'uk',
                'dir' => 'ltr',
                'description' => 'Графіки та сповіщення про відключення електроенергії',
                'start_url' => $start_url,
                'scope' => home_url('/'),
                // Stable app identity, independent of the current document URL.
                'id' => $app_id,
                'display' => 'standalone',
                'prefer_related_applications' => false,
                'related_applications' => [[
                    'platform' => 'webapp',
                    'url' => add_query_arg(['ua_light_manifest' => '1'], home_url('/')),
                    'id' => $app_id
                ]],
                'background_color' => '#ffffff',
                'theme_color' => '#ff6b00',
                'icons' => $icons
            ];
            nocache_headers();
            header('Content-Type: application/manifest+json; charset=utf-8');
            echo wp_json_encode($manifest);
            exit;
        }

        if (isset($_GET['ua_light_sw'])) {
            $file = plugin_dir_path(__FILE__) . 'assets/ua-light-alert-sw.js';
            if (!is_readable($file)) {
                status_header(404);
                exit;
            }
            header('Cache-Control: no-cache, max-age=0');
            header('Content-Type: application/javascript; charset=utf-8');
            $scope_path = wp_parse_url(home_url('/'), PHP_URL_PATH);
            header('Service-Worker-Allowed: ' . ($scope_path ? $scope_path : '/'));
            readfile($file);
            exit;
        }
    }

    private function default_settings() {
        return [
            'notice_minutes'    => 5,
            'alert_mode'        => 'both',
            'sound_url'         => '',
            'sound_off_url'     => '',
            'sound_on_url'      => '',
            'voice_enabled'     => 1,
            'voice_gender'      => 'female',
            'voice_name'        => '',
            'voice_lang'        => '',
            'voice_rate'        => 0.95,
            'voice_pitch'       => 1.0,
            'voice_text_off'    => 'Увага! За графіком очікується відключення електроенергії.',
            'voice_text_on'     => 'Увага! За графіком очікується відновлення електропостачання.',
            'voice_volume'      => 80,
            'sound_volume'      => 80,
            'alert_repeat'      => 0,
            'quiet_start'       => '',
            'quiet_end'         => '',
            'share_url'         => '',
            'share_title'       => 'Графік відключень світла та звукові сповіщення',
            'share_site_name'   => 'Графік відключень',
            'share_description' => 'Актуальний графік відключень електроенергії, зворотний таймер та голосові й звукові сповіщення про зміни.',
            'share_image_url'   => '',
        ];
    }

    private function get_settings() {
        $raw = get_option($this->settings_key, []);
        $raw = is_array($raw) ? $raw : [];
        $settings = wp_parse_args($raw, $this->default_settings());
        // Backward compatibility: derive alert_mode from legacy voice_enabled if not saved yet.
        if (empty($raw['alert_mode'])) {
            $settings['alert_mode'] = !empty($settings['voice_enabled']) ? 'both' : 'audio';
        }
        if (!in_array($settings['alert_mode'], ['speech', 'audio', 'both'], true)) {
            $settings['alert_mode'] = 'both';
        }
        // Backward compatibility: the old single sound is used for both event types.
        if (empty($settings['sound_off_url']) && !empty($settings['sound_url'])) {
            $settings['sound_off_url'] = $settings['sound_url'];
        }
        if (empty($settings['sound_on_url']) && !empty($settings['sound_url'])) {
            $settings['sound_on_url'] = $settings['sound_url'];
        }
        $settings['voice_rate'] = max(0.7, min(1.3, (float) $settings['voice_rate']));
        $settings['voice_pitch'] = max(0.8, min(1.2, (float) $settings['voice_pitch']));
        return $settings;
    }

    public static function get_effective_share_config() {
        $raw = get_option('ua_light_settings', []);
        $raw = is_array($raw) ? $raw : [];
        $schedule_page = get_page_by_path('svitlo');
        $default_url = $schedule_page
            ? get_permalink($schedule_page)
            : (get_option('ua_light_schedule_page_url', '') ?: home_url('/'));

        $url = !empty($raw['share_url']) ? trim((string) $raw['share_url']) : $default_url;
        $title = !empty($raw['share_title'])
            ? trim((string) $raw['share_title'])
            : 'Графік відключень світла та звукові сповіщення';
        $site_name = !empty($raw['share_site_name'])
            ? trim((string) $raw['share_site_name'])
            : 'Графік відключень';
        $description = !empty($raw['share_description'])
            ? trim((string) $raw['share_description'])
            : 'Актуальний графік відключень електроенергії, зворотний таймер та голосові й звукові сповіщення про зміни.';
        $image_url = !empty($raw['share_image_url'])
            ? trim((string) $raw['share_image_url'])
            : plugin_dir_url(__FILE__) . 'assets/icons/ua-light-alert-icon-512.png';

        return [
            'url'         => $url,
            'title'       => $title,
            'site_name'   => $site_name,
            'description' => $description,
            'image_url'   => $image_url,
        ];
    }

    private function is_schedule_or_share_page() {
        if (is_admin() || !is_singular()) {
            return false;
        }
        global $post;
        if (!$post) {
            return false;
        }
        if ($post->post_name === 'svitlo') {
            return true;
        }
        if (has_shortcode((string) $post->post_content, 'ua_light_schedule')
            || has_shortcode((string) $post->post_content, 'grafik_svitla')) {
            return true;
        }
        $elementor_data = get_post_meta($post->ID, '_elementor_data', true);
        if (is_string($elementor_data)
            && (strpos($elementor_data, 'ua_light_schedule') !== false || strpos($elementor_data, 'grafik_svitla') !== false)) {
            return true;
        }
        $share = self::get_effective_share_config();
        $current_url = untrailingslashit((string) get_permalink($post));
        $share_url = untrailingslashit((string) $share['url']);
        return $share_url !== '' && $current_url !== '' && strcasecmp($share_url, $current_url) === 0;
    }

    public function filter_wpseo_title($value) {
        if (!$this->is_schedule_or_share_page()) {
            return $value;
        }
        return self::get_effective_share_config()['title'];
    }

    public function filter_wpseo_description($value) {
        if (!$this->is_schedule_or_share_page()) {
            return $value;
        }
        return self::get_effective_share_config()['description'];
    }

    public function filter_wpseo_site_name($value) {
        if (!$this->is_schedule_or_share_page()) {
            return $value;
        }
        return self::get_effective_share_config()['site_name'];
    }

    public function filter_wpseo_url($value) {
        if (!$this->is_schedule_or_share_page()) {
            return $value;
        }
        return get_permalink() ?: $value;
    }

    public function filter_wpseo_image($value) {
        if (!$this->is_schedule_or_share_page()) {
            return $value;
        }
        $img = self::get_effective_share_config()['image_url'];
        return $img !== '' ? $img : $value;
    }

    public function add_wpseo_opengraph_images($image_container) {
        if (!$this->is_schedule_or_share_page() || !is_object($image_container)) {
            return;
        }
        $img = self::get_effective_share_config()['image_url'];
        if ($img === '') {
            return;
        }
        if (method_exists($image_container, 'add_image')) {
            $image_container->add_image(['url' => $img]);
        } elseif (method_exists($image_container, 'add_image_by_url')) {
            $image_container->add_image_by_url($img);
        }
    }

    public function print_social_meta() {
        if (!$this->is_schedule_or_share_page()) {
            return;
        }
        // When Yoast SEO or Rank Math is active, their filters above already render og:* cleanly without duplicates.
        if (defined('WPSEO_VERSION') || defined('RANK_MATH_VERSION')) {
            return;
        }
        $share = self::get_effective_share_config();
        $page_url = get_permalink() ?: $share['url'];
        echo '<meta name="description" content="' . esc_attr($share['description']) . '">' . "\n";
        echo '<meta property="og:type" content="website">' . "\n";
        echo '<meta property="og:site_name" content="' . esc_attr($share['site_name']) . '">' . "\n";
        echo '<meta property="og:title" content="' . esc_attr($share['title']) . '">' . "\n";
        echo '<meta property="og:description" content="' . esc_attr($share['description']) . '">' . "\n";
        echo '<meta property="og:url" content="' . esc_url($page_url) . '">' . "\n";
        if ($share['image_url'] !== '') {
            echo '<meta property="og:image" content="' . esc_url($share['image_url']) . '">' . "\n";
            echo '<meta name="twitter:image" content="' . esc_url($share['image_url']) . '">' . "\n";
        }
        echo '<meta name="twitter:card" content="summary_large_image">' . "\n";
        echo '<meta name="twitter:title" content="' . esc_attr($share['title']) . '">' . "\n";
        echo '<meta name="twitter:description" content="' . esc_attr($share['description']) . '">' . "\n";
    }

    public function ajax_upload_voice_audio() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Недостатньо прав.'], 403);
        }
        check_ajax_referer('ua_upload_voice_audio', 'nonce');

        if (empty($_FILES['audio']) || !is_array($_FILES['audio'])) {
            wp_send_json_error(['message' => 'Аудіофайл не передано.'], 400);
        }
        $file = $_FILES['audio'];
        if (!empty($file['error'])) {
            wp_send_json_error(['message' => 'Помилка завантаження файлу.'], 400);
        }
        if (isset($file['size']) && (int) $file['size'] > 5 * 1024 * 1024) {
            wp_send_json_error(['message' => 'Файл завеликий (максимум 5 МБ).'], 400);
        }

        if (!function_exists('wp_handle_upload')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        if (!function_exists('wp_generate_attachment_metadata')) {
            require_once ABSPATH . 'wp-admin/includes/image.php';
            require_once ABSPATH . 'wp-admin/includes/media.php';
        }

        $allowed_mimes = [
            'wav' => 'audio/wav',
            'mp3' => 'audio/mpeg',
            'm4a' => 'audio/mp4',
            'ogg' => 'audio/ogg',
        ];
        $upload = wp_handle_upload($file, [
            'test_form' => false,
            'mimes'     => $allowed_mimes,
        ]);

        if (!is_array($upload) || !empty($upload['error']) || empty($upload['url']) || empty($upload['file'])) {
            $msg = is_array($upload) && !empty($upload['error']) ? $upload['error'] : 'Не вдалося зберегти аудіо.';
            wp_send_json_error(['message' => $msg], 400);
        }

        $kind = sanitize_key(wp_unslash($_POST['kind'] ?? 'alert'));
        $title = $kind === 'on'
            ? 'UA Light Alert — голос перед увімкненням'
            : ($kind === 'off' ? 'UA Light Alert — голос перед вимкненням' : 'UA Light Alert — запис голосу');

        $attachment_id = wp_insert_attachment([
            'post_mime_type' => $upload['type'],
            'post_title'     => $title,
            'post_content'   => '',
            'post_status'    => 'inherit',
        ], $upload['file']);

        if (!is_wp_error($attachment_id) && $attachment_id) {
            $metadata = wp_generate_attachment_metadata($attachment_id, $upload['file']);
            if (is_array($metadata)) {
                wp_update_attachment_metadata($attachment_id, $metadata);
            }
        }

        wp_send_json_success([
            'url' => esc_url_raw($upload['url']),
            'id'  => is_wp_error($attachment_id) ? 0 : (int) $attachment_id,
        ]);
    }

    private function get_speech_helper_js() {
        return <<<'JS'
function isUkrainianVoice(voice) {
    if (!voice) return false;
    var lang = String(voice.lang || '');
    var name = String(voice.name || '');
    return /^uk([-_]|$)/i.test(lang) || /ukrain|україн/i.test(name);
}

function scoreUkrainianVoice(voice, preferredName, preferredLang, preferredGender) {
    if (!isUkrainianVoice(voice)) return -1;
    var name = String(voice.name || '');
    var lang = String(voice.lang || '');
    var score = 10;
    if (preferredName && name === preferredName) {
        score += 200;
        if (preferredLang && lang === preferredLang) score += 20;
    }
    if (/natural|neural|online|enhanced|premium|wavenet|studio/i.test(name)) score += 120;
    if (/google/i.test(name)) score += 90;
    if (voice.localService === false) score += 40;
    if (/^uk[-_]UA$/i.test(lang)) score += 20;
    if (/espeak|festival|pico|flite|mbrola/i.test(name)) score -= 80;
    if (!preferredName) {
        if (preferredGender === 'female' && /polina|lesya|olena|iryna|natal|female|жіноч/i.test(name)) score += 15;
        if (preferredGender === 'male' && /ostap|dmytro|taras|male|чоловіч/i.test(name)) score += 15;
    }
    return score;
}

function selectBestUkrainianVoice(preferredName, preferredLang, preferredGender) {
    if (!('speechSynthesis' in window) || !window.speechSynthesis.getVoices) return null;
    var voices = window.speechSynthesis.getVoices() || [];
    if (preferredName) {
        var exact = voices.find(function(v) {
            return v.name === preferredName && (!preferredLang || v.lang === preferredLang);
        }) || voices.find(function(v) {
            return v.name === preferredName;
        });
        if (exact) return exact;
    }
    var best = null;
    var bestScore = -1;
    voices.forEach(function(v) {
        var sc = scoreUkrainianVoice(v, '', '', preferredGender);
        if (sc > bestScore) {
            bestScore = sc;
            best = v;
        }
    });
    return best;
}

function uaPluralWord(n, one, few, many) {
    var mod100 = n % 100;
    var mod10 = n % 10;
    if (mod100 >= 11 && mod100 <= 14) return many;
    if (mod10 === 1) return one;
    if (mod10 >= 2 && mod10 <= 4) return few;
    return many;
}

function formatUkrainianMinutes(mm) {
    if (mm <= 0) return '';
    var onesFem = ['', 'одна', 'дві', 'три', 'чотири', 'п’ять', 'шість', 'сім', 'вісім', 'дев’ять'];
    var teens = ['десять', 'одинадцять', 'дванадцять', 'тринадцять', 'чотирнадцять', 'п’ятнадцять', 'шістнадцять', 'сімнадцять', 'вісімнадцять', 'дев’ятнадцять'];
    var tens = ['', '', 'двадцять', 'тридцять', 'сорок', 'п’ятдесят'];
    var words = '';
    if (mm < 10) {
        words = onesFem[mm];
    } else if (mm < 20) {
        words = teens[mm - 10];
    } else {
        var t = Math.floor(mm / 10);
        var u = mm % 10;
        words = tens[t] + (u ? ' ' + onesFem[u] : '');
    }
    return words + ' ' + uaPluralWord(mm, 'хвилина', 'хвилини', 'хвилин');
}

function formatUkrainianTime(hh, mm, withPreposition) {
    var locativeHours = [
        'нульовій', 'першій', 'другій', 'третій', 'четвертій', 'п’ятій',
        'шостій', 'сьомій', 'восьмій', 'дев’ятій', 'десятій', 'одинадцятій',
        'дванадцятій', 'тринадцятій', 'чотирнадцятій', 'п’ятнадцятій', 'шістнадцятій',
        'сімнадцятій', 'вісімнадцятій', 'дев’ятнадцятій', 'двадцятій',
        'двадцять першій', 'двадцять другій', 'двадцять третій'
    ];
    var nominativeHours = [
        'нульова', 'перша', 'друга', 'третя', 'четверта', 'п’ята',
        'шоста', 'сьома', 'восьма', 'дев’ята', 'десята', 'одинадцята',
        'дванадцята', 'тринадцята', 'чотирнадцята', 'п’ятнадцята', 'шістнадцята',
        'сімнадцята', 'вісімнадцята', 'дев’ятнадцята', 'двадцята',
        'двадцять перша', 'двадцять друга', 'двадцять третя'
    ];
    if (withPreposition) {
        if (hh === 0 && mm === 0) return 'опівночі';
        var prep = hh === 11 ? 'об' : 'о';
        var hLoc = locativeHours[hh] || String(hh);
        var minPart = mm > 0 ? (' ' + formatUkrainianMinutes(mm)) : '';
        return prep + ' ' + hLoc + ' годині' + minPart;
    }
    if (hh === 0 && mm === 0) return 'опівночі';
    var hNom = nominativeHours[hh] || String(hh);
    var minPartNom = mm > 0 ? (' ' + formatUkrainianMinutes(mm)) : '';
    return hNom + ' година' + minPartNom;
}

function normalizeUkrainianSpeechText(rawText, eventTime, groupLabel) {
    var text = String(rawText || '').trim();
    var cleanGroup = String(groupLabel || '').replace(/^GPV/i, '').trim();

    if (eventTime) {
        text = text.replace(/\{time\}/gi, eventTime);
    }
    if (cleanGroup) {
        text = text.replace(/\{group\}/gi, cleanGroup);
    } else {
        text = text.replace(/\{group\}/gi, '');
    }

    text = text.replace(/(^|[\s,(])(о|об)\s+([01]?\d|2[0-3]):([0-5]\d)\b/gi, function(_, prefix, prepWord, hStr, mStr) {
        var formatted = formatUkrainianTime(parseInt(hStr, 10), parseInt(mStr, 10), true);
        if (prepWord && prepWord.charAt(0) === prepWord.charAt(0).toUpperCase()) {
            formatted = formatted.charAt(0).toUpperCase() + formatted.slice(1);
        }
        return prefix + formatted;
    });
    text = text.replace(/\b([01]?\d|2[0-3]):([0-5]\d)\b/g, function(_, hStr, mStr) {
        return formatUkrainianTime(parseInt(hStr, 10), parseInt(mStr, 10), false);
    });

    text = text.replace(/(\d+)\s*хв\.?(?=\s|$|[.,!?;:])/gi, function(_, num) {
        var n = parseInt(num, 10);
        return num + ' ' + uaPluralWord(n, 'хвилина', 'хвилини', 'хвилин');
    });
    text = text.replace(/(\d+)\s*год\.?(?=\s|$|[.,!?;:])/gi, function(_, num) {
        var n = parseInt(num, 10);
        return num + ' ' + uaPluralWord(n, 'година', 'години', 'годин');
    });
    text = text.replace(/(\d+)\s*сек\.?(?=\s|$|[.,!?;:])/gi, function(_, num) {
        var n = parseInt(num, 10);
        return num + ' ' + uaPluralWord(n, 'секунда', 'секунди', 'секунд');
    });
    text = text.replace(/(^|\s)е\/е(?=\s|$|[.,!?;:])/gi, '$1електроенергії');
    text = text.replace(/(^|\s)е\.е\.(?=\s|$|[.,!?;:])/gi, '$1електроенергії');
    text = text.replace(/(\d+)\s*кВт/gi, '$1 кіловат');
    text = text.replace(/(\d+)\s*%/g, '$1 відсотків');
    text = text.replace(/\s*[—–]\s+/g, ', ');
    text = text.replace(/\s{2,}/g, ' ').trim();
    return text;
}

function splitSpeechSentences(text) {
    var normalized = String(text || '').trim();
    if (!normalized) return [];
    var parts = normalized.replace(/([.!?…]+)\s+/g, '$1\n').split('\n');
    return parts.map(function(s) { return s.trim(); }).filter(Boolean);
}

function speakUkrainianText(text, options) {
    options = options || {};
    if (!('speechSynthesis' in window) || !('SpeechSynthesisUtterance' in window)) {
        if (options.onUnavailable) options.onUnavailable();
        return;
    }
    var voices = window.speechSynthesis.getVoices() || [];
    var selectedVoice = selectBestUkrainianVoice(options.voiceName || '', options.voiceLang || '', options.voiceGender || 'female');
    if (voices.length > 0 && !selectedVoice && !options.voiceName) {
        if (options.onUnavailable) options.onUnavailable();
        return;
    }

    var sentences = splitSpeechSentences(text);
    if (!sentences.length) return;

    var rate = typeof options.rate === 'number' && !isNaN(options.rate) ? Math.max(0.7, Math.min(1.3, options.rate)) : 0.95;
    var pitch = typeof options.pitch === 'number' && !isNaN(options.pitch) ? Math.max(0.8, Math.min(1.2, options.pitch)) : 1.0;
    var volume = typeof options.volume === 'number' && !isNaN(options.volume) ? Math.max(0, Math.min(1, options.volume)) : 0.8;

    window.speechSynthesis.cancel();
    var index = 0;

    function speakNextSentence() {
        if (index >= sentences.length) {
            if (options.onEnd) options.onEnd();
            return;
        }
        var utterance = new SpeechSynthesisUtterance(sentences[index]);
        utterance.lang = selectedVoice ? selectedVoice.lang : 'uk-UA';
        utterance.volume = volume;
        utterance.rate = rate;
        utterance.pitch = pitch;
        if (selectedVoice) utterance.voice = selectedVoice;

        utterance.onend = function() {
            index++;
            if (index < sentences.length) {
                setTimeout(speakNextSentence, 120);
            } else if (options.onEnd) {
                options.onEnd();
            }
        };
        utterance.onerror = function() {
            if (options.onError) options.onError();
        };
        window.speechSynthesis.speak(utterance);
    }

    // Short delay after cancel() avoids Chrome clipping the first syllable.
    setTimeout(speakNextSentence, 150);
}
JS;
    }

    /* ---------------------------------------------------------
     * ADMIN
     * ------------------------------------------------------ */

    public function add_admin_menu() {
        // Main menu entry.
        add_menu_page(
            'Графік світла',
            'Графік світла',
            'manage_options',
            'ua-light-alert',
            [$this, 'render_admin_page'],
            'dashicons-lightbulb',
            30
        );

        // Also expose it under Settings so it remains easy to find in the dashboard.
        add_submenu_page(
            'options-general.php',
            'Налаштування графіка світла',
            'Графік світла',
            'manage_options',
            'ua-light-alert',
            [$this, 'render_admin_page']
        );
    }

    public function add_plugin_action_links($links) {
        $settings_link = '<a href="' . esc_url(admin_url('admin.php?page=ua-light-alert')) . '">Налаштування</a>';
        array_unshift($links, $settings_link);
        return $links;
    }

    public function handle_admin_actions() {
        if (!current_user_can('manage_options')) {
            return;
        }

        if (isset($_POST['ua_save_settings'])) {
            check_admin_referer('ua_settings_action');

            $notice_minutes = absint($_POST['notice_minutes'] ?? 5);
            if (!in_array($notice_minutes, [1, 5, 10], true)) {
                $notice_minutes = 5;
            }
            $alert_mode = sanitize_key(wp_unslash($_POST['alert_mode'] ?? 'both'));
            if (!in_array($alert_mode, ['speech', 'audio', 'both'], true)) {
                $alert_mode = 'both';
            }
            $voice_volume = isset($_POST['voice_volume']) ? absint($_POST['voice_volume']) : 80;
            $voice_volume = min(100, $voice_volume);
            $voice_gender = sanitize_key(wp_unslash($_POST['voice_gender'] ?? 'female'));
            if (!in_array($voice_gender, ['female', 'male'], true)) $voice_gender = 'female';
            $voice_name = sanitize_text_field(wp_unslash($_POST['voice_name'] ?? ''));
            $voice_lang = sanitize_text_field(wp_unslash($_POST['voice_lang'] ?? ''));
            $voice_rate = isset($_POST['voice_rate']) ? (float) str_replace(',', '.', wp_unslash($_POST['voice_rate'])) : 0.95;
            $voice_rate = round(max(0.7, min(1.3, $voice_rate)), 2);
            $voice_pitch = isset($_POST['voice_pitch']) ? (float) str_replace(',', '.', wp_unslash($_POST['voice_pitch'])) : 1.0;
            $voice_pitch = round(max(0.8, min(1.2, $voice_pitch)), 2);
            $voice_text_off = sanitize_textarea_field(wp_unslash($_POST['voice_text_off'] ?? ''));
            $voice_text_on = sanitize_textarea_field(wp_unslash($_POST['voice_text_on'] ?? ''));
            if ($voice_text_off === '') $voice_text_off = $this->default_settings()['voice_text_off'];
            if ($voice_text_on === '') $voice_text_on = $this->default_settings()['voice_text_on'];
            $sound_volume = isset($_POST['sound_volume']) ? min(100, absint($_POST['sound_volume'])) : 80;
            $alert_repeat = isset($_POST['alert_repeat']) ? absint($_POST['alert_repeat']) : 0;
            $alert_repeat = min(2, $alert_repeat);
            $quiet_start = sanitize_text_field(wp_unslash($_POST['quiet_start'] ?? ''));
            $quiet_end = sanitize_text_field(wp_unslash($_POST['quiet_end'] ?? ''));
            if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $quiet_start)) $quiet_start = '';
            if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $quiet_end)) $quiet_end = '';
            $share_url = esc_url_raw(trim((string) wp_unslash($_POST['share_url'] ?? '')));
            $share_title = sanitize_text_field(wp_unslash($_POST['share_title'] ?? ''));
            $share_site_name = sanitize_text_field(wp_unslash($_POST['share_site_name'] ?? ''));
            $share_description = sanitize_textarea_field(wp_unslash($_POST['share_description'] ?? ''));
            $share_image_url = esc_url_raw(trim((string) wp_unslash($_POST['share_image_url'] ?? '')));
            if ($share_title === '') $share_title = $this->default_settings()['share_title'];
            if ($share_site_name === '') $share_site_name = $this->default_settings()['share_site_name'];
            if ($share_description === '') $share_description = $this->default_settings()['share_description'];
            $settings = [
                'notice_minutes'    => $notice_minutes,
                'alert_mode'        => $alert_mode,
                'sound_off_url'     => esc_url_raw(wp_unslash($_POST['sound_off_url'] ?? '')),
                'sound_on_url'      => esc_url_raw(wp_unslash($_POST['sound_on_url'] ?? '')),
                'voice_enabled'     => ($alert_mode !== 'audio') ? 1 : 0,
                'voice_gender'      => $voice_gender,
                'voice_name'        => $voice_name,
                'voice_lang'        => $voice_lang,
                'voice_rate'        => $voice_rate,
                'voice_pitch'       => $voice_pitch,
                'voice_text_off'    => $voice_text_off,
                'voice_text_on'     => $voice_text_on,
                'voice_volume'      => $voice_volume,
                'sound_volume'      => $sound_volume,
                'alert_repeat'      => $alert_repeat,
                'quiet_start'       => $quiet_start,
                'quiet_end'         => $quiet_end,
                'share_url'         => $share_url,
                'share_title'       => $share_title,
                'share_site_name'   => $share_site_name,
                'share_description' => $share_description,
                'share_image_url'   => $share_image_url,
            ];

            update_option($this->settings_key, $settings);

            wp_safe_redirect(admin_url('admin.php?page=ua-light-alert&msg=settings_saved'));
            exit;
        }
    }

    public function render_admin_page() {
        wp_enqueue_media();
        $push_count = UA_Light_Alert_Push::get_subscription_count();
        $cron_status = UA_Light_Alert_Push::get_cron_status();
        $settings = $this->get_settings();
        ?>
        <div class="wrap">
            <h1>Графік відключень v. <?php echo esc_html(self::get_plugin_version()); ?> — Налаштування</h1>
            <div class="notice notice-info">
                <p><strong>Фонові сповіщення:</strong> активних push-підписок — <?php echo absint($push_count); ?>.
                Плагін сам створює щохвилинне завдання WordPress — окремо налаштовувати його в адмінці не потрібно.</p>
                <p><strong>Стан планувальника:</strong>
                    <?php if ($cron_status['scheduled']) : ?>
                        завдання заплановано<?php if ($cron_status['next_run']) : ?>, наступний запуск: <?php echo esc_html(wp_date('d.m.Y H:i:s', $cron_status['next_run'])); ?><?php endif; ?>.
                    <?php else : ?>
                        <span style="color:#b32d2e;">завдання не заплановане</span>.
                    <?php endif; ?>
                    <?php if ($cron_status['last_run']) : ?>
                        Остання перевірка: <?php echo esc_html(wp_date('d.m.Y H:i:s', $cron_status['last_run'])); ?>.
                    <?php else : ?>
                        Перевірка ще не запускалася.
                    <?php endif; ?>
                </p>
                <?php if ($cron_status['wp_cron_disabled']) : ?>
                    <p style="color:#b32d2e;"><strong>Увага:</strong> на сайті вимкнено WP-Cron (DISABLE_WP_CRON). Плагін не може самостійно запускати серверні завдання в такому режимі.</p>
                <?php elseif ($cron_status['last_run'] && time() - $cron_status['last_run'] > 300) : ?>
                    <p style="color:#b32d2e;"><strong>Увага:</strong> WordPress не запускав фонову перевірку понад 5 хвилин. Відправлення push може затримуватися, якщо на сайті немає відвідувачів.</p>
                <?php endif; ?>
                <p>Коли сторінка закрита, звук push-сповіщення визначає операційна система; довільний MP3 примусово програвати у фоні браузер не дозволяє.</p>
            </div>

            <?php if (isset($_GET['msg'])) : ?>
                <div class="notice notice-success is-dismissible">
                    <p>Зміни збережено.</p>
                </div>
            <?php endif; ?>

            <div style="background:#fff;padding:20px;border:1px solid #ccd0d4;margin:20px 0;">
                <h2>🔔 Налаштування сповіщень</h2>

                <form method="post">
                    <?php wp_nonce_field('ua_settings_action'); ?>

                    <table class="form-table">
                        <tr>
                            <th scope="row">Попереджати за (хвилин)</th>
                            <td>
                                <select name="notice_minutes">
                                    <?php foreach ([1, 5, 10] as $minutes) : ?>
                                        <option value="<?php echo esc_attr($minutes); ?>" <?php selected((int) $settings['notice_minutes'], $minutes); ?>>
                                            <?php echo esc_html($minutes); ?> хвилин
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="description">Окреме попередження перед запланованою зміною. Плагін не стверджує, що фактичне вимкнення чи ввімкнення вже відбулося.</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">Режим сповіщення</th>
                            <td>
                                <fieldset id="ua-light-alert-mode">
                                    <label style="display:block;margin-bottom:6px;">
                                        <input type="radio" name="alert_mode" value="both" <?php checked($settings['alert_mode'], 'both'); ?>>
                                        <strong>Сигнал / MP3 + озвучення тексту</strong> — спочатку звуковий файл (або короткий сигнал), потім голосове повідомлення.
                                    </label>
                                    <label style="display:block;margin-bottom:6px;">
                                        <input type="radio" name="alert_mode" value="speech" <?php checked($settings['alert_mode'], 'speech'); ?>>
                                        <strong>Тільки озвучення набраного тексту</strong> — без попереднього MP3 (якщо пристрій без українського голосу, відтвориться запасний сигнал).
                                    </label>
                                    <label style="display:block;">
                                        <input type="radio" name="alert_mode" value="audio" <?php checked($settings['alert_mode'], 'audio'); ?>>
                                        <strong>Тільки власний MP3 або запис з мікрофона</strong> — найкраща якість «живого» голосу на всіх пристроях (без синтезатора браузера).
                                    </label>
                                </fieldset>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">Аудіо перед вимкненням</th>
                            <td>
                                <input type="url" id="ua-light-sound-off" name="sound_off_url"
                                    value="<?php echo esc_attr($settings['sound_off_url']); ?>" class="regular-text"
                                    placeholder="https://example.com/off.mp3">
                                <button type="button" class="button ua-light-select-audio" data-target="ua-light-sound-off">Обрати / завантажити MP3</button>
                                <button type="button" class="button ua-light-record-audio" data-target="ua-light-sound-off" data-kind="off">🎙 Записати голос</button>
                                <button type="button" class="button ua-light-preview-audio" data-target="ua-light-sound-off">Прослухати</button>
                                <span class="ua-light-record-status" id="ua-light-record-status-off" style="margin-left:8px;font-weight:600;"></span>
                                <p class="description">Можна вибрати готовий MP3/WAV/M4A з пристрою або одразу записати власний голос з мікрофона (збережеться у Медіабібліотеці WordPress). Якщо поле порожнє — відтвориться вбудований короткий сигнал.</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">Аудіо перед увімкненням</th>
                            <td>
                                <input type="url" id="ua-light-sound-on" name="sound_on_url"
                                    value="<?php echo esc_attr($settings['sound_on_url']); ?>" class="regular-text"
                                    placeholder="https://example.com/on.mp3">
                                <button type="button" class="button ua-light-select-audio" data-target="ua-light-sound-on">Обрати / завантажити MP3</button>
                                <button type="button" class="button ua-light-record-audio" data-target="ua-light-sound-on" data-kind="on">🎙 Записати голос</button>
                                <button type="button" class="button ua-light-preview-audio" data-target="ua-light-sound-on">Прослухати</button>
                                <span class="ua-light-record-status" id="ua-light-record-status-on" style="margin-left:8px;font-weight:600;"></span>
                                <p class="description">Окремий MP3 або голосовий запис перед відновленням світла. Якщо порожньо — вбудований висхідний сигнал.</p>
                            </td>
                        </tr>

                    <tr class="ua-light-speech-row">
                        <th scope="row">Голос (синтез мовлення)</th>
                        <td>
                            <select name="voice_name" id="ua-light-voice-name" class="regular-text">
                                <option value="">Автоматично — найкращий доступний український голос (Natural / Google)</option>
                            </select>
                            <input type="hidden" name="voice_lang" id="ua-light-voice-lang" value="<?php echo esc_attr($settings['voice_lang']); ?>">
                            <select name="voice_gender" id="ua-light-voice-gender" style="margin-left:6px;">
                                <option value="female" <?php selected($settings['voice_gender'], 'female'); ?>>Бажано жіночий</option>
                                <option value="male" <?php selected($settings['voice_gender'], 'male'); ?>>Бажано чоловічий</option>
                            </select>
                            <p class="description" id="ua-light-voice-status">У режимі «Автоматично» плагін сам шукає найприродніший український голос (Google / Microsoft Natural / Lesya) на пристрої кожного відвідувача і ніколи не озвучує текст чужою мовою.</p>
                        </td>
                    </tr>
                    <tr class="ua-light-speech-row">
                        <th scope="row">Швидкість і тон голосу</th>
                        <td>
                            <label style="margin-right:18px;">
                                Швидкість:
                                <input type="range" id="ua-light-voice-rate" name="voice_rate" min="0.7" max="1.3" step="0.05" value="<?php echo esc_attr(number_format((float) $settings['voice_rate'], 2, '.', '')); ?>" oninput="this.nextElementSibling.value=Number(this.value).toFixed(2)+'x'">
                                <output><?php echo esc_html(number_format((float) $settings['voice_rate'], 2, '.', '')); ?>x</output>
                            </label>
                            <label>
                                Тон:
                                <input type="range" id="ua-light-voice-pitch" name="voice_pitch" min="0.8" max="1.2" step="0.05" value="<?php echo esc_attr(number_format((float) $settings['voice_pitch'], 2, '.', '')); ?>" oninput="this.nextElementSibling.value=Number(this.value).toFixed(2)">
                                <output><?php echo esc_html(number_format((float) $settings['voice_pitch'], 2, '.', '')); ?></output>
                            </label>
                            <p class="description">Трохи сповільнена швидкість (0.90x–0.95x) робить синтезований голос чіткішим і менш механічним.</p>
                        </td>
                    </tr>
                    <tr class="ua-light-speech-row">
                        <th scope="row">Текст перед вимкненням</th>
                        <td>
                            <textarea name="voice_text_off" id="ua-light-voice-text-off" rows="3" class="large-text"><?php echo esc_textarea($settings['voice_text_off']); ?></textarea>
                            <button type="button" class="button ua-light-preview-voice" data-target="ua-light-voice-text-off">Прослухати</button>
                            <p class="description">Підтримуються вставки <code>{time}</code> (час зміни, автоматично перетворюється у правильні українські слова на кшталт «о двадцятій годині») та <code>{group}</code> (група).</p>
                        </td>
                    </tr>
                    <tr class="ua-light-speech-row">
                        <th scope="row">Текст перед увімкненням</th>
                        <td>
                            <textarea name="voice_text_on" id="ua-light-voice-text-on" rows="3" class="large-text"><?php echo esc_textarea($settings['voice_text_on']); ?></textarea>
                            <button type="button" class="button ua-light-preview-voice" data-target="ua-light-voice-text-on">Прослухати</button>
                            <p class="description" id="ua-light-voice-preview-note">Натисніть «Прослухати», щоб перевірити реальну вимову з нормалізованим часом і паузами. Зміни збережіть кнопкою нижче.</p>
                        </td>
                    </tr>
                    <tr class="ua-light-speech-row">
                        <th scope="row">Гучність голосу</th>
                        <td>
                            <input type="range" id="ua-light-voice-volume" name="voice_volume" min="0" max="100" step="5" value="<?php echo esc_attr((int) $settings['voice_volume']); ?>" oninput="this.nextElementSibling.value=this.value+'%'">
                            <output><?php echo esc_html((int) $settings['voice_volume']); ?>%</output>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Гучність аудіо / сигналу</th>
                        <td><input type="range" id="ua-light-sound-volume" name="sound_volume" min="0" max="100" step="5" value="<?php echo esc_attr((int) $settings['sound_volume']); ?>" oninput="this.nextElementSibling.value=this.value+'%'"> <output><?php echo esc_html((int) $settings['sound_volume']); ?>%</output></td>
                    </tr>
                    <tr>
                        <th scope="row">Повтор попередження</th>
                        <td><select name="alert_repeat"><option value="0" <?php selected((int) $settings['alert_repeat'], 0); ?>>Без повтору</option><option value="1" <?php selected((int) $settings['alert_repeat'], 1); ?>>Повторити 1 раз</option><option value="2" <?php selected((int) $settings['alert_repeat'], 2); ?>>Повторити 2 рази</option></select></td>
                    </tr>
                    <tr>
                        <th scope="row">Тихі години</th>
                        <td><label>З <input type="time" name="quiet_start" value="<?php echo esc_attr($settings['quiet_start']); ?>"></label> <label>до <input type="time" name="quiet_end" value="<?php echo esc_attr($settings['quiet_end']); ?>"></label><p class="description">У цей проміжок плагін не відтворює звуки, голос і не показує активні сповіщення. Залиште обидва поля порожніми, щоб вимкнути тихі години. Працює і через північ.</p></td>
                    </tr>
                    </table>

                    <hr style="margin:24px 0;">
                    <h2>📣 Поділитися у соцмережах (текст, картинка, посилання)</h2>
                    <p class="description">Ці поля керують тим, як виглядатиме посилання при натисканні «Поділитися» у Facebook, Telegram, Viber, Email (і на сайті, і в Android-додатку), без згадки назви хостингу в картці.</p>
                    <table class="form-table">
                        <tr>
                            <th scope="row">Посилання для поширення</th>
                            <td>
                                <?php $effective_share = self::get_effective_share_config(); ?>
                                <input type="url" id="ua-light-share-url" name="share_url" class="regular-text"
                                    value="<?php echo esc_attr($settings['share_url']); ?>"
                                    placeholder="<?php echo esc_attr($effective_share['url']); ?>">
                                <p class="description">Вкажіть сторінку з описом додатка/графіка (наприклад <code>https://uaserver.pp.ua/svitlo/</code> або окрему промо-сторінку). Якщо порожньо — береться поточна сторінка графіка.</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">Заголовок картки (og:title)</th>
                            <td>
                                <input type="text" name="share_title" class="large-text"
                                    value="<?php echo esc_attr($settings['share_title']); ?>">
                                <p class="description">Показується жирним у прев’ю Facebook/Telegram і темою в Email (замінює текст сайту/хостингу).</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">Назва сервісу (og:site_name)</th>
                            <td>
                                <input type="text" name="share_site_name" class="regular-text"
                                    value="<?php echo esc_attr($settings['share_site_name']); ?>">
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">Опис / текст повідомлення</th>
                            <td>
                                <textarea name="share_description" rows="3" class="large-text"><?php echo esc_textarea($settings['share_description']); ?></textarea>
                                <p class="description">Підставляється в <code>og:description</code> та як готовий текст у Telegram, Viber і Email.</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">Картинка прев’ю (og:image)</th>
                            <td>
                                <input type="url" id="ua-light-share-image" name="share_image_url" class="regular-text"
                                    value="<?php echo esc_attr($settings['share_image_url']); ?>"
                                    placeholder="https://example.com/share-banner.png">
                                <button type="button" class="button ua-light-select-image" data-target="ua-light-share-image">🖼 Обрати / завантажити картинку</button>
                                <button type="button" class="button ua-light-clear-image" data-target="ua-light-share-image">Очистити</button>
                                <div style="margin-top:8px;">
                                    <img id="ua-light-share-image-preview" src="<?php echo esc_url($effective_share['image_url']); ?>" alt="" style="max-width:260px;max-height:140px;border:1px solid #ccd0d4;border-radius:6px;display:<?php echo $effective_share['image_url'] !== '' ? 'block' : 'none'; ?>;">
                                </div>
                                <p class="description">Рекомендований розмір для Facebook/Telegram — 1200×630 px. Якщо порожньо — використовується іконка додатка. Після зміни картинки або тексту натисніть
                                    <a href="<?php echo esc_url('https://developers.facebook.com/tools/debug/?q=' . rawurlencode($effective_share['url'])); ?>" target="_blank" rel="noopener noreferrer">Facebook Sharing Debugger (Scrape Again)</a>, щоб Facebook скинув старий кеш прев’ю.
                                </p>
                            </td>
                        </tr>
                    </table>

                    <script>
                    jQuery(function($) {
                        <?php echo $this->get_speech_helper_js(); ?>

                        var uploadAudioUrl = <?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>;
                        var uploadAudioNonce = <?php echo wp_json_encode(wp_create_nonce('ua_upload_voice_audio')); ?>;
                        var activePreviewAudio = null;

                        function syncModeRows() {
                            var mode = $('input[name="alert_mode"]:checked').val() || 'both';
                            $('.ua-light-speech-row').toggle(mode !== 'audio');
                        }
                        $('input[name="alert_mode"]').on('change', syncModeRows);
                        syncModeRows();

                        $('.ua-light-select-audio').on('click', function(e) {
                            e.preventDefault();
                            var target = $('#' + $(this).data('target'));
                            var frame = wp.media({
                                title: 'Оберіть або завантажте аудіофайл (MP3 / WAV / M4A)',
                                button: { text: 'Використати цей файл' },
                                library: { type: 'audio' },
                                multiple: false
                            });
                            frame.on('select', function() {
                                var item = frame.state().get('selection').first().toJSON();
                                if (item.url) target.val(item.url);
                            });
                            frame.open();
                        });

                        $('.ua-light-select-image').on('click', function(e) {
                            e.preventDefault();
                            var target = $('#' + $(this).data('target'));
                            var preview = $('#ua-light-share-image-preview');
                            var frame = wp.media({
                                title: 'Оберіть або завантажте картинку для поширення (Facebook / Telegram)',
                                button: { text: 'Використати цю картинку' },
                                library: { type: 'image' },
                                multiple: false
                            });
                            frame.on('select', function() {
                                var item = frame.state().get('selection').first().toJSON();
                                if (item.url) {
                                    target.val(item.url);
                                    preview.attr('src', item.url).show();
                                }
                            });
                            frame.open();
                        });

                        $('.ua-light-clear-image').on('click', function(e) {
                            e.preventDefault();
                            $('#' + $(this).data('target')).val('');
                            $('#ua-light-share-image-preview').hide().attr('src', '');
                        });

                        function encodeWavFromFloat32(samples, sampleRate) {
                            var buffer = new ArrayBuffer(44 + samples.length * 2);
                            var view = new DataView(buffer);
                            function writeStr(offset, str) {
                                for (var i = 0; i < str.length; i++) {
                                    view.setUint8(offset + i, str.charCodeAt(i));
                                }
                            }
                            writeStr(0, 'RIFF');
                            view.setUint32(4, 36 + samples.length * 2, true);
                            writeStr(8, 'WAVE');
                            writeStr(12, 'fmt ');
                            view.setUint32(16, 16, true);
                            view.setUint16(20, 1, true);
                            view.setUint16(22, 1, true);
                            view.setUint32(24, sampleRate, true);
                            view.setUint32(28, sampleRate * 2, true);
                            view.setUint16(32, 2, true);
                            view.setUint16(34, 16, true);
                            writeStr(36, 'data');
                            view.setUint32(40, samples.length * 2, true);
                            var offset = 44;
                            for (var i = 0; i < samples.length; i++, offset += 2) {
                                var s = Math.max(-1, Math.min(1, samples[i]));
                                view.setInt16(offset, s < 0 ? s * 0x8000 : s * 0x7FFF, true);
                            }
                            return new Blob([view], { type: 'audio/wav' });
                        }

                        function convertBlobToWav(blob) {
                            var AudioCtx = window.AudioContext || window.webkitAudioContext;
                            if (!AudioCtx) return Promise.reject(new Error('AudioContext unsupported'));
                            var ctx = new AudioCtx();
                            return blob.arrayBuffer().then(function(arr) {
                                return ctx.decodeAudioData(arr);
                            }).then(function(decoded) {
                                var targetRate = 22050;
                                var length = Math.max(1, Math.ceil(decoded.duration * targetRate));
                                var OfflineCtx = window.OfflineAudioContext || window.webkitOfflineAudioContext;
                                if (!OfflineCtx) {
                                    var ch = decoded.getChannelData(0);
                                    try { ctx.close(); } catch (e) {}
                                    return encodeWavFromFloat32(ch, decoded.sampleRate);
                                }
                                var offline = new OfflineCtx(1, length, targetRate);
                                var src = offline.createBufferSource();
                                src.buffer = decoded;
                                src.connect(offline.destination);
                                src.start(0);
                                return offline.startRendering().then(function(rendered) {
                                    try { ctx.close(); } catch (e) {}
                                    return encodeWavFromFloat32(rendered.getChannelData(0), targetRate);
                                });
                            });
                        }

                        var currentRecorder = null;
                        $('.ua-light-record-audio').on('click', function(e) {
                            e.preventDefault();
                            var btn = $(this);
                            var targetInput = $('#' + btn.data('target'));
                            var kind = btn.data('kind') || 'off';
                            var statusEl = $('#ua-light-record-status-' + kind);

                            if (currentRecorder && currentRecorder.button && currentRecorder.button[0] === btn[0]) {
                                currentRecorder.stop();
                                return;
                            }
                            if (currentRecorder) {
                                currentRecorder.stop();
                            }

                            if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia || !window.MediaRecorder) {
                                statusEl.css('color', '#b32d2e').text('Запис з мікрофона недоступний у цьому браузері (потрібен HTTPS).');
                                return;
                            }

                            statusEl.css('color', '#555').text('Запит доступу до мікрофона…');
                            navigator.mediaDevices.getUserMedia({ audio: true }).then(function(stream) {
                                var chunks = [];
                                var recorder = new MediaRecorder(stream);
                                var autoStopTimer = null;

                                btn.text('⏹ Зупинити запис');
                                statusEl.css('color', '#b32d2e').text('● Іде запис (до 30 сек)…');

                                recorder.ondataavailable = function(ev) {
                                    if (ev.data && ev.data.size > 0) chunks.push(ev.data);
                                };

                                recorder.onstop = function() {
                                    if (autoStopTimer) clearTimeout(autoStopTimer);
                                    stream.getTracks().forEach(function(t) { t.stop(); });
                                    btn.text('🎙 Записати голос');
                                    currentRecorder = null;

                                    var rawBlob = new Blob(chunks, { type: recorder.mimeType || 'audio/webm' });
                                    if (!rawBlob.size) {
                                        statusEl.css('color', '#b32d2e').text('Порожній запис, спробуйте ще раз.');
                                        return;
                                    }
                                    statusEl.css('color', '#555').text('Обробка та збереження у WordPress…');

                                    convertBlobToWav(rawBlob).then(function(wavBlob) {
                                        var fd = new FormData();
                                        fd.append('action', 'ua_upload_voice_audio');
                                        fd.append('nonce', uploadAudioNonce);
                                        fd.append('kind', kind);
                                        fd.append('audio', wavBlob, 'ua-light-voice-' + kind + '-' + Date.now() + '.wav');
                                        return fetch(uploadAudioUrl, {
                                            method: 'POST',
                                            credentials: 'same-origin',
                                            body: fd
                                        });
                                    }).then(function(r) {
                                        return r.json();
                                    }).then(function(res) {
                                        if (!res || !res.success || !res.data || !res.data.url) {
                                            throw new Error((res && res.data && res.data.message) || 'Не вдалося зберегти запис.');
                                        }
                                        targetInput.val(res.data.url);
                                        statusEl.css('color', '#155724').text('✔ Запис збережено! Натисніть «Зберегти налаштування» нижче.');
                                    }).catch(function(err) {
                                        statusEl.css('color', '#b32d2e').text(err && err.message ? err.message : 'Помилка збереження запису.');
                                    });
                                };

                                currentRecorder = {
                                    button: btn,
                                    stop: function() {
                                        if (recorder.state !== 'inactive') recorder.stop();
                                    }
                                };
                                recorder.start();
                                autoStopTimer = setTimeout(function() {
                                    if (recorder.state !== 'inactive') recorder.stop();
                                }, 30000);
                            }).catch(function() {
                                statusEl.css('color', '#b32d2e').text('Немає доступу до мікрофона. Дозвольте мікрофон у налаштуваннях браузера.');
                            });
                        });

                        var voiceSelect = document.getElementById('ua-light-voice-name');
                        var voiceLang = document.getElementById('ua-light-voice-lang');
                        var voiceGenderSelect = document.getElementById('ua-light-voice-gender');
                        var savedVoiceName = <?php echo wp_json_encode($settings['voice_name']); ?>;
                        var savedVoiceLang = <?php echo wp_json_encode($settings['voice_lang']); ?>;
                        var voiceStatus = document.getElementById('ua-light-voice-status');

                        function refreshVoiceList() {
                            if (!voiceSelect || !('speechSynthesis' in window)) return;
                            var voices = window.speechSynthesis.getVoices() || [];
                            var previous = voiceSelect.value || savedVoiceName;
                            var preferredGender = voiceGenderSelect ? voiceGenderSelect.value : 'female';
                            voiceSelect.innerHTML = '';

                            var auto = document.createElement('option');
                            auto.value = '';
                            auto.textContent = 'Автоматично — найкращий доступний український голос (Natural / Google)';
                            voiceSelect.appendChild(auto);

                            var ukVoices = voices.filter(isUkrainianVoice).sort(function(a, b) {
                                return scoreUkrainianVoice(b, '', '', preferredGender) - scoreUkrainianVoice(a, '', '', preferredGender);
                            });
                            var otherVoices = voices.filter(function(v) { return !isUkrainianVoice(v); });

                            ukVoices.forEach(function(voice) {
                                var option = document.createElement('option');
                                option.value = voice.name;
                                option.textContent = '★ ' + voice.name + ' (' + voice.lang + ')' + (!voice.localService ? ' — якісний онлайн' : '');
                                option.dataset.lang = voice.lang || '';
                                voiceSelect.appendChild(option);
                            });

                            if (otherVoices.length) {
                                var groupOther = document.createElement('optgroup');
                                groupOther.label = 'Інші голоси браузера (не українські)';
                                otherVoices.forEach(function(voice) {
                                    var option = document.createElement('option');
                                    option.value = voice.name;
                                    option.textContent = voice.name + ' (' + voice.lang + ')';
                                    option.dataset.lang = voice.lang || '';
                                    groupOther.appendChild(option);
                                });
                                voiceSelect.appendChild(groupOther);
                            }

                            var match = Array.prototype.find.call(voiceSelect.options, function(option) {
                                return option.value === previous && (!savedVoiceLang || !option.dataset.lang || option.dataset.lang === savedVoiceLang);
                            });
                            if (match) voiceSelect.value = match.value;
                            var selected = voiceSelect.options[voiceSelect.selectedIndex];
                            if (voiceLang && selected) voiceLang.value = selected.dataset.lang || '';

                            if (voiceStatus) {
                                if (ukVoices.length) {
                                    voiceStatus.style.color = '';
                                    voiceStatus.textContent = 'Знайдено українських голосів у цьому браузері: ' + ukVoices.length + '. Найкращий у вашому браузері зараз: «' + ukVoices[0].name + '».';
                                } else {
                                    voiceStatus.style.color = '#b32d2e';
                                    voiceStatus.textContent = 'У цьому браузері немає жодного українського голосу. Для бездоганної озвучки оберіть режим «Тільки власний MP3 або запис з мікрофона» і запишіть свій голос вище.';
                                }
                            }
                        }

                        if ('speechSynthesis' in window) {
                            refreshVoiceList();
                            window.speechSynthesis.onvoiceschanged = refreshVoiceList;
                            setTimeout(refreshVoiceList, 400);
                        }
                        if (voiceSelect) voiceSelect.addEventListener('change', function() {
                            var option = voiceSelect.options[voiceSelect.selectedIndex];
                            if (voiceLang) voiceLang.value = option ? (option.dataset.lang || '') : '';
                        });
                        if (voiceGenderSelect) voiceGenderSelect.addEventListener('change', refreshVoiceList);

                        function speakPreview(text) {
                            if (!('speechSynthesis' in window) || !('SpeechSynthesisUtterance' in window)) {
                                window.alert('Цей браузер не підтримує голосове відтворення.');
                                return;
                            }
                            var chosenName = voiceSelect ? voiceSelect.value : '';
                            var chosenLang = voiceLang ? voiceLang.value : '';
                            var chosenGender = voiceGenderSelect ? voiceGenderSelect.value : 'female';
                            var rate = parseFloat($('#ua-light-voice-rate').val() || '0.95');
                            var pitch = parseFloat($('#ua-light-voice-pitch').val() || '1');
                            var volume = Math.max(0, Math.min(100, parseInt($('#ua-light-voice-volume').val() || '80', 10))) / 100;
                            var sampleDate = new Date(Date.now() + 5 * 60000);
                            var sampleTime = String(sampleDate.getHours()).padStart(2, '0') + ':' + String(sampleDate.getMinutes()).padStart(2, '0');
                            var normalized = normalizeUkrainianSpeechText(text, sampleTime, '3.1');
                            $('#ua-light-voice-preview-note').text('Текст для озвучення: «' + normalized + '»');

                            speakUkrainianText(normalized, {
                                voiceName: chosenName,
                                voiceLang: chosenLang,
                                voiceGender: chosenGender,
                                rate: rate,
                                pitch: pitch,
                                volume: volume,
                                onUnavailable: function() {
                                    window.alert('У цьому браузері не знайдено українського голосу. Оберіть голос вручну або запишіть власний голос з мікрофона / завантажте MP3.');
                                }
                            });
                        }

                        $('.ua-light-preview-voice').on('click', function(e) {
                            e.preventDefault();
                            var text = $('#' + $(this).data('target')).val();
                            if (!text) { window.alert('Введіть текст повідомлення.'); return; }
                            speakPreview(text);
                        });

                        $('.ua-light-preview-audio').on('click', function(e) {
                            e.preventDefault();
                            var url = $('#' + $(this).data('target')).val();
                            if (!url) { window.alert('Спочатку оберіть, запишіть або вкажіть аудіофайл.'); return; }
                            if (activePreviewAudio) {
                                activePreviewAudio.pause();
                                activePreviewAudio = null;
                            }
                            var audio = new Audio(url);
                            activePreviewAudio = audio;
                            audio.volume = Math.max(0, Math.min(100, parseInt($('#ua-light-sound-volume').val() || '80', 10))) / 100;
                            audio.play().catch(function() { window.alert('Браузер не дозволив відтворити файл. Перевірте посилання.'); });
                        });
                    });
                    </script>

                    <?php submit_button('Зберегти налаштування', 'primary', 'ua_save_settings'); ?>
                </form>
            </div>

            <?php UA_Light_Alert_Mobile_API::render_admin_section(); ?>
        </div>
        <?php
    }

    /* ---------------------------------------------------------
     * FRONTEND
     * ------------------------------------------------------ */

    public function render_frontend() {
        if (is_singular() && !is_admin()) {
            $current_url = get_permalink();
            if ($current_url && get_option('ua_light_schedule_page_url', '') !== $current_url) {
                update_option('ua_light_schedule_page_url', esc_url_raw($current_url), false);
            }
        }

        $settings = $this->get_settings();

        $notice_minutes = absint($settings['notice_minutes']);
        $sound_off_url = esc_url($settings['sound_off_url']);
        $push_public_key = UA_Light_Alert_Push::get_public_key();
        $push_subscribe_url = rest_url('ua-light-alert/v1/subscribe');
        $sound_on_url = esc_url($settings['sound_on_url']);
        $service_worker_url = add_query_arg('ua_light_sw', '1', home_url('/'));
        $service_worker_scope = home_url('/');

        $ajax_url = admin_url('admin-ajax.php');
        $nonce = wp_create_nonce('ua_light_frontend');

        ob_start();
        ?>
        <div id="ua-light-widget" class="ua-light-widget">
            <audio id="ua-alert-sound" preload="none"></audio>

            <h2 class="ua-widget-title">Графік відключень v. <?php echo esc_html(self::get_plugin_version()); ?></h2>
            <div id="ua-ad-slot" class="ua-ad-slot" style="display:none;"></div>

            <div class="ua-controls">
                <label class="ua-field">
                    <strong>Область:</strong>
                    <select id="ua-region">
                        <option value="">— Оберіть область —</option>
                        <option value="kyiv">Київ</option>
                        <option value="kyiv-region">Київська область</option>
                        <option value="odesa">Одеська область</option>
                        <option value="dnipro">Дніпропетровська область</option>
                        <option value="lviv">Львівська область</option>
                        <option value="kharkiv">Харківська область</option>
                    </select>
                </label>

                <label class="ua-field">
                    <strong>Група:</strong>
                    <select id="ua-group" disabled>
                        <option value="">Спочатку оберіть область</option>
                    </select>
                </label>

                <button type="button" id="ua-show">
                    Показати графік та увімкнути сповіщення
                </button>

                <?php
                $mobile_settings = UA_Light_Alert_Mobile_API::get_mobile_settings();
                $install_app_url = UA_Light_Alert_Mobile_API::get_effective_app_install_url();
                $has_play_store = !empty($mobile_settings['play_store_url']);
                ?>
                <div id="ua-apk-download-wrap" class="ua-apk-download-wrap">
                    <a id="ua-app-install-link" href="<?php echo esc_url($install_app_url); ?>" class="ua-apk-download-btn" aria-label="Встановити додаток">
                        <span class="ua-pwa-install-icon" aria-hidden="true">📲</span>
                        Встановити додаток
                    </a>
                    <?php if (!$has_play_store) : ?>
                        <p class="ua-apk-note">Після натискання підтвердіть завантаження та натисніть «Відкрити» → «Установити».</p>
                    <?php endif; ?>
                </div>

                <div id="ua-pwa-install-wrap" class="ua-pwa-install-wrap">
                    <button type="button" id="ua-pwa-install" class="ua-pwa-install" aria-label="Дивитись на сайті без встановлення додатка">
                        <span aria-hidden="true">🌐</span>
                        Дивитись на сайті без встановлення додатка
                    </button>
                    <div id="ua-pwa-install-help" class="ua-pwa-install-help" role="status" aria-live="polite" hidden></div>
                </div>

                <div class="ua-share-wrap" aria-label="Поділитися сторінкою">
                    <div class="ua-share-title">Поділитися графіком:</div>
                    <div class="ua-share-buttons">
                        <a id="ua-share-fb" class="ua-share-btn ua-share-fb" href="#" target="_blank" rel="noopener noreferrer">Facebook</a>
                        <a id="ua-share-tg" class="ua-share-btn ua-share-tg" href="#" target="_blank" rel="noopener noreferrer">Telegram</a>
                        <a id="ua-share-viber" class="ua-share-btn ua-share-viber" href="#" rel="noopener noreferrer">Viber</a>
                        <a id="ua-share-email" class="ua-share-btn ua-share-email" href="#">Email</a>
                        <button type="button" id="ua-share-copy" class="ua-share-btn ua-share-copy">Копіювати посилання</button>
                    </div>
                    <div id="ua-share-status" class="ua-share-status" role="status" aria-live="polite" hidden></div>
                </div>

                <p class="ua-help">
                    Ваш вибір області та групи збережеться на цьому пристрої.
                    Його можна змінити в будь-який момент.
                </p>
            </div>

            <div id="ua-timer-box" class="ua-timer-box" style="display:none;">
                <h3>⏳ Наступна зміна статусу</h3>
                <div id="ua-timer-text">Очікування даних...</div>
            </div>

            <div id="ua-notice" class="ua-notice" style="display:none;"></div>
            <div id="ua-result" class="ua-result"></div>
        </div>

        <style>
            .ua-light-widget {
                box-sizing: border-box;
                width: 100%;
                padding: 16px;
                border: 1px solid #e2e2e2;
                border-radius: 10px;
                background: #fff;
                color: #222;
                font-family: Arial, sans-serif;
            }
            .ua-widget-title {
                margin: 0 0 12px 0;
                font-size: 20px;
                font-weight: 700;
                color: #1c1917;
            }
            .ua-light-widget * { box-sizing: border-box; }
            .ua-apk-download-wrap { margin: 14px 0 6px; max-width: 420px; }
            .ua-pwa-install-wrap { margin: 6px 0 4px; max-width: 420px; }
            .ua-pwa-install-wrap[hidden],
            .ua-apk-download-wrap[hidden],
            .ua-light-widget .ua-pwa-install[hidden] { display: none !important; }
            @media (display-mode: standalone), (display-mode: minimal-ui), (display-mode: fullscreen), (display-mode: window-controls-overlay) {
                .ua-pwa-install-wrap,
                .ua-apk-download-wrap { display: none !important; }
            }
            .ua-apk-download-btn {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                gap: 9px;
                width: 100%;
                max-width: 420px;
                min-height: 48px;
                padding: 12px 18px;
                border: 0;
                border-radius: 8px;
                background: #ff6b00;
                color: #fff !important;
                font-size: 16px;
                font-weight: 700;
                text-decoration: none !important;
                text-align: center;
                cursor: pointer;
            }
            .ua-apk-download-btn:hover { background: #e85f00; }
            .ua-apk-download-btn:focus-visible { outline: 3px solid #222; outline-offset: 3px; }
            .ua-apk-note {
                margin: 5px 0 0;
                font-size: 12px;
                line-height: 1.4;
                color: #555;
            }
            .ua-light-widget .ua-pwa-install {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                gap: 8px;
                width: 100%;
                max-width: 420px;
                min-height: 42px;
                padding: 9px 14px;
                border: 1px solid #d4d4d8;
                border-radius: 8px;
                background: #fff;
                color: #222;
                font-size: 14px;
                font-weight: 600;
                cursor: pointer;
                text-align: center;
            }
            .ua-light-widget .ua-pwa-install:hover { background: #f5f5f5; }
            .ua-light-widget .ua-pwa-install:focus-visible { outline: 3px solid #222; outline-offset: 3px; }
            .ua-pwa-install-icon { font-size: 20px; line-height: 1; }
            .ua-pwa-chrome-btn {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                margin-top: 8px;
                padding: 8px 14px;
                border-radius: 6px;
                background: #ff6b00;
                color: #fff !important;
                font-size: 13px;
                font-weight: 700;
                text-decoration: none !important;
            }
            .ua-share-wrap {
                margin: 12px 0 4px;
                padding: 10px 12px;
                border: 1px solid #ececec;
                border-radius: 8px;
                background: #fafafa;
                max-width: 420px;
            }
            .ua-share-title {
                margin: 0 0 8px;
                font-size: 13px;
                font-weight: 700;
                color: #333;
            }
            .ua-share-buttons {
                display: flex;
                flex-wrap: wrap;
                gap: 6px;
            }
            .ua-share-btn {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                min-height: 36px;
                padding: 7px 11px;
                border: 0;
                border-radius: 6px;
                font-size: 13px;
                font-weight: 600;
                color: #fff !important;
                text-decoration: none !important;
                cursor: pointer;
                line-height: 1.2;
            }
            .ua-share-fb { background: #1877f2; }
            .ua-share-tg { background: #229ed9; }
            .ua-share-viber { background: #7360f2; }
            .ua-share-email { background: #555; }
            .ua-share-copy { background: #ff6b00; }
            .ua-share-btn:hover { opacity: 0.9; }
            .ua-share-status {
                margin-top: 8px;
                font-size: 13px;
                font-weight: 600;
                color: #155724;
            }
            .ua-pwa-install-help {
                margin: 10px 0 0;
                padding: 10px 12px;
                border-left: 4px solid #ff6b00;
                border-radius: 6px;
                background: #fff7f0;
                color: #222;
                font-size: 14px;
                line-height: 1.5;
                max-width: 420px;
            }
            .ua-pwa-install-help.is-success {
                border-left-color: #1e7e34;
                background: #edf9f0;
                color: #155724;
            }
            .ua-pwa-install-help.is-info {
                border-left-color: #0c5460;
                background: #e8f4ff;
                color: #17466b;
            }
            .ua-field {
                display: block;
                margin-bottom: 14px;
            }
            .ua-field select {
                display: block;
                width: 100%;
                min-height: 42px;
                margin-top: 6px;
                padding: 8px;
                border: 1px solid #ccc;
                border-radius: 5px;
                background: #fff;
            }
            #ua-show {
                width: 100%;
                min-height: 44px;
                padding: 10px 15px;
                border: 0;
                border-radius: 5px;
                background: #ff6b00;
                color: #fff;
                font-weight: bold;
                cursor: pointer;
            }
            #ua-show:disabled { opacity: .6; }
            .ua-help {
                margin: 9px 0 0;
                color: #666;
                font-size: 12px;
            }
            .ua-timer-box {
                margin-top: 15px;
                padding: 15px;
                border-left: 4px solid #f0ad00;
                border-radius: 5px;
                background: #fff3cd;
                color: #765500;
                text-align: center;
            }
            .ua-timer-box h3 {
                margin: 0 0 8px;
                font-size: 17px;
            }
            #ua-timer-text {
                font-size: 20px;
                font-weight: bold;
            }
            .ua-notice {
                margin-top: 12px;
                padding: 12px;
                border-radius: 5px;
                background: #e8f4ff;
                color: #17466b;
                font-weight: bold;
            }
            .ua-result { margin-top: 15px; }
            .ua-result table {
                width: 100%;
                border-collapse: collapse;
                text-align: center;
                font-size: 13px;
            }
            .ua-result th, .ua-result td {
                padding: 7px 4px;
                border: 1px solid #ddd;
            }
            .ua-result th { background: #f3f3f3; }
            .ua-ad-slot { margin: 0 0 16px 0; }
            .ua-ad-slot img { max-width: 100%; height: auto; display: block; margin: 0 auto; border-radius: 6px; }
            @media (max-width: 480px) {
                .ua-light-widget { padding: 10px; }
                .ua-result table { font-size: 12px; }
                .ua-result th, .ua-result td { padding: 6px 2px; }
            }
        </style>

        <script>
        (function() {
            'use strict';

            var widget = document.getElementById('ua-light-widget');
            if (!widget || widget.dataset.initialized === '1') {
                return;
            }
            widget.dataset.initialized = '1';

            var regionSelect = document.getElementById('ua-region');
            var groupSelect = document.getElementById('ua-group');
            var showButton = document.getElementById('ua-show');
            var resultDiv = document.getElementById('ua-result');
            var adSlot = document.getElementById('ua-ad-slot');
            var timerBox = document.getElementById('ua-timer-box');
            var timerText = document.getElementById('ua-timer-text');
            var noticeBox = document.getElementById('ua-notice');
            var soundEl = document.getElementById('ua-alert-sound');
            var alertAudioContext = null;

            function unlockAlertAudio() {
                var AudioContextClass = window.AudioContext || window.webkitAudioContext;
                if (!AudioContextClass) return;
                try {
                    if (!alertAudioContext) alertAudioContext = new AudioContextClass();
                    if (alertAudioContext.state === 'suspended') {
                        alertAudioContext.resume().catch(function() {});
                    }
                } catch (e) {}
            }

            function playDefaultAlertTone(status) {
                if (!alertAudioContext || soundVolume <= 0) return;
                if (alertAudioContext.state === 'suspended') {
                    alertAudioContext.resume().catch(function() {});
                }
                var notes = status === 'yes' ? [523.25, 659.25, 783.99] : [783.99, 587.33, 440];
                var spacing = 0.19;
                for (var repeat = 0; repeat <= alertRepeat; repeat++) {
                    notes.forEach(function(frequency, index) {
                        var startAt = alertAudioContext.currentTime + (repeat * notes.length + index) * spacing;
                        var oscillator = alertAudioContext.createOscillator();
                        var gain = alertAudioContext.createGain();
                        oscillator.type = 'sine';
                        oscillator.frequency.setValueAtTime(frequency, startAt);
                        gain.gain.setValueAtTime(0.0001, startAt);
                        gain.gain.exponentialRampToValueAtTime(Math.max(0.0001, soundVolume * 0.18), startAt + 0.02);
                        gain.gain.exponentialRampToValueAtTime(0.0001, startAt + 0.15);
                        oscillator.connect(gain);
                        gain.connect(alertAudioContext.destination);
                        oscillator.start(startAt);
                        oscillator.stop(startAt + 0.16);
                    });
                }
            }

            var currentData = null;
            var currentGroupData = null;
            var activeRegion = '';
            var activeGroup = '';
            var ticker = null;
            var refreshTicker = null;
            var noticeMinutes = <?php echo (int) $notice_minutes; ?>;
            var alertMode = <?php echo wp_json_encode($settings['alert_mode']); ?>;
            var voiceEnabled = <?php echo !empty($settings['voice_enabled']) ? 'true' : 'false'; ?>;
            var voiceGender = <?php echo wp_json_encode($settings['voice_gender']); ?>;
            var voiceName = <?php echo wp_json_encode($settings['voice_name']); ?>;
            var voiceLang = <?php echo wp_json_encode($settings['voice_lang']); ?>;
            var voiceRate = <?php echo wp_json_encode((float) $settings['voice_rate']); ?>;
            var voicePitch = <?php echo wp_json_encode((float) $settings['voice_pitch']); ?>;
            var voiceTextOff = <?php echo wp_json_encode($settings['voice_text_off']); ?>;
            var voiceTextOn = <?php echo wp_json_encode($settings['voice_text_on']); ?>;
            var voiceVolume = <?php echo max(0, min(100, (int) $settings['voice_volume'])) / 100; ?>;
            var soundVolume = <?php echo max(0, min(100, (int) $settings['sound_volume'])) / 100; ?>;
            var alertRepeat = <?php echo max(0, min(2, (int) $settings['alert_repeat'])); ?>;
            var quietStart = <?php echo wp_json_encode($settings['quiet_start']); ?>;
            var quietEnd = <?php echo wp_json_encode($settings['quiet_end']); ?>;
            var soundUrls = {
                off: <?php echo wp_json_encode($sound_off_url); ?>,
                on: <?php echo wp_json_encode($sound_on_url); ?>
            };
            var serviceWorkerUrl = <?php echo wp_json_encode($service_worker_url); ?>;
            var serviceWorkerScope = <?php echo wp_json_encode($service_worker_scope); ?>;
            var serviceWorkerRegistration = null;
            var ajaxUrl = <?php echo wp_json_encode($ajax_url); ?>;
            var ajaxNonce = <?php echo wp_json_encode($nonce); ?>;
            var vapidPublicKey = <?php echo wp_json_encode($push_public_key); ?>;
            var pushSubscribeUrl = <?php echo wp_json_encode($push_subscribe_url); ?>;
            var installWrap = document.getElementById('ua-pwa-install-wrap');
            var playStoreWrap = document.getElementById('ua-play-store-wrap');
            var apkWrap = document.getElementById('ua-apk-download-wrap');
            var installButton = document.getElementById('ua-pwa-install');
            var installHelp = document.getElementById('ua-pwa-install-help');
            var pwaInstalledFlagKey = 'ua_light_pwa_installed_v1';
            var deferredInstallPrompt = window.uaDeferredInstallPrompt || null;

            function isPwaInstalled() {
                if (window.navigator.standalone === true) return true;
                if (document.referrer && document.referrer.indexOf('android-app://') === 0) return true;
                if (!window.matchMedia) return false;
                return ['standalone', 'window-controls-overlay', 'minimal-ui', 'fullscreen'].some(function(mode) {
                    return window.matchMedia('(display-mode: ' + mode + ')').matches;
                });
            }

            function readInstalledFlag() {
                try {
                    return localStorage.getItem(pwaInstalledFlagKey) === '1';
                } catch (e) {
                    return false;
                }
            }

            function writeInstalledFlag(installed) {
                try {
                    if (installed) {
                        localStorage.setItem(pwaInstalledFlagKey, '1');
                    } else {
                        localStorage.removeItem(pwaInstalledFlagKey);
                    }
                } catch (e) {}
            }

            function syncStandaloneVisibility() {
                if (isPwaInstalled()) {
                    if (installWrap) installWrap.hidden = true;
                    if (playStoreWrap) playStoreWrap.hidden = true;
                    if (apkWrap) apkWrap.hidden = true;
                }
            }

            function checkRelatedInstalledApps() {
                if (!navigator.getInstalledRelatedApps) {
                    return Promise.resolve(false);
                }
                return navigator.getInstalledRelatedApps().then(function(apps) {
                    if (!Array.isArray(apps)) return false;
                    return apps.some(function(app) {
                        return app && app.platform === 'webapp';
                    });
                }).catch(function() {
                    return false;
                });
            }

            function showInstallHelp(message, variant, showChromeOpenBtn) {
                if (!installHelp) return;
                installHelp.textContent = message;
                if (showChromeOpenBtn) {
                    var br = document.createElement('br');
                    var chromeLink = document.createElement('a');
                    chromeLink.className = 'ua-pwa-chrome-btn';
                    chromeLink.textContent = 'Відкрити в Google Chrome для встановлення';
                    chromeLink.href = 'intent://' + window.location.host + window.location.pathname + window.location.search + '#Intent;scheme=https;package=com.android.chrome;end';
                    installHelp.appendChild(br);
                    installHelp.appendChild(chromeLink);
                }
                installHelp.className = 'ua-pwa-install-help' + (variant ? ' is-' + variant : '');
                installHelp.hidden = false;
            }

            function isAndroidInAppBrowser() {
                var ua = window.navigator.userAgent || '';
                return /android/i.test(ua) && /FBAN|FBAV|Instagram|Telegram|Viber|WhatsApp|Line\/|Twitter|TikTok|; wv\)/i.test(ua);
            }

            function getManualInstallMessage() {
                var ua = window.navigator.userAgent || '';
                var isInApp = /FBAN|FBAV|Instagram|Telegram|Viber|WhatsApp|Line\/|Twitter|TikTok|; wv\)/i.test(ua);
                if (isInApp) {
                    return 'Ви відкрили сторінку у вбудованому браузері (Telegram / Viber / Facebook). Натисніть кнопку нижче або меню ⋮ → «Відкрити в Chrome», і додаток встановиться в 1 клік без файлів.';
                }
                var isIos = /iphone|ipad|ipod/i.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
                if (isIos) {
                    if (/CriOS|FxiOS|EdgiOS/i.test(ua)) {
                        return 'На iPhone/iPad натисніть «Поділитися» (стрілка вгору біля адресного рядка) → «На початковий екран» → «Додати» (або відкрийте сторінку в Safari).';
                    }
                    return 'Щоб встановити на iPhone/iPad: натисніть «Поділитися» (квадрат зі стрілкою вгору в Safari) → «На початковий екран» → «Додати».';
                }
                var isAndroid = /android/i.test(ua);
                if (isAndroid) {
                    if (/firefox|fxios/i.test(ua)) {
                        return 'У Firefox на Android натисніть меню ⋮ → «Встановити» (або «Додати на головний екран»).';
                    }
                    return 'Натисніть меню ⋮ у правому верхньому куті браузера → «Додати на головний екран» → «Встановити» (якщо там відображається «Відкрити застосунок» — додаток уже встановлено).';
                }
                var isSafariMac = /safari/i.test(ua) && !/chrome|chromium|crios|edg|opr|opera/i.test(ua);
                if (isSafariMac) {
                    return 'У Safari натисніть у верхньому меню «Файл» → «Додати в Dock» (або кнопку «Поділитися» → «Додати в Dock»).';
                }
                if (/firefox/i.test(ua)) {
                    return 'Firefox на комп’ютері не підтримує автоматичне встановлення веб-додатків. Відкрийте цю сторінку в Google Chrome або Microsoft Edge та натисніть «Встановити додаток на телефон».';
                }
                return 'Натисніть значок встановлення у правому краю адресного рядка браузера або відкрийте меню ⋮ → «Зберегти й поділитися» → «Встановити сторінку як додаток».';
            }

            function triggerNativeInstallPrompt(promptEvent) {
                deferredInstallPrompt = null;
                window.uaDeferredInstallPrompt = null;
                writeInstalledFlag(false);
                promptEvent.prompt();
                return promptEvent.userChoice.then(function(choice) {
                    if (choice && choice.outcome === 'accepted') {
                        writeInstalledFlag(true);
                        showInstallHelp('✔ Іконку «Графік світла» створено на вашому пристрої!', 'success');
                    } else {
                        showInstallHelp('Створення іконки скасовано. Натисніть «Створити іконку» ще раз, коли будете готові.', '');
                    }
                }).catch(function() {
                    showInstallHelp(getManualInstallMessage(), '');
                });
            }

            function waitForInstallPrompt(timeoutMs) {
                if (deferredInstallPrompt || window.uaDeferredInstallPrompt) {
                    return Promise.resolve(deferredInstallPrompt || window.uaDeferredInstallPrompt);
                }
                return new Promise(function(resolve) {
                    var done = false;
                    var timer = setTimeout(function() {
                        if (done) return;
                        done = true;
                        window.removeEventListener('ua-install-ready', onReady);
                        resolve(deferredInstallPrompt || window.uaDeferredInstallPrompt || null);
                    }, timeoutMs);
                    function onReady() {
                        if (done) return;
                        done = true;
                        clearTimeout(timer);
                        window.removeEventListener('ua-install-ready', onReady);
                        resolve(deferredInstallPrompt || window.uaDeferredInstallPrompt || null);
                    }
                    window.addEventListener('ua-install-ready', onReady);
                    registerPwaServiceWorker();
                });
            }

            syncStandaloneVisibility();

            if (isPwaInstalled()) {
                writeInstalledFlag(true);
            } else {
                checkRelatedInstalledApps().then(function(installed) {
                    if (installed && !deferredInstallPrompt && !window.uaDeferredInstallPrompt) {
                        writeInstalledFlag(true);
                    }
                });
            }

            window.addEventListener('ua-install-ready', function() {
                if (window.uaDeferredInstallPrompt) {
                    deferredInstallPrompt = window.uaDeferredInstallPrompt;
                    writeInstalledFlag(false);
                }
            });

            window.addEventListener('beforeinstallprompt', function(event) {
                event.preventDefault();
                deferredInstallPrompt = event;
                window.uaDeferredInstallPrompt = event;
                // Chromium only fires beforeinstallprompt when the app is NOT installed.
                writeInstalledFlag(false);
            });

            window.addEventListener('ua-app-installed', function() {
                deferredInstallPrompt = null;
                writeInstalledFlag(true);
                showInstallHelp('✔ Іконку «Графік світла» створено на вашому пристрої!', 'success');
            });

            window.addEventListener('appinstalled', function() {
                deferredInstallPrompt = null;
                window.uaDeferredInstallPrompt = null;
                writeInstalledFlag(true);
                showInstallHelp('✔ Іконку «Графік світла» створено на вашому пристрої!', 'success');
            });

            if (installButton) {
                var defaultInstallHtml = installButton.innerHTML;
                installButton.addEventListener('click', function() {
                    if (isPwaInstalled()) {
                        writeInstalledFlag(true);
                        syncStandaloneVisibility();
                        return;
                    }

                    var promptEvent = deferredInstallPrompt || window.uaDeferredInstallPrompt;
                    if (promptEvent) {
                        triggerNativeInstallPrompt(promptEvent);
                        return;
                    }

                    if (isAndroidInAppBrowser()) {
                        showInstallHelp(getManualInstallMessage(), '', true);
                        return;
                    }

                    if (regionSelect) {
                        regionSelect.scrollIntoView({behavior: 'smooth', block: 'center'});
                        regionSelect.focus();
                    }
                    showInstallHelp('Ви можете дивитися графік і ввімкнути сповіщення прямо тут на сайті, або закріпити веб-версію (PWA) на екран через меню браузера ⋮.', 'info');
                });
            }

            (function setupShareButtons() {
                var shareUrl = (<?php echo wp_json_encode(self::get_effective_share_config()['url']); ?> || window.location.href).split('#')[0];
                var shareTitle = <?php echo wp_json_encode(self::get_effective_share_config()['title']); ?> || 'Графік відключень світла та звукові сповіщення';
                var shareText = <?php echo wp_json_encode(self::get_effective_share_config()['description']); ?> || 'Актуальний графік відключень електроенергії, зворотний таймер та голосові й звукові сповіщення про зміни.';
                var fullShareText = shareTitle + ' — ' + shareText;
                var fbBtn = document.getElementById('ua-share-fb');
                var tgBtn = document.getElementById('ua-share-tg');
                var viberBtn = document.getElementById('ua-share-viber');
                var emailBtn = document.getElementById('ua-share-email');
                var copyBtn = document.getElementById('ua-share-copy');
                var shareStatus = document.getElementById('ua-share-status');

                if (fbBtn) {
                    fbBtn.href = 'https://www.facebook.com/sharer/sharer.php?u=' + encodeURIComponent(shareUrl);
                }
                if (tgBtn) {
                    tgBtn.href = 'https://t.me/share/url?url=' + encodeURIComponent(shareUrl) + '&text=' + encodeURIComponent(fullShareText);
                }
                if (viberBtn) {
                    viberBtn.href = 'viber://forward?text=' + encodeURIComponent(fullShareText + '\n' + shareUrl);
                }
                if (emailBtn) {
                    emailBtn.href = 'mailto:?subject=' + encodeURIComponent(shareTitle) + '&body=' + encodeURIComponent(fullShareText + '\n' + shareUrl);
                }
                if (copyBtn) {
                    copyBtn.addEventListener('click', function() {
                        function onCopied() {
                            if (!shareStatus) return;
                            shareStatus.textContent = '✔ Посилання скопійовано!';
                            shareStatus.hidden = false;
                            setTimeout(function() {
                                shareStatus.hidden = true;
                            }, 3500);
                        }
                        if (navigator.clipboard && navigator.clipboard.writeText) {
                            navigator.clipboard.writeText(shareUrl).then(onCopied).catch(function() {
                                fallbackCopy();
                            });
                        } else {
                            fallbackCopy();
                        }
                        function fallbackCopy() {
                            try {
                                var temp = document.createElement('textarea');
                                temp.value = shareUrl;
                                temp.style.position = 'fixed';
                                temp.style.opacity = '0';
                                document.body.appendChild(temp);
                                temp.focus();
                                temp.select();
                                document.execCommand('copy');
                                document.body.removeChild(temp);
                                onCopied();
                            } catch (e) {}
                        }
                    });
                }
            })();

            var storageKey = 'ua_light_alert_selection_v1';
            var alertedEvents = {};

            function saveSelection() {
                try {
                    localStorage.setItem(storageKey, JSON.stringify({
                        region: regionSelect.value,
                        group: groupSelect.value
                    }));
                } catch (e) {}
            }

            function readSelection() {
                try {
                    var saved = JSON.parse(localStorage.getItem(storageKey) || '{}');
                    if (saved && saved.region) {
                        regionSelect.value = saved.region;
                        loadRegion(saved.region, saved.group || '');
                    }
                } catch (e) {}
            }

            function getLatestData(data) {
                if (!data || !data.fact || !data.fact.data) {
                    return null;
                }

                var keys = Object.keys(data.fact.data).sort();
                if (!keys.length) {
                    return null;
                }

                var latestKey = keys[keys.length - 1];
                return data.fact.data[latestKey] || null;
            }

            var scheduleProxyBaseUrl = <?php echo wp_json_encode(rest_url('ua-light-alert/v1/schedule')); ?>;
            var regionScheduleUrls = {
                'kyiv': ['https://raw.githubusercontent.com/uapowerguardkit/outage-data-ua/main/data/kyiv.json'],
                'kyiv-region': ['https://raw.githubusercontent.com/uapowerguardkit/outage-data-ua/main/data/kyiv-region.json'],
                'odesa': ['https://raw.githubusercontent.com/uapowerguardkit/outage-data-ua/main/data/odesa.json'],
                'dnipro': ['https://raw.githubusercontent.com/uapowerguardkit/outage-data-ua/main/data/dnipro.json'],
                'lviv': [
                    'https://raw.githubusercontent.com/yaroslav2901/OE_OUTAGE_DATA/main/data/Lvivoblenerho.json',
                    'https://raw.githubusercontent.com/uapowerguardkit/outage-data-ua/main/data/lviv.json'
                ],
                'kharkiv': [
                    'https://raw.githubusercontent.com/yaroslav2901/OE_OUTAGE_DATA/main/data/Kharkivoblenerho.json',
                    'https://raw.githubusercontent.com/uapowerguardkit/outage-data-ua/main/data/kharkiv.json'
                ]
            };

            function getRegionScheduleUrls(region) {
                var list = (regionScheduleUrls[region] || [
                    'https://raw.githubusercontent.com/uapowerguardkit/outage-data-ua/main/data/' + encodeURIComponent(region) + '.json'
                ]).slice();
                if (scheduleProxyBaseUrl) {
                    var sep = scheduleProxyBaseUrl.indexOf('?') === -1 ? '?' : '&';
                    list.push(scheduleProxyBaseUrl + sep + 'region=' + encodeURIComponent(region));
                }
                return list;
            }

            function fetchRegionSchedule(region) {
                var urls = getRegionScheduleUrls(region);
                function tryAt(index) {
                    if (index >= urls.length) {
                        return Promise.reject(new Error('Не вдалося отримати графік'));
                    }
                    return fetch(urls[index], {cache: 'no-store'})
                        .then(function(response) {
                            if (!response.ok) {
                                throw new Error('HTTP ' + response.status);
                            }
                            return response.json();
                        })
                        .then(function(data) {
                            if (!getLatestData(data)) {
                                throw new Error('У файлі немає даних про групи');
                            }
                            return data;
                        })
                        .catch(function() {
                            return tryAt(index + 1);
                        });
                }
                return tryAt(0);
            }

            function loadRegion(region, preferredGroup) {
                currentData = null;
                currentGroupData = null;
                groupSelect.disabled = true;
                groupSelect.innerHTML = '<option value="">Завантаження груп...</option>';

                if (ticker) {
                    clearInterval(ticker);
                    ticker = null;
                }
                if (refreshTicker) {
                    clearInterval(refreshTicker);
                    refreshTicker = null;
                }

                timerBox.style.display = 'none';
                resultDiv.innerHTML = '';
                adSlot.innerHTML = '';

                if (!region) {
                    groupSelect.innerHTML = '<option value="">Спочатку оберіть область</option>';
                    return;
                }

                fetchRegionSchedule(region)
                    .then(function(data) {
                        currentData = data;

                        var groupsData = getLatestData(data);
                        if (!groupsData) {
                            throw new Error('У файлі немає даних про групи');
                        }

                        groupSelect.innerHTML = '<option value="">— Оберіть групу —</option>';

                        Object.keys(groupsData).sort().forEach(function(groupName) {
                            var option = document.createElement('option');
                            option.value = groupName;
                            option.textContent = groupName.replace('GPV', '');
                            groupSelect.appendChild(option);
                        });

                        groupSelect.disabled = false;

                        if (preferredGroup && groupsData[preferredGroup]) {
                            groupSelect.value = preferredGroup;
                            if (groupSelect.value) {
                                activateSchedule();
                            }
                        }
                    })
                    .catch(function(error) {
                        groupSelect.innerHTML = '<option value="">Помилка завантаження</option>';
                        resultDiv.textContent = error.message;
                    });
            }

            regionSelect.addEventListener('change', function() {
                saveSelection();
                loadRegion(this.value, '');
            });

            groupSelect.addEventListener('change', function() {
                saveSelection();
            });

            showButton.addEventListener('click', function() {
                unlockAlertAudio();
                if (!regionSelect.value) {
                    alert('Оберіть область.');
                    return;
                }

                if (!groupSelect.value) {
                    alert('Оберіть групу.');
                    return;
                }

                if (!currentData) {
                    alert('Дані ще завантажуються. Спробуйте трохи пізніше.');
                    return;
                }

                saveSelection();

                if ('Notification' in window) {
                    var permissionRequest = Notification.permission === 'default'
                        ? Notification.requestPermission()
                        : Promise.resolve(Notification.permission);
                    permissionRequest.then(function(permission) {
                        if (permission === 'granted') {
                            registerPwaServiceWorker().then(function(registration) {
                                if (registration) {
                                    subscribeForPush(registration);
                                }
                            });
                        }
                    }).catch(function() {});
                }

                if (soundEl) {
                    var testSound = soundUrls.off || soundUrls.on;
                    if (testSound) {
                        soundEl.src = testSound;
                        soundEl.play().then(function() {
                            soundEl.pause();
                            soundEl.currentTime = 0;
                        }).catch(function() {});
                    }
                }

                activateSchedule();
            });

            function activateSchedule() {
                var groupsData = getLatestData(currentData);
                var group = groupSelect.value;

                if (!groupsData || !groupsData[group]) {
                    resultDiv.textContent = 'Дані для цієї групи відсутні.';
                    return;
                }

                activeRegion = regionSelect.value;
                activeGroup = group;
                currentGroupData = groupsData[group];

                saveSelection();
                renderSchedule(currentGroupData);

                if (ticker) {
                    clearInterval(ticker);
                }

                if (refreshTicker) {
                    clearInterval(refreshTicker);
                }

                checkNextChange();
                ticker = setInterval(checkNextChange, 1000);

                refreshTicker = setInterval(function() {
                    refreshScheduleData();
                }, 300000);

                loadAds(activeRegion, activeGroup);
            }

            function normalizeHalfHourStatus(status, half) {
                if (status === 'yes' || status === 'no') return status;
                // Source semantics: "first" = outage in the first half-hour;
                // "second" = outage in the second half-hour.
                if (status === 'first') return half === 0 ? 'no' : 'yes';
                if (status === 'second') return half === 0 ? 'yes' : 'no';
                return null;
            }

            function renderSchedule(groupData) {
                resultDiv.innerHTML = '';

                var updated = currentData.lastUpdated || '';
                if (updated) {
                    var updatedLine = document.createElement('p');
                    updatedLine.textContent = 'Оновлено: ' + new Date(updated).toLocaleString('uk-UA');
                    resultDiv.appendChild(updatedLine);
                }

                var table = document.createElement('table');
                var thead = document.createElement('thead');
                var header = document.createElement('tr');

                var hourHeader = document.createElement('th');
                hourHeader.textContent = 'Година';

                var statusHeader = document.createElement('th');
                statusHeader.textContent = 'Статус';

                header.appendChild(hourHeader);
                header.appendChild(statusHeader);
                thead.appendChild(header);
                table.appendChild(thead);

                var tbody = document.createElement('tbody');

                for (var slot = 0; slot < 48; slot++) {
                    var hourKey = String(Math.floor(slot / 2) + 1);
                    var sourceStatus = groupData[hourKey];
                    var half = slot % 2;
                    var status = normalizeHalfHourStatus(sourceStatus, half);
                    var startMinutes = slot * 30;
                    var endMinutes = (startMinutes + 30) % 1440;
                    var fmt = function(value) {
                        return String(Math.floor(value / 60)).padStart(2, '0') + ':' +
                            String(value % 60).padStart(2, '0');
                    };

                    var row = document.createElement('tr');
                    var hourCell = document.createElement('td');
                    var statusCell = document.createElement('td');
                    hourCell.textContent = fmt(startMinutes) + ' — ' + fmt(endMinutes);
                    statusCell.style.fontWeight = 'bold';

                    if (status === 'yes') {
                        statusCell.textContent = 'Світло є';
                        statusCell.style.backgroundColor = '#d4edda';
                        statusCell.style.color = '#155724';
                    } else if (status === 'no') {
                        statusCell.textContent = 'Світла немає';
                        statusCell.style.backgroundColor = '#f8d7da';
                        statusCell.style.color = '#721c24';
                    } else {
                        statusCell.textContent = 'Немає даних';
                        statusCell.style.backgroundColor = '#fff3cd';
                        statusCell.style.color = '#856404';
                    }

                    row.appendChild(hourCell);
                    row.appendChild(statusCell);
                    tbody.appendChild(row);
                }

                table.appendChild(tbody);
                resultDiv.appendChild(table);
            }

            /*
             * Ключі джерела:
             * 1 = 00:00–01:00
             * 2 = 01:00–02:00
             * ...
             * 21 = 20:00–21:00
             *
             * Тому при переході на 20:00 порівнюються
             * ключі 20 та 21. Додатковий зсув не застосовується.
             */

            function checkNextChange() {
                if (!currentGroupData || !activeGroup) return;
                var now = new Date();
                var currentSlot = now.getHours() * 2 + (now.getMinutes() >= 30 ? 1 : 0);
                var currentKey = String(Math.floor(currentSlot / 2) + 1);
                var currentStatus = normalizeHalfHourStatus(currentGroupData[currentKey], currentSlot % 2);
                if (!currentStatus) {
                    timerBox.style.display = 'block';
                    timerText.textContent = 'Для поточного часу немає достовірних даних.';
                    return;
                }

                var nextEvent = null;
                for (var offset = 1; offset <= 48; offset++) {
                    var slot = (currentSlot + offset) % 48;
                    var key = String(Math.floor(slot / 2) + 1);
                    var status = normalizeHalfHourStatus(currentGroupData[key], slot % 2);
                    if (!status) continue;
                    if (status !== currentStatus) {
                        var target = new Date(now);
                        target.setSeconds(0, 0);
                        target.setMinutes(Math.floor(target.getMinutes() / 30) * 30);
                        target.setMinutes(target.getMinutes() + offset * 30);
                        nextEvent = {
                            time: target,
                            status: status,
                            key: activeRegion + '_' + activeGroup + '_' + target.getFullYear() + '_' +
                                target.getMonth() + '_' + target.getDate() + '_' + target.getHours() + '_' + target.getMinutes()
                        };
                        break;
                    }
                }

                timerBox.style.display = 'block';
                if (!nextEvent) {
                    timerText.textContent = 'Наступних змін у графіку не знайдено.';
                    return;
                }
                var diff = nextEvent.time.getTime() - now.getTime();
                var secondsLeft = Math.max(0, Math.floor(diff / 1000));
                var minutesLeft = Math.floor(secondsLeft / 60);
                var seconds = secondsLeft % 60;
                var eventText = nextEvent.status === 'yes'
                    ? 'За графіком очікується відновлення електропостачання'
                    : 'За графіком очікується відключення електроенергії';

                if (diff > 0 && diff <= noticeMinutes * 60 * 1000) {
                    timerText.textContent = eventText + ' через ' + minutesLeft +
                        ' хв ' + String(seconds).padStart(2, '0') + ' сек';
                    if (!alertedEvents[nextEvent.key]) {
                        alertedEvents[nextEvent.key] = true;
                        sendActivePageAlert(eventText, nextEvent);
                    }
                } else {
                    var hh = String(nextEvent.time.getHours()).padStart(2, '0');
                    var mm = String(nextEvent.time.getMinutes()).padStart(2, '0');
                    timerText.textContent = 'Наступна зміна за графіком о ' + hh + ':' + mm +
                        '. Попередження за ' + noticeMinutes + ' хвилин.';
                }
            }

            function registerPwaServiceWorker() {
                if (!('serviceWorker' in navigator)) {
                    return Promise.resolve(null);
                }
                if (window.uaSwRegPromise) {
                    return window.uaSwRegPromise.then(function(registration) {
                        if (registration) {
                            serviceWorkerRegistration = registration;
                        }
                        return registration;
                    });
                }
                window.uaSwRegPromise = navigator.serviceWorker.register(serviceWorkerUrl, {scope: serviceWorkerScope})
                    .then(function(registration) {
                        serviceWorkerRegistration = registration;
                        return registration;
                    })
                    .catch(function() { return null; });
                return window.uaSwRegPromise;
            }

            function urlBase64ToUint8Array(base64String) {
                var padding = '='.repeat((4 - base64String.length % 4) % 4);
                var base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
                var raw = window.atob(base64);
                var output = new Uint8Array(raw.length);
                for (var i = 0; i < raw.length; i++) {
                    output[i] = raw.charCodeAt(i);
                }
                return output;
            }

            function subscribeForPush(registration) {
                if (!registration.pushManager || !vapidPublicKey || !window.fetch) {
                    return Promise.resolve(null);
                }
                return registration.pushManager.getSubscription().then(function(subscription) {
                    if (subscription) {
                        return subscription;
                    }
                    return registration.pushManager.subscribe({
                        userVisibleOnly: true,
                        applicationServerKey: urlBase64ToUint8Array(vapidPublicKey)
                    });
                }).then(function(subscription) {
                    return fetch(pushSubscribeUrl, {
                        method: 'POST',
                        headers: {'Content-Type': 'application/json'},
                        body: JSON.stringify({
                            subscription: subscription.toJSON(),
                            region: regionSelect.value,
                            group: groupSelect.value,
                            page_url: window.location.href
                        })
                    }).then(function(response) {
                        if (!response.ok) {
                            throw new Error('Не вдалося зберегти push-підписку.');
                        }
                        noticeBox.style.display = 'block';
                        noticeBox.textContent = 'Сповіщення для вибраної області та групи увімкнено.';
                        return subscription;
                    });
                }).catch(function(error) {
                    if (window.console && console.warn) {
                        console.warn('UA Light Alert push subscription:', error);
                    }
                    return null;
                });
            }

            function isQuietHoursNow() {
                if (!quietStart || !quietEnd || quietStart === quietEnd) return false;
                var now = new Date();
                var current = now.getHours() * 60 + now.getMinutes();
                var startParts = quietStart.split(':');
                var endParts = quietEnd.split(':');
                var start = parseInt(startParts[0], 10) * 60 + parseInt(startParts[1], 10);
                var end = parseInt(endParts[0], 10) * 60 + parseInt(endParts[1], 10);
                return start < end ? (current >= start && current < end) : (current >= start || current < end);
            }

            <?php echo $this->get_speech_helper_js(); ?>

            if ('speechSynthesis' in window && window.speechSynthesis.getVoices) {
                window.speechSynthesis.getVoices();
                window.speechSynthesis.addEventListener('voiceschanged', function() {});
            }

            function sendActivePageAlert(message, event) {
                noticeBox.style.display = 'block';
                noticeBox.textContent = '🔔 Увага! ' + message + '!';
                if (isQuietHoursNow()) return;

                var soundUrl = event.status === 'yes' ? soundUrls.on : soundUrls.off;
                var shouldSpeak = (alertMode === 'speech' || alertMode === 'both') && voiceEnabled
                    && 'speechSynthesis' in window && 'SpeechSynthesisUtterance' in window;
                var shouldPlayAudio = (alertMode === 'audio' || alertMode === 'both');
                var speechStarted = false;

                function startVoiceAnnouncement() {
                    if (speechStarted || !shouldSpeak || isQuietHoursNow()) return;
                    speechStarted = true;
                    var eventTime = String(event.time.getHours()).padStart(2, '0') + ':' +
                        String(event.time.getMinutes()).padStart(2, '0');
                    var customText = event.status === 'yes' ? voiceTextOn : voiceTextOff;
                    var normalizedText = normalizeUkrainianSpeechText(customText || message, eventTime, activeGroup);

                    var remainingCopies = alertRepeat + 1;
                    function speakNextCopy() {
                        if (remainingCopies <= 0 || isQuietHoursNow()) return;
                        speakUkrainianText(normalizedText, {
                            voiceName: voiceName,
                            voiceLang: voiceLang,
                            voiceGender: voiceGender,
                            rate: voiceRate,
                            pitch: voicePitch,
                            volume: voiceVolume,
                            onEnd: function() {
                                remainingCopies--;
                                if (remainingCopies > 0 && !isQuietHoursNow()) {
                                    setTimeout(speakNextCopy, 400);
                                }
                            },
                            onUnavailable: function() {
                                remainingCopies = 0;
                                // If the visitor has no Ukrainian TTS voice in speech-only mode, play fallback sound.
                                if (alertMode === 'speech') {
                                    if (soundEl && soundUrl) {
                                        soundEl.src = soundUrl;
                                        soundEl.volume = soundVolume;
                                        soundEl.play().catch(function() { playDefaultAlertTone(event.status); });
                                    } else {
                                        playDefaultAlertTone(event.status);
                                    }
                                }
                            }
                        });
                    }
                    speakNextCopy();
                }

                if (shouldPlayAudio) {
                    if (!soundUrl) {
                        playDefaultAlertTone(event.status);
                        if (shouldSpeak) {
                            setTimeout(startVoiceAnnouncement, (alertRepeat + 1) * 650);
                        }
                    } else if (soundEl) {
                        soundEl.pause();
                        soundEl.src = soundUrl;
                        soundEl.volume = soundVolume;
                        var remainingPlays = alertRepeat + 1;
                        var safetyTimer = null;
                        function finishSoundChain() {
                            if (safetyTimer) { clearTimeout(safetyTimer); safetyTimer = null; }
                            soundEl.onended = null;
                            if (shouldSpeak) {
                                setTimeout(startVoiceAnnouncement, 250);
                            }
                        }
                        soundEl.onended = function() {
                            remainingPlays--;
                            if (remainingPlays > 0) {
                                soundEl.currentTime = 0;
                                soundEl.play().catch(finishSoundChain);
                            } else {
                                finishSoundChain();
                            }
                        };
                        soundEl.currentTime = 0;
                        if (shouldSpeak) {
                            safetyTimer = setTimeout(startVoiceAnnouncement, 8000);
                        }
                        soundEl.play().catch(finishSoundChain);
                    }
                } else if (shouldSpeak) {
                    startVoiceAnnouncement();
                }
                if (navigator.vibrate) navigator.vibrate([250, 120, 250]);

                if ('Notification' in window && Notification.permission === 'granted') {
                    registerPwaServiceWorker().then(function(registration) {
                        var title = 'UA Light Alert';
                        var body = message + ' о ' +
                            String(event.time.getHours()).padStart(2, '0') + ':00';
                        if (registration && registration.showNotification) {
                            registration.showNotification(title, {
                                body: body,
                                icon: '<?php echo esc_js(get_site_icon_url(192) ?: plugin_dir_url(__FILE__) . 'assets/icons/ua-light-alert-icon-192.png'); ?>',
                                tag: event.key,
                                renotify: false,
                                data: {url: window.location.href}
                            }).catch(function() {});
                        } else {
                            try {
                                var notification = new Notification(title, {body: body, tag: event.key});
                                notification.onclick = function() {
                                    window.focus();
                                    notification.close();
                                };
                            } catch (e) {}
                        }
                    });
                }
            }

            function refreshScheduleData() {
                if (!activeRegion || !activeGroup) {
                    return;
                }

                fetchRegionSchedule(activeRegion)
                    .then(function(data) {
                        currentData = data;
                        var groups = getLatestData(data);

                        if (groups && groups[activeGroup]) {
                            currentGroupData = groups[activeGroup];
                            renderSchedule(currentGroupData);
                        }
                    })
                    .catch(function() {});
            }

            function loadAds(region, group) {
                var body = new URLSearchParams();
                body.append('action', 'ua_get_ads');
                body.append('region', region);
                body.append('group', group);
                body.append('_ajax_nonce', ajaxNonce);

                fetch(ajaxUrl, {
                    method: 'POST',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                    body: body.toString()
                })
                .then(function(response) {
                    return response.text();
                })
                .then(function(html) {
                    if (html.indexOf('ua-ad-item') !== -1) {
                        adSlot.innerHTML = html;
                        adSlot.style.display = 'block';
                        var firstAd = adSlot.querySelector('.ua-ad-item');
                        var blockId = firstAd ? (firstAd.getAttribute('data-block-id') || '0') : '0';
                        trackAd('impression', region, group, blockId);
                    } else {
                        adSlot.innerHTML = '';
                        adSlot.style.display = 'none';
                    }
                })
                .catch(function() {
                    adSlot.innerHTML = '';
                    adSlot.style.display = 'none';
                });
            }

            if (adSlot) {
                adSlot.addEventListener('click', function(e) {
                    var link = e.target && e.target.closest ? e.target.closest('a') : null;
                    if (link) {
                        var item = e.target.closest ? e.target.closest('.ua-ad-item') : null;
                        var blockId = item ? (item.getAttribute('data-block-id') || '0') : '0';
                        trackAd('click', activeRegion || '', activeGroup || '', blockId);
                    }
                });
            }

            function trackAd(type, region, group, blockId) {
                var body = new URLSearchParams();
                body.append('action', 'ua_track_ad');
                body.append('type', type);
                body.append('region', region);
                body.append('group', group);
                body.append('block_id', blockId || '0');
                body.append('_ajax_nonce', ajaxNonce);

                fetch(ajaxUrl, {
                    method: 'POST',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                    body: body.toString()
                }).catch(function() {});
            }

            window.uaLightTrackClick = function(region, group, blockId) {
                trackAd('click', region, group, blockId || '0');
            };

            // Register the worker as soon as the schedule page loads, so the browser can
            // evaluate PWA installability before the visitor presses the web-app button.
            registerPwaServiceWorker();
            loadAds('', '');
            readSelection();
        })();
        </script>
        <?php

        return ob_get_clean();
    }

    /* ---------------------------------------------------------
     * AJAX: AD STATISTICS (via UA Project Manager)
     * ------------------------------------------------------ */

    public function track_ad_click() {
        $type = sanitize_key(wp_unslash($_POST['type'] ?? ''));
        $region = sanitize_text_field(wp_unslash($_POST['region'] ?? ''));
        $group = sanitize_text_field(wp_unslash($_POST['group'] ?? ''));
        $block_id = absint($_POST['block_id'] ?? 0);

        UA_Light_Alert_Mobile_API::track_uapm_ad_event($type, $region, $group, $block_id);
        wp_die();
    }
}

/* -------------------------------------------------------------
 * AJAX: GET ADVERTISEMENTS (via UA Project Manager)
 * ---------------------------------------------------------- */

function ua_light_get_ads() {
    $items = UA_Light_Alert_Mobile_API::get_uapm_ad_items();
    $output = '';

    foreach ($items as $ad) {
        if (empty($ad['html'])) {
            continue;
        }
        $block_id = absint($ad['block_id'] ?? 0);
        $output .= '<div class="ua-ad-item" data-block-id="' . esc_attr((string) $block_id) . '" style="border:1px solid #ddd;padding:10px;margin-bottom:10px;">';
        $output .= $ad['html'];
        $output .= '</div>';
    }

    echo $output;
    wp_die();
}


/**
 * GitHub Releases updater.
 *
 * A public GitHub release is the source of truth. The installed plugin checks
 * the latest release and lets WordPress install its tag archive from Plugins.
 */
final class UA_Light_Alert_GitHub_Updater {
    const REPOSITORY = 'portallcomua/UA-Light-Alert';
    const SLUG = 'ua-light-alert';
    const CACHE_KEY = 'ua_light_alert_github_release_v2';
    const CACHE_FALLBACK_KEY = 'ua_light_alert_github_release_fallback_v2';
    const LAST_CHECK_KEY = 'ua_light_alert_github_last_check_v2';
    const CACHE_TTL = 300;
    const FALLBACK_TTL = 43200;

    private $plugin_file;

    public function __construct() {
        $this->plugin_file = plugin_basename(__FILE__);

        // Required for plugins that declare a custom Update URI (WordPress 5.8+).
        add_filter('update_plugins_github.com', [$this, 'filter_github_update'], 10, 4);

        // Compatibility path for WordPress update transients.
        add_filter('pre_set_site_transient_update_plugins', [$this, 'filter_update_transient']);
        add_filter('site_transient_update_plugins', [$this, 'filter_site_update_transient']);

        add_filter('plugins_api', [$this, 'plugin_information'], 20, 3);
        add_filter('upgrader_source_selection', [$this, 'normalize_package_directory'], 10, 4);
        add_filter('http_request_args', [$this, 'filter_github_http_args'], 10, 2);
        add_action('upgrader_process_complete', [$this, 'clear_update_cache_after_upgrade'], 10, 2);

        // Refresh GitHub release info cleanly when admin opens Plugins or runs force-check.
        add_action('load-plugins.php', [$this, 'refresh_update_check']);
        add_action('load-update-core.php', [$this, 'refresh_update_check_on_force']);
    }

    public function filter_github_http_args($args, $url) {
        $host = wp_parse_url($url, PHP_URL_HOST);
        if (is_string($host) && (
            $host === 'github.com'
            || $host === 'api.github.com'
            || substr($host, -22) === '.githubusercontent.com'
        )) {
            if (empty($args['headers']) || !is_array($args['headers'])) {
                $args['headers'] = [];
            }
            if (empty($args['headers']['User-Agent'])) {
                $args['headers']['User-Agent'] = 'UA-Light-Alert-WordPress-Updater/' . UA_Light_Alert::get_plugin_version();
            }
            if (empty($args['timeout']) || (int) $args['timeout'] < 30) {
                $args['timeout'] = 30;
            }
        }
        return $args;
    }

    public function refresh_update_check_on_force() {
        if (!empty($_GET['force-check'])) {
            $this->refresh_update_check(true);
        }
    }

    public function refresh_update_check($force_bypass_cooldown = false) {
        if (!current_user_can('update_plugins')) {
            return;
        }

        // Do not wipe cache during an inline update request or within 60s cooldown unless force-check=1.
        $is_force = $force_bypass_cooldown || !empty($_GET['force-check']);
        $last_check = (int) get_transient(self::LAST_CHECK_KEY);
        if (!$is_force && $last_check > 0 && (time() - $last_check) < 60) {
            return;
        }

        if (!function_exists('wp_update_plugins')) {
            require_once ABSPATH . 'wp-includes/update.php';
        }

        set_transient(self::LAST_CHECK_KEY, time(), 60);
        delete_transient(self::CACHE_KEY);

        $stored = get_site_option('_site_transient_update_plugins');
        if (is_object($stored)) {
            $stored->last_checked = 0;
            update_site_option('_site_transient_update_plugins', $stored);
        }

        wp_update_plugins();
    }

    public function clear_update_cache_after_upgrade($upgrader, $hook_extra) {
        $type = isset($hook_extra['type']) ? $hook_extra['type'] : '';
        if ('plugin' !== $type) {
            return;
        }

        $matches = false;
        if (!empty($hook_extra['plugin']) && $hook_extra['plugin'] === $this->plugin_file) {
            $matches = true;
        } elseif (!empty($hook_extra['plugins']) && is_array($hook_extra['plugins']) && in_array($this->plugin_file, $hook_extra['plugins'], true)) {
            $matches = true;
        }

        if ($matches) {
            delete_transient(self::CACHE_KEY);
            delete_transient(self::CACHE_FALLBACK_KEY);
            delete_transient(self::LAST_CHECK_KEY);
            delete_site_transient('update_plugins');
        }
    }

    private function get_release($force = false) {
        if (!$force) {
            $cached = get_transient(self::CACHE_KEY);
            if (is_array($cached) && !empty($cached['tag_name'])) {
                return $cached;
            }
        }

        $response = wp_remote_get(
            'https://api.github.com/repos/' . self::REPOSITORY . '/releases/latest',
            [
                'timeout' => 15,
                'headers' => [
                    'Accept' => 'application/vnd.github+json',
                    'User-Agent' => 'UA-Light-Alert-WordPress-Updater/' . UA_Light_Alert::get_plugin_version(),
                    'X-GitHub-Api-Version' => '2022-11-28',
                ],
            ]
        );

        if (is_wp_error($response) || 200 !== (int) wp_remote_retrieve_response_code($response)) {
            $fallback = get_transient(self::CACHE_FALLBACK_KEY);
            if (is_array($fallback) && !empty($fallback['tag_name'])) {
                set_transient(self::CACHE_KEY, $fallback, 120);
                return $fallback;
            }
            return false;
        }

        $release = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($release) || empty($release['tag_name']) || !empty($release['draft']) || !empty($release['prerelease'])) {
            return false;
        }

        set_transient(self::CACHE_KEY, $release, self::CACHE_TTL);
        set_transient(self::CACHE_FALLBACK_KEY, $release, self::FALLBACK_TTL);
        return $release;
    }

    private function get_release_package($release, $version) {
        $exact_asset_name = self::SLUG . '-' . $version . '.zip';
        if (!empty($release['assets']) && is_array($release['assets'])) {
            foreach ($release['assets'] as $asset) {
                if (!empty($asset['name']) && $asset['name'] === $exact_asset_name && !empty($asset['browser_download_url'])) {
                    return esc_url_raw($asset['browser_download_url']);
                }
            }
            foreach ($release['assets'] as $asset) {
                if (!empty($asset['name'])
                    && preg_match('/^' . preg_quote(self::SLUG, '/') . '-.*\.zip$/i', $asset['name'])
                    && !empty($asset['browser_download_url'])) {
                    return esc_url_raw($asset['browser_download_url']);
                }
            }
        }
        return !empty($release['zipball_url'])
            ? esc_url_raw($release['zipball_url'])
            : 'https://github.com/' . self::REPOSITORY . '/archive/refs/tags/' . rawurlencode($release['tag_name']) . '.zip';
    }

    private function get_installed_version() {
        if (!function_exists('get_file_data')) {
            require_once ABSPATH . 'wp-includes/functions.php';
        }
        $plugin_data = get_file_data(__FILE__, ['Version' => 'Version']);
        return isset($plugin_data['Version']) && $plugin_data['Version'] !== '' ? $plugin_data['Version'] : '0';
    }

    private function get_update_object() {
        $release = $this->get_release();
        if (!$release) {
            return false;
        }

        $version = ltrim((string) $release['tag_name'], "vV");
        $installed_version = $this->get_installed_version();

        if (!preg_match('/^\d+(?:\.\d+){1,3}(?:[-+][A-Za-z0-9.-]+)?$/', $version)
            || !version_compare($version, $installed_version, '>')) {
            return false;
        }

        $package = $this->get_release_package($release, $version);

        return (object) [
            'id' => 'https://github.com/' . self::REPOSITORY,
            'slug' => self::SLUG,
            'plugin' => $this->plugin_file,
            'version' => $version,
            'new_version' => $version,
            'url' => 'https://github.com/' . self::REPOSITORY,
            'package' => $package,
            'tested' => get_bloginfo('version'),
            'requires' => '5.8',
            'requires_php' => '7.4',
            'icons' => [],
            'banners' => [],
            'banners_rtl' => [],
            'upgrade_notice' => !empty($release['body']) ? wp_strip_all_tags($release['body']) : '',
        ];
    }

    public function filter_github_update($update, $plugin_data = null, $plugin_file = null, $locales = null) {
        if ($plugin_file && $plugin_file !== $this->plugin_file) {
            return $update;
        }
        $candidate = $this->get_update_object();
        return $candidate ? $candidate : $update;
    }

    public function filter_update_transient($transient) {
        return $this->inject_update_transient($transient);
    }

    public function filter_site_update_transient($transient) {
        return $this->inject_update_transient($transient);
    }

    private function inject_update_transient($transient) {
        if (!is_object($transient)) {
            return $transient;
        }

        $candidate = $this->get_update_object();
        if (!$candidate) {
            return $transient;
        }

        if (!isset($transient->response) || !is_array($transient->response)) {
            $transient->response = [];
        }
        $transient->response[$this->plugin_file] = $candidate;

        if (isset($transient->no_update) && is_array($transient->no_update)) {
            unset($transient->no_update[$this->plugin_file]);
        }

        return $transient;
    }

    /**
     * Normalize the extracted package root directory to the installed plugin
     * folder and always return a trailing slash (required by WP_Upgrader).
     */
    public function normalize_package_directory($source, $remote_source, $upgrader, $hook_extra) {
        if (is_wp_error($source)) {
            return $source;
        }

        $is_target_plugin = false;
        if (!empty($hook_extra['plugin']) && $hook_extra['plugin'] === $this->plugin_file) {
            $is_target_plugin = true;
        } elseif (!empty($hook_extra['plugins']) && is_array($hook_extra['plugins']) && in_array($this->plugin_file, $hook_extra['plugins'], true)) {
            $is_target_plugin = true;
        }

        if (!$is_target_plugin) {
            return $source;
        }

        global $wp_filesystem;

        $expected_dir = dirname($this->plugin_file);
        if ('.' === $expected_dir || '' === $expected_dir) {
            $expected_dir = self::SLUG;
        }

        $source_clean = untrailingslashit($source);

        // Unwrap nested directory if archive extracted an extra outer wrapper folder.
        if (!file_exists($source_clean . '/ua-light-alert.php')
            && file_exists($source_clean . '/' . $expected_dir . '/ua-light-alert.php')) {
            $source_clean = $source_clean . '/' . $expected_dir;
        }

        $parent = dirname($source_clean);
        $target = trailingslashit($parent) . $expected_dir;

        if (basename($source_clean) === $expected_dir && $source_clean === $target) {
            return trailingslashit($source_clean);
        }

        if (is_dir($target)) {
            if ($wp_filesystem && method_exists($wp_filesystem, 'delete')) {
                $wp_filesystem->delete(trailingslashit($target), true);
            }
            if (is_dir($target)) {
                return new WP_Error(
                    'ua_light_alert_update_directory_conflict',
                    'Не вдалося оновити UA Light Alert: у тимчасовому каталозі вже існує папка призначення.'
                );
            }
        }

        $moved = false;
        if ($wp_filesystem && method_exists($wp_filesystem, 'move')) {
            $moved = $wp_filesystem->move($source_clean, $target, true);
        }
        if (!$moved) {
            $moved = @rename($source_clean, $target);
        }

        if (!$moved) {
            return new WP_Error(
                'ua_light_alert_update_directory_rename_failed',
                'Не вдалося підготувати архів UA Light Alert для оновлення.'
            );
        }

        return trailingslashit($target);
    }

    public function plugin_information($result, $action, $args) {
        if ('plugin_information' !== $action || empty($args->slug) || self::SLUG !== $args->slug) {
            return $result;
        }

        $release = $this->get_release();
        if (!$release) {
            return $result;
        }

        $version = ltrim((string) $release['tag_name'], "vV");
        $download = $this->get_release_package($release, $version);

        return (object) [
            'name' => 'UA Light Alert',
            'slug' => self::SLUG,
            'version' => $version,
            'author' => '<a href="https://uaserver.pp.ua/">UAServer</a>',
            'homepage' => 'https://uaserver.pp.ua/svitlo/',
            'download_link' => $download,
            'trunk' => $download,
            'requires' => '5.8',
            'requires_php' => '7.4',
            'sections' => [
                'description' => 'Графіки відключень та звукові сповіщення про зміни електропостачання (реклама і монетизація через UA Project Manager).',
                'changelog' => !empty($release['body']) ? nl2br(esc_html($release['body'])) : 'Інформація про зміни доступна в GitHub Releases.',
            ],
        ];
    }
}

new UA_Light_Alert();
new UA_Light_Alert_GitHub_Updater();
new UA_Light_Alert_Push();
new UA_Light_Alert_Mobile_API();
register_activation_hook(__FILE__, ['UA_Light_Alert_Push', 'activate']);
register_deactivation_hook(__FILE__, ['UA_Light_Alert_Push', 'deactivate']);

