<?php
if (!defined('ABSPATH')) {
    exit;
}

/** Default settings. */
function sb_defaults() {
    return array(
        'api_key'       => '',
        'admin_key'     => '',
        'api_project'   => '',
        'api_carry'     => '',
        'human_extra'   => '',
        'model'         => 'gpt-6.1-terra',
        'default_limit' => 80000,
        'limit_usd'     => 0,
        'vat_pct'       => 5,
        'flex_bill_standard' => 0,
        'flex_on'       => 1,
        'client_email'  => '',
        'report_email'  => '',
        'report_auto'   => 1,
        'cost_headlines' => 50,
        'cost_subtitle'  => 30,
        'cost_meta'      => 20,
        'cost_article'   => 180,
        'cost_summary'   => 80,
        'cost_research'  => 50,
        'cost_rewrite'   => 150,
        'cost_learn'     => 20,
        'cost_custom'    => 120,
        'cost_custom2'   => 150,
        'cost_custom3'   => 180,
        'cost_edit'      => 30,
        'cost_edit_many' => 45,
        'cost_phones'    => 100,
        'cost_faq'       => 80,
        'cost_related'   => 30,
        'cost_chat'      => 30,
        'cost_brief'     => 30,
        'cost_caption'   => 30,
        'ai_lang'        => 'bn',
        'ai_lang_other'  => '',
        'style_note'     => 'প্রচলিত চলিত ভাষায় লিখবে। কঠিন, সাধু বা বইয়ের মতো ভারী শব্দ এড়িয়ে প্রতিদিনের সহজ শব্দ ব্যবহার করবে। যেখানে জনপ্রিয় ইংরেজি শব্দ (যেমন: ক্লাস, কোচিং, অনলাইন) বেশি চলে সেখানে সেটাই লিখবে।',
        'model_article'  => 'gpt-6.1-terra',
        'model_plan'     => 'gpt-6.1-terra',
        'route_mode'     => 'auto',
        'top_offset'     => 0,
        'content_width'  => 0,
        'site_urls'      => "https://shaheen.edu.bd/",
        'about'          => '',
        'hero_title'    => '📚 শাহীন শিক্ষা পরিবার ব্লগ',
        'hero_subtitle' => 'শাহীন স্কুল, ক্যাডেট কোচিং ও শিক্ষাবিষয়ক তথ্য',
        'intro'         => 'শাহীন শিক্ষা পরিবারের ব্লগে স্বাগতম। এখানে স্কুলে ভর্তি, ক্যাডেট কলেজ ভর্তি প্রস্তুতি, শিক্ষাবিষয়ক পরামর্শ, পরীক্ষার প্রস্তুতি, একাডেমিক কার্যক্রম এবং শাহীন স্কুল ও ক্যাডেট কোচিং সম্পর্কিত গুরুত্বপূর্ণ তথ্য প্রকাশ করা হয়। শিক্ষার্থী ও অভিভাবকদের সঠিক সিদ্ধান্ত নিতে সহায়তা করাই আমাদের লক্ষ্য।',
        'show_intro'    => 1,
        'per_page'      => 12,
        'full_width'    => 1,
        'hide_theme_title' => 1,
    );
}

function sb_get($key) {
    $saved = get_option('sb_settings', array());
    $defaults = sb_defaults();
    if (is_array($saved) && array_key_exists($key, $saved) && $saved[$key] !== '') {
        return $saved[$key];
    }
    return isset($defaults[$key]) ? $defaults[$key] : '';
}

function sb_save_settings(array $new) {
    $saved = get_option('sb_settings', array());
    if (!is_array($saved)) {
        $saved = array();
    }
    update_option('sb_settings', array_merge($saved, $new), false);
}

/** Feature => credit cost. */
/**
 * Models offered in Settings, with the estimated API cost of one prompt-article expressed in credits
 * (1 credit = 0.0002 USD) for the three length tiers. Estimates: Bengali ~4 tokens/word, ~8k input tokens,
 * thinking tokens included for reasoning models. Prices per 1M tokens (input/output) as of Oct 2026.
 */
/** Models the owner added in Settings (one per line: model-id | charge for 800-1000 | 1000-1500 | 1500+ words). */
/** Model catalog, read from data/models.json (the one place prices live). id => [price text, [est credits t1..t3], note, [charge t1..t3]] */
function sb_model_catalog() {
    static $cat = null;
    if (null !== $cat) {
        return $cat;
    }
    $cat  = array();
    $file = SB_PATH . 'data/models.json';
    $d    = is_readable($file) ? json_decode((string) file_get_contents($file), true) : null;
    foreach ((is_array($d) && !empty($d['models']) && is_array($d['models'])) ? $d['models'] : array() as $id => $m) {
        $cat[$id] = array(sprintf('%.2f / %.2f', (float) $m['in'], (float) $m['out']), array_values((array) $m['est']), (string) $m['note'], array_values((array) $m['charge']));
    }
    return $cat;
}

/** Charge (credits) per model for the three length tiers; owner-editable in Settings. */
function sb_model_prices() {
    $out = array();
    foreach (sb_model_catalog() as $id => $m) {
        $out[$id] = array_slice($m[3], 0, 3);
    }
    return $out;
}

/** Models an editor may pick for a prompt-article. */
function sb_allowed_models() {
    $ids = array_keys(sb_model_catalog());
    foreach (array('model', 'model_article', 'model_plan') as $k) {
        $m = trim((string) sb_get($k));
        if ($m !== '') {
            $ids[] = $m;
        }
    }
    return array_values(array_unique($ids));
}

/** Model chosen in the Settings select (or typed under "other"). */
function sb_pick_model($in, $name) {
    $sel = sanitize_text_field($in($name . '_sel', ''));
    $v = $sel === '__other' ? sanitize_text_field($in($name . '_other', '')) : $sel;
    return preg_match('/^[A-Za-z0-9._:\-]{1,60}$/', $v) ? $v : '';
}

/** Auto routing (default): rewrite/edit -> Astra, new articles -> rotation (see sb_route_article_model), planning and bulk -> Terra, everything else (SEO, summary, slug, meta, FAQ...) -> Sol. Settings "route_mode" = manual keeps the old per-setting behaviour. */
function sb_model_for($feature) {
    if (sb_get('route_mode') !== 'manual') {
        if (in_array($feature, array('rewrite', 'rewrite_post', 'edit', 'edit_new', 'edit_many'), true)) {
            return 'gpt-6-astra';
        }
        if (in_array($feature, array('brief', 'article', 'custom', 'bulk'), true)) {
            return 'gpt-6.1-terra';
        }
        return 'gpt-6.1-sol';
    }
    if ($feature === 'brief' && trim((string) sb_get('model_plan')) !== '') {
        return trim((string) sb_get('model_plan'));   // SEO strategy / planning step
    }
    $m = (in_array($feature, array('article', 'custom', 'rewrite', 'rewrite_post', 'edit', 'edit_new'), true)) ? trim((string) sb_get('model_article')) : '';
    return $m !== '' ? $m : sb_get('model');
}

/** The model for ONE new article. A shuffled bag of 20 (10 Astra, 5 Terra, 5 Sol) is drawn from, so the order is unpredictable but every 20 articles hit 50 / 25 / 25. Drawn once per article. */
function sb_route_article_model() {
    $bag = get_option('sb_route_bag', array());
    if (!is_array($bag) || !$bag) {
        $bag = array_merge(array_fill(0, 10, 'gpt-6-astra'), array_fill(0, 5, 'gpt-6.1-terra'), array_fill(0, 5, 'gpt-6.1-sol'));
        for ($i = count($bag) - 1; $i > 0; $i--) {   // Fisher-Yates with a strong random source
            $j = random_int(0, $i);
            $t = $bag[$i];
            $bag[$i] = $bag[$j];
            $bag[$j] = $t;
        }
    }
    $pick = array_pop($bag);
    update_option('sb_route_bag', $bag, false);
    return $pick;
}

/** Friendly name of a model id for the "written with" line. */
function sb_model_label($id) {
    $id = (string) $id;
    $map = array('gpt-6-astra' => 'GPT-6 Astra', 'gpt-6.1-sol' => 'GPT-6.1 Sol', 'gpt-6.1-terra' => 'GPT-6.1 Terra');
    foreach ($map as $k => $v) {
        if (0 === strpos($id, $k)) {
            return $v;
        }
    }
    return $id;
}

/** Prompt-article price: by length tier (1 = 800-1000 words, 2 = 1000-1500, 3 = 1500+) and chosen model. */
function sb_custom_cost($tier, $model = '') {
    $tier = max(1, min(3, (int) $tier));
    $prices = sb_model_prices();
    if ($model !== '' && isset($prices[$model])) {
        return (int) $prices[$model][$tier - 1];
    }
    $k = array(1 => 'cost_custom', 2 => 'cost_custom2', 3 => 'cost_custom3');
    return max(0, (int) sb_get($k[$tier]));
}

/** Credits per 100 words of an article on a model (derived from its 800-1000 word price: ~900 words). */
function sb_per100($model = '') {
    return (int) max(1, ceil(sb_custom_cost(1, $model) / 9));
}

/** Article price by word count: per 100 words (rounded up), at least 300 words. */
function sb_words_cost($words, $model = '') {
    $words = max(300, min(5000, (int) $words));
    return (int) (ceil($words / 100) * sb_per100($model));
}

function sb_feature_cost($feature) {
    $map = array(
        'headlines' => 'cost_headlines',
        'subtitle'  => 'cost_subtitle',
        'meta'      => 'cost_meta',
        'article'   => 'cost_article',
        'summary'   => 'cost_summary',
        'rewrite'   => 'cost_rewrite',
        'rewrite_post' => 'cost_rewrite',
        'edit'      => 'cost_edit',
        'edit_many' => 'cost_edit_many',
        'edit_new'  => 'cost_article',
        'custom'    => 'cost_custom',
        'learn'     => 'cost_learn',
        'phones'    => 'cost_phones',
        'faq'       => 'cost_faq',
        'related'   => 'cost_related',
        'chat'      => 'cost_chat',
        'brief'     => 'cost_brief',
        'caption'   => 'cost_caption',
        'humanize'  => 'cost_edit',
        'langfix'   => 'cost_edit',
    );
    return isset($map[$feature]) ? max(0, (int) sb_get($map[$feature])) : 0;
}

/* ---------------------------------------------------------------- views */
/** Numbers (2+ digits, Bengali or English) found in a text, as plain ASCII strings. */
function sb_numbers($text) {
    $text = strtr((string) $text, array('০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9'));
    $text = preg_replace('/(?<=\d),(?=\d)/', '', $text);
    preg_match_all('/\d+(?:\.\d+)?/', $text, $m);
    return array_values(array_unique(array_filter($m[0], function ($n) { return strlen(str_replace('.', '', $n)) >= 2; })));
}

/** 300 starting numbers for the "read N times" counter (fixed, repeatable). */
function sb_view_pool() {
    static $pool = null;
    if ($pool === null) {
        mt_srand(8311);
        $pool = array();
        for ($i = 0; $i < 300; $i++) {
            $pool[] = 90 + $i * 7 + mt_rand(0, 6);   // 90 .. ~2200
        }
        // Deterministic shuffle so neighbouring posts differ.
        for ($i = count($pool) - 1; $i > 0; $i--) {
            $j = mt_rand(0, $i);
            $t = $pool[$i]; $pool[$i] = $pool[$j]; $pool[$j] = $t;
        }
        mt_srand();
    }
    return $pool;
}

/** Give a post its random starting count once; keeps real visits already counted. */
function sb_init_views($post_id) {
    if (get_post_meta($post_id, '_sb_views_seeded', true)) {
        return (int) get_post_meta($post_id, '_sb_views', true);
    }
    $pool = sb_view_pool();
    $start = $pool[wp_rand(0, count($pool) - 1)];
    $views = $start + max(0, (int) get_post_meta($post_id, '_sb_views', true));
    update_post_meta($post_id, '_sb_views', $views);
    update_post_meta($post_id, '_sb_views_seeded', 1);
    return $views;
}

/* ----------------------------------------------------------- press items */
function sb_is_press($post_id) {
    return (bool) get_post_meta($post_id, '_sb_press_url', true);
}

/**
 * Related items (posts, pages, press): manual picks first, then same category,
 * then latest blog posts, then pages — always at least $min when content exists.
 */
function sb_related_items($post_id, $min = 3, $max = 5) {
    $ids = array();
    $manual = get_post_meta($post_id, '_sb_related', true);
    if (is_array($manual)) {
        foreach ($manual as $m) {
            $m = (int) $m;
            if ($m && $m !== $post_id && get_post_status($m) === 'publish') {
                $ids[] = $m;
            }
        }
    }
    $add = function ($more) use (&$ids, $post_id) {
        foreach ($more as $m) {
            if ((int) $m !== $post_id && !in_array((int) $m, $ids, true)) {
                $ids[] = (int) $m;
            }
        }
    };
    $has_manual = !empty($ids);   // an AI/hand-picked list is shown as is, never padded with unrelated items
    if (!$has_manual) {
        // Free matching (no AI): posts & pages whose title/text share the post's title or keywords.
        $cache_key = 'sb_rel_' . $post_id . '_' . get_post_modified_time('U', true, $post_id);
        $auto = get_transient($cache_key);
        if (!is_array($auto)) {
            $kw = get_post_meta($post_id, '_sb_keywords', true);
            $auto = array();
            foreach (sb_related_candidates($post_id, is_array($kw) ? $kw : array(), get_the_title($post_id), 12) as $r) {
                if ($r['score'] > 0) {
                    $auto[] = $r['id'];
                }
            }
            $term = get_the_terms($post_id, 'sb_category');
            if (count($auto) < $min && !empty($term) && !is_wp_error($term)) {
                $same = get_posts(array('post_type' => 'sb_post', 'post_status' => 'publish', 'posts_per_page' => $max, 'fields' => 'ids',
                    'post__not_in' => array($post_id), 'no_found_rows' => true,
                    'meta_query' => array(array('key' => '_sb_press_url', 'compare' => 'NOT EXISTS')),
                    'tax_query' => array(array('taxonomy' => 'sb_category', 'field' => 'term_id', 'terms' => array((int) $term[0]->term_id)))));
                $auto = array_merge($auto, array_diff($same, $auto));
            }
            $auto = array_slice($auto, 0, $max);
            set_transient($cache_key, $auto, 6 * HOUR_IN_SECONDS);
        }
        $ids = $auto;
    }
    $why = get_post_meta($post_id, '_sb_related_why', true);
    $why = is_array($why) ? $why : array();
    $items = array();
    foreach (array_slice($ids, 0, max($min, $max)) as $rid) {
        $type = get_post_type($rid);
        $press = ($type === 'sb_post' && sb_is_press($rid));
        $items[] = array(
            'id'    => $rid,
            'title' => get_the_title($rid),
            'url'   => $press ? get_post_meta($rid, '_sb_press_url', true) : get_permalink($rid),
            'thumb' => get_the_post_thumbnail_url($rid, 'medium'),
            'tag'   => $press ? '📰 সংবাদ: ' . get_post_meta($rid, '_sb_press_paper', true) : ($type === 'page' ? '📄 পেজ' : ($type === 'sb_post' ? '📝 ব্লগ · ' . sb_post_category($rid)['bn'] : '📝 পোস্ট')),
            'press' => $press,
            'why'   => isset($why[$rid]) ? $why[$rid] : '',
        );
    }
    return $items;
}

function sb_feature_labels() {
    return array(
        'api_adjust' => 'হিসাব সমন্বয়',
        'research'  => 'ওয়েব রিসার্চ (সার্চ)',
        'research_collect' => 'সংগৃহীত পেজ AI যাচাই ও বসানো',
        'research_yt' => 'নতুন ভিডিও সঠিক সেকশনে বসানো (AI)',
        'share_vid' => 'ফেসবুক পোস্ট → ইনস্টাগ্রাম/ইউটিউব: ভিডিও/ছবি বিশ্লেষণ (Gemini)',
        'yt_manage' => 'ইউটিউব ভিডিও সংশোধন (বিবরণ ও প্লেলিস্ট)',
        'share_ai'  => 'ফেসবুক পোস্ট → ইনস্টাগ্রাম/ইউটিউব: AI বিশ্লেষণ ও ক্যাপশন',
        'textfix_ai' => 'সাইটের তথ্য মিলানো — AI পরামর্শ',
        'news_watch' => 'নতুন সংবাদ খোঁজা (প্রতি বার)',
        'yt_watch'  => 'YouTube-এ নতুন পর্ব খোঁজা (প্রতি বার)',
        'headlines' => '৫টি শিরোনাম',
        'subtitle'  => 'সাবটাইটেল',
        'meta'      => 'মেটা বর্ণনা (SEO)',
        'article'   => 'সম্পূর্ণ আর্টিকেল',
        'summary'   => 'সামারি',
        'rewrite'   => 'কপি করা লেখা নতুন করে লেখা',
        'rewrite_post' => 'রিরাইট (শিরোনাম + বর্ণনা + লেখা)',
        'edit'      => 'সংশোধন (১–৫টি পরিবর্তন)',
        'edit_many' => 'সংশোধন (৬–১০টি পরিবর্তন)',
        'edit_new'  => 'নির্দেশ দিয়ে নতুন করে লেখা',
        'custom'    => 'নিজের প্রম্পটে আর্টিকেল (৮০০–১০০০ শব্দ)',
        'learn'     => 'মেমোরিতে শেখা (আপনার সংশোধন থেকে)',
        'phones'    => 'নতুন মোবাইল মডেল খোঁজা',
        'faq'       => 'FAQ (প্রশ্ন-উত্তর)',
        'related'   => 'স্মার্ট সম্পর্কিত পোস্ট/পেজ',
        'chat'      => 'চ্যাট সহকারী (প্রতি সফল পরিবর্তন)',
        'brief'     => 'লেখার আগে বোঝাপড়া ও গবেষণা',
        'caption'   => 'Facebook ক্যাপশন',
        'humanize'  => 'লেখা মানবিক করা',
        'langfix'   => 'ভাষা যাচাই ও সহজ করা',
        'image'     => 'AI ছবি',
        'notice_pdf'  => 'নোটিস: PDF পড়া (Gemini)',
        'agent_Notice: fill' => 'নোটিস: লেখা/ছবি পড়ে ঘর পূরণ',
        'agent_Notice: summary' => 'নোটিস: শিরোনাম, সারসংক্ষেপ ও SEO',
        'agent_Notice: file text' => 'নোটিস: ফাইলের লেখা সাজানো',
        'agent_Notice: old font' => 'নোটিস: পুরোনো ফন্ট ঠিক করা (AI)',
        'agent_Notice: fix block' => 'নোটিস: অংশ ঠিক করা (AI)',
        'agent_Notice: picture prompt' => 'নোটিস: ছবির বর্ণনা তৈরি',
        'agent_Desk: route' => 'টেলিগ্রাম: বার্তা বোঝা',
        'agent_Desk: date' => 'টেলিগ্রাম: তারিখ বোঝা',
        'agent_Desk: en title' => 'টেলিগ্রাম: ইংরেজি শিরোনাম',
        'agent_Desk: blog brief' => 'টেলিগ্রাম: ব্লগের ছক',
        'agent_Desk: free edit' => 'টেলিগ্রাম: নোটিস সংশোধন (AI)',
        'agent_Desk: free blog edit' => 'টেলিগ্রাম: ব্লগ সংশোধন (AI)',
        'notice_file' => 'নোটিসের Word ফাইল → লেখা (ফন্ট ঠিক ও টেবিল)',
        'imgprompt' => 'ছবির প্রম্পট',
        'imgmeta'   => 'ছবির alt/শিরোনাম/ক্যাপশন (AI)',
        'legacy'    => 'আগের ব্যবহার (খাতা চালুর আগের)',
        'agent_chat'  => 'Site Agent — চ্যাট ও পেজ এডিট',
        'agent_fb_reply' => 'Facebook কমেন্টের উত্তর (AI)',
        'pb_fetch' => 'সর্বশেষ পোস্ট আনা',
        'agent_pb_make' => 'পোস্টের প্রশ্ন-উত্তর প্রস্তুত',
        'agent_pb_more' => 'পোস্টে আরও প্রশ্ন-উত্তর যোগ',
        'agent_pb_book' => 'ধরন অনুযায়ী উত্তর-খাতা হালনাগাদ',
        'agent_pb_classify' => 'পোস্ট ধরন অনুযায়ী সাজানো',
        'agent_pb_draft' => 'ফ্ল্যাগের উত্তরের খসড়া',
        'agent_fb_playbook' => 'পোস্টের প্রশ্ন-উত্তর প্রস্তুত',
        'agent_seo'   => 'Site Agent — SEO',
        'agent_blog'  => 'Site Agent — ব্লগ লেখা',
        'agent_bulk'  => 'Site Agent — বাল্ক কাজ',
        'agent_vision'=> 'Site Agent — ছবি বিশ্লেষণ',
    );
}

/** English digits to Bengali digits. */
function sb_bn_digits($value) {
    return strtr((string) $value, array(
        '0' => '০', '1' => '১', '2' => '২', '3' => '৩', '4' => '৪',
        '5' => '৫', '6' => '৬', '7' => '৭', '8' => '৮', '9' => '৯',
    ));
}

/** Bengali date, e.g. "১৪ অক্টোবর ২০২৬". */
function sb_bn_date($timestamp, $with_year = true) {
    $months = array('', 'জানুয়ারি', 'ফেব্রুয়ারি', 'মার্চ', 'এপ্রিল', 'মে', 'জুন', 'জুলাই', 'আগস্ট', 'সেপ্টেম্বর', 'অক্টোবর', 'নভেম্বর', 'ডিসেম্বর');
    $d = (int) wp_date('j', $timestamp);
    $m = (int) wp_date('n', $timestamp);
    $y = wp_date('Y', $timestamp);
    $out = sb_bn_digits($d) . ' ' . $months[$m];
    if ($with_year) {
        $out .= ' ' . sb_bn_digits($y);
    }
    return $out;
}

/** The default 8 categories: slug => [Bengali, English]. */
function sb_default_categories() {
    return array(
        'cadet'      => array('ক্যাডেট', 'Cadet'),
        'student'    => array('শিক্ষার্থী', 'Student'),
        'parent'     => array('অভিভাবক', 'Parent'),
        'teacher'    => array('শিক্ষক', 'Teacher'),
        'education'  => array('শিক্ষা', 'Education'),
        'news'       => array('খবর', 'News'),
        'technology' => array('প্রযুক্তি', 'Technology'),
        'others'     => array('অন্যান্য', 'Others'),
    );
}

function sb_seed_categories() {
    foreach (sb_default_categories() as $slug => $names) {
        if (!term_exists($slug, 'sb_category')) {
            $t = wp_insert_term($names[0], 'sb_category', array('slug' => $slug));
            if (!is_wp_error($t)) {
                update_term_meta($t['term_id'], 'sb_name_en', $names[1]);
            }
        }
    }
}

/** Create the /blog page holding the shortcode (if no page has it yet). */
function sb_create_blog_page() {
    $existing = (int) get_option('sb_blog_page_id');
    if ($existing && get_post_status($existing)) {
        return $existing;
    }
    $page = get_page_by_path('blog');
    if ($page) {
        // Do not touch someone else's page; use a different slug.
        $slug = 'shaheen-blog';
    } else {
        $slug = 'blog';
    }
    $id = wp_insert_post(array(
        'post_type'    => 'page',
        'post_title'   => 'ব্লগ',
        'post_name'    => $slug,
        'post_content' => '[shaheen_blog]',
        'post_status'  => 'publish',
    ));
    if (!is_wp_error($id)) {
        update_option('sb_blog_page_id', (int) $id, false);
        return (int) $id;
    }
    return 0;
}

/** Category data for a post: array(slug, bn, en) */
function sb_post_category($post_id) {
    $all = sb_post_categories($post_id);
    return $all[0];
}

/** All categories of a post, the main one first: list of array(id, slug, bn, en). A post without a category counts as "Others". */
function sb_post_categories($post_id) {
    $terms = get_the_terms($post_id, 'sb_category');
    if (empty($terms) || is_wp_error($terms)) {
        return array(array('id' => 0, 'slug' => 'others', 'bn' => 'অন্যান্য', 'en' => 'Others'));
    }
    $main = (int) get_post_meta($post_id, '_sb_cat_primary', true);
    $out = array();
    foreach ($terms as $t) {
        $en = get_term_meta($t->term_id, 'sb_name_en', true);
        $row = array('id' => (int) $t->term_id, 'slug' => $t->slug, 'bn' => $t->name, 'en' => $en ? $en : '');
        if ((int) $t->term_id === $main) {
            array_unshift($out, $row);
        } else {
            $out[] = $row;
        }
    }
    return $out;
}

/** Saves the main category plus any extra ones for a post. */
function sb_set_post_categories($post_id, $main, $extra) {
    $ids = array();
    foreach (array_merge(array((int) $main), array_map('intval', (array) $extra)) as $t) {
        if ($t && term_exists($t, 'sb_category') && !in_array($t, $ids, true)) {
            $ids[] = $t;
        }
    }
    wp_set_object_terms($post_id, $ids, 'sb_category');
    update_post_meta($post_id, '_sb_cat_primary', $ids ? $ids[0] : 0);
}

/** Every blog post and notice is published under the team name. */
function sb_team_author() {
    return apply_filters('sb_team_author', 'SEF IT Team');
}

function sb_team_author_id() {
    $u = get_user_by('slug', 'sef-it-team');
    return $u ? (int) $u->ID : (int) get_current_user_id();
}

function sb_author_name($post_id) {
    return sb_team_author();
}

/** Alt text for a post's main picture: the picture's own alt (from the media library), else the post title. */
function sb_post_alt($post_id) {
    $t = (int) get_post_thumbnail_id($post_id);
    $a = $t ? trim((string) get_post_meta($t, '_wp_attachment_image_alt', true)) : '';
    return '' !== $a ? $a : get_the_title($post_id);
}

function sb_post_image($post_id, $size = 'large') {
    $url = get_the_post_thumbnail_url($post_id, $size);
    return $url ? $url : '';
}


/**
 * Candidate pool for "smart related": blog posts, site pages and posts, pre-filtered by
 * keyword overlap so the AI only reads a short list (keeps the cost tiny).
 */
function sb_related_candidates($post_id, $keywords, $title, $limit = 40) {
    $skip = array_filter(array((int) $post_id, (int) get_option('sb_blog_page_id'), (int) get_option('page_on_front'), (int) get_option('page_for_posts')));
    $ids = get_posts(array('post_type' => array('sb_post', 'page', 'post'), 'post_status' => 'publish', 'numberposts' => 250,
        'fields' => 'ids', 'post__not_in' => $skip, 'orderby' => 'date', 'order' => 'DESC', 'no_found_rows' => true));
    $tokens = array();
    foreach (array_merge((array) $keywords, array($title)) as $t) {
        foreach (preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_strtolower((string) $t)) as $w) {
            if (mb_strlen($w) >= 3) {
                $tokens[$w] = true;
            }
        }
    }
    $rows = array();
    foreach ($ids as $rid) {
        if (get_post_type($rid) === 'sb_post' && sb_is_press($rid)) {
            continue;
        }
        $p = get_post($rid);
        $snip = mb_substr(trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags(($p->post_excerpt ?: $p->post_content)))), 0, 110);
        $hay_t = mb_strtolower($p->post_title);
        $hay_b = mb_strtolower($snip);
        $score = 0;
        foreach (array_keys($tokens) as $w) {
            if (mb_strpos($hay_t, $w) !== false) {
                $score += 3;
            } elseif (mb_strpos($hay_b, $w) !== false) {
                $score += 1;
            }
        }
        $rows[] = array('id' => (int) $rid, 'type' => $p->post_type === 'page' ? 'পেজ' : 'পোস্ট', 'title' => $p->post_title, 'snip' => $snip, 'score' => $score);
    }
    usort($rows, function ($a, $b) { return $b['score'] <=> $a['score']; });
    return array_slice($rows, 0, $limit);
}


/** Post types: label, how the article is usually built, and the facts such a post normally needs (the brief step asks for missing ones). */
function sb_ptypes() {
    return array(
        'general'   => array('সাধারণ', '', ''),
        'admission' => array('ভর্তি বিজ্ঞপ্তি', 'কাঠামো: কারা আবেদন করতে পারবে, আবেদনের ধাপ, প্রয়োজনীয় কাগজপত্র, গুরুত্বপূর্ণ তারিখ, ফি ও খরচ, যোগাযোগ।', 'আবেদনের তারিখ, ক্লাস/বয়স/যোগ্যতা, ফি, প্রয়োজনীয় কাগজ, আসন সংখ্যা, শাখা ও ঠিকানা, যোগাযোগের ফোন'),
        'result'    => array('ফলাফল', 'কাঠামো: সংক্ষিপ্ত সুখবর, ফলাফলের মূল সংখ্যা, কৃতিত্বের কারণ (শিক্ষক, পদ্ধতি), শিক্ষার্থী ও অভিভাবকের অনুভূতি, পরের ধাপ।', 'পরীক্ষার নাম ও সাল, মোট পরীক্ষার্থী, পাস/সফল সংখ্যা, শতকরা হার, উল্লেখযোগ্য সাফল্য, ফলাফল দেখার লিংক'),
        'tips'      => array('পড়াশোনার টিপস', 'কাঠামো: সমস্যাটা পাঠকের চোখে, কেন হয়, ধাপে ধাপে সমাধান (উদাহরণসহ), সাধারণ ভুল, অভিভাবকের ভূমিকা, ছোট করে করণীয়।', 'কোন বয়স/শ্রেণির জন্য, সময়সূচি বা সংখ্যা (থাকলে), উৎস/গবেষণার নাম (থাকলে)'),
        'news'      => array('খবর / বিজ্ঞপ্তি', 'কাঠামো: কী হয়েছে (প্রথম অনুচ্ছেদেই), কখন-কোথায়-কারা, পটভূমি, এর ফলে পাঠকের কী করণীয়, যোগাযোগ।', 'ঘটনার তারিখ ও স্থান, জড়িত ব্যক্তি/প্রতিষ্ঠান, পাঠকের করণীয়, যোগাযোগ'),
        'contest'   => array('প্রতিযোগিতা', 'কাঠামো: প্রতিযোগিতা কী ও কেন, কারা অংশ নিতে পারবে, নিবন্ধনের ধাপ, নিয়ম, পুরস্কার, গুরুত্বপূর্ণ তারিখ, যোগাযোগ।', 'নিবন্ধনের শেষ তারিখ, অংশগ্রহণের যোগ্যতা, ফি (থাকলে), পুরস্কার, পরীক্ষার তারিখ ও স্থান, যোগাযোগ'),
    );
}

/** User presets (saved writing settings), per user. */
function sb_presets_get($uid = 0) {
    $uid = $uid ?: get_current_user_id();
    $p = get_user_meta($uid, 'sb_presets', true);
    return is_array($p) ? $p : array();
}


/** Reader and tone choices for the writing prompt. */
function sb_audiences() {
    return array('all' => array('সবাই (অভিভাবক ও শিক্ষার্থী)', ''), 'parents' => array('অভিভাবক', 'পাঠক মূলত অভিভাবক: সন্তানের ভবিষ্যৎ, নিরাপত্তা, খরচ ও ভরসার কথা বেশি ভাববেন, সরাসরি আপনি-সম্বোধনে লিখবে।'),
        'students' => array('শিক্ষার্থী', 'পাঠক মূলত শিক্ষার্থী: ছোট বাক্যে, উৎসাহ দিয়ে, বন্ধুসুলভ ভাষায়; কঠিন ধারণা উদাহরণ দিয়ে বোঝাবে।'));
}
function sb_tones() {
    return array('warm' => array('আন্তরিক ও মমতাময়', 'সুর: আন্তরিক, মমতাময়, আপন মানুষ পাশে বসে বোঝানোর মতো।'), 'formal' => array('আনুষ্ঠানিক', 'সুর: আনুষ্ঠানিক ও মার্জিত, বিজ্ঞপ্তির মতো পরিষ্কার; আবেগের বাড়াবাড়ি নয়।'),
        'motivating' => array('উৎসাহব্যঞ্জক', 'সুর: উৎসাহ ও আত্মবিশ্বাস জাগানো, ইতিবাচক, কিন্তু বাড়িয়ে বলা বা মিথ্যা আশা নয়।'), 'news' => array('সংবাদ প্রতিবেদন (সূত্রসহ)', sb_news_rules()));
}

/** The news-report voice: reads as a report, names the authority behind each fact (never a website or link). */
function sb_news_rules() {
    return "সুর ও কাঠামো: সংবাদ প্রতিবেদন। পাঠকের মনে হবে এটি একটি দায়িত্বশীল সংবাদ। নিয়ম: (১) শিরোনাম তথ্যনির্ভর ও সরাসরি (কী ঘটেছে, কত, কখন), নাটুকে নয়। (২) প্রথম অনুচ্ছেদে (লিড) মূল খবর: কে/কী, কী ঘটেছে, কখন, কোথায়, কত। বাকি তথ্য গুরুত্বের ক্রমে (উল্টো পিরামিড)। (৩) তৃতীয় পুরুষে, নিরপেক্ষ ও ঘটমান অতীত বা সাধারণ অতীতে লিখবে ('প্রকাশিত হয়েছে', 'জানিয়েছে')। নিজের মত, অতিরঞ্জন ও আবেগের বিশেষণ নয়। (৪) প্রতিটি মূল তথ্য কার কাছ থেকে, তা বাক্যের ভেতরেই বলবে: 'শিক্ষা বোর্ডের প্রকাশিত ফল অনুযায়ী', 'বোর্ড কর্তৃপক্ষ জানিয়েছে', 'শিক্ষা মন্ত্রণালয়ের বিজ্ঞপ্তিতে বলা হয়েছে'। দেওয়া উৎসে যে সংস্থা বা ব্যক্তির নাম আছে শুধু সেটিই লিখবে; নাম না থাকলে 'সংশ্লিষ্ট কর্তৃপক্ষের ঘোষণা অনুযায়ী' লিখবে। উৎস বানাবে না। ওয়েবসাইটের নাম, লিংক বা ব্র্যাকেটে ডোমেইন কখনোই নয়। (৫) উদ্ধৃতি ('...' বলেছেন) শুধু উৎসে হুবহু থাকলে। কাউকে দিয়ে কিছু বলাবে না। (৬) অনুচ্ছেদ ১-৩ বাক্যের, ছোট। সংখ্যা ও তারিখ নির্দিষ্ট; সংখ্যার সাথে পরিসর ও বছর। (৭) সেবা-তথ্য (কীভাবে ফল দেখবেন, আবেদন) 'যেভাবে জানবেন' ধরনের আলাদা অংশে ধাপে ধাপে; সেখানে 'আপনি' চলবে, বাকি অংশে নয়। (৮) শাহীন শিক্ষা পরিবারের নিজের বক্তব্য থাকলে আলাদা, শেষ দিকের একটি অনুচ্ছেদে ('শাহীন শিক্ষা পরিবারের পক্ষ থেকে…'), বাকি খবরের সাথে মেশাবে না।";
}


/** Hostnames (without www.) found in a pasted list of URLs. */
function sb_beat_hosts($txt) {
    $out = array();
    if (preg_match_all('#https?://[^\s"\'<>,]+#iu', (string) $txt, $m)) {
        foreach ($m[0] as $u) {
            $h = strtolower((string) wp_parse_url($u, PHP_URL_HOST));
            $h = preg_replace('/^www\./', '', $h);
            if ($h !== '') {
                $out[$h] = true;
            }
        }
    }
    return array_keys($out);
}

/**
 * Link hygiene for AI articles: never link to the sites the owner wants to beat;
 * keep at most 2 outside links in the body (the "তথ্যসূত্র" list at the bottom may keep its own).
 */
function sb_host_is_beat($h, $beats) {
    foreach ((array) $beats as $b) {
        $b = preg_replace('/^www\./', '', strtolower((string) $b));
        if ($b === '' || $h === '') {
            continue;
        }
        if ($h === $b || substr($h, -strlen('.' . $b)) === '.' . $b || substr($b, -strlen('.' . $h)) === '.' . $h) {
            return true;   // same site, also en.site.com / site.com
        }
    }
    return false;
}

function sb_ref_clean($html, $beat_hosts) {
    $html = (string) $html;
    if (stripos($html, '<a ') === false) {
        return $html;
    }
    $own = preg_replace('/^www\./', '', strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST)));
    $split = preg_match('/<h[23][^>]*>[^<]*তথ্যসূত্র/u', $html, $mm, PREG_OFFSET_CAPTURE) ? $mm[0][1] : strlen($html);
    $parts = array(substr($html, 0, $split), substr($html, $split));
    foreach ($parts as $i => $part) {
        $parts[$i] = preg_replace_callback('#<a\s[^>]*href=["\']([^"\']*)["\'][^>]*>(.*?)</a>#isu', function ($m) use ($beat_hosts, $own, $i) {
            $h = preg_replace('/^www\./', '', strtolower((string) wp_parse_url($m[1], PHP_URL_HOST)));
            if ($h === '' || ($own !== '' && ($h === $own || substr($h, -strlen('.' . $own)) === '.' . $own))) {
                return $m[0];   // internal link (the site and its subdomains)
            }
            if ($i === 0 || sb_host_is_beat($h, $beat_hosts)) {
                return $m[2];   // no outside link inside the text, and never a competitor anywhere: plain text only
            }
            return $m[0];       // only the "তথ্যসূত্র" list at the end may link out
        }, $part);
    }
    return $parts[0] . $parts[1];
}

/**
 * Reader-ready body: no site names or links in the text, none of the AI's own talk about checking sources
 * ("যাচাই করা যায়নি", "প্রতিবেদনের সঙ্গে মিলেছে"), no repeated sentence or paragraph. Returns array(html, dropped[]).
 */
function sb_clean_body($html, $beats = array()) {
    $html = (string) $html;
    $drop = array();
    // 1) markdown links: "([site.com](https://...))" disappears, "[words](https://...)" keeps the words
    $html = preg_replace_callback('/(\(\s*)?\[([^\]\n]{1,160})\]\(\s*<?(?:https?:)?\/\/[^)\s>]+>?\s*\)(\s*\))?/u', function ($m) {
        $label = trim($m[2]);
        $o = isset($m[1]) ? $m[1] : '';
        $c = isset($m[3]) ? $m[3] : '';
        if (preg_match('/^(?:https?:\/\/)?(?:www\.)?(?:[a-z0-9-]+\.)+[a-z]{2,}(?:\/\S*)?$/iu', $label)) {
            return ($o !== '' && $c !== '') ? '' : $o . $c;
        }
        return $o . $label . $c;
    }, $html);
    // 2) "(site.com)" / "(www.site.com/page)" in brackets
    $html = preg_replace('/\s*\(\s*(?:https?:\/\/)?(?:www\.)?(?:[a-z0-9-]+\.)+[a-z]{2,}(?:\/[^\s)<]*)?\s*\)/iu', '', $html);
    // 3) sentence level: AI's own talk, repeats
    $meta = '/(যাচাই\s*করা\s*(যায়নি|হয়নি|সম্ভব\s*হয়নি)|সরাসরি\s*যাচাই|প্রকাশিত\s*(প্রতিবেদন|সংবাদ|রিপোর্ট)[^।]{0,40}(সঙ্গে|সাথে)[^।]{0,30}(মিল|মেল)|(প্রতিবেদন|সূত্র)[^।]{0,30}(সঙ্গে|সাথে)[^।]{0,20}(মিলেছে|মিলে যায়|মেলে)|(হিসেবে|হিসাবে)\s*ব্যবহার\s*করা\s*যাবে\s*না|আলাদা\s*(করে\s*)?রাখতে\s*হবে|ইন্টারনেটে\s*(খুঁজে|অনুসন্ধান))/u';
    $seen = array();
    $html = preg_replace_callback('#<(p|li)(\s[^>]*)?>(.*?)</\1>#isu', function ($m) use ($meta, &$seen, &$drop) {
        $sent = preg_split('/(?<=[।?!])\s+/u', trim($m[3]), -1, PREG_SPLIT_NO_EMPTY);
        $keep = array();
        foreach ($sent as $x) {
            $plain = trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags($x)));
            if ($plain === '') {
                continue;
            }
            if (mb_strpos($x, 'তথ্য দরকার') === false && preg_match($meta, $plain)) {
                if (count($drop) < 10) {
                    $drop[] = $plain;
                }
                continue;
            }
            $k = mb_strtolower($plain);
            if (mb_strlen($k) >= 25) {
                if (isset($seen[$k])) {
                    continue;   // same sentence again
                }
                $seen[$k] = true;
            }
            $keep[] = $x;
        }
        return $keep ? '<' . $m[1] . (isset($m[2]) ? $m[2] : '') . '>' . implode(' ', $keep) . '</' . $m[1] . '>' : '';
    }, $html);
    return array('html' => trim(preg_replace("/\n{3,}/", "\n\n", $html)), 'dropped' => $drop);
}


/** Credits for a real API call: read (prompt) + write (completion incl. thinking), from the model's $/1M-token prices (1 credit = $0.0002). */
function sb_usage_credits($model, $usage) {
    if (!is_array($usage) || empty($usage['prompt_tokens'])) {
        return array();
    }
    $id = sb_meter_model((string) $model);
    $r  = $id !== '' ? sb_model_rates($id) : null;
    if (!$r) {
        return array();
    }
    $in     = (int) $usage['prompt_tokens'];
    $cached = max(0, min($in, (int) (isset($usage['prompt_tokens_details']['cached_tokens']) ? $usage['prompt_tokens_details']['cached_tokens'] : 0)));
    $cp     = isset($r['cached']) ? (float) $r['cached'] : (float) $r['in'];
    $read   = (($in - $cached) * (float) $r['in'] + $cached * $cp) / 1000000 / 0.0002;
    $write  = ((int) (isset($usage['completion_tokens']) ? $usage['completion_tokens'] : 0)) * (float) $r['out'] / 1000000 / 0.0002;
    return array('read' => (int) ceil($read), 'write' => (int) ceil($write));
}


/** One-time: apply the recommended model setup (Terra for writing, Astra for strategy) to settings saved earlier. */
add_action('init', function () {
    if (get_option('sb_model_rec') === '1') {
        return;
    }
    $s = get_option('sb_settings', array());
    $s = is_array($s) ? $s : array();
    $s['model']         = 'gpt-6.1-terra';
    $s['model_article'] = 'gpt-6.1-terra';
    $s['model_plan']    = 'gpt-6-astra';
    update_option('sb_settings', $s);
    update_option('sb_model_rec', '1', false);
}, 6);


/** One-time: prices, billing names and model lists now live in code. Drop old saved overrides; move retired models to Terra. */
add_action('init', function () {
    if (get_option('sb_code_prices') === '1') {
        return;
    }
    $s = get_option('sb_settings', array());
    $s = is_array($s) ? $s : array();
    foreach (array_keys($s) as $k) {
        if (strpos($k, 'cost_') === 0 || in_array($k, array('model_prices', 'extra_models', 'bill_from', 'bill_to', 'bill_from_addr', 'bill_to_addr'), true)) {
            unset($s[$k]);
        }
    }
    $cat = sb_model_catalog();
    foreach (array('model', 'model_article', 'model_plan') as $k) {
        if (!empty($s[$k]) && !isset($cat[$s[$k]])) {
            $s[$k] = $k === 'model_plan' ? 'gpt-6-astra' : 'gpt-6.1-terra';
        }
    }
    update_option('sb_settings', $s);
    update_option('sb_code_prices', '1', false);
}, 7);


/**
 * House naming rule, enforced in code: the AI may never write just "শাহীন" / "Shaheen".
 * The group is "শাহীন শিক্ষা পরিবার" (Shaheen Education Family); the schools are "শাহীন স্কুল ও ক্যাডেট কোচিং".
 * Full names are left alone, and so is the Chairman's own name (…আমিন শাহীন / Amin Shaheen).
 */
function sb_brand_fix($t) {
    if (!is_string($t) || '' === $t || (false === mb_strpos($t, 'শাহীন') && false === stripos($t, 'shaheen'))) {
        return $t;
    }
    $t = preg_replace('/(?<![\p{L}\p{M}])(?<!আমিন )(?<!আমিন\x{00A0})শাহীন(ের|কে)?(?![\p{L}\p{M}]|\s*(?:শিক্ষা|স্কুল|ক্যাডেট|এডুকেশন|এন্ড|কোচিং|পরিবার|ফ্যামিলি|গ্রুপ))/u', 'শাহীন শিক্ষা পরিবার$1', $t);
    $t = preg_replace('/(?<![\p{L}\p{M}])(?<!Amin )Shaheen(\'s)?(?![\p{L}\p{M}]|\s+(?:Education|School|Cadet|Coaching|Family|and|&|Group))/u', 'Shaheen Education Family$1', $t);
    return $t;
}

function sb_brand_fix_deep($v) {
    if (is_string($v)) {
        return sb_brand_fix($v);
    }
    if (is_array($v)) {
        foreach ($v as $k => $x) {
            $v[$k] = sb_brand_fix_deep($x);
        }
    }
    return $v;
}
