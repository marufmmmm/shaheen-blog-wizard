<?php
/**
 * Public Facebook video link -> YouTube.
 *
 * The owner sends a link (Telegram desk, or the box in the YouTube panel). The site opens the public page the way
 * Facebook's own link-preview robot does, finds the video file, and puts the video in the same queue the page auto-share
 * uses (sb_share_run): AI title / description / hook, upload to YouTube, thumbnail, Telegram note. The video goes to YouTube and to Instagram (Reel).
 * Only public links work. Nothing is kept on the server.
 */
if (!defined('ABSPATH')) {
    exit;
}

function sb_fl_is_fb($url) {
    return (bool) preg_match('#^https?://([a-z0-9-]+\.)*(facebook\.com|fb\.watch|fb\.me)(/|$)#i', (string) $url);
}

/** one page fetch; returns array(body, final_url) or WP_Error */
function sb_fl_fetch($url, $ua) {
    $r = wp_remote_get($url, array('timeout' => 25, 'redirection' => 8, 'user-agent' => $ua, 'headers' => array('Accept-Language' => 'en-US,en;q=0.8', 'Accept' => 'text/html,application/xhtml+xml')));
    if (is_wp_error($r)) {
        return $r;
    }
    $final = $url;
    if (!empty($r['http_response']) && method_exists($r['http_response'], 'get_response_object')) {
        $ro = $r['http_response']->get_response_object();
        if (!empty($ro->url)) {
            $final = (string) $ro->url;
        }
    }
    return array((string) wp_remote_retrieve_body($r), $final);
}

function sb_fl_meta($html, $prop) {
    $p = preg_quote($prop, '#');
    if (preg_match('#<meta[^>]+(?:property|name)=["\']' . $p . '["\'][^>]+content=["\']([^"\']*)#i', $html, $m) || preg_match('#<meta[^>]+content=["\']([^"\']*)["\'][^>]+(?:property|name)=["\']' . $p . '["\']#i', $html, $m)) {
        return trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
    return '';
}

function sb_fl_unjson($s) {
    $s = str_replace('\\/', '/', $s);
    $s = preg_replace_callback('/\\\\u([0-9a-fA-F]{4})/', function ($m) {
        return html_entity_decode('&#x' . $m[1] . ';', ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }, $s);
    return html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/** finds the video file of a public Facebook link. Returns array(src, img, title, desc, url, how) or WP_Error. */
function sb_fl_resolve($link) {
    $link = esc_url_raw(trim((string) $link));
    if (!sb_fl_is_fb($link)) {
        return new WP_Error('sb_fl', 'এটা ফেসবুকের লিংক মনে হচ্ছে না।');
    }
    $out = array('src' => '', 'img' => '', 'title' => '', 'desc' => '', 'url' => $link, 'how' => '');
    // 1) the link-preview robot gets the open-graph tags (often with the video file)
    $a = sb_fl_fetch($link, 'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)');
    if (!is_wp_error($a)) {
        list($h, $fin) = $a;
        $out['url']   = sb_fl_meta($h, 'og:url') ?: $fin;
        $out['img']   = sb_fl_meta($h, 'og:image');
        $out['title'] = sb_fl_meta($h, 'og:title');
        $out['desc']  = sb_fl_meta($h, 'og:description');
        foreach (array('og:video:secure_url', 'og:video:url', 'og:video') as $k) {
            $v = sb_fl_meta($h, $k);
            if ('' !== $v && preg_match('#\.mp4|fbcdn|video#i', $v)) {
                $out['src'] = $v;
                $out['how'] = 'og';
                break;
            }
        }
    }
    // 2) the normal page: HD / SD file addresses are inside the page data
    $b = sb_fl_fetch($out['url'] ?: $link, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36');
    if (!is_wp_error($b)) {
        list($h2) = $b;
        foreach (array('browser_native_hd_url', 'playable_url_quality_hd', 'hd_src', 'browser_native_sd_url', 'playable_url', 'sd_src') as $k) {
            if (preg_match('#"' . $k . '"\s*:\s*"(https:[^"]+)"#', $h2, $m)) {
                $u = sb_fl_unjson($m[1]);
                if ('' !== $u) {
                    if ('' === $out['src'] || 0 === strpos($k, 'browser_native_hd') || 'playable_url_quality_hd' === $k || 'hd_src' === $k) {
                        $out['src'] = $u;
                        $out['how'] = 'page:' . $k;
                    }
                    break;
                }
            }
        }
        if ('' === $out['img']) {
            $out['img'] = sb_fl_meta($h2, 'og:image');
        }
        if ('' === $out['desc']) {
            $out['desc'] = sb_fl_meta($h2, 'og:description');
        }
        if ('' === $out['title']) {
            $out['title'] = sb_fl_meta($h2, 'og:title');
        }
    }
    // 2b) other public views of the same video (embed player, mobile pages): they often carry the file for public videos
    $dbg0 = array();
    if ('' === $out['src']) {
        $vid0 = '';
        foreach (array($link, $out['url']) as $u) {
            if ('' === $vid0 && preg_match('#(?:/videos/(?:[^/?]+/)?|/reels?/|[?&]v=)(\d{8,})#', (string) $u, $mm)) {
                $vid0 = $mm[1];
            }
        }
        if ('' !== $vid0) {
            $mob = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Mobile Safari/537.36';
            $old = 'Mozilla/5.0 (Linux; U; Android 2.3.6; en-us; Nexus S Build/GRK39F) AppleWebKit/533.1 (KHTML, like Gecko) Version/4.0 Mobile Safari/533.1';
            $try = array(
                array('https://www.facebook.com/plugins/video.php?show_text=false&href=' . rawurlencode('https://www.facebook.com/watch/?v=' . $vid0), $mob),
                array('https://www.facebook.com/video/embed?video_id=' . $vid0, $mob),
                array('https://m.facebook.com/watch/?v=' . $vid0, $mob),
                array('https://mbasic.facebook.com/video.php?v=' . $vid0, $old),
                array('https://www.facebook.com/watch/?v=' . $vid0, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36'),
            );
            foreach ($try as $i => $t) {
                $x = sb_fl_fetch($t[0], $t[1]);
                if (is_wp_error($x)) {
                    $dbg0[] = $i . ':err';
                    continue;
                }
                $hh = $x[0];
                $dbg0[] = $i . ':' . strlen($hh) . (false !== stripos($x[1], 'login') ? 'L' : '');
                $got = '';
                foreach (array('browser_native_hd_url', 'playable_url_quality_hd', 'hd_src', 'hd_src_no_ratelimit', 'browser_native_sd_url', 'playable_url', 'sd_src', 'sd_src_no_ratelimit') as $k) {
                    if (preg_match('#"' . $k . '"\s*:\s*"(https:[^"]+)"#', $hh, $m2)) {
                        $got = sb_fl_unjson($m2[1]);
                        if ('' !== $got) {
                            break;
                        }
                    }
                }
                if ('' === $got && preg_match('#/video_redirect/\?src=([^"&\']+)#', $hh, $m3)) {
                    $got = urldecode(html_entity_decode($m3[1]));
                }
                if ('' !== $got) {
                    $out['src'] = $got;
                    $out['how'] = 'alt' . $i;
                    if ('' === $out['img']) {
                        $out['img'] = sb_fl_meta($hh, 'og:image');
                    }
                    break;
                }
            }
        }
    }
    // 3) the video belongs to one of our own Pages: ask Facebook directly with the Page token (works for private-looking share links too)
    $dbg = $dbg0 ? array('alt ' . implode(' ', $dbg0)) : array();
    if ('' === $out['src'] && function_exists('sb_share_graph')) {
        $ids = array();
        foreach (array($link, $out['url'], isset($fin) ? $fin : '', isset($h2) ? '' : '') as $u) {
            if ('' !== $u && preg_match('#(?:/videos/(?:[^/?]+/)?|/reels?/|[?&]v=|story_fbid=|/watch/?\?v=)(\d{8,})#', (string) $u, $mm)) {
                $ids[$mm[1]] = 1;
            }
        }
        $c   = sb_share_cfg();
        $tks = array('' => 'main');
        foreach ((array) get_option('sb_share_pages', array()) as $pid => $pg) {
            if (!empty($pg['token'])) {
                $tks[(string) $pg['token']] = (string) $pid;
            }
        }
        $dbg[] = 'id: ' . ($ids ? implode(',', array_keys($ids)) : 'none') . ' | url: ' . mb_substr((string) $out['url'], 0, 90);
        foreach (array_keys($ids) as $vid) {
            foreach ($tks as $tk => $nm) {
                $v = sb_share_graph($c, (string) $vid, array('fields' => 'source,length,picture,title,description'), (string) $tk);
                if (!is_wp_error($v) && !empty($v['source'])) {
                    $out['src'] = (string) $v['source'];
                    $out['how'] = 'graph:' . $nm;
                    $out['img'] = $out['img'] ?: (string) ($v['picture'] ?? '');
                    $out['desc'] = $out['desc'] ?: (string) ($v['description'] ?? '');
                    $out['title'] = $out['title'] ?: (string) ($v['title'] ?? '');
                    break 2;
                }
                $dbg[] = $nm . ': ' . (is_wp_error($v) ? mb_substr($v->get_error_message(), 0, 80) : 'no source');
            }
        }
    }
    if ('' === $out['src']) {
        return new WP_Error('sb_fl', ($dbg ? '[' . implode(' ; ', $dbg) . '] ' : '') . 'ভিডিওর ফাইল পাওয়া যায়নি। লিংকটা পাবলিক ভিডিওর কি না দেখুন (ক্লোজড বা প্রাইভেট হলে সাইট দেখতে পায় না)।');
    }
    return $out;
}

/** puts one link in the share queue. Returns array(ok(bool), text) */
function sb_fl_enqueue($link, $n = 0) {
    $link = esc_url_raw(trim((string) $link));
    $r    = sb_fl_resolve($link);
    if (is_wp_error($r)) {
        return array(false, $r->get_error_message());
    }
    $id = 'lnk-' . substr(md5(preg_replace('#[?&](fbclid|mibextid|__tn__|__cft__\[0\]|__xts__\[0\])=[^&]*#', '', $r['url'])), 0, 16);
    $q  = sb_share_queue();
    // an earlier run that uploaded to YouTube but failed on Instagram: run again, keeping what already worked
    if (isset($q[$id]) && ('done' === $q[$id]['status'] || ('working' === $q[$id]['status'] && (int) ($q[$id]['wt'] ?? 0) < time() - 900)) && !empty($q[$id]['steps']['yt']) && 0 === strpos((string) $q[$id]['steps']['yt'], 'ok:') && 0 !== strpos((string) ($q[$id]['steps']['ig'] ?? 'ok:'), 'ok:')) {
        $keep = array();
        foreach ((array) $q[$id]['steps'] as $k => $v) {
            if ('ai' === $k || 0 === strpos((string) $v, 'ok:')) {
                $keep[$k] = $v;
            }
        }
        $q[$id]['steps']  = $keep;
        $q[$id]['status'] = 'new';
        sb_share_queue_save($q);
        delete_transient('sb_share_lock');
        wp_schedule_single_event(time() + 5 + 20 * $n, 'sb_share_run', array($id));
        return array(true, 'আগের ইনস্টাগ্রাম ব্যর্থতার পর আবার লাইনে (ইউটিউবের অংশ আগেই হয়েছে)।');
    }
    if (isset($q[$id]) && in_array($q[$id]['status'], array('new', 'working', 'done'), true)) {
        return array(false, 'এই ভিডিও আগেই লাইনে দেওয়া হয়েছে (অবস্থা: ' . $q[$id]['status'] . ')।');
    }
    $msg = trim((string) $r['desc']);
    if ('' === $msg) {
        $msg = trim((string) $r['title']);
    }
    $q[$id] = array(
        't' => time(), 'fb' => $link, 'link' => $link, 'msg' => mb_substr($msg, 0, 1500), 'kind' => 'video', 'vid' => '', 'img' => (string) $r['img'],
        'src' => (string) $r['src'], 'status' => 'new', 'st' => 'link', 'steps' => array(), 'pgid' => '',
    );
    sb_share_queue_save($q);
    wp_schedule_single_event(time() + 5 + 20 * $n, 'sb_share_run', array($id));
    if (function_exists('spawn_cron')) {
        spawn_cron();
    }
    return array(true, 'লাইনে বসানো হয়েছে (' . ($r['how'] ?: 'ok') . ')।');
}

/** all Facebook links of a text -> queue; returns the lines to show */
function sb_fl_enqueue_many($text, $max = 10) {
    $L = array();
    $n = 0;
    if (preg_match_all('#https?://[^\s<>"\']+#iu', (string) $text, $mm)) {
        foreach (array_slice(array_unique($mm[0]), 0, $max) as $u) {
            $u = rtrim($u, '.,;)');
            if (!sb_fl_is_fb($u)) {
                continue;
            }
            list($ok, $t) = sb_fl_enqueue($u, $n);
            if ($ok) {
                $n++;
            }
            $L[] = ($ok ? '✅ ' : '⚠️ ') . esc_html($t) . ' — ' . esc_html(mb_substr($u, 0, 70));
        }
    }
    return array($n, $L);
}
