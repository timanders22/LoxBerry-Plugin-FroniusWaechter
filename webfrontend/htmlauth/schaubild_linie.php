<?php
/** Schaubild der Linie: was gezeigt und bedient wird. Zeichnen, Pruefen und Senden macht schaubild.php. */
if (!function_exists('frw_config')) {
    $frw_bild_ort = basename(dirname(__DIR__)) === 'plugins' ? dirname(__DIR__, 3) . '/html/plugins/' . basename(__DIR__) : dirname(__DIR__) . '/html';
    require_once $frw_bild_ort . '/frw_lib.php';
}
if (PHP_SAPI !== 'cli' && realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) { http_response_code(403); exit; }

if (!function_exists('frw_schaubild')) {

/** Ein Balken je Modul; gewarnt wird, sobald einer die Schwelle erreicht (wie frw_werte_dm()). */
function frw_schaubild_band($art, $id, $name, array $module, $schwelle, array $L)
{
    $soc = $art === 'soc';
    $feld = $soc ? 'schwelle_soc_streuung' : 'schwelle_zellen_mv';
    $tief = array_column($module, $soc ? 'soc' : 'u_min');
    $tief = $tief ? min($tief) : null;
    $balken = array();
    $gross = 0;
    foreach ($module as $k => $m) {
        $w = isset($m[$soc ? 'soc' : 'u_max']) && $tief !== null ? ($soc ? $m['soc'] - $tief : (int) round(($m['u_max'] - $tief) * 1000)) : null;
        $gross = max($gross, (float) $w);
        $nenne = $soc ? (isset($m['soc']) ? schaubild_mit($m['soc'], array('einheit' => '%'), $L) : '') : (isset($m['u_min'], $m['u_max']) ? sprintf(frw_t('BILD.VON_BIS'), schaubild_zahl($m['u_min'], 3, $L), schaubild_mit($m['u_max'], array('einheit' => 'V', 'stellen' => 3), $L)) : '');
        $balken[] = array('name' => (string) $k, 'text' => sprintf(frw_t('BILD.MODUL'), $k) . ($nenne !== '' ? ' (' . $nenne . ')' : ''), 'wert' => $w, 'art' => $schwelle > 0 && $w !== null ? ($w >= $schwelle ? 'schlecht' : ($w >= $schwelle / 2 ? 'warn' : 'gut')) : '');
    }
    return array('art' => 'balken', 'id' => $art . '_' . $id, 'titel' => sprintf(frw_t($soc ? 'BILD.T_SOC' : 'BILD.T_ZELLEN'), $name), 'text' => frw_t($soc ? 'BILD.X_SOC' : 'BILD.X_ZELLEN'), 'einheit' => $soc ? '%' : 'mV',
        'min' => 0, 'max' => max($soc ? 10 : 50, 1.5 * $schwelle, 1.2 * $gross), 'balken' => $balken, 'leer' => frw_t('BILD.LEER_SPEICHER'),
        'linien' => array(array('name' => frw_t($schwelle > 0 ? 'BILD.SCHWELLE' : 'BILD.SCHWELLE_AUS'), 'wert' => $schwelle, 'art' => 'warn', 'regler' => $feld) + ($schwelle > 0 ? array('zaehlen' => 'unter') : array())));
}

function frw_schaubild()
{
    $L = frw_schaubild_linie();
    $c = frw_config(false);
    if ($c === null) { $c = frw_vorgaben(); }
    $st = frw_stand_lesen();
    $stand = isset($st['ts']) && (int) $st['ts'] > 0 ? (int) $st['ts'] : null;
    $liste = frw_dm_liste($c);
    $karten = array();
    $ringe = array();
    $baender = array();
    $ohne_module = false;
    foreach (isset($st['dm']) && is_array($st['dm']) ? $st['dm'] : array() as $n => $dm) {
        if (!isset($liste[$n]) || !is_array($dm)) { continue; }
        $ok = !empty($dm['ok']);
        foreach (isset($dm['wr']) && is_array($dm['wr']) ? $dm['wr'] : array() as $id => $w) {
            $werte = array();
            if (isset($w['status'])) { $werte[] = array(frw_t('BILD.STATUS'), frw_text_oder_code(frw_status_schluessel($w['status']), $w['status'])); }
            if (isset($w['fehler']) && !frw_fehler_regulaer($w['fehler'])) { $werte[] = array(frw_t('BILD.FEHLER'), frw_text_oder_code(frw_fehler_schluessel($w['fehler']), $w['fehler']) . ' (' . (int) $w['fehler'] . ')'); }
            foreach (array('e_tag' => 'BILD.HEUTE', 'e_jahr' => 'BILD.JAHR') as $k => $t) { if (isset($w[$k])) { $werte[] = array(frw_t($t), schaubild_mit($w[$k] / 1000, array('einheit' => 'kWh', 'stellen' => $k === 'e_tag' ? 1 : 0), $L)); } }
            if (!isset($w['e_tag']) && !isset($w['e_jahr']) && isset($w['e_gesamt'])) { $werte[] = array(frw_t('BILD.GESAMT'), schaubild_mit($w['e_gesamt'] / 1000, array('einheit' => 'kWh', 'stellen' => 0), $L)); }     // GEN24
            $gestoert = !empty($w['stoerung']);
            $karten[] = array('name' => sprintf(frw_t('BILD.WR'), $n, $id), 'text' => frw_t(!$ok ? 'BILD.STILL' : ($gestoert ? 'BILD.STOERUNG' : 'BILD.IN_ORDNUNG')), 'lage' => !$ok ? 'weg' : ($gestoert ? 'fehler' : (isset($w['status']) && $w['status'] === 7 ? 'an' : 'aus')), 'werte' => $werte);
        }
        if (empty($dm['wr'])) { $karten[] = array('name' => sprintf(frw_t('BILD.DM'), $n), 'text' => frw_t($ok ? 'BILD.IN_ORDNUNG' : 'BILD.STILL'), 'lage' => $ok ? 'an' : 'weg', 'werte' => array()); }
        foreach (isset($dm['sp']) && is_array($dm['sp']) ? $dm['sp'] : array() as $id => $s) {
            $name = sprintf(frw_t('BILD.SPEICHER'), $n, $id);
            $ringe[] = array('name' => $name, 'wert' => isset($s['soc']) ? $s['soc'] : null, 'einheit' => '%', 'min' => 0, 'max' => 100, 'art' => $ok ? 'gut' : 'grau', 'unter' => isset($s['anzahl']) ? sprintf(frw_t('BILD.MODULE'), $s['anzahl']) : '',
                'marken' => isset($s['soc_min'], $s['soc_max']) ? array(array('name' => frw_t('BILD.TIEFSTES'), 'wert' => $s['soc_min']), array('name' => frw_t('BILD.HOECHSTES'), 'wert' => $s['soc_max'])) : array());
            $module = isset($s['module']) && is_array($s['module']) ? $s['module'] : array();
            $ohne_module = $ohne_module || !$module;
            if ($module && count($baender) < 4) {
                $baender[] = frw_schaubild_band('soc', $n . '_' . $id, $name, $module, (int) $c['schwelle_soc_streuung'], $L);
                $baender[] = frw_schaubild_band('zellen', $n . '_' . $id, $name, $module, (int) $c['schwelle_zellen_mv'], $L);
            }
        }
    }
    if (!$baender) { $baender[] = array('art' => 'balken', 'id' => 'module', 'titel' => frw_t('BILD.T_MODULE'), 'balken' => array(), 'leer' => frw_t($ohne_module ? 'BILD.LEER_MODULE' : 'BILD.LEER_SPEICHER')); }
    $teile = array(array('art' => 'karten', 'id' => 'wr', 'titel' => frw_t('BILD.T_WR'), 'karten' => $karten, 'leer' => frw_t('BILD.LEER')));
    if ($ringe) { $teile[] = array('art' => 'ring', 'id' => 'speicher', 'titel' => frw_t('BILD.T_RING'), 'ringe' => $ringe); }
    return array('stand' => $stand, 'alt_ab' => 3 * (int) $c['takt_s'], 'hinweis' => empty($c['dienst_ein']) ? frw_t('BILD.M_AUS') : '', 'teile' => array_merge($teile, $baender), 'regler' => array(
        array('id' => 'schwelle_soc_streuung', 'name' => frw_t('BILD.R_SOC'), 'einstellung' => true, 'art' => 'ganz', 'min' => 0, 'max' => FRW_STREUUNG_MAX, 'einheit' => '%', 'wert' => (int) $c['schwelle_soc_streuung'], 'hilfe' => frw_t('BILD.H_SCHWELLE')),
        array('id' => 'schwelle_zellen_mv', 'name' => frw_t('BILD.R_ZELLEN'), 'einstellung' => true, 'art' => 'ganz', 'min' => 0, 'max' => FRW_ZELLEN_MV_MAX, 'schritt' => 5, 'einheit' => 'mV', 'wert' => (int) $c['schwelle_zellen_mv'], 'hilfe' => frw_t('BILD.H_SCHWELLE'))));
}

function frw_schaubild_speichern($block)
{
    $c = frw_config();
    $c['schaubild'] = $block;
    return frw_config_speichern($c) ? true : frw_t('EINST.SCHREIBFEHLER');
}

function frw_schaubild_einstellen($id, $wert)
{
    if (!in_array($id, array('schwelle_soc_streuung', 'schwelle_zellen_mv'), true)) { return sprintf(frw_t('SICH.FREMD'), $id); }
    list($ok, $w, $grund) = frw_wert_pruefen($id, $wert);
    if (!$ok) { return $grund; }
    $c = frw_config();
    $c[$id] = $w;
    if (!frw_config_speichern($c)) { return frw_t('EINST.SCHREIBFEHLER'); }
    frw_log('Schaubild: ' . $id . ' auf ' . $w . ' gestellt.');
    return true;
}

function frw_schaubild_linie()
{
    return array(
        't' => 'frw_t',
        'titel' => frw_t('ALLGEMEIN.TITEL'),
        'bild' => 'frw_schaubild',
        'cfg' => function () { $c = frw_config(false); return $c === null ? frw_vorgaben() : $c; },
        'speichern' => 'frw_schaubild_speichern',
        'einstellen' => 'frw_schaubild_einstellen',
    );
}

}
return frw_schaubild_linie();
