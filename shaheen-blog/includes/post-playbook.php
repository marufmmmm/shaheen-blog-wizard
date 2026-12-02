<?php
/**
 * Post Playbook (পোস্ট প্লেবুক): every Page post gets a category and a ready "expected questions + answers" sheet,
 * made automatically by AI from the caption / image / link and from what the owner approved before.
 * The sheet is shown to the reply writer (sb_fbai_compose) as pre-prepared facts. The owner may check it, but nothing waits for him.
 * Options: sb_pb_cats (post id => category), sb_pb_sheets (post id => sheet).
 */
if (!defined('ABSPATH')) {
    exit;
}

function sb_pb_cats() {
    return array('বৃত্তির ফলাফল', 'বৃত্তি পরীক্ষা বিজ্ঞপ্তি', 'ভর্তি', 'ক্যাডেট কোচিং', 'নিয়োগ বিজ্ঞপ্তি', 'বই/পণ্য', 'ইভেন্ট/অনুষ্ঠান', 'নোটিশ/ছুটি', 'শিক্ষামূলক ভিডিও', 'ক্যাম্পাস/ছবি', 'অন্যান্য');
}

/** Flat price (USD, billed) of every playbook action. Editable in the playbook's advanced section. The bill shows only the plain action name. */
function sb_pb_fee_defaults() {
    return array('fetch' => 0.005, 'make' => 0.02, 'more' => 0.01, 'book' => 0.03, 'classify' => 0.01);
}
function sb_pb_fee_labels() {
    return array('fetch' => 'সর্বশেষ পোস্ট আনা', 'make' => 'পোস্টের প্রশ্ন-উত্তর প্রস্তুত', 'more' => 'পোস্টে আরও প্রশ্ন-উত্তর যোগ', 'book' => 'ধরন অনুযায়ী উত্তর-খাতা হালনাগাদ', 'classify' => 'পোস্ট ধরন অনুযায়ী সাজানো');
}
function sb_pb_fee($k) {
    $d = sb_pb_fee_defaults();
    $o = (array) get_option('sb_pb_fees', array());
    return isset($o[$k]) ? max(0.0, (float) $o[$k]) : (float) ($d[$k] ?? 0);
}
/** Action without an AI call (e.g. fetching posts): one plain ledger row at the flat price. */
function sb_pb_charge($k, $note = '') {
    $fee = sb_pb_fee($k);
    if ($fee <= 0 || !function_exists('sb_ledger_add')) {
        return;
    }
    $GLOBALS['sb_bill_override'] = $fee;
    $GLOBALS['sb_ledger_note']   = $note;
    sb_ledger_add(0, 'pb_' . $k, 1, 0, 0.0);
    unset($GLOBALS['sb_bill_override'], $GLOBALS['sb_ledger_note']);
}

/** One AI call that must answer with JSON. $fk = price key: the bill row is the flat price, the real cost is still recorded. */
function sb_pb_ai($system, $user, $max = 1200, $fk = 'make') {
    if (!function_exists('csa_claude')) {
        return new WP_Error('sb_pb', 'AI engine is not loaded.');
    }
    $key = function_exists('sb_fbai_pick_model') ? sb_fbai_pick_model() : 'gpt-terra';
    $GLOBALS['sb_bill_override'] = sb_pb_fee($fk);
    $res = csa_claude(array(array('role' => 'user', 'content' => $user)), $system, array('task' => 'chat', 'model_key' => $key, 'max_tokens' => $max, 'feature' => 'pb_' . $fk));
    if (is_wp_error($res) && 'gpt-terra' !== $key) {
        $res = csa_claude(array(array('role' => 'user', 'content' => $user)), $system, array('task' => 'chat', 'model_key' => 'gpt-terra', 'max_tokens' => $max, 'feature' => 'pb_' . $fk));
    }
    unset($GLOBALS['sb_bill_override']);
    if (is_wp_error($res)) {
        return $res;
    }
    $txt = '';
    foreach ((array) ($res['content'] ?? array()) as $b) {
        $txt .= (string) ($b['text'] ?? '');
    }
    if (preg_match('/[\[{].*[\]}]/su', $txt, $m) && null !== ($j = json_decode($m[0], true))) {
        return $j;
    }
    return new WP_Error('sb_pb', 'AI-র উত্তর বোঝা যায়নি');
}

function sb_pb_cat_norm($c) {
    $c = trim((string) $c);
    return in_array($c, sb_pb_cats(), true) ? $c : 'অন্যান্য';
}

/** Sort captions into categories, 20 at a time. $items: post id => caption. Returns post id => category. */
function sb_pb_classify($items) {
    $out = array();
    foreach (array_chunk($items, 20, true) as $chunk) {
        $lines = array();
        foreach ($chunk as $id => $cap) {
            $lines[] = $id . ' :: ' . mb_substr(preg_replace('/\s+/u', ' ', (string) $cap), 0, 280);
        }
        $j = sb_pb_ai('তুমি শাহীন শিক্ষা পরিবারের ফেসবুক পোস্টগুলোকে ক্যাটাগরিতে ভাগ করো। ক্যাটাগরি শুধু এগুলো: ' . implode(' | ', sb_pb_cats()) . '। আউটপুট শুধু JSON অবজেক্ট: {"পোস্টআইডি":"ক্যাটাগরি"}।', "প্রতিটি লাইন: পোস্টআইডি :: ক্যাপশন\n" . implode("\n", $lines), 1500, 'classify');
        if (is_wp_error($j) || !is_array($j)) {
            continue;
        }
        foreach ($chunk as $id => $cap) {
            if (isset($j[$id])) {
                $out[$id] = sb_pb_cat_norm($j[$id]);
            }
        }
    }
    return $out;
}

/** The sheet of one post (or null). */
function sb_pb_sheet($post_id) {
    $s = (array) get_option('sb_pb_sheets', array());
    return isset($s[$post_id]) && is_array($s[$post_id]) ? $s[$post_id] : null;
}

function sb_pb_cat_of($post_id) {
    $s = sb_pb_sheet($post_id);
    if ($s && !empty($s['cat'])) {
        return (string) $s['cat'];
    }
    $c = (array) get_option('sb_pb_cats', array());
    return isset($c[$post_id]) ? (string) $c[$post_id] : '';
}

/** Owner-approved answers (refs ok/edit) of posts in the same category. */
function sb_pb_cat_refs($cat, $n = 4, $skip_post = '') {
    if ('' === $cat) {
        return array();
    }
    $out = array();
    foreach (array_reverse((array) get_option('sb_fbai_refs', array())) as $r) {
        if (!in_array(($r['s'] ?? ''), array('ok', 'edit'), true) || empty($r['post']) || (string) $r['post'] === (string) $skip_post) {
            continue;
        }
        if (sb_pb_cat_of((string) $r['post']) === $cat) {
            $out[] = $r;
            if (count($out) >= $n) {
                break;
            }
        }
    }
    return $out;
}

/** Approved (checked/edited by the owner) Q&A of OTHER posts of the same category: what kind of questions such posts get. */
function sb_pb_cat_sheets($cat, $skip = '', $n = 8) {
    $out = array();
    if ('' === $cat) {
        return $out;
    }
    foreach ((array) get_option('sb_pb_sheets', array()) as $id => $s) {
        if ((string) $id === (string) $skip || 'ok' !== ($s['status'] ?? '') || ($s['cat'] ?? '') !== $cat) {
            continue;
        }
        foreach ((array) ($s['qa'] ?? array()) as $x) {
            if (count($out) < $n) {
                $out[] = $x;
            }
        }
    }
    return $out;
}

/** Make the sheet of one post: category + expected questions with answers. Stored as status "auto". */
function sb_pb_make($c, $tok, $post_id, $force = false) {
    $post_id = preg_replace('/[^\w_]/', '', (string) $post_id);
    if (!$force && sb_pb_sheet($post_id)) {
        return sb_pb_sheet($post_id);
    }
    if (!function_exists('sb_fbai_post_ctx')) {
        return null;
    }
    $ctx = sb_fbai_post_ctx($c, $tok, $post_id);
    $cap = trim((string) ($ctx['caption'] ?? ''));
    $sheets = (array) get_option('sb_pb_sheets', array());
    $keep = isset($sheets[$post_id]) ? $sheets[$post_id] : array();
    $sheet = array('cat' => 'অন্যান্য', 'qa' => array(), 't' => time(), 'status' => $keep['status'] ?? 'auto', 'cap' => mb_substr($cap, 0, 140), 'url' => (string) ($ctx['url'] ?? ''));
    if ('' !== $cap || !empty($ctx['media'])) {
        $u  = "--- পোস্টের ক্যাপশন ---\n" . mb_substr($cap, 0, 1800) . "\n";
        $u .= "--- ছবি/ভিডিওতে যা দেখা গেছে ---\n" . ('' !== (string) ($ctx['media'] ?? '') ? $ctx['media'] : '(কিছু জানা নেই)') . "\n";
        if (!empty($ctx['web'])) {
            $u .= "--- পোস্টের লিংকের তথ্য ---\n" . $ctx['web'] . "\n";
        }
        $hist = array();
        foreach (sb_pb_cat_refs(sb_pb_cat_of($post_id), 6, $post_id) as $r) {
            $hist[] = 'প্র: ' . mb_substr((string) $r['q'], 0, 160) . ' → উ: ' . mb_substr((string) $r['a'], 0, 260);
        }
        foreach (sb_pb_cat_sheets(sb_pb_cat_of($post_id), $post_id, 6) as $x) {
            $hist[] = 'প্র: ' . mb_substr((string) $x['q'], 0, 160) . ' → উ: ' . mb_substr((string) $x['a'], 0, 260);
        }
        $u .= $hist ? "--- আগে একই ধরনের পোস্টে মালিকের অনুমোদিত প্রশ্ন-উত্তর ---\n" . implode("\n", $hist) . "\n" : '';
        $j = sb_pb_ai('তুমি শাহীন শিক্ষা পরিবারের (শাহীন স্কুল ও ক্যাডেট কোচিং) ফেসবুক পেজের জন্য এই পোস্টে সম্ভাব্য প্রশ্ন আর তার উত্তর আগে থেকে লিখে রাখছ। নিয়ম: উত্তরে শুধু ক্যাপশন, ছবি/ভিডিও, লিংকের তথ্য ও আগের অনুমোদিত উত্তর থেকে তথ্য নাও; ফি, বেতন, দাম, তারিখ, সংখ্যা কখনো বানাবে না। যে প্রশ্নের তথ্য এখানে নেই তার উত্তর লিখবে না। বই/পণ্যের দাম ক্যাপশনে না থাকলে উত্তর: "দাম ও অর্ডারের জন্য ইনবক্সে বা হোয়াটসঅ্যাপে যোগাযোগ করুন: https://wa.me/8801622222111"। বৃত্তির ফলাফলের তারিখ/ফল কোন শাখার কবে—এসব সাইটের নোটিশ থেকে আসে, তাই ওগুলোর উত্তর লিখবে না। উত্তর সংক্ষিপ্ত (১-২ বাক্য), আন্তরিক, শুদ্ধ বাংলায়। সর্বোচ্চ ৬টি প্রশ্ন। ক্যাটাগরি শুধু এগুলো থেকে: ' . implode(' | ', sb_pb_cats()) . '। আউটপুট শুধু JSON: {"cat":"...","qa":[{"q":"...","a":"..."}]}', $u, 1600);
        if (is_array($j)) {
            $sheet['cat'] = sb_pb_cat_norm($j['cat'] ?? '');
            foreach ((array) ($j['qa'] ?? array()) as $x) {
                if (is_array($x) && '' !== trim((string) ($x['q'] ?? '')) && '' !== trim((string) ($x['a'] ?? ''))) {
                    $sheet['qa'][] = array('q' => mb_substr(trim((string) $x['q']), 0, 200), 'a' => mb_substr(trim((string) $x['a']), 0, 500));
                }
            }
            $sheet['qa'] = array_slice($sheet['qa'], 0, 6);
        }
    }
    $sheets[$post_id] = $sheet;
    uasort($sheets, function ($a, $b) { return (int) ($b['t'] ?? 0) <=> (int) ($a['t'] ?? 0); });
    update_option('sb_pb_sheets', array_slice($sheets, 0, 300, true), false);
    return $sheet;
}

/** Text block for the reply writer: this post's ready answers + the owner's approved answers of the same category. */
function sb_pb_prompt($post_id, $msg = '') {
    $post_id = preg_replace('/[^\w_]/', '', (string) $post_id);
    $s = sb_pb_sheet($post_id);
    if (!$s && '' !== $post_id && function_exists('sb_fbpub_pages')) {   // an older / boosted post that got its first comment: make its sheet now (once)
        $pg = (array) sb_fbpub_pages();
        $k  = (string) key($pg);
        if ('' !== $k && !empty($pg[$k]['token'])) {
            $s = sb_pb_make(sb_share_cfg(), (string) $pg[$k]['token'], $post_id);
        }
    }
    $cat = sb_pb_cat_of($post_id);
    $out = '';
    if ($s && !empty($s['qa']) && 'off' !== ($s['status'] ?? '') && 'বৃত্তির ফলাফল' !== $cat) {   // scholarship results are answered from the website notices (single source of truth)
        $out .= "\n--- এই পোস্টের জন্য আগে থেকে তৈরি প্রশ্ন-উত্তর (" . ('ok' === ($s['status'] ?? '') ? 'মালিক দেখে অনুমোদিত' : 'স্বয়ংক্রিয়ভাবে তৈরি') . ") ---\nকমেন্টের প্রশ্ন এর কোনোটির সাথে মিললে এই উত্তরের তথ্য ও ধরন অনুসরণ করো (শব্দ নিজের মতো সাজাও, তথ্য বদলাবে না)। না মিললে নিজে নিয়ম মেনে উত্তর দাও।\n";
        foreach ($s['qa'] as $x) {
            $out .= 'প্র: ' . $x['q'] . "\nউ: " . $x['a'] . "\n";
        }
    }
    if ('' !== $cat && 'বৃত্তির ফলাফল' !== $cat) {
        $bk = sb_pb_book($cat);
        if ($bk && !empty($bk['qa'])) {
            $qt = function_exists('sb_fbai_tokens') ? sb_fbai_tokens($msg) : array();
            $sc = array();
            foreach ($bk['qa'] as $i => $x) {
                if (preg_match('/[0-9০-৯]{8,}|ঠিকানা|রোড|সড়ক|বাসা-/u', $x['a'])) { continue; }   // phone numbers / addresses always come from the website branch list, never from old answers
                $xt  = function_exists('sb_fbai_tokens') ? sb_fbai_tokens($x['q'] . ' ' . $x['a']) : array();
                $sc[$i] = $qt && $xt ? count(array_intersect($qt, $xt)) / max(1, count(array_unique(array_merge($qt, $xt)))) : 0;
            }
            arsort($sc);
            $out .= "\n--- \"" . $cat . "\" ধরনের পোস্টের উত্তর-খাতা (ইতিহাস থেকে তৈরি; সবচেয়ে মিলগুলো) — প্রশ্ন মিললে এর তথ্য ও ধরন অনুসরণ করো; কিন্তু পোস্টের ক্যাপশনে বা কমেন্টে নির্দিষ্ট শাখা থাকলে (\"মিলে যাওয়া শাখা\" তালিকায় আছে) খাতার সাধারণ উত্তরের বদলে সেই শাখার ঠিকানা ও ফোন নম্বর দিয়ে উত্তর দাও ---\n";
            foreach (array_slice(array_keys($sc), 0, 6) as $i) {
                if ($sc[$i] <= 0 && $i > 2) { break; }
                $out .= 'প্র: ' . $bk['qa'][$i]['q'] . "\nউ: " . $bk['qa'][$i]['a'] . "\n";
            }
        }
    }
    if ('' !== $cat && 'বৃত্তির ফলাফল' !== $cat) {
        $hs = sb_pb_cat_sheets($cat, $post_id, 6);
        if ($hs) {
            $out .= "\n--- একই ধরনের (" . $cat . ") আগের পোস্টে মালিকের দেখা প্রশ্ন-উত্তর (প্রশ্নের ধরন ও উত্তরের ধাঁচ; তথ্য এই পোস্টের সাথে না মিললে নিও না) ---\n";
            foreach ($hs as $x) {
                $out .= 'প্র: ' . $x['q'] . "\nউ: " . $x['a'] . "\n";
            }
        }
    }
    if ('' !== $cat) {
        $h = sb_pb_cat_refs($cat, 3, $post_id);
        if ($h) {
            $out .= "\n--- একই ধরনের (" . $cat . ") আগের পোস্টে মালিকের অনুমোদিত উত্তর ---\n";
            foreach ($h as $r) {
                $out .= 'প্র: ' . mb_substr((string) $r['q'], 0, 160) . "\nউ: " . mb_substr((string) $r['a'], 0, 300) . "\n";
            }
        }
    }
    return $out;
}

/** Called from the auto-reply run: new posts (last 3 days) without a sheet get one. At most 2 per run. */
function sb_pb_scan($c, $tok, $posts, $t0) {
    $n = 0;
    foreach ((array) $posts as $post) {
        $id = (string) ($post['id'] ?? '');
        if ('' === $id || sb_pb_sheet($id) || strtotime((string) ($post['created_time'] ?? '')) < time() - 3 * DAY_IN_SECONDS) {
            continue;
        }
        if ($n >= 2 || time() - $t0 > 40) {
            break;
        }
        sb_pb_make($c, $tok, $id);
        $n++;
    }
}

/** Category answer book: up to 40 questions with the best answer, made from history. */
function sb_pb_book($cat) {
    $b = (array) get_option('sb_pb_books', array());
    return isset($b[$cat]) && is_array($b[$cat]) ? $b[$cat] : null;
}

/** Collect (question, page reply) pairs from the latest posts of a category, then let AI merge them with the existing book into <= 40 items. */
function sb_pb_build_book($cat, $max_posts = 20) {
    $pages = (array) sb_fbpub_pages();
    $pid   = (string) key($pages);
    if ('' === $pid) {
        return new WP_Error('sb_pb', 'Page not connected.');
    }
    $c    = sb_share_cfg();
    $tok  = (string) $pages[$pid]['token'];
    $cats = (array) get_option('sb_pb_cats', array());
    $ids  = array();
    foreach ($cats as $id => $ct) {
        if ($ct === $cat) { $ids[] = (string) $id; }
    }
    $ids   = array_slice($ids, 0, $max_posts);
    $pairs = array();
    $t0    = time();
    foreach ($ids as $id) {
        if (time() - $t0 > 70 || count($pairs) >= 100) { break; }
        $r = sb_share_graph($c, $id . '/comments', array('fields' => 'message,from,comments.limit(5){message,from}', 'filter' => 'toplevel', 'limit' => 50), $tok);
        if (is_wp_error($r)) { continue; }
        foreach ((array) ($r['data'] ?? array()) as $cm) {
            $q = trim((string) ($cm['message'] ?? ''));
            if (mb_strlen($q) < 6 || (string) ($cm['from']['id'] ?? '') === $pid) { continue; }
            if (function_exists('sb_fbai_social_reason') && '' !== sb_fbai_social_reason($q)) { continue; }
            foreach ((array) ($cm['comments']['data'] ?? array()) as $rp) {
                $a = trim((string) ($rp['message'] ?? ''));
                if ((string) ($rp['from']['id'] ?? '') === $pid && mb_strlen($a) > 15) {
                    $pairs[] = 'প্র: ' . mb_substr(preg_replace('/\s+/u', ' ', $q), 0, 160) . ' → উ: ' . mb_substr(preg_replace('/\s+/u', ' ', $a), 0, 240);
                    break;
                }
            }
        }
    }
    $old = sb_pb_book($cat);
    $oldt = '';
    foreach ((array) ($old['qa'] ?? array()) as $x) {
        $oldt .= 'প্র: ' . $x['q'] . ' → উ: ' . $x['a'] . "\n";
    }
    if (!$pairs && '' === $oldt) {
        return array('qa' => array(), 'n' => 0, 'pairs' => 0);
    }
    $j = sb_pb_ai('তুমি শাহীন শিক্ষা পরিবারের ফেসবুক পেজের "' . $cat . '" ধরনের পোস্টের উত্তর-খাতা বানাচ্ছ। নিচে (ক) বিদ্যমান খাতা (মালিকের ঠিক করা অংশ, এগুলো রাখো) ও (খ) আসল দর্শকের প্রশ্ন আর পেজের দেওয়া উত্তর। এগুলো থেকে সর্বোচ্চ ৪০টি আলাদা ধরনের প্রশ্ন ও সেরা উত্তর বানাও। নিয়ম: একই অর্থের প্রশ্ন একত্র করো, প্রশ্ন সাধারণ রূপে লেখো; উত্তরে কোনো ফোন নম্বর বা ঠিকানা রাখবে না (ওগুলো সবসময় ওয়েবসাইটের শাখা-তালিকা থেকে আসে; শাখা আছে কিনা ধরনের প্রশ্ন বাদ দাও); লিংক রাখা যায়; তারিখ বা চলতি ঘটনার ওপর নির্ভর করে এমন উত্তর বাদ দাও; ফি/দাম তখনই রাখো যখন পেজের উত্তরেই ছিল; শুদ্ধ বাংলা, ১-২ বাক্য। আউটপুট শুধু JSON: {"qa":[{"q":"...","a":"..."}]}', "(ক) বিদ্যমান খাতা:\n" . ('' !== $oldt ? $oldt : '(নেই)') . "\n(খ) ইতিহাস:\n" . implode("\n", $pairs), 3500, 'book');
    if (is_wp_error($j)) {
        return $j;
    }
    $qa = array();
    foreach ((array) ($j['qa'] ?? array()) as $x) {
        if (is_array($x) && '' !== trim((string) ($x['q'] ?? '')) && '' !== trim((string) ($x['a'] ?? ''))) {
            $qa[] = array('q' => mb_substr(trim((string) $x['q']), 0, 200), 'a' => mb_substr(trim((string) $x['a']), 0, 500));
        }
    }
    $qa    = array_slice($qa, 0, 40);
    $books = (array) get_option('sb_pb_books', array());
    $books[$cat] = array('qa' => $qa, 't' => time(), 'status' => $old['status'] ?? 'auto', 'posts' => count($ids), 'pairs' => count($pairs));
    update_option('sb_pb_books', $books, false);
    return array('qa' => $qa, 'n' => count($qa), 'pairs' => count($pairs));
}

add_action('wp_ajax_sb_pb_book', function () {   // build | save | del for one category book
    check_ajax_referer('sb_admin', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error('No permission.');
    }
    @set_time_limit(150);
    $cat = sb_pb_cat_norm((string) ($_POST['cat'] ?? ''));
    $act = (string) ($_POST['do'] ?? '');
    $bks = (array) get_option('sb_pb_books', array());
    if ('build' === $act) {
        $r = sb_pb_build_book($cat);
        is_wp_error($r) ? wp_send_json_error($r->get_error_message()) : wp_send_json_success($cat . ': ' . $r['n'] . 'টি প্রশ্ন-উত্তর (' . $r['pairs'] . 'টি আসল উত্তর থেকে)');
    }
    if ('add' === $act) {
        $q = sanitize_text_field(wp_unslash((string) ($_POST['q'] ?? '')));
        $a = sanitize_textarea_field(wp_unslash((string) ($_POST['a'] ?? '')));
        if ('' === $q || '' === $a) {
            wp_send_json_error('প্রশ্ন ও উত্তর দুটোই লিখুন।');
        }
        $b = isset($bks[$cat]) && is_array($bks[$cat]) ? $bks[$cat] : array('qa' => array(), 'posts' => 0, 'pairs' => 0);
        array_unshift($b['qa'], array('q' => mb_substr($q, 0, 200), 'a' => mb_substr($a, 0, 500)));
        $b['qa'] = array_slice($b['qa'], 0, 60);
        $b['t'] = time();
        $b['status'] = 'ok';
        $bks[$cat] = $b;
        update_option('sb_pb_books', $bks, false);
        wp_send_json_success('যোগ হয়েছে।');
    }
    if ('del' === $act) {
        unset($bks[$cat]);
        update_option('sb_pb_books', $bks, false);
        wp_send_json_success('মুছে ফেলা হয়েছে।');
    }
    if ('save' === $act) {
        $qa  = array();
        $cur = null;
        foreach (preg_split('/\R/u', wp_unslash((string) ($_POST['text'] ?? ''))) as $ln) {
            $ln = trim($ln);
            if (0 === strpos($ln, 'প্র:')) {
                $cur = trim(mb_substr($ln, 3));
            } elseif (0 === strpos($ln, 'উ:') && null !== $cur && '' !== $cur) {
                $qa[] = array('q' => sanitize_text_field($cur), 'a' => sanitize_textarea_field(trim(mb_substr($ln, 2))));
                $cur = null;
            }
        }
        $bks[$cat] = array('qa' => array_slice($qa, 0, 60), 't' => time(), 'status' => 'ok', 'posts' => (int) ($bks[$cat]['posts'] ?? 0), 'pairs' => (int) ($bks[$cat]['pairs'] ?? 0));
        update_option('sb_pb_books', $bks, false);
        wp_send_json_success('সেভ হয়েছে।');
    }
    wp_send_json_error('Unknown action.');
});

/* ---------- admin ---------- */

add_action('wp_ajax_sb_pb_backfill', function () {   // sort older posts into categories, 40 at a time (read-only: nothing is posted)
    check_ajax_referer('sb_admin', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error('No permission.');
    }
    @set_time_limit(120);
    $c     = sb_share_cfg();
    $after = sanitize_text_field((string) ($_POST['after'] ?? ''));
    $pages = (array) sb_fbpub_pages();
    $pid   = (string) key($pages);
    if ('' === $pid) {
        wp_send_json_error('Page not connected.');
    }
    $tok  = (string) $pages[$pid]['token'];
    $args = array('fields' => 'id,message,created_time', 'limit' => 40);
    if ('' !== $after) {
        $args['after'] = $after;
    }
    $p = sb_share_graph($c, $pid . '/published_posts', $args, $tok);
    if (is_wp_error($p)) {
        wp_send_json_error($p->get_error_message());
    }
    $cats  = (array) get_option('sb_pb_cats', array());
    $items = array();
    foreach ((array) ($p['data'] ?? array()) as $x) {
        $id = (string) ($x['id'] ?? '');
        if ('' !== $id && !isset($cats[$id]) && '' !== trim((string) ($x['message'] ?? ''))) {
            $items[$id] = (string) $x['message'];
        } elseif ('' !== $id && !isset($cats[$id])) {
            $cats[$id] = 'ক্যাম্পাস/ছবি';   // no caption: a picture post
        }
    }
    foreach (sb_pb_classify($items) as $id => $cat) {
        $cats[$id] = $cat;
    }
    update_option('sb_pb_cats', array_slice($cats, -1500, null, true), false);
    $next = (string) ($p['paging']['cursors']['after'] ?? '');
    wp_send_json_success(array('next' => empty($p['paging']['next']) ? '' : $next, 'total' => count($cats), 'counts' => array_count_values($cats)));
});

add_action('wp_ajax_sb_pb_sheet', function () {   // regen | del | save | ok
    check_ajax_referer('sb_admin', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error('No permission.');
    }
    $id  = preg_replace('/[^\w_]/', '', (string) ($_POST['post'] ?? ''));
    $act = (string) ($_POST['do'] ?? '');
    $sh  = (array) get_option('sb_pb_sheets', array());
    if ('' === $id) {
        wp_send_json_error('No post.');
    }
    if ('del' === $act) {
        unset($sh[$id]);
        update_option('sb_pb_sheets', $sh, false);
        wp_send_json_success('মুছে ফেলা হয়েছে।');
    }
    if ('regen' === $act) {
        $pages = (array) sb_fbpub_pages();
        $pid   = (string) key($pages);
        $r     = sb_pb_make(sb_share_cfg(), (string) $pages[$pid]['token'], $id, true);
        wp_send_json_success($r ? 'আবার তৈরি হয়েছে।' : 'তৈরি হয়নি।');
    }
    if ('add' === $act || 'cat' === $act) {   // owner adds a question by hand / changes the type of the post
        if (!isset($sh[$id])) {
            $sh[$id] = array('cat' => sb_pb_cat_of($id) ?: 'অন্যান্য', 'qa' => array(), 't' => time(), 'status' => 'ok', 'cap' => '', 'url' => '');
        }
        if ('cat' === $act) {
            $nc = sb_pb_cat_norm((string) ($_POST['cat'] ?? ''));
            $sh[$id]['cat'] = $nc;
            $cs = (array) get_option('sb_pb_cats', array());
            $cs[$id] = $nc;
            update_option('sb_pb_cats', $cs, false);
        } else {
            $q = sanitize_text_field(wp_unslash((string) ($_POST['q'] ?? '')));
            $a = sanitize_textarea_field(wp_unslash((string) ($_POST['a'] ?? '')));
            if ('' === $q || '' === $a) {
                wp_send_json_error('প্রশ্ন ও উত্তর দুটোই লিখুন।');
            }
            $sh[$id]['qa'][] = array('q' => mb_substr($q, 0, 200), 'a' => mb_substr($a, 0, 500));
            $sh[$id]['qa'] = array_slice($sh[$id]['qa'], -14);
            $sh[$id]['status'] = 'ok';
        }
        update_option('sb_pb_sheets', $sh, false);
        wp_send_json_success(sb_pb_card($id, (string) ($sh[$id]['cap'] ?? ''), (int) ($sh[$id]['t'] ?? 0), (string) ($sh[$id]['url'] ?? '')));
    }
    if (isset($sh[$id]) && 'ok' === $act) {
        $sh[$id]['status'] = 'ok';
        update_option('sb_pb_sheets', $sh, false);
        wp_send_json_success('অনুমোদিত।');
    }
    if (isset($sh[$id]) && 'save' === $act) {   // text: "প্র: …\nউ: …" pairs
        $qa = array();
        $cur = null;
        foreach (preg_split('/\R/u', wp_unslash((string) ($_POST['text'] ?? ''))) as $ln) {
            $ln = trim($ln);
            if (0 === strpos($ln, 'প্র:')) {
                $cur = trim(mb_substr($ln, 3));
            } elseif (0 === strpos($ln, 'উ:') && null !== $cur && '' !== $cur) {
                $qa[] = array('q' => sanitize_text_field($cur), 'a' => sanitize_textarea_field(trim(mb_substr($ln, 2))));
                $cur = null;
            }
        }
        $sh[$id]['qa'] = array_slice($qa, 0, 10);
        $sh[$id]['status'] = 'ok';
        update_option('sb_pb_sheets', $sh, false);
        wp_send_json_success('সেভ হয়েছে।');
    }
    wp_send_json_error('Unknown action.');
});

add_action('wp_ajax_sb_pb_latest', function () {   // bring the newest post(s) into the playbook right now
    check_ajax_referer('sb_admin', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error('No permission.');
    }
    @set_time_limit(150);
    $c     = sb_share_cfg();
    $pages = (array) sb_fbpub_pages();
    $pid   = (string) key($pages);
    if ('' === $pid) {
        wp_send_json_error('Page not connected.');
    }
    $tok = (string) $pages[$pid]['token'];
    $p   = sb_share_graph($c, $pid . '/published_posts', array('fields' => 'id,created_time', 'limit' => 3), $tok);
    if (is_wp_error($p)) {
        wp_send_json_error($p->get_error_message());
    }
    $n = 0;
    foreach ((array) ($p['data'] ?? array()) as $post) {
        $id = (string) ($post['id'] ?? '');
        if ('' !== $id && !sb_pb_sheet($id)) {
            sb_pb_make($c, $tok, $id);
            $n++;
        }
    }
    wp_send_json_success($n ? $n . 'টি নতুন পোস্টের প্রশ্ন-উত্তর তৈরি হয়েছে।' : 'সর্বশেষ পোস্টগুলোর শিট আগেই তৈরি আছে।');
});

/** Data of one post card: category, sheet, and the earlier Q&A of the same category (read-only). */
function sb_pb_card($id, $cap = '', $t = 0, $url = '') {
    $s   = sb_pb_sheet($id);
    $cat = sb_pb_cat_of($id);
    $bk  = '' !== $cat ? sb_pb_book($cat) : null;
    $old = array();
    foreach (sb_pb_cat_refs($cat, 6, $id) as $r) {
        $old[] = array('q' => mb_substr((string) $r['q'], 0, 160), 'a' => mb_substr((string) $r['a'], 0, 300));
    }
    foreach (sb_pb_cat_sheets($cat, $id, 6) as $x) {
        $old[] = array('q' => mb_substr((string) $x['q'], 0, 160), 'a' => mb_substr((string) $x['a'], 0, 300));
    }
    return array('id' => $id, 'cap' => mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $cap)), 0, 130), 't' => (int) $t, 'url' => $url, 'cat' => $cat, 'has' => (bool) $s, 'status' => (string) ($s['status'] ?? ''),
        'qa' => array_values((array) ($s['qa'] ?? array())), 'book' => $bk ? array_slice((array) $bk['qa'], 0, 15) : array(), 'bn' => $bk ? count((array) $bk['qa']) : 0, 'old' => $old);
}

add_action('wp_ajax_sb_pb_fees', function () {
    check_ajax_referer('sb_admin', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error('No permission.');
    }
    $o = array();
    foreach (array_keys(sb_pb_fee_defaults()) as $k) {
        if (isset($_POST['f_' . $k])) {
            $o[$k] = max(0.0, min(1.0, (float) $_POST['f_' . $k]));
        }
    }
    update_option('sb_pb_fees', $o, false);
    wp_send_json_success('ok');
});

add_action('wp_ajax_sb_pb_recent', function () {   // the newest N posts of the Page, each with its sheet (if any)
    check_ajax_referer('sb_admin', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error('No permission.');
    }
    @set_time_limit(60);
    $n     = max(1, min(10, (int) ($_POST['n'] ?? 5)));
    if (empty($_POST['auto'])) {
        sb_pb_charge('fetch', 'সর্বশেষ পোস্ট আনা');   // the page opening by itself is free; pressing the button is the action
    }
    $pages = (array) sb_fbpub_pages();
    $pid   = (string) key($pages);
    if ('' === $pid) {
        wp_send_json_error('Page not connected.');
    }
    $p = sb_share_graph(sb_share_cfg(), $pid . '/published_posts', array('fields' => 'id,message,created_time,permalink_url', 'limit' => $n), (string) $pages[$pid]['token']);
    if (is_wp_error($p)) {
        wp_send_json_error($p->get_error_message());
    }
    $out = array();
    foreach ((array) ($p['data'] ?? array()) as $x) {
        $id = (string) ($x['id'] ?? '');
        if ('' !== $id) {
            $out[] = sb_pb_card($id, (string) ($x['message'] ?? ''), (int) strtotime((string) ($x['created_time'] ?? '')), (string) ($x['permalink_url'] ?? ''));
        }
    }
    wp_send_json_success($out);
});

add_action('wp_ajax_sb_pb_make', function () {   // make (or remake) the sheet of one post with AI; nothing goes to Facebook
    check_ajax_referer('sb_admin', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error('No permission.');
    }
    @set_time_limit(120);
    $id    = preg_replace('/[^\w_]/', '', (string) ($_POST['post'] ?? ''));
    $pages = (array) sb_fbpub_pages();
    $pid   = (string) key($pages);
    if ('' === $id || '' === $pid) {
        wp_send_json_error('No post.');
    }
    $r = sb_pb_make(sb_share_cfg(), (string) $pages[$pid]['token'], $id, true);
    if (!$r) {
        wp_send_json_error('তৈরি হয়নি, আবার চাপুন।');
    }
    wp_send_json_success(sb_pb_card($id, (string) ($r['cap'] ?? ''), (int) ($r['t'] ?? 0), (string) ($r['url'] ?? '')));
});

add_action('wp_ajax_sb_pb_more', function () {   // ask AI for MORE questions + answers for one post, added to what is already there (never replaces)
    check_ajax_referer('sb_admin', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error('No permission.');
    }
    @set_time_limit(120);
    $id    = preg_replace('/[^\w_]/', '', (string) ($_POST['post'] ?? ''));
    $pages = (array) sb_fbpub_pages();
    $pid   = (string) key($pages);
    if ('' === $id || '' === $pid) {
        wp_send_json_error('No post.');
    }
    $tok = (string) $pages[$pid]['token'];
    $s   = sb_pb_sheet($id);
    if (!$s) {
        $s = sb_pb_make(sb_share_cfg(), $tok, $id);
    }
    if (!$s) {
        wp_send_json_error('পোস্টটি পড়া যায়নি।');
    }
    $ctx = sb_fbai_post_ctx(sb_share_cfg(), $tok, $id);
    $u   = "--- পোস্টের ক্যাপশন ---\n" . mb_substr((string) ($ctx['caption'] ?? ''), 0, 1800) . "\n--- ছবি/ভিডিওতে যা দেখা গেছে ---\n" . ('' !== (string) ($ctx['media'] ?? '') ? $ctx['media'] : '(কিছু জানা নেই)') . "\n";
    if (!empty($ctx['web'])) {
        $u .= "--- পোস্টের লিংকের তথ্য ---\n" . $ctx['web'] . "\n";
    }
    $have = '';
    foreach ((array) ($s['qa'] ?? array()) as $x) {
        $have .= 'প্র: ' . $x['q'] . "\n";
    }
    $hist = '';
    $bk   = sb_pb_book((string) ($s['cat'] ?? ''));
    foreach (array_slice((array) ($bk['qa'] ?? array()), 0, 15) as $x) {
        $hist .= 'প্র: ' . $x['q'] . "\n";
    }
    $u .= "--- এই পোস্টে আগে থেকেই আছে (এগুলো আবার লিখবে না) ---\n" . ('' !== $have ? $have : '(নেই)') . "--- আগে এই ধরনের পোস্টে দর্শকরা যা জিজ্ঞেস করেছে ---\n" . ('' !== $hist ? $hist : '(জানা নেই)');
    $j = sb_pb_ai('তুমি শাহীন শিক্ষা পরিবারের ফেসবুক পোস্টে আরও সম্ভাব্য প্রশ্ন ও উত্তর লিখছ। নিয়ম: তথ্য শুধু ক্যাপশন, ছবি/ভিডিও ও লিংক থেকে; ফি, দাম, তারিখ, সংখ্যা, ফোন, ঠিকানা বানাবে না; তথ্য না থাকলে সেই প্রশ্ন লিখবে না। বই/পণ্যের দাম ক্যাপশনে না থাকলে উত্তর: "দাম ও অর্ডারের জন্য ইনবক্সে বা হোয়াটসঅ্যাপে যোগাযোগ করুন: https://wa.me/8801622222111"। আগের প্রশ্নগুলোর সাথে মিলে এমন প্রশ্ন নয়, নতুন ধরনের ৩-৫টি। ১-২ বাক্য, আন্তরিক শুদ্ধ বাংলা। আউটপুট শুধু JSON: {"qa":[{"q":"...","a":"..."}]}', $u, 1400, 'more');
    if (is_wp_error($j)) {
        wp_send_json_error($j->get_error_message());
    }
    $sheets = (array) get_option('sb_pb_sheets', array());
    $qa     = (array) ($sheets[$id]['qa'] ?? array());
    $added  = 0;
    foreach ((array) ($j['qa'] ?? array()) as $x) {
        if (is_array($x) && '' !== trim((string) ($x['q'] ?? '')) && '' !== trim((string) ($x['a'] ?? '')) && count($qa) < 14) {
            $qa[] = array('q' => mb_substr(trim((string) $x['q']), 0, 200), 'a' => mb_substr(trim((string) $x['a']), 0, 500));
            $added++;
        }
    }
    $sheets[$id]['qa'] = $qa;
    update_option('sb_pb_sheets', $sheets, false);
    wp_send_json_success(sb_pb_card($id, (string) ($s['cap'] ?? ''), (int) ($s['t'] ?? 0), (string) ($s['url'] ?? '')));
});

add_action('wp_ajax_sb_pb_card', function () {   // refresh one card (after a history book was built)
    check_ajax_referer('sb_admin', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error('No permission.');
    }
    $id = preg_replace('/[^\w_]/', '', (string) ($_POST['post'] ?? ''));
    $s  = sb_pb_sheet($id);
    wp_send_json_success(sb_pb_card($id, (string) ($s['cap'] ?? ''), (int) ($s['t'] ?? 0), (string) ($s['url'] ?? '')));
});

add_action('wp_ajax_sb_pb_test', function () {   // preview only: the reply the AI would give to a sample comment on a post (nothing is posted)
    check_ajax_referer('sb_admin', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error('No permission.');
    }
    @set_time_limit(120);
    $post  = preg_replace('/[^\w_]/', '', (string) ($_POST['post'] ?? ''));
    $msg   = mb_substr(sanitize_textarea_field(wp_unslash((string) ($_POST['msg'] ?? ''))), 0, 600);
    $pages = (array) sb_fbpub_pages();
    $pid   = (string) key($pages);
    if ('' === $post || '' === $msg || '' === $pid) {
        wp_send_json_error('পোস্ট ও কমেন্ট দুটোই লাগবে।');
    }
    $r = sb_fbai_compose((string) $pages[$pid]['token'], $post, $msg, 'comment');
    if (is_wp_error($r)) {
        wp_send_json_error($r->get_error_message());
    }
    if (!empty($r['skip']) || '' === trim((string) ($r['reply'] ?? ''))) {
        wp_send_json_success('(উত্তর যাবে না — ' . (string) ($r['why'] ?? 'কারণ নেই') . ')');
    }
    wp_send_json_success((string) $r['reply']);
});

/** Per category: how many answered comments, last answer date (from the log of automatic replies). */
function sb_pb_cat_stats() {
    $st = array();
    foreach ((array) get_option('sb_fbai_refs', array()) as $r) {
        if (empty($r['post'])) { continue; }
        $c = sb_pb_cat_of((string) $r['post']);
        if ('' === $c) { continue; }
        $st[$c]['n'] = (int) ($st[$c]['n'] ?? 0) + 1;
        $st[$c]['t'] = max((int) ($st[$c]['t'] ?? 0), (int) ($r['t'] ?? 0));
    }
    return $st;
}

function sb_pb_panel() {
    $cats = (array) get_option('sb_pb_cats', array());
    $sh   = (array) get_option('sb_pb_sheets', array());
    $bks  = (array) get_option('sb_pb_books', array());
    $cnt  = array_count_values($cats);
    arsort($cnt);
    $stat  = sb_pb_cat_stats();
    $nonce = wp_create_nonce('sb_admin');
    ?>
    <details class="sb-pb" open style="margin:10px 0;border:1px solid #c3c4c7;padding:8px 12px;background:#fff">
        <summary><b>📚 পোস্ট প্লেবুক</b> — নতুন পোস্টে কী কী প্রশ্ন আসতে পারে ও কী উত্তর যাবে</summary>
        <p class="description" style="margin:6px 0"><b>আপনাকে কিছু অনুমোদন করতে হবে না।</b> নতুন পোস্ট দিলে AI নিজেই ক্যাটাগরি ঠিক করে ও সম্ভাব্য প্রশ্নের উত্তর লিখে রাখে। ফোন নম্বর ও ঠিকানা সবসময় ওয়েবসাইটের শাখা-তালিকা থেকে আসে। কিছু ভুল চোখে পড়লে শুধু তখনই নিচে ঠিক করুন।</p>

        <h4 style="margin:12px 0 4px">১) সর্বশেষ পোস্টে কী উত্তর যাবে</h4>
        <ol class="description" style="margin:4px 0 8px 18px">
            <li>ফেসবুকে পোস্ট দিন → নিচের <b>"সর্বশেষ পোস্ট আনুন"</b> চাপুন, পোস্টগুলো কার্ড হয়ে আসবে।</li>
            <li>যে পোস্টের কার্ডে <b>"✨ প্রশ্ন-উত্তর তৈরি করুন"</b> চাপলে AI সম্ভাব্য প্রশ্ন ও উত্তর বানাবে।</li>
            <li>দেখুন — ভুল থাকলে বদলান — <b>"✔ ঠিক আছে, সেভ"</b>। ব্যস।</li>
            <li>কার্ডের নিচে <b>"📖 এই ধরনের আগের প্রশ্ন-উত্তর"</b> আগে থেকেই জমা আছে; এগুলো নতুন করে বানাতে হবে না।</li>
        </ol>
        <p><select id="pb-n" style="vertical-align:middle"><option value="3">সর্বশেষ ৩টি</option><option value="5" selected>সর্বশেষ ৫টি</option><option value="10">সর্বশেষ ১০টি</option></select>
            <button type="button" class="button button-primary" id="pb-latest">🔄 সর্বশেষ পোস্ট আনুন</button> <span id="pb-lm" class="description">বিজ্ঞাপনে চলা ("Use existing post") পোস্টও এখানে আসে।</span></p>
        <div id="pb-cards"></div>
        <?php if ($sh) : ?>
        <div style="background:#f6f7f7;border:1px solid #dcdcde;padding:8px 10px;margin:6px 0">
            <b>🧪 পরীক্ষা করে দেখুন: এই পোস্টে এমন কমেন্ট এলে কী উত্তর যাবে?</b> <span class="description">(শুধু দেখায়, ফেসবুকে কিছু যায় না)</span><br>
            <select id="pt-post" style="max-width:100%;margin:4px 0"><?php foreach (array_slice($sh, 0, 30, true) as $id => $s0) { echo '<option value="' . esc_attr($id) . '">' . esc_html(wp_date('d M H:i', (int) ($s0['t'] ?? 0)) . ' · ' . ($s0['cat'] ?? '') . ' · ' . mb_substr((string) ($s0['cap'] ?? ''), 0, 60)) . '</option>'; } ?></select><br>
            <input type="text" id="pt-msg" style="width:100%;max-width:560px" placeholder="যেমন: খুলনা শাখার ঠিকানা কী? / ভর্তি করতে চাই / বইয়ের দাম কত?">
            <div style="margin:4px 0"><?php foreach (array('খুলনা শাখার ঠিকানা কী?', 'চট্টগ্রামে কয়টা ক্যাম্পাস?', 'ভর্তি করতে চাই', 'মাসিক খরচ কত?', 'বইয়ের দাম কত?', 'আমার এলাকায় শাখা আছে?') as $ex) { echo '<button type="button" class="button button-small pt-ex" style="margin:0 4px 4px 0">' . esc_html($ex) . '</button>'; } ?></div>
            <button type="button" class="button" id="pt-go">উত্তর দেখুন</button>
            <div id="pt-out" style="margin-top:6px;white-space:pre-wrap"></div>
        </div>
        <?php endif; ?>
        <details style="margin-top:8px"><summary>🗂 আগে তৈরি হওয়া শিটগুলো (সর্বশেষ ৩০টি)</summary>
        <?php if (!$sh) : ?><p class="description">এখনো কোনো পোস্টের শিট নেই।</p><?php endif; ?>
        <?php foreach (array_slice($sh, 0, 30, true) as $id => $s) :
            $res = 'বৃত্তির ফলাফল' === ($s['cat'] ?? ''); ?>
            <div style="border-top:1px solid #eee;padding:6px 0" data-pb="<?php echo esc_attr($id); ?>">
                <b><?php echo esc_html((string) ($s['cat'] ?? '')); ?></b> · <span class="description"><?php echo esc_html(wp_date('d M H:i', (int) ($s['t'] ?? 0))); ?></span><br>
                <span class="description"><?php echo esc_html((string) ($s['cap'] ?? '')); ?></span>
                <?php if ($res) : ?>
                    <p class="description" style="margin:4px 0">🎓 ফলাফলের পোস্ট: কমেন্টের উত্তর ওয়েবসাইটের নোটিশ থেকে যায় (শাখা, লিংক, তারিখ সহ) — এখানে আলাদা কিছু ঠিক করার নেই।</p>
                <?php elseif (empty($s['qa'])) : ?>
                    <p class="description" style="margin:4px 0">এই ধরনের পোস্টে সাধারণত প্রশ্ন আসে না; কমেন্ট এলে AI সাধারণ নিয়মে উত্তর দেবে।</p>
                <?php else : ?>
                    <textarea rows="4" style="width:100%;margin-top:4px"><?php foreach ((array) ($s['qa'] ?? array()) as $x) { echo esc_textarea('প্র: ' . $x['q'] . "\nউ: " . $x['a'] . "\n"); } ?></textarea>
                    <button type="button" class="button button-small pb-do" data-do="save">✎ ঠিক করে সেভ</button>
                    <button type="button" class="button button-small pb-do" data-do="regen">🔄 আবার তৈরি</button>
                    <button type="button" class="button button-small pb-do" data-do="del">🗑 মুছুন</button>
                    <span class="description pb-m"></span>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
        </details>

        <h4 style="margin:14px 0 4px">২) ধরন অনুযায়ী সারাংশ</h4>
        <p class="description" style="margin:2px 0 6px">কোন ধরনের পোস্টে কতগুলো কমেন্টের উত্তর গেছে। ৩ মাস বা এক বছর পরে কেউ কমেন্ট করলেও AI এই ইতিহাস ও ওয়েবসাইটের নোটিশ দেখে উত্তর দেয়।</p>
        <?php foreach ($cnt as $ct => $np) : $stt = $stat[$ct] ?? array(); ?>
            <p style="margin:2px 0">• <b><?php echo esc_html($ct); ?></b> — <?php echo esc_html((int) $np . 'টি পোস্ট' . (!empty($stt['n']) ? ' · ' . (int) $stt['n'] . 'টি কমেন্টের উত্তর গেছে (সর্বশেষ ' . wp_date('d M', (int) $stt['t']) . ')' : ' · সাধারণত প্রশ্ন আসে না')); ?></p>
        <?php endforeach; ?>

        <details style="margin-top:10px">
            <summary>⚙ বিশেষজ্ঞদের জন্য: ধরন অনুযায়ী উত্তর-খাতা ও পুরনো পোস্ট ভাগ করা (সাধারণত লাগে না)</summary>
            <?php
            global $wpdb;
            $mt = 0.0; $mn = 0;
            if (function_exists('sb_ledger_table')) {
                $rg = function_exists('sb_month_range') ? sb_month_range(wp_date('Y-m')) : array(strtotime('first day of this month'), time());
                $rw = $wpdb->get_row($wpdb->prepare('SELECT COUNT(*) n, COALESCE(SUM(bill_usd),0) s FROM ' . sb_ledger_table() . " WHERE t BETWEEN %d AND %d AND (feature LIKE 'pb\\_%%' OR feature LIKE 'agent\\_pb\\_%%')", $rg[0], $rg[1]), ARRAY_A);
                $mt = (float) ($rw['s'] ?? 0); $mn = (int) ($rw['n'] ?? 0);
            }
            ?>
            <div style="background:#f6f7f7;border:1px solid #dcdcde;padding:8px 10px;margin:6px 0">
                <b>💵 প্রতিটি কাজের বিলের দাম (USD)</b> <span class="description">— বিলে শুধু কাজের নাম দেখায়। এই মাসে এই কাজগুলোয় মোট <?php echo esc_html(function_exists('sb_fmt_usd') ? sb_fmt_usd($mt) : '$' . round($mt, 3)); ?> (<?php echo (int) $mn; ?>বার)।</span><br>
                <?php foreach (sb_pb_fee_labels() as $fk => $fl) : ?>
                    <label style="display:inline-block;margin:4px 12px 0 0"><?php echo esc_html($fl); ?>: <input type="number" step="0.001" min="0" class="pb-fee" data-k="<?php echo esc_attr($fk); ?>" value="<?php echo esc_attr((string) sb_pb_fee($fk)); ?>" style="width:80px"></label>
                <?php endforeach; ?>
                <br><button type="button" class="button button-small" id="pb-fee-save" style="margin-top:4px">সেভ</button> <span class="description" id="pb-fee-m"></span>
            </div>
            <p><button type="button" class="button" id="pb-fill">🗂 সর্বশেষ পোস্টগুলো ক্যাটাগরিতে ভাগ করুন</button> <span id="pb-st" class="description"><?php echo $cats ? esc_html(count($cats) . 'টি পোস্ট ভাগ করা আছে') : ''; ?></span></p>
            <p><button type="button" class="button" id="pb-books">📖 ইতিহাস থেকে সব উত্তর-খাতা হালনাগাদ করুন</button> <span id="pb-bst" class="description"></span></p>
            <?php foreach (sb_pb_cats() as $ct) : if ('বৃত্তির ফলাফল' === $ct || empty($cnt[$ct]) || empty($bks[$ct]['qa'])) { continue; } $bk = $bks[$ct]; ?>
                <details style="border-top:1px solid #eee;padding:4px 0" data-cat="<?php echo esc_attr($ct); ?>">
                    <summary>📖 <b><?php echo esc_html($ct); ?></b> — <?php echo esc_html(count((array) $bk['qa']) . 'টি প্রশ্ন-উত্তর'); ?></summary>
                    <textarea rows="10" style="width:100%"><?php foreach ((array) $bk['qa'] as $x) { echo esc_textarea('প্র: ' . $x['q'] . "\nউ: " . $x['a'] . "\n"); } ?></textarea>
                    <button type="button" class="button button-small pbk-do" data-do="build">🔄 হালনাগাদ</button>
                    <button type="button" class="button button-small pbk-do" data-do="save">✎ সেভ</button>
                    <button type="button" class="button button-small pbk-do" data-do="del">🗑 মুছুন</button>
                    <span class="description pbk-m"></span>
                </details>
            <?php endforeach; ?>
        </details>
    </details>
    <script>
    (function(){var N='<?php echo esc_js($nonce); ?>';
    function post(d){d.nonce=N;return fetch(ajaxurl,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams(d)}).then(function(r){return r.json();});}
    var lb=document.getElementById('pb-latest');
    var CATS=<?php echo wp_json_encode(sb_pb_cats()); ?>;
    function el(t,css,txt){var e=document.createElement(t);if(css){e.style.cssText=css;}if(txt!==undefined){e.textContent=txt;}return e;}
    function qaText(qa){return (qa||[]).map(function(x){return 'প্র: '+x.q+'\nউ: '+x.a;}).join('\n')+'\n';}
    function drawCard(box,p){box.textContent='';
      var h=el('div','color:#6b7280;font-size:12px',(p.t?new Date(p.t*1000).toLocaleString():'')+'  ·  ');
      var cs=el('select','max-width:180px;vertical-align:middle');cs.title='পোস্টের ধরন ভুল হলে এখান থেকে বদলান';
      var co=el('option','',p.cat?'':'ধরন: তৈরির সময় ঠিক হবে');co.value='';cs.appendChild(co);
      CATS.forEach(function(c){var o=el('option','',c);o.value=c;if(c===p.cat){o.selected=true;}cs.appendChild(o);});
      cs.onchange=function(){if(!cs.value){return;}post({action:'sb_pb_sheet','do':'cat',post:p.id,cat:cs.value}).then(function(x){if(x.success){var d=x.data;d.cap=p.cap;d.t=p.t;d.url=p.url;drawCard(box,d);}});};
      h.appendChild(cs);h.appendChild(document.createTextNode('  '));
      if(p.url){var a=el('a','','ফেসবুকে দেখুন ↗');a.href=p.url;a.target='_blank';a.rel='noopener';h.appendChild(a);}
      box.appendChild(h);box.appendChild(el('div','margin:3px 0;white-space:pre-wrap',p.cap||'(ক্যাপশন নেই — ছবি/ভিডিও পোস্ট)'));
      var msg=el('span','margin-left:6px;color:#646970');msg.className='description';
      if(p.cat==='বৃত্তির ফলাফল'){box.appendChild(el('p','margin:4px 0;color:#646970','🎓 ফলাফলের পোস্ট: কমেন্টের উত্তর ওয়েবসাইটের নোটিশ থেকে যায় (শাখা, লিংক, তারিখ সহ) — এখানে কিছু করার নেই।'));}
      else if(!p.has||!(p.qa&&p.qa.length)){
        var g=el('button','','✨ '+(p.has?'আবার তৈরি করুন':'প্রশ্ন-উত্তর তৈরি করুন'));g.className='button button-primary';
        g.onclick=function(){g.disabled=true;msg.textContent='⏳ AI লিখছে… (১ মিনিট পর্যন্ত লাগতে পারে)';
          post({action:'sb_pb_make',post:p.id}).then(function(x){if(x.success){var d=x.data;d.cap=p.cap;d.t=p.t;d.url=p.url;drawCard(box,d);}else{g.disabled=false;msg.textContent='❌ '+x.data;}}).catch(function(){g.disabled=false;msg.textContent='❌ সংযোগ ব্যর্থ, আবার চাপুন';});};
        if(p.has){box.appendChild(el('p','margin:4px 0;color:#646970','এই পোস্টে সাধারণত প্রশ্ন আসে না; কমেন্ট এলে AI সাধারণ নিয়মে উত্তর দেবে। চাইলে নিচের বাটনে আবার চেষ্টা করুন।'));}
        box.appendChild(g);box.appendChild(msg);}
      else{
        box.appendChild(el('div','margin-top:4px;font-weight:600',p.status==='ok'?'✔ আপনার দেখা ও সেভ করা':'🤖 AI-র তৈরি — দেখে নিন'));
        var ta=el('textarea','width:100%;margin-top:3px');ta.rows=Math.min(12,2+p.qa.length*2);ta.value=qaText(p.qa);box.appendChild(ta);
        var b1=el('button','','✔ ঠিক আছে, সেভ');b1.className='button button-primary';b1.style.marginRight='4px';
        b1.onclick=function(){b1.disabled=true;msg.textContent='⏳…';post({action:'sb_pb_sheet','do':'save',post:p.id,text:ta.value}).then(function(x){b1.disabled=false;msg.textContent=x.success?'✔ সেভ হয়েছে — এখন থেকে কমেন্টে এটা মানা হবে':'❌ '+x.data;});};
        var b2=el('button','','🔄 আবার তৈরি');b2.className='button';b2.style.marginRight='4px';
        b2.onclick=function(){if(b2.dataset.s!=='1'){b2.dataset.s='1';b2.textContent='⚠ নতুন করে লিখবে — আবার চাপুন';return;}b2.disabled=true;msg.textContent='⏳ AI লিখছে…';
          post({action:'sb_pb_make',post:p.id}).then(function(x){if(x.success){var d=x.data;d.cap=p.cap;d.t=p.t;d.url=p.url;drawCard(box,d);}else{b2.disabled=false;msg.textContent='❌ '+x.data;}});};
        var b3=el('button','','🗑 মুছুন');b3.className='button';
        b3.onclick=function(){if(b3.dataset.s!=='1'){b3.dataset.s='1';b3.textContent='⚠ নিশ্চিত?';return;}post({action:'sb_pb_sheet','do':'del',post:p.id}).then(function(x){if(x.success){p.has=false;p.qa=[];drawCard(box,p);}});};
        var b4=el('button','','➕ AI দিয়ে আরও প্রশ্ন-উত্তর তৈরি');b4.className='button';b4.style.marginLeft='4px';
        b4.onclick=function(){b4.disabled=true;msg.textContent='⏳ AI আরও লিখছে… (আগেরগুলো থাকবে)';
          post({action:'sb_pb_more',post:p.id}).then(function(x){if(x.success){var d=x.data;d.cap=p.cap;d.t=p.t;d.url=p.url;drawCard(box,d);}else{b4.disabled=false;msg.textContent='❌ '+x.data;}}).catch(function(){b4.disabled=false;msg.textContent='❌ সংযোগ ব্যর্থ, আবার চাপুন';});};
        box.appendChild(b1);box.appendChild(b2);box.appendChild(b4);box.appendChild(b3);box.appendChild(msg);}
      var ad=el('details','margin-top:8px');ad.appendChild(el('summary','cursor:pointer','➕ নিজে প্রশ্ন-উত্তর যোগ করুন (AI ছাড়াই)'));
      var aq=el('input','width:100%;margin-top:4px');aq.type='text';aq.placeholder='প্রশ্ন (যেমন: আবেদনের শেষ তারিখ কবে?)';
      var aa=el('textarea','width:100%;margin-top:4px');aa.rows=2;aa.placeholder='উত্তর';
      var am=el('span','margin-left:6px');am.className='description';
      function addTo(kind){if(!aq.value.trim()||!aa.value.trim()){am.textContent='প্রশ্ন ও উত্তর দুটোই লিখুন।';return;}am.textContent='⏳…';
        var req=kind==='post'?{action:'sb_pb_sheet','do':'add',post:p.id,q:aq.value,a:aa.value}:{action:'sb_pb_book','do':'add',cat:p.cat,q:aq.value,a:aa.value};
        post(req).then(function(x){if(!x.success){am.textContent='❌ '+x.data;return;}
          if(kind==='post'){var d=x.data;d.cap=p.cap;d.t=p.t;d.url=p.url;drawCard(box,d);}else{am.textContent='✔ '+x.data+' (এই ধরনের সব পোস্টে কাজে লাগবে)';aq.value='';aa.value='';}});}
      var ab1=el('button','','✔ এই পোস্টে যোগ করুন');ab1.className='button';ab1.style.marginRight='4px';ab1.onclick=function(){addTo('post');};
      ad.appendChild(aq);ad.appendChild(aa);ad.appendChild(ab1);
      if(p.cat){var ab2=el('button','','📖 এই ধরনের সব পোস্টের খাতায় যোগ করুন');ab2.className='button';ab2.onclick=function(){addTo('book');};ad.appendChild(ab2);}
      ad.appendChild(am);box.appendChild(ad);
      if(p.cat){
        var isRes=p.cat==='বৃত্তির ফলাফল';
        var dt=el('details','margin-top:8px;border-top:1px dashed #d1d5db;padding-top:6px');dt.open=!!((p.book||[]).length||(p.old||[]).length);
        dt.appendChild(el('summary','cursor:pointer;font-weight:600','📖 আগের শেখা থেকে: "'+p.cat+'" ধরনের পোস্টে সাধারণত কী কী প্রশ্ন আসে'+(p.bn?' ('+p.bn+'টি)':'')));
        dt.appendChild(el('p','margin:4px 0;color:#646970',isRes?'শুধু দেখার জন্য — ফলাফলের উত্তর ওয়েবসাইটের নোটিশ থেকেই যায়।':'এগুলো আগে থেকেই জমা আছে; AI কমেন্টের সময় নিজেই দেখে নেয়, নতুন করে বানানোর দরকার নেই।'));
        var items=(p.book||[]).concat(p.old||[]);
        if(!items.length){
          dt.appendChild(el('p','margin:4px 0','এই ধরনের খাতা এখনো বানানো হয়নি।'));
          var bb=el('button','','📖 ইতিহাস থেকে বের করুন');bb.className='button';var bm=el('span','margin-left:6px');bm.className='description';
          bb.onclick=function(){bb.disabled=true;bm.textContent='⏳ আগের কমেন্ট ও উত্তর পড়ছে… (২ মিনিট পর্যন্ত লাগতে পারে)';
            post({action:'sb_pb_book','do':'build',cat:p.cat}).then(function(x){if(!x.success){bb.disabled=false;bm.textContent='❌ '+x.data;return;}
              post({action:'sb_pb_card',post:p.id}).then(function(y){if(y.success){var d=y.data;d.cap=p.cap;d.t=p.t;d.url=p.url;drawCard(box,d);}});}).catch(function(){bb.disabled=false;bm.textContent='❌ সংযোগ ব্যর্থ, আবার চাপুন';});};
          dt.appendChild(bb);dt.appendChild(bm);}
        items.forEach(function(x){var r=el('div','border-top:1px solid #eee;padding:3px 0;white-space:pre-wrap');r.appendChild(el('b','','❓ '+x.q));if(!isRes||x.a){r.appendChild(el('div','','↳ '+x.a));}dt.appendChild(r);});
        box.appendChild(dt);}
    }
    function loadCards(auto){var b=document.getElementById('pb-latest'),m=document.getElementById('pb-lm'),C=document.getElementById('pb-cards');if(!b){return;}b.disabled=true;m.textContent='⏳ ফেসবুক থেকে আনছি…';
      post({action:'sb_pb_recent',n:document.getElementById('pb-n').value,auto:auto?1:0}).then(function(x){b.disabled=false;if(!x.success){m.textContent='❌ '+x.data;return;}
        m.textContent='✔ '+x.data.length+'টি পোস্ট এসেছে (নতুন থেকে পুরনো)';C.textContent='';
        x.data.forEach(function(p){var box=el('div','border:1px solid #d1d5db;border-radius:6px;padding:8px 10px;margin:8px 0;background:#fff');C.appendChild(box);drawCard(box,p);});
      }).catch(function(){b.disabled=false;m.textContent='❌ সংযোগ ব্যর্থ, আবার চাপুন';});}
    if(lb){lb.onclick=function(){loadCards(false);};loadCards(true);}
    document.querySelectorAll('.pt-ex').forEach(function(e){e.onclick=function(){document.getElementById('pt-msg').value=e.textContent;document.getElementById('pt-go').click();};});
    var tg=document.getElementById('pt-go');
    if(tg){tg.onclick=function(){var o=document.getElementById('pt-out');tg.disabled=true;o.textContent='⏳ উত্তর তৈরি হচ্ছে…';
      post({action:'sb_pb_test',post:document.getElementById('pt-post').value,msg:document.getElementById('pt-msg').value}).then(function(x){tg.disabled=false;o.textContent=x.success?'🤖 '+x.data:'❌ '+x.data;}).catch(function(){tg.disabled=false;o.textContent='❌ সংযোগ ব্যর্থ';});};}
    var fs=document.getElementById('pb-fee-save');
    if(fs){fs.onclick=function(){var d={action:'sb_pb_fees'};document.querySelectorAll('.pb-fee').forEach(function(i){d['f_'+i.dataset.k]=i.value;});post(d).then(function(x){document.getElementById('pb-fee-m').textContent=x.success?'✔ সেভ হয়েছে':'❌ '+x.data;});};}
    var f=document.getElementById('pb-fill');
    if(f){f.onclick=function(){var b=this,st=document.getElementById('pb-st'),after='',loops=0;b.disabled=true;
      (function step(){st.textContent='⏳ ভাগ হচ্ছে… ('+loops*40+'টি দেখা হয়েছে)';
        post({action:'sb_pb_backfill',after:after}).then(function(x){
          if(!x.success){b.disabled=false;st.textContent='❌ '+x.data;return;}
          loops++;after=x.data.next;
          if(after&&loops<25){step();}else{b.disabled=false;st.textContent='✔ '+x.data.total+'টি পোস্ট ভাগ করা হয়েছে';setTimeout(function(){location.reload();},1200);}
        }).catch(function(){b.disabled=false;st.textContent='❌ সংযোগ ব্যর্থ, আবার চাপুন (যা ভাগ হয়েছে তা সেভ আছে)';});})();};}
    document.querySelectorAll('.pbk-do').forEach(function(btn){btn.onclick=function(){var row=btn.closest('[data-cat]'),m=row.querySelector('.pbk-m');m.textContent='⏳…';
      post({action:'sb_pb_book','do':btn.dataset.do,cat:row.dataset.cat,text:row.querySelector('textarea').value}).then(function(x){m.textContent=x.success?'✔ '+x.data:'❌ '+x.data;if(x.success&&btn.dataset.do!=='save'){setTimeout(function(){location.reload();},1200);}}).catch(function(){m.textContent='❌ সংযোগ ব্যর্থ';});};});
    var bb=document.getElementById('pb-books');
    if(bb){bb.onclick=function(){var b=this,st=document.getElementById('pb-bst'),cats=<?php echo wp_json_encode(array_values(array_filter(sb_pb_cats(), function ($c) use ($cnt) { return 'বৃত্তির ফলাফল' !== $c && !empty($cnt[$c]); }))); ?>,i=0;b.disabled=true;
      (function next(){if(i>=cats.length){b.disabled=false;st.textContent='✔ শেষ';setTimeout(function(){location.reload();},1200);return;}
        var c=cats[i++];st.textContent='⏳ '+c+' ('+i+'/'+cats.length+')…';
        post({action:'sb_pb_book','do':'build',cat:c}).then(function(){next();}).catch(function(){next();});})();};}
    document.querySelectorAll('.pb-do').forEach(function(btn){btn.onclick=function(){var row=btn.closest('[data-pb]'),m=row.querySelector('.pb-m');m.textContent='⏳…';
      post({action:'sb_pb_sheet','do':btn.dataset.do,post:row.dataset.pb,text:row.querySelector('textarea').value}).then(function(x){m.textContent=x.success?'✔ '+x.data:'❌ '+x.data;if(x.success&&btn.dataset.do!=='save'){setTimeout(function(){location.reload();},900);}});};});
    })();
    </script>
    <?php
}
