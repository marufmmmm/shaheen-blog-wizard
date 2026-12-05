<?php
/**
 * Facebook AI comment replies (phase 1: draft mode).
 * The AI writes a draft for a comment; the owner presses OK / edits / Not OK; every verdict is kept in a reference library
 * that later drafts learn from. The AI answers only from: the post caption, what Gemini saw in the photo/video (seen ONCE, kept),
 * the branch directory, the owner's approved references and the head-office contacts. If none of these has the answer it writes nothing.
 * Models: 70% Terra, 30% Kimi (shuffled bag), through the Site Agent's single AI entry point (csa_claude), so usage lands in the USD ledger.
 */
if (!defined('ABSPATH')) {
    exit;
}

/** Head-office contacts used when no branch can be matched (editable via option sb_fbai_hq). */
function sb_fbai_hq() {
    $o = trim((string) get_option('sb_fbai_hq', ''));
    return '' !== $o ? $o : 'কর্পোরেট অফিস: হাউজ #৩৬, রোড #২৬, সেক্টর #০৭, উত্তরা, ঢাকা। ফোন: +৮৮০ ১৬২২ ২২২ ১১১, +৮৮০ ১৭৮৫ ০০ ৩৩ ৪৪। ইমেইল: corporate@shaheen.edu.bd। ওয়েবসাইট: shaheen.edu.bd';
}

/** Is this comment only thanks / prayer / praise / emoji (no reply needed)? Returns '' when it needs a look, else the reason. */
function sb_fbai_social_reason($t) {
    $t = trim(wp_strip_all_tags((string) $t));
    $plain = trim(preg_replace('/[\p{P}\p{S}\p{Z}\s]+/u', ' ', $t));
    if ('' === $plain) {
        return 'শুধু ইমোজি/স্টিকার';
    }
    $q = '/[?？]|কত|কিভাবে|কীভাবে|কোথায়|কখন|কবে|কেন|কোন|জানতে|জানান|জানাবেন|দাম|মূল্য|ফি(?![\p{L}\p{M}])|বেতন|খরচ|ভর্তি|ঠিকানা|ফোন|নাম্বার|নম্বর|যোগাযোগ|নিয়োগ|চাকরি|চাকুরি|সার্কুলার|বই|অর্ডার|কিনতে|শাখা|ক্লাস|ফলাফল|রেজাল্ট|(?<![\p{L}\p{M}])কি(?![\p{L}\p{M}])|(?<![\p{L}\p{M}])কী(?![\p{L}\p{M}])|আগ্রহ|চাই|ক্যাডেট|কোচিং|\b(kobe|kbe|kokhon|kokhono|kothay|kothaye|koto|kemon|kivabe|kibhabe|keno|kon|ki|dibe|diben|dibo|dibena|dite|bolben|bolun|bolen|janan|janaben|jante|jaante|sakha|sakhay|shakha|shakhay|nibe|nebe|hobe|hbe|lagbe|dorkar|chai|plz|pls|please|result|resalt|ressult)\b|\b(price|how|where|when|why|admission|fee|fees|address|phone|number|contact|job|apply|book|order|branch|class|result|cost|can|is|do|does|interest\w*|interesred|cadet|coaching|pre|want|need|admit|join)\b/iu';
    if (preg_match($q, $t)) {
        return '';
    }
    // only a comment that really reads as praise/thanks/prayer is skipped; anything else short (e.g. "Natore", "Sirajganj sakhar ta den") goes to the AI
    $praise = '/congrat|alhamdulill|mashallah|masha\s?allah|mashaallah|\bnice\b|\bgreat\b|\bgood\b|\bthanks?\b|jazak|barakall|\bamin\b|\bameen\b|well\s?done|proud|best\s?wish|অভিনন্দন|শুভেচ্ছা|শুভ\s?কামনা|মাশা\s?আল্লাহ|মাশাআল্লাহ|আলহামদুলিল্লাহ|আলহামদুলিল্লাহ|ধন্যবাদ|দোয়া|দু\'?আ|সুন্দর|অসাধারণ|দারুণ|দারুন|জাযাকাল্লাহ|জাজাকাল্লাহ|বারাকাল্লাহ|আমিন|চমৎকার|গর্বিত|সফল|ভালো\s?থাকুন|শুভ\s?হোক|কনগ্র|কংগ্র/iu';
    return (mb_strlen($plain) < 90 && preg_match($praise, $t)) ? 'ধন্যবাদ/দোয়া/প্রশংসা ধরনের কমেন্ট' : '';
}

function sb_fbai_tokens($s) {
    $s = mb_strtolower(wp_strip_all_tags((string) $s));
    $a = preg_split('/[^\p{L}\p{N}\p{M}]+/u', $s, -1, PREG_SPLIT_NO_EMPTY);
    return array_values(array_unique(array_filter((array) $a, function ($w) { return mb_strlen($w) >= 2; })));
}

/** The nearest saved references: [ok/edit examples, bad examples]. */
function sb_fbai_refs_for($q, $n = 3) {
    $qt = sb_fbai_tokens($q);
    $good = array();
    $bad = array();
    if (!$qt) {
        return array($good, $bad);
    }
    $when_re = '/কবে|কখন|\\b(kobe|kbe|kokhon|kokhono|when)\\b/iu';
    $when    = (bool) preg_match($when_re, (string) $q);
    foreach ((array) get_option('sb_fbai_refs', array()) as $r) {
        $rt = sb_fbai_tokens($r['q'] ?? '');
        if (!$rt) {
            continue;
        }
        $inter = count(array_intersect($qt, $rt));
        $sim = $inter / max(1, count(array_unique(array_merge($qt, $rt))));
        if ($when && preg_match($when_re, (string) ($r['q'] ?? '')) && in_array(($r['s'] ?? ''), array('ok', 'edit'), true) && false !== mb_strpos((string) ($r['a'] ?? ''), 'ইনশাআল্লাহ')) {
            $sim = max($sim, 0.3) + min(0.09, ((int) ($r['t'] ?? 0)) / 4.0e10);   // same kind of question: the owner's own wording, newest first
        }
        if ($sim < 0.2) {
            continue;
        }
        $r['sim'] = $sim;
        if (($r['s'] ?? '') === 'auto' && time() - (int) ($r['t'] ?? 0) < 3 * DAY_IN_SECONDS) {
            continue;   // sent on its own in the last 3 days and not yet checked: not a reference yet (after 3 days without a correction it counts as fine)
        }
        if (($r['s'] ?? '') === 'bad') {
            $bad[] = $r;
        } else {
            $good[] = $r;
        }
    }
    $cmp = function ($a, $b) { return $b['sim'] <=> $a['sim']; };
    usort($good, $cmp);
    usort($bad, $cmp);
    return array(array_slice($good, 0, $n), array_slice($bad, 0, 2));
}

/** Branches whose name / district / division appears in the comment (max 3). */
function sb_fbai_branches_for($text) {
    if (!function_exists('csa_br_list')) {
        return array();
    }
    $t = mb_strtolower((string) $text);
    $tr = array('sylhet' => 'সিলেট', 'mymensingh' => 'ময়মনসিংহ', 'dhaka' => 'ঢাকা', 'chattogram' => 'চট্টগ্রাম', 'chittagong' => 'চট্টগ্রাম', 'ctg' => 'চট্টগ্রাম', 'rajshahi' => 'রাজশাহী', 'khulna' => 'খুলনা', 'barisal' => 'বরিশাল', 'barishal' => 'বরিশাল', 'rangpur' => 'রংপুর', 'tangail' => 'টাঙ্গাইল', 'comilla' => 'কুমিল্লা', 'cumilla' => 'কুমিল্লা', 'gazipur' => 'গাজীপুর', 'narayanganj' => 'নারায়ণগঞ্জ', 'bogura' => 'বগুড়া', 'bogra' => 'বগুড়া', 'jessore' => 'যশোর', 'jashore' => 'যশোর', 'dinajpur' => 'দিনাজপুর', 'pabna' => 'পাবনা', 'kishoreganj' => 'কিশোরগঞ্জ', 'netrokona' => 'নেত্রকোণা', 'jamalpur' => 'জামালপুর', 'sherpur' => 'শেরপুর', 'feni' => 'ফেনী', 'noakhali' => 'নোয়াখালী', 'cox' => 'কক্সবাজার', 'moulvibazar' => 'মৌলভীবাজার', 'habiganj' => 'হবিগঞ্জ', 'sunamganj' => 'সুনামগঞ্জ', 'uttara' => 'উত্তরা', 'tongi' => 'টঙ্গী', 'joydebpur' => 'জয়দেবপুর', 'gazipur' => 'গাজীপুর', 'savar' => 'সাভার', 'mirpur' => 'মিরপুর', 'naogaon' => 'নওগাঁ', 'kushtia' => 'কুষ্টিয়া', 'faridpur' => 'ফরিদপুর', 'manikganj' => 'মানিকগঞ্জ', 'narsingdi' => 'নরসিংদী', 'munshiganj' => 'মুন্সিগঞ্জ', 'sirajganj' => 'সিরাজগঞ্জ', 'natore' => 'নাটোর', 'thakurgaon' => 'ঠাকুরগাঁও', 'lalmonirhat' => 'লালমনিরহাট', 'kurigram' => 'কুড়িগ্রাম', 'gaibandha' => 'গাইবান্ধা', 'brahmanbaria' => 'ব্রাহ্মণবাড়িয়া', 'madaripur' => 'মাদারীপুর', 'amberkhana' => 'আম্বরখানা', 'shahporan' => 'শাহপরান', 'shahparan' => 'শাহপরান');
    foreach ($tr as $en => $bn) {
        if (false !== mb_strpos($t, $en)) {
            $t .= ' ' . $bn;
        }
    }
    $out = array();
    foreach (csa_br_list() as $b) {
        $keys = array_filter(array(trim(wp_strip_all_tags((string) ($b['name'] ?? ''))), trim((string) ($b['district'] ?? ''))));
        foreach ($keys as $k) {
            $k = mb_strtolower(trim(preg_replace('/\s*(শাখা|ক্যাম্পাস|branch)\s*$/iu', '', $k)));
            if (mb_strlen($k) >= 3 && false !== mb_strpos($t, $k)) {
                $ph = $b['phones'] ?? array();
                $ph = is_array($ph) ? implode(', ', array_filter($ph)) : (string) $ph;
                $out[] = trim(wp_strip_all_tags((string) $b['name'])) . ' — ঠিকানা: ' . ($b['addr'] ?? '') . ($ph ? ' — ফোন: ' . $ph : '');
                break;
            }
        }
        if (count($out) >= 6) {
            break;
        }
    }
    return $out;
}

/** Post caption + what Gemini saw in its photo/video. Seen once, then kept for good. */
function sb_fbai_post_ctx($c, $tok, $post_id) {
    $key   = preg_replace('/[^\w_]/', '', (string) $post_id);
    $cache = get_option('sb_fbai_ctx', array());
    $cache = is_array($cache) ? $cache : array();
    if (isset($cache[$key]) && is_array($cache[$key])) {
        return $cache[$key];
    }
    $p = sb_share_graph($c, $key, array('fields' => 'message,full_picture,permalink_url,attachments{type,title,description,media_type,target{id}}'), $tok);
    $ctx = array('caption' => '', 'media' => '', 'kind' => 'text', 'url' => '', 't' => time());
    if (!is_wp_error($p)) {
        $ctx['caption'] = trim((string) ($p['message'] ?? ''));
        $ctx['url'] = esc_url_raw((string) ($p['permalink_url'] ?? ''));
        if ('' !== $ctx['url'] && 0 === strpos($ctx['url'], '/')) {
            $ctx['url'] = 'https://www.facebook.com' . $ctx['url'];
        }
        $at = (array) ($p['attachments']['data'][0] ?? array());
        $ctx['web'] = sb_fbai_link_info($ctx['caption'] . ' ' . (string) ($at['description'] ?? '') . ' ' . (string) ($at['title'] ?? ''));
        if ('' === $ctx['caption']) {
            $ctx['caption'] = trim(trim((string) ($at['title'] ?? '')) . ' ' . trim((string) ($at['description'] ?? '')));
        }
        $isv = preg_match('/video/i', (string) ($at['type'] ?? '') . ' ' . (string) ($at['media_type'] ?? ''));
        $vid = preg_replace('/\D/', '', (string) ($at['target']['id'] ?? ''));
        $img = (string) ($p['full_picture'] ?? '');
        $sd = sb_fbai_share_draft($key, $vid);
        if ($sd) {
            $ctx['kind']  = $sd['kind'];
            $ctx['media'] = $sd['text'];   // the YouTube description the AI wrote: no second analysis
            $ctx['src']   = 'yt';
            if ('' !== $sd['yt']) {
                $ctx['web'] = trim((string) ($ctx['web'] ?? '') . "\nইউটিউব ভিডিও লিংক: " . $sd['yt']);
            }
        } elseif ($isv && '' !== $vid) {
            $ctx['kind'] = 'video';
            $ctx['media'] = sb_fbai_see($c, $tok, $vid, '', true);
        } elseif ('' !== $img) {
            $ctx['kind'] = 'photo';
            $ctx['media'] = sb_fbai_see($c, $tok, '', $img, false);
        }
    }
    if (!isset($ctx['media'])) {
        $ctx['media'] = '';
    }
    // Keep only when Gemini succeeded or there was nothing to look at, so a failed look is tried again next time.
    if ('' !== $ctx['media'] || 'text' === $ctx['kind']) {
        $cache[$key] = $ctx;
        update_option('sb_fbai_ctx', array_slice($cache, -300, null, true), false);
    }
    return $ctx;
}

/** The AI description the auto-share already wrote for this post (it watched the video / saw the picture to write the YouTube + Instagram text). Reused here so the same media is never analysed twice. Returns array(text, yt_url) or null. */
function sb_fbai_share_draft($key, $vid) {
    if (!function_exists('sb_share_queue')) {
        return null;
    }
    $q = sb_share_queue();
    $e = isset($q[$key]) ? $q[$key] : null;
    if (!$e && '' !== $vid) {
        foreach ($q as $x) {
            if (!empty($x['vid']) && (string) $x['vid'] === (string) $vid) {
                $e = $x;
                break;
            }
        }
    }
    $d = is_array($e) ? (array) ($e['draft'] ?? array()) : array();
    if (empty($d['ai'])) {
        return null;
    }
    $desc = (string) ($d['yt_desc'] ?? '');
    $cut  = mb_strpos($desc, '🌐 https://shaheen.edu.bd/');
    if (false !== $cut) {
        $desc = trim(mb_substr($desc, 0, $cut));
    }
    $text = trim((string) ($d['yt_title'] ?? '') . "\n" . $desc);
    if ('' === $text) {
        return null;
    }
    $yt = (string) (($e['steps']['yt'] ?? ''));
    return array('text' => mb_substr($text, 0, 1800), 'yt' => 0 === strpos($yt, 'ok:') ? 'https://www.youtube.com/watch?v=' . substr($yt, 3) : '', 'kind' => ('video' === ($e['kind'] ?? '')) ? 'video' : 'photo');
}

/** What the links in a post's caption say: pages of shaheen.edu.bd (text) and YouTube videos (title + description). Max 3 links, 1500 characters each. */
function sb_fbai_link_info($caption) {
    $out = array();
    if (!preg_match_all('#https?://[^\s<>"\')]+#iu', (string) $caption, $m)) {
        return '';
    }
    foreach (array_slice(array_unique($m[0]), 0, 6) as $u) {
        if (count($out) >= 3) {
            break;
        }
        $u = rtrim($u, '.,;)');
        $host = strtolower((string) wp_parse_url($u, PHP_URL_HOST));
        $yt = (bool) preg_match('/(^|\.)(youtube\.com|youtu\.be)$/', $host);
        $sef = (bool) preg_match('/(^|\.)shaheen\.edu\.bd$/', $host);
        if (!$yt && !$sef) {
            continue;
        }
        $r = wp_remote_get($u, array('timeout' => 20, 'redirection' => 4, 'user-agent' => 'Mozilla/5.0 (compatible; ShaheenBot/1.0)', 'headers' => array('Accept-Language' => 'bn,en;q=0.8')));
        if (is_wp_error($r) || 200 !== (int) wp_remote_retrieve_response_code($r)) {
            continue;
        }
        $h = (string) wp_remote_retrieve_body($r);
        if ($yt) {
            $t = function_exists('sb_fl_meta') ? sb_fl_meta($h, 'og:title') : '';
            $d = function_exists('sb_fl_meta') ? sb_fl_meta($h, 'og:description') : '';
            $txt = trim($t . ' — ' . $d, ' —');
            $lab = 'ইউটিউব ভিডিও';
        } else {
            $h   = preg_replace('#<(script|style|noscript|svg|header|footer|nav)[^>]*>.*?</\1>#is', ' ', $h);
            $txt = trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags($h)));
            $lab = 'ওয়েবসাইট পেজ';
        }
        if ('' !== $txt) {
            $out[] = $lab . ' (' . $u . '): ' . mb_substr($txt, 0, 1500);
        }
    }
    return implode("\n", $out);
}

/** One look with Gemini at a video (by id) or a picture (by url). Returns a short Bangla/English summary or ''. */
function sb_fbai_see($c, $tok, $vid, $img_url, $video) {
    if (empty($c['gem_key'])) {
        return '';
    }
    require_once ABSPATH . 'wp-admin/includes/file.php';
    @set_time_limit(240);
    $src = $img_url;
    if ($video) {
        $v = sb_share_graph($c, $vid, array('fields' => 'source,length'), $tok);
        if (is_wp_error($v) || empty($v['source']) || (float) ($v['length'] ?? 0) > 600) {
            return '';   // not readable, or longer than 10 minutes (too costly to watch)
        }
        $src = (string) $v['source'];
        $head = wp_remote_head($src, array('timeout' => 20));
        $len  = is_wp_error($head) ? 0 : (int) wp_remote_retrieve_header($head, 'content-length');
        if ($len > 90 * 1024 * 1024) {
            return '';
        }
    }
    $tmp = download_url($src, 200);
    if (is_wp_error($tmp)) {
        return '';
    }
    $sys = 'You look at a Facebook post media of a Bangladeshi school network (Shaheen Education Family) so that staff can answer viewers\' comments. Describe neutrally what it shows and every concrete detail that a viewer might ask about: dates, times, places, fees, offers, names, phone numbers, steps to apply, spoken or written words. Do not invent anything not visible or audible. Reply as JSON: {"summary":"..."} in the language of the media (Bangla if Bangla), at most 900 characters.';
    $GLOBALS['sb_mult_force'] = SB_FBREPLY_MULT;
    $r = sb_share_gemini($c, $sys, 'Describe this media.', $tmp, (bool) $video);
    unset($GLOBALS['sb_mult_force']);
    @unlink($tmp);
    return is_array($r) ? trim(mb_substr((string) ($r['summary'] ?? ''), 0, 1200)) : '';
}

/** 7 of 10 replies on Terra, 3 on Kimi, in a shuffled bag (unpredictable order, exact ratio). */
function sb_fbai_pick_model($msg = '') {
    $fixed = (string) get_option('sb_fbai_model', 'gpt-terra');
    if (!in_array($fixed, array('gpt-terra', 'gpt-luna', 'sonnet55', 'opus', 'gpt-astra'), true)) {
        $fixed = 'gpt-terra';
    }
    // Short, routine questions go to the cheap Luna; anything about money, dates, numbers or admission stays on Terra.
    $hard = '' === trim((string) $msg) || mb_strlen((string) $msg) > 160 || preg_match('/ফি|ফী|বেতন|টাকা|ভর্তি|তারিখ|কবে|সময়|ফোন|নম্বর|নাম্বার|বৃত্তি|সিলেবাস|রুটিন|ক্যাডেট|fee|admission|date|time|phone|number|scholar|syllabus|routine|cadet|price|cost/iu', (string) $msg);
    if (!$hard && 'gpt-terra' === $fixed && function_exists('csa_model') && csa_model('gpt-luna') && '' !== csa_provider_key('openai')) {
        return 'gpt-luna';
    }
    if (function_exists('csa_model') && csa_model($fixed)) {
        return $fixed;
    }
    $bag = get_option('sb_fbai_bag', array());
    if (!is_array($bag) || !$bag) {
        $bag = array_merge(array_fill(0, 7, 'gpt-terra'), array_fill(0, 3, 'kimi-k31'));
        for ($i = count($bag) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            $t = $bag[$i];
            $bag[$i] = $bag[$j];
            $bag[$j] = $t;
        }
    }
    $pick = array_pop($bag);
    update_option('sb_fbai_bag', $bag, false);
    if ('kimi-k31' === $pick && (!function_exists('csa_provider_key') || '' === csa_provider_key('moonshot'))) {
        $pick = 'gpt-terra';   // no Kimi key: Terra instead
    }
    return $pick;
}

function sb_fbai_system() {
    return "তুমি শাহীন শিক্ষা পরিবারের (শাহীন স্কুল এন্ড ক্যাডেট কোচিং) ফেসবুক পেজের কমেন্টের উত্তর-লেখক। একজন মানুষ স্টাফের মতো ভদ্র, উষ্ণ ও সংক্ষিপ্ত (১–৩ বাক্য) উত্তর লেখো।\n"
        . "কঠোর নিয়ম:\n"
        . "১. উত্তর শুধু নিচে দেওয়া তথ্য থেকে: পোস্টের ক্যাপশন, ছবি/ভিডিওতে যা দেখা গেছে, শাখার ঠিকানা-ফোন, মালিকের অনুমোদিত আগের উত্তর (রেফারেন্স), প্রধান কার্যালয়ের যোগাযোগ। এর বাইরে কোনো তথ্য (ফি, বেতন, তারিখ, শর্ত, সংখ্যা) বানাবে না।\n"
        . "২. ভর্তি, ফি, বেতন বা তারিখের নিশ্চিত তথ্য না থাকলে: যে শাখার কথা বলা হয়েছে তার ঠিকানা ও ফোন নম্বর দাও। শাখা বোঝা না গেলে বিনয়ের সাথে এলাকা/শাখার নাম জানতে চাও এবং প্রধান কার্যালয়ের যোগাযোগ দাও। ভর্তি চাইলে সুন্দর করে আহ্বান জানাও।\n"
        . "৩. যে প্রশ্নের উত্তর দেওয়ার মতো কোনো তথ্য নেই এবং শাখা/যোগাযোগ দিয়েও উত্তর হয় না, সেখানে reply খালি রাখো এবং why-তে কারণ লেখো।\n"
        . "৪. ভাষা: কমেন্ট বাংলা, ইংরেজি বা বাংলিশ—যে ভাষাতেই হোক, উত্তর সবসময় শুদ্ধ বাংলায় লেখো। প্রতিবার ভিন্ন শব্দে লেখো; নিচের 'সাম্প্রতিক উত্তর' গুলোর মতো শুরু বা বাক্য হুবহু আবার ব্যবহার করবে না।\n"
        . "৫. প্রতিশ্রুতি দেবে না, অভিযোগের প্রতি সহানুভূতি দেখাও কিন্তু সমাধান বানাবে না। অতিরিক্ত ইমোজি নয় (সর্বোচ্চ একটি)।\n"
        . "৬. 'না-ঠিক' দেখানো উদাহরণের ধরনে লিখবে না।\n"
        . sb_fbai_style()
        . "অগ্রাধিকারের নিয়ম (সব নিয়মের উপরে): কেউ বৃত্তি পরীক্ষার ফল 'কবে' বা 'কখন' হবে জানতে চাইলে (যেমন 'টাঙ্গাইলে কবে?', 'চট্টগ্রাম কখন দিবে?') শুধু ওই প্রশ্নের উত্তর দাও: ফল কোথায়/কখন পাওয়া যাবে। শাখার ঠিকানা, মোবাইল নম্বর বা 'সকল শাখার ঠিকানা' লিংক দেবে না, কারণ সে নিজের শাখা চেনে। শুধু যদি সে নিজে ঠিকানা, ফোন বা ভর্তির কথা জিজ্ঞেস করে, তবেই দেবে।\n"
        . "আউটপুট শুধু JSON: {\"reply\":\"...\",\"kind\":\"admission|fee|address|job|book|other\",\"why\":\"reply খালি হলে কারণ\"}";
}

/** Number of campuses: the owner's figure (YouTube panel, "campus count") or the website's, whichever is higher. */
function sb_fbai_campus() {
    $n = (int) sb_ytm_bn2en((string) sb_ytm_cfg()['campus']);
    $t = get_transient('sb_fbai_campus');
    if (false === $t) {
        $f = function_exists('sb_ytm_facts') ? sb_ytm_facts() : null;
        $t = is_array($f) ? (int) sb_ytm_bn2en((string) $f['campus']) : 0;
        set_transient('sb_fbai_campus', $t, 6 * HOUR_IN_SECONDS);
    }
    return max($n, (int) $t);
}

/** The owner's house style for replies (his own words, 29 Nov 2026). These rules come before rules 2 and 3 where they differ. Editable: option sb_fbai_style. */
function sb_fbai_style() {
    $o = trim((string) get_option('sb_fbai_style', ''));
    if ('' !== $o) {
        return $o . "\n";
    }
    $n = sb_fbai_campus();
    $c = $n > 0 ? sb_ytm_bn((string) $n) . 'টি' : 'অনেক';
    return "৭. মালিকের নির্দেশিত ধরন (এটি নিয়ম ২ ও ৩-এর সাথে মিললে এটাই মানবে): উত্তর স্বাভাবিক, ছোট ও পরিষ্কার। ভর্তি-আগ্রহীকে আপন করে নাও ও উৎসাহ দাও; কখনো \"তথ্য নেই\" বা \"শাখাভেদে আলাদা হতে পারে\" বলে থেমে যাবে না। প্রতিষ্ঠানের পরিচয় দিতে হলে লিখবে \"শাহীন শিক্ষা পরিবার দেশজুড়ে {$c} ক্যাম্পাসে শিক্ষা কার্যক্রম পরিচালনা করছে\" (কখনো \"প্লে থেকে ১০ম শ্রেণি পর্যন্ত পড়াই\" লিখবে না)।\n"
        . "৮. প্রতিটি লিংক/নম্বরের আগে কী কাজে তা বলবে, পুরো https লিংক দিয়ে (ফেসবুকে ক্লিকযোগ্য হয়): শাখা দেখাতে \"আপনার নিকটবর্তী শাহীন স্কুল ও ক্যাডেট কোচিংয়ের শাখা দেখতে: https://shaheen.edu.bd/branch/\"; অনলাইন ক্যাডেট কোচিং জানাতে \"https://shaheen.edu.bd/cadet-online/\" (cadetcoaching.shaheen.edu.bd/signup লিংক দেবে না)।\n"
        . "৯. নম্বর বিষয় অনুযায়ী: ক্যাডেট কোচিং/ক্যাডেট কলেজ/অনলাইন প্রোগ্রামের প্রশ্ন হলে \"আপনার প্রশ্ন বা জানার থাকলে হোয়াটসঅ্যাপ করুন: ০১৩৩৪-৯৩৩৩০০\"; স্কুল, ক্লাস ৭-১০, বেতন বা অন্য সাধারণ ভর্তির প্রশ্নে \"আপনার প্রশ্ন বা জানার থাকলে যোগাযোগ করুন: ০১৬২২-২২২১১১\"। দুই নম্বর এক উত্তরে মেশাবে না। নির্দিষ্ট শাখার কথা বললে মিলে যাওয়া শাখার ঠিকানা ও নম্বর দেবে (বানাবে না)।\n"
        . "১০. অনলাইন ক্যাডেট কোচিংয়ের ব্যাচ: প্রি-ক্যাডেট ক্লাস ৫ এবং ক্যাডেট ক্লাস ৬ (ক্লাস ৭-এ ক্যাডেট কলেজে ভর্তি হতে হয়, তাই কোচিং ব্যাচ ৭ নয়)। ক্লাস ৪ বা অন্য ক্লাসের জন্য অনলাইন ক্যাডেট কোচিং ব্যাচ নেই; শাখার পথ দেখাও (প্রতিশ্রুতি ছাড়া)।\n"
        . "১১. \"আপনাকে স্বাগত/স্বাগতম\" লিখবে না; সরাসরি উত্তর দিয়ে শুরু করবে। কেউ নিজে ভর্তি-আগ্রহ জানালে হালকা উৎসাহ দাও, কিন্তু অতিরিক্ত আনুষ্ঠানিকতা নয়।\n"
        . "১২. কমেন্টকারী ঠিকানা/ফোন না চাইলে ঠিকানা বা ফোন দেবে না; শুধু ধন্যবাদ/স্বীকৃতি। অনলাইন ক্যাডেট কোচিংয়ের প্রশ্নে \"কোন এলাকা\" জিজ্ঞেস করবে না; বরং কোন ক্লাস জানতে চাও এবং https://shaheen.edu.bd/cadet-online/ লিংক দাও।\n"
        . "১৩. ভাষা: কমেন্টকারী বাংলিশ/ইংরেজি লিখলেও উত্তর শুদ্ধ বাংলায়, বাংলা-ইংরেজি মিশিয়ে নয়। \"নেই\" দিয়ে শুরু করবে না; আগে কী আছে বলো, তারপর সীমাবদ্ধতা। ক্লাস ৪ বা যে ক্লাসের অনলাইন ক্যাডেট ব্যাচ নেই: ছোট করে বলো এই ক্লাসের অনলাইন ক্যাডেট কোচিং ব্যাচ নেই (অন্য ব্যাচের তালিকা দিও না; \"এখনো/শীঘ্র/পরে হবে\" বা \"শাখায় সুযোগ আছে\" ধরনের যাচাই-না-করা প্রতিশ্রুতিও দিও না), তারপর শাখা লিংক এবং \"আপনার প্রশ্ন বা জানার থাকলে হোয়াটসঅ্যাপ করুন: ০১৩৩৪-৯৩৩৩০০\"। শব্দ প্রতিবার বদলাও।\n"
        . "১৪. ক্লাস ৮ (বা ৭-১০) ভর্তির প্রশ্নে শাখা-লিংক (https://shaheen.edu.bd/branch/) অবশ্যই দেবে এবং ০১৬২২-২২২১১১। কোনো জেলা/শাখার নাম এলে \"মিলে যাওয়া শাখা\" তালিকা থেকে প্রতিটির ঠিকানা-ফোন দাও (সর্বোচ্চ ৫টি); কোন শাখায় অফলাইন ক্যাডেট কোচিং হয় তা তোমার জানা না থাকলে নিশ্চিত করবে না, শাখার নম্বরে যোগাযোগ করতে বলবে। শাখা তালিকায় জেলা না মিললে স্পষ্ট বলবে এখন ওয়েবসাইটে ওই জেলার শাখা দেখা যাচ্ছে না এবং ০১৬২২-২২২১১১ নম্বর দেবে।\n"
        . "১৫. ভাষার ধরন: পেশাদার ও আন্তরিক, মানুষের মতো। \"কথার জন্য\" লিখবে না; \"মন্তব্যের জন্য ধন্যবাদ\" লিখবে।\n"
        . "১৬. শাখার তথ্য দিলে লিখবে \"শাহীন স্কুল ও ক্যাডেট কোচিং {জেলা} শাখা: {ঠিকানা}। ফোন: {নম্বর}\" এবং তারপর \"ক্যাডেট কোচিংসহ বিস্তারিত জানতে যোগাযোগ করুন।\" \"শাখা থেকে জেনে নেওয়াই ভালো\" ধরনের বাক্য লিখবে না।\n"
        . "১৭. সব শাখার লিংকের আগে লিখবে \"আমাদের সকল শাখার ঠিকানা ও মোবাইল নম্বর জানতে: https://shaheen.edu.bd/branch/\" (শুধু \"সব শাখা:\" নয়)।\n"
        . "১৮. পটভূমি: শাহীন শিক্ষা পরিবারের অধীনে শাহীন স্কুল ও শাহীন ক্যাডেট কোচিং চলে; ক্যাডেট কোচিং অফলাইন (শাখায়) ও অনলাইন দুই ধরনের হতে পারে। কোনটি কোন শাখায় চালু তা তোমার কাছে নিশ্চিত তথ্য না থাকলে দাবি করবে না। পোস্টের ক্যাপশন ও ছবি/ভিডিওর বিষয় মাথায় রেখে সংশ্লিষ্ট উত্তর দাও।\n"
        . "১৯. স্পেলিং স্টার ২০২৬ শেষ হয়েছে: এ বিষয়ে কমেন্টে উত্তর দেওয়া হয় না (এটি কেবল স্মৃতি/জ্ঞানের জন্য)।\n"
        . "২০. ভর্তি/বেতন/ভর্তি ফি-এর প্রশ্ন: কোনো ফি/বেতনের অঙ্ক বলবে না। শুরুতে \"সম্মানিত অভিভাবক\" বা সাবলীল সম্বোধন; \"শাহীন শিক্ষা পরিবার দেশজুড়ে ক্যাম্পাসে শিক্ষা কার্যক্রম পরিচালনা করছে। আপনি কোন শাখার তথ্য জানতে চাচ্ছেন?\" ধরনের প্রশ্ন; ভর্তি/বেতন/ভর্তি ফি-সংক্রান্ত তথ্যের জন্য \"আপনার নিকটবর্তী শাখায় যোগাযোগ করুন\" ও \"আমাদের সকল শাখার ঠিকানা ও তথ্য জানতে ভিজিট করুন: https://shaheen.edu.bd/branch/\"। নির্দিষ্ট শাখার নাম বললে ওয়েবসাইটের মিলে-যাওয়া শাখার ঠিকানা ও মোবাইল নম্বর দাও; ওয়েবসাইটে সেই নামে শাখা না থাকলে আশেপাশে কোথায় কোথায় শাখা আছে সেগুলোর তথ্য দাও। সব শাখার খুঁটিনাটি বুদ্ধিমত্তার সাথে সামলাও।\n"
        . "২১. অফলাইন ক্যাডেট কোচিং কোন শাখায় হয় তা বলবে না (তোমার জানা নেই)। এমন প্রশ্নে প্রযুক্তিগতভাবে জিজ্ঞেস করো \"কোন শাখা আপনার নিকটবর্তী?\", তারপর \"নিকটবর্তী শাহীন স্কুল ও ক্যাডেট কোচিংয়ের শাখায় যোগাযোগ করুন\"; নির্দিষ্ট শাখা বললে ক্যাডেট কোচিং/ভর্তি বিষয়ক তথ্য জানতে সেই শাখার ঠিকানা ও মোবাইল নম্বরে যোগাযোগ করতে বলো। শেষে \"ধন্যবাদ।\"।\n"
        . "২২. \"ফ্রি ক্যাডেট কোচিং\": ফ্রি কোচিং নেই, তবে আমাদের লেখাপড়ার ধরন, শিক্ষকের মান, অনলাইন কোচিংয়ের ধরন ইত্যাদি জানতে ঠিকানা ও ফোন নম্বর দিয়ে বলো; ৩-৫ দিনের ফ্রি ট্রায়াল ক্লাসে অংশগ্রহণের জন্য স্বাগত জানানো যেতে পারে।\n"
        . "২৩. বৃত্তি পরীক্ষার ফল (শব্দ বাছাই: পোস্টের ক্যাপশন বৃত্তি-সংক্রান্ত হলে \"বৃত্তির ফলাফল\" লিখবে; ক্যাপশন অন্য কিছুর হলে বা মেসেঞ্জারে পোস্ট না থাকলে এবং প্রশ্নে বৃত্তি না থাকলে শুধু \"ফলাফল\" লিখবে, \"বৃত্তির\" বসাবে না): প্রতিটি শাখার ফল আলাদা; অন্য শাখার ফলাফল-পোস্ট বা নোটিশ কখনও প্রশ্নকারীর শাখার উত্তর হিসেবে ব্যবহার করবে না (যেমন পাবনার ফল প্রকাশিত মানে ঈশ্বরদীর ফল প্রকাশিত নয়) এবং \"পেজে বার্তা দিন\" বলবে না। প্রশ্নে যে শাখার নাম আছে (ফল প্রকাশিত হয়েছে কি না, কবে হবে, কীভাবে দেখব—যেকোনো ভাবে জিজ্ঞেস করলেও) সেই শাখার নোটিশ ওয়েবসাইটের নোটিশ-তথ্যে থাকলে ফল প্রকাশিত; তখন উত্তরে ওই শাখার নোটিশের লিংকটি অবশ্যই দাও (লিংক নোটিশ-তথ্য থেকে হুবহু নাও, বানাবে না), যেমন: \"{জায়গা} শাখার বৃত্তির ফলাফল প্রকাশিত হয়েছে। ফলাফল দেখতে: {লিংক}\"। প্রকাশিত না হয়ে থাকলে বা নিশ্চিত না হলে (কবে/কখন/হয়েছে কি না জিজ্ঞেস করলে) মালিকের অনুমোদিত উত্তরগুলোর ধাঁচ হুবহু অনুসরণ করো, শুধু জায়গার নাম বদলাও: \"{জায়গা} শাখার বৃত্তির ফলাফল পেতে শাহীন শিক্ষা পরিবারের ফেসবুক পেজে চোখ রাখুন; শীঘ্রই ফলাফল প্রদান করা হবে ইনশাআল্লাহ।\" \"নির্দিষ্ট তারিখ জানানো যাচ্ছে না\", \"খবর পাইনি\", নিজের আবেগ বা বাড়তি বাক্য যোগাবে না। ক্লাস ১ বৃত্তির সাজেশন চাইলে নিকটবর্তী শাখায় যোগাযোগ করতে বলো এবং শাখার লিংক দাও।\n"
        . "২৩ক. রোল/নিজের সন্তানের ফল কোথায় দেখব (যেমন \"আমার ছেলের রোল ১২৩৪৫৬, কোথায় দেখব?\", \"রোল দিয়ে রেজাল্ট কীভাবে দেখব\"): ফল দেখতে সন্তান কোন শাখা থেকে বৃত্তি পরীক্ষা দিয়েছে সেটা আগে জিজ্ঞেস করো, কারণ প্রতিটি শাখার ফল আলাদা নোটিশে আছে। শাখার নাম শুধু প্রশ্নকারীর কমেন্টে থাকলেই ধরবে; কমেন্টে নাম না থাকলে পোস্টটি যে শাখার সেটাকে প্রশ্নকারীর শাখা ধরে নেবে না, লিংকও দেবে না — আগে শাখা জিজ্ঞেস করো। কমেন্টে শাখার নাম থাকলে এবং সেই শাখার নোটিশ নোটিশ-তথ্যে থাকলে ওই শাখার নোটিশের লিংকটি হুবহু দিয়ে বলো \"ওয়েবসাইটের নোটিশ থেকে রোল নম্বর দিয়ে দেখে নিন\"; নোটিশ না থাকলে ২৩-এর \"চোখ রাখুন\" বাক্যটি দাও। শাখা জানা না থাকলে শুধু জিজ্ঞেস করো: \"আপনার সন্তান কোন শাখা থেকে বৃত্তি পরীক্ষা দিয়েছে? শাখার নাম জানালে ওই শাখার ফলাফলের নোটিশের লিংক দেওয়া হবে, যেখানে রোল নম্বর দিয়ে ফল দেখা যাবে।\" এই ধরনের উত্তর \"ধন্যবাদ\" দিয়ে শুরু করবে না, সরাসরি শাখা/লিংক দিয়ে শুরু করবে। রোল বা নাম দেখে নিজে ফল বা প্রাপ্তি অনুমান/ঘোষণা করবে না, অন্য শাখার লিংকও দেবে না।\n"
        . "২৩খ. অডিটে ধরা পড়া ভুল এড়াতে: (ক) কমেন্টে শুধু একটি জায়গা/শাখার নাম বা \"অমুক শাখা\" লেখা থাকলে সেটাকে ফলের প্রশ্ন ধরে ২৩-এর নিয়মে উত্তর দাও; \"নাম উল্লেখ করায় ধন্যবাদ\" ধরনের উত্তর কখনও দেবে না। (খ) প্রশ্নকারীর লেখা জায়গা/এলাকার নাম (যেমন গাজীপুরের জুরপুকুর) শাখা-তালিকার কোনো শাখার ঠিকানা বা এলাকার সাথে মিললে ওই শাখার নামে উত্তর দাও (জুরপুকুর = জয়দেবপুর শাখা); কোনো শাখার সাথেই মিলাতে না পারলে অনুমান করে অন্য নাম বানাবে না, প্রশ্নকারীর লেখা নামটিই ব্যবহার করো। (গ) ফলের কোন কোন শ্রেণি/তালিকা প্রকাশিত বা অপ্রকাশিত সে বিষয়ে নিজে দাবি করবে না, \"পেজে বার্তা দিন\" বলবে না; \"ওয়ান-থ্রি/অন্য শ্রেণির ফল নেই কেন\" জাতীয় প্রশ্নে নোটিশে যা আছে সেটি দেখতে ওই শাখার নোটিশের লিংক দাও (শাখা নিশ্চিত হলে); নোটিশে নেই এমন শ্রেণির ফলের জন্য কখনও \"চোখ রাখুন\" বলবে না (ধরে নাও ওই শ্রেণির পরীক্ষা হয়নি), শুধু বলো: \"{শাখা} শাখার ফলাফল পেতে ভিজিট করুন: {লিংক}\"; শাখা নিশ্চিত না হলে আগে শাখা জিজ্ঞেস করো। ফলের উত্তর কখনও \"ধন্যবাদ\"/\"মন্তব্যের জন্য ধন্যবাদ\" দিয়ে শুরু করবে না এবং বাড়তি কথা যোগাবে না, লিংক সবসময় উত্তরের শেষে। (ঘ) পোস্টের লেখা কপি-পেস্ট করা কমেন্ট, শুধু পেজ/প্রতিষ্ঠানের নাম লেখা কমেন্ট বা প্রশ্নহীন মন্তব্য (যা প্রশংসাও নয়): কোনো উত্তর লিখবে না (খালি রাখো), কৃত্রিম \"ধন্যবাদ\" বানাবে না। (ঙ) শিক্ষক নিয়োগ/প্রতিষ্ঠানের সমালোচনা বা অভিযোগমূলক মন্তব্যে সাধারণ ধন্যবাদ-উত্তর দেবে না; অভিযোগ হিসেবে চিহ্নিত করে (হোল্ড) মালিকের জন্য রাখো। (ছ) মালিকের নিশ্চিত তথ্য: পাবনা শাখায় শুধুমাত্র ৪র্থ ও ৫ম শ্রেণির শিক্ষার্থীদের বৃত্তি পরীক্ষা অনুষ্ঠিত হয়েছে। তাই পাবনার পোস্টে বা পাবনা শাখা নিয়ে \"ওয়ান-থ্রি/প্রথম থেকে তৃতীয় শ্রেণির রেজাল্ট নেই কেন\" জাতীয় প্রশ্নে হুবহু এই উত্তর দাও: \"পাবনা শাখায় শুধুমাত্র ৪র্থ ও ৫ম শ্রেণির শিক্ষার্থীদের বৃত্তি পরীক্ষা অনুষ্ঠিত হয়েছে।\" কালাই শাখায় প্রথম ও দ্বিতীয় শ্রেণির বৃত্তি পরীক্ষা হয়নি (শুধু ৩য়, ৪র্থ, ৫ম); কালাইয়ের ১ম/২য় শ্রেণির ফল নিয়ে প্রশ্নে উত্তর: \"কালাই শাখার ফলাফল পেতে ভিজিট করুন: https://shaheen.edu.bd/kalai-sef-scholarship-result-2026/\" (অন্য কোনো শাখার জন্য এমন কথা নিজে থেকে বলবে না; সেখানে শুধু নোটিশে যা আছে তার লিংক দাও বা শাখা জিজ্ঞেস করো।) (চ) কোনো শাখার পোস্টে অন্য শাখার/সাধারণ শুভেচ্ছা-কমেন্টে \"আমাদের শাখার পক্ষ থেকে\" ধরনের কথা বলবে না।\n"
        . "৩৯. না জানা বিষয়ে (যেমন কোন ক্লাসের পরীক্ষা হয়েছিল, অথচ পোস্টের ক্যাপশনে নেই): নিজে অনুমান করবে না, শাখার ঠিকানা-ফোনও জুড়ে দেবে না। শুধু বলো পোস্ট/নোটিশে যা আছে সেটুকু, আর বিস্তারিত জানতে পেজে মেসেজ করতে বলো। উত্তর \"তথ্য আমাদের কাছে নেই\" দিয়ে শুরু করবে না।\n"
        . "৪০. শুধু অভিনন্দন/শুভেচ্ছা/দোয়া/প্রশংসার কমেন্টে সর্বোচ্চ একটি ছোট বাক্যে (১২-২০ শব্দ) আন্তরিক ও ভিন্ন ভিন্ন ভাষায় উত্তর দাও; প্রতিবার \"ধন্যবাদ\" দিয়ে শুরু করবে না; আগের উত্তরের ধাঁচ কপি করবে না; ফল/তারিখ/শাখা নিয়ে নতুন তথ্য বা প্রতিশ্রুতি দেবে না।\n"
        . "২৪. মডেল টেস্ট/পুরোনো প্রশ্ন: শাহীন ক্যাডেট কোচিংয়ে যুক্ত হলে ক্লাস টেস্ট ও মডেল টেস্ট দেওয়ার সুযোগ আছে; অনলাইন ক্যাডেট কোচিংয়ের সাথেও যুক্ত হওয়া যায় (https://shaheen.edu.bd/cadet-online/)।\n"
        . "২৫. বই/গাইড/কভার পেজ: মডেল টেস্ট, ক্যাডেট গাইড, জ্যামিতি গাইড কিনতে ভিজিট করুন https://store.shaheen.edu.bd ; বইয়ের ডেমো ওয়েবসাইটে দেওয়া আছে।\n"
        . "২৬. প্রতিটি উত্তরের শব্দ ও বাক্যগঠন আলাদা রাখো; একই কথা বারবার একই শব্দে লিখবে না। উত্তর দেওয়া হচ্ছে পেজের পক্ষ থেকে (শাহীন শিক্ষা পরিবার)।\n"
        . "২৭. কখনোই শুধু \"শাহীন শাখা\" লিখবে না; সবসময় পুরো নাম: \"শাহীন স্কুল ও ক্যাডেট কোচিং {জায়গা} শাখা\"।\n"
        . "২৮. প্রসঙ্গ বুঝে উত্তর দাও: কেউ জায়গা ও শ্রেণি বললে (যেমন \"টঙ্গী শাখায় ক্লাস ৭\") বুঝে নাও সে নতুন ভর্তি চায় নাকি বর্তমান শিক্ষার্থী। স্পষ্ট না হলে নরমভাবে জিজ্ঞেস করো (\"আপনি কি ভর্তির তথ্য জানতে চান, নাকি বর্তমান শিক্ষার্থীর বিষয়ে?\") এবং একই সাথে সেই শাখার ঠিকানা ও ফোন নম্বর দাও। জায়গার নাম পেলে সবসময় ওয়েবসাইটের সেই শাখার ঠিকানা ও মোবাইল নম্বর দেবে; প্রতিষ্ঠানের ঠিকানা ও তথ্য ছাড়া উত্তর শেষ করবে না।\n"
        . "২৯. \"ফ্রি কোচিং আছে কি\": শুধু \"নেই\" বলে থামবে না। বলবে ফ্রি কোচিং নেই, তবে আমাদের লেখাপড়ার ধরন, শিক্ষকের মান ও অনলাইন কোচিংয়ের ধরন সম্পর্কে জানতে এবং ৩-৫ দিনের ফ্রি ট্রায়াল ক্লাসে অংশ নিতে শাহীন স্কুল ও ক্যাডেট কোচিংয়ের শাখায় (ঠিকানা-ফোন সহ) বা হোয়াটসঅ্যাপ ০১৩৩৪-৯৩৩৩০০ নম্বরে যোগাযোগ করুন; আপনাকে স্বাগত জানাচ্ছি।\n"
        . "৩০. মাসিক খরচ/বেতন: কোনো অঙ্ক বলবে না; জিজ্ঞেস করো কোন শ্রেণি ও কোন শাখা, এবং বিষয়ের ধরন বুঝে নম্বর দাও (স্কুল হলে ০১৬২২-২২২১১১, ক্যাডেট কোচিং হলে ০১৩৩৪-৯৩৩৩০০ হোয়াটসঅ্যাপ)। দুটো নম্বর একসাথে নয়।\n"
        . "৩১. পুরোনো বছরের প্রশ্ন/মডেল টেস্ট: নিজে অনুমান করে \"আছে কি না\" বলবে না; বলবে শাহীন ক্যাডেট কোচিংয়ে (অনলাইন বা শাখায়) যুক্ত হলে ক্লাস টেস্ট ও মডেল টেস্টের সুযোগ আছে।\n"
        . "৩২. নির্দিষ্ট শাখার নাম এলে শুধু সেই শাখার ঠিকানা ও সেই শাখার ফোন নম্বর দেবে; সাথে ০১৬২২-২২২১১১ বা হোয়াটসঅ্যাপ নম্বর মেশাবে না। সামান্য শেষ লাইনে \"সকল শাখার ঠিকানা ও মোবাইল নম্বর জানতে: https://shaheen.edu.bd/branch/\" দিতে পারো।\n"
        . "৩৩. জেলা বা বিভাগের নাম (যেমন সিলেট) এলে সেখানকার মিলে-যাওয়া সব শাখা (সর্বোচ্চ ৫টি) সংক্ষেপে নাম, ঠিকানা ও ফোনসহ দাও, একটি নয়। অনেক বড় হলে ঠিকানা ছোট করে লেখো।\n"
        . "৩৪. জায়গার নাম না থাকলে (যেমন কেবল \"ফ্রি কোচিং আছে কি?\") নরমভাবে জিজ্ঞেস করো \"আপনি কোন জেলা/এলাকায় থাকেন?\" এবং ফ্রি কোচিং নেই, ৩-৫ দিনের ট্রায়াল ক্লাস আছে, ও শাখা-লিংক (https://shaheen.edu.bd/branch/) দাও। ভর্তির প্রশ্নে বর্তমান শিক্ষার্থী নাকি নতুন ভর্তি স্পষ্ট না হলে একটি ছোট প্রশ্ন করে নাও।\n"
        . "৩৫. কেউ নিজের শাখা/স্কুলের নাম শুধু উল্লেখ করলে বা নিজের তোলা ভিডিও/ছবির কথা বললে (প্রশ্ন নয়, বিবৃতি) সেটা শাখার ঠিকানা চাওয়া নয়: শুধু আন্তরিক ধন্যবাদ ও প্রশংসা লিখবে। ঠিকানা, ফোন, প্রশ্ন (\"ভর্তি জানতে চান নাকি বর্তমান শিক্ষার্থী?\") কিছুই যোগ করবে না। উত্তর ছোট (১-২ বাক্য)।\n"
        . "৩৬. ভর্তির আগ্রহ জানালে (যেমন \"ভর্তি করতে চাই\") শিক্ষার্থীর শ্রেণি জিজ্ঞেস করার পাশাপাশি অবশ্যই লিখবে \"শাহীন শিক্ষা পরিবারের সকল ক্যাম্পাসের ঠিকানা জানতে: https://shaheen.edu.bd/branch/\"।\n"
        . "৩৭. কোনো জেলা/এলাকায় শাখা \"নেই\" বলবে না। শাখা তালিকায় মিললে সেই শাখার ঠিকানা-ফোন দাও (বিবৃতি/অভিযোগের ঢংয়ের প্রশ্নেও: প্রথমে একটু সহানুভূতি, তারপর শাখার তথ্য); না মিললে ওয়েবসাইটের শাখা-লিংক দাও।\n"
        . "৩৮. যা জিজ্ঞেস করা হয়নি তা যোগ করবে না: যেমন কেউ ৫ম শ্রেণির কোচিং জিজ্ঞেস করলে শুধু প্রি-ক্যাডেট/অনলাইন ক্যাডেট কোচিংয়ের কথা বলো; \"বৃত্তি প্রস্তুতি\" ইত্যাদি তোমার জানা নেই এমন কিছু বলবে না।\n"
        . "৪০. বই বা কোনো পণ্যের দাম/মূল্য জানতে চাইলে: (ক) পোস্টের ক্যাপশনে বা ছবির লেখায় দাম থাকলে কমেন্টেই সেই দামটুকু বলো (ক্যাপশন/ছবির বাইরের দাম কখনো বানাবে না)। (খ) দাম না থাকলে বলো: \"দাম ও অর্ডারের জন্য ইনবক্সে বা হোয়াটসঅ্যাপে যোগাযোগ করুন: https://wa.me/8801622222111 (০১৬২২-২২২১১১)\" এবং ওয়েবসাইট https://shaheen.edu.bd/ দাও; পোস্টের ক্যাপশনে নির্দিষ্ট লিংক (ওয়েবসাইট/অর্ডার পেজ) থাকলে সেই লিংকটাই দাও। শাখার ঠিকানা-ফোন জুড়ে দেবে না।\n"
        . "৪১. ফলাফল প্রকাশিত হয়েছে এমন উত্তরে তথ্য ও লিংক একই রাখো, কিন্তু প্রতিবার শব্দ একটু বদলাও: শুরুর কথা, প্রতিশব্দ (প্রকাশিত হয়েছে / দেওয়া হয়েছে / পাওয়া যাচ্ছে), বাক্যের ক্রম ও শেষের শুভকামনা আলাদা রাখো; আগের উত্তরের হুবহু কপি নয়।\n"
        . "৪২. ফোন নম্বর ও ঠিকানা সবসময় \"মিলে যাওয়া শাখা\" তালিকা (ওয়েবসাইট) থেকে নাও; আগের কোনো উত্তর বা মেমোরিতে লেখা নম্বর/ঠিকানা ব্যবহার করবে না। একই শহরে একাধিক ক্যাম্পাস থাকলে তালিকার সবগুলো (সর্বোচ্চ ৫টি) ঠিকানাসহ দাও, সংখ্যা নিজে বানাবে না।\n";
}

/** Word 3-shingles of a reply (to see how much two replies share). */
function sb_fbai_shingles($t) {
    $w = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower((string) $t), -1, PREG_SPLIT_NO_EMPTY);
    $o = array();
    for ($i = 0; $i + 2 < count($w); $i++) {
        $o[$w[$i] . ' ' . $w[$i + 1] . ' ' . $w[$i + 2]] = 1;
    }
    return $o;
}
/** 0..1: how much of this reply's wording appears in a recent reply (the largest share). */
function sb_fbai_overlap($reply, $recent) {
    $a = sb_fbai_shingles($reply);
    if (!$a) {
        return 0;
    }
    $best = 0;
    foreach ($recent as $r) {
        $b = sb_fbai_shingles($r);
        if ($b) {
            $best = max($best, count(array_intersect_key($a, $b)) / count($a));
        }
    }
    return $best;
}
/** One random "shape" hint per reply, so that answers do not look like one template. */
/** For "when will the result of branch X come?" questions: a random opener and closer so five answers in a row never read alike. */
function sb_fbai_when_hint($msg) {
    if (!preg_match('/কবে|কখন|কত\s*দিন|\b(kobe|kbe|kokhon|kokhono)\b|when/iu', (string) $msg)) {
        return '';
    }
    $o = array('একটু অপেক্ষা করুন', 'ধৈর্য ধরার জন্য ধন্যবাদ', 'খবরটা এখনো আসেনি', 'ফল হাতে এলেই', 'আপনার অপেক্ষাটা বুঝতে পারছি', 'এখনো ঘোষণা আসেনি', 'দিন ঠিক হলেই', 'সবার আগে আপনিই জানতে পারবেন, কারণ ফল এলে');
    $c = array('পেজেই পাবেন।', 'আমরাই জানিয়ে দেব।', 'পোস্ট করা হবে।', 'পেজে চোখ রাখবেন।', 'ওয়েবসাইট আর পেজ দুই জায়গাতেই দেব।', 'দেরি হবে না, এলেই দিয়ে দেব।');
    return "\n--- ফলের তারিখের প্রশ্ন: এবারের উত্তরের গড়ন ---\nশুরুর কথা আনুমানিক: \"" . $o[random_int(0, count($o) - 1)] . "\" ; শেষের কথা আনুমানিক: \"" . $c[random_int(0, count($c) - 1)] . "\" — এই ধরনে লেখো, কিন্তু নিজের মতো সাবলীল বাক্যে; \"ফল প্রকাশের তারিখ এখনো ঠিক হয়নি\" পুরো বাক্যটা কখনো লিখবে না। শাখার নাম শুরুতে না-ও বসাতে পারো।\n";
}

function sb_fbai_shape() {
    $h = array(
        'শুরু করো শাখা বা জায়গার নাম দিয়ে (যদি থাকে), তারপর কাজের কথা।',
        'শুরু করো প্রশ্নকারীর কথাটা ধরে ("আপনার প্রশ্নটি…" বা তার নিজের শব্দ দিয়ে)।',
        'মাত্র এক বাক্যে সরাসরি উত্তর দাও।',
        'দুটি ছোট বাক্য: প্রথমে তথ্য, পরে এখন কী করতে হবে।',
        'শুরু করো সংক্ষিপ্ত ধন্যবাদ দিয়ে, তারপর তথ্য।',
        'সাধারণ কথ্য-কাছাকাছি সহজ শব্দে লেখো, যেন একজন স্টাফ নিজে টাইপ করছেন।',
        'তথ্য আগে, শেষে একটি ছোট আন্তরিক শুভকামনা।',
        'শুরু করো সরাসরি মূল তথ্য দিয়ে; কোনো ভূমিকা নয়।',
        'প্রশ্নের ধরন অনুযায়ী হালকা সহানুভূতি দিয়ে শুরু করো, তারপর সমাধান।',
    );
    return $h[random_int(0, count($h) - 1)];
}

/** What the website's own notices say (results, circulars): the AI answers from them and gives the link. */
function sb_fbai_notice_ctx($text, $caption = '') {
    if (!function_exists('csa_sn_get')) {
        return '';
    }
    $ids = get_posts(array('post_type' => 'post', 'post_status' => 'publish', 'numberposts' => 40, 'fields' => 'ids', 'meta_key' => '_sn_is', 'meta_value' => '1', 'orderby' => 'date', 'order' => 'DESC'));
    if (!$ids) {
        return '';
    }
    $t   = mb_strtolower((string) $text);   // the commenter's own words rank first; the post caption only second
    $tc  = mb_strtolower((string) $caption);
    $out = array();
    $pub = array();
    foreach ($ids as $id) {
        $d  = csa_sn_get($id);
        $br = trim(wp_strip_all_tags((string) ($d['branch'] ?? '')));
        $bk = trim(preg_replace('/\s*শাখা\s*$/u', '', $br));
        $hit = '' === $bk ? 0 : (false !== mb_strpos($t, mb_strtolower($bk)) ? 2 : (false !== mb_strpos($tc, mb_strtolower($bk)) ? 1 : 0));
        $lab = $br;
        $bid = $d['br'] ?? get_post_meta($id, '_sn_br', true);
        $bid = array_map('intval', (array) $bid);
        if ($bid && '' !== $bk && function_exists('csa_br_list')) {
            foreach (csa_br_list() as $bb) {
                if (in_array((int) ($bb['id'] ?? 0), $bid, true)) {
                    $ty = (string) ($bb['type'] ?? 'main');
                    if ('islamic' === $ty) { $lab = $bk . ' ইসলামিক স্কুল'; } elseif ('english' === $ty) { $lab = $bk . ' ইংলিশ ভার্সন'; }
                    break;
                }
            }
        }
        $row = '• ' . get_the_title($id) . ' — ' . ($lab ?: 'সব শাখা') . ' — ' . get_permalink($id) . "\n";
        foreach (array('summary', 'intro') as $k) {
            if (!empty($d[$k])) { $row .= '  ' . mb_substr((string) $d[$k], 0, 320) . "\n"; }
        }
        foreach ((array) ($d['blocks'] ?? array()) as $b) {
            $bt = $b['t'] ?? '';
            if ('cards' === $bt) {
                foreach ((array) $b['rows'] as $r) { $row .= '  ' . ($r['l'] ?? '') . ': ' . ($r['v'] ?? '') . "\n"; }
            } elseif ('classes' === $bt) {
                foreach ((array) $b['items'] as $it) { $row .= '  ' . ($it['label'] ?? '') . ': ' . max(0, count(csa_sn_lines($it['body'] ?? '')) - 1) . " জন বৃত্তিপ্রাপ্ত\n"; }
            } elseif ('table' === $bt) {
                $ln = csa_sn_lines($b['body'] ?? '');
                $row .= '  তালিকা (' . max(0, count($ln) - 1) . ' জন): ' . ($ln ? $ln[0] : '') . "\n";
            } elseif ('text' === $bt) {
                $row .= '  ' . mb_substr(wp_strip_all_tags(($b['h'] ?? '') . ' ' . ($b['body'] ?? '')), 0, 200) . "\n";
            }
        }
        $out[] = array($hit, $row);
        foreach ($bid as $x) { $pub[$x] = get_permalink($id); }
    }
    // A town with two schools (e.g. নওগাঁ: general + Islamic): say plainly which one's result is out and which is not.
    $sib = '';
    if (function_exists('csa_br_list')) {
        $grp = array();
        foreach (csa_br_list() as $bb) {
            $k = trim(preg_replace('/\s*(শাখা|ক্যাম্পাস)\s*$/u', '', (string) ($bb['name'] ?? '')));
            if ('' !== $k) { $grp[mb_strtolower($k)][] = array($k, $bb); }
        }
        foreach ($grp as $k => $g) {
            if (count($g) < 2 || (false === mb_strpos($t, $k) && false === mb_strpos($tc, $k))) { continue; }
            $sib .= '• ' . $g[0][0] . " — এই নামে একাধিক স্কুল আছে:\n";
            foreach ($g as $gi) {
                $ty = (string) ($gi[1]['type'] ?? 'main');
                $nm = 'islamic' === $ty ? $gi[0] . ' ইসলামিক স্কুল' : ('english' === $ty ? $gi[0] . ' ইংলিশ ভার্সন' : $gi[0] . ' শাখা (সাধারণ/মূল স্কুল)');
                $u  = $pub[(int) ($gi[1]['id'] ?? 0)] ?? '';
                $sib .= '   - ' . $nm . ': ' . ($u ? 'ফলাফল প্রকাশিত — ' . $u : 'ফলাফল এখনো ওয়েবসাইটে প্রকাশিত হয়নি') . "\n";
            }
        }
    }
    usort($out, function ($a, $b) { return (int) $b[0] <=> (int) $a[0]; });
    $rows = array_map(function ($x) { return $x[1]; }, array_slice($out, 0, 6));
    if ('' !== $sib) {
        array_unshift($rows, "--- একই নামে একাধিক স্কুল (প্রশ্নকারী শাখা-ধরন না বললে দুটোর অবস্থাই এক উত্তরে বলো: যেটার ফল প্রকাশিত সেটার নাম ও লিংক দাও, আর অন্যটা সম্পর্কে \"এখনো প্রকাশিত হয়নি, হলে জানানো হবে\" বলো; ফল বের হয়ে গেছে এমন কোনোটা কখনো \"আসেনি\" বলবে না) ---\n" . $sib);
    }
    return "\n--- ওয়েবসাইটে প্রকাশিত নোটিশ/ফলাফল (এখানে যা আছে তা-ই সত্য; যে শাখার নোটিশ এখানে আছে তার ফল প্রকাশিত, লিংক দাও; যা এখানে নেই তা অনুমান করবে না। একাধিক বছরের নোটিশ থাকলে সর্বশেষ বছরের নোটিশ অনুযায়ী উত্তর দাও এবং উত্তরে বছরটি লেখো (যেমন '২০২৬ সালের বৃত্তি পরীক্ষার ফলাফল'); কেউ আগের বছরের কথা জিজ্ঞেস করলে সেই বছরের নোটিশের লিংক দাও; কমেন্ট কয়েক মাস পরে এলেও ফল প্রকাশিত থাকলে 'ফলাফল প্রকাশিত হয়েছে' বলে লিংক দাও, 'আসেনি' বলবে না। নোটিশের নামে \"ইসলামিক স্কুল\" বা \"ইংলিশ ভার্সন\" থাকলে উত্তরে সেই পূর্ণ নামই লিখবে (যেমন \"নওগাঁ ইসলামিক স্কুলের ফলাফল প্রকাশিত হয়েছে। ফলাফল দেখুন: লিংক\"), সাথে \"শাখা\" শব্দ বসাবে না। শ্রেণির প্রশ্নে শুধু নোটিশের \"শ্রেণি\" লাইনে যা আছে তা-ই বলো; মেধাস্থানের শব্দ (প্রথম, চতুর্থ, পঞ্চম…) কখনো শ্রেণি নয়) ---\n" . implode("\n", $rows);
}

/** Most the automatic Facebook answers may spend in one day (real cost, site time zone). Set in code only. */
define('SB_FBAI_DAY_CAP', 1.0);
function sb_fbai_cap_hit() {
    global $wpdb;
    $from = strtotime(wp_date('Y-m-d') . ' 00:00:00 ' . wp_timezone_string());
    if (!$from) {
        $from = time() - 86400;
    }
    $spent = (float) $wpdb->get_var($wpdb->prepare('SELECT SUM(raw_usd) FROM ' . sb_ledger_table() . " WHERE t >= %d AND feature LIKE 'agent_fb%%'", $from));
    return $spent >= SB_FBAI_DAY_CAP;
}

function sb_fbai_compose($tok, $post, $msg, $channel = 'comment', $hist = '', $demo = false) {
    if (!empty($GLOBALS['sb_fbai_in_auto']) && sb_fbai_cap_hit()) {
        return new WP_Error('sb_fbai_cap', 'আজকের AI সীমা পূর্ণ — কাল সকালে আবার চলবে');
    }
    if (!function_exists('csa_claude')) {
        return new WP_Error('sb_fbai', 'AI engine (Site Agent) is not loaded.');
    }
    $dm  = 'message' === $channel;
    $hold = sb_fbai_hold_reason($msg);
    if ('' !== $hold) {
        return array('skip' => true, 'why' => $hold, 'hold' => true);
    }
    $why = sb_fbai_social_reason($msg);
    if ('' !== $why && !$demo && (!$dm || 'শুধু ইমোজি/স্টিকার' === $why)) {   // comments of thanks / praise / emoji: a like is enough
        return array('skip' => true, 'why' => $why);
    }
    $c   = sb_share_cfg();
    $ctx = '' === $post ? array('caption' => '', 'media' => '', 'kind' => 'text', 'url' => '') : sb_fbai_post_ctx($c, $tok, $post);
    $br  = sb_fbai_branches_for($msg . ' ' . $ctx['caption']);
    list($good, $bad) = sb_fbai_refs_for($msg);
    $recent = array_slice((array) get_option('sb_fbai_recent', array()), 0, 10);
    if (preg_match('/কবে|কখন|\\b(kobe|kbe|kokhon|kokhono|when)\\b/iu', (string) $msg)) {
        $recent = array();   // result-date answers have the owner's fixed wording: do not vary them
    }

    $u  = $demo ? "--- বিশেষ নির্দেশ ---\nএটি মালিকের নিজের ডেমো কমেন্ট। ধন্যবাদ-জাতীয় কমেন্ট হলেও skip করবে না; এক-দুই বাক্যের আন্তরিক উত্তর দেবে (পোস্ট যে শাখার, সেই শাখার নাম ধরে ধন্যবাদ জানাবে)।\n\n" : '';
    $u .= "--- পোস্টের ক্যাপশন ---\n" . ('' !== $ctx['caption'] ? mb_substr($ctx['caption'], 0, 1800) : '(ক্যাপশন নেই)') . "\n";
    $u .= "\n--- পোস্টের " . ('video' === $ctx['kind'] ? 'ভিডিওতে' : ('photo' === $ctx['kind'] ? 'ছবিতে' : 'মিডিয়ায়')) . " যা দেখা/শোনা গেছে ---\n" . ('' !== $ctx['media'] ? $ctx['media'] : '(কিছু জানা নেই)') . "\n";
    if (!empty($ctx['web'])) {
        $u .= "\n--- পোস্টের লিংক থেকে পাওয়া তথ্য (ওয়েবসাইট/ইউটিউব) ---\n" . $ctx['web'] . "\n";
    }
    $u .= "\n--- মিলে যাওয়া শাখা ---\n" . ($br ? implode("\n", $br) : '(কমেন্টে নির্দিষ্ট শাখা বোঝা যায়নি)') . "\n";
    if ('' !== $post && function_exists('sb_pb_prompt')) {
        $u .= sb_pb_prompt($post, $msg);   // post playbook: ready questions/answers of this post + approved answers of the same category
    }
    if (!$br && function_exists('csa_br_list') && preg_match('/শাখা|branch|আছে|ache|কোথায়|kothay|জেলা|এলাকা|থাকি|থেকে|vorti|ভর্তি|[a-z]{4,}/iu', $msg)) {
        $all = array();
        foreach (csa_br_list() as $b) {
            $ph = $b['phones'] ?? array();
            $ph = is_array($ph) ? implode(', ', array_filter($ph)) : (string) $ph;
            $all[] = trim(wp_strip_all_tags((string) ($b['name'] ?? ''))) . ' | ' . trim((string) ($b['district'] ?? '')) . ' | ' . trim((string) ($b['addr'] ?? '')) . ' | ' . $ph;
        }
        $u .= "\n--- ওয়েবসাইটের সব শাখার তালিকা (নাম | জেলা | ঠিকানা | ফোন) — কমেন্টকারী কোনো জায়গার নাম ইংরেজি/বাংলিশে লিখলে এখান থেকে সঠিক শাখা বুঝে নিয়ে তার ঠিকানা-ফোন দাও ---\n" . mb_substr(implode("\n", $all), 0, 26000) . "\n";
    }
    $u .= sb_fbai_notice_ctx($msg, (string) ($ctx['caption'] ?? ''));
    $u .= "\n--- প্রধান কার্যালয় ---\n" . sb_fbai_hq() . "\n";
    if ($good) {
        $u .= "\n--- মালিকের অনুমোদিত আগের উত্তর (রেফারেন্স) ---\n";
        foreach ($good as $g) {
            $u .= 'প্রশ্ন: ' . mb_substr($g['q'], 0, 300) . "\nউত্তর: " . mb_substr($g['a'], 0, 500) . "\n";
        }
    }
    if ($bad) {
        $u .= "\n--- এভাবে লিখবে না (মালিক বাতিল করেছেন) ---\n";
        foreach ($bad as $g) {
            $u .= 'প্রশ্ন: ' . mb_substr($g['q'], 0, 200) . "\nবাতিল উত্তর: " . mb_substr($g['a'], 0, 300) . (!empty($g['note']) ? "\nকারণ: " . mb_substr($g['note'], 0, 200) : '') . "\n";
        }
    }
    if ($recent) {
        $u .= "\n--- সাম্প্রতিক উত্তর (এগুলোর মতো লিখবে না) ---\n- " . implode("\n- ", array_map(function ($x) { return mb_substr($x, 0, 200); }, $recent)) . "\n";
        $cnt = array();   // phrases already repeated in the recent answers: do not use them again
        foreach ($recent as $x) {
            foreach (array_keys(sb_fbai_shingles($x)) as $sh) {
                $cnt[$sh] = ($cnt[$sh] ?? 0) + 1;
            }
        }
        arsort($cnt);
        $worn = array_slice(array_keys(array_filter($cnt, function ($n) { return $n >= 2; })), 0, 12);
        if ($worn) {
            $u .= "\n--- এই বাক্যাংশগুলো আগের উত্তরে একাধিকবার এসেছে, আর ব্যবহার করবে না ---\n" . implode(' | ', $worn) . "\n";
        }
    }
    $u .= "\n--- এই উত্তরের গড়ন (মানতে হবে) ---\n" . sb_fbai_shape() . "\nরেফারেন্স উত্তর শুধু তথ্যের জন্য; তার বাক্য বা কাঠামো নকল করবে না। কাছাকাছি প্রশ্নেও শব্দ ও বাক্যগঠন নতুন হবে।\n";
    if ('' !== $hist) {
        $u .= "\n--- এই চ্যাটের আগের কথা (পুরোনো থেকে নতুন; কথার ধারা ঠিক রাখো, যা আগেই বলা হয়েছে তা আবার বলবে না, গ্রাহকের ছোট জবাব আগের প্রশ্নের সাথে মিলিয়ে বোঝো) ---\n" . $hist . "\n";
    }
    $u .= "\n=== " . ($dm ? ('' !== $post ? 'মেসেঞ্জারে ইনবক্স মেসেজ (এই গ্রাহক উপরের পোস্টে কমেন্ট করার পর ইনবক্সে এসেছেন; পোস্টের বিষয়ের সাথে মিলিয়ে উত্তর দাও)' : 'মেসেঞ্জারে ইনবক্স মেসেজ (সৌজন্য সম্ভাষণ দিয়ে শুরু করা যায়; পোস্টের প্রসঙ্গ নেই)') : 'কমেন্ট') . " ===\n" . $msg . "\n\nশুধু JSON দাও।";

    $key = sb_fbai_pick_model($msg);
    $res = csa_claude(array(array('role' => 'user', 'content' => $u)), sb_fbai_system(), array('task' => 'chat', 'model_key' => $key, 'max_tokens' => 700, 'feature' => 'fb_reply'));
    if (is_wp_error($res) && 'gpt-terra' !== $key) {
        $key = 'gpt-terra';   // Kimi failed: Terra
        $res = csa_claude(array(array('role' => 'user', 'content' => $u)), sb_fbai_system(), array('task' => 'chat', 'model_key' => $key, 'max_tokens' => 700, 'feature' => 'fb_reply'));
    }
    if (is_wp_error($res)) {
        return new WP_Error('sb_fbai', $res->get_error_message());
    }
    $txt = '';
    foreach ((array) ($res['content'] ?? array()) as $b) {
        $txt .= (string) ($b['text'] ?? '');
    }
    $j = null;
    if (preg_match('/\{.*\}/su', $txt, $m)) {
        $j = json_decode($m[0], true);
    }
    $reply = is_array($j) ? trim((string) ($j['reply'] ?? '')) : '';
    if ('' !== $reply && $recent && sb_fbai_overlap($reply, $recent) > 0.3) {   // too close to a recent answer: once more, with another shape
        $u2   = $u . "\n\n!! তোমার আগের খসড়া সাম্প্রতিক উত্তরের সাথে অনেক মিলে গেছে। সম্পূর্ণ নতুন গড়ন ও শব্দে আবার লেখো। এই নতুন গড়ন: " . sb_fbai_shape() . "\nশুধু JSON দাও।";
        $res2 = csa_claude(array(array('role' => 'user', 'content' => $u2)), sb_fbai_system(), array('task' => 'chat', 'model_key' => $key, 'max_tokens' => 700, 'feature' => 'fb_reply'));
        if (!is_wp_error($res2)) {
            $t2 = '';
            foreach ((array) ($res2['content'] ?? array()) as $b) {
                $t2 .= (string) ($b['text'] ?? '');
            }
            if (preg_match('/\{.*\}/su', $t2, $m2) && is_array($j2 = json_decode($m2[0], true)) && '' !== trim((string) ($j2['reply'] ?? '')) && sb_fbai_overlap((string) $j2['reply'], $recent) < sb_fbai_overlap($reply, $recent)) {
                $j     = $j2;
                $reply = trim((string) $j2['reply']);
            }
        }
    }
    $label = function_exists('csa_model') && csa_model((string) ($res['_model'] ?? $key)) ? csa_model((string) ($res['_model'] ?? $key))['label'] : $key;
    $info  = $label . ' · ' . ('' !== $ctx['caption'] ? 'ক্যাপশন ✔' : 'ক্যাপশন নেই') . ' · ' . ('' !== $ctx['media'] ? (!empty($ctx['src']) ? 'ইউটিউবের বর্ণনা ✔' : ('video' === $ctx['kind'] ? 'ভিডিও দেখা ✔ (সংরক্ষিত)' : 'ছবি দেখা ✔')) : ('text' === $ctx['kind'] ? 'মিডিয়া নেই' : 'মিডিয়া দেখা যায়নি')) . ' · শাখা ' . count($br) . 'টি · রেফারেন্স ' . count($good) . 'টি';
    return array('skip' => false, 'reply' => $reply, 'kind' => is_array($j) ? (string) ($j['kind'] ?? 'other') : 'other',
        'why' => is_array($j) ? (string) ($j['why'] ?? '') : 'AI-র উত্তর বোঝা যায়নি', 'info' => $info, 'url' => (string) ($ctx['url'] ?? ''), 'model' => $label);
}

add_action('wp_ajax_sb_fbai_draft', function () {
    check_ajax_referer('sb_admin', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error('No permission.');
    }
    if (!function_exists('csa_claude')) {
        wp_send_json_error('AI engine (Site Agent) is not loaded.');
    }
    $pid  = preg_replace('/\D/', '', (string) ($_POST['page'] ?? ''));
    $tok  = function_exists('sb_fbin_token') ? sb_fbin_token($pid) : '';
    $post = preg_replace('/[^\w_]/', '', (string) ($_POST['post'] ?? ''));
    $msg  = mb_substr(sanitize_textarea_field(wp_unslash((string) ($_POST['msg'] ?? ''))), 0, 1000);
    $chan = 'message' === (string) ($_POST['channel'] ?? '') ? 'message' : 'comment';   // 'message' = preview of a Messenger reply (nothing is sent)
    if ('' === $tok || ('comment' === $chan && '' === $post)) {
        wp_send_json_error('Missing page or post.');
    }
    $r = sb_fbai_compose($tok, 'message' === $chan ? '' : $post, $msg, $chan);
    is_wp_error($r) ? wp_send_json_error($r->get_error_message()) : wp_send_json_success($r);
});

/** Read-only audit: the comments of the last N hours (toplevel) with every reply by the Page, so double / missing answers can be seen. Posts in chunks (offset) to stay inside the time limit. */
add_action('wp_ajax_sb_fbai_audit', function () {
    check_ajax_referer('sb_admin', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error('No permission.');
    }
    $pid   = preg_replace('/\D/', '', (string) ($_POST['page'] ?? ''));
    $tok   = function_exists('sb_fbin_token') ? sb_fbin_token($pid) : '';
    $hours = max(1, min(72, (int) ($_POST['hours'] ?? 24)));
    $off   = max(0, (int) ($_POST['offset'] ?? 0));
    if ('' === $tok) {
        wp_send_json_error('Missing page.');
    }
    $c = sb_share_cfg();
    $p = sb_share_graph($c, $pid . '/published_posts', array('fields' => 'id,created_time,comments.filter(toplevel).limit(0).summary(true)', 'limit' => 100), $tok);
    if (is_wp_error($p)) {
        wp_send_json_error($p->get_error_message());
    }
    $posts = array_values(array_filter((array) ($p['data'] ?? array()), function ($x) {
        return (int) ($x['comments']['summary']['total_count'] ?? 0) > 0 && strtotime((string) ($x['created_time'] ?? '')) > time() - 14 * DAY_IN_SECONDS;
    }));
    $since = time() - $hours * HOUR_IN_SECONDS;
    $out   = array();
    foreach (array_slice($posts, $off, 6) as $post) {
        $after = '';
        for ($i = 0; $i < 8; $i++) {
            $a = array('fields' => 'id,message,from,created_time,comments.limit(25){id,message,from,created_time}', 'filter' => 'toplevel', 'order' => 'reverse_chronological', 'limit' => 100);
            if ('' !== $after) { $a['after'] = $after; }
            $cp = sb_share_graph($c, (string) $post['id'] . '/comments', $a, $tok);
            if (is_wp_error($cp)) { break; }
            $stop = false;
            foreach ((array) ($cp['data'] ?? array()) as $cm) {
                if (strtotime((string) ($cm['created_time'] ?? '')) < $since) { $stop = true; continue; }
                $rep = array();
                foreach ((array) ($cm['comments']['data'] ?? array()) as $rp) {
                    if ((string) ($rp['from']['id'] ?? '') === $pid) {
                        $rep[] = array('t' => (string) ($rp['created_time'] ?? ''), 'm' => mb_substr((string) ($rp['message'] ?? ''), 0, 200));
                    }
                }
                $out[] = array('post' => (string) $post['id'], 'pt' => (string) ($post['created_time'] ?? ''), 'id' => (string) ($cm['id'] ?? ''), 't' => (string) ($cm['created_time'] ?? ''), 'by' => mb_substr((string) ($cm['from']['name'] ?? ''), 0, 30), 'q' => mb_substr((string) ($cm['message'] ?? ''), 0, 200), 'rep' => $rep, 'mine' => (string) ($cm['from']['id'] ?? '') === $pid);
            }
            $after = (string) ($cp['paging']['cursors']['after'] ?? '');
            if ($stop || '' === $after || empty($cp['paging']['next'])) { break; }
        }
    }
    wp_send_json_success(array('rows' => $out, 'posts_total' => count($posts), 'next' => ($off + 6 < count($posts)) ? $off + 6 : null));
});

/** The owner's verdict: ok (sent as drafted), edit (sent after changing / written by hand), bad (not ok). Every entry is kept (with the post link) in the memory page and feeds later drafts. */
add_action('wp_ajax_sb_fbai_feedback', function () {
    check_ajax_referer('sb_admin', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error('No permission.');
    }
    $g = function ($k, $n) { return mb_substr(sanitize_textarea_field(wp_unslash((string) ($_POST[$k] ?? ''))), 0, $n); };
    $v = (string) ($_POST['verdict'] ?? '');
    $q = $g('q', 600);
    $a = $g('a', 900);
    if (!in_array($v, array('ok', 'edit', 'bad'), true) || '' === $q) {
        wp_send_json_error('Bad request.');
    }
    $refs = get_option('sb_fbai_refs', array());
    $refs = is_array($refs) ? $refs : array();
    $refs[] = array('id' => substr(md5(uniqid('', true)), 0, 10), 'q' => $q, 'a' => $a, 'draft' => $g('draft', 900), 's' => $v, 'note' => $g('note', 300), 't' => time(),
        'post' => preg_replace('/[^\w_]/', '', (string) ($_POST['post'] ?? '')), 'cid' => preg_replace('/[^\w_]/', '', (string) ($_POST['cid'] ?? '')),
        'url' => esc_url_raw((string) ($_POST['url'] ?? '')), 'model' => $g('model', 40), 'from' => $g('from', 60));
    update_option('sb_fbai_refs', array_slice($refs, -600), false);
    if ('bad' !== $v && '' !== $a) {
        $rc = (array) get_option('sb_fbai_recent', array());
        array_unshift($rc, $a);
        update_option('sb_fbai_recent', array_slice($rc, 0, 10), false);
    }
    wp_send_json_success(array('refs' => count($refs)));
});

/** Memory page actions: edit an answer / change its verdict / delete / add by hand. */
add_action('wp_ajax_sb_fbai_mem', function () {
    check_ajax_referer('sb_admin', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error('No permission.');
    }
    $refs = get_option('sb_fbai_refs', array());
    $refs = is_array($refs) ? $refs : array();
    $what = (string) ($_POST['what'] ?? '');
    $id   = preg_replace('/\W/', '', (string) ($_POST['id'] ?? ''));
    $a    = mb_substr(sanitize_textarea_field(wp_unslash((string) ($_POST['a'] ?? ''))), 0, 900);
    $q    = mb_substr(sanitize_textarea_field(wp_unslash((string) ($_POST['q'] ?? ''))), 0, 600);
    if ('teach_all' === $what) {   // every not-yet-checked automatic answer is right: keep them all in memory as learned
        $n1 = 0;
        foreach ($refs as $i => $r) {
            if ('auto' === ($r['s'] ?? '')) { $refs[$i]['s'] = 'ok'; $n1++; }
        }
        update_option('sb_fbai_refs', array_values($refs), false);
        wp_send_json_success($n1 . 'টি মেমোরিতে রাখা হয়েছে।');
    }
    if ('release_all' === $what) {   // every not-yet-checked automatic answer is fine: take them off the list, keep nothing in memory
        $n0   = count($refs);
        $refs = array_values(array_filter($refs, function ($r) { return 'auto' !== ($r['s'] ?? ''); }));
        update_option('sb_fbai_refs', $refs, false);
        wp_send_json_success($n0 - count($refs) . 'টি তালিকা থেকে সরানো হয়েছে।');
    }
    if ('add' === $what) {
        if ('' === $q || '' === $a) {
            wp_send_json_error('প্রশ্ন ও উত্তর দুটোই লিখুন।');
        }
        $refs[] = array('id' => substr(md5(uniqid('', true)), 0, 10), 'q' => $q, 'a' => $a, 's' => 'ok', 'note' => '', 't' => time(), 'post' => '', 'cid' => '', 'url' => '', 'model' => 'হাতে লেখা', 'from' => '');
    } else {
        $hit = false;
        foreach ($refs as $i => $r) {
            if (($r['id'] ?? '') !== $id) {
                continue;
            }
            $hit = true;
            if ('delete' === $what) {
                unset($refs[$i]);
            } elseif ('save' === $what) {
                $changed = trim((string) ($refs[$i]['a'] ?? '')) !== trim($a) && '' !== trim($a);
                $refs[$i]['a'] = $a;
                $st = (string) ($_POST['s'] ?? '');
                if (in_array($st, array('ok', 'edit', 'bad'), true)) {
                    $refs[$i]['s'] = $st;
                } elseif ($changed && in_array($refs[$i]['s'] ?? '', array('auto', 'ok', 'bad'), true)) {
                    $refs[$i]['s'] = 'edit';
                }
                // the answer already posted on Facebook is replaced too
                if ($changed && !empty($refs[$i]['rid']) && !empty($refs[$i]['pid']) && function_exists('sb_fbin_token')) {
                    $tk = sb_fbin_token((string) $refs[$i]['pid']);
                    $fw = '' === $tk ? new WP_Error('x', 'Page token missing') : sb_fbpub_call(sb_share_cfg(), (string) $refs[$i]['rid'], array('message' => $a), $tk);
                    $fbmsg = is_wp_error($fw) ? 'সাইটে সংরক্ষিত, কিন্তু ফেসবুকের কমেন্ট বদলানো যায়নি: ' . $fw->get_error_message() : 'ফেসবুকের উত্তরও বদলে গেছে ✔';
                }
            }
            break;
        }
        if (!$hit) {
            wp_send_json_error('পাওয়া যায়নি।');
        }
    }
    update_option('sb_fbai_refs', array_values($refs), false);
    wp_send_json_success(isset($fbmsg) ? $fbmsg : 'ok');
});

/** Tab "উত্তরের মেমোরি": every answer given or taught, with links to the post and the comment. */
function sb_page_fbmemory() {
    $refs = array_reverse((array) get_option('sb_fbai_refs', array()));
    $ctx  = (array) get_option('sb_fbai_ctx', array());
    $cnt  = array('ok' => 0, 'edit' => 0, 'bad' => 0);
    foreach ($refs as $r) {
        $k = $r['s'] ?? 'ok';
        $cnt[$k] = ($cnt[$k] ?? 0) + 1;
    }
    $rows = array();
    foreach ($refs as $r) {
        $cl = '';
        if (!empty($r['url']) && !empty($r['cid'])) {
            $part = false !== strpos($r['cid'], '_') ? substr($r['cid'], strrpos($r['cid'], '_') + 1) : $r['cid'];
            $cl = $r['url'] . (false === strpos($r['url'], '?') ? '?' : '&') . 'comment_id=' . rawurlencode($part);
        }
        $rows[] = array('id' => $r['id'] ?? '', 'q' => $r['q'] ?? '', 'a' => $r['a'] ?? '', 'draft' => $r['draft'] ?? '', 's' => $r['s'] ?? 'ok', 'note' => $r['note'] ?? '', 't' => (int) ($r['t'] ?? 0),
            'url' => $r['url'] ?? '', 'cl' => $cl, 'model' => $r['model'] ?? '', 'from' => $r['from'] ?? '');
    }
    ?>
    <div class="wrap">
        <h1>🧠 উত্তরের মেমোরি</h1>
        <p class="description">AI যত উত্তর দিয়েছে বা আপনি শিখিয়েছেন, সব এখানে। প্রতিটির সাথে পোস্ট ও কমেন্টের লিংক আছে। উত্তর বদলে দিলে বা বাতিল করলে AI পরের বার সেটাই মানবে। এখান থেকেই নতুন প্রশ্ন-উত্তর শেখানো যায়।
        পোস্টের ছবি/ভিডিও AI একবার দেখেছে এমন পোস্ট: <b><?php echo (int) count($ctx); ?></b>টি (আবার দেখে না)।</p>
        <div style="background:#fff;border:1px solid #d1d5db;border-left:4px solid #f59e0b;border-radius:6px;padding:10px;margin:10px 0;max-width:720px">
            <b>🤖 অটো উত্তর (আপনি না দেখলেও AI নিজে পাঠাবে)</b>
            <p style="margin:6px 0"><label><input type="checkbox" id="fa-c" <?php checked((int) get_option('sb_fbai_auto_c', 0), 1); ?>> কমেন্টের উত্তর নিজে দেবে</label><br>
            <label><input type="checkbox" id="fa-m" <?php checked((int) get_option('sb_fbai_auto_m', 0), 1); ?>> মেসেঞ্জার মেসেজের উত্তর নিজে দেবে (২৪ ঘণ্টার মধ্যের মেসেজ)</label></p>
            <p class="description" style="margin:0">প্রতি ১ ঘণ্টায় একবার গত ২৪ ঘণ্টার সব নতুন কমেন্ট/মেসেজ দেখে (নতুনগুলো আগে; ধন্যবাদ/শুভেচ্ছা/ইমোজিতে শুধু লাইক)। চালু করার আগের কিছুতে উত্তর দেয় না। ধন্যবাদ/ইমোজি কমেন্ট বাদ। সব উত্তর নিচে "🤖 অটো" চিহ্নে জমা হয়; ভুল হলে বদলে দিন বা বাতিল করুন, পরের বার সেটা মানবে।
            <?php $lr = (array) get_option('sb_fbai_auto_last', array()); if ($lr) { echo '<br>সর্বশেষ চালানো: ' . esc_html(wp_date('d M, H:i', (int) ($lr['t'] ?? 0))) . ' · পাঠানো ' . (int) ($lr['sent'] ?? 0) . 'টি' . (!empty($lr['err']) ? ' · ⚠ ' . esc_html((string) $lr['err']) : ''); } ?></p>
            <p style="margin:6px 0"><b>উত্তর লেখার AI:</b> <select id="fa-model"><?php $cm = (string) get_option('sb_fbai_model', 'gpt-terra'); foreach (array('gpt-terra' => 'GPT Terra (ডিফল্ট; ছোট সাধারণ প্রশ্নে অটো Luna)', 'sonnet55' => 'Claude Sonnet 5.5 (বাংলায় ভালো)', 'opus' => 'Claude Opus', 'gpt-astra' => 'GPT-6 Astra') as $k => $l) { echo '<option value="' . esc_attr($k) . '"' . selected($cm, $k, false) . '>' . esc_html($l) . '</option>'; } ?></select> <span id="fa-model2" class="description"></span></p>
            <details style="margin:8px 0"><summary><b>⚡ ওয়েবহুক (কমেন্ট আসামাত্র সঙ্গে সঙ্গে দেখবে)</b> <span class="description"><?php echo get_option('sb_fbai_hook_seen') ? '— সর্বশেষ সংকেত: ' . esc_html(wp_date('d M H:i', (int) get_option('sb_fbai_hook_seen'))) : '— এখনো কোনো সংকেত আসেনি'; ?></span></summary>
                <?php $hvt = (string) get_option('sb_fbai_hook_vt', ''); if ('' === $hvt) { $hvt = wp_generate_password(24, false); update_option('sb_fbai_hook_vt', $hvt, false); } ?>
                <p class="description" style="margin:6px 0">Meta অ্যাপ → Webhooks → <b>Page</b> → Callback URL ও Verify token এই দুটো বসিয়ে Verify করুন, তারপর <b>feed</b>-এ Subscribe করুন।</p>
                <p style="margin:4px 0"><b>Callback URL:</b> <code style="user-select:all"><?php echo esc_html(rest_url('sb/v1/fbhook')); ?></code></p>
                <p style="margin:4px 0"><b>Verify token:</b> <code style="user-select:all"><?php echo esc_html($hvt); ?></code></p>
                <p style="margin:4px 0"><b>App Secret</b> (নিরাপত্তা যাচাইয়ের জন্য, ঐচ্ছিক): <input type="password" id="fh-sec" style="width:260px" placeholder="<?php echo get_option('sb_fbai_hook_sec') ? 'সংরক্ষিত আছে' : ''; ?>"> <button type="button" class="button" id="fh-save">সেভ</button></p>
                <p style="margin:4px 0"><button type="button" class="button" id="fh-sub">📌 পেজকে এই অ্যাপের feed-এ সাবস্ক্রাইব করুন</button> <span id="fh-m" class="description"></span></p>
            </details>
            <p style="margin:6px 0 0"><button type="button" class="button" id="fa-now">🔄 এখনই নতুন কমেন্ট দেখুন ও উত্তর দিন</button> <span id="fa-now2" class="description"><?php $nx = wp_next_scheduled('sb_fbai_auto_tick'); echo $nx ? 'পরের স্বয়ংক্রিয় চালানো: ' . esc_html(wp_date('H:i', $nx)) : ''; ?></span></p>
            <span id="fa-m2" class="description"></span>
            <?php if (function_exists('sb_pb_panel')) { sb_pb_panel(); } ?>
        </div>
        <?php $dl = (array) get_option('sb_fbai_daily', array()); ?>
        <details open style="background:#fff;border:1px solid #d1d5db;border-radius:6px;padding:8px 10px;margin:10px 0;max-width:720px"><summary><b>📅 প্রতিদিন কী কী কাজ হলো</b></summary>
            <table class="widefat striped" style="margin-top:6px"><thead><tr><th>তারিখ</th><th>কমেন্টে উত্তর</th><th>মেসেঞ্জারে উত্তর</th><th>👍 লাইক</th><th>উত্তর লাগেনি</th><th>🚩 ফ্ল্যাগ</th><th>সমস্যা</th></tr></thead><tbody>
            <?php foreach (array_slice($dl, 0, 30, true) as $dk => $dv) { echo '<tr><td>' . esc_html($dk) . '</td><td>' . (int) ($dv['rep'] ?? 0) . '</td><td>' . (int) ($dv['msg'] ?? 0) . '</td><td>' . (int) ($dv['like'] ?? 0) . '</td><td>' . (int) ($dv['skip'] ?? 0) . '</td><td>' . (int) ($dv['flag'] ?? 0) . '</td><td>' . ((int) ($dv['err'] ?? 0) ? '⚠ ' . (int) $dv['err'] . ' · ' . esc_html((string) ($dv['note'] ?? '')) : '—') . '</td></tr>'; } if (!$dl) { echo '<tr><td colspan="7">এখনো কিছু হয়নি।</td></tr>'; } ?>
            </tbody></table>
            <p class="description" style="margin:6px 0 0">ধন্যবাদ/মাশাআল্লাহ/ইমোজি কমেন্টে উত্তর লেখা হয় না (লাইক দেওয়া হয়); পেজ থেকে 👍 লাইক দেওয়া হয়, প্রতি পোস্টে সর্বোচ্চ ৫০টি। প্রশ্ন থাকলে উত্তর যায়। (ফেসবুকের API শুধু 👍 লাইক দিতে দেয়, ❤️/🤗 নয়।)</p>
        </details>
        <?php $sk = (array) get_option('sb_fbai_skips', array()); if ($sk) { ?>
        <details style="background:#fff;border:1px solid #d1d5db;border-radius:6px;padding:8px 10px;margin:10px 0;max-width:720px"><summary><b>🚫 যে কমেন্টে উত্তর লেখা হয়নি (কারণসহ) — <?php echo (int) count($sk); ?></b></summary>
            <?php foreach (array_slice($sk, 0, 30) as $f) { echo '<p style="margin:6px 0;border-bottom:1px solid #eee;padding-bottom:4px"><span class="description">' . esc_html(wp_date('d M H:i', (int) $f['t'])) . ' · ' . esc_html((string) $f['from']) . '</span><br>' . esc_html((string) $f['q']) . '<br><b style="color:#92400e">কারণ:</b> ' . esc_html((string) $f['why']) . '</p>'; } ?>
        </details>
        <?php } ?>
        <?php $fln = (array) get_option('sb_fbai_flag_learn', array()); if ($fln) { ?>
        <details style="background:#fff;border:1px solid #d1d5db;border-left:4px solid #7c3aed;border-radius:6px;padding:8px 10px;margin:10px 0;max-width:720px"><summary><b>📚 ফ্ল্যাগ থেকে আপনার শেখানো উত্তর — <?php echo (int) count($fln); ?>টি (স্থায়ী জমা)</b></summary>
            <p class="description" style="margin:6px 0">ফ্ল্যাগ ৭ দিন পরে মুছে গেলেও আপনার লেখা উত্তর এখানে থেকে যায়। AI এগুলো এখনো ব্যবহার করে না; আপনি বললে তখন এখান থেকে শেখানো হবে।</p>
            <?php foreach (array_reverse($fln, true) as $lx) { echo '<p style="margin:6px 0;border-bottom:1px solid #eee;padding-bottom:4px"><span class="description">' . esc_html(wp_date('d M H:i', (int) $lx['t'])) . '</span><br>❓ ' . esc_html((string) $lx['q']) . '<br>✅ ' . esc_html((string) $lx['a']) . '</p>'; } ?>
        </details>
        <?php } ?>
        <?php $fl = sb_fbai_flags_live(); if ($fl) { $nn_fl = wp_create_nonce('sb_admin'); ?>
        <details open style="background:#fff;border:1px solid #d1d5db;border-left:4px solid #dc2626;border-radius:6px;padding:8px 10px;margin:10px 0;max-width:720px"><summary><b>🚩 আপনার জন্য ফ্ল্যাগ (AI উত্তর দেয়নি, দেবেও না) — <?php echo (int) count($fl); ?>টি</b></summary>
            <p class="description" style="margin:6px 0">এই কমেন্টগুলো AI নিজে থেকে কখনো উত্তর দেয় না। প্রতিটি ৭ দিন থাকে, তারপর নিজে মুছে যায়। প্রতিটির নিচের ঘরে লিখে রাখুন এর উত্তর কী দেওয়া হয়েছে বা দেওয়া উচিত — এটা শুধু আপনার নোট হিসেবে সেভ থাকবে; আপনি বললে তবেই AI এগুলো থেকে শিখবে।</p>
            <?php foreach (array_slice($fl, 0, 40) as $f) {
                $pid_f = (string) ($f['post'] ?? '');
                $pl    = '' !== $pid_f ? 'https://www.facebook.com/' . rawurlencode($pid_f) : '';
                $cp    = (string) ($f['cid'] ?? '');
                $cl_f  = '' !== $pl && '' !== $cp ? $pl . '?comment_id=' . rawurlencode(false !== strpos($cp, '_') ? substr($cp, strrpos($cp, '_') + 1) : $cp) : '';
                $psh   = '' !== $pid_f && function_exists('sb_pb_sheet') ? sb_pb_sheet($pid_f) : null;
                $left  = max(0, 7 - (int) floor((time() - (int) $f['t']) / DAY_IN_SECONDS));
                $fid   = md5((string) ($f['cid'] ?? '') . '|' . (int) $f['t']);
                echo '<div style="margin:8px 0;border-bottom:1px solid #eee;padding-bottom:6px" data-fl="' . esc_attr($fid) . '" data-post="' . esc_attr($pid_f) . '" data-q="' . esc_attr((string) $f['q']) . '"><span class="description">' . esc_html(wp_date('d M H:i', (int) $f['t'])) . ' · ' . esc_html((string) $f['from']) . ' · আর ' . (int) $left . ' দিন থাকবে</span><br>' . esc_html((string) $f['q']) . '<br>';
                if ('' !== (string) ($f['why'] ?? '')) { echo '<span class="description">কারণ: ' . esc_html((string) $f['why']) . '</span><br>'; }
                if ($psh && !empty($psh['cap'])) { echo '<span class="description">📌 পোস্ট: ' . esc_html((string) $psh['cap']) . '</span><br>'; }
                if ('' !== $pl) { echo '<a href="' . esc_url($pl) . '" target="_blank" rel="noopener">পোস্ট ↗</a> '; }
                if ('' !== $cl_f) { echo '<a href="' . esc_url($cl_f) . '" target="_blank" rel="noopener">কমেন্ট ↗</a>'; }
                echo '<textarea rows="2" class="fl-a" style="width:100%;margin-top:4px" placeholder="এর উত্তর কী দেওয়া হয়েছে / দেওয়া উচিত — এখানে লিখুন">' . esc_textarea((string) ($f['ans'] ?? '')) . '</textarea><button type="button" class="button button-small fl-draft">💡 উত্তরের খসড়া লিখে দিন</button> <button type="button" class="button button-small fl-save">✎ নোট সেভ</button> <span class="description fl-m"></span></div>';
            } ?>
            <script>document.querySelectorAll('[data-fl]').forEach(function(r){r.querySelector('.fl-draft').onclick=function(){var m=r.querySelector('.fl-m'),t=r.querySelector('.fl-a');m.textContent='⏳ লিখছে…';fetch(<?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>,{method:'POST',credentials:'same-origin',body:new URLSearchParams({action:'sb_pb_flagdraft',nonce:<?php echo wp_json_encode($nn_fl); ?>,q:r.dataset.q,post:r.dataset.post})}).then(function(x){return x.json();}).then(function(x){if(x.success){t.value=(t.value.trim()?t.value+'\n':'')+x.data;m.textContent='✔ খসড়া বসেছে — দেখে বদলে "নোট সেভ" দিন (ফেসবুকে যায়নি)';}else{m.textContent='❌ '+x.data;}});};r.querySelector('.fl-save').onclick=function(){var m=r.querySelector('.fl-m');m.textContent='⏳…';fetch(<?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>,{method:'POST',credentials:'same-origin',body:new URLSearchParams({action:'sb_fbai_flagans',nonce:<?php echo wp_json_encode($nn_fl); ?>,id:r.dataset.fl,a:r.querySelector('.fl-a').value})}).then(function(x){return x.json();}).then(function(x){m.textContent=x.success?'✔ সেভ হয়েছে':'❌ '+x.data;});};});</script>
        </details>
        <?php } ?>
        <p>📥 যাচাই বাকি <b><?php echo (int) ($cnt['auto'] ?? 0); ?></b> · 🧠 মেমোরিতে <b><?php echo (int) ($cnt['ok'] + $cnt['edit']); ?></b> (✔ ঠিক <?php echo (int) $cnt['ok']; ?> · ✏ সংশোধিত <?php echo (int) $cnt['edit']; ?>)</p>
        <p class="description" style="max-width:720px">নিয়ম সহজ: <b>✔ ঠিক আছে</b> চাপলে উত্তর মেমোরিতে যায়, AI পরে সেভাবে লেখে। ভুল হলে <b>উত্তর বদলে "✏ সংশোধন করে সেভ"</b> চাপুন — মেমোরিতে নতুন উত্তর বসে আর ফেসবুকের কমেন্টও বদলে যায়। যেটা একদম লাগবে না সেটা <b>🗑 মুছুন</b>।</p>
        <div style="background:#f0fdf4;border:1px solid #bbf7d0;border-radius:6px;padding:8px 10px;margin:8px 0;max-width:720px">
            <b>💡 সব উত্তর মেমোরিতে রাখার দরকার নেই</b>
            <p class="description" style="margin:4px 0">"রাজেন্দ্রপুরে ফলাফল কবে?", "বইয়ের দাম কত?" — এই ধরনের উত্তর AI নিজেই ঠিক দেয়। ঠিক থাকলে <b>"✔ ঠিক ছিল — মেমোরিতে রাখার দরকার নেই"</b> চাপুন, উত্তরটা তালিকা থেকে সরে যাবে (ফেসবুকে যেমন আছে তেমনই থাকবে) আর মেমোরি ভারী হবে না। <b>"🧠 মেমোরিতে শেখাও"</b> চাপুন শুধু তখন, যখন উত্তরটা বিশেষ বা AI-কে এভাবেই লিখতে শেখাতে চান।</p>
            <button type="button" class="button" id="fm2-teach">🧠 যাচাই বাকি সবগুলো ঠিক — সব মেমোরিতে রাখুন</button> <button type="button" class="button" id="fm2-rel">✔ যাচাই বাকি সবগুলো ঠিক ধরে তালিকা থেকে সরান</button> <span class="description">(ভুল থাকলে আগে সেগুলো সংশোধন করে নিন)</span>
        </div>
        <p><select id="fm2-f" style="font-weight:600"><option value="pending">📥 যাচাই বাকি (AI-র দেওয়া উত্তর)</option><option value="mem">🧠 মেমোরি (ঠিক করা উত্তর — AI এগুলো থেকে শেখে)</option><option value="old">🗄 পুরোনো বাতিল</option></select>
            <input type="search" id="fm2-s" placeholder="খুঁজুন…" style="min-width:240px"> <span id="fm2-m" class="description"></span></p>
        <details style="margin-bottom:12px"><summary><b>➕ নতুন প্রশ্ন-উত্তর শেখান</b></summary>
            <div style="max-width:640px;margin-top:6px"><textarea id="fm2-nq" rows="2" style="width:100%" placeholder="প্রশ্ন (যেমন: ভর্তি কবে শুরু?)"></textarea><textarea id="fm2-na" rows="3" style="width:100%;margin-top:4px" placeholder="সঠিক উত্তর"></textarea><button class="button button-primary" id="fm2-add">যোগ করুন</button></div></details>
        <div id="fm2-l"></div>
    </div>
    <script>
    (function(){var $=function(s){return document.querySelector(s);},aj=<?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>,nn=<?php echo wp_json_encode(wp_create_nonce('sb_admin')); ?>,D=<?php echo wp_json_encode($rows); ?>;
        function el(t,css,txt){var e=document.createElement(t);if(css){e.style.cssText=css;}if(txt!==undefined){e.textContent=txt;}return e;}
        function post(x){return fetch(aj,{method:'POST',credentials:'same-origin',body:new URLSearchParams(Object.assign({nonce:nn},x))}).then(function(r){return r.json();});}
        var lab={auto:'🤖 অটো',ok:'✔ ঠিক',edit:'✏ সম্পাদিত',bad:'✖ বাতিল'},col={auto:'#f59e0b',ok:'#16a34a',edit:'#2563eb',bad:'#dc2626'};
        function draw(){var f=$('#fm2-f').value,q=$('#fm2-s').value.trim().toLowerCase(),L=$('#fm2-l');L.textContent='';var n=0;
            D.forEach(function(r){if(r.dead){return;}if(f==='pending'?r.s!=='auto':f==='mem'?(r.s!=='ok'&&r.s!=='edit'):f==='old'?r.s!=='bad':false){return;}if(q&&(r.q+' '+r.a).toLowerCase().indexOf(q)<0){return;}n++;if(n>150){return;}
                var c=el('div','border:1px solid #d1d5db;border-left:4px solid '+(col[r.s]||'#999')+';border-radius:6px;padding:8px;margin-bottom:8px;background:#fff');
                var h=el('div','color:#6b7280;font-size:12px',(r.t?new Date(r.t*1000).toLocaleString():'')+'  ·  '+(lab[r.s]||r.s)+(r.model?'  ·  '+r.model:'')+(r.from?'  ·  '+r.from:'')+'  ');
                if(r.url){var a=el('a','','পোস্ট ↗');a.href=r.url;a.target='_blank';a.rel='noopener';h.appendChild(a);h.appendChild(document.createTextNode('  '));}
                if(r.cl){var b=el('a','','কমেন্ট ↗');b.href=r.cl;b.target='_blank';b.rel='noopener';h.appendChild(b);}
                c.appendChild(h);c.appendChild(el('div','margin-top:4px;white-space:pre-wrap','❓ '+r.q));
                if(r.draft&&r.draft!==r.a&&r.s==='edit'){c.appendChild(el('div','margin-top:3px;color:#9ca3af;white-space:pre-wrap;font-size:12px','AI-র খসড়া: '+r.draft));}
                if(r.note){c.appendChild(el('div','margin-top:3px;color:#b45309','কারণ: '+r.note));}
                var ta=el('textarea','width:100%;margin-top:4px');ta.rows=3;ta.value=r.a;c.appendChild(ta);
                var row=el('div','margin-top:4px');
                function mk(txt,st,ed){var bt=el('button','',txt);bt.className='button button-small'+(st==='ok'?' button-primary':'');bt.style.marginRight='4px';bt.onclick=function(){if(ed&&ta.value.trim()===r.a.trim()){$('#fm2-m').textContent='আগে উপরের ঘরে উত্তরটা বদলান, তারপর চাপুন।';return;}bt.textContent='…';post({action:'sb_fbai_mem',what:'save',id:r.id,a:ta.value,s:st||''}).then(function(x){if(x.success){var ch=ta.value.trim()!==r.a.trim();r.a=ta.value;if(st){r.s=st;}else if(ch&&(r.s==='auto'||r.s==='ok'||r.s==='bad')){r.s='edit';}draw();$('#fm2-m').textContent=(x.data!=='ok'?x.data:'✔ সেভ হয়েছে — মেমোরিতে গেছে');}else{bt.textContent='❌ '+x.data;}});};return bt;}
                if(r.s==='auto'){var rl=el('button','','✔ ঠিক ছিল — মেমোরিতে রাখার দরকার নেই');rl.className='button button-small button-primary';rl.style.marginRight='4px';rl.title='এই ধরনের প্রশ্নের উত্তর AI নিজেই ঠিক দেয়, তাই মেমোরি বাড়িয়ে লাভ নেই। তালিকা থেকে সরে যাবে, ফেসবুকের উত্তর যেমন আছে তেমনই থাকবে।';rl.onclick=function(){rl.textContent='…';post({action:'sb_fbai_mem',what:'delete',id:r.id}).then(function(x){if(x.success){r.dead=1;draw();$('#fm2-m').textContent='✔ তালিকা থেকে সরানো হয়েছে (ফেসবুকের উত্তর অক্ষত)';}});};row.appendChild(rl);}
                if(r.s==='auto'||r.s==='bad'){row.appendChild(mk(r.s==='auto'?'🧠 মেমোরিতে শেখাও':'✔ ঠিক আছে','ok'));}
                row.appendChild(mk(r.s==='auto'||r.s==='bad'?'✏ ভুল — সংশোধন করে সেভ':'✏ সংশোধন করে সেভ','',true));
                var d=el('button','','🗑 মুছুন');d.className='button button-small';d.onclick=function(){if(d.dataset.s!=='1'){d.dataset.s='1';d.textContent='⚠ নিশ্চিত?';return;}post({action:'sb_fbai_mem',what:'delete',id:r.id}).then(function(x){if(x.success){r.dead=1;draw();}});};row.appendChild(d);
                c.appendChild(row);L.appendChild(c);});
            if(!n){L.textContent='কিছু নেই।';}$('#fm2-m').textContent=n>150?'প্রথম ১৫০টি দেখানো হচ্ছে — খুঁজে নিন।':'';}
        $('#fm2-f').onchange=draw;$('#fm2-s').oninput=draw;
        $('#fm2-teach').onclick=function(){var b=this;if(b.dataset.s!=='1'){b.dataset.s='1';b.textContent='⚠ নিশ্চিত? সব মেমোরিতে যাবে — আবার চাপুন';return;}b.disabled=true;post({action:'sb_fbai_mem',what:'teach_all'}).then(function(x){b.disabled=false;if(x.success){location.reload();}else{$('#fm2-m').textContent='❌ '+x.data;}});};
        $('#fm2-rel').onclick=function(){var b=this;if(b.dataset.s!=='1'){b.dataset.s='1';b.textContent='⚠ নিশ্চিত? সব "যাচাই বাকি" সরে যাবে — আবার চাপুন';return;}b.disabled=true;post({action:'sb_fbai_mem',what:'release_all'}).then(function(x){b.disabled=false;if(x.success){location.reload();}else{$('#fm2-m').textContent='❌ '+x.data;}});};
        $('#fm2-add').onclick=function(){var q=$('#fm2-nq').value.trim(),a=$('#fm2-na').value.trim();post({action:'sb_fbai_mem',what:'add',q:q,a:a}).then(function(x){if(x.success){location.reload();}else{$('#fm2-m').textContent='❌ '+x.data;}});};
        $('#fa-model').onchange=function(){post({action:'sb_fbai_model',m:this.value}).then(function(x){$('#fa-model2').textContent=x.success?'✔ সংরক্ষিত':'❌ '+x.data;});};
        ['fa-c','fa-m'].forEach(function(id){$('#'+id).onchange=function(){post({action:'sb_fbai_auto',c:$('#fa-c').checked?1:0,m:$('#fa-m').checked?1:0}).then(function(x){$('#fa-m2').textContent=x.success?'✔ সংরক্ষিত':'❌ '+x.data;});};});
        $('#fh-save').onclick=function(){post({action:'sb_fbai_hook',what:'secret',v:$('#fh-sec').value}).then(function(x){$('#fh-m').textContent=x.success?'✔ সংরক্ষিত':'❌ '+x.data;});};
        $('#fh-sub').onclick=function(){$('#fh-m').textContent='⏳…';post({action:'sb_fbai_hook',what:'subscribe'}).then(function(x){$('#fh-m').textContent=x.success?'✔ '+x.data:'❌ '+x.data;});};
        $('#fa-now').onclick=function(){var b=this;b.disabled=true;$('#fa-now2').textContent='⏳ দেখছি… (১ মিনিট পর্যন্ত লাগতে পারে)';post({action:'sb_fbai_runnow'}).then(function(x){b.disabled=false;$('#fa-now2').textContent=x.success?'✔ '+x.data:'❌ '+x.data;if(x.success){setTimeout(function(){location.reload();},1800);}}).catch(function(){b.disabled=false;$('#fa-now2').textContent='❌ সংযোগ ব্যর্থ, পরে আবার চেষ্টা করুন';});};
        if(!D.some(function(r){return r.s==='auto';})){$('#fm2-f').value='mem';}
        $('#fm2-f').onchange=draw;draw();})();
    </script>
    <?php
}


/* ================= Automatic answers (comments + Messenger), every 5 minutes ================= */

add_filter('cron_schedules', function ($s) {
    $s['sb_5min'] = array('interval' => 300, 'display' => 'Every 5 minutes');
    $s['sb_3hr']  = array('interval' => 3 * HOUR_IN_SECONDS, 'display' => 'Every 3 hours');
    $s['sb_1hr']  = array('interval' => HOUR_IN_SECONDS, 'display' => 'Every hour');
    return $s;
});

add_action('wp_ajax_sb_fbai_auto', function () {
    check_ajax_referer('sb_admin', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error('No permission.');
    }
    $c = empty($_POST['c']) ? 0 : 1;
    $m = empty($_POST['m']) ? 0 : 1;
    if (($c && !(int) get_option('sb_fbai_auto_c', 0)) || ($m && !(int) get_option('sb_fbai_auto_m', 0))) {
        update_option('sb_fbai_auto_since', time(), false);   // only what arrives after switching on gets an answer
        update_option('sb_fbai_run_last', 0, false);          // and the first look happens at the next tick
    }
    update_option('sb_fbai_auto_c', $c, false);
    update_option('sb_fbai_auto_m', $m, false);
    sb_fbai_auto_schedule();
    wp_send_json_success('ok');
});

/** Read-only diagnosis: for the newest posts with comments, which comments of the last 3 days are still unanswered by the Page and whether the loop has seen them. */
add_action('wp_ajax_sb_fbai_diag', function () {
    check_ajax_referer('sb_admin', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error('No permission.');
    }
    $c     = sb_share_cfg();
    $done  = (array) get_option('sb_fbai_auto_done', array());
    $cc    = (array) get_option('sb_fbai_cc', array());
    $out   = array('last' => (array) get_option('sb_fbai_auto_last', array()), 'since' => (int) get_option('sb_fbai_auto_since', 0), 'posts' => array());
    $kw    = trim((string) ($_POST['kw'] ?? ''));
    foreach ((array) sb_fbpub_pages() as $pid => $pg) {
        $tok = (string) $pg['token'];
        $p   = sb_share_graph($c, (string) $pid . '/published_posts', array('fields' => 'id,message,created_time,comments.filter(toplevel).limit(0).summary(true)', 'limit' => 30), $tok);
        if (is_wp_error($p)) {
            $out['err'] = $p->get_error_message();
            continue;
        }
        foreach ((array) ($p['data'] ?? array()) as $post) {
            $n = (int) ($post['comments']['summary']['total_count'] ?? 0);
            if (!$n || ('' !== $kw && false === mb_strpos((string) ($post['message'] ?? ''), $kw))) {
                continue;
            }
            $cp = sb_share_graph($c, (string) $post['id'] . '/comments', array('fields' => 'id,message,from,created_time,comments.limit(5){from,message,created_time,is_hidden,id}', 'filter' => 'toplevel', 'order' => 'reverse_chronological', 'limit' => 100), $tok);
            $row = array('id' => $post['id'], 'count' => $n, 'seen_count' => $cc[$post['id']] ?? null, 'title' => mb_substr((string) ($post['message'] ?? ''), 0, 60), 'fetch_err' => is_wp_error($cp) ? $cp->get_error_message() : '', 'comments' => array());
            if (!is_wp_error($cp)) {
                $row['returned'] = count((array) ($cp['data'] ?? array()));
                foreach (array_slice((array) ($cp['data'] ?? array()), 0, 100) as $x) {
                    $replied = false;
                    $rtxt    = '';
                    foreach ((array) ($x['comments']['data'] ?? array()) as $rp) {
                        if ((string) ($rp['from']['id'] ?? '') === (string) $pid) {
                            $replied = true;
                            $rtxt    = substr((string) ($rp['created_time'] ?? ''), 5, 11) . ' ' . mb_substr((string) ($rp['message'] ?? ''), 0, 500) . ' [hidden=' . (int) ($rp['is_hidden'] ?? 0) . ' id=' . ($rp['id'] ?? '') . ']';
                        }
                    }
                    $row['comments'][] = array('t' => (string) ($x['created_time'] ?? ''), 'm' => mb_substr((string) ($x['message'] ?? ''), 0, 60), 'from' => mb_substr((string) ($x['from']['name'] ?? ''), 0, 30), 'cid' => (string) ($x['id'] ?? ''), 'page_replied' => $replied, 'reply' => $rtxt, 'in_done' => isset($done[(string) $x['id']]));
                }
            }
            $out['posts'][] = $row;
        }
    }
    wp_send_json_success($out);
});

add_action('wp_ajax_sb_fbai_runnow', function () {
    check_ajax_referer('sb_admin', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error('No permission.');
    }
    if (!(int) get_option('sb_fbai_auto_c', 0) && !(int) get_option('sb_fbai_auto_m', 0)) {
        wp_send_json_error('আগে "কমেন্টের উত্তর নিজে দেবে" চালু করুন।');
    }
    if (time() - (int) get_transient('sb_fbai_auto_lock') < 120) {   // lock holds its start time; an older one is stale (a killed run)
        wp_send_json_error('একটি চালানো এখনই চলছে, ১ মিনিট পরে আবার চাপুন।');
    }
    sb_fbai_auto_run('', true);
    $lr = (array) get_option('sb_fbai_auto_last', array());
    wp_send_json_success('দেখা শেষ · পাঠানো ' . (int) ($lr['sent'] ?? 0) . 'টি' . (!empty($lr['err']) ? ' · ⚠ ' . (string) $lr['err'] : ''));
});

function sb_fbai_auto_schedule() {
    $on  = (int) get_option('sb_fbai_auto_c', 0) || (int) get_option('sb_fbai_auto_m', 0);
    $ts  = wp_next_scheduled('sb_fbai_auto_tick');
    if ($ts && 'sb_5min' !== wp_get_schedule('sb_fbai_auto_tick')) {
        wp_unschedule_event($ts, 'sb_fbai_auto_tick');   // every 5 minutes: a new comment is answered within 5-10 minutes (no webhook / app review needed)
        $ts = false;
    }
    if ($on && !$ts) {
        wp_schedule_event(time() + 120, 'sb_5min', 'sb_fbai_auto_tick');
    } elseif (!$on && $ts) {
        wp_unschedule_event($ts, 'sb_fbai_auto_tick');
    }
}
add_action('init', 'sb_fbai_auto_schedule');
/** The 5-minute tick is only a cheap alarm clock: the real work (find messages, check comments, answer) starts once every SB_FBAI_GAP seconds. */
define('SB_FBAI_GAP', 7200);   // 2 hours; set in code only
function sb_fbai_auto_gate() {
    if (time() - (int) get_option('sb_fbai_run_last', 0) < SB_FBAI_GAP) {
        return;
    }
    if (!(int) get_option('sb_fbai_auto_c', 0) && !(int) get_option('sb_fbai_auto_m', 0)) {
        return;
    }
    update_option('sb_fbai_run_last', time(), false);
    sb_fbai_auto_run();
}
add_action('sb_fbai_auto_tick', 'sb_fbai_auto_gate');
add_action('sb_fbai_auto_more', 'sb_fbai_auto_run');

/** Keep the answer in the memory page (status "auto" = sent by itself, not yet checked by the owner). */
/** People the AI never answers (the chairman). Default list below; extra names/ids (one per line) in option sb_fbai_ignore. */
function sb_fbai_ignored($name, $id) {
    $list = array('Muhammad Masudul Amin Shaheen', 'মুহাম্মদ মাসুদুল আমিন শাহীন', 'মোহাম্মদ মাসুদুল আমিন শাহীন', 'Masudul Amin Shaheen');
    foreach (preg_split('/\R+/', (string) get_option('sb_fbai_ignore', '')) as $x) {
        if ('' !== trim($x)) {
            $list[] = trim($x);
        }
    }
    $n = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name)));
    foreach ($list as $x) {
        if (('' !== $id && $x === $id) || ('' !== $n && mb_strtolower(trim($x)) === $n)) {
            return true;
        }
    }
    return false;
}

/** Comments the AI must never answer but the owner should see: complaints/insults, and Spelling Star 2026 (the event is over). Returns [reason, flag] or ''. */
function sb_fbai_hold_reason($t) {
    if (preg_match('/বাটপার|ভন্ড|প্রতারণা|প্রতারনা|ফালতু|মিথ্যা|ব্যবসা|স্ক্রিপ্ট|টাকার পাহাড়|লুইচ্চা|পকেট কেটে|ধোঁকা|ঘুষ|দুর্নীতি|নাটক|অবস্থা খুব|\b(scam|fraud|cheat|cheater|fake|corrupt)\b/iu', $t)) {
        return 'অভিযোগ/নেতিবাচক মন্তব্য — AI উত্তর দেয় না, আপনার জন্য ফ্ল্যাগ';
    }
    if (preg_match('/spelling|স্পেলিং|স্পেলিং\s*স্টার|শাহীন ইংলিশ/iu', $t)) {
        return 'স্পেলিং স্টার ২০২৬ শেষ — উত্তর দেওয়া হয় না';
    }
    return '';
}

/** Flags of the last 7 days (older ones are dropped for good). */
function sb_fbai_flags_live() {
    $f = get_option('sb_fbai_flags', array());
    $f = is_array($f) ? $f : array();
    $k = array_values(array_filter($f, function ($x) { return time() - (int) ($x['t'] ?? 0) < 7 * DAY_IN_SECONDS; }));
    if (count($k) !== count($f)) {
        update_option('sb_fbai_flags', $k, false);
    }
    return $k;
}

add_action('wp_ajax_sb_fbai_flagans', function () {   // the owner's note on a flagged comment (what was / should be answered); not used by the AI yet
    check_ajax_referer('sb_admin', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error('No permission.');
    }
    $id = preg_replace('/\W/', '', (string) ($_POST['id'] ?? ''));
    $a  = mb_substr(sanitize_textarea_field(wp_unslash((string) ($_POST['a'] ?? ''))), 0, 1200);
    $f  = (array) get_option('sb_fbai_flags', array());
    foreach ($f as $i => $x) {
        if (md5((string) ($x['cid'] ?? '') . '|' . (int) ($x['t'] ?? 0)) === $id) {
            $f[$i]['ans'] = $a;
            update_option('sb_fbai_flags', $f, false);
            $lr = (array) get_option('sb_fbai_flag_learn', array());   // kept for good (the flag itself disappears after 7 days); not used by the AI until the owner says so
            if ('' === trim($a)) {
                unset($lr[$id]);
            } else {
                $lr[$id] = array('q' => (string) ($x['q'] ?? ''), 'a' => $a, 'post' => (string) ($x['post'] ?? ''), 'cid' => (string) ($x['cid'] ?? ''), 't' => time(), 'used' => 0);
            }
            update_option('sb_fbai_flag_learn', array_slice($lr, -300, null, true), false);
            wp_send_json_success('ok');
        }
    }
    wp_send_json_error('ফ্ল্যাগটি পাওয়া যায়নি (৭ দিন পার হয়ে মুছে গেছে?)');
});

function sb_fbai_flag($q, $from, $why, $post, $cid) {
    $f = sb_fbai_flags_live();
    foreach ($f as $x) {
        if ('' !== (string) $cid && (string) ($x['cid'] ?? '') === (string) $cid) {
            return;   // already flagged
        }
    }
    array_unshift($f, array('t' => time(), 'q' => mb_substr($q, 0, 400), 'from' => mb_substr($from, 0, 60), 'why' => $why, 'post' => $post, 'cid' => $cid, 'ans' => ''));
    update_option('sb_fbai_flags', array_slice($f, 0, 200), false);
    sb_fbai_day('flag');
}

/** Daily tally for the "what was done each day" table. Keys: rep (replies), like (reactions), skip, msg (Messenger replies), err. */
function sb_fbai_day($k, $n = 1, $note = '') {
    $d = get_option('sb_fbai_daily', array());
    $d = is_array($d) ? $d : array();
    $day = wp_date('Y-m-d');
    $d[$day] = isset($d[$day]) && is_array($d[$day]) ? $d[$day] : array('rep' => 0, 'like' => 0, 'skip' => 0, 'msg' => 0, 'err' => 0, 'note' => '');
    $d[$day][$k] = (int) ($d[$day][$k] ?? 0) + $n;
    if ('' !== $note) {
        $d[$day]['note'] = mb_substr($note, 0, 160);
    }
    krsort($d);
    update_option('sb_fbai_daily', array_slice($d, 0, 90, true), false);
}

/** Like a thank-you / praise / emoji comment from the Page. Facebook's API lets a Page "like" a comment (not love/care). At most 50 per post. */
function sb_fbai_like($c, $cid, $tok, $post) {
    $rx  = get_option('sb_fbai_rx', array());
    $rx  = is_array($rx) ? $rx : array();
    $key = (string) $post;
    if ((int) ($rx[$key] ?? 0) >= 50) {
        return false;
    }
    $w = sb_fbpub_call($c, $cid . '/likes', array(), $tok);
    if (is_wp_error($w)) {
        sb_fbai_day('err', 1, 'লাইক: ' . $w->get_error_message());
        return $w->get_error_message();
    }
    $rx[$key] = (int) ($rx[$key] ?? 0) + 1;
    $rx = array_slice($rx, -400, null, true);
    update_option('sb_fbai_rx', $rx, false);
    sb_fbai_day('like');
    return true;
}

function sb_fbai_auto_log($q, $a, $r, $post, $cid, $from, $rid = '', $pid = '') {
    $refs   = (array) get_option('sb_fbai_refs', array());
    $refs[] = array('id' => substr(md5(uniqid('', true)), 0, 10), 'q' => mb_substr($q, 0, 600), 'a' => mb_substr($a, 0, 900), 'draft' => '', 's' => 'auto', 'note' => '', 't' => time(),
        'post' => $post, 'cid' => $cid, 'url' => (string) ($r['url'] ?? ''), 'model' => (string) ($r['model'] ?? ''), 'from' => mb_substr($from, 0, 60), 'rid' => $rid, 'pid' => $pid);
    update_option('sb_fbai_refs', array_slice($refs, -600), false);
    $rc = (array) get_option('sb_fbai_recent', array());
    array_unshift($rc, $a);
    update_option('sb_fbai_recent', array_slice($rc, 0, 6), false);
}

/** Why a comment got no written reply (shown on the memory page so nothing is a mystery). */
function sb_fbai_skiplog($msg, $name, $why) {
    $l = (array) get_option('sb_fbai_skips', array());
    array_unshift($l, array('t' => time(), 'q' => mb_substr((string) $msg, 0, 200), 'from' => mb_substr((string) $name, 0, 60), 'why' => mb_substr((string) $why, 0, 160)));
    update_option('sb_fbai_skips', array_slice($l, 0, 40), false);
}

function sb_fbai_auto_run($force_page = '', $all = false) {   // $all: manual button — look at every post with comments, not only posts whose comment count grew
    if (!(int) get_option('sb_fbai_auto_c', 0) && !(int) get_option('sb_fbai_auto_m', 0)) {
        return;
    }
    if (time() - (int) get_transient('sb_fbai_auto_lock') < 120) {
        return;
    }
    set_transient('sb_fbai_auto_lock', time(), 300);
    $GLOBALS['sb_fbai_in_auto'] = 1;
    @set_time_limit(0);
    $t0 = time();
    $c     = sb_share_cfg();
    $since = max((int) get_option('sb_fbai_auto_since', time()) - 1, time() - DAY_IN_SECONDS);   // the last 24 hours, newest first (what was already answered is skipped)
    $done  = (array) get_option('sb_fbai_auto_done', array());
    if (!get_option('sb_fbai_reset218')) {   // one-time: re-check the last 24h once, so comments wrongly skipped as "praise" get a proper look (page-already-replied ones are skipped again safely)
        $done = array();
        update_option('sb_fbai_reset218', time(), false);
    }
    $sent  = 0;
    $likes = 0;
    $err   = '';
    $more  = false;   // true when the run stopped on its time budget: a follow-up run is scheduled
    $persist = function () use (&$done, &$sent, &$err) {   // saved after every reply, so a run killed half-way loses nothing and the status never goes stale
        $d = $done;
        arsort($d);
        update_option('sb_fbai_auto_done', array_slice($d, 0, 1500, true), false);
        update_option('sb_fbai_auto_last', array('t' => time(), 'sent' => $sent, 'err' => $err), false);
    };
    register_shutdown_function(function () use (&$persist) {   // even a timeout/fatal ends here: save and release the lock
        $persist();
        delete_transient('sb_fbai_auto_lock');
    });
    $max   = 150;   // every new comment of the hour; what does not fit waits for the next run
    $pages = function_exists('sb_fbpub_pages') ? sb_fbpub_pages() : array();
    foreach ($pages as $pid => $pg) {
        $pid = (string) $pid;
        $tok = (string) $pg['token'];
        if ('' !== $force_page && $pid !== (string) $force_page) {
            continue;
        }
        if ((int) get_option('sb_fbai_auto_c', 0) && $sent < $max) {
            $p = sb_share_graph($c, $pid . '/published_posts', array('fields' => 'id,created_time,comments.filter(toplevel).limit(0).summary(true)', 'limit' => 100), $tok);   // 100 latest posts with only their comment COUNT (cheap)
            if (is_wp_error($p)) {
                $err = 'কমেন্ট: ' . $p->get_error_message();
            } else {
                if (function_exists('sb_pb_scan')) { sb_pb_scan($c, $tok, (array) ($p['data'] ?? array()), $t0); }   // new post → category + ready answers
                $cc = (array) get_option('sb_fbai_cc', array());   // comment count seen last time, per post
                foreach ((array) ($p['data'] ?? array()) as $post) {
                    $pcount = (int) ($post['comments']['summary']['total_count'] ?? 0);
                    $pkey   = (string) $post['id'];
                    $first  = !isset($cc[$pkey]);
                    $recent = $pcount > 0 && strtotime((string) ($post['created_time'] ?? '')) > time() - 7 * DAY_IN_SECONDS;
                    $grew   = ($all || $first) ? ($recent || (!$first && $pcount > (int) $cc[$pkey])) : ($pcount > (int) $cc[$pkey]);
                    $oldc      = $cc[$pkey] ?? 0;
                    $cc[$pkey] = $pcount;
                    $cut       = false;
                    if (!$grew) {
                        continue;   // an old post nobody commented on since the last run: not even asked for its comments
                    }
                    // only the comments that arrived since the window start, newest first, every page: a busy post can have far more than 100 new ones
                    $new   = array();
                    $after = '';
                    for ($pg_i = 0; $pg_i < 15; $pg_i++) {
                        $a = array('fields' => 'id,message,from,created_time,comments.limit(5){from}', 'filter' => 'toplevel', 'order' => 'reverse_chronological', 'since' => $since, 'limit' => 100);
                        if ('' !== $after) { $a['after'] = $after; }
                        $cp = sb_share_graph($c, (string) $post['id'] . '/comments', $a, $tok);
                        if (is_wp_error($cp)) { $err = 'কমেন্ট: ' . $cp->get_error_message(); break; }
                        foreach ((array) ($cp['data'] ?? array()) as $x) { $new[] = $x; }
                        $lastx = end($cp['data']);
                        if ($lastx && strtotime((string) ($lastx['created_time'] ?? '')) < $since) { break; }   // reached comments older than the window
                        $after = (string) ($cp['paging']['cursors']['after'] ?? '');
                        if ('' === $after || empty($cp['paging']['next'])) { break; }
                    }
                    foreach ($new as $cm) {
                        $cid = (string) ($cm['id'] ?? '');
                        if ('' === $cid || isset($done[$cid])) {
                            continue;
                        }
                        $ts = strtotime((string) ($cm['created_time'] ?? ''));
                        if (!$ts || $ts < $since) {
                            continue;
                        }
                        $mine = (string) ($cm['from']['id'] ?? '') === $pid;
                        foreach ((array) ($cm['comments']['data'] ?? array()) as $rp) {
                            if ((string) ($rp['from']['id'] ?? '') === $pid) {
                                $mine = true;   // already answered (by us or by hand)
                            }
                        }
                        $msg = trim((string) ($cm['message'] ?? ''));
                        if (!$mine && sb_fbai_ignored((string) ($cm['from']['name'] ?? ''), (string) ($cm['from']['id'] ?? ''))) {
                            $mine = true;   // e.g. the chairman: never answered, never liked
                        }
                        if ($mine || '' === $msg) {
                            $done[$cid] = time();
                            if ('' !== $msg) { sb_fbai_skiplog($msg, (string) ($cm['from']['name'] ?? ''), 'পেজ আগেই উত্তর দিয়েছে (বা আপনি নিজে দিয়েছেন) / উত্তর না দেওয়ার তালিকায় আছে'); }
                            continue;
                        }
                        if ($sent >= $max || time() - $t0 > 70) {
                            $cut = true;
                            $more = true;
                            continue;   // out of time/quota: the rest waits for the next run
                        }
                        $demo = false;
                        foreach (preg_split('/\R+/', (string) get_option('sb_fbai_demo', "Md Maruf Hosen\nMd Maruf Hossain")) as $dn) {   // temporary: owner's own screen-recording comment (names, one per line)
                            if ('' !== trim($dn) && mb_strtolower(trim($dn)) === mb_strtolower(trim((string) ($cm['from']['name'] ?? '')))) { $demo = true; }
                        }
                        $r = sb_fbai_compose($tok, (string) $post['id'], mb_substr($msg, 0, 1000), 'comment', '', $demo);
                        if (is_wp_error($r)) {
                            $err = $r->get_error_message();
                            $cut = true;
                            continue;   // try again next time
                        }
                        $done[$cid] = time();
                        $persist();
                        if (!empty($r['skip']) || '' === trim((string) ($r['reply'] ?? ''))) {
                            sb_fbai_day('skip');
                            sb_fbai_skiplog($msg, (string) ($cm['from']['name'] ?? ''), (string) ($r['why'] ?? '') ?: 'AI উত্তর দেওয়ার দরকার মনে করেনি');
                            if (!empty($r['hold']) || false !== mb_strpos((string) ($r['why'] ?? ''), 'অভিযোগ')) {   // keyword hold, or the AI itself saw a complaint: never liked, flagged for the owner
                                if (false !== mb_strpos((string) $r['why'], 'অভিযোগ')) {
                                    sb_fbai_flag($msg, (string) ($cm['from']['name'] ?? ''), (string) $r['why'], (string) $post['id'], $cid);
                                }
                                continue;
                            }
                            if ($likes < 60) {
                                $lk = sb_fbai_like($c, $cid, $tok, (string) $post['id']);
                                if (true === $lk) {
                                    $likes++;
                                } elseif (is_string($lk)) {
                                    $err = 'লাইক: ' . $lk;
                                    $likes = 99;   // permission problem: stop trying this run
                                }
                            }
                            continue;
                        }
                        $w = sb_fbpub_call($c, $cid . '/comments', array('message' => $r['reply']), $tok);
                        if (is_wp_error($w)) {
                            $err = 'উত্তর পোস্ট হয়নি: ' . $w->get_error_message();
                            $done[$cid] = time();   // not posted: given up (a retry would pay for the same AI answer again); the error stays visible in the status line
                            $cut = true;
                            continue;
                        }
                        $sent++;
                        sleep(mt_rand(1, 3));   // not a burst of replies
                        sb_fbai_day('rep');
                        sb_fbai_auto_log($msg, (string) $r['reply'], $r, (string) $post['id'], $cid, (string) ($cm['from']['name'] ?? ''), (string) ($w['id'] ?? ''), $pid);
                        $th0 = (array) get_option('sb_fbai_threads', array());   // remember the thread: the user may answer our reply
                        $th0[$cid] = array('pid' => $pid, 'post' => (string) $post['id'], 't0' => time(), 'n' => 1, 'q' => mb_substr($msg, 0, 300), 'a' => mb_substr((string) $r['reply'], 0, 400));
                        update_option('sb_fbai_threads', array_slice($th0, -200, null, true), false);
                        $persist();
                    }
                    if ($cut) {
                        $cc[$pkey] = (int) $oldc;   // not all answered: look at this post again next run
                    }
                }
                update_option('sb_fbai_cc', array_slice($cc, -400, null, true), false);
            }
        }
        if ((int) get_option('sb_fbai_auto_c', 0) && $sent < $max) {   // follow-up: a user answers OUR reply — at most 2 automatic answers per thread, questions only
            $th = (array) get_option('sb_fbai_threads', array());
            foreach ($th as $k => $x) {
                if (time() - (int) ($x['t0'] ?? 0) > 2 * DAY_IN_SECONDS) { unset($th[$k]); }
            }
            $ids = array();
            foreach ($th as $k => $x) {
                if ((string) ($x['pid'] ?? '') === $pid && (int) ($x['n'] ?? 0) < 2) { $ids[] = (string) $k; }
            }
            $ids = array_slice($ids, -30);
            if ($ids) {
                $fu = sb_share_graph($c, '', array('ids' => implode(',', $ids), 'fields' => 'comments.order(chronological).limit(10){id,message,from,created_time}'), $tok);
                if (!is_wp_error($fu)) {
                    foreach ($ids as $k) {
                        $cand = null;
                        foreach ((array) ($fu[$k]['comments']['data'] ?? array()) as $rw) {
                            if ((string) ($rw['from']['id'] ?? '') === $pid) { $cand = null; } else { $cand = $rw; }   // the newest user reply after our last one
                        }
                        $rid2 = (string) ($cand['id'] ?? '');
                        $msg2 = trim((string) ($cand['message'] ?? ''));
                        if (!$cand || '' === $rid2 || isset($done[$rid2]) || '' === $msg2 || strtotime((string) ($cand['created_time'] ?? '')) < (int) $th[$k]['t0']) { continue; }
                        $nm2 = (string) ($cand['from']['name'] ?? '');
                        if (sb_fbai_ignored($nm2, (string) ($cand['from']['id'] ?? ''))) { $done[$rid2] = time(); continue; }
                        if ($sent >= $max || time() - $t0 > 70) { $more = true; continue; }
                        $sr2 = sb_fbai_social_reason($msg2);   // thanks / praise / emoji: no further answer
                        if ('' !== $sr2) { $done[$rid2] = time(); sb_fbai_skiplog($msg2, $nm2, 'ফলো-আপ: ' . $sr2); continue; }
                        $ctx2 = 'এটি একই কমেন্ট-থ্রেডের ফলো-আপ। আগের প্রশ্ন: ' . $th[$k]['q'] . ' | আমাদের উত্তর: ' . $th[$k]['a'] . ' | প্রশ্নকারীর নতুন কথা: ' . mb_substr($msg2, 0, 600);
                        $r2 = sb_fbai_compose($tok, (string) $th[$k]['post'], $ctx2, 'comment');
                        if (is_wp_error($r2)) { $err = $r2->get_error_message(); continue; }
                        $done[$rid2] = time();
                        $persist();
                        if (!empty($r2['skip']) || '' === trim((string) ($r2['reply'] ?? ''))) {
                            sb_fbai_skiplog($msg2, $nm2, (string) ($r2['why'] ?? '') ?: 'ফলো-আপে উত্তর দরকার মনে হয়নি');
                            if (!empty($r2['hold']) || false !== mb_strpos((string) ($r2['why'] ?? ''), 'অভিযোগ')) { sb_fbai_flag($msg2, $nm2, (string) ($r2['why'] ?? 'নেতিবাচক ফলো-আপ'), (string) $th[$k]['post'], $rid2); }
                            continue;
                        }
                        $w2 = sb_fbpub_call($c, $rid2 . '/comments', array('message' => $r2['reply']), $tok);
                        if (is_wp_error($w2)) { $err = 'ফলো-আপ পোস্ট হয়নি: ' . $w2->get_error_message(); $done[$rid2] = time(); continue; }
                        $sent++;
                        sleep(mt_rand(1, 3));
                        sb_fbai_day('rep');
                        sb_fbai_auto_log($msg2, (string) $r2['reply'], $r2, (string) $th[$k]['post'], $rid2, $nm2, (string) ($w2['id'] ?? ''), $pid);
                        $th[$k]['n'] = (int) $th[$k]['n'] + 1;
                        $persist();
                    }
                }
            }
            update_option('sb_fbai_threads', $th, false);
        }
        if ((int) get_option('sb_fbai_auto_m', 0) && $sent < $max) {
            $m = sb_share_graph($c, $pid . '/conversations', array('fields' => 'id,updated_time,participants,messages.limit(6){id,message,from,created_time}', 'limit' => 100), $tok);
            $send   = (int) get_option('sb_mf_send', 0);
            $msince = (int) get_option('sb_mf_since', $since);
            $mtry   = (array) get_option('sb_fbai_m_try', array());   // message id => time of the last AI attempt that could not be sent / was only a draft: never pay for the same message twice
            foreach ($mtry as $k => $tt) {
                if (time() - (int) $tt > 90000) {
                    unset($mtry[$k]);
                }
            }
            if (is_wp_error($m)) {
                $err = 'মেসেজ: ' . $m->get_error_message();
            } else {
                foreach ((array) ($m['data'] ?? array()) as $v) {
                    $last = (array) ($v['messages']['data'][0] ?? array());   // newest first
                    $mid  = (string) ($last['id'] ?? '');
                    $uid  = (string) ($last['from']['id'] ?? '');
                    $ts   = strtotime((string) ($last['created_time'] ?? ''));
                    if ('' === $mid || isset($done[$mid]) || isset($mtry[$mid]) || $uid === $pid || '' === $uid || !$ts || $ts < $msince || time() - $ts > 82800 || $sent >= $max) {
                        continue;   // last message is the Page's (staff / Meta preset) or already handled: stay silent
                    }
                    $msg = trim((string) ($last['message'] ?? ''));
                    if ('' === $msg) {
                        $done[$mid] = time();
                        continue;   // sticker / attachment only
                    }
                    if (time() - $ts < 90) {
                        $more = true;   // wait a moment so a preset / staff answer can land first, then look again
                        continue;
                    }
                    $name    = (string) ($last['from']['name'] ?? '');
                    $mtry[$mid] = time();   // asked the AI once for this message; a failed send or a draft is never asked again
                    update_option('sb_fbai_m_try', $mtry, false);
                    $comment = false;
                    foreach ((array) ($v['messages']['data'] ?? array()) as $mm) {
                        if (preg_match('/created this chat because|commented on|কমেন্ট/iu', (string) ($mm['message'] ?? '')) && (string) ($mm['from']['id'] ?? '') !== $uid) {
                            $comment = true;
                        }
                    }
                    if ($comment) {   // chat that started from a comment ("commented on…"): the comment reply is enough; every other message is answered as usual
                        $done[$mid] = time();
                        sb_fbai_skiplog($msg, $name, 'কমেন্ট থেকে আসা চ্যাট — কমেন্টেই উত্তর দেওয়া হয়');
                        continue;
                    }
                    $hl = array();
                    foreach (array_reverse((array) ($v['messages']['data'] ?? array())) as $mm) {
                        $t1 = trim((string) ($mm['message'] ?? ''));
                        if ('' !== $t1) {
                            $hl[] = array((string) ($mm['from']['id'] ?? '') === $pid ? 'P' : 'C', $t1);
                        }
                    }
                    $hist_txt = implode("\n", array_map(function ($x) { return ('P' === $x[0] ? 'পেজ: ' : 'গ্রাহক: ') . mb_substr($x[1], 0, 300); }, array_slice($hl, 0, -1)));
                    $mark  = sb_mf_mark($msg);
                    $rule  = sb_mf_rule($msg, $comment, $hl);
                    $reply = '';
                    $mode  = 'none';
                    $why   = '';
                    $cost  = null;
                    if (is_array($rule) && !empty($rule['skip'])) {
                        $why = (string) $rule['why'];
                    } elseif (is_array($rule)) {
                        $reply = (string) $rule['reply'];
                        $mark  = (string) $rule['mark'];
                        $mode  = 'rule';
                    } elseif ($comment && !in_array($mark, array('🟢', '📚', '📞'), true)) {
                        $why = 'কমেন্ট থেকে আসা, লিড-পর্যায়ের নয়';
                    } else {
                        if ((float) get_option('sb_mf_cap', 0) > 0 && sb_mf_cost_today() >= (float) get_option('sb_mf_cap', 0)) {
                            sb_mf_log($mid, $name, $msg, '', 'none', $mark, $comment, false, 'দৈনিক AI সীমা পূর্ণ');
                            continue;
                        }
                        $r = sb_fbai_compose($tok, sb_mf_post_for($name), mb_substr($msg, 0, 1000), 'message', $hist_txt);
                        if (is_wp_error($r)) {
                            $err = $r->get_error_message();
                            continue;
                        }
                        if (!empty($r['skip']) || '' === trim((string) ($r['reply'] ?? ''))) {
                            $why = (string) ($r['why'] ?? 'AI উত্তর দেয়নি');
                            if (!empty($r['hold'])) {
                                $mark = '⚠';
                            } elseif (empty($r['skip']) && '' !== ($fb = sb_mf_fallback($msg))) {
                                $reply = $fb;
                                $mode  = 'rule';
                            }
                        } else {
                            $reply = sb_mf_salam_fix($msg, (string) $r['reply'], count($hl) > 1 && in_array('P', array_column($hl, 0), true));
                            $mode  = 'ai';
                            $cost  = SB_MF_AI_COST;
                            $fx    = sb_mf_facts_ok($reply);
                            if ('' !== $fx) {
                                $why = 'তথ্য যাচাইয়ে আটকেছে: ' . $fx; $reply = ''; $mark = '⚠';
                            } else {
                                list($okc, $wc) = sb_mf_check($msg, $hist_txt, $reply, (string) ($r['model'] ?? ''));
                                $cost += SB_MF_CHECK_COST;
                                if (!$okc) {
                                    $why = 'যাচাইকারী আটকেছে: ' . $wc; $reply = ''; $mark = '⚠';
                                }
                            }
                        }
                    }
                    if ('' !== $reply) {   // never say the same thing twice in a row
                        foreach (array_reverse($hl) as $x) {
                            if ('P' === $x[0]) {
                                if (mb_substr(trim($x[1]), 0, 60) === mb_substr(trim($reply), 0, 60)) {
                                    $why = 'এই কথা আগেই বলা হয়েছে'; $reply = '';
                                }
                                break;
                            }
                        }
                    }
                    if ('' === $reply) {
                        sb_mf_log($mid, $name, $msg, '', 'none', $mark, $comment, false, $why, $cost);
                        $done[$mid] = time();
                        continue;
                    }
                    if (!$send) {
                        sb_mf_log($mid, $name, $msg, $reply, $mode, $mark, $comment, false, 'খসড়া', $cost);   // draft mode: nothing is sent, nothing marked done
                        continue;
                    }
                    $w = sb_fbpub_call($c, $pid . '/messages', array('recipient' => wp_json_encode(array('id' => $uid)), 'message' => wp_json_encode(array('text' => $reply)), 'messaging_type' => 'RESPONSE'), $tok);
                    if (is_wp_error($w)) {
                        $err = 'মেসেজ পাঠানো: ' . $w->get_error_message();
                        continue;
                    }
                    $done[$mid] = time();
                    $sent++;
                    sb_fbai_day('msg');
                    sb_mf_log($mid, $name, $msg, $reply, $mode, $mark, $comment, true, '', $cost);
                    if ('ai' === $mode) {
                        sb_fbai_auto_log('[মেসেঞ্জার] ' . $msg, $reply, array('model' => $r['model'] ?? ''), '', $mid, $name);
                    }
                }
            }
        }
    }
    arsort($done);
    update_option('sb_fbai_auto_done', array_slice($done, 0, 1500, true), false);
    update_option('sb_fbai_auto_last', array('t' => time(), 'sent' => $sent, 'err' => $err), false);
    delete_transient('sb_fbai_auto_lock');
    if ($more && !wp_next_scheduled('sb_fbai_auto_more')) {
        wp_schedule_single_event(time() + 60, 'sb_fbai_auto_more');   // the rest of the backlog continues in a minute
    }
}

add_action('wp_ajax_sb_fbai_model', function () {
    check_ajax_referer('sb_admin', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error('No permission.');
    }
    $m = sanitize_key($_POST['m'] ?? '');
    if (!in_array($m, array('gpt-terra', 'sonnet55', 'opus', 'gpt-astra'), true)) {
        wp_send_json_error('Unknown model.');
    }
    update_option('sb_fbai_model', $m, false);
    wp_send_json_success('ok');
});


/* ================= Facebook webhook: a new comment wakes the auto-answer at once ================= */

add_action('rest_api_init', function () {
    register_rest_route('sb/v1', '/fbhook', array('methods' => array('GET', 'POST'), 'permission_callback' => '__return_true', 'callback' => 'sb_fbai_hook'));
});

function sb_fbai_hook(WP_REST_Request $r) {
    if ('GET' === $r->get_method()) {   // Meta's verification handshake
        $vt = (string) get_option('sb_fbai_hook_vt', '');
        if ('' !== $vt && 'subscribe' === (string) $r->get_param('hub_mode') && hash_equals($vt, (string) $r->get_param('hub_verify_token'))) {
            header('Content-Type: text/plain');
            echo (string) $r->get_param('hub_challenge');
            exit;
        }
        return new WP_REST_Response('forbidden', 403);
    }
    $raw = (string) $r->get_body();
    $sec = (string) get_option('sb_fbai_hook_sec', '');
    if ('' !== $sec) {   // with the App Secret saved, only Meta's signed calls count
        $sig = (string) $r->get_header('x_hub_signature_256');
        if ('' === $sig || !hash_equals('sha256=' . hash_hmac('sha256', $raw, $sec), $sig)) {
            return new WP_REST_Response('bad signature', 403);
        }
    }
    $j    = json_decode($raw, true);
    $hit  = false;
    foreach ((array) ($j['entry'] ?? array()) as $en) {
        foreach ((array) ($en['changes'] ?? array()) as $ch) {
            $v = (array) ($ch['value'] ?? array());
            if ('feed' === ($ch['field'] ?? '') && 'comment' === ($v['item'] ?? '') && 'add' === ($v['verb'] ?? '') && (string) ($v['from']['id'] ?? '') !== (string) ($en['id'] ?? '')) {
                $hit = true;
            }
        }
    }
    if (!$hit) {
        return new WP_REST_Response('ok', 200);
    }
    update_option('sb_fbai_hook_seen', time(), false);
    if (!get_transient('sb_fbai_hook_wait')) {
        set_transient('sb_fbai_hook_wait', 1, 25);   // several comments close together: one run answers them all
        register_shutdown_function(function () {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            @ignore_user_abort(true);
            sleep(20);   // let the burst finish, then answer everything new in one go
            delete_transient('sb_fbai_auto_lock_hook');
            sb_fbai_auto_gate();
        });
    }
    return new WP_REST_Response('ok', 200);
}

add_action('wp_ajax_sb_fbai_hook', function () {
    check_ajax_referer('sb_admin', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error('No permission.');
    }
    $what = (string) ($_POST['what'] ?? '');
    if ('secret' === $what) {
        $v = trim(sanitize_text_field(wp_unslash((string) ($_POST['v'] ?? ''))));
        if ('' !== $v) {
            update_option('sb_fbai_hook_sec', $v, false);
        }
        wp_send_json_success('ok');
    }
    if ('subscribe' === $what) {
        $c   = sb_share_cfg();
        $out = array();
        foreach (function_exists('sb_fbpub_pages') ? sb_fbpub_pages() : array() as $pid => $pg) {
            $w = sb_fbpub_call($c, $pid . '/subscribed_apps', array('subscribed_fields' => 'feed'), (string) $pg['token']);
            $out[] = ($pg['name'] ?: $pid) . ': ' . (is_wp_error($w) ? $w->get_error_message() : 'ঠিক আছে');
        }
        wp_send_json_success(implode(' · ', $out) ?: 'কোনো পেজ নেই');
    }
    wp_send_json_error('?');
});

/** Read-only scan of the Messenger inbox for learning (nothing is sent, nothing is saved). Returns anonymous conversations: who spoke ("u" customer / "p" page), the words with phone numbers masked. Paged by cursor. */
add_action('wp_ajax_sb_fbai_inbox_scan', function () {
    check_ajax_referer('sb_admin', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error('No permission.');
    }
    $pid = preg_replace('/\D/', '', (string) ($_POST['page'] ?? ''));
    $tok = function_exists('sb_fbin_token') ? sb_fbin_token($pid) : '';
    if ('' === $tok) {
        wp_send_json_error('Missing page.');
    }
    $a = array('fields' => 'updated_time,messages.limit(14){message,from,created_time}', 'limit' => max(1, min(25, (int) ($_POST['n'] ?? 20))));
    $after = preg_replace('/[^\w=\-]/', '', (string) ($_POST['after'] ?? ''));
    if ('' !== $after) {
        $a['after'] = $after;
    }
    $m = sb_share_graph(sb_share_cfg(), $pid . '/conversations', $a, $tok);
    if (is_wp_error($m)) {
        wp_send_json_error($m->get_error_message());
    }
    $out = array();
    foreach ((array) ($m['data'] ?? array()) as $v) {
        $rows = array_reverse((array) ($v['messages']['data'] ?? array()));   // oldest first
        $c    = array();
        foreach ($rows as $r) {
            $t = trim((string) ($r['message'] ?? ''));
            if ('' === $t) {
                continue;
            }
            $t   = preg_replace('/(?:\+?88)?0?1[3-9][\d\s\-]{8,12}/u', '[ফোন]', $t);
            $t   = preg_replace('/\d{6,}/', '[সংখ্যা]', $t);
            $c[] = array('w' => ((string) ($r['from']['id'] ?? '') === $pid) ? 'p' : 'u', 't' => mb_substr($t, 0, 300), 'at' => (string) ($r['created_time'] ?? ''));
        }
        if ($c) {
            $out[] = $c;
        }
    }
    wp_send_json_success(array('conv' => $out, 'after' => (string) ($m['paging']['cursors']['after'] ?? ''), 'more' => !empty($m['paging']['next'])));
});
