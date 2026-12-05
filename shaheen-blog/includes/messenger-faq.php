<?php
/**
 * Messenger FAQ rules + lead log + twice-daily lead mail (v3.10.239).
 * Rule answers cost nothing (mode "rule"); everything else goes to the AI (mode "ai", ~0.005 USD estimated).
 */
if (!defined('ABSPATH')) {
    exit;
}

const SB_MF_AI_COST = 0.0035;   // flat charge per answered message, AI or rule
const SB_MF_CHECK_COST = 0.001;

function sb_mf_digits($s) {
    return strtr((string) $s, array('০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9'));
}

function sb_mf_has_salam($t) {
    return (bool) preg_match('/সালাম|assalam|asalam|salam|আসসালামু|slm|\bslm\b/iu', (string) $t);
}

/** Mark for a customer message: 🟢 admission/cadet, 📚 book, 📞 bulk, ⚠ complaint, ℹ other. */
function sb_mf_mark($t) {
    $d = sb_mf_digits($t);
    if (function_exists('sb_fbai_hold_reason') && '' !== sb_fbai_hold_reason($t)) {
        return '⚠';
    }
    if (sb_mf_is_bulk($t)) {
        return '📞';
    }
    if (preg_match('/বই|boi\b|(?<![a-z])book|(?<!ফেস)বুক|স্টোর|(?<![a-z])store/iu', $t)) {
        return '📚';
    }
    if (preg_match('/ভর্তি|vorti|bhorti|admission|ক্যাডেট|cadet|কোচিং|coaching|বেতন|খরচ|\bfee\b|বৃত্তি|britti|scholarship/iu', $t)) {
        return '🟢';
    }
    return 'ℹ';
}

function sb_mf_is_bulk($t) {
    $d = sb_mf_digits($t);
    if (preg_match('/বাল্ক|পাইকারি|bulk|wholesale/iu', $t)) {
        return true;
    }
    if (preg_match('/বই|boi|book/iu', $t) && (preg_match('/(?<!\d)([4-9]|\d{2,})\s*(টি|টা|পিস|copy|কপি|টি করে)?\s*(বই|boi|book)/iu', $d) || preg_match('/(?<!\d)([2-9]|\d{2,})\s*সেট/u', $d))) {
        return true;
    }
    return false;
}

/** Branches named in the text, as [name, phones[]]. */
function sb_mf_branches($msg, $byd = false) {
    $out = array();
    if (!function_exists('csa_br_list')) {
        return $out;
    }
    $low = mb_strtolower($msg);
    foreach (csa_br_list() as $b) {
        $n = mb_strtolower(trim(preg_replace('/\s*(শাখা|ক্যাম্পাস|ক্যাম্পাস-?[\d০-৯]*|branch|campus)\s*$/iu', '', trim(wp_strip_all_tags((string) ($b['name'] ?? ''))))));
        $dn = mb_strtolower(trim((string) ($b['district'] ?? '')));
        $hit = (mb_strlen($n) >= 3 && false !== mb_strpos($low, $n)) || ($byd && mb_strlen($dn) >= 3 && false !== mb_strpos($low, $dn));
        if (!$hit) {
            continue;
        }
        $ph = $b['phones'] ?? array();
        $ph = is_array($ph) ? array_values(array_filter($ph)) : array_filter(array(trim((string) $ph)));
        $type = (string) ($b['type'] ?? 'main');
        $out[] = array('name' => trim(wp_strip_all_tags((string) $b['name'])) . ('islamic' === $type ? ' (ইসলামিক স্কুল)' : ('english' === $type ? ' (ইংলিশ ভার্সন)' : '')), 'phones' => $ph, 'addr' => trim(wp_strip_all_tags((string) ($b['addr'] ?? ''))));
    }
    return array_slice($out, 0, 3);
}

/**
 * Fixed answers. Returns null (let the AI answer), array('skip'=>true,...) (stay silent) or array('reply','mark','mode'=>'rule').
 * $comment: the chat was started by a comment — only lead-level questions are answered there.
 */
function sb_mf_rule($msg, $comment = false, $hl = array()) {
    $m   = trim((string) $msg);
    $low = mb_strtolower($m);
    $d   = sb_mf_digits($low);
    $ongoing = false;   // the Page already spoke in this chat: no second salam
    foreach ((array) $hl as $x) { if ('P' === $x[0]) { $ongoing = true; } }
    $pre = $ongoing ? '' : (sb_mf_has_salam($m) ? 'ওয়ালাইকুম আসসালাম। ' : 'আসসালামু আলাইকুম। ');

    if (!$comment && mb_strlen($m) < 25 && preg_match('/^[\s\p{P}\p{S}]*(ok|okay|ওকে|আচ্ছা|ঠিক আছে|জি|জ্বি|আচ্ছা ঠিক আছে|ধন্যবাদ|thanks|thank you|thik ache|accha)[\s\p{P}\p{S}]*$/iu', $m)) {   // acknowledgement: close politely, no new question
        return array('reply' => 'ধন্যবাদ। বিস্তারিত জানতে ওয়েবসাইট দেখুন: https://shaheen.edu.bd', 'mark' => 'ℹ', 'mode' => 'rule');
    }
    if (mb_strlen($m) < 45) {   // only greeting / thanks / dua
        $core = trim(preg_replace('/\s+/u', ' ', preg_replace('/[\p{P}\p{S}]+/u', ' ', $low)));
        $core = trim(preg_replace('/আসসালামু\s*আলাইকুম|assalamu\s*alaikum|assalamualaikum|asalamualaikum|ওয়ালাইকুম\s*আসসালাম|সালাম|salam|ধন্যবাদ|thanks|thank you|জাযাকাল্লাহ|জাজাকাল্লাহ|আলহামদুলিল্লাহ|মাশাআল্লাহ|আল্লাহ হাফেজ|দোয়া|ভাইয়া|আপু|ম্যাম|স্যার|sir|okay|ঠিক আছে|ইনশাআল্লাহ|আমিন|hlw|hello|\\bhi\\b|hey|হ্যালো|হাই/u', ' ', $core));
        if (mb_strlen(trim($core)) < 3) {
            if ($comment) {
                return array('skip' => true, 'why' => 'কমেন্ট থেকে আসা শুধু সালাম/ধন্যবাদ — উত্তর নয়', 'mark' => 'ℹ');
            }
            if (preg_match('/ধন্যবাদ|thanks|thank you|জাযাকাল্লাহ|জাজাকাল্লাহ|দোয়া|আলহামদুলিল্লাহ|মাশাআল্লাহ|ইনশাআল্লাহ|আমিন/iu', $low)) {
                return array('reply' => 'আপনাকেও ধন্যবাদ। শাহীন স্কুল ও ক্যাডেট কোচিংয়ের সাথে থাকার জন্য কৃতজ্ঞ। আল্লাহ হাফেজ।', 'mark' => 'ℹ', 'mode' => 'rule');
            }
            return array('reply' => (sb_mf_has_salam($m) ? 'ওয়ালাইকুম আসসালাম' : 'আসসালামু আলাইকুম') . '। শাহীন স্কুল ও ক্যাডেট কোচিংয়ে স্বাগতম। আপনি কী জানতে চান?', 'mark' => 'ℹ', 'mode' => 'rule');
        }
    }

    // continuity: we asked for order details earlier in this chat -> collect them step by step
    $asked = false; $cust = '';
    foreach ($hl as $x) {
        if ('P' === $x[0] && false !== mb_strpos($x[1], 'অর্ডারের জন্য জানান')) { $asked = true; $cust = ''; }
        elseif ($asked && 'C' === $x[0]) { $cust .= ' ' . $x[1]; }
    }
    if ($asked && !$comment && '' !== trim($cust)) {
        $dd = preg_replace('/[\s\-]/', '', sb_mf_digits($cust));
        $miss = array();
        if (!preg_match('/(?<!\d)01[3-9]\d{8}(?!\d)/', $dd)) { $miss[] = 'মোবাইল নম্বর'; }
        if (!preg_match('/ঠিকানা|বাড়ি|রোড|গ্রাম|থানা|উপজেলা|জেলা|পোস্ট|মহল্লা|এলাকা|road|house|village|thana/iu', $cust) && mb_strlen($cust) < 60) { $miss[] = 'পূর্ণ ঠিকানা'; }
        if (!preg_match('/কুরিয়ার|সুন্দরবন|পাঠাও|রেডএক্স|স্টেডফাস্ট|পেপারফ্লাই|sundarban|redx|steadfast|paperfly|pathao|courier/iu', $cust)) { $miss[] = 'কোন কুরিয়ারে নিতে সুবিধা'; }
        if ($miss) {
            return array('reply' => 'ধন্যবাদ। অর্ডারের জন্য এখনো জানাতে হবে: ' . implode(', ', $miss) . '।', 'mark' => '📚', 'mode' => 'rule');
        }
        return array('reply' => 'ধন্যবাদ, আপনার অর্ডারের তথ্য পেয়েছি। আমাদের প্রতিনিধি শীঘ্রই যোগাযোগ করে অর্ডার নিশ্চিত করবেন।', 'mark' => '📚', 'mode' => 'rule');
    }
    // continuity: we asked for a branch (admission / fee) and the customer just named it
    if (!$comment && $hl) {
        $lastp = '';
        foreach (array_reverse($hl) as $x) { if ('P' === $x[0]) { $lastp = $x[1]; break; } }
        if ('' !== $lastp && false !== mb_strpos($lastp, 'কোন শাখা সম্পর্কে জানতে চান') && mb_strlen($m) < 60) {
            $hits = sb_mf_branches($m, true);
            if ($hits) {
                $lines = array();
                foreach ($hits as $h) { $lines[] = $h['name'] . ' শাখার মোবাইল: ' . ($h['phones'] ? implode(', ', $h['phones']) : '০১৬২২-২২২১১১'); }
                return array('reply' => "ভর্তি ও বেতনের তথ্য শাখাভেদে আলাদা।\n" . implode("\n", $lines) . "\nদয়া করে শাখায় যোগাযোগ করুন।", 'mark' => '🟢', 'mode' => 'rule');
            }
        }
    }

    if (preg_match('/ইংলিশ\s*ভার্সন|ইংলিশ\s*ভার্শন|english\s*version|ইংরেজি\s*ভার্সন/iu', $low) && !preg_match('/বই|boi\b|book|রেজাল্ট|result|ফলাফল/iu', $low)) {
        $lines = array();
        if (function_exists('csa_br_list')) {
            foreach (csa_br_list() as $b) {
                if ('english' === ($b['type'] ?? '')) {
                    $ph = $b['phones'] ?? array();
                    $ph = is_array($ph) ? array_values(array_filter($ph)) : array_filter(array(trim((string) $ph)));
                    $lines[] = trim(wp_strip_all_tags((string) $b['name'])) . (!empty($b['addr']) ? ' — ' . trim(wp_strip_all_tags((string) $b['addr'])) : '') . ($ph ? ' | মোবাইল: ' . implode(', ', $ph) : '');
                }
            }
        }
        $r = $pre . 'আমাদের ইংলিশ ভার্সন শুধু টাঙ্গাইলে রয়েছে, অন্য শাখায় ইংলিশ ভার্সন নেই।';
        if ($lines) {
            $r .= "\n" . implode("\n", array_slice($lines, 0, 2));
        }
        return array('reply' => $r . "\nবিস্তারিত জানতে ওয়েবসাইট: https://shaheen.edu.bd/branch/", 'mark' => '🟢', 'mode' => 'rule');
    }
    if (preg_match('/বই|boi\b|(?<![a-z])book|(?<!ফেস)বুক|স্টোর|(?<![a-z])store/iu', $low)) {
        if (sb_mf_is_bulk($m)) {
            return array('reply' => $pre . 'বেশি পরিমাণের অর্ডারে ডেলিভারি চার্জ কল করে জানানো হবে। আপনার নাম, মোবাইল নম্বর এবং কোন বই কতটি লাগবে জানালে আমাদের প্রতিনিধি যোগাযোগ করবেন।', 'mark' => '📞', 'mode' => 'rule');
        }
        $r = $pre . 'বইগুলোর নাম ও দাম আমাদের অনলাইন স্টোরে পাবেন: https://store.shaheen.edu.bd । ক্যাশ অন ডেলিভারি — কুরিয়ার চার্জ ঢাকার ভেতরে ৮০ টাকা, ঢাকার বাইরে ১২০ টাকা।';
        if (preg_match('/কিন|অর্ডার|order|নিব|নিতে|চাই|পেতে|\bchai\b|nite|nibo/iu', $low)) {
            $r .= ' অর্ডারের জন্য জানান: ১) কোন বই ২) আপনার নাম ৩) পূর্ণ ঠিকানা ৪) মোবাইল নম্বর, আর কোন কুরিয়ারে নিতে সুবিধা।';
        }
        return array('reply' => $r, 'mark' => '📚', 'mode' => 'rule');
    }

    $locw = (bool) preg_match('/আছে|\bache\b|কোথায়|kothay|ঠিকানা|address|শাখা|branch|এলাকা|জেলা/iu', $low);
    if ($locw && !preg_match('/বই|boi\b|book|ভর্তি|vorti|বেতন|\bfee\b|রেজাল্ট|result|ফলাফল|কখন|kobe|kokhon|বৃত্তি|britti|পরীক্ষা/iu', $low)) {
        $hits = sb_mf_branches($m, true);
        if ($hits) {
            $lines = array();
            foreach ($hits as $h) {
                $lines[] = $h['name'] . ($h['addr'] ? ' — ' . $h['addr'] : '') . ' | মোবাইল: ' . ($h['phones'] ? implode(', ', $h['phones']) : '০১৬২২-২২২১১১');
            }
            return array('reply' => $pre . "জি, শাহীন স্কুল ও ক্যাডেট কোচিংয়ের শাখা রয়েছে:\n" . implode("\n", $lines) . "\nসব শাখা: https://shaheen.edu.bd/branch/", 'mark' => '🟢', 'mode' => 'rule');
        }
        return null;   // place not found by name: the AI reads the whole branch list
    }

    // someone OFFERING a service / asking for work with us (photographer, designer, agency...): not an admission question -> point to the corporate contact, never the fee answer
    if (!$comment && preg_match('/ফটোগ্রাফ|ভিডিওগ্রাফ|ফটোগ্রাফি|ভিডিওগ্রাফি|ডিজাইনার|গ্রাফিক|ভিডিও\s*এডিট|ওয়েবসাইট\s*(বানা|তৈরি|ডেভেলপ)|ডিজিটাল\s*মার্কেটিং|এজেন্সি|স্পন্সর|photograph|videograph|designer|agency|marketing|sponsor/iu', $low) && preg_match('/কাজ\s*(করি|করতে|করার)|সার্ভিস|সেবা|প্রস্তাব|পোর্টফোলিও|portfolio|আগ্রহী|সুযোগ\s*দিলে|সহযোগিতা|offer|proposal|work\s*with/iu', $low) && !preg_match('/ভর্তি|admission|বেতন|রেজাল্ট|ফলাফল|বৃত্তি/iu', $low)) {
        return array('reply' => $pre . 'আপনার আগ্রহের জন্য ধন্যবাদ। আমরা একটি শিক্ষা প্রতিষ্ঠান (শাহীন শিক্ষা পরিবার)। আপনার পোর্টফোলিও ও যোগাযোগের তথ্যসহ আমাদের ইমেইলে পাঠান: corporate@shaheen.edu.bd। অথবা হেল্পলাইনে যোগাযোগ করুন: ০১৬২২-২২২১১১। প্রয়োজন মনে করলে সংশ্লিষ্ট বিভাগ আপনার সাথে যোগাযোগ করবে। ধন্যবাদ!', 'mark' => '📞', 'mode' => 'rule');
    }

    if (preg_match('/ক্যাডেট|cadet|কোচিং|coaching/iu', $low) && !preg_match('/ভর্তি|vorti|bhorti|admission|বেতন|(?<![\p{L}\p{M}])ফি(?![\p{L}\p{M}])|খরচ|result|রেজাল্ট|ফলাফল/iu', $low)) {
        return array('reply' => $pre . 'আমাদের অনলাইন ক্যাডেট কোচিংয়ে প্রি-ক্যাডেট (ক্লাস ৫) ও ক্যাডেট (ক্লাস ৬) ব্যাচ রয়েছে। বিস্তারিত দেখুন: https://shaheen.edu.bd/cadet-online/ । আপনার প্রশ্ন বা জানার থাকলে হোয়াটসঅ্যাপ করুন: ০১৩৩৪-৯৩৩৩০০ / ০১৭২২-৪৩৫১৫৫', 'mark' => '🟢', 'mode' => 'rule');
    }

    if (preg_match('/ভর্তি|vorti|bhorti|admission|বেতন|বেতনের|\bfee\b|(?<![\p{L}\p{M}])ফি(?![\p{L}\p{M}])|খরচ|beton|kharoch/iu', $low)) {
        $hits = sb_mf_branches($m);
        if ($hits) {
            $lines = array();
            foreach ($hits as $h) {
                $lines[] = $h['name'] . ' শাখার মোবাইল: ' . ($h['phones'] ? implode(', ', $h['phones']) : '০১৬২২-২২২১১১');
            }
            return array('reply' => $pre . "ভর্তি ও বেতনের তথ্য শাখাভেদে আলাদা।\n" . implode("\n", $lines) . "\nদয়া করে শাখায় যোগাযোগ করুন।", 'mark' => '🟢', 'mode' => 'rule');
        }
        return array('reply' => $pre . 'ভর্তি ও বেতনের তথ্য শাখাভেদে আলাদা। কোন শাখা সম্পর্কে জানতে চান, জানালে সেই শাখার মোবাইল নম্বর দিয়ে দেবো। অথবা আপনার নিকটবর্তী শাখা দেখুন: https://shaheen.edu.bd/branch/', 'mark' => '🟢', 'mode' => 'rule');
    }

    if (!$comment && preg_match('/(?<!\d)01[3-9]\d{8}(?!\d)/', preg_replace('/[\s\-]/', '', $d))) {   // customer left a number
        return array('reply' => 'ধন্যবাদ, আপনার তথ্য পেয়েছি। আমাদের প্রতিনিধি শীঘ্রই যোগাযোগ করবেন।', 'mark' => '📚', 'mode' => 'rule');
    }
    return null;
}

/** Safe answer when the AI gave nothing for a where-is-the-branch question. */
function sb_mf_fallback($msg) {
    if (preg_match('/আছে|\bache\b|কোথায়|kothay|ঠিকানা|address|শাখা|branch|যোগাযোগ|jogajog/iu', (string) $msg)) {
        return 'আসসালামু আলাইকুম। আপনার নিকটবর্তী শাখা দেখতে: https://shaheen.edu.bd/branch/ । সরাসরি জানতে হটলাইন: ০১৬২২-২২২১১১';
    }
    return '';
}

/** The post this person commented on (from our own comment-reply log, last 7 days), so a chat that started from a comment keeps its context. */
function sb_mf_post_for($name) {
    if ('' === trim((string) $name)) {
        return '';
    }
    foreach (array_reverse((array) get_option('sb_fbai_refs', array())) as $r) {
        if (($r['from'] ?? '') === $name && !empty($r['post']) && (int) ($r['t'] ?? 0) > time() - 7 * DAY_IN_SECONDS && 0 !== strpos((string) ($r['q'] ?? ''), '[মেসেঞ্জার]')) {
            return (string) $r['post'];
        }
    }
    return '';
}

function sb_mf_cost_today() {
    $t = 0.0;
    $day = wp_date('Y-m-d');
    foreach ((array) get_option('sb_mf_log', array()) as $e) {
        if (wp_date('Y-m-d', (int) ($e['u'] ?? 0)) === $day) {
            $t += (float) ($e['cost'] ?? 0);
        }
    }
    return $t;
}

/** Free fact check: every link must be on our own sites and every phone number one we know. */
function sb_mf_facts_ok($reply) {
    preg_match_all('~https?://[^\s]+~u', (string) $reply, $m);
    foreach ($m[0] as $u) {
        $h = (string) wp_parse_url(rtrim($u, '।.,)'), PHP_URL_HOST);
        if (!preg_match('/(^|\.)shaheen\.edu\.bd$/i', $h)) {
            return 'অচেনা লিংক: ' . $h;
        }
    }
    $known = array('01622222111', '01334933300', '01722435155', '01752323984');
    if (function_exists('csa_br_list')) {
        foreach (csa_br_list() as $b) {
            $ph = $b['phones'] ?? array();
            foreach ((array) $ph as $x) {
                $known[] = preg_replace('/\D/', '', sb_mf_digits((string) $x));
            }
        }
    }
    $d = preg_replace('/[\s\-]/', '', sb_mf_digits((string) $reply));
    preg_match_all('/01[3-9]\d{8,9}/', $d, $pm);
    foreach ($pm[0] as $n) {
        $ok = false;
        foreach ($known as $k) {
            if ('' !== $k && (false !== strpos($k, $n) || false !== strpos($n, $k))) { $ok = true; break; }
        }
        if (!$ok) {
            return 'অচেনা নম্বর';
        }
    }
    return '';
}

/** Second AI (cheap) judges whether the draft answers THIS question in the flow of the chat. Returns [ok, why]. Fails open if the check itself breaks. */
function sb_mf_check($msg, $hist, $reply, $by = '') {
    if (!function_exists('csa_claude')) {
        return array(true, '');
    }
    $u = ('' !== $hist ? "চ্যাটের আগের কথা:\n" . $hist . "\n\n" : '') . "গ্রাহকের নতুন মেসেজ: " . $msg . "\n\nপেজের খসড়া উত্তর: " . $reply . "\n\nযাচাই করো: (১) উত্তরটা কি এই মেসেজের সাথে সরাসরি সম্পর্কিত? (২) আগের কথার ধারা ঠিক আছে? অকারণ বা ভিন্ন বিষয়ের প্রশ্ন, বা গ্রাহক যা জানতে চাননি এমন কথা নেই? (৩) ইসলামিক স্কুল/ইংলিশ ভার্সন/সাধারণ শাখা গুলিয়ে যায়নি? শুধু JSON: {\"ok\":true বা false,\"why\":\"এক বাক্যে কারণ\"}";
    $res = csa_claude(array(array('role' => 'user', 'content' => $u)), 'তুমি কঠোর যাচাইকারী। শুধু JSON দাও।', array('task' => 'chat', 'model_key' => (false !== stripos((string) $by, 'luna') && function_exists('csa_model') && csa_model('gpt-luna')) ? 'gpt-luna' : 'gpt-terra', 'max_tokens' => 120, 'feature' => 'fb_check'));
    if (is_wp_error($res)) {
        return array(true, '');
    }
    $t = '';
    foreach ((array) ($res['content'] ?? array()) as $b) {
        $t .= (string) ($b['text'] ?? '');
    }
    if (preg_match('/\{.*\}/su', $t, $m) && is_array($j = json_decode($m[0], true)) && isset($j['ok'])) {
        return array((bool) $j['ok'], (string) ($j['why'] ?? ''));
    }
    return array(true, '');
}

/** Prefix a salam when the customer did not give one. */
function sb_mf_salam_fix($msg, $reply, $ongoing = false) {
    $has = sb_mf_has_salam($msg);
    $r   = ltrim($reply);
    if ($has && preg_match('/^আসসালামু\s*আলাইকুম[।,\s]*/u', $r)) {   // they greeted: we answer, not greet
        return 'ওয়ালাইকুম আসসালাম। ' . preg_replace('/^আসসালামু\s*আলাইকুম[।,\s]*/u', '', $r);
    }
    if (!$has && preg_match('/^ওয়ালাইকুম\s*আসসালাম[।,\s]*/u', $r)) {   // no greeting from them: we greet first
        return 'আসসালামু আলাইকুম। ' . preg_replace('/^ওয়ালাইকুম\s*আসসালাম[।,\s]*/u', '', $r);
    }
    if ($ongoing || preg_match('/^(আসসালামু|ওয়ালাইকুম)/u', $r)) {
        return $reply;
    }
    return ($has ? 'ওয়ালাইকুম আসসালাম। ' : 'আসসালামু আলাইকুম। ') . $reply;
}

/** One log entry per Messenger message id (re-runs update it). mode: rule | ai | none. */
function sb_mf_log($mid, $name, $msg, $reply, $mode, $mark, $comment, $sent, $why = '', $cost = null) {
    $l = get_option('sb_mf_log', array());
    $l = is_array($l) ? $l : array();
    $l[$mid] = array('t' => (int) ($l[$mid]['t'] ?? time()), 'u' => time(), 'name' => mb_substr((string) $name, 0, 60), 'q' => mb_substr((string) $msg, 0, 500), 'a' => mb_substr((string) $reply, 0, 900),
        'mode' => $mode, 'mark' => $mark, 'c' => $comment ? 1 : 0, 'sent' => $sent ? 1 : 0, 'cost' => in_array($mode, array('ai', 'rule'), true) ? SB_MF_AI_COST : 0, 'why' => mb_substr((string) $why, 0, 120));
    uasort($l, function ($a, $b) { return $b['t'] <=> $a['t']; });
    update_option('sb_mf_log', array_slice($l, 0, 400, true), false);
}

function sb_mf_next_time() {
    $tz  = new DateTimeZone('Asia/Dhaka');
    $now = new DateTime('now', $tz);
    foreach (array(9, 18) as $h) {
        $d = (clone $now)->setTime($h, 0, 0);
        if ($d > $now) {
            return $d->getTimestamp();
        }
    }
    return (clone $now)->modify('+1 day')->setTime(9, 0, 0)->getTimestamp();
}

add_action('init', function () {
    if (!wp_next_scheduled('sb_mf_mail')) {
        wp_schedule_single_event(sb_mf_next_time(), 'sb_mf_mail');
    }
});
add_action('sb_mf_mail', 'sb_mf_send_mail');

function sb_mf_send_mail($manual = false) {
    $l    = (array) get_option('sb_mf_log', array());
    $last = (int) get_option('sb_mf_mail_last', 0);
    $new  = array_filter($l, function ($e) use ($last) { return (int) $e['u'] > $last; });
    uasort($new, function ($a, $b) { return $a['t'] <=> $b['t']; });
    $ai = 0; $rule = 0; $cost = 0.0; $by = array();
    foreach ($new as $e) {
        'ai' === $e['mode'] ? $ai++ : ('rule' === $e['mode'] ? $rule++ : 0);
        $cost += (float) $e['cost'];
        $by[$e['mark']] = ($by[$e['mark']] ?? 0) + 1;
    }
    $h  = '<div style="font-family:Arial,sans-serif;font-size:14px"><h3>শাহীন মেসেঞ্জার সারাংশ — ' . esc_html(wp_date('d M Y, h:i A')) . '</h3>';
    $h .= '<p>মোট ' . count($new) . 'টি কথোপকথন · 🤖 AI-চিহ্নিত উত্তর ' . ($ai + $rule) . 'টি (এর মধ্যে নিয়মে ' . $rule . 'টি) · মোট চার্জ ($০.০০৩৫ প্রতি উত্তর) $' . number_format($cost, 4) . '</p>';
    $h .= '<p>' . implode(' · ', array_map(function ($k, $v) { return $k . ' ' . $v; }, array_keys($by), $by)) . '</p>';
    if ($new) {
        $h .= '<table cellpadding="6" style="border-collapse:collapse;width:100%" border="1"><tr style="background:#eee"><th>সময়</th><th>মার্ক</th><th>নাম</th><th>প্রশ্ন</th><th>উত্তর</th></tr>';
        foreach ($new as $e) {
            $st = $e['sent'] ? ('🤖 AI · $' . number_format((float) $e['cost'], 4)) : '⏸ পাঠানো হয়নি' . ($e['why'] ? ' (' . $e['why'] . ')' : '');
            $h .= '<tr><td>' . esc_html(wp_date('d M H:i', (int) $e['t'])) . '</td><td style="font-size:18px">' . esc_html($e['mark']) . ($e['c'] ? ' 💬' : '') . '</td><td>' . esc_html($e['name']) . '</td><td>' . nl2br(esc_html($e['q'])) . '</td><td>' . $st . '<br>' . nl2br(esc_html($e['a'])) . '</td></tr>';
        }
        $h .= '</table><p>🟢 ভর্তি/ক্যাডেট আগ্রহ · 📚 বই · 📞 বাল্ক (কল করে চার্জ জানান) · ⚠ অভিযোগ/দেখা দরকার · ℹ অন্যান্য · 💬 কমেন্ট থেকে শুরু</p>';
    } else {
        $h .= '<p>এই সময়ে নতুন কোনো মেসেজ নেই।</p>';
    }
    $h .= '</div>';
    wp_mail('corporate@shaheen.edu.bd', 'শাহীন মেসেঞ্জার লিড সারাংশ — ' . wp_date('d M, h:i A'), $h, array('Content-Type: text/html; charset=UTF-8'));
    update_option('sb_mf_mail_last', time(), false);
    if (!$manual) {
        wp_schedule_single_event(sb_mf_next_time(), 'sb_mf_mail');
    }
    return count($new);
}

/** Admin helpers: set send mode, run now, mail now, view log. */
add_action('wp_ajax_sb_mf_ctl', function () {
    check_ajax_referer('sb_admin', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error('No permission.');
    }
    $a = sanitize_key((string) ($_POST['do'] ?? ''));
    if ('send' === $a) {
        update_option('sb_mf_send', (int) ($_POST['v'] ?? 0) ? 1 : 0, false);
        if ((int) ($_POST['v'] ?? 0)) {
            update_option('sb_mf_since', time() - 82000, false);   // answer the last ~23 h of messages once
            update_option('sb_fbai_auto_m', 1, false);
            if (function_exists('sb_fbai_auto_schedule')) {
                sb_fbai_auto_schedule();
            }
        }
        wp_send_json_success(array('send' => (int) get_option('sb_mf_send', 0)));
    }
    if ('draft' === $a) {   // run in draft mode: auto_m must be on for the loop to look at messages
        update_option('sb_mf_send', 0, false);
        update_option('sb_mf_since', time() - 82000, false);
        update_option('sb_fbai_auto_m', 1, false);
        wp_send_json_success('draft mode on');
    }
    if ('off' === $a) {
        update_option('sb_fbai_auto_m', 0, false);
        update_option('sb_mf_send', 0, false);
        wp_send_json_success('off');
    }
    if ('run' === $a) {
        delete_transient('sb_fbai_auto_lock');
        sb_fbai_auto_run('', true);
        wp_send_json_success((array) get_option('sb_fbai_auto_last', array()));
    }
    if ('mail' === $a) {
        wp_send_json_success(array('n' => sb_mf_send_mail(true)));
    }
    if ('redo' === $a) {   // let messages that got no answer (AI unclear) be looked at again
        $done = (array) get_option('sb_fbai_auto_done', array());
        $n = 0;
        foreach ((array) get_option('sb_mf_log', array()) as $mid => $e) {
            if ('none' === $e['mode'] && isset($done[$mid]) && false === strpos((string) $e['why'], 'বিজ্ঞপ্তি')) {
                unset($done[$mid]);
                $n++;
            }
        }
        update_option('sb_fbai_auto_done', $done, false);
        wp_send_json_success($n);
    }
    if ('log' === $a) {
        wp_send_json_success(array_values((array) get_option('sb_mf_log', array())));
    }
    wp_send_json_error('unknown');
});
