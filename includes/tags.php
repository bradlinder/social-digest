<?php
namespace SocialDigest;

if (!defined('ABSPATH')) exit;

// ==========================================
// HASHTAGS, TAXONOMY & TITLE OVERRIDES
// ==========================================

/**
 * Retrieves cached post tag usage counts using a 5-minute transient.
 * Reduces SQL taxonomy lookup overhead during batch candidate processing and manual workbench tests.
 *
 * @return array Associative array of lowercase tag name => post count.
 */
function social_get_cached_tag_weights() {
    $cache_key = 'social_digest_tag_weights';
    $cached = get_transient($cache_key);
    if ($cached !== false && is_array($cached)) {
        return $cached;
    }

    $terms = get_terms([
        'taxonomy'   => 'post_tag',
        'hide_empty' => false,
        'number'     => 500,
        'orderby'    => 'count',
        'order'      => 'DESC',
    ]);

    $weights = [];
    if (!is_wp_error($terms) && is_array($terms)) {
        foreach ($terms as $term) {
            $weights[mb_strtolower($term->name)] = (int)$term->count;
        }
    }

    set_transient($cache_key, $weights, 300); // 5-minute transient
    return $weights;
}

/**
 * Normalizes line endings in tag override strings and repairs escaped newlines.
 *
 * @param string $str Raw tag overrides string.
 * @return string Cleaned string with standard \n line breaks.
 */
function social_normalize_overrides_newlines($str) {
    if (!is_string($str) || $str === '') return '';
    
    // Handle escaped literal newline text (\r\n or \n)
    $str = str_replace(['\\r\\n', '\\n', '\\r'], "\n", $str);
    
    // Convert standard Windows and Mac line breaks
    $str = str_replace(["\r\n", "\r"], "\n", $str);
    
    return $str;
}

/**
 * Deduplicates custom tag title override rules case-sensitively,
 * preserving comments and clean one-rule-per-line formatting.
 *
 * @param string $str Raw custom overrides string.
 * @return string Deduplicated overrides string.
 */
function social_dedupe_override_rules($str) {
    $str = social_normalize_overrides_newlines($str);
    if (empty($str) || trim((string)$str) === '') {
        return '';
    }

    $lines = preg_split('/[\r\n]+/', trim((string)$str));
    $clean_lines = [];
    $seen_keys = [];

    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '') continue;
        if (strpos($trimmed, '#') === 0) {
            $clean_lines[] = $trimmed;
            continue;
        }

        $key = str_replace([' ', '_', '-'], '', $trimmed);
        if (strpos($trimmed, '=') !== false) {
            list($k) = explode('=', $trimmed, 2);
            $key = str_replace([' ', '_', '-'], '', ltrim(trim($k), '#'));
        }

        $key_norm = mb_strtolower($key);
        if (!isset($seen_keys[$key_norm])) {
            $seen_keys[$key_norm] = count($clean_lines);
            $clean_lines[] = $trimmed;
        } elseif (strpos($trimmed, '=') !== false && strpos($clean_lines[$seen_keys[$key_norm]], '=') === false) {
            $clean_lines[$seen_keys[$key_norm]] = $trimmed;
        }
    }

    return implode("\n", $clean_lines);
}

/**
 * Deduplicate a list of tags case-insensitively, strictly preferring versions
 * with CamelCase/uppercase casing over all-lowercase duplicates.
 */
function social_dedupe_cased_tags($tags) {
    if (!is_array($tags)) {
        return [];
    }
    $map = [];
    foreach ($tags as $tag) {
        $tag = trim(ltrim((string)$tag, '#'));
        if ($tag === '') continue;
        $key = mb_strtolower($tag);
        if (!isset($map[$key])) {
            $map[$key] = $tag;
        } else {
            // Count uppercase characters to prefer CamelCase over lowercase
            $existing_caps = preg_match_all('/[A-Z]/u', $map[$key]);
            $new_caps      = preg_match_all('/[A-Z]/u', $tag);
            if ($new_caps > $existing_caps) {
                $map[$key] = $tag;
            }
        }
    }
    return array_values($map);
}

/**
 * Checks whether a candidate glossary match at [$pos, $end) sits on valid word/CamelCase boundaries.
 */
function social_is_valid_glossary_boundary($haystack, $pos, $len, $is_all_lower, $rule_key) {
    $total_len = mb_strlen($haystack, 'UTF-8');
    $end = $pos + $len;
    $has_digit = (preg_match('/[0-9]/', $rule_key) === 1);

    $before = ($pos > 0) ? mb_substr($haystack, $pos - 1, 1, 'UTF-8') : '';
    $first  = mb_substr($haystack, $pos, 1, 'UTF-8');
    $last   = mb_substr($haystack, $end - 1, 1, 'UTF-8');
    $after  = ($end < $total_len) ? mb_substr($haystack, $end, 1, 'UTF-8') : '';
    $after2 = ($end + 1 < $total_len) ? mb_substr($haystack, $end + 1, 1, 'UTF-8') : '';

    // Do not let a standalone "OS" glossary entry split compound OS product names (ReactOS, SteamOS, SailfishOS, macOS, webOS, iOS)
    if ($rule_key === 'os' && $pos > 0 && preg_match('/^\p{Ll}$/u', $before)) {
        $prefix_word = '';
        if (preg_match('/([A-Za-z]+)$/u', mb_substr($haystack, 0, $pos, 'UTF-8'), $pm)) {
            $prefix_word = $pm[1];
        }
        if (
            in_array($prefix_word, ['i', 'mac', 'web', 'tv', 'watch', 'iPad', 'vision'], true) ||
            preg_match('/^[A-Z][a-z]{2,}$/', $prefix_word)
        ) {
            return false;
        }
    }

    // Start boundary
    $start_ok = false;
    if ($pos === 0 || preg_match('/^[\s\-_\x01\x02]$/u', $before)) {
        $start_ok = true;
    } elseif (preg_match('/^\p{Ll}$/u', $before) && preg_match('/^[\p{Lu}0-9]$/u', $first)) {
        $start_ok = true;
    } elseif (preg_match('/^[0-9]$/', $before) && preg_match('/^\p{L}$/u', $first)) {
        $start_ok = true;
    } elseif (preg_match('/^\p{Lu}$/u', $before) && preg_match('/^[0-9]$/', $first)) {
        $start_ok = true;
    } elseif ($is_all_lower && ($len >= 4 || $has_digit) && ($end === $total_len || preg_match('/^[\s\-_\x01\x02]$/u', $after))) {
        $start_ok = true;
    }

    if (!$start_ok) {
        return false;
    }

    // End boundary
    $end_ok = false;
    if ($end === $total_len || preg_match('/^[\s\-_\x01\x02]$/u', $after)) {
        $end_ok = true;
    } elseif (preg_match('/^\p{Lu}$/u', $after) && (
        preg_match('/^[\p{Ll}0-9]$/u', $last) ||
        ($after2 !== '' && preg_match('/^\p{Ll}$/u', $after2)) ||
        preg_match('/^[0-9]/', $first)
    )) {
        $end_ok = true;
    } elseif (preg_match('/^[0-9]$/', $after) && preg_match('/^\p{L}$/u', $last)) {
        $end_ok = true;
    } elseif (preg_match('/^\p{L}$/u', $after) && preg_match('/^[0-9]$/', $last)) {
        $end_ok = true;
    } elseif ($is_all_lower && ($len >= 4 || $has_digit) && ($pos === 0 || preg_match('/^[\s\-_\x01\x02]$/u', $before))) {
        $end_ok = true;
    }

    return $end_ok;
}

/**
 * Applies universal CamelCase, acronym, plural-acronym, OS-name, and smart model-number splitting.
 */
function social_universal_split_tag_text($t) {
    $protected_map = [];
    $prot_idx = 0;

    $protect_match = function($text_to_protect, $add_leading_space, $add_trailing_space) use (&$protected_map, &$prot_idx) {
        $key = "\x03<" . $prot_idx . ">\x04";
        $prot_idx++;
        $protected_map[$key] = $text_to_protect;
        return ($add_leading_space ? ' ' : '') . $key . ($add_trailing_space ? ' ' : '');
    };

    // Protect lowercase-prefix OS names (iOS, macOS, webOS, tvOS, watchOS, iPadOS, visionOS) including before digits (iOS19, macOS15)
    $t = preg_replace_callback('/(?<![A-Za-z])((?:i|mac|web|tv|watch|iPad|vision)OS)(?=$|[\s\-_\x01-\x04]|[A-Z][a-z]|[0-9])/', function($m) use ($protect_match) {
        return $protect_match($m[1], false, false);
    }, $t);

    // Protect TitleCase word (3+ letters) + OS (ReactOS, SteamOS, LineageOS, PureOS, ChromeOS, SylphideOS) including before digits (SteamOS3, LineageOS22)
    // Leaves 2-letter prefixes like PiOS (RaspberryPiOS) free to split into "Pi OS"
    $t = preg_replace_callback('/([a-z0-9]?)(?<![A-Z])([A-Z][a-z]{2,}OS)(?=$|[\s\-_\x01-\x04]|[A-Z][a-z]|[0-9])/', function($m) use ($protect_match) {
        $lead = $m[1] !== '';
        return $m[1] . $protect_match($m[2], $lead, false);
    }, $t);

    // Protect lowercase-prefix e/i tech product words (eReader, ePaper, iPhone, iPad, iPod) including before digits (iPhone16, iPad10)
    $t = preg_replace_callback('/(?<![A-Za-z])(eReaders?|ePaper|iPhones?|iPads?|iPods?)(?=$|[\s\-_\x01-\x04]|[A-Z][a-z]|[0-9])/', function($m) use ($protect_match) {
        return $protect_match($m[1], false, false);
    }, $t);

    // Protect plural acronyms (PCs, GPUs, CPUs, SBCs, ROMs, LEDs, APIs, OSes, NASes)
    $t = preg_replace_callback('/([a-z0-9]?)(?<![A-Z])([A-Z]{2,}s|(?:OS|NAS|BIOS|GPS|SMS)es)(?=$|[\s\-_\x01-\x04]|[A-Z][a-z]|[0-9])/', function($m) use ($protect_match) {
        $lead = $m[1] !== '';
        return $m[1] . $protect_match($m[2], $lead, false);
    }, $t);

    // 1. Universal CamelCase transitions:
    // a) lowercase letter followed by uppercase letter (e.g. "AcerLaptop" -> "Acer Laptop")
    $t = preg_replace('/([a-z])([A-Z])/u', '$1 $2', $t);
    // b) digit followed by TitleCase word (e.g. "X4Ultra" -> "X4 Ultra", "G3Play" -> "G3 Play")
    $t = preg_replace('/([0-9])([A-Z][a-z])/u', '$1 $2', $t);
    // c) numeric unit or resolution suffix followed by another word/acronym (e.g. "8GBRAM" -> "8GB RAM", "1TBSSD" -> "1TB SSD", "4KOLED" -> "4K OLED", "Samsung4KTV" -> "Samsung4K TV")
    $t = preg_replace('/([0-9]+(?:GB|TB|MB|KB|PB|HZ|MHZ|GHZ|MP|PX|FPS|WH|MAH|K))([A-Z][A-Za-z])/u', '$1 $2', $t);
    // d) digit followed by 2+ uppercase acronym (with optional trailing digits) that is NOT a storage/frequency unit (e.g. "Android17QPR2" -> "Android17 QPR2", "Windows11PC" -> "Windows11 PC")
    $t = preg_replace('/([0-9])(?!(?:GB|TB|MB|KB|PB|HZ|MHZ|GHZ|MP|PX|FPS|WH|MAH)\b)([A-Z]{2,}[0-9]*)(?=$|[\s\-_\x01-\x04])/u', '$1 $2', $t);
    // e) acronym followed by TitleCase word (e.g. "USBCables" -> "USB Cables", "QPRBeta" -> "QPR Beta")
    $t = preg_replace('/([A-Z]{2,})([A-Z][a-z])/u', '$1 $2', $t);
    // f) single uppercase letter prefix before TitleCase word (e.g. "GSuite" -> "G Suite", "AKeychain" -> "A Keychain", "XScreen" -> "X Screen")
    $t = preg_replace('/(?:\b|^)([A-Z])([A-Z][a-z]+)/u', '$1 $2', $t);

    // 2. Smart letter-number boundary splitting:
    // Split lowercase-ending words (2+ lowercase letters OR 2-letter TitleCase words like Go/Pi) before digits
    // Preserves uppercase model prefixes (X4, X6, R1, G3, M2C, NW10U, HX470, QPR2) and v2/v3 version codes
    $t = preg_replace('/([a-z]{2,}|[A-Z][a-z])([0-9]+)/u', '$1 $2', $t);

    // Ensure clean separation if a protected placeholder immediately precedes or follows a letter/digit
    $t = preg_replace('/([\x02\x04])([A-Za-z0-9])/u', '$1 $2', $t);
    $t = preg_replace('/([A-Za-z0-9])([\x01\x03])/u', '$1 $2', $t);

    // Restore protected tokens
    if (!empty($protected_map)) {
        $t = str_replace(array_keys($protected_map), array_values($protected_map), $t);
    }

    return $t;
}

function social_split_camelcase_tag($tag, $custom_overrides_str = '') {
    if (!is_scalar($tag)) return '';
    $t = ltrim(trim((string)$tag), '#');
    if ($t === '') return '';

    // Check user's custom overrides (e.g. "rawtag=Formatted Name", "MINISFORUM*")
    if (empty($custom_overrides_str)) {
        $opts = get_option('social_digest_options', []);
        $custom_overrides_str = $opts['title_tag_custom_overrides'] ?? '';
    }

    $letters_only = preg_replace('/[^\p{L}]/u', '', $t);
    $has_upper = preg_match('/\p{Lu}/u', $letters_only) === 1;
    $has_lower = preg_match('/\p{Ll}/u', $letters_only) === 1;
    $is_all_lower = !$has_upper && $has_lower;
    $is_mixed_case = $has_upper && $has_lower;

    $glossary_placeholders = [];
    $override_lines = [];

    if (!empty($custom_overrides_str)) {
        $override_lines = preg_split('/[\r\n,]+/', $custom_overrides_str);

        // Pass 1: Exact matches (non-wildcard rules)
        $t_compact_lower = mb_strtolower(str_replace([' ', '_', '-'], '', $t), 'UTF-8');
        foreach ($override_lines as $line) {
            $line = trim($line);
            if ($line === '' || strpos($line, '#') === 0) continue;
            if (strpos($line, '=') !== false) {
                list($k, $v) = explode('=', $line, 2);
                $k = ltrim(trim($k), '#');
                $v = trim($v);
                if (substr($k, -1) === '*') continue;
                if ($k !== '' && $v !== '' && $t_compact_lower === mb_strtolower(str_replace([' ', '_', '-'], '', $k), 'UTF-8')) {
                    return $v;
                }
            } else {
                if (substr($line, -1) !== '*') {
                    $k = ltrim($line, '#');
                    $v = $line;
                    if ($k !== '' && $t_compact_lower === mb_strtolower(str_replace([' ', '_', '-'], '', $k), 'UTF-8')) {
                        return $v;
                    }
                }
            }
        }
    }

    // Normalize underscore syntax while preserving intentional lowercase underscore-separated tokens:
    // 1. Two or more consecutive underscores represent a hyphen (e.g. #Wi__Fi -> Wi-Fi, #ODROID__R1 -> ODROID-R1)
    $t = preg_replace('/_{2,}/u', '-', $t);

    // Track tokens explicitly separated by underscores and typed all-lowercase in a mixed-case hashtag
    // (e.g. _for_, _with_, _nano, _processor, _v2)
    $explicit_lower_tokens = [];
    if ($is_mixed_case && strpos($t, '_') !== false) {
        foreach (explode('_', $t) as $u_part) {
            $u_part = trim($u_part);
            if ($u_part !== '' && (preg_match('/^[a-z]{2,}$/', $u_part) || preg_match('/^v[0-9]+$/', $u_part))) {
                $explicit_lower_tokens[$u_part] = true;
            }
        }
    }

    // 2. A single underscore represents a space (e.g. #AI_PC -> AI PC)
    $t = str_replace('_', ' ', $t);
    $t = trim($t, "- \t\n\r\0\x0B");

    // Pass 1.5 & Pass 2 Unified: Match custom glossary terms (boundary-aware) and wildcard prefix rules
    // (anchored at start of tag) in descending order of specificity (length), protecting matched spans
    // via placeholders so all remaining segments flow through the universal splitter below.
    if (!empty($override_lines)) {
        $vocab_rules = [];
        foreach ($override_lines as $line) {
            $line = trim($line);
            if ($line === '' || strpos($line, '#') === 0) continue;
            $is_wildcard = false;
            if (strpos($line, '=') !== false) {
                list($rk, $rv) = explode('=', $line, 2);
                $k = ltrim(trim($rk), '#');
                $v = trim($rv);
                if (substr($k, -1) === '*') {
                    $is_wildcard = true;
                    $k = rtrim($k, '*');
                    if ($v === '') $v = $k;
                }
            } else {
                $k = ltrim($line, '#');
                if (substr($k, -1) === '*') {
                    $is_wildcard = true;
                    $k = rtrim($k, '*');
                    $v = $k;
                } else {
                    $v = $line;
                }
            }

            $norm_key = mb_strtolower(str_replace([' ', '_', '-'], '', $k), 'UTF-8');
            if ($norm_key !== '' && $v !== '') {
                $spaced_key = preg_replace('/[\s_\-]+/u', ' ', trim($k));
                $vocab_rules[] = [
                    'key'         => $norm_key,
                    'spaced_key'  => mb_strtolower($spaced_key, 'UTF-8'),
                    'val'         => $v,
                    'len'         => mb_strlen($norm_key, 'UTF-8'),
                    'is_wildcard' => $is_wildcard,
                ];
            }
        }

        if (!empty($vocab_rules)) {
            // Sort by specificity (length descending); on equal length, prefer explicit non-wildcard glossary rules
            usort($vocab_rules, function($a, $b) {
                if ($b['len'] !== $a['len']) {
                    return $b['len'] - $a['len'];
                }
                return (int)$a['is_wildcard'] - (int)$b['is_wildcard'];
            });

            $g_idx = 0;
            foreach ($vocab_rules as $rule) {
                $search_terms = array_values(array_unique([$rule['spaced_key'], $rule['key']]));
                foreach ($search_terms as $term) {
                    if ($term === '') continue;
                    $term_len = mb_strlen($term, 'UTF-8');

                    if ($rule['is_wildcard']) {
                        // Wildcard prefix rules strictly anchor at the start of the tag
                        if (mb_stripos($t, $term, 0, 'UTF-8') === 0) {
                            $ph = "\x01<" . $g_idx . ">\x02";
                            $g_idx++;
                            $glossary_placeholders[$ph] = $rule['val'];

                            $after_str = mb_substr($t, $term_len, null, 'UTF-8');
                            $after_first = ($after_str !== '') ? mb_substr($after_str, 0, 1, 'UTF-8') : '';
                            $pad_right = ($after_str !== '' && $after_first !== ' ' && $after_first !== '-') ? ' ' : '';

                            $t = $ph . $pad_right . $after_str;
                            break;
                        }
                        continue;
                    }

                    $offset = 0;
                    while ($offset < mb_strlen($t, 'UTF-8')) {
                        $pos = mb_stripos($t, $term, $offset, 'UTF-8');
                        if ($pos === false) break;

                        // Skip matches that fall inside an already-protected glossary placeholder span
                        $prefix_slice = mb_substr($t, 0, $pos, 'UTF-8');
                        if (substr_count($prefix_slice, "\x01") > substr_count($prefix_slice, "\x02")) {
                            $offset = $pos + 1;
                            continue;
                        }

                        if (social_is_valid_glossary_boundary($t, $pos, $term_len, $is_all_lower, $rule['key'])) {
                            $ph = "\x01<" . $g_idx . ">\x02";
                            $g_idx++;
                            $glossary_placeholders[$ph] = $rule['val'];

                            $before_str = mb_substr($t, 0, $pos, 'UTF-8');
                            $after_str  = mb_substr($t, $pos + $term_len, null, 'UTF-8');
                            $before_last = ($before_str !== '') ? mb_substr($before_str, -1, 1, 'UTF-8') : '';
                            $after_first = ($after_str !== '') ? mb_substr($after_str, 0, 1, 'UTF-8') : '';

                            $pad_left  = ($before_str !== '' && $before_last !== ' ' && $before_last !== '-') ? ' ' : '';
                            $pad_right = ($after_str !== '' && $after_first !== ' ' && $after_first !== '-') ? ' ' : '';

                            $t = $before_str . $pad_left . $ph . $pad_right . $after_str;
                            $offset = $pos + mb_strlen($pad_left . $ph . $pad_right, 'UTF-8');
                        } else {
                            $offset = $pos + 1;
                        }
                    }
                }
            }
        }
    }

    // 3. Universal CamelCase, acronym, plural-acronym, OS-name, and smart model-number splitting
    $t = social_universal_split_tag_text($t);

    $raw_tokens = array_values(array_filter(preg_split('/\s+/u', trim($t)), function($tok) {
        return $tok !== '';
    }));
    $processed_phrases = [];

    $upper_acronyms = [
        'AI', 'TV', 'PC', 'PCS', 'VR', 'X', 'X1', 'X2', 'X3', '3D', '2K', '4K', '8K',
        '5G', '4G', 'US', 'UK', 'EU', 'OLED', 'AMOLED', 'RAM', 'CPU', 'GPU',
        'S10', 'S11', 'S12', 'S24', 'QN10', 'OS', 'UI', 'HD', 'QPR', 'QPR1',
        'QPR2', 'QPR3', 'CX', 'XPS', 'GTX', 'RTX', 'RX', 'SOC', 'NPU', 'SSD',
        'USB', 'DAC', 'NAS', 'SBC', 'RISC', 'HDMI', 'LED', 'LCD', 'GPS', 'NFC',
        'LTE', 'API', 'SDK', 'ROM', 'BIOS', 'UEFI'
    ];

    $minor_words = [
        'a', 'an', 'the', 'and', 'but', 'or', 'nor', 'for', 'yet', 'so',
        'as', 'at', 'by', 'from', 'in', 'into', 'of', 'on', 'onto', 'per', 'to', 'via', 'with'
    ];

    $last_idx = count($raw_tokens) - 1;

    $format_token = function($token, $idx, $last_idx) use ($upper_acronyms, $minor_words, $explicit_lower_tokens) {
        $token_upper = mb_strtoupper($token, 'UTF-8');
        $token_lower = mb_strtolower($token, 'UTF-8');

        // 1. Preserve plural acronyms (PCs, GPUs, CPUs, SBCs, ROMs, OSes, NASes)
        if (preg_match('/^[A-Z]{2,}(?:s|es)$/', $token)) {
            return $token;
        }
        // 2. Preserve intentional ALL-CAPS acronyms/model codes (e.g. MNT, GPD, USB, DAC, NAS, NVIDIA, ODROID-R1, BPI-M2C, RISC-V, NW10U, HX470, X4, G3)
        if (
            (preg_match('/^[A-Z0-9\-\.]+$/', $token) && preg_match('/[A-Z]{2,}/', $token)) ||
            preg_match('/^[A-Z][0-9]+[A-Z0-9]*$/', $token)
        ) {
            return $token;
        }
        // 3. Preserve version codes like v2, v3, 5v2
        if (preg_match('/^[0-9]*v[0-9]+$/', $token)) {
            return $token;
        }
        // 4. Hardcoded uppercase acronyms (helps all-lowercase hashtags like #usb, #nas, #sbc)
        if (in_array($token_upper, $upper_acronyms, true)) {
            return $token_upper;
        }
        // 5. Preserve intentional lowercase tokens separated by underscores in mixed-case hashtags (_for_, _with_, _nano, _processor)
        if ($idx > 0 && isset($explicit_lower_tokens[$token])) {
            return $token;
        }
        // 6. Use standard headline capitalization: lowercase minor connector words in the middle of a phrase
        if ($idx > 0 && $idx < $last_idx && in_array($token_lower, $minor_words, true)) {
            return $token_lower;
        }
        // 7. Preserve intentional mixed capitalization (ReactOS, SteamOS, Next-gen, Card-Sized, eReader, webOS, macOS, iOS)
        if ($token !== $token_lower && $token !== $token_upper) {
            return $token;
        }
        // 8. Default Title Case (e.g. all-lowercase tokens)
        return mb_convert_case($token, MB_CASE_TITLE, "UTF-8");
    };

    foreach ($raw_tokens as $idx => $token) {
        if (!empty($glossary_placeholders) && strpos($token, "\x01<") !== false) {
            // Pure glossary placeholder token: restore untouched
            if (preg_match('/^\x01<\d+>\x02$/', $token) && isset($glossary_placeholders[$token])) {
                $processed_phrases[] = $glossary_placeholders[$token];
                continue;
            }
            // Hyphen-attached glossary placeholder (e.g. "\x01<0>\x02-c" -> "USB-C", "non-\x01<0>\x02" -> "Non-Linux")
            if (strpos($token, '-') !== false) {
                $h_parts = explode('-', $token);
                $formatted_parts = [];
                foreach ($h_parts as $hp_idx => $hp) {
                    if (preg_match('/^\x01<\d+>\x02$/', $hp) && isset($glossary_placeholders[$hp])) {
                        $formatted_parts[] = $glossary_placeholders[$hp];
                    } elseif ($hp === '') {
                        $formatted_parts[] = '';
                    } elseif ($is_mixed_case && $hp_idx > 0 && $hp === mb_strtolower($hp, 'UTF-8') && !in_array(mb_strtoupper($hp, 'UTF-8'), $upper_acronyms, true)) {
                        // Preserve intentional lowercase hyphen suffix in mixed-case tags (e.g. Next-gen-MacBook)
                        $formatted_parts[] = $hp;
                    } else {
                        $formatted_parts[] = $format_token($hp, ($idx === 0 && $hp_idx === 0) ? 0 : 1, $last_idx);
                    }
                }
                $processed_phrases[] = str_replace(array_keys($glossary_placeholders), array_values($glossary_placeholders), implode('-', $formatted_parts));
                continue;
            }

            $processed_phrases[] = str_replace(array_keys($glossary_placeholders), array_values($glossary_placeholders), $token);
            continue;
        }

        $processed_phrases[] = $format_token($token, $idx, $last_idx);
    }

    $result = trim(implode(' ', $processed_phrases));
    if (!empty($glossary_placeholders)) {
        $result = str_replace(array_keys($glossary_placeholders), array_values($glossary_placeholders), $result);
    }

    return $result;
}

function social_extract_topic_keywords_from_posts($items) {
    if (empty($items) || !is_array($items)) return [];

    $stop_words = [
        'the','a','an','and','or','but','if','then','else','when','at','by','from','for','with','about','against','between','into','through','during','before','after','above','below','to','up','down','in','out','on','off','over','under','again','further','once','here','there','where','why','how','all','any','both','each','few','more','most','other','some','such','no','nor','not','only','own','same','so','than','too','very','s','t','can','will','just','don','should','now','according','leaked','details','line','premium','tablets','include','both','chips','displays','support','open','source','tool','lets','developers','port','games','specifically','designed','bring','including','meta','quest','first','mini','processor','graphics','announced','june','available','now','laptop','key','feature','motorized','swivel','hinge','rotate','face','video','calls','fold','keyboard','tablet','usage','also','price','tag','unsurprising','disappointing','since','covers','follow','last','year','trades','faster','expected','ship','december','news','roundup'
    ];

    $phrases = [];

    foreach ($items as $item) {
        $text = $item['full_text'] ?? $item['text'] ?? '';
        if (!$text) continue;

        // Find Capitalized Multi-word Proper Nouns (e.g. "Samsung Galaxy Tab", "Steam Frame", "Qualcomm Snapdragon", "Lenovo ThinkBook", "Minimal Phone")
        if (preg_match_all('/\b([A-Z][a-zA-Z0-9\+\-\.]{2,} (?:\w+ ){0,2}[A-Z0-9][a-zA-Z0-9\+\-\.]*)\b/u', $text, $matches)) {
            foreach ($matches[1] as $m) {
                $m = trim($m);
                $words = explode(' ', $m);
                $first_lower = mb_strtolower($words[0]);
                if (in_array($first_lower, ['the', 'this', 'that', 'with', 'from', 'first', 'according'])) {
                    array_shift($words);
                    $m = implode(' ', $words);
                }
                if ($m && mb_strlen($m) >= 3 && !in_array(mb_strtolower($m), $stop_words)) {
                    $phrases[] = $m;
                }
            }
        }

        // Single Capitalized Brand/Product Words if needed
        if (preg_match_all('/\b([A-Z][a-zA-Z0-9]{3,})\b/u', $text, $s_matches)) {
            foreach ($s_matches[1] as $sm) {
                if (!in_array(mb_strtolower($sm), $stop_words)) {
                    $phrases[] = $sm;
                }
            }
        }
    }

    return array_values(array_unique($phrases));
}

/**
 * Detect if two tag phrases represent the same or heavily overlapping topics
 * (e.g. "Samsung Galaxy Tab S12" vs "Samsung Galaxy Tabs 12" or "Samsung Galaxy Tab").
 */
function social_are_tags_fuzzy_duplicates($tag1, $tag2) {
    if (empty($tag1) || empty($tag2)) return false;

    $clean1 = mb_strtolower(trim($tag1));
    $clean2 = mb_strtolower(trim($tag2));
    if ($clean1 === $clean2) return true;

    // Remove non-alphanumeric except spaces
    $a1 = preg_replace('/[^a-z0-9\s]/u', '', $clean1);
    $a2 = preg_replace('/[^a-z0-9\s]/u', '', $clean2);

    // Stemming (trim trailing 's' from words)
    $words1 = array_filter(array_map(fn($w) => rtrim($w, 's'), explode(' ', $a1)));
    $words2 = array_filter(array_map(fn($w) => rtrim($w, 's'), explode(' ', $a2)));

    $str1 = implode(' ', $words1);
    $str2 = implode(' ', $words2);

    if ($str1 === $str2) return true;
    if ($str1 !== '' && $str2 !== '') {
        if (strpos($str1, $str2) !== false || strpos($str2, $str1) !== false) {
            return true;
        }
    }

    $intersect = array_intersect($words1, $words2);
    $min_count = min(count($words1), count($words2));
    if ($min_count > 0 && (count($intersect) / $min_count) >= 0.6) {
        return true;
    }

    return false;
}

function social_rank_and_format_title_tags($candidate_tags, $default_tags_str, $enclosure = 'parentheses', $delimiter = 'oxford', $max_tags_count = 3, $strategy = 'first', $custom_overrides_str = '') {
    $max_tags = max(1, min(5, (int)$max_tags_count));
    $selected_tags = [];
    $tag_weights = social_get_cached_tag_weights();

    if (!empty($candidate_tags)) {
        $is_grouped = false;
        foreach ($candidate_tags as $elem) {
            if (is_array($elem)) {
                $is_grouped = true;
                break;
            }
        }

        if ($is_grouped) {
            // Select at most 1 distinct, non-duplicate tag per social post
            foreach ($candidate_tags as $post_tags) {
                if (!is_array($post_tags)) {
                    $post_tags = [$post_tags];
                }

                $post_tags_copy = array_values($post_tags);

                if ($strategy === 'popularity' && count($post_tags_copy) > 1 && !empty($tag_weights)) {
                    usort($post_tags_copy, function($a, $b) use ($tag_weights) {
                        $w_a = $tag_weights[mb_strtolower(trim(ltrim($a, '#')))] ?? 0;
                        $w_b = $tag_weights[mb_strtolower(trim(ltrim($b, '#')))] ?? 0;
                        return $w_b <=> $w_a;
                    });
                } elseif ($strategy === 'random' && count($post_tags_copy) > 1) {
                    shuffle($post_tags_copy);
                }

                foreach ($post_tags_copy as $tag) {
                    $clean_tag = social_split_camelcase_tag($tag, $custom_overrides_str);
                    if ($clean_tag === '') continue;

                    $is_duplicate = false;
                    foreach ($selected_tags as $existing_tag) {
                        if (social_are_tags_fuzzy_duplicates($existing_tag, $clean_tag)) {
                            $is_duplicate = true;
                            break;
                        }
                    }

                    if (!$is_duplicate) {
                        $selected_tags[] = $clean_tag;
                        break; // Strictly max 1 tag from this post!
                    }
                }
                if (count($selected_tags) >= $max_tags) {
                    break;
                }
            }
        } else {
            // Flat array fallback
            $flat_tags = array_values($candidate_tags);
            if ($strategy === 'popularity' && count($flat_tags) > 1 && !empty($tag_weights)) {
                usort($flat_tags, function($a, $b) use ($tag_weights) {
                    $w_a = $tag_weights[mb_strtolower(trim(ltrim($a, '#')))] ?? 0;
                    $w_b = $tag_weights[mb_strtolower(trim(ltrim($b, '#')))] ?? 0;
                    return $w_b <=> $w_a;
                });
            } elseif ($strategy === 'random' && count($flat_tags) > 1) {
                shuffle($flat_tags);
            }

            foreach ($flat_tags as $tag) {
                $clean_tag = social_split_camelcase_tag($tag, $custom_overrides_str);
                if ($clean_tag === '') continue;

                $is_duplicate = false;
                foreach ($selected_tags as $existing_tag) {
                    if (social_are_tags_fuzzy_duplicates($existing_tag, $clean_tag)) {
                        $is_duplicate = true;
                        break;
                    }
                }

                if (!$is_duplicate) {
                    $selected_tags[] = $clean_tag;
                }
                if (count($selected_tags) >= $max_tags) {
                    break;
                }
            }
        }
    }

    // Fall back to default tags if no post hashtags were found
    if (empty($selected_tags)) {
        $defaults = array_filter(array_map('trim', explode(',', $default_tags_str)));
        foreach ($defaults as $d) {
            $clean_tag = social_split_camelcase_tag($d, $custom_overrides_str);
            if ($clean_tag === '') continue;

            $is_duplicate = false;
            foreach ($selected_tags as $existing_tag) {
                if (social_are_tags_fuzzy_duplicates($existing_tag, $clean_tag)) {
                    $is_duplicate = true;
                    break;
                }
            }

            if (!$is_duplicate) {
                $selected_tags[] = $clean_tag;
            }
            if (count($selected_tags) >= $max_tags) {
                break;
            }
        }
    }

    $c = count($selected_tags);
    if ($c === 0) return '';

    // Lowercase leading articles ("A ", "An ") on non-first headline items when joining as a prose list
    if ($c > 1 && in_array($delimiter, ['oxford', 'ampersand', 'commas'], true)) {
        for ($i = 1; $i < $c; $i++) {
            $selected_tags[$i] = preg_replace_callback('/^(A|An)(?=\s+\S)/', function($m) {
                return strtolower($m[1]);
            }, $selected_tags[$i]);
        }
    }

    $joined = '';
    switch ($delimiter) {
        case 'commas':
            $joined = implode(', ', $selected_tags);
            break;
        case 'ampersand':
            if ($c === 1) {
                $joined = $selected_tags[0];
            } elseif ($c === 2) {
                $joined = $selected_tags[0] . ' & ' . $selected_tags[1];
            } else {
                $last = array_pop($selected_tags);
                $joined = implode(', ', $selected_tags) . ' & ' . $last;
            }
            break;
        case 'pipe':
            $joined = implode(' | ', $selected_tags);
            break;
        case 'slash':
            $joined = implode(' / ', $selected_tags);
            break;
        case 'oxford':
        default:
            if ($c === 1) {
                $joined = $selected_tags[0];
            } elseif ($c === 2) {
                $joined = $selected_tags[0] . ' and ' . $selected_tags[1];
            } else {
                $last = array_pop($selected_tags);
                $joined = implode(', ', $selected_tags) . ', and ' . $last;
            }
            break;
    }

    if ($enclosure === 'brackets') {
        return '[' . $joined . ']';
    } elseif ($enclosure === 'none') {
        return $joined;
    }

    return '(' . $joined . ')';
}
