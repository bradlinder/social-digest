<?php
/**
 * Standalone PHP Regression Test Suite for Social Digest.
 *
 * Run locally, in Antigravity, or in CI with:
 *   php tests/run-tests.php
 *
 * Zero external dependencies — provides minimal WordPress function shims
 * to exercise core parsing, hashtag formatting, URL stripping, and excerpt logic.
 */

if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/../');
}

// ==========================================
// MINIMAL WORDPRESS SHIMS
// ==========================================
$GLOBALS['__sd_test_options'] = [];
$GLOBALS['__sd_test_transients'] = [];

if (!function_exists('get_option')) {
    function get_option($key, $default = false) {
        return array_key_exists($key, $GLOBALS['__sd_test_options']) ? $GLOBALS['__sd_test_options'][$key] : $default;
    }
}
if (!function_exists('get_transient')) {
    function get_transient($key) {
        return array_key_exists($key, $GLOBALS['__sd_test_transients']) ? $GLOBALS['__sd_test_transients'][$key] : false;
    }
}
if (!function_exists('set_transient')) {
    function set_transient($key, $value, $expiration = 0) {
        $GLOBALS['__sd_test_transients'][$key] = $value;
        return true;
    }
}
if (!function_exists('get_terms')) {
    function get_terms($args = []) {
        return [];
    }
}
if (!function_exists('is_wp_error')) {
    function is_wp_error($thing) {
        return false;
    }
}
if (!function_exists('wp_strip_all_tags')) {
    function wp_strip_all_tags($text, $remove_breaks = false) {
        $text = preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', (string)$text);
        $text = strip_tags($text);
        if ($remove_breaks) {
            $text = preg_replace('/[\r\n\t ]+/', ' ', $text);
        }
        return trim($text);
    }
}
if (!function_exists('esc_html')) {
    function esc_html($text) {
        return htmlspecialchars((string)$text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
if (!function_exists('esc_url')) {
    function esc_url($url) {
        return filter_var((string)$url, FILTER_SANITIZE_URL) ?: '';
    }
}
if (!function_exists('wp_kses_post')) {
    function wp_kses_post($data) {
        return (string)$data;
    }
}
if (!function_exists('wp_parse_url')) {
    function wp_parse_url($url, $component = -1) {
        return parse_url($url, $component);
    }
}
if (!function_exists('home_url')) {
    function home_url($path = '') {
        return 'https://liliputing.com' . $path;
    }
}
if (!function_exists('site_url')) {
    function site_url($path = '') {
        return 'https://liliputing.com' . $path;
    }
}
if (!function_exists('sanitize_text_field')) {
    function sanitize_text_field($str) {
        return trim(preg_replace('/[\r\n\t ]+/', ' ', strip_tags((string)$str)));
    }
}

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/tags.php';

// ==========================================
// TEST RUNNER
// ==========================================
$passed = 0;
$failed = 0;

function sd_assert_eq($label, $actual, $expected) {
    global $passed, $failed;
    if ($actual === $expected) {
        $passed++;
    } else {
        $failed++;
        fwrite(STDERR, "  [FAIL] {$label}\n    Expected: " . var_export($expected, true) . "\n    Actual:   " . var_export($actual, true) . "\n");
    }
}

// ==========================================
// 1. HASHTAG PARSING: REAL FOSSTODON EXAMPLES
// ==========================================
$real_hashtag_cases = [
    // Acronyms & brand casing
    'MNT_Vector_Modular_Tablet'                         => 'MNT Vector Modular Tablet',
    'GPD_Win_Mini_Ultra'                                => 'GPD Win Mini Ultra',
    'GPDWinMiniUltra'                                   => 'GPD Win Mini Ultra',
    'A_USB_DAC_That_Is_Also_A_Gamepad'                  => 'A USB DAC That Is Also a Gamepad',
    'Purism_Is_Crowdfunding_A_RISC__V_Smartphone'       => 'Purism Is Crowdfunding a RISC-V Smartphone',
    'BeelinkME_Pro_Modular_NAS'                         => 'Beelink ME Pro Modular NAS',
    'ThisNAS_ReadsFloppyDisks'                          => 'This NAS Reads Floppy Disks',
    'ODROID__R1'                                        => 'ODROID-R1',
    'NVIDIA_Shield'                                     => 'NVIDIA Shield',
    'HP_Touchpad'                                       => 'HP Touchpad',
    'AOOSTAR_MACO_470'                                  => 'AOOSTAR MACO 470',
    'MSI_Cubi_WCG'                                      => 'MSI Cubi WCG',
    'GigabyteBRIX'                                      => 'Gigabyte BRIX',

    // Model numbers, units & version codes
    'XteinkX4Ultra'                                     => 'Xteink X4 Ultra',
    'Xteink_X6'                                         => 'Xteink X6',
    'PurismLibrem5v2'                                   => 'Purism Librem 5v2',
    'IntelArcG3Play'                                    => 'Intel Arc G3 Play',
    'LenovoLegionGo2'                                   => 'Lenovo Legion Go 2',
    'ShuttleNW10U'                                      => 'Shuttle NW10U',
    'BananaPi_BPI__M2C'                                 => 'Banana Pi BPI-M2C',
    'LinuxLaptopWithRyenAI_9_HX470'                     => 'Linux Laptop with Ryen AI 9 HX470',
    'E_InkSpectra6'                                     => 'E Ink Spectra 6',
    '8GBRAM'                                            => '8GB RAM',
    '1TBSSD'                                            => '1TB SSD',
    '4KOLED'                                            => '4K OLED',
    'Samsung4KTV'                                       => 'Samsung 4K TV',
    'Android17QPR2'                                     => 'Android 17 QPR2',
    'Windows11PC'                                       => 'Windows 11 PC',
    'Wi__Fi7'                                           => 'Wi-Fi 7',

    // Plural acronyms & compound OS / tech names
    'NVIDIA_RTX_Spark_Mini_PCs'                         => 'NVIDIA RTX Spark Mini PCs',
    'HandheldGamingPCs'                                 => 'Handheld Gaming PCs',
    'ReactOS'                                           => 'ReactOS',
    'PistonV_Mini_Gaming_PC_with_SteamOS'               => 'Piston V Mini Gaming PC with SteamOS',
    'HandheldGamingSteamOS'                             => 'Handheld Gaming SteamOS',
    'RaspberryPiOS'                                     => 'Raspberry Pi OS',
    'LineageOS22'                                       => 'LineageOS 22',
    'SteamOS3'                                          => 'SteamOS 3',
    'iOS19'                                             => 'iOS 19',
    'macOS15'                                           => 'macOS 15',
    'webOS'                                             => 'webOS',
    'iPhone16'                                          => 'iPhone 16',
    'eReader'                                           => 'eReader',

    // Headline minor words & intentional lowercase
    'LinuxAppsOnGooglebooks'                            => 'Linux Apps on Googlebooks',
    'Amazon_Discontinues_Appstore_for_Old_Fire_Tablets' => 'Amazon Discontinues Appstore for Old Fire Tablets',
    'A_Credit_Card__Sized_PC_With_A_Wildcat_Lake_processor' => 'A Credit Card-Sized PC with a Wildcat Lake processor',
    'ShuttleXPC_nano'                                   => 'Shuttle XPC nano',
    'AlpineLinuxForTheKindlePaperwhite'                 => 'Alpine Linux for the Kindle Paperwhite',
    'AnAppStoreForTheMinimalistLightPhone'              => 'An App Store for the Minimalist Light Phone',
    'KodakSlideTagDigitalPhotoFrameOnA_Keychain'        => 'Kodak Slide Tag Digital Photo Frame on a Keychain',
    'AmoebaOneDumbphoneOnAKeychain'                     => 'Amoeba One Dumbphone on a Keychain',
    'A_Desktop_OS_For_Microcontrollers'                 => 'A Desktop OS for Microcontrollers',
    'An_Ultra__ThinPantherLakePC'                       => 'An Ultra-Thin Panther Lake PC',
    'RaspberryPiModelA'                                 => 'Raspberry Pi Model A',

    // All-lowercase fallbacks
    'crowdfunding'                                      => 'Crowdfunding',
    'sbc'                                               => 'SBC',
    'nas'                                               => 'NAS',
];

foreach ($real_hashtag_cases as $raw => $expected) {
    sd_assert_eq(
        "tag #{$raw}",
        \SocialDigest\social_split_camelcase_tag($raw, ''),
        $expected
    );
}

// ==========================================
// 2. CUSTOM OVERRIDES, BOUNDARY SAFETY & WILDCARDS
// ==========================================
$sample_overrides = implode("\n", [
    'Apple*',
    'Apple TV',
    '4K',
    'TV',
    'Mini',
    'ME',
    'AI',
    'OS',
    'USB',
    'Linux',
    'MacBook',
    'System76',
    'InkLeaf',
    'E Ink',
    'MINISFORUM*',
    'GEEKOM*',
    'SnapdragonX*=Snapdragon X',
    'FDroid=F-Droid',
]);

$override_cases = [
    'FDroid'                        => 'F-Droid',
    'AppleTV4K'                     => 'Apple TV 4K',
    'Samsung4KTV'                   => 'Samsung 4K TV',
    'MinimalistLightPhone'          => 'Minimalist Light Phone',
    'GamerCard'                     => 'Gamer Card',
    'SailfishOS'                    => 'SailfishOS',
    'Next__genMacBookNeo'           => 'Next-gen MacBook Neo',
    'System76MeerkatMiniPC'         => 'System76 Meerkat Mini PC',
    'InkLeafDualScreenE_InkTablet'  => 'InkLeaf Dual Screen E Ink Tablet',
    'BeelinkME_Pro_Modular_NAS'     => 'Beelink ME Pro Modular NAS',
    'MINISFORUM_UM790Pro'           => 'MINISFORUM UM790 Pro',
    'GEEKOMA8'                      => 'GEEKOM A8',
    'SnapdragonX2Elite'             => 'Snapdragon X 2 Elite',
    'usb__c'                        => 'USB-C',
    'non__linux'                    => 'Non-Linux',
];

foreach ($override_cases as $raw => $expected) {
    sd_assert_eq(
        "override #{$raw}",
        \SocialDigest\social_split_camelcase_tag($raw, $sample_overrides),
        $expected
    );
}

// ==========================================
// 3. HEADLINE LIST FORMATTING (MID-HEADLINE ARTICLES)
// ==========================================
sd_assert_eq(
    'headline oxford list lowercases mid-list An/A',
    \SocialDigest\social_rank_and_format_title_tags(
        [['BeelinkME_Pro_Modular_NAS'], ['AlpineLinuxForTheKindlePaperwhite'], ['An_Ultra__ThinPantherLakePC']],
        '',
        'none',
        'oxford',
        3,
        'first',
        ''
    ),
    'Beelink ME Pro Modular NAS, Alpine Linux for the Kindle Paperwhite, and an Ultra-Thin Panther Lake PC'
);

sd_assert_eq(
    'headline pipe list preserves leading A',
    \SocialDigest\social_rank_and_format_title_tags(
        [['ReactOS'], ['A_Desktop_OS_For_Microcontrollers']],
        '',
        'none',
        'pipe',
        3,
        'first',
        ''
    ),
    'ReactOS | A Desktop OS for Microcontrollers'
);

// ==========================================
// 4. HELPER & EXCERPT REGRESSION CHECKS
// ==========================================
sd_assert_eq(
    'social_strip_all_urls preserves ASP.NET and Paint.NET while stripping domains',
    trim(preg_replace('/\s+/', ' ', \SocialDigest\social_strip_all_urls('Updated ASP.NET and Paint.NET news via liliputing.com today.'))),
    'Updated ASP.NET and Paint.NET news via today.'
);

sd_assert_eq(
    'social_extract_first_line_or_sentence respects abbreviations and sentence case',
    \SocialDigest\social_extract_first_line_or_sentence('The Micro Journal Rev.2.1.mini is e.g. a compact cyberdeck. Second sentence here.'),
    'The Micro Journal Rev.2.1.mini is e.g. a compact cyberdeck.'
);

$excerpt_candidates = [
    ['full_text' => 'Regular story one. More details here.', 'pinned' => false, 'excluded' => false],
    ['full_text' => 'Pinned lead story. Extra context here.', 'pinned' => true, 'excluded' => false],
    ['full_text' => 'Regular story two. Even more details.', 'pinned' => false, 'excluded' => false],
];

sd_assert_eq(
    'social_build_first_lines_excerpt prioritizes pinned lead + plural remaining',
    \SocialDigest\social_build_first_lines_excerpt($excerpt_candidates, ' // ', 1, false, true, '', ''),
    'Pinned lead story [plus 2 more news items in this roundup]'
);

sd_assert_eq(
    'social_build_first_lines_excerpt uses singular when 1 remains',
    \SocialDigest\social_build_first_lines_excerpt(array_slice($excerpt_candidates, 0, 2), ' // ', 1, false, true, '', ''),
    'Pinned lead story [plus 1 more news item in this roundup]'
);

sd_assert_eq(
    'social_build_first_lines_excerpt omits teaser when 0 remain',
    \SocialDigest\social_build_first_lines_excerpt([$excerpt_candidates[1]], ' // ', 1, false, true, '', ''),
    'Pinned lead story'
);

// ==========================================
// SUMMARY
// ==========================================
$total = $passed + $failed;
if ($failed > 0) {
    fwrite(STDERR, "  [FAIL] PHP regression suite: {$failed}/{$total} failed.\n");
    exit(1);
}

echo "  [PASS] PHP regression suite: {$passed}/{$total} assertions passed.\n";
exit(0);
