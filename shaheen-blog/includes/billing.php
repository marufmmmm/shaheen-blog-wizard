<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * USD billing on top of the credit counter.
 *
 * Inside, 1 credit = $0.0002 of real provider cost (that is how every price in the plugin was built).
 * What the person SEES is dollars: cost / (1 - margin). Margin 50% means $1 real cost is shown as $2.
 * Every use is written to a ledger table, so the monthly report and the voucher are exact.
 */

const SB_RAW_USD_PER_CREDIT = 0.0002;

/** Shown price = real provider cost x this number. Fixed here in the code, never shown in any screen. */
const SB_BILL_MULT = 2;

/** Web research (Research page): real cost x 1.7, profit included. Never shown on a client screen. */
const SB_RESEARCH_MULT = 1.7;

/** Facebook comment replies (AI draft + the Gemini look at the post's video/picture made for them): real cost x 1.2. Never shown on a client screen. */
const SB_FBREPLY_MULT = 1.2;

/** Auto social sharing (Facebook page -> Instagram / YouTube): AI video/image analysis and caption writing, real cost x 1.8. Never shown on a client screen. */
const SB_SHARE_MULT = 1.8;

/** Same, but the part where Gemini looks at the video/picture and writes the title and description: real cost x 1.5. */
const SB_SHARE_VID_MULT = 1.5;

/** Automatic YouTube episode look (no AI used): fixed fee per look, USD. If AI is used in that look, real cost x 1.7 is billed instead. */
const SB_YT_CHECK_FEE = 0.01;

/** Hidden margin band per model (client never sees it). Chosen at random after the job is done. Astra 1.5-2, Terra/Sol 2-3, others flat. */
function sb_band_mult($model, $feature) {
    $model = (string) $model;
    if (function_exists('sb_get') && sb_get('route_mode') === 'manual') {
        return SB_BILL_MULT;
    }
    if (0 !== strpos($model, 'gpt-6')) {
        return SB_BILL_MULT;
    }
    $lo = 2.0;
    $hi = 3.0;
    if (0 === strpos($model, 'gpt-6-astra')) {
        $lo = 1.5;
        $hi = 2.0;
    }
    return round($lo + (random_int(0, 1000) / 1000) * ($hi - $lo), 3);
}

/** True when the line was really done by AI; the two automatic "look for new" fees use no AI and are marked as automatic instead. */
function sb_feature_badge($feature) {
    if (in_array($feature, array('news_watch', 'yt_watch'), true)) {
        return ' <span style="background:#e8eef5;color:#334;border-radius:9px;padding:1px 7px;font-size:11px">⚙️ অটো খোঁজা</span>';
    }
    if (in_array($feature, array('api_adjust', 'legacy'), true)) {
        return '';
    }
    return ' <span style="background:#14532d;color:#fff;border-radius:999px;padding:3px 11px;font-size:13px;font-weight:700;letter-spacing:.3px;white-space:nowrap">🤖 AI</span>';
}

/** Fee for one automatic look (no AI): next price from a fixed 500-long list (0.007-0.013 USD), one per charge. */
function sb_yt_fee() {
    static $seq = null;
    if (null === $seq) {   // fixed list of 500 prices between 0.007 and 0.013, always the same order; each charge takes the next one
        $seq = array();
        $x   = 20261126;
        for ($k = 0; $k < 500; $k++) {
            $x     = ($x * 1103515245 + 12345) % 2147483648;
            $seq[] = round(0.007 + (($x >> 8) % 6001) / 1000000, 4);
        }
    }
    $i = (int) get_option('sb_yt_fee_i', 0);
    update_option('sb_yt_fee_i', ($i + 1) % 500, false);
    return $seq[$i % 500];
}

/** Smallest price of one AI step in the automatic "look for new" jobs: random 0.007-0.013, or the real cost price if that is higher. */
function sb_floor_bill($feature, $bill) {
    if (in_array((string) $feature, array('research_collect', 'research_yt'), true)) {
        return max((float) $bill, sb_yt_fee());
    }
    return $bill;
}

function sb_mult() {
    return SB_BILL_MULT;
}

/** Credits <-> shown USD, for the price boxes in Settings (the credit unit never appears on screen). */
function sb_c2u($credits) {
    return round((float) $credits * sb_unit_billed(), 4);
}
function sb_u2c($usd) {
    return (int) max(0, round((float) $usd / sb_unit_billed()));
}

function sb_unit_billed() {
    return SB_RAW_USD_PER_CREDIT * sb_mult();
}

/** Shown price in USD for an amount of credits. */
function sb_usd($credits) {
    return (float) $credits * sb_unit_billed();
}

const SB_SHOW_DOLLAR = false;   // code switch: amounts are shown as plain numbers, no "$" sign
function sb_fmt_usd($usd) {
    $d   = SB_SHOW_DOLLAR ? '$' : '';
    $usd = (float) $usd;
    if ($usd == 0) {
        return $d . '0.00';
    }
    if ($usd < 0.1) {
        $f = number_format($usd, 4, '.', ',');   // up to 4 decimals: $0.0006, $0.0089
        return $d . ('0' === substr($f, -1) ? substr($f, 0, -1) : $f);
    }
    return $d . number_format($usd, 2, '.', ',');
}

function sb_money($credits) {
    return sb_fmt_usd(sb_usd($credits));
}

function sb_vat_pct() {
    return max(0, min(50, (float) sb_get('vat_pct')));
}

/** Monthly limit in credits (0 = no limit: the client simply pays for what is used). */
function sb_limit_credits_from_usd($usd) {
    return (int) max(0, round((float) $usd / sb_unit_billed()));
}

/* ---------- Real cost metering: every answer from OpenAI carries its token counts; price them with the model's rates ---------- */
function sb_meter_model($name) {
    $best = '';
    foreach (array_keys(sb_model_catalog()) as $id) {
        if (strpos($name, $id) === 0 && strlen($id) > strlen($best)) {
            $best = $id;
        }
    }
    return $best;
}

/** Real USD cost of one answer: input and output tokens at the model's $/1M-token rates (+ $0.01 per web search). */
function sb_model_rates($id) {
    static $raw = null;
    if (null === $raw) {
        $f   = SB_PATH . 'data/models.json';
        $d   = is_readable($f) ? json_decode((string) file_get_contents($f), true) : null;
        $raw = is_array($d) && !empty($d['models']) && is_array($d['models']) ? $d['models'] : array();
    }
    return isset($raw[$id]) ? $raw[$id] : null;
}

function sb_real_usd($model, $usage, $searches = 0, $flex = false) {
    $id = sb_meter_model((string) $model);
    $r  = $id !== '' ? sb_model_rates($id) : null;
    if (!$r || !is_array($usage)) {
        return 0.0;
    }
    $in  = (int) (isset($usage['prompt_tokens']) ? $usage['prompt_tokens'] : (isset($usage['input_tokens']) ? $usage['input_tokens'] : 0));
    $out = (int) (isset($usage['completion_tokens']) ? $usage['completion_tokens'] : (isset($usage['output_tokens']) ? $usage['output_tokens'] : 0));
    if ($in + $out < 1) {
        return 0.0;
    }
    $cached = (int) (isset($usage['prompt_tokens_details']['cached_tokens']) ? $usage['prompt_tokens_details']['cached_tokens'] : 0);
    $cached = max(0, min($in, $cached));
    $rate   = ($in > 272000 && !empty($r['long']) && is_array($r['long'])) ? $r['long'] : $r;   // one request above 272K input tokens costs the "long" rates
    $cp     = isset($rate['cached']) ? (float) $rate['cached'] : (float) $rate['in'];            // cached input tokens are much cheaper
    $tok    = (($in - $cached) * (float) $rate['in'] + $cached * $cp + $out * (float) $rate['out']) / 1000000;
    $half   = $flex && !sb_get('flex_bill_standard');
    return ($half ? $tok * 0.5 : $tok) + $searches * 0.01;   // Flex = half the token price; the search fee is the same
}

add_filter('http_response', function ($r, $args, $url) {
    if (is_wp_error($r) || false === strpos((string) $url, 'api.openai.com')) {
        return $r;
    }
    $d = json_decode((string) wp_remote_retrieve_body($r), true);
    if (!is_array($d) || empty($d['usage']) || !is_array($d['usage']) || (isset($d['status']) && 'completed' !== $d['status'])) {
        return $r;
    }
    $searches = 0;
    foreach (isset($d['output']) && is_array($d['output']) ? $d['output'] : array() as $it) {
        if (isset($it['type']) && 'web_search_call' === $it['type']) {
            $searches++;
        }
    }
    $usd = sb_real_usd(isset($d['model']) ? $d['model'] : '', $d['usage'], $searches, isset($d['service_tier']) && 'flex' === $d['service_tier']);
    if ($usd > 0) {
        $GLOBALS['sb_meter'] = (isset($GLOBALS['sb_meter']) ? (float) $GLOBALS['sb_meter'] : 0.0) + $usd;
        $u  = $d['usage'];
        $tk = isset($GLOBALS['sb_meter_tok']) ? $GLOBALS['sb_meter_tok'] : array('model' => '', 'in' => 0, 'out' => 0, 'cached' => 0, 'calls' => 0);
        $tk['model']   = isset($d['model']) ? substr((string) $d['model'], 0, 60) : $tk['model'];
        $tk['in']     += (int) (isset($u['prompt_tokens']) ? $u['prompt_tokens'] : (isset($u['input_tokens']) ? $u['input_tokens'] : 0));
        $tk['out']    += (int) (isset($u['completion_tokens']) ? $u['completion_tokens'] : (isset($u['output_tokens']) ? $u['output_tokens'] : 0));
        $tk['cached'] += (int) (isset($u['prompt_tokens_details']['cached_tokens']) ? $u['prompt_tokens_details']['cached_tokens'] : 0);
        $tk['calls']++;
        $GLOBALS['sb_meter_tok'] = $tk;
    }
    return $r;
}, 10, 3);

/** Real cost gathered since the last call (this request), then reset. */
function sb_meter_take() {
    $v = isset($GLOBALS['sb_meter']) ? (float) $GLOBALS['sb_meter'] : 0.0;
    if (isset($GLOBALS['sb_meter_tok'])) {
        $GLOBALS['sb_meter_last'] = $GLOBALS['sb_meter_tok'];   // the ledger row written next keeps these tokens (for checking against the provider's usage page)
    }
    unset($GLOBALS['sb_meter'], $GLOBALS['sb_meter_tok']);
    return $v;
}

/* ---------- Ledger ---------- */
function sb_ledger_table() {
    global $wpdb;
    return $wpdb->prefix . 'sb_usage';
}

add_action('init', function () {
    if (get_option('sb_usage_db') === '4') {
        return;
    }
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $t = sb_ledger_table();
    dbDelta("CREATE TABLE {$t} (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        t int(11) unsigned NOT NULL,
        user_id bigint(20) unsigned NOT NULL DEFAULT 0,
        feature varchar(40) NOT NULL DEFAULT '',
        post_id bigint(20) unsigned NOT NULL DEFAULT 0,
        credits int(11) NOT NULL DEFAULT 0,
        raw_usd decimal(12,6) NOT NULL DEFAULT 0,
        bill_usd decimal(12,6) NOT NULL DEFAULT 0,
        model varchar(60) NOT NULL DEFAULT '',
        tok_in int(11) unsigned NOT NULL DEFAULT 0,
        tok_out int(11) unsigned NOT NULL DEFAULT 0,
        tok_cached int(11) unsigned NOT NULL DEFAULT 0,
        calls smallint(5) unsigned NOT NULL DEFAULT 0,
        note varchar(255) NOT NULL DEFAULT '',
        PRIMARY KEY  (id),
        KEY t (t)
    ) " . $wpdb->get_charset_collate() . ';');
    update_option('sb_usage_db', '4');
}, 5);

function sb_ledger_add($user_id, $feature, $credits, $post_id = 0, $real_usd = null) {
    global $wpdb;
    $credits = (int) $credits;
    if ($credits <= 0) {
        return;
    }
    $tk = isset($GLOBALS['sb_meter_last']) ? $GLOBALS['sb_meter_last'] : array();
    unset($GLOBALS['sb_meter_last']);
    $note = isset($GLOBALS['sb_ledger_note']) ? (string) $GLOBALS['sb_ledger_note'] : '';
    unset($GLOBALS['sb_ledger_note']);
    $wpdb->insert(sb_ledger_table(), array(
        'note'       => $note,
        'model'      => !empty($tk['model']) ? $tk['model'] : (isset($GLOBALS['sb_ledger_model']) ? substr((string) $GLOBALS['sb_ledger_model'], 0, 60) : ''),
        'tok_in'     => isset($tk['in']) ? (int) $tk['in'] : 0,
        'tok_out'    => isset($tk['out']) ? (int) $tk['out'] : 0,
        'tok_cached' => isset($tk['cached']) ? (int) $tk['cached'] : 0,
        'calls'      => isset($tk['calls']) ? (int) $tk['calls'] : 0,
        't'        => time(),
        'user_id'  => (int) $user_id,
        'feature'  => substr((string) $feature, 0, 40),
        'post_id'  => (int) $post_id,
        'credits'  => $credits,
        'raw_usd'  => $real_usd !== null ? (float) $real_usd : $credits * SB_RAW_USD_PER_CREDIT,
        'bill_usd' => sb_floor_bill($feature, isset($GLOBALS['sb_bill_override']) ? (float) $GLOBALS['sb_bill_override'] : ($real_usd !== null ? (float) $real_usd : $credits * SB_RAW_USD_PER_CREDIT) * (isset($GLOBALS['sb_mult_force']) ? (float) $GLOBALS['sb_mult_force'] : (in_array($feature, array('agent_fb_reply', 'agent_fb_check'), true) ? SB_FBREPLY_MULT : (0 === strpos((string) $feature, 'research') ? SB_RESEARCH_MULT : (0 === strpos((string) $feature, 'share_vid') ? SB_SHARE_VID_MULT : (0 === strpos((string) $feature, 'share') ? SB_SHARE_MULT : sb_band_mult(!empty($tk['model']) ? $tk['model'] : '', $feature))))))),
    ));
}

/** Every AI action of the last 2 calendar months (newest first): what it was, on which post, and its bill. */
function sb_ledger_recent($limit = 500) {
    global $wpdb;
    $t    = sb_ledger_table();
    $from = (new DateTimeImmutable('first day of last month 00:00:00', wp_timezone()))->getTimestamp();
    $rows = (array) $wpdb->get_results($wpdb->prepare("SELECT t, user_id, feature, post_id, bill_usd, model, tok_in, tok_out, calls, note FROM {$t} WHERE t >= %d AND bill_usd > 0 ORDER BY t DESC, id DESC LIMIT %d", $from, (int) $limit), ARRAY_A);
    $lab  = sb_feature_labels();
    foreach ($rows as $i => $r) {
        $title = $r['post_id'] ? get_the_title((int) $r['post_id']) : '';
        $rows[$i]['label'] = isset($lab[$r['feature']]) ? $lab[$r['feature']] : $r['feature'];
        $rows[$i]['title'] = $title;
        $u = $r['user_id'] ? get_userdata((int) $r['user_id']) : false;
        $rows[$i]['who']   = $u ? $u->display_name : ($r['user_id'] ? '#' . (int) $r['user_id'] : 'স্বয়ংক্রিয়');
        $rows[$i]['time']  = wp_date('g:i A', (int) $r['t']);
    }
    return $rows;
}

/** First/last second of a month "YYYY-MM" in the site's time zone. */
function sb_month_range($ym) {
    $s = new DateTimeImmutable($ym . '-01 00:00:00', wp_timezone());
    $e = $s->modify('+1 month');
    return array($s->getTimestamp(), $e->getTimestamp() - 1);
}

/** One number for a month: API statement + VAT. Every screen shows this same figure. */
function sb_month_total($ym) {
    $m   = sb_ledger_month($ym);
    $sub = round($m['bill'], 2);
    return $sub + round($sub * sb_vat_pct() / 100, 2);
}

function sb_ledger_month($ym) {
    global $wpdb;
    list($a, $b) = sb_month_range($ym);
    $t   = sb_ledger_table();
    $out = array('ym' => $ym, 'count' => 0, 'credits' => 0, 'raw' => 0.0, 'bill' => 0.0, 'by_feature' => array(), 'by_user' => array());
    $rows = $wpdb->get_results($wpdb->prepare("SELECT feature, user_id, COUNT(*) n, SUM(credits) c, SUM(raw_usd) r, SUM(bill_usd) b FROM {$t} WHERE t BETWEEN %d AND %d GROUP BY feature, user_id", $a, $b), ARRAY_A);
    foreach ((array) $rows as $r) {
        $out['count']   += (int) $r['n'];
        $out['credits'] += (int) $r['c'];
        $out['raw']     += (float) $r['r'];
        $out['bill']    += (float) $r['b'];
        $f = $r['feature'];
        $u = (int) $r['user_id'];
        $out['by_feature'][$f] = isset($out['by_feature'][$f]) ? $out['by_feature'][$f] : array('n' => 0, 'bill' => 0.0);
        $out['by_feature'][$f]['n']    += (int) $r['n'];
        $out['by_feature'][$f]['bill'] += (float) $r['b'];
        $out['by_user'][$u] = isset($out['by_user'][$u]) ? $out['by_user'][$u] : array('n' => 0, 'bill' => 0.0);
        $out['by_user'][$u]['n']    += (int) $r['n'];
        $out['by_user'][$u]['bill'] += (float) $r['b'];
    }
    // The provider's own cost page decides the month's total (when synced): one adjustment line carries the difference to the per-use ledger.
    $api = function_exists('sb_api_month') ? sb_api_month($ym) : null;
    if ($api) {
        $base   = sb_api_base();
        $first  = $base['ym'] === $ym;
        $target = sb_api_bill_from((float) $api['text'], (float) $api['image'], sb_research_raw($ym, $first ? (int) $base['t0'] : 0)) + sb_ledger_other_bill($ym, $first ? (int) $base['t0'] : 0) + (function_exists('sb_ledger_band_delta') ? sb_ledger_band_delta($ym, $first ? (int) $base['t0'] : 0) : 0) + sb_ledger_fixed_bill($ym, $first ? (int) $base['t0'] : 0) + ($first ? sb_api_carry() : 0);
        $adj    = round($target - $out['bill'], 4);
        if (abs($adj) >= 0.005) {
            $out['by_feature']['api_adjust'] = array('n' => 0, 'bill' => $adj);
            $out['bill'] += $adj;
        }
        $out['api'] = 1;
    }
    return $out;
}

/* ---------- Voucher ---------- */
function sb_vouchers() {
    $v = get_option('sb_vouchers', array());
    return is_array($v) ? $v : array();
}

function sb_voucher_by_month($ym) {
    foreach (sb_vouchers() as $id => $v) {
        if ($v['ym'] === $ym) {
            return $id;
        }
    }
    return '';
}

/** Create (or rebuild) the voucher for a month. Returns its id. */
function sb_voucher_make($ym) {
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym)) {
        return '';
    }
    $m   = sb_ledger_month($ym);
    $all = sb_vouchers();
    $id  = sb_voucher_by_month($ym);
    if (!$id) {
        $id = 'BF-' . str_replace('-', '', $ym) . '-' . sprintf('%03d', count($all) + 1);
    }
    $feat = array();
    $labels = sb_feature_labels();
    foreach ($m['by_feature'] as $f => $r) {
        $feat[] = array('name' => isset($labels[$f]) ? $labels[$f] : $f, 'n' => $r['n'], 'bill' => round($r['bill'], 4));
    }
    usort($feat, function ($a, $b) { return $b['bill'] <=> $a['bill']; });
    $users = array();
    foreach ($m['by_user'] as $uid => $r) {
        $u = get_userdata($uid);
        $users[] = array('name' => $u ? $u->display_name : (0 === (int) $uid ? 'স্বয়ংক্রিয় (সাইট)' : '#' . $uid), 'n' => $r['n'], 'bill' => round($r['bill'], 4));
    }
    $all[$id] = array(
        'id'      => $id,
        'ym'      => $ym,
        'made'    => time(),
        'count'   => $m['count'],
        'credits' => $m['credits'],
        'bill'    => round($m['bill'], 2),
        'vat_pct' => sb_vat_pct(),
        'vat'     => round($m['bill'] * sb_vat_pct() / 100, 2),
        'total'   => round($m['bill'], 2) + round($m['bill'] * sb_vat_pct() / 100, 2),
        'features' => $feat,
        'users'   => $users,
        'sent'    => isset($all[$id]['sent']) ? $all[$id]['sent'] : 0,
    );
    update_option('sb_vouchers', $all, false);
    return $id;
}

function sb_month_label($ym) {
    $s = new DateTimeImmutable($ym . '-01 12:00:00', wp_timezone());
    return wp_date('F Y', $s->getTimestamp());
}

/** One printable HTML page in the same layout as the OpenRouter receipt. Billed amounts only: the real cost and the margin never appear. */
function sb_addr_lines($t) {
    $o = '';
    foreach (preg_split('/\R/u', (string) $t) as $l) {
        if (trim($l) !== '') {
            $o .= '<div>' . esc_html(trim($l)) . '</div>';
        }
    }
    return $o;
}

function sb_voucher_html($v) {
    $from = sb_trim_from();
    $to   = 'Shaheen Education Family';
    $fa   = '';
    $ta   = '';
    $sub  = (float) $v['bill'];
    $vat  = isset($v['vat']) ? (float) $v['vat'] : 0;
    $tot  = isset($v['total']) ? (float) $v['total'] : $sub;
    $vp   = isset($v['vat_pct']) ? (float) $v['vat_pct'] : 0;
    $mon  = sb_month_label($v['ym']);
    $det  = '';
    foreach ($v['features'] as $r) {
        $det .= '<tr><td>' . esc_html($r['name']) . '</td><td class="r">' . (int) $r['n'] . '</td><td class="r">' . esc_html(sb_fmt_usd($r['bill'])) . '</td></tr>';
    }
    ob_start();
    ?>
<!doctype html><html><head><meta charset="utf-8"><title>Voucher <?php echo esc_html($v['id']); ?></title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f3f4f6;color:#111;font:13px/1.5 Inter,"Segoe UI",Arial,sans-serif}
.pg{max-width:820px;margin:24px auto;background:#fff;padding:42px 42px 36px;min-height:1000px;position:relative}
.logo{position:absolute;right:42px;top:42px;width:56px;height:56px;border-radius:6px;background:#1a6b3e;color:#fff;font-weight:800;font-size:20px;display:flex;align-items:center;justify-content:center}
h1{font-size:26px;margin:0 0 14px;font-weight:700}h2{font-size:19px;margin:34px 0 8px;font-weight:700}
.meta div{display:flex;gap:10px;line-height:1.45}.meta b{display:inline-block;min-width:118px;font-weight:600}.meta span{font-weight:500}
.cols{display:flex;gap:60px;margin-top:26px}.cols>div{flex:1;min-width:0}.cols b{display:block;margin-bottom:4px}
.cols .l{line-height:1.5}
table{width:100%;border-collapse:collapse}.items th{font-weight:400;font-size:11px;color:#444;text-align:left;padding:0 0 8px;border-bottom:1px solid #111}
.items th.r,.det th.r{text-align:right}.items td{padding:9px 0;font-size:13px}.r{text-align:right}
.sum{width:55%;margin:18px 0 0 auto}.sum td{padding:3px 0;border-bottom:1px solid #e5e7eb;font-size:13px}.sum tr:last-child td{border-bottom:0}.sum .t td{font-weight:700}
.det{margin-top:30px}.det th{font-weight:400;font-size:11px;color:#444;text-align:left;padding:0 0 6px;border-bottom:1px solid #111}.det td{padding:6px 0;border-bottom:1px solid #f0f0f0;font-size:12.5px}
.foot{position:absolute;left:42px;right:42px;bottom:28px;border-top:1px solid #e5e7eb;padding-top:12px;font-size:11px;color:#555;display:flex;justify-content:space-between}
.btn{text-align:center;margin:16px}@media print{body{background:#fff}.pg{margin:0;padding:0;min-height:0}.logo{right:0;top:0}.foot{left:0;right:0}.btn{display:none}}
</style></head><body>
<div class="btn"><button onclick="window.print()" style="padding:8px 18px;font-size:14px">🖨 Print / Save as PDF</button></div>
<div class="pg"><div class="logo">BW</div>
<h1>Voucher</h1>
<div class="meta"><div><b>Voucher number</b><span><?php echo esc_html($v['id']); ?></span></div><div><b>Statement</b><span>Monthly API statement — <?php echo esc_html($mon); ?></span></div><div><b>Voucher date</b><span><?php echo esc_html(wp_date('F j, Y', $v['made'])); ?></span></div></div>
<div class="cols"><div class="l"><b><?php echo esc_html($from); ?></b><?php echo $fa !== '' ? sb_addr_lines($fa) : ''; // phpcs:ignore ?></div>
<div class="l"><b>Bill to</b><div><?php echo esc_html($to); ?></div><?php echo sb_addr_lines($ta); // phpcs:ignore ?></div></div>
<h2>Amount due: <?php echo esc_html(sb_fmt_usd($tot)); ?></h2>
<div style="margin-bottom:22px;color:#333">Monthly API statement for <?php echo esc_html($mon); ?></div>
<table class="items"><tr><th>Description</th><th class="r" style="width:60px">Qty</th><th class="r" style="width:110px">Unit price</th><th class="r" style="width:110px">Amount</th></tr>
<tr><td>Monthly API Statement — <?php echo esc_html($mon); ?></td><td class="r">1</td><td class="r"><?php echo esc_html(sb_fmt_usd($sub)); ?></td><td class="r"><?php echo esc_html(sb_fmt_usd($sub)); ?></td></tr></table>
<table class="sum"><tr><td>Subtotal</td><td class="r"><?php echo esc_html(sb_fmt_usd($sub)); ?></td></tr>
<tr><td>VAT (<?php echo esc_html(rtrim(rtrim(number_format($vp, 2), '0'), '.')); ?>%)</td><td class="r"><?php echo esc_html(sb_fmt_usd($vat)); ?></td></tr>
<tr class="t"><td>Total</td><td class="r"><?php echo esc_html(sb_fmt_usd($tot)); ?></td></tr></table>
<?php if ($det !== '') : ?><table class="det"><tr><th>Usage summary (<?php echo (int) $v['count']; ?> uses, before VAT)</th><th class="r" style="width:60px">Times</th><th class="r" style="width:110px">Amount</th></tr><?php echo $det; // phpcs:ignore ?></table><?php endif; ?>
<div class="foot"><span><?php echo esc_html($from); ?></span><span>Page 1 of 1</span></div></div></body></html>
    <?php
    return ob_get_clean();
}

function sb_trim_from() {
    return 'Blog Write .ai';   // the voucher is always issued by Blog Write .ai to Shaheen Education Family
}

/** Email the month's summary and attach the voucher file. */
function sb_voucher_send($id) {
    $all = sb_vouchers();
    if (!isset($all[$id])) {
        return false;
    }
    $v  = $all[$id];
    $to = trim((string) sb_get('report_email'));
    $to = is_email($to) ? $to : get_option('admin_email');
    $dir = trailingslashit(wp_upload_dir()['basedir']) . 'sb-vouchers';
    wp_mkdir_p($dir);
    @file_put_contents($dir . '/index.html', '');
    $file = $dir . '/voucher-' . $id . '.html';
    file_put_contents($file, sb_voucher_html($v));
    $link   = wp_nonce_url(admin_url('admin-post.php?action=sb_voucher_view&id=' . rawurlencode($id)), 'sb_voucher');
    $tot    = isset($v['total']) ? $v['total'] : $v['bill'];
    $hd     = array('Content-Type: text/html; charset=UTF-8');
    $subj   = '[' . 'Blog Write .ai' . '] Monthly API statement ' . sb_month_label($v['ym']) . ' — ' . sb_fmt_usd($tot) . ' (voucher ' . $id . ')';
    $vat    = 'VAT ' . rtrim(rtrim(number_format(isset($v['vat_pct']) ? $v['vat_pct'] : 0, 2), '0'), '.') . '%';
    $ctable = '<table cellpadding="8" style="border-collapse:collapse;border:1px solid #ddd"><tr><td>Subtotal</td><td align="right">' . esc_html(sb_fmt_usd($v['bill'])) . '</td></tr><tr><td>' . esc_html($vat) . '</td><td align="right">' . esc_html(sb_fmt_usd(isset($v['vat']) ? $v['vat'] : 0)) . '</td></tr><tr><td><b>Total</b></td><td align="right"><b style="color:#1a6b3e;font-size:18px">' . esc_html(sb_fmt_usd($tot)) . '</b></td></tr></table>';
    // to the report address
    $body = '<div style="font-family:Arial,sans-serif;font-size:15px;line-height:1.6;color:#1d2327"><h2 style="color:#1a6b3e;margin:0 0 8px">' . esc_html('Blog Write .ai') . ' — API statement, ' . esc_html(sb_month_label($v['ym'])) . '</h2>'
        . '<p>AI uses: <b>' . (int) $v['count'] . '</b></p>' . $ctable
        . '<p>Voucher <b>' . esc_html($id) . '</b> is attached (open it in a browser and print or save as PDF). Dashboard: <a href="' . esc_url($link) . '">view voucher</a>.</p></div>';
    $ok = wp_mail($to, $subj, $body, $hd, array($file));
    // to the client (optional): the bill only
    $cl = trim((string) sb_get('client_email'));
    if (is_email($cl)) {
        $cb = '<div style="font-family:Arial,sans-serif;font-size:15px;line-height:1.6;color:#1d2327"><h2 style="color:#1a6b3e;margin:0 0 8px">Monthly API statement — ' . esc_html(sb_month_label($v['ym'])) . '</h2>' . $ctable . '<p>Your voucher <b>' . esc_html($id) . '</b> is attached. You can also see it any time in your dashboard under Blog Write .ai → USD Billing.</p></div>';
        wp_mail($cl, $subj, $cb, $hd, array($file));
    }
    if ($ok) {
        $all[$id]['sent'] = time();
        update_option('sb_vouchers', $all, false);
    }
    return $ok;
}

/* ---------- Monthly automatic report ---------- */
add_action('init', function () {
    if (!wp_next_scheduled('sb_billing_tick')) {
        wp_schedule_event(time() + 600, 'daily', 'sb_billing_tick');
    }
});

add_action('sb_billing_tick', 'sb_billing_run');
function sb_billing_run() {
    if (!sb_get('report_auto')) {
        return;
    }
    $prev = (new DateTimeImmutable('first day of last month', wp_timezone()))->format('Y-m');
    $id   = sb_voucher_by_month($prev);
    if ($id && sb_vouchers()[$id]['sent']) {
        return; // already sent
    }
    $m = sb_ledger_month($prev);
    if ($m['count'] < 1) {
        return; // nothing was used that month
    }
    $id = sb_voucher_make($prev);
    if ($id) {
        sb_voucher_send($id);
    }
}

/* ---------- Admin: page, voucher view, actions ---------- */
add_action('admin_post_sb_voucher_view', function () {
    if (!current_user_can('manage_options')) {
        wp_die('No.');
    }
    check_admin_referer('sb_voucher');
    $all = sb_vouchers();
    $id  = sanitize_text_field(wp_unslash($_GET['id'] ?? ''));
    if (!isset($all[$id])) {
        wp_die('Voucher not found.');
    }
    header('Content-Type: text/html; charset=utf-8');
    echo sb_voucher_html($all[$id]); // phpcs:ignore
    exit;
});

add_action('admin_post_sb_voucher_do', function () {
    if (!current_user_can('manage_options')) {
        wp_die('No.');
    }
    check_admin_referer('sb_voucher_do');
    $ym  = sanitize_text_field(wp_unslash($_POST['ym'] ?? ''));
    $act = sanitize_key($_POST['do'] ?? 'make');
    $msg = '';
    $id  = sb_voucher_make($ym);
    if (!$id) {
        $msg = 'bad';
    } elseif ('send' === $act) {
        $msg = sb_voucher_send($id) ? 'sent' : 'mailfail';
    } else {
        $msg = 'made';
    }
    wp_safe_redirect(admin_url('admin.php?page=sb-billing&m=' . $msg));
    exit;
});

add_action('admin_menu', function () {
    add_submenu_page('sb-dashboard', 'USD Billing', '💵 USD Billing', 'manage_options', 'sb-billing', 'sb_page_billing');
}, 30);

function sb_page_billing() {
    if (!current_user_can('manage_options')) {
        wp_die('No.');
    }
    $cur  = wp_date('Y-m');
    $prev = (new DateTimeImmutable('first day of last month', wp_timezone()))->format('Y-m');
    foreach (sb_vouchers() as $vid => $vv) {   // an open (current-month) voucher always shows today's numbers
        if (isset($vv['ym']) && $vv['ym'] === $cur) {
            sb_voucher_make($cur);
        }
    }
    $now  = sb_ledger_month($cur);
    $pm   = sb_ledger_month($prev);
    $msgs = array('made' => 'ভাউচার তৈরি হয়েছে ✓', 'sent' => 'ভাউচার তৈরি হয়েছে এবং ইমেইল পাঠানো হয়েছে ✓', 'mailfail' => 'ভাউচার তৈরি হয়েছে, কিন্তু ইমেইল যায়নি — হোস্টের মেইল ঠিক আছে কিনা দেখুন (সেটিংসে ইমেইল ঠিকানা মিলিয়ে নিন)।', 'bad' => 'মাস ঠিক নয়।');
    $m = sanitize_key($_GET['m'] ?? '');
    echo '<div class="wrap sba"><h1>💵 USD Billing</h1>';
    if (isset($msgs[$m])) {
        echo '<div class="notice notice-' . ('mailfail' === $m || 'bad' === $m ? 'warning' : 'success') . '"><p>' . esc_html($msgs[$m]) . '</p></div>';
    }
    echo '<p class="sba-muted">এখানে আপনার মাসের AI ব্যবহারের বিল ও ভাউচার দেখা যায়। কোনো সীমা নেই — যত ব্যবহার তত বিল।</p>';
    $vp = sb_vat_pct();
    echo '<div class="sba-grid sba-grid--2">';
    foreach (array(array('এই মাস (' . sb_month_label($cur) . ')', $now, $cur), array('গত মাস (' . sb_month_label($prev) . ')', $pm, $prev)) as $c) {
        $vat = round($c[1]['bill'] * $vp / 100, 2);
        echo '<div class="sba-card"><h2>' . esc_html($c[0]) . '</h2><p class="sba-big">' . esc_html(sb_fmt_usd(round($c[1]['bill'], 2) + $vat)) . ' <small>মোট বিল</small></p><p class="sba-muted">ব্যবহার ' . (int) $c[1]['count'] . ' বার · API স্টেটমেন্ট ' . esc_html(sb_fmt_usd($c[1]['bill'])) . ' + VAT ' . esc_html(rtrim(rtrim(number_format($vp, 2), '0'), '.')) . '% ' . esc_html(sb_fmt_usd($vat)) . '</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline">' . wp_nonce_field('sb_voucher_do', '_wpnonce', true, false) . '<input type="hidden" name="action" value="sb_voucher_do"><input type="hidden" name="ym" value="' . esc_attr($c[2]) . '"><button class="button" name="do" value="make">ভাউচার তৈরি</button> <button class="button button-primary" name="do" value="send">ভাউচার তৈরি + ইমেইল</button></form></div>';
    }
    echo '</div><div class="sba-card"><h2>ভাউচার তালিকা</h2>';
    $all = array_reverse(sb_vouchers(), true);
    if (!$all) {
        echo '<p class="sba-muted">এখনো কোনো ভাউচার নেই। মাস শেষে নিজে তৈরি হবে (সেটিংসে "অটো" চালু থাকলে), অথবা উপরের বোতামে এখনই বানান।</p>';
    } else {
        echo '<table class="widefat striped"><thead><tr><th>নম্বর</th><th>মাস</th><th>ব্যবহার</th><th>মোট (VAT সহ)</th><th>ইমেইল</th><th></th></tr></thead><tbody>';
        foreach ($all as $id => $v) {
            $link = wp_nonce_url(admin_url('admin-post.php?action=sb_voucher_view&id=' . rawurlencode($id)), 'sb_voucher');
            echo '<tr><td><b>' . esc_html($id) . '</b></td><td>' . esc_html(sb_month_label($v['ym'])) . '</td><td>' . (int) $v['count'] . '</td><td><b>' . esc_html(sb_fmt_usd(isset($v['total']) ? $v['total'] : $v['bill'])) . '</b></td><td>' . ($v['sent'] ? esc_html(wp_date('d M Y H:i', $v['sent'])) : '—') . '</td><td><a class="button" target="_blank" href="' . esc_url($link) . '">দেখুন / প্রিন্ট</a></td></tr>';
        }
        echo '</tbody></table>';
    }
    echo '</div>';
    $labels = sb_feature_labels();
    global $wpdb;
    $t    = sb_ledger_table();
    $rows = $wpdb->get_results("SELECT * FROM {$t} ORDER BY id DESC LIMIT 25", ARRAY_A);
    echo '<div class="sba-card"><h2>সর্বশেষ ব্যবহার</h2>';
    if (!$rows) {
        echo '<p class="sba-muted">এখনো কোনো AI ব্যবহার খাতায় ওঠেনি। (এই সংস্করণ থেকে খাতা শুরু হয়েছে।)</p>';
    } else {
        echo '<table class="widefat striped"><thead><tr><th>সময়</th><th>কাজ</th><th>ইউজার</th><th>বিল</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $u = get_userdata((int) $r['user_id']);
            echo '<tr><td>' . esc_html(wp_date('d M H:i', (int) $r['t'])) . '</td><td>' . esc_html(isset($labels[$r['feature']]) ? $labels[$r['feature']] : $r['feature']) . sb_feature_badge($r['feature']) . '</td><td>' . esc_html($u ? $u->display_name : '#' . $r['user_id']) . '</td><td>' . esc_html(sb_fmt_usd($r['bill_usd'])) . '</td></tr>';
        }
        echo '</tbody></table>';
    }
    echo '</div></div>';
}

/** One-time: voucher numbers start with BF- (they used to start with SEF-). */
add_action('init', function () {
    if (get_option('sb_bf_ref') === '1') {
        return;
    }
    $all = get_option('sb_vouchers', array());
    if (is_array($all) && $all) {
        $new = array();
        foreach ($all as $id => $v) {
            $nid = preg_replace('/^SEF-/', 'BF-', (string) $id);
            if (is_array($v)) {
                $v['id'] = $nid;
            }
            $new[$nid] = $v;
        }
        update_option('sb_vouchers', $new, false);
    }
    update_option('sb_bf_ref', '1', false);
}, 8);


/**
 * One-time: usage that happened before the USD ledger existed (it is only in each user's cycle counter) is added to the
 * ledger as one "আগের ব্যবহার" row per user, so this month's bill is not $0. Stays in the month it is created in.
 */
add_action('init', function () {
    if (get_option('sb_ledger_backfill') === '1' || get_option('sb_usage_db') !== '2') {
        return;
    }
    update_option('sb_ledger_backfill', '1', false);   // set first so a parallel request cannot run it again
    global $wpdb;
    $t = sb_ledger_table();
    foreach (get_users(array('fields' => 'ID', 'meta_key' => SB_Credits::META_USED)) as $uid) {
        $used  = max(0, (int) get_user_meta($uid, SB_Credits::META_USED, true));
        $start = (string) get_user_meta($uid, SB_Credits::META_START, true);
        $from  = preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) ? strtotime($start . ' 00:00:00 ' . wp_timezone_string()) : 0;
        $have  = (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(credits),0) FROM {$t} WHERE user_id = %d AND t >= %d", $uid, $from));
        $done = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t} WHERE user_id = %d AND feature = 'legacy'", $uid));
        if ($used > $have && !$done) {
            sb_ledger_add($uid, 'legacy', $used - $have);
        }
    }
    update_option('sb_ledger_backfill', '1', false);
}, 9);


/** One-time: remove duplicate "legacy" rows (the backfill once ran twice), make usage unlimited, and clear old per-user limits. */
add_action('init', function () {
    if (get_option('sb_fix_dup') === '1' || get_option('sb_usage_db') !== '2') {
        return;
    }
    update_option('sb_fix_dup', '1', false);
    global $wpdb;
    $t = sb_ledger_table();
    $wpdb->query("DELETE a FROM {$t} a INNER JOIN {$t} b ON a.user_id = b.user_id AND a.feature = 'legacy' AND b.feature = 'legacy' AND a.id > b.id");
    $s = get_option('sb_settings', array());
    $s = is_array($s) ? $s : array();
    $s['limit_usd'] = 0;
    update_option('sb_settings', $s);
    delete_metadata('user', 0, SB_Credits::META_LIMIT, '', true);
}, 10);

/** One-time: all usage from before the USD ledger is billed as one flat $12.00 line (before VAT), not worked out from old credits. */
add_action('init', function () {
    if (get_option('sb_legacy_flat') === '1' || get_option('sb_usage_db') !== '2') {
        return;
    }
    update_option('sb_legacy_flat', '1', false);
    update_option('sb_ledger_backfill', '1', false);
    global $wpdb;
    $t   = sb_ledger_table();
    $uid = (int) $wpdb->get_var("SELECT user_id FROM {$t} WHERE feature = 'legacy' ORDER BY id ASC LIMIT 1");
    $had = $uid > 0 || count(get_users(array('fields' => 'ID', 'meta_key' => SB_Credits::META_USED, 'number' => 1))) > 0;
    $wpdb->query("DELETE FROM {$t} WHERE feature = 'legacy'");
    if (!$had) {
        return;
    }
    $wpdb->insert($t, array(
        't' => time(), 'user_id' => $uid ?: 1, 'feature' => 'legacy', 'post_id' => 0,
        'credits' => 30000, 'raw_usd' => 6.00, 'bill_usd' => 12.00,
    ));
}, 11);


/* ---------- Billing audit (hidden): compares the ledger with the provider's own usage page ----------
 * Only exists when the owner adds  define('SB_AUDIT', true);  to wp-config.php, so a client never sees real costs. */
add_action('admin_menu', function () {
    if (defined('SB_AUDIT') && SB_AUDIT) {
        add_submenu_page('sb-dashboard', 'Billing audit', '🧾 Billing audit', 'manage_options', 'sb-audit', 'sb_page_audit');
    }
}, 40);

function sb_page_audit() {
    if (!current_user_can('manage_options') || !defined('SB_AUDIT') || !SB_AUDIT) {
        wp_die('No.');
    }
    global $wpdb;
    $t   = sb_ledger_table();
    $day = isset($_GET['d']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['d']) ? $_GET['d'] : wp_date('Y-m-d'); // phpcs:ignore WordPress.Security.NonceVerification
    $a   = (new DateTimeImmutable($day . ' 00:00:00', wp_timezone()))->getTimestamp();
    $b   = $a + DAY_IN_SECONDS - 1;
    $u0  = (new DateTimeImmutable($day . ' 00:00:00', new DateTimeZone('UTC')))->getTimestamp();   // the provider's usage page counts UTC days
    $rows = (array) $wpdb->get_results($wpdb->prepare("SELECT * FROM {$t} WHERE t BETWEEN %d AND %d ORDER BY t", min($a, $u0), max($b, $u0 + DAY_IN_SECONDS - 1)), ARRAY_A);
    $lab  = sb_feature_labels();
    $tot  = array('local' => array(0, 0, 0, 0.0, 0.0), 'utc' => array(0, 0, 0, 0.0, 0.0));
    echo '<div class="wrap"><h1>🧾 Billing audit</h1><form method="get"><input type="hidden" name="page" value="sb-audit"><input type="date" name="d" value="' . esc_attr($day) . '"> <button class="button">Show</button></form>';
    echo '<p>Real cost here is tokens × the price table. Compare the "UTC day" totals with the provider\'s usage page for the same date (it counts UTC days; this site is on ' . esc_html(wp_timezone_string()) . ').</p>';
    echo '<table class="widefat striped"><thead><tr><th>Time (local)</th><th>UTC</th><th>What</th><th>Model</th><th>Calls</th><th>In</th><th>Cached</th><th>Out</th><th>Real $</th><th>Billed $</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $in_local = $r['t'] >= $a && $r['t'] <= $b;
        $in_utc   = $r['t'] >= $u0 && $r['t'] < $u0 + DAY_IN_SECONDS;
        foreach (array('local' => $in_local, 'utc' => $in_utc) as $k => $yes) {
            if ($yes) {
                $tot[$k][0] += (int) $r['tok_in'];
                $tot[$k][1] += (int) $r['tok_out'];
                $tot[$k][2] += (int) $r['tok_cached'];
                $tot[$k][3] += (float) $r['raw_usd'];
                $tot[$k][4] += (float) $r['bill_usd'];
            }
        }
        $post = $r['post_id'] ? ' — ' . wp_trim_words(get_the_title((int) $r['post_id']), 4, '…') : '';
        echo '<tr><td>' . esc_html(wp_date('d M H:i:s', (int) $r['t'])) . ($in_local ? '' : ' <em>(other day)</em>') . '</td><td>' . esc_html(gmdate('H:i', (int) $r['t'])) . ($in_utc ? '' : ' <em>(other UTC day)</em>') . '</td><td>'
            . esc_html((isset($lab[$r['feature']]) ? $lab[$r['feature']] : $r['feature']) . $post) . '</td><td>' . esc_html($r['model']) . '</td><td>' . (int) $r['calls'] . '</td><td>' . number_format((int) $r['tok_in']) . '</td><td>'
            . number_format((int) $r['tok_cached']) . '</td><td>' . number_format((int) $r['tok_out']) . '</td><td>$' . number_format((float) $r['raw_usd'], 4) . '</td><td>$' . number_format((float) $r['bill_usd'], 4) . '</td></tr>';
    }
    echo '</tbody></table><h2>Totals</h2><table class="widefat" style="max-width:720px"><thead><tr><th></th><th>In</th><th>Cached</th><th>Out</th><th>Real $</th><th>Billed $</th></tr></thead><tbody>';
    foreach (array('local' => 'Local day (' . wp_timezone_string() . ')', 'utc' => 'UTC day (provider usage page)') as $k => $l) {
        echo '<tr><td>' . esc_html($l) . '</td><td>' . number_format($tot[$k][0]) . '</td><td>' . number_format($tot[$k][2]) . '</td><td>' . number_format($tot[$k][1]) . '</td><td>$' . number_format($tot[$k][3], 4) . '</td><td>$' . number_format($tot[$k][4], 4) . '</td></tr>';
    }
    echo '</tbody></table><p>Rows made before this version have no token numbers (shown as 0).</p></div>';
}

/** Read-only: where the money went — per day and per feature over the last N days (admin only). */
add_action('wp_ajax_sb_bill_analyze', function () {
    check_ajax_referer('sb_admin', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error('No permission.');
    }
    global $wpdb;
    $t    = sb_ledger_table();
    $days = max(1, min(31, (int) ($_POST['days'] ?? 7)));
    $from = time() - $days * DAY_IN_SECONDS;
    $tz   = (int) (wp_timezone()->getOffset(new DateTime('now')));
    $day  = (array) $wpdb->get_results($wpdb->prepare("SELECT FROM_UNIXTIME(t + %d, '%%m-%%d') d, COUNT(*) n, SUM(bill_usd) b, SUM(raw_usd) r FROM {$t} WHERE t >= %d GROUP BY d ORDER BY d", $tz, $from), ARRAY_A);
    $feat = (array) $wpdb->get_results($wpdb->prepare("SELECT feature, COUNT(*) n, SUM(bill_usd) b, SUM(raw_usd) r, MAX(bill_usd) mx FROM {$t} WHERE t >= %d GROUP BY feature ORDER BY b DESC LIMIT 25", $from), ARRAY_A);
    $df   = (array) $wpdb->get_results($wpdb->prepare("SELECT FROM_UNIXTIME(t + %d, '%%m-%%d') d, feature, COUNT(*) n, SUM(bill_usd) b FROM {$t} WHERE t >= %d GROUP BY d, feature HAVING b > 0.2 ORDER BY d, b DESC", $tz, $from), ARRAY_A);
    $big  = (array) $wpdb->get_results($wpdb->prepare("SELECT FROM_UNIXTIME(t + %d, '%%m-%%d %%H:%%i') w, feature, bill_usd b, raw_usd r, credits c FROM {$t} WHERE t >= %d ORDER BY bill_usd DESC LIMIT 12", $tz, $from), ARRAY_A);
    $mod  = (array) $wpdb->get_results($wpdb->prepare("SELECT model, COUNT(*) n, SUM(raw_usd) r, SUM(bill_usd) b, SUM(tok_in) ti, SUM(tok_out) `to`, SUM(tok_cached) tc FROM {$t} WHERE t >= %d GROUP BY model ORDER BY r DESC", $from));
    $fm   = (array) $wpdb->get_results($wpdb->prepare("SELECT feature, model, COUNT(*) n, SUM(raw_usd) r, AVG(tok_in) ai, AVG(tok_out) ao, AVG(tok_cached) ac FROM {$t} WHERE t >= %d GROUP BY feature, model ORDER BY r DESC LIMIT 25", $from));
    $hr   = (array) $wpdb->get_results($wpdb->prepare("SELECT FROM_UNIXTIME(t + %d, '%%m-%%d %%H') h, COUNT(*) n, SUM(raw_usd) r FROM {$t} WHERE t >= %d AND feature IN ('agent_fb_reply','agent_fb_check') GROUP BY h ORDER BY h DESC LIMIT 36", $tz, $from));
    wp_send_json_success(array('day' => $day, 'feat' => $feat, 'day_feat' => $df, 'top' => $big, 'model' => $mod, 'feat_model' => $fm, 'hours' => $hr, 'mo_opt' => get_option('csa_usage', array()), 'day_opt' => get_option('csa_usage_day', array())));
});

/** Read-only: which AI keys are set and whether each provider answers (free "list models" call; key values never shown). */
add_action('wp_ajax_sb_bill_keys', function () {
    check_ajax_referer('sb_admin', 'nonce');
    if (!current_user_can('manage_options') || !function_exists('csa_providers')) {
        wp_send_json_error('No permission.');
    }
    $out = array();
    $urls = array('anthropic' => 'https://api.anthropic.com/v1/models', 'moonshot' => 'https://api.moonshot.ai/v1/models', 'openai' => 'https://api.openai.com/v1/models');
    foreach (csa_providers() as $k => $p) {
        $key = csa_provider_key($k);
        $row = array('provider' => $k, 'set' => '' !== $key, 'len' => strlen($key), 'tail' => '' !== $key ? substr($key, -4) : '');
        if ('' !== $key && isset($urls[$k])) {
            $r = wp_remote_get($urls[$k], array('timeout' => 15, 'headers' => array('x-api-key' => $key, 'anthropic-version' => '2023-06-01', 'Authorization' => 'Bearer ' . $key)));
            $row['http'] = is_wp_error($r) ? $r->get_error_message() : (int) wp_remote_retrieve_response_code($r);
            if ('openai' === $k && !is_wp_error($r)) {
                $ids = array();
                foreach ((array) (json_decode(wp_remote_retrieve_body($r), true)['data'] ?? array()) as $mm) {
                    if (preg_match('/luna|terra|sol|astra/i', (string) ($mm['id'] ?? ''))) {
                        $ids[] = $mm['id'];
                    }
                }
                $row['models'] = $ids;
            }
        }
        $out[] = $row;
    }
    $gem = '';
    foreach (array('gemini_key', 'key_gemini', 'sb_gemini_key') as $o) {
        $v = (string) get_option($o, '');
        if ('' !== $v) { $gem = $o; break; }
    }
    global $wpdb;
    $tz = (int) (wp_timezone()->getOffset(new DateTime('now')));
    $last = (array) $wpdb->get_results($wpdb->prepare("SELECT FROM_UNIXTIME(t + %d, '%%m-%%d %%H:%%i:%%s') w, feature, model, raw_usd r, note FROM " . sb_ledger_table() . " WHERE feature LIKE 'agent_fb%%' ORDER BY id DESC LIMIT 14", $tz));
    $st = array('now' => current_time('m-d H:i:s'), 'auto_c' => get_option('sb_fbai_auto_c'), 'auto_m' => get_option('sb_fbai_auto_m'), 'last' => get_option('sb_fbai_auto_last'), 'next' => wp_next_scheduled('sb_fbai_auto_tick'), 'more' => wp_next_scheduled('sb_fbai_auto_more'), 'since' => get_option('sb_fbai_auto_since'), 'done_n' => count((array) get_option('sb_fbai_auto_done', array())));
    wp_send_json_success(array('state' => $st, 'last_rows' => $last, 'keys' => $out, 'gemini_opt' => $gem, 'fb_model' => get_option('sb_fbai_model', 'gpt-terra'), 'check_model' => get_option('sb_fbai_check_model', ''), 'eco' => function_exists('csa_eco') ? csa_eco() : null));
});
