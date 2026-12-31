<?php
/**
 * Fronius-Waechter - gemeinsamer Unterbau
 *
 * Liest die Fronius Solar API v1 der eingetragenen Datamanager, NUR lesend:
 * Status- und Fehlercode je Wechselrichter, die geraetegezaehlten Energie-
 * staende und - wenn eingeschaltet - die Werte der Speichermodule. Kein
 * Modbus, kein Befehl, keine Steuerung.
 *
 * Rollen (Regeln/03, drei Aufgaben, drei Dateien):
 *   webfrontend/htmlauth/index.php   Oberflaeche
 *   bin/frw_dienst.php               Abruf im Minutentakt (Cron)
 *   webfrontend/html/index.php       Endpunkt fuer den Miniserver (liest nur
 *                                    den Stand, fragt nie einen Datamanager)
 *
 * Rueksicht auf andere Leser derselben Datamanager (im Haus: Einspeisebremse,
 * 5-s-Takt): je Datamanager eine Anfrage nach der anderen, nie zwei zugleich
 * (Sperre abruf.lock auch fuer den Messknopf im Reiter Test), 4 s Abstand
 * zwischen zwei Anfragen an denselben Datamanager (Solar API V1, 42,0410,2012,
 * Abschnitt 2.6 "Timeout"), kurze Zeitueberschreitung, grober Takt.
 *
 * (c) Fronius-Waechter Plugin Authors - MIT-Lizenz
 */

/* 0.9.3: Das gemeinsame Sicherungsmodul (Abschrift von Werkzeuge/gemeinsam/sicherung.php, Auftrag des Hausherrn
 * 12.11.2026): Einstellungen sichern und zurueckspielen nach denselben Regeln wie in den anderen Linien. Die
 * Beschreibung dieser Linie steht in frw_sicherung_beschreibung(). */
require_once __DIR__ . '/sicherung.php';
require_once __DIR__ . '/haus_bereiche.php';     // gemeinsame Bereiche unter haus/ (seit 0.9.10, Regeln/07)
/* 0.9.7 (Erweiterung E1): das gemeinsame Sprachmodul (Abschrift von Werkzeuge/gemeinsam/sprachausgabe.php, byte-gleich,
 * gemeinsam_pruefen.py). Sprachansagen bei einer Stoerung und beim Ueberschreiten der Zellspannungsschwelle - beide
 * Anlaesse ab Werk aus; Nachtruhe, Sperre und der Schalter "Ansagen aus" (haus/ansage/ruhe) stehen im Modul. */
require_once __DIR__ . '/sprachausgabe.php';
require_once __DIR__ . '/meldung.php';     // Statusmeldungen an SignalBot (seit 0.9.10)
require_once __DIR__ . '/schaubild.php';

/* ------------------------------------------------------------------
 * Grenzen - jede steht genau hier (Regeln/04).
 * ------------------------------------------------------------------ */
/* 0.9.7 (fremder Pruefer F9): die Fassung kommt aus dem gemeinsamen Stueck fassung.php (Abschrift neben dieser Datei,
   byte-gleich mit Werkzeuge/gemeinsam/fassung.php), wie die Kopfzeile seit 21.11.2026. Bis 0.9.6 stand hier die feste
   Konstante FRW_FASSUNG = '0.9.3' (User-Agent, stand.json, Schlusszeile des Selbsttests), seit 0.9.4 nicht nachgezogen.
   Findet keine Stufe eine Fassung, ist sie '' - nie eine geratene Nummer. */
require_once __DIR__ . '/fassung.php';
require_once __DIR__ . '/gesund.php';

function frw_fassung()
{
    return plugin_fassung(__DIR__);
}

define('FRW_DM_MAX', 4);
/* Takt: Vorgabe 300 s. Status- und Fehlercode, Energiestaende und
   Modulwerte aendern sich im Minutenbereich nicht in einer Weise, die eine
   Meldung schneller machen muesste; der Wert haelt die Last auf dem
   Datamanager klein (3 bis 4 Anfragen je Lauf neben 12 je Minute der
   Einspeisebremse). Untergrenze 60 s (Cron-Takt), Obergrenze eine Stunde. */
define('FRW_TAKT_VORGABE', 300);
define('FRW_TAKT_MIN', 60);
define('FRW_TAKT_MAX', 3600);
/* Zeitueberschreitung je Anfrage. Gemessen 12.11.2026 nachts: hoechstens
   687 ms (Speicherabfrage am Hybrid), sonst unter 300 ms. */
define('FRW_TIMEOUT_VORGABE', 3);
define('FRW_TIMEOUT_MIN', 1);
define('FRW_TIMEOUT_MAX', 5);
/* Solar API V1, Abschnitt 2.6: "Up to 2 realtime requests are allowed to be
   performed in parallel with keeping a timeout of 4 seconds between two
   consecutive calls." Dieses Plugin stellt nie zwei zugleich und haelt den
   Abstand ein. */
define('FRW_PAUSE_S', 4);
define('FRW_MAX_ANTWORT', 262144);
define('FRW_GERAETE_NEU', 3600);
define('FRW_VOLLVERSAND', 1800);
define('FRW_MARKE_FRIST', 3600);   // Frage 74 (18.11.2026): Hausregel 3600 s statt 900 s
define('FRW_AUSFALL_MELDEN', 3);
define('FRW_MQTT_PRAEFIX_VORGABE', 'froniuswaechter');
define('FRW_STREUUNG_MAX', 100);
define('FRW_ZELLEN_MV_MAX', 1000);

/* ------------------------------------------------------------------
 * Wurzel und Pfade
 * ------------------------------------------------------------------ */
function frw_wurzel()
{
    $lb = getenv('LBHOMEDIR');
    if ($lb !== false && $lb !== '') {
        return rtrim($lb, '/\\');
    }
    $d = __DIR__;
    for ($i = 0; $i < 8; $i++) {
        if (is_dir($d . '/config/plugins') && is_dir($d . '/data/plugins')
            && is_file($d . '/config/system/general.json')) {
            return $d;
        }
        $eltern = dirname($d);
        if ($eltern === $d) {
            break;
        }
        $d = $eltern;
    }
    return '';
}

function frw_paths()
{
    static $p = null;
    if ($p !== null) {
        return $p;
    }
    /* Am Geraet ist LBPPLUGINDIR keine Umgebungsvariable (Regeln/03); der
       Ordner ist die letzte Stufe des eigenen Pfades. */
    $ordner = basename(__DIR__);
    if ($ordner === '' || $ordner === '.' || $ordner === 'html' || $ordner === 'htmlauth'
        || $ordner === 'plugins' || $ordner === 'bin') {
        $ordner = 'froniuswaechter';
    }
    $lb = frw_wurzel();
    $p = array(
        'plugin'  => $ordner,
        'lbhome'  => $lb,
        'config'  => $lb !== '' ? $lb . '/config/plugins/' . $ordner : '',
        'log'     => $lb !== '' ? $lb . '/log/plugins/' . $ordner : '',
        'datadir' => $lb !== '' ? $lb . '/data/plugins/' . $ordner : '',
    );
    $p['cfgdatei'] = $p['config'] !== '' ? $p['config'] . '/froniuswaechter.json' : '';
    $p['sicherung'] = $lb !== '' ? $lb . '/config/plugins/' . $ordner . '.backup.json' : '';
    $p['logdatei'] = $p['log'] !== '' ? $p['log'] . '/froniuswaechter.log' : '';
    return $p;
}

/* ------------------------------------------------------------------
 * Vorgaben. Ab Werk aus: der Dienst, alle Meldungen, alle Schwellen, die
 * Speichermodule als Sendegruppe (Auftrag des Hausherrn, 12.11.2026).
 * ------------------------------------------------------------------ */
function frw_vorgaben()
{
    return array(
        'aktionstoken'     => '',
        'dienst_ein'       => 0,
        'takt_s'           => FRW_TAKT_VORGABE,
        'timeout_s'        => FRW_TIMEOUT_VORGABE,
        'dm1_adresse'      => '',
        'dm2_adresse'      => '',
        'dm3_adresse'      => '',
        'dm4_adresse'      => '',
        'gruppe_wr'        => 1,
        'gruppe_energie'   => 1,
        'gruppe_speicher'  => 0,
        'meldung_stoerung' => 0,
        'meldung_ausfall'  => 0,
        'meldung_speicher' => 0,
        'schwelle_soc_streuung' => 0,
        'schwelle_zellen_mv'    => 0,
        'mqtt_ein'         => 1,
        'mqtt_praefix'     => FRW_MQTT_PRAEFIX_VORGABE,
        'eb_anzeigen'      => 0,
        'ansage_stoerung'  => 0,   // 0.9.7 (E1): Stoerung eines Wechselrichters ansagen
        'ansage_zellen'    => 0,   // 0.9.7 (E1): Zellspannungsschwelle ansagen
        'meldung'          => meld_vorgaben(frw_meld_anlaesse(), frw_meld_haken_vorgabe()),   // 0.9.10: Meldungen an SignalBot, ab Werk aus
        'tts'              => ansage_werk_block(),        // Block des Moduls (Bauart der Linien, Hausentscheidung 01.11.2026)
        'ansage_regeln'    => ansage_regeln_vorgaben(),   // Nachtruhe, Sperre, Tafel, HomePod
        'ansage_token_herkunft' => array(),               // Vermerk des Moduls, nie aus einer Sicherung
        'json_ein'         => 0,   // 0.9.7 (E3): kompakte Abfrage aktion=json
        'schaubild'        => schaubild_vorgaben(),
    );
}

/** Schalter: nur 0 und 1 sind Werte. */
function frw_schalter_schluessel()
{
    return array('dienst_ein', 'gruppe_wr', 'gruppe_energie', 'gruppe_speicher', 'meldung_stoerung',
                 'meldung_ausfall', 'meldung_speicher', 'mqtt_ein', 'eb_anzeigen', 'ansage_stoerung', 'ansage_zellen', 'json_ein');
}

/* ------------------------------------------------------------------
 * Kleine Helfer
 * ------------------------------------------------------------------ */
function frw_e($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

function frw_xml($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

function frw_kurz($s, $n = 80)
{
    $s = (string) $s;
    $s = preg_replace('/[\x00-\x1F\x7F]/', ' ', $s);
    return strlen($s) > $n ? substr($s, 0, $n) . '...' : $s;
}

function frw_sprachdatei()
{
    $p = frw_paths();
    $kand = array();
    if ($p['lbhome'] !== '') {
        $kand[] = $p['lbhome'] . '/templates/plugins/' . $p['plugin'];
    }
    /* 0.9.8 (Nebenbefund Pruefung-FroniusWaechter-0.9.8): installiert liegt diese Datei unter
     * <LB>/webfrontend/html/plugins/<ordner> - vier Ebenen bis <LB>. Bis 0.9.7 waren es drei, der Kandidat zeigte
     * auf <LB>/webfrontend/templates/... und traf nie; ohne LBHOMEDIR und general.json fiel die Suche auf den
     * Archivpfad zurueck. */
    $kand[] = dirname(dirname(dirname(dirname(__DIR__)))) . '/templates/plugins/' . basename(__DIR__);
    $kand[] = dirname(dirname(__DIR__)) . '/templates';
    $t = $kand[count($kand) - 1];
    foreach ($kand as $k) {
        if (is_dir($k . '/lang')) {
            $t = $k;
            break;
        }
    }
    $f = $t . '/lang/language_' . frw_sprache() . '.ini';
    return is_file($f) ? $f : $t . '/lang/language_de.ini';
}

function frw_sprache()
{
    static $l = null;
    if ($l !== null) {
        return $l;
    }
    $s = (string) getenv('LBLANG');   // setzt der Healthcheck
    if ($s === '') {
        $p = frw_paths();
        $g = $p['lbhome'] !== '' ? frw_json_lesen($p['lbhome'] . '/config/system/general.json') : null;
        $s = is_array($g) && isset($g['Base']['Lang']) ? $g['Base']['Lang'] : '';
    }
    $l = $s === 'en' ? 'en' : 'de';
    return $l;
}

function frw_t($schluessel)
{
    static $tab = null;
    if ($tab === null) {
        $tab = @parse_ini_file(frw_sprachdatei(), true);
        if (!is_array($tab)) {
            $tab = array();
        }
    }
    $teil = explode('.', (string) $schluessel, 2);
    if (count($teil) === 2 && isset($tab[$teil[0]][$teil[1]])) {
        return $tab[$teil[0]][$teil[1]];
    }
    return (string) $schluessel;
}

function frw_log($text)
{
    $p = frw_paths();
    if ($p['logdatei'] === '') {
        return;
    }
    if (!is_dir($p['log'])) {
        @mkdir($p['log'], 0775, true);
    }
    $f = $p['logdatei'];
    clearstatcache(true, $f);
    if (is_file($f) && filesize($f) > 262144) {
        $z = @file($f, FILE_IGNORE_NEW_LINES);
        if (is_array($z)) {
            @file_put_contents($f, implode("\n", array_slice($z, -800)) . "\n");
        }
    }
    @file_put_contents($f, date('Y-m-d H:i:s') . ' ' . $text . "\n", FILE_APPEND);
}

/** Die letzten Zeilen einer Datei, rueckwaerts mit fseek (Hausvorlage). */
function frw_log_ende($datei, $anzahl = 300, $block = 8192)
{
    if ($datei === '' || !is_file($datei)) {
        return array();
    }
    $fp = @fopen($datei, 'rb');
    if ($fp === false) {
        return array();
    }
    fseek($fp, 0, SEEK_END);
    $pos = ftell($fp);
    $puffer = '';
    $zeilen = array();
    while ($pos > 0 && count($zeilen) <= $anzahl) {
        $lese = (int) min($block, $pos);
        $pos -= $lese;
        fseek($fp, $pos, SEEK_SET);
        $puffer = fread($fp, $lese) . $puffer;
        $zeilen = explode("\n", $puffer);
    }
    fclose($fp);
    $zeilen = array_values(array_filter(array_map('rtrim', $zeilen), 'strlen'));
    return array_slice(array_reverse($zeilen), 0, $anzahl);
}

/* ------------------------------------------------------------------
 * JSON lesen und unteilbar schreiben (Rechte beim Anlegen, Regeln/03)
 * ------------------------------------------------------------------ */
function frw_json_lesen($f)
{
    if ($f === '' || !is_file($f)) {
        return null;
    }
    $d = json_decode((string) @file_get_contents($f), true);
    return is_array($d) ? $d : null;
}

function frw_json_schreiben($pfad, array $daten)
{
    if ($pfad === '') {
        return false;
    }
    $ordner = dirname($pfad);
    if (!is_dir($ordner) && !@mkdir($ordner, 0775, true) && !is_dir($ordner)) {
        return false;
    }
    $js = json_encode($daten, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($js === false) {
        return false;
    }
    $tmp = $pfad . '.tmp.' . getmypid();
    $umask_alt = umask(0077);
    $fh = @fopen($tmp, 'c');
    umask($umask_alt);
    if ($fh === false) {
        return false;
    }
    @chmod($tmp, 0600);
    $ok = ftruncate($fh, 0) && @fwrite($fh, $js) === strlen($js);
    if (!@fflush($fh)) {
        $ok = false;
    }
    if (!@fclose($fh)) {
        $ok = false;
    }
    if (!$ok || !@rename($tmp, $pfad)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

/* ------------------------------------------------------------------
 * Konfiguration: Inhalt heisst "Objekt mit Aktionstoken-Schluessel"
 * (Regeln/05, nach Inhalt, nicht nach Form).
 * ------------------------------------------------------------------ */
function frw_hat_inhalt($d)
{
    return is_array($d) && array_key_exists('aktionstoken', $d) && is_string($d['aktionstoken']);
}

/** Zustand beim ERSTEN Lesen, vor der Heilung (Regeln/05). */
function frw_config_zustand($neu = null)
{
    static $z = null;
    if ($neu !== null && $z === null) {
        $z = $neu;
    }
    return $z;
}

/** Namen der beim Lesen abgewiesenen Werte (erster Aufruf zaehlt). */
function frw_config_abgewiesen($neu = null)
{
    static $a = null;
    if ($neu !== null && $a === null) {
        $a = $neu;
    }
    return $a === null ? array() : $a;
}

function frw_config_heilen(array $p, $d)
{
    if ($p['cfgdatei'] === '') {
        return $d;
    }
    $da = is_file($p['cfgdatei']);
    $kaputt = $da && $d === null && trim((string) @file_get_contents($p['cfgdatei'])) !== '';
    $z = frw_json_lesen($p['sicherung']);
    if (!frw_hat_inhalt($z) && !$kaputt) {
        return $d;
    }
    if ($kaputt || (is_array($d) && count($d) > 0)) {
        $k = $p['cfgdatei'] . '.kaputt';
        if (@rename($p['cfgdatei'], $k)) {
            @chmod($k, 0600);
        }
    }
    if (!frw_hat_inhalt($z)) {
        frw_log('Konfiguration unlesbar und keine Zweitschrift mit Inhalt - der Stand liegt als '
            . basename($p['cfgdatei']) . '.kaputt, begonnen wird mit den Vorgaben.');
        return null;
    }
    if (!frw_json_schreiben($p['cfgdatei'], $z)) {
        frw_log('Konfiguration ohne Inhalt; die Zweitschrift liess sich nicht zurueckschreiben.');
        return $z;
    }
    frw_log('Konfiguration aus der Zweitschrift wiederhergestellt.');
    return $z;
}

/**
 * Die Konfiguration lesen. $erzeugen = false (Endpunkt, Dienst): liest nur,
 * legt nichts an, heilt nicht; ohne Inhalt null (Regeln/05).
 */
function frw_config($erzeugen = true)
{
    $p = frw_paths();
    $c = frw_vorgaben();
    $d = frw_json_lesen($p['cfgdatei']);
    if (!frw_hat_inhalt($d)) {
        if (!$erzeugen) {
            return null;
        }
        $da = $p['cfgdatei'] !== '' && is_file($p['cfgdatei']);
        $vorher = !$da ? 'fehlt' : ($d === null ? 'kaputt' : (count($d) === 0 ? 'leer' : 'ohne_token'));
        $d = frw_config_heilen($p, $d);
        if (frw_hat_inhalt($d)) {
            $vorher = ($vorher === 'kaputt') ? 'kaputt_zweitschrift' : 'zweitschrift';
        }
        frw_config_zustand($vorher);
    } else {
        frw_config_zustand('ok');
    }
    $je_gesetzt = false;
    $abgewiesen = array();
    if (is_array($d)) {
        foreach ($c as $k => $v) {
            if (array_key_exists($k, $d)) {
                list($ok, $wert) = frw_wert_pruefen($k, $d[$k]);
                if ($ok) {
                    $c[$k] = $wert;
                } elseif ($k === 'aktionstoken' && is_string($d[$k]) && $d[$k] !== '') {
                    /* 0.9.10 (Lade-Beanstandungen, Regeln/05, Entscheidung des Hausherrn 24.11.2026 Punkt 2): ein
                       formwidriges Token gilt bis zur Berichtigung weiter und wird gemeldet (frw_lade_beanstandungen(),
                       nie mit Wert) - nie ersetzt. Bis hier galt dann '' und der Endpunkt wies jede Adresse ab. */
                    $c[$k] = $d[$k];
                } else {
                    $abgewiesen[] = $k;
                }
            }
        }
        $je_gesetzt = array_key_exists('aktionstoken', $d);
    }
    /* Ein unzulaessiger gespeicherter Wert gilt nicht - das wird gesagt
       (Reiter Test, und einmal je Oberflaechenaufruf im Protokoll), nicht
       still zurechtgebogen. */
    frw_config_abgewiesen($abgewiesen);
    if ($abgewiesen && $erzeugen) {
        frw_log('Unzulaessige Werte in der Konfiguration, es gilt die Vorgabe: ' . implode(', ', $abgewiesen));
    }
    /* Selbsterzeugtes Geheimnis: genau einmal, unterschieden per
       array_key_exists() (Regeln/05). */
    if ($erzeugen && !$je_gesetzt) {
        $c['aktionstoken'] = frw_token_erzeugen();
        /* 0.9.10 (Lade-Beanstandungen, Regeln/05 "Vervollstaendigen, Bauform Docker NG"): geschrieben werden die WERTE
           AUS DER DATEI plus das neue Token; frw_config_speichern() ergaenzt die fehlenden Vorgaben. Bis hier die
           normierte Konfiguration $c - jeder abgewiesene Wert stand danach als Vorgabe in der Datei. */
        $frw_tneu = is_array($d) ? $d : array();
        $frw_tneu['aktionstoken'] = $c['aktionstoken'];
        if (frw_config_speichern($frw_tneu)) {
            frw_log('Aktionstoken angelegt (erste Einrichtung).');
        }
    }
    return $c;
}

/* ------------------------------------------------------------------
 * Lade-Beanstandungen (0.9.10; Regeln/05, Sicherungsmodul 1.3.0)
 *
 * Ergaenzt die eigene Meldung abgewiesener Werte (frw_config_abgewiesen(), Reiter Test TEST.F_WERTE) um die
 * einheitliche Form aller Linien: gelber Kasten, eigene Zeile mit Feld, gespeichertem und verwendetem Wert, "Dateiwert
 * behalten" beim Speichern, Knopf "Angezeigte Werte uebernehmen", eine Protokollzeile je Aenderung. Nie
 * zurueckgeschrieben.
 * ------------------------------------------------------------------ */

/** Die rohen Werte von froniuswaechter.json (ohne jede Normierung), null = keine lesbare Datei. Schreibt nichts. */
function frw_lade_roh()
{
    $p = frw_paths();
    clearstatcache(true, $p['cfgdatei']);
    return frw_json_lesen($p['cfgdatei']);
}

/** Die Beschreibung fuer die Lade-Beanstandungen. Geprueft wird wie in frw_config() (frw_wert_pruefen()) - nicht wie beim
 *  Zurueckspielen, das im Block tts jedes Sprechtoken abweist. Geheim: die Sprechtoken (aktionstoken immer).
 *  $maskiert = true fuer den gelben Kasten (gibt die Saetze unmittelbar aus), false fuer Reiter Test und Meldungen (die
 *  Seite maskiert bei der Ausgabe). */
function frw_lade_b($maskiert = true)
{
    $b = frw_sicherung_beschreibung();
    foreach (array_keys($b['schluessel']) as $frw_k) {
        unset($b['schluessel'][$frw_k]['pruefen']);
    }
    unset($b['quer']);
    $b['pruefen'] = function ($k, $w) use ($maskiert) {
        $e = frw_wert_pruefen($k, $w);
        return $e[0] ? '' : ($maskiert ? frw_e($e[2]) : (string) $e[2]);
    };
    $b['geheim'] = array_map(function ($n) {
        return 'tts.' . $n;
    }, ansage_geheim());
    $b['e'] = $maskiert ? 'frw_e' : function ($s) {
        return (string) $s;
    };
    return $b;
}

/** Der verwendete Stand mit dem Sprachblock, wie er im Betrieb gilt (ein ungueltiger als 'aus'). */
function frw_lade_verwendet($cfg = null)
{
    if (!is_array($cfg)) { $cfg = frw_config(false); }
    if (is_array($cfg) && array_key_exists('tts', $cfg)) { $cfg['tts'] = frw_tts($cfg); }
    return $cfg;
}

/** Die Lade-Beanstandungen: rohe Dateiwerte gegen den verwendeten Stand ($cfg, sonst frw_config(false)). */
function frw_lade_beanstandungen($cfg = null, $maskiert = true)
{
    $d = frw_lade_roh();
    $v = frw_lade_verwendet($cfg);
    if (!is_array($d) || !is_array($v)) {
        return array();
    }
    return sicherung_lade_beanstandungen(frw_lade_b($maskiert), $d, $v);
}

/** Vor dem Schreiben: jedes beanstandete Feld, das $c nicht geaendert hat, bekommt seinen Dateiwert zurueck. */
function frw_lade_behalten(array $c)
{
    $d = frw_lade_roh();
    $v = frw_lade_verwendet();
    if (!is_array($d) || !is_array($v)) {
        return $c;
    }
    list($c, ) = sicherung_lade_behalten($c, $d, $v, sicherung_lade_beanstandungen(frw_lade_b(false), $d, $v));
    return $c;
}

/** Dienst (bin/frw_dienst.php, jede Minute): fehlende Einstellungen eintragen, dann die Lade-Beanstandungen einmal
 *  melden. Rueckgabe wie frw_config_vervollstaendigen(). */
function frw_dienst_pflege()
{
    $r = frw_config_vervollstaendigen();
    frw_lade_melden(frw_lade_beanstandungen());     // Kennung D
    return $r;
}

/** Einmal je Aenderung ins Protokoll (nur Namen und Gruende, nie Werte). */
function frw_lade_melden(array $beanst)
{
    $d = frw_paths()['datadir'];
    if ($d === '' || (!is_dir($d) && !@mkdir($d, 0775, true))) {
        return;
    }
    if (sicherung_lade_melden_faellig($beanst, $d . '/lade_beanstandungen.merk')) {
        frw_log(sicherung_lade_protokollzeile($beanst));
    }
}

function frw_config_speichern(array $c, &$zweit = null, $lade_behalten = true)
{
    $p = frw_paths();
    $zweit = false;
    /* 0.9.10 (Lade-Beanstandungen, Regeln/05, Entscheidung des Hausherrn "Dateiwert behalten"): ein beim Laden
       beanstandetes Feld, das der neue Stand nicht geaendert hat, behaelt seinen gespeicherten Wert - jeder Speicherweg
       liest frw_config(), aendert einen Teil und schreibt hier ganz zurueck. Nicht beim Zurueckspielen und nicht beim
       Knopf "Angezeigte Werte uebernehmen" ($lade_behalten = false). */
    if ($lade_behalten) {
        $c = frw_lade_behalten($c);
    }
    $voll = frw_vorgaben();
    foreach ($voll as $k => $v) {
        if (array_key_exists($k, $c)) {
            $voll[$k] = $c[$k];
        }
    }
    if (!frw_json_schreiben($p['cfgdatei'], $voll)) {
        return false;
    }
    if (frw_hat_inhalt($voll)) {
        $zweit = frw_json_schreiben($p['sicherung'], $voll);
        if (!$zweit) {
            frw_log('Die Zweitschrift ' . $p['sicherung'] . ' liess sich nicht schreiben.');
        }
    }
    return true;
}

/**
 * Fehlende Vorgaben EINMAL in die Datei schreiben (Regeln/05,
 * vervollstaendigen statt ergaenzen). Nur mit Wurzel, nicht waehrend eines
 * Updates, nur bei einer Datei mit Inhalt. Rueckgabe: Liste der Namen.
 */
function frw_config_vervollstaendigen()
{
    $p = frw_paths();
    if ($p['lbhome'] === '' || $p['cfgdatei'] === '' || frw_upgrade_laeuft()) {
        return array();
    }
    $d = frw_json_lesen($p['cfgdatei']);
    if (!frw_hat_inhalt($d)) {
        return array();
    }
    $fehlend = array();
    foreach (frw_vorgaben() as $k => $w) {
        if (!array_key_exists($k, $d)) {
            $d[$k] = $w;
            $fehlend[] = $k;
        }
    }
    if (!$fehlend) {
        return array();
    }
    if (frw_config_speichern($d)) {
        frw_log('Konfiguration vervollstaendigt - ' . count($fehlend) . ' fehlende Vorgaben geschrieben: '
            . implode(', ', $fehlend));
    } else {
        frw_log('Konfiguration NICHT vervollstaendigt: Datei nicht schreibbar (' . count($fehlend) . ' Schluessel).');
    }
    return $fehlend;
}

function frw_upgrade_laeuft()
{
    $p = frw_paths();
    if ($p['datadir'] === '') {
        return false;
    }
    $marke = dirname($p['datadir']) . '/' . $p['plugin'] . '.upgrade_laeuft';
    clearstatcache(true, $marke);
    // Frage 74 (18.11.2026): Hausregel - Inhalt Unixzeit, nicht aus der Zukunft, juenger als FRW_MARKE_FRIST.
    // Bis zur Vorfassung: Aenderungszeit mit abs() und 900 s.
    if (!is_file($marke)) {
        return false;
    }
    $t = trim((string) @file_get_contents($marke));
    if (!preg_match('/^[0-9]{1,12}$/', $t)) {
        return false;
    }
    $alter = time() - (int) $t;
    return $alter >= -300 && $alter < FRW_MARKE_FRIST;
}

function frw_token_erzeugen()
{
    try {
        return bin2hex(random_bytes(16));
    } catch (Exception $e) {
        return substr(hash('sha256', uniqid('', true) . microtime(true)), 0, 32);
    }
}

/** Weit gefasst (Regeln/05): was ohne Kodierung in eine Adresse passt, 0-64. */
function frw_token_taugt($t)
{
    return is_string($t) && preg_match('/^[A-Za-z0-9_.\-]{0,64}$/', $t) === 1;
}

/**
 * Adresse eines Datamanagers: Rechnername oder IPv4, wahlweise :Port. Ohne
 * http:// und ohne Pfad. Rueckgabe '' = unzulaessig (abgewiesen, nie
 * zurechtgebogen).
 */
function frw_adresse_pruefen($a)
{
    if (!is_string($a)) {
        return '';
    }
    if ($a === '' || strlen($a) > 255) {
        return '';
    }
    if (preg_match('/^([A-Za-z0-9](?:[A-Za-z0-9-]{0,62}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,62}[A-Za-z0-9])?)*)(?::([0-9]{1,5}))?$/', $a, $m) !== 1) {
        return '';
    }
    if (isset($m[2]) && $m[2] !== '' && ((int) $m[2] < 1 || (int) $m[2] > 65535)) {
        return '';
    }
    if (preg_match('/^[0-9.]+$/', $m[1]) === 1) {
        $teile = explode('.', $m[1]);
        if (count($teile) !== 4) {
            return '';
        }
        foreach ($teile as $t) {
            if ($t === '' || (int) $t > 255 || (strlen($t) > 1 && $t[0] === '0')) {
                return '';
            }
        }
    }
    return $a;
}

/**
 * Ein Wert fuer einen Schluessel: Positivliste je Schluessel, dieselbe fuer
 * Formular, Lesen und Zurueckspielen (Regeln/05). Rueckgabe
 * array(ok, wert, grund).
 */
function frw_wert_pruefen($k, $w)
{
    /* 0.9.7 (E1): die Bloecke der Sprachausgabe. tts und der Vermerk sind Felder des Moduls (es prueft sie beim
       Sprechen und beim Zurueckspielen, Bauart Pumpenwacht 1.0.27); die Regeln prueft ansage_regeln_wert(). */
    if ($k === 'tts' || $k === 'ansage_token_herkunft') {
        return is_array($w) ? array(true, $w, '') : array(false, null, sprintf(frw_t('SICH.WERT_FORM'), $k));
    }
    if ($k === 'meldung') {     // 0.9.10: Block der Meldungen an SignalBot (gemeinsames Modul meldung.php)
        $f = meld_block_pruefen($w, frw_meld_anlaesse());
        return !$f ? array(true, $w, '') : array(false, null, meld_beanstandung_text($f[0], frw_meld_k()));
    }
    if ($k === 'schaubild') {
        $f = schaubild_block_pruefen($w);
        return !$f ? array(true, $w, '') : array(false, null, implode(' ', array_map(function ($x) { return schaubild_t($x, array('t' => 'frw_t')); }, $f)));
    }
    if ($k === 'ansage_regeln') {
        $g = '';
        $r = ansage_regeln_wert($w, $g);
        return $r !== null ? array(true, $r, '')
            : array(false, null, sprintf(frw_t('DURCHSAGE.SICH_WERT'), ansage_kennung_text($g !== '' ? $g : 'M_R_BLOCK', frw_ansage_k())));
    }
    if (is_array($w) || is_object($w) || $w === null) {
        return array(false, null, sprintf(frw_t('SICH.WERT_FORM'), $k));
    }
    if (in_array($k, frw_schalter_schluessel(), true)) {
        if ($w === 0 || $w === 1 || $w === '0' || $w === '1' || $w === true || $w === false) {
            return array(true, ($w === 1 || $w === '1' || $w === true) ? 1 : 0, '');
        }
        return array(false, null, sprintf(frw_t('SICH.WERT_SCHALTER'), $k));
    }
    if ($k === 'aktionstoken') {
        return frw_token_taugt($w) ? array(true, (string) $w, '')
            : array(false, null, sprintf(frw_t('SICH.WERT_TOKEN'), strlen((string) $w)));
    }
    if (preg_match('/^dm[1-4]_adresse$/', $k) === 1) {
        if ($w === '') {
            return array(true, '', '');
        }
        $a = frw_adresse_pruefen($w);
        return $a !== '' ? array(true, $a, '') : array(false, null, sprintf(frw_t('SICH.WERT_ADRESSE'), $k, frw_kurz($w, 40)));
    }
    $grenzen = array(
        'takt_s'                => array(FRW_TAKT_MIN, FRW_TAKT_MAX),
        'timeout_s'             => array(FRW_TIMEOUT_MIN, FRW_TIMEOUT_MAX),
        'schwelle_soc_streuung' => array(0, FRW_STREUUNG_MAX),
        'schwelle_zellen_mv'    => array(0, FRW_ZELLEN_MV_MAX),
    );
    if (isset($grenzen[$k])) {
        $s = is_int($w) ? (string) $w : (is_string($w) ? trim($w) : '');
        if (preg_match('/^[0-9]{1,6}$/', $s) !== 1 || (int) $s < $grenzen[$k][0] || (int) $s > $grenzen[$k][1]) {
            return array(false, null, sprintf(frw_t('SICH.WERT_ZAHL'), $k, frw_kurz((string) $w, 20),
                $grenzen[$k][0], $grenzen[$k][1]));
        }
        return array(true, (int) $s, '');
    }
    if ($k === 'mqtt_praefix') {
        return frw_mqtt_praefix_taugt($w) ? array(true, (string) $w, '')
            : array(false, null, sprintf(frw_t('MQTT.PRAEFIX_UNGUELTIG'), frw_kurz((string) $w, 40)));
    }
    return array(false, null, sprintf(frw_t('SICH.FREMD'), frw_kurz($k, 40)));
}

function frw_mqtt_praefix_taugt($p)
{
    return is_string($p) && preg_match('/^[a-z0-9][a-z0-9_]{0,31}$/', $p) === 1;
}

/** Die eingetragenen Datamanager: Nummer => Adresse (nur gueltige). */
function frw_dm_liste(array $c)
{
    $l = array();
    for ($n = 1; $n <= FRW_DM_MAX; $n++) {
        $a = isset($c['dm' . $n . '_adresse']) ? frw_adresse_pruefen((string) $c['dm' . $n . '_adresse']) : '';
        if ($a !== '') {
            $l[$n] = $a;
        }
    }
    return $l;
}

/* ------------------------------------------------------------------
 * Sichern und Zurueckspielen: das gemeinsame Sicherungsmodul (seit 0.9.3)
 * ------------------------------------------------------------------ */

/**
 * 0.9.3: Die Beschreibung dieser Linie fuer das gemeinsame Sicherungsmodul
 * (Auftrag des Hausherrn 12.11.2026, Welle 1, Gruppe 2b). Bis 0.9.2 stand hier
 * eine eigene Lese- und Bauschleife (Muster WOLF ISM NG 3.0.8). Gemessen
 * 14.11.2026 mit Werkzeuge/sicherung_pruefstand.py an 0.9.2: ein unbekannter
 * Schluessel wies die ganze Datei ab, ein leerer Wert ebenso (statt den
 * bisherigen stehen zu lassen), eine Datei mit fremdem oder ohne Kennzeichen
 * wurde angenommen, und der Knopf "Einstellungen zurueckspielen" wirkte ohne
 * Haken. Seither gelten die Regeln des Moduls wie in den anderen Linien.
 *
 * Das Kennzeichen war bis 0.9.2 "froniuswaechter <Fassung>" - mit
 * Leerzeichen und Fassung keine Namensform, die das Modul annimmt. Seit 0.9.3
 * traegt die Datei den Namen des Repositorys (Regeln/05, Punkt 1); das alte
 * Kennzeichen wird ueber 'kennzeichen_frueher_muster' weiter angenommen. Beide
 * Fassungen davor (0.9.1, 0.9.2) schrieben es und alle Schluessel von
 * frw_vorgaben() (unveraendert seit 0.9.1, gemessen) - deshalb kein
 * Uebersetzer und kein 'fehlt' => 'behalten'.
 *
 * Jeder Wert geht durch frw_wert_pruefen() wie bisher - dieselbe Pruefung wie
 * Formular und Lesefunktion; 'wandeln' je Schluessel nimmt ihre Normalform
 * (Zahl, Schalter 0/1). Die Fassung im Kopf kommt aus der Plugin-Datenbank
 * bzw. der plugin.cfg, nicht aus einer festen Nummer im Code.
 */
function frw_sicherung_beschreibung()
{
    $p = frw_paths();
    $schluessel = array();
    foreach (array_keys(frw_vorgaben()) as $k) {
        $schluessel[$k] = array('wandeln' => function ($w) use ($k) {
            $e = frw_wert_pruefen($k, $w);
            return $e[1];
        });
    }
    /* 0.9.7: json_ein gibt es erst seit 0.9.7; eine aeltere Sicherung kennt es nicht. Der geltende
       Wert bleibt und wird genannt ('fehlt' => 'behalten', Regeln/05) - ohne das wies das Modul jede Sicherung bis
       0.9.6 als unvollstaendig ab (gemessen mit dem Pruefstand, Zeilen "alt" 0.9.1/0.9.2, 21.11.2026). */
    foreach (array('json_ein') as $k) {
        if (isset($schluessel[$k])) {
            $schluessel[$k]['fehlt'] = 'behalten';
        }
    }
    /* 0.9.7 (E1): die Bloecke der Sprachausgabe wie in Pumpenwacht 1.0.27 - die Sprechtoken sind nie in der Datei
       (ansage_sicherung_bereinigen()), der Vermerk ansage_token_herkunft kommt nie aus ihr; aeltere Sicherungen kennen
       keinen der neuen Schluessel ('fehlt' => 'behalten'). */
    $werk = array_keys(ansage_werk_block());
    $tts_knoten = array('ziele' => sicherung_liste(array('art', 'wo', 'laut', 'sprache', 'ein')) + array('fehlt' => 'behalten'));
    foreach (array_diff($werk, ansage_geheim()) as $n) {
        if (!isset($tts_knoten[$n])) {
            $tts_knoten[$n] = array('art' => 'wert', 'fehlt' => 'behalten');
        }
    }
    $rg_knoten = array();
    foreach (array_keys(ansage_regeln_vorgaben()) as $n) {
        $rg_knoten[$n] = array('art' => 'wert', 'fehlt' => 'behalten');
    }
    $schluessel['tts'] = sicherung_block(array_merge($werk, ansage_geheim()), $tts_knoten) + array(
        'fehlt' => 'behalten',
        'sichern' => 'ansage_sicherung_bereinigen',
        'pruefen' => function ($w, $k = '', $neu = null, $roh = null) {
            $tm = ansage_sicherung_mangel($roh);
            if ($tm) {
                return frw_e(sprintf(frw_t('DURCHSAGE.SICH_TOKEN'), implode(', ', $tm)));
            }
            $g = '';
            if (!is_array($w) || ansage_wert_pruefen(ansage_sicherung_bereinigen($w), $g, frw_ansage_modi()) === null) {
                return frw_e(sprintf(frw_t('DURCHSAGE.SICH_WERT'), html_entity_decode(ansage_kennung_text($g, frw_ansage_k()), ENT_QUOTES, 'UTF-8')));
            }
            return '';
        },
        'wandeln' => function ($w) {
            $g = '';
            return ansage_wert_pruefen(ansage_sicherung_bereinigen($w), $g, frw_ansage_modi());
        });
    $schluessel['ansage_regeln'] = sicherung_block(array_keys(ansage_regeln_vorgaben()), $rg_knoten) + array(
        'fehlt' => 'behalten',
        'pruefen' => function ($w) {
            $g = '';
            if (ansage_regeln_wert($w, $g) === null) {
                return frw_e(sprintf(frw_t('DURCHSAGE.SICH_WERT'), html_entity_decode(ansage_kennung_text($g !== '' ? $g : 'M_R_BLOCK', frw_ansage_k()), ENT_QUOTES, 'UTF-8')));
            }
            return '';
        },
        'wandeln' => function ($w) {
            $g = '';
            return ansage_regeln_wert($w, $g);
        });
    foreach (array('ansage_stoerung', 'ansage_zellen', 'ansage_token_herkunft') as $k) {
        $schluessel[$k]['fehlt'] = 'behalten';
    }
    $schluessel['meldung'] = meld_sicherung_knoten(frw_meld_anlaesse(), frw_meld_k());     // 0.9.10
    $schluessel['schaubild'] = schaubild_sicherung_knoten(array('t' => 'frw_t'));
    $schluessel['schaubild']['fehlt'] = 'behalten';
    return array(
        'kennzeichen' => 'LoxBerry-Plugin-FroniusWaechter',
        'kennzeichen_frueher_muster' => '/^froniuswaechter [0-9]+(\.[0-9]+)+\z/',
        'nie_aus_datei' => array('ansage_token_herkunft'),     // 0.9.7 (E1): Vermerk des Sprachmoduls
        /* 0.9.7 (E1): vor dem Speichern der Block der Sprachausgabe in seiner Normalform, die geltenden Sprechtoken
           bleiben - sie stehen nie in einer Sicherung (Bauart pw_sicherung_vorbereiten(), Pumpenwacht 1.0.25). Ohne
           das loeschte das Zurueckspielen der eigenen Sicherung beide Token (Pruefstand, Zeile "unveraendert",
           gemessen 21.11.2026). Behaelt der Block als Ganzes den geltenden Wert, bleibt er, wie er ist. */
        'vorbereiten' => function ($neu, $jetzt, $r) {
            $fb = (is_array($r) && isset($r['fehlt_behalten']) && is_array($r['fehlt_behalten'])) ? $r['fehlt_behalten'] : array();
            if (!in_array('tts', $fb, true) && isset($neu['tts']) && is_array($neu['tts'])) {
                $jt = (is_array($jetzt) && isset($jetzt['tts']) && is_array($jetzt['tts'])) ? $jetzt['tts'] : array();
                list($tv) = ansage_vervollstaendigen($neu['tts'], 'aus');
                $neu['tts'] = ansage_sicherung_tokens_behalten($tv, $jt);
            }
            return $neu;
        },
        'hinweis' => frw_t('SICH.KOPF_HINWEIS'),
        'kopf' => array('_hinweis2' => frw_t('SICH.KOPF_HINWEIS2')),
        'vorgaben' => frw_vorgaben(),
        'schluessel' => $schluessel,
        'pruefen' => function ($k, $w) {
            $e = frw_wert_pruefen($k, $w);
            return $e[0] ? '' : frw_e($e[2]);
        },
        // 0.9.4 (Modul 1.2.9, Bauform vom 15.11.2026): das Modul sieht die geltende Konfiguration ungefiltert -
        // frw_config() liefert nur die Vorgabenschluessel; was die Datei sonst traegt, haengt hier an, damit das
        // Zurueckspielen es beim Namen nennt, statt es still wegfallen zu lassen.
        'jetzt' => function () {
            $c = frw_config(false);
            $w = frw_json_lesen(frw_paths()['cfgdatei']);
            $c = is_array($c) ? $c : frw_vorgaben();
            /* 0.9.10: der Block 'meldung' wie er in der Datei steht - frw_config() setzt einen Block mit fremdem
             * Unterschluessel ganz auf die Vorgabe (gemeldet), das Zurueckspielen soll den Namen aber nennen. */
            if (is_array($w) && isset($w['meldung']) && is_array($w['meldung'])) { $c['meldung'] = $w['meldung']; }
            return $c + (is_array($w) ? $w : array());
        },
        't' => 'frw_t',
        'e' => 'frw_e',
        'home' => $p['lbhome'],
        'ordner' => $p['plugin'],
        'plugin_cfg' => dirname(dirname(__DIR__)) . '/plugin.cfg',
    );
}

/** Die Sicherung als Feld (Kopf mit _plugin, _fassung, _stand und alle Schluessel von frw_vorgaben()). */
function frw_sicherung_bauen(array $c)
{
    return sicherung_bauen(frw_sicherung_beschreibung(), $c);
}

/**
 * Eine Sicherung lesen und pruefen, ohne zu schreiben (Selbsttest). Rueckgabe
 * wie bis 0.9.2: array(neu|null, Beanstandungen, Anzahl); das volle Ergebnis
 * des Moduls steht in $r. Die Beanstandungen sind maskiert (Modul).
 */
function frw_sicherung_lesen($roh, &$r = null, $jetzt = null)
{
    if (!is_array($jetzt)) {
        $jetzt = frw_config(false);
        if (!is_array($jetzt)) {
            $jetzt = frw_vorgaben();
        }
    }
    $b = frw_sicherung_beschreibung();
    $r = sicherung_lesen($b, (string) $roh, $jetzt);
    $mangel = array();
    foreach ($r['beanstandet'] as $x) {
        $mangel[] = $x['text'] !== '' ? $x['text'] : sprintf(sicherung_t('K_WERT', $b), frw_e($x['name']));
    }
    return array($r['ok'] ? $r['neu'] : null, $mangel, (int) $r['anzahl']);
}

/* ------------------------------------------------------------------
 * Formularmerkmal und Wachposten (Hausvorlage)
 * ------------------------------------------------------------------ */
function frw_merkwort()
{
    static $wort = null;
    if ($wort !== null) {
        return $wort;
    }
    $verz = frw_paths()['datadir'];
    if ($verz === '') {
        return '';
    }
    $datei = $verz . '/formmerkwort';
    if (is_readable($datei)) {
        $roh = trim((string) @file_get_contents($datei));
        if (preg_match('/^[0-9a-f]{32,64}$/', $roh) === 1) {
            $wort = $roh;
            return $wort;
        }
    }
    try {
        $neu = bin2hex(random_bytes(24));
    } catch (Exception $e) {
        $neu = substr(hash('sha256', uniqid((string) mt_rand(), true) . microtime(true)), 0, 48);
    }
    if (!is_dir($verz)) {
        @mkdir($verz, 0775, true);
    }
    $tmp = $datei . '.tmp.' . getmypid();
    $umask_alt = umask(0077);
    $ok = @file_put_contents($tmp, $neu) !== false;
    umask($umask_alt);
    if ($ok) {
        @chmod($tmp, 0600);
        if (!@rename($tmp, $datei)) {
            @unlink($tmp);
        }
    }
    $wort = $neu;
    return $wort;
}

function frw_formtoken()
{
    $grund = frw_merkwort();
    return $grund === '' ? '' : hash_hmac('sha256', 'formular-v1', $grund);
}

function frw_fmt()
{
    return '<input data-role="none" type="hidden" name="fmt" value="'
        . htmlspecialchars(frw_formtoken(), ENT_QUOTES, 'UTF-8') . '">';
}

/** '' = durchgelassen, sonst der Grund. Leeres Soll passt nie. */
function frw_wachposten()
{
    if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
        return '';
    }
    $soll = frw_formtoken();
    $ist = (isset($_POST['fmt']) && is_string($_POST['fmt'])) ? $_POST['fmt'] : '';
    if ($ist === '' || $soll === '') {
        return frw_t('WACHE.FEHLT');
    }
    if (!hash_equals($soll, $ist)) {
        frw_log('Ein Formular ohne gueltiges Merkmal wurde abgewiesen.');
        return frw_t('WACHE.FALSCH');
    }
    return '';
}

/* ------------------------------------------------------------------
 * Einmalmeldung nach einem POST (Regeln/04)
 * ------------------------------------------------------------------ */
function frw_einmal_datei()
{
    $p = frw_paths();
    return $p['datadir'] !== '' ? $p['datadir'] . '/einmalmeldung.json' : '';
}

function frw_einmal_schreiben(array $m)
{
    $f = frw_einmal_datei();
    $m['zeit'] = time();
    return $f !== '' && frw_json_schreiben($f, $m);
}

function frw_einmal_lesen()
{
    $f = frw_einmal_datei();
    if ($f === '' || !is_file($f)) {
        return null;
    }
    $d = json_decode((string) @file_get_contents($f), true);
    @unlink($f);
    if (!is_array($d) || !isset($d['zeit']) || abs(time() - (int) $d['zeit']) > 120) {
        return null;
    }
    return $d;
}

/* ------------------------------------------------------------------
 * Abruf der Solar API: HTTP/1.0 GET ueber fsockopen, Zeitgrenze fuer
 * Verbindung UND Lesen, Groessengrenze. Rueckgabe Rumpf oder false;
 * $info: code, ms, grund (verbindung|zeit|http|gross|leer).
 * ------------------------------------------------------------------ */
function frw_abrufen($adresse, $pfad, $timeout, &$info = null)
{
    $info = array('code' => 0, 'ms' => 0, 'grund' => '', 'rumpf' => '');
    $a = frw_adresse_pruefen((string) $adresse);
    if ($a === '') {
        $info['grund'] = 'adresse';
        return false;
    }
    $host = $a;
    $port = 80;
    if (strpos($a, ':') !== false) {
        list($host, $port) = explode(':', $a, 2);
        $port = (int) $port;
    }
    $timeout = max(1, (int) $timeout);
    $beginn = microtime(true);
    /* Eine abgewiesene Verbindung ist ein erwartbarer Ausgang, keine Warnung:
       der Fehlerbehandler wird fuer diesen einen Aufruf ausgetauscht
       (Regeln/03, "Fehlerbehandler austauschen"); der Grund steht in $info. */
    set_error_handler(function () { return true; });
    $fp = fsockopen($host, $port, $eno, $etxt, $timeout);
    restore_error_handler();
    if (!$fp) {
        $info['ms'] = (int) round((microtime(true) - $beginn) * 1000);
        $info['grund'] = ($info['ms'] >= $timeout * 1000 - 50) ? 'zeit' : 'verbindung';
        return false;
    }
    stream_set_timeout($fp, $timeout);
    $anfrage = 'GET ' . $pfad . " HTTP/1.0\r\nHost: " . $host . "\r\nUser-Agent: froniuswaechter" . (frw_fassung() !== '' ? '/' . frw_fassung() : '')
        . "\r\nAccept: application/json\r\nConnection: close\r\n\r\n";
    @fwrite($fp, $anfrage);
    $daten = '';
    $frist = $beginn + $timeout + 0.5;
    while (!feof($fp)) {
        $stueck = fread($fp, 8192);
        if ($stueck === false) {
            break;
        }
        $daten .= $stueck;
        $meta = stream_get_meta_data($fp);
        if (!empty($meta['timed_out']) || microtime(true) > $frist) {
            fclose($fp);
            $info['ms'] = (int) round((microtime(true) - $beginn) * 1000);
            $info['grund'] = 'zeit';
            return false;
        }
        if (strlen($daten) > FRW_MAX_ANTWORT + 4096) {
            fclose($fp);
            $info['ms'] = (int) round((microtime(true) - $beginn) * 1000);
            $info['grund'] = 'gross';
            return false;
        }
    }
    /* PHP 8.4 meldet nach einer Lesezeitueberschreitung feof() = true und
       verlaesst die Schleife ohne timed_out im Schleifenrumpf (Pruefstand F5a,
       12.11.2026: unter 7.4 "zeit", unter 8.4 "leer"). Deshalb hier noch
       einmal gefragt. */
    $meta = stream_get_meta_data($fp);
    fclose($fp);
    $info['ms'] = (int) round((microtime(true) - $beginn) * 1000);
    if (!empty($meta['timed_out']) || ($daten === '' && $info['ms'] >= $timeout * 1000 - 50)) {
        $info['grund'] = 'zeit';
        return false;
    }
    $teile = explode("\r\n\r\n", $daten, 2);
    if (preg_match('#^HTTP/\d\.\d\s+(\d{3})#', $teile[0], $m) === 1) {
        $info['code'] = (int) $m[1];
    }
    $rumpf = isset($teile[1]) ? $teile[1] : '';
    $info['rumpf'] = substr($rumpf, 0, 200);
    if ($info['code'] !== 200) {
        $info['grund'] = $info['code'] === 0 ? 'leer' : 'http';
        return false;
    }
    if (trim($rumpf) === '') {
        $info['grund'] = 'leer';
        return false;
    }
    return $rumpf;
}

/**
 * Antwort der Solar API zerlegen. Rueckgabe Body.Data (Feld) oder null;
 * $grund: '' | kein_json | status:<Code>. Statuscode 0 ist Erfolg
 * (Solar API V1, Abschnitt 2.5.2 "Common Response Header").
 */
function frw_api_daten($roh, &$grund = null)
{
    $grund = '';
    $d = json_decode((string) $roh, true);
    if (!is_array($d) || !isset($d['Body']) || !is_array($d['Body'])) {
        $grund = 'kein_json';
        return null;
    }
    $code = isset($d['Head']['Status']['Code']) ? $d['Head']['Status']['Code'] : null;
    if ($code !== 0) {
        $grund = 'status:' . (is_scalar($code) ? (string) $code : '?');
        return null;
    }
    return (isset($d['Body']['Data']) && is_array($d['Body']['Data'])) ? $d['Body']['Data'] : array();
}

/** Eine Zahl aus einer fremden Antwort: int/float, nie null, nie Text. */
function frw_zahl($v)
{
    if (is_int($v) || is_float($v)) {
        return is_finite((float) $v) ? $v : null;
    }
    return null;
}

/* ------------------------------------------------------------------
 * Bedeutungen der Codes - NUR aus Fronius-Unterlagen, mit Fundstelle.
 * ------------------------------------------------------------------ */

/** StatusCode: Solar API V1 (42,0410,2012), Abschnitt 4.6.5 "Meaning of
 *  numerical status codes". Unbekannt -> null (es wird nicht geraten). */
function frw_status_schluessel($code)
{
    if (!is_int($code)) {
        return null;
    }
    if ($code >= 0 && $code <= 6) {
        return 'STATUS.ANLAUF';
    }
    $t = array(7 => 'STATUS.BETRIEB', 8 => 'STATUS.STANDBY', 9 => 'STATUS.BOOT', 10 => 'STATUS.FEHLER',
               11 => 'STATUS.LEERLAUF', 12 => 'STATUS.BEREIT', 13 => 'STATUS.SCHLAF', 255 => 'STATUS.UNBEKANNT');
    return isset($t[$code]) ? $t[$code] : null;
}

/** ErrorCode (Statuscode am Geraet): nur die beiden Codes, deren Bedeutung
 *  in BEIDEN Fronius-Unterlagen dieser Anlage steht - Fronius Symo / Eco
 *  Bedienungsanleitung, "Class 3 status codes", und Fronius Energy Package
 *  (Symo Hybrid): 306 "Power low", 307 "DC low"; beide "are displayed
 *  routinely" morgens und abends und "do not indicate any kind of fault".
 *  -1 = kein gueltiger Code, 0 = keiner (Solar API V1, 4.6, ErrorCode). */
function frw_fehler_schluessel($code)
{
    if (!is_int($code)) {
        return null;
    }
    $t = array(-1 => 'FEHLERCODE.UNGUELTIG', 0 => 'FEHLERCODE.KEINER', 306 => 'FEHLERCODE.C306',
               307 => 'FEHLERCODE.C307');
    return isset($t[$code]) ? $t[$code] : null;
}

/** Codes, die laut Unterlage keine Stoerung sind. */
function frw_fehler_regulaer($code)
{
    return in_array($code, array(-1, 0, 306, 307), true);
}

/** Stoerung eines Wechselrichters: StatusCode 10 (Error) oder ein
 *  Fehlercode, der laut Unterlage nicht regulaer ist. */
function frw_stoerung($status, $fehler)
{
    if ($status === 10) {
        return 1;
    }
    if (is_int($fehler) && !frw_fehler_regulaer($fehler)) {
        return 1;
    }
    return 0;
}

/** Status_BatteryCell (Solar Battery, Abschnitt "Modules"): ein Byte 0xYX,
 *  Y = aktueller, X = vorheriger Zustand (Solar API V1, 4.9.7, Table 2).
 *  Gelesen wird der Zahlenwert als Byte (53 -> 0x35 -> aktuell 3). Diese
 *  Lesart passt zur einen Messung vom 12.11.2026 (Speicher laedt, Wert 53);
 *  sie ist am Tag beim Entladen gegenzupruefen (Bericht, Messanleitung). */
function frw_zelle_teile($roh)
{
    if (!is_int($roh) || $roh < 0 || $roh > 255) {
        return null;
    }
    return array(($roh >> 4) & 0x0F, $roh & 0x0F);
}

function frw_zelle_schluessel($nibble)
{
    $t = array(1 => 'ZELLE.Z1', 2 => 'ZELLE.Z2', 3 => 'ZELLE.Z3', 4 => 'ZELLE.Z4', 5 => 'ZELLE.Z5',
               6 => 'ZELLE.Z6', 7 => 'ZELLE.Z7', 9 => 'ZELLE.Z9', 10 => 'ZELLE.Z10', 11 => 'ZELLE.Z11',
               12 => 'ZELLE.Z12', 13 => 'ZELLE.Z13', 14 => 'ZELLE.Z14');
    return (is_int($nibble) && isset($t[$nibble])) ? $t[$nibble] : 'ZELLE.RESERVIERT';
}

function frw_text_oder_code($schluessel, $code)
{
    if ($schluessel === null) {
        return sprintf(frw_t('STATUS.NICHT_HINTERLEGT'), is_scalar($code) ? (string) $code : '-');
    }
    return frw_t($schluessel);
}

/* ------------------------------------------------------------------
 * Auswertung der Antworten (rein rechnend, ohne Netz - selbsttestbar)
 * ------------------------------------------------------------------ */

/** GetActiveDeviceInfo -> array('wr' => [ids], 'sp' => [ids], 'zaehler' => n) */
function frw_geraete_aus($daten)
{
    $g = array('wr' => array(), 'sp' => array(), 'zaehler' => 0);
    if (!is_array($daten)) {
        return $g;
    }
    foreach (array('Inverter' => 'wr', 'Storage' => 'sp') as $quelle => $ziel) {
        if (isset($daten[$quelle]) && is_array($daten[$quelle])) {
            foreach (array_keys($daten[$quelle]) as $id) {
                if (preg_match('/^[0-9]{1,3}$/', (string) $id) === 1) {
                    $g[$ziel][] = (int) $id;
                }
            }
        }
    }
    if (isset($daten['Meter']) && is_array($daten['Meter'])) {
        $g['zaehler'] = count($daten['Meter']);
    }
    sort($g['wr']);
    sort($g['sp']);
    return $g;
}

/** GetInverterInfo -> je Id status, fehler, stoerung, pvpower, dt. Keine
 *  Seriennummer, kein Eigenname (CustomName) - beides wird nie gespeichert. */
function frw_wr_aus($daten, array &$fehlt)
{
    $w = array();
    if (!is_array($daten)) {
        return $w;
    }
    foreach ($daten as $id => $e) {
        if (preg_match('/^[0-9]{1,3}$/', (string) $id) !== 1 || !is_array($e)) {
            continue;
        }
        $x = array();
        foreach (array('StatusCode' => 'status', 'ErrorCode' => 'fehler', 'PVPower' => 'pvpower', 'DT' => 'dt') as $q => $z) {
            if (!array_key_exists($q, $e)) {
                $fehlt[] = 'wr' . $id . '.' . $q;
                continue;
            }
            $v = frw_zahl($e[$q]);
            if ($v !== null) {
                $x[$z] = is_float($v) ? (int) round($v) : $v;
            }
        }
        if (isset($x['status']) || isset($x['fehler'])) {
            $x['stoerung'] = frw_stoerung(isset($x['status']) ? $x['status'] : null,
                                          isset($x['fehler']) ? $x['fehler'] : null);
        }
        $w[(int) $id] = $x;
    }
    ksort($w);
    return $w;
}

/** GetInverterRealtimeData Scope=System -> je Id e_tag, e_jahr, e_gesamt
 *  (Wh, CumulationInverterData, Solar API V1 4.1.5). */
function frw_energie_aus($daten, array &$fehlt)
{
    $e = array();
    if (!is_array($daten)) {
        return $e;
    }
    foreach (array('DAY_ENERGY' => 'e_tag', 'YEAR_ENERGY' => 'e_jahr', 'TOTAL_ENERGY' => 'e_gesamt') as $q => $z) {
        if (!isset($daten[$q]['Values']) || !is_array($daten[$q]['Values'])) {
            $fehlt[] = $q;
            continue;
        }
        foreach ($daten[$q]['Values'] as $id => $v) {
            if (preg_match('/^[0-9]{1,3}$/', (string) $id) !== 1) {
                continue;
            }
            $v = frw_zahl($v);
            if ($v !== null) {
                $e[(int) $id][$z] = (int) round($v);
            }
        }
    }
    ksort($e);
    return $e;
}

/** GetStorageRealtimeData Scope=System -> je Speicher Controller-Werte,
 *  Module und abgeleitete Groessen. Seriennummern werden nicht uebernommen. */
function frw_speicher_aus($daten, array &$fehlt)
{
    $s = array();
    if (!is_array($daten)) {
        return $s;
    }
    foreach ($daten as $id => $sp) {
        if (preg_match('/^[0-9]{1,3}$/', (string) $id) !== 1 || !is_array($sp)) {
            continue;
        }
        $x = array('module' => array());
        $ctl = (isset($sp['Controller']) && is_array($sp['Controller'])) ? $sp['Controller'] : null;
        if ($ctl === null) {
            $fehlt[] = 'sp' . $id . '.Controller';
        } else {
            foreach (array('StateOfCharge_Relative' => 'soc', 'Temperature_Cell' => 'temp',
                           'Voltage_DC' => 'u_dc', 'Current_DC' => 'i_dc') as $q => $z) {
                if (!array_key_exists($q, $ctl)) {
                    $fehlt[] = 'sp' . $id . '.Controller.' . $q;
                    continue;
                }
                $v = frw_zahl($ctl[$q]);
                if ($v !== null) {
                    $x[$z] = is_float($v) ? round($v, 3) : $v;     // GEN24: 6.599999904632568 statt 6.6
                }
            }
        }
        $mods = (isset($sp['Modules']) && is_array($sp['Modules'])) ? $sp['Modules'] : array();
        $k = 0;
        foreach ($mods as $m) {
            if (!is_array($m)) {
                continue;
            }
            $k++;
            $mx = array();
            foreach (array('StateOfCharge_Relative' => 'soc', 'CycleCount_BatteryCell' => 'zyklen',
                           'Voltage_DC_Minimum_Cell' => 'u_min', 'Voltage_DC_Maximum_Cell' => 'u_max',
                           'Temperature_Cell' => 'temp', 'Temperature_Cell_Maximum' => 'temp_max',
                           'Status_BatteryCell' => 'zustand_roh', 'Enable' => 'aktiv') as $q => $z) {
                if (!array_key_exists($q, $m)) {
                    $fehlt[] = 'sp' . $id . '.modul' . $k . '.' . $q;
                    continue;
                }
                $v = frw_zahl($m[$q]);
                if ($v !== null) {
                    $mx[$z] = $v;
                }
            }
            if (isset($mx['zustand_roh'])) {
                $tz = frw_zelle_teile(is_float($mx['zustand_roh']) ? (int) $mx['zustand_roh'] : $mx['zustand_roh']);
                if ($tz !== null) {
                    $mx['zustand'] = $tz[0];
                    $mx['zustand_vorher'] = $tz[1];
                }
            }
            $x['module'][$k] = $mx;
        }
        $x = $x + frw_speicher_ableiten($x['module']);
        $s[(int) $id] = $x;
    }
    ksort($s);
    return $s;
}

/** Abgeleitete Groessen - als abgeleitet gekennzeichnet (Feldtabelle). Eine leere Modulliste ist keine Angabe
 *  (GEN24 mit BYD Battery-Box, 31.12.2026): dann fehlt auch 'anzahl', statt 0 zu behaupten. */
function frw_speicher_ableiten(array $module)
{
    $a = $module ? array('anzahl' => count($module)) : array();
    $soc = array();
    $umin = array();
    $umax = array();
    $zyk = array();
    $tmax = array();
    foreach ($module as $m) {
        if (isset($m['soc'])) { $soc[] = $m['soc']; }
        if (isset($m['u_min'])) { $umin[] = $m['u_min']; }
        if (isset($m['u_max'])) { $umax[] = $m['u_max']; }
        if (isset($m['zyklen'])) { $zyk[] = $m['zyklen']; }
        if (isset($m['temp_max'])) { $tmax[] = $m['temp_max']; }
    }
    if ($soc) {
        $a['soc_min'] = min($soc);
        $a['soc_max'] = max($soc);
        $a['soc_streuung'] = max($soc) - min($soc);
    }
    if ($umin && $umax) {
        $a['u_min'] = min($umin);
        $a['u_max'] = max($umax);
        $a['u_diff_mv'] = (int) round((max($umax) - min($umin)) * 1000);
    }
    if ($zyk) {
        $a['zyklen_min'] = min($zyk);
        $a['zyklen_max'] = max($zyk);
        $a['zyklen_abstand'] = max($zyk) - min($zyk);
    }
    if ($tmax) {
        $a['temp_max'] = round(max($tmax), 1);
    }
    return $a;
}

/* ------------------------------------------------------------------
 * Ein Datamanager, eine Anfrage nach der anderen, FRW_PAUSE_S dazwischen.
 * $warte ist austauschbar, damit der Selbsttest nicht schlaeft.
 * ------------------------------------------------------------------ */
function frw_dm_lesen($adresse, array $c, $alt, $jetzt, $holen = null, $warte = null)
{
    if ($holen === null) {
        $holen = 'frw_abrufen';
    }
    if ($warte === null) {
        $warte = function ($s) { sleep($s); };
    }
    $erg = array('zeit' => $jetzt, 'erreichbar' => 0, 'ok' => 0, 'grund' => '', 'ms' => array(),
                 'fehlt' => array(), 'wr' => array(), 'sp' => array(),
                 'geraete' => (is_array($alt) && isset($alt['geraete']) && is_array($alt['geraete'])) ? $alt['geraete'] : null);
    $anfragen = 0;
    $schritt = function ($name, $pfad) use (&$erg, &$anfragen, $adresse, $c, $holen, $warte) {
        if ($anfragen > 0) {
            $warte(FRW_PAUSE_S);
        }
        $anfragen++;
        $info = null;
        $roh = call_user_func_array($holen, array($adresse, $pfad, $c['timeout_s'], &$info));
        $erg['ms'][$name] = is_array($info) && isset($info['ms']) ? (int) $info['ms'] : 0;
        if ($roh === false) {
            $erg['grund'] = $name . ':' . (is_array($info) && isset($info['grund']) ? $info['grund'] : '?');
            return null;
        }
        $erg['erreichbar'] = 1;
        $g = '';
        $d = frw_api_daten($roh, $g);
        if ($d === null) {
            $erg['grund'] = $name . ':' . $g;
        }
        return $d;
    };
    $alter_geraete = (is_array($erg['geraete']) && isset($erg['geraete']['zeit'])) ? $jetzt - (int) $erg['geraete']['zeit'] : PHP_INT_MAX;
    if (!is_array($erg['geraete']) || $alter_geraete >= FRW_GERAETE_NEU || $alter_geraete < 0) {
        $d = $schritt('geraete', '/solar_api/v1/GetActiveDeviceInfo.cgi?DeviceClass=System');
        if ($d === null) {
            $erg['geraete'] = null;
            return $erg;
        }
        $erg['geraete'] = frw_geraete_aus($d) + array('zeit' => $jetzt);
    }
    $fehlt = array();
    $wr = array();
    if (!empty($c['gruppe_wr']) || !empty($c['meldung_stoerung']) || frw_meld_will('stoerung', $c)) {
        $d = $schritt('info', '/solar_api/v1/GetInverterInfo.cgi');
        if ($d === null) {
            return $erg;
        }
        $wr = frw_wr_aus($d, $fehlt);
    }
    if (!empty($c['gruppe_energie'])) {
        $d = $schritt('energie', '/solar_api/v1/GetInverterRealtimeData.cgi?Scope=System');
        if ($d === null) {
            return $erg;
        }
        foreach (frw_energie_aus($d, $fehlt) as $id => $ew) {
            $wr[$id] = (isset($wr[$id]) ? $wr[$id] : array()) + $ew;
        }
    }
    $speicher_noetig = !empty($c['gruppe_speicher']) || (int) $c['schwelle_soc_streuung'] > 0
        || (int) $c['schwelle_zellen_mv'] > 0;
    if ($speicher_noetig && !empty($erg['geraete']['sp'])) {
        $d = $schritt('speicher', '/solar_api/v1/GetStorageRealtimeData.cgi?Scope=System');
        if ($d === null) {
            return $erg;
        }
        $erg['sp'] = frw_speicher_aus($d, $fehlt);
    }
    ksort($wr);
    $erg['wr'] = $wr;
    $erg['fehlt'] = $fehlt;
    $erg['ok'] = 1;
    $erg['grund'] = '';
    return $erg;
}

/* ------------------------------------------------------------------
 * Stand (data/plugins/<ordner>/stand.json) - ohne Seriennummern, ohne
 * Eigennamen, ohne Token.
 * ------------------------------------------------------------------ */
function frw_stand_datei()
{
    $p = frw_paths();
    return $p['datadir'] !== '' ? $p['datadir'] . '/stand.json' : '';
}

function frw_stand_lesen()
{
    $d = json_decode(meld_merker_lesen(frw_stand_datei()), true);
    return is_array($d) ? $d : array();
}

/** Der vorige Stand jedes Datamanagers unter der Nummer, die seine Adresse jetzt hat; eine neue Adresse beginnt ohne. */
function frw_stand_zuordnen(array $s, array $liste)
{
    $dm = array();
    foreach (isset($s['dm']) && is_array($s['dm']) ? $s['dm'] : array() as $d) {
        foreach ($liste as $n => $adr) {
            if (isset($d['adresse_hash']) && $d['adresse_hash'] === md5($adr)) { $dm[$n] = $d; }
        }
    }
    return isset($s['dm']) ? array('dm' => $dm) + $s : $s;
}

/** Woran die Meldungen einen Datamanager wiedererkennen: seine Adresse. Die Nummer wandert, wenn sich die Reihenfolge aendert. */
function frw_dm_kennung($n, array $dm)
{
    return isset($dm['adresse_hash']) ? 'a' . substr((string) $dm['adresse_hash'], 0, 8) : (int) $n;
}

/** Der ganze Stand geht ueber meld_merker_schreiben(): Frist, Zaehler und "schon gemeldet" gehoeren zusammen. */
function frw_stand_schreiben(array $s)
{
    return meld_merker_schreiben(frw_stand_datei(), (string) json_encode($s, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0600);
}

/** Dienst aus oder kein Datamanager eingetragen: still vergessen, was gemeldet war. Haelt es beim Einschalten an, wird es neu gemeldet. */
function frw_stand_still()
{
    meld_merker_schreiben(frw_ansage_zustand_datei(), '');
    $s = $alt = frw_stand_lesen();
    if (!$s) {
        return;
    }
    $s['gemeldet'] = array();
    foreach (isset($s['dm']) && is_array($s['dm']) ? array_keys($s['dm']) : array() as $n) {
        $s['dm'][$n]['ausfall_folge'] = $s['dm'][$n]['ausfall_gemeldet'] = 0;
    }
    if ($s !== $alt) {
        frw_stand_schreiben($s);
    }
}

function frw_jetzt_datei()
{
    $p = frw_paths();
    return $p['datadir'] !== '' ? $p['datadir'] . '/abruf.jetzt' : '';
}

/** Merker "beim naechsten Minutenlauf abrufen" (Endpunkt, mit Token). Der
 *  Endpunkt fragt selbst nie einen Datamanager. */
function frw_jetzt_merken()
{
    $f = frw_jetzt_datei();
    if ($f === '') {
        return false;
    }
    if (!is_dir(dirname($f))) {
        @mkdir(dirname($f), 0775, true);
    }
    return @file_put_contents($f, (string) time()) !== false;
}

/** Sperre fuer JEDEN Abruf eines Datamanagers (Dienst und Messknopf):
 *  nie zwei Anfragen dieses Plugins zugleich. */
function frw_abruf_sperre()
{
    $p = frw_paths();
    if ($p['datadir'] === '') {
        return false;
    }
    if (!is_dir($p['datadir'])) {
        @mkdir($p['datadir'], 0775, true);
    }
    $fh = @fopen(meld_ort($p['datadir'] . '/abruf.lock'), 'c');
    if ($fh === false) {
        return false;
    }
    if (!flock($fh, LOCK_EX | LOCK_NB)) {
        fclose($fh);
        return false;
    }
    return $fh;
}

function frw_sperre_frei($fh)
{
    if (is_resource($fh)) {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

/* ------------------------------------------------------------------
 * Themen und Felder - EINE Liste fuer MQTT, HTTP-Zeile, Namenstabelle,
 * Importvorlage und Selbsttest (Regeln/07).
 * Klasse: zustand (Geraet sagt es -> retained), messwert (nicht retained),
 * dienst (Aussage des Dienstes ueber sich -> nie retained).
 * ------------------------------------------------------------------ */
function frw_feldtabelle()
{
    return array(
        /* schluessel => array(gruppe, klasse, einheit, min, max, http-name, sprachschluessel, abgeleitet) */
        'erreichbar'      => array('dm', 'dienst', '', 0, 1, 'ERREICHBAR', 'THEMA.ERREICHBAR', 0),
        'ausfall_folge'   => array('dm', 'dienst', '', 0, 999999, 'AUSFALL', 'THEMA.AUSFALL', 0),
        'antwort_ms'      => array('dm', 'messwert', 'ms', 0, 60000, 'MS', 'THEMA.ANTWORT_MS', 0),
        'wr.status'       => array('wr', 'zustand', '', -1, 255, 'STATUS', 'THEMA.WR_STATUS', 0),
        'wr.fehler'       => array('wr', 'zustand', '', -1, 65535, 'FEHLER', 'THEMA.WR_FEHLER', 0),
        'wr.stoerung'     => array('wr', 'zustand', '', 0, 1, 'STOERUNG', 'THEMA.WR_STOERUNG', 1),
        'wr.e_tag'        => array('energie', 'messwert', 'Wh', 0, 2147483647, 'E_TAG', 'THEMA.E_TAG', 0),
        'wr.e_jahr'       => array('energie', 'messwert', 'Wh', 0, 2147483647, 'E_JAHR', 'THEMA.E_JAHR', 0),
        'wr.e_gesamt'     => array('energie', 'messwert', 'Wh', 0, 2147483647, 'E_GESAMT', 'THEMA.E_GESAMT', 0),
        'sp.soc'          => array('speicher', 'messwert', '%', 0, 100, 'SOC', 'THEMA.SP_SOC', 0),
        'sp.anzahl'       => array('speicher', 'zustand', '', 0, 64, 'MODULE', 'THEMA.SP_ANZAHL', 0),
        'sp.soc_min'      => array('speicher', 'messwert', '%', 0, 100, 'SOC_MIN', 'THEMA.SP_SOC_MIN', 1),
        'sp.soc_max'      => array('speicher', 'messwert', '%', 0, 100, 'SOC_MAX', 'THEMA.SP_SOC_MAX', 1),
        'sp.soc_streuung' => array('speicher', 'messwert', '%', 0, 100, 'SOC_STREUUNG', 'THEMA.SP_STREUUNG', 1),
        'sp.u_min'        => array('speicher', 'messwert', 'V', 0, 10, 'U_MIN', 'THEMA.SP_U_MIN', 1),
        'sp.u_max'        => array('speicher', 'messwert', 'V', 0, 10, 'U_MAX', 'THEMA.SP_U_MAX', 1),
        'sp.u_diff_mv'    => array('speicher', 'messwert', 'mV', 0, 10000, 'U_DIFF_MV', 'THEMA.SP_U_DIFF', 1),
        'sp.zyklen_min'   => array('speicher', 'messwert', '', 0, 100000, 'ZYK_MIN', 'THEMA.SP_ZYK_MIN', 1),
        'sp.zyklen_max'   => array('speicher', 'messwert', '', 0, 100000, 'ZYK_MAX', 'THEMA.SP_ZYK_MAX', 1),
        'sp.zyklen_abstand' => array('speicher', 'messwert', '', 0, 100000, 'ZYK_ABSTAND', 'THEMA.SP_ZYK_ABSTAND', 1),
        'sp.temp_max'     => array('speicher', 'messwert', '°C', -40, 100, 'TEMP_MAX', 'THEMA.SP_TEMP_MAX', 1),
        'sp.warn_streuung' => array('schwelle_streuung', 'zustand', '', 0, 1, 'WARN_STREUUNG', 'THEMA.SP_WARN_STREUUNG', 1),
        'sp.warn_zellen'  => array('schwelle_zellen', 'zustand', '', 0, 1, 'WARN_ZELLEN', 'THEMA.SP_WARN_ZELLEN', 1),
        'm.soc'           => array('speicher', 'messwert', '%', 0, 100, 'SOC', 'THEMA.M_SOC', 0),
        'm.zyklen'        => array('speicher', 'messwert', '', 0, 100000, 'ZYK', 'THEMA.M_ZYK', 0),
        'm.u_min'         => array('speicher', 'messwert', 'V', 0, 10, 'U_MIN', 'THEMA.M_U_MIN', 0),
        'm.u_max'         => array('speicher', 'messwert', 'V', 0, 10, 'U_MAX', 'THEMA.M_U_MAX', 0),
        'm.temp'          => array('speicher', 'messwert', '°C', -40, 100, 'TEMP', 'THEMA.M_TEMP', 0),
        'm.zustand'       => array('speicher', 'zustand', '', 0, 15, 'ZUSTAND', 'THEMA.M_ZUSTAND', 0),
        'm.zustand_roh'   => array('speicher', 'zustand', '', 0, 255, 'ZUSTAND_ROH', 'THEMA.M_ZUSTAND_ROH', 0),
    );
}

/** Ist eine Gruppe eingeschaltet? */
function frw_gruppe_an($gruppe, array $c)
{
    switch ($gruppe) {
        case 'dm':
            return true;
        case 'wr':
            return !empty($c['gruppe_wr']);
        case 'energie':
            return !empty($c['gruppe_energie']);
        case 'speicher':
            return !empty($c['gruppe_speicher']);
        case 'schwelle_streuung':
            return (int) $c['schwelle_soc_streuung'] > 0;
        case 'schwelle_zellen':
            return (int) $c['schwelle_zellen_mv'] > 0;
    }
    return false;
}

/** Wert als Text fuer Zeile und MQTT: Ganzzahl oder Dezimalpunkt. */
function frw_wert_text($v)
{
    if (is_int($v)) {
        return (string) $v;
    }
    if (is_float($v)) {
        $s = rtrim(rtrim(sprintf('%.3F', $v), '0'), '.');
        return $s === '-0' ? '0' : $s;
    }
    return '';
}

/**
 * Alle Werte eines Datamanagers als Liste:
 * array(array('thema' => 'dm1/wr1/status', 'http' => 'WR1_STATUS', 'feld' => 'wr.status', 'wert' => '7'), ...)
 * Nur Felder eingeschalteter Gruppen, nur vorhandene Werte (null geht nie hinaus).
 * Mit $muster = true: fuer jede Gruppe ein Musterwert '0', auch ohne Messung
 * (fuer Namenstabelle und Vorlage vor dem ersten Abruf).
 */
function frw_werte_dm($n, $dm, array $c, $muster = false)
{
    $tab = frw_feldtabelle();
    $aus = array();
    $setze = function ($feld, $thema, $http, $v, $ort = '') use (&$aus, $tab, $c, $muster) {
        if (!isset($tab[$feld]) || !frw_gruppe_an($tab[$feld][0], $c)) {
            return;
        }
        if ($muster) {
            $v = ($v === null) ? 0 : $v;
        }
        if ($v === null) {
            return;
        }
        $aus[] = array('thema' => $thema, 'http' => $http, 'feld' => $feld, 'wert' => frw_wert_text($v), 'ort' => $ort);
    };
    $p = 'dm' . $n . '/';
    $dm = is_array($dm) ? $dm : array();
    $setze('erreichbar', $p . 'erreichbar', 'ERREICHBAR', isset($dm['erreichbar']) ? (int) $dm['erreichbar'] : null);
    $setze('ausfall_folge', $p . 'ausfall_folge', 'AUSFALL', isset($dm['ausfall_folge']) ? (int) $dm['ausfall_folge'] : null);
    $ms = (isset($dm['ms']) && is_array($dm['ms']) && $dm['ms']) ? max(array_map('intval', $dm['ms'])) : null;
    $setze('antwort_ms', $p . 'antwort_ms', 'MS', $ms);
    $wr = (isset($dm['wr']) && is_array($dm['wr'])) ? $dm['wr'] : array();
    if ($muster && !$wr) {
        $wr = array(1 => array());
    }
    foreach ($wr as $id => $w) {
        foreach (array('status', 'fehler', 'stoerung', 'e_tag', 'e_jahr', 'e_gesamt') as $f) {
            $setze('wr.' . $f, $p . 'wr' . $id . '/' . $f, 'WR' . $id . '_' . $tab['wr.' . $f][5],
                isset($w[$f]) ? $w[$f] : null, 'WR' . $id);
        }
    }
    $sp = (isset($dm['sp']) && is_array($dm['sp'])) ? $dm['sp'] : array();
    if ($muster && !$sp && isset($dm['geraete']['sp']) && $dm['geraete']['sp']) {
        foreach ($dm['geraete']['sp'] as $sid) {
            $sp[$sid] = array('module' => array());
        }
    }
    foreach ($sp as $sid => $s) {
        $sp_p = $p . 'sp' . $sid . '/';
        $sh = 'SP' . $sid . '_';
        foreach (array('soc', 'anzahl', 'soc_min', 'soc_max', 'soc_streuung', 'u_min', 'u_max', 'u_diff_mv',
                       'zyklen_min', 'zyklen_max', 'zyklen_abstand', 'temp_max') as $f) {
            $setze('sp.' . $f, $sp_p . $f, $sh . $tab['sp.' . $f][5], isset($s[$f]) ? $s[$f] : null, 'SP' . $sid);
        }
        if (frw_gruppe_an('schwelle_streuung', $c) && isset($s['soc_streuung'])) {
            $setze('sp.warn_streuung', $sp_p . 'warn_streuung', $sh . 'WARN_STREUUNG',
                $s['soc_streuung'] >= (int) $c['schwelle_soc_streuung'] ? 1 : 0, 'SP' . $sid);
        } elseif ($muster) {
            $setze('sp.warn_streuung', $sp_p . 'warn_streuung', $sh . 'WARN_STREUUNG', 0, 'SP' . $sid);
        }
        if (frw_gruppe_an('schwelle_zellen', $c) && isset($s['u_diff_mv'])) {
            $setze('sp.warn_zellen', $sp_p . 'warn_zellen', $sh . 'WARN_ZELLEN',
                $s['u_diff_mv'] >= (int) $c['schwelle_zellen_mv'] ? 1 : 0, 'SP' . $sid);
        } elseif ($muster) {
            $setze('sp.warn_zellen', $sp_p . 'warn_zellen', $sh . 'WARN_ZELLEN', 0, 'SP' . $sid);
        }
        $mods = (isset($s['module']) && is_array($s['module'])) ? $s['module'] : array();
        foreach ($mods as $k => $m) {
            foreach (array('soc', 'zyklen', 'u_min', 'u_max', 'temp', 'zustand', 'zustand_roh') as $f) {
                $setze('m.' . $f, $sp_p . 'modul' . $k . '/' . $f, $sh . 'M' . $k . '_' . $tab['m.' . $f][5],
                    isset($m[$f]) ? $m[$f] : null, 'SP' . $sid . ' M' . $k);
            }
        }
    }
    return $aus;
}

/** Retain je Feld nach Klasse (Regeln/07, Hausstandard 03./19.09.2026). */
function frw_retain($feld)
{
    $tab = frw_feldtabelle();
    return isset($tab[$feld]) && $tab[$feld][1] === 'zustand';
}

/** Gateway-Name eines Themas (gemessen am Gateway V2, build_vi_name():
 *  '/', ' ', '%' -> '_'). */
function frw_gateway_name($praefix, $thema)
{
    return str_replace(array('/', ' ', '%'), '_', $praefix . '/' . $thema);
}

function frw_mqtt_praefix(array $c)
{
    return (isset($c['mqtt_praefix']) && frw_mqtt_praefix_taugt($c['mqtt_praefix'])) ? $c['mqtt_praefix']
        : FRW_MQTT_PRAEFIX_VORGABE;
}

function frw_mqtt_gateway()
{
    $aus = array('fassung' => 0, 'autostart' => 0, 'udpport' => 11884, 'gefunden' => 0);
    $lb = frw_paths()['lbhome'];
    $g = $lb !== '' ? frw_json_lesen($lb . '/config/system/general.json') : null;
    $m = (is_array($g) && isset($g['Mqtt']) && is_array($g['Mqtt'])) ? $g['Mqtt'] : null;
    if ($m === null) {
        return $aus;
    }
    $aus['gefunden'] = 1;
    $aus['fassung'] = isset($m['Gatewayversion']) && is_numeric($m['Gatewayversion']) ? (int) $m['Gatewayversion'] : 0;
    $aus['autostart'] = gesund_autostart(isset($m['Gatewayautostart']) ? $m['Gatewayautostart'] : null) ? 1 : 0;
    $port = isset($m['Udpinport']) ? (int) $m['Udpinport'] : 0;
    if ($port > 0 && $port <= 65535) {
        $aus['udpport'] = $port;
    }
    return $aus;
}

/**
 * Zeilen an den UDP-Eingang des Gateways: "retain <thema> <wert>" fuer
 * Zustaende, "publish <thema> <wert>" sonst. Beide Befehle kennt das Gateway
 * V2 (gemessen am Geraet 12.11.2026, mqtt_gateway.py, handle_udp_in()) wie
 * V1. 5 ms zwischen zwei Datagrammen (Regeln/07). Gezaehlt wird "gesendet",
 * nicht "angekommen".
 */
function frw_mqtt_senden($praefix, array $zeilen, $port, $sender = null)
{
    if (!$zeilen) {
        return 0;
    }
    if ($sender !== null) {
        return (int) call_user_func($sender, $praefix, $zeilen, $port);
    }
    $fp = @fsockopen('udp://127.0.0.1', (int) $port, $eno, $etxt, 2);
    if (!$fp) {
        return 0;
    }
    $n = 0;
    $i = 0;
    foreach ($zeilen as $z) {
        if (preg_match('/^-?[0-9]+(\.[0-9]+)?$/', $z['wert']) !== 1) {
            continue;
        }
        if ($i++ > 0) {
            usleep(5000);
        }
        $s = ($z['retain'] ? 'retain ' : 'publish ') . $praefix . '/' . $z['thema'] . ' ' . $z['wert'] . "\n";
        if (@fwrite($fp, $s) === strlen($s)) {
            $n++;
        }
    }
    fclose($fp);
    return $n;
}

/* ------------------------------------------------------------------
 * Meldungen (LoxBerry-Benachrichtigung) - ab Werk aus, nur bei Wechsel.
 * ------------------------------------------------------------------ */
function frw_melden($text, $schwere)
{
    $lb = frw_paths()['lbhome'];
    if (!function_exists('notify_ext') && $lb !== '' && is_file($lb . '/libs/phplib/loxberry_log.php')) {
        require_once $lb . '/libs/phplib/loxberry_log.php';
    }
    if (!function_exists('notify_ext')) {
        frw_log('Meldung nicht abgesetzt (notify_ext fehlt): ' . $text);
        return false;
    }
    meld_glocke(array('PACKAGE' => frw_paths()['plugin'], 'NAME' => 'Fronius-Waechter',
                      'MESSAGE' => $text, 'SEVERITY' => (int) $schwere), frw_paths()['datadir']);
    frw_log('Meldung abgesetzt: ' . $text);
    return true;
}

/** 'ausfall_gemeldet' aus dem alten Stand; ein Stand aus 0.9.14 und frueher kennt das Feld nicht. */
function frw_ausfall_war($ad)
{
    if (!is_array($ad) || !empty($ad['ok'])) {
        return 0;
    }
    return isset($ad['ausfall_gemeldet']) ? (int) $ad['ausfall_gemeldet']
        : (isset($ad['ausfall_folge']) && (int) $ad['ausfall_folge'] >= FRW_AUSFALL_MELDEN ? 1 : 0);
}

/**
 * Merker 'ausfall_gemeldet' eines Datamanagers im Stand: 0 nein, 1 gemeldet, 2 verschwiegen (Meldung ausgeschaltet; mit dem
 * Einschalten wird daraus 1).
 * Waehrend des Hochfahrens wird wie im Healthcheck (gesund_b_stumm()) nichts gemeldet, danach nachgeholt. $anlauf: fuer die Probe.
 */
function frw_ausfall_merker($ad, array $dm, array $c, $anlauf = null)
{
    if (!empty($dm['ok'])) {
        return 0;
    }
    $war = frw_ausfall_war($ad);
    if ($war === 0 && ((int) $dm['ausfall_folge'] < FRW_AUSFALL_MELDEN || ($anlauf === null ? meld_anlauf(0, GESUND_HOCHFAHREN) : $anlauf))) {
        return 0;
    }
    return empty($c['meldung_ausfall']) ? 2 : 1;
}

/**
 * Welche Meldungen faellig sind - rein rechnend: vergleicht alten und neuen
 * Stand und liefert array(array(text, schwere), ...). Der erste Lauf
 * (kein alter Stand) meldet nichts. $liste: was jetzt gemeldet ist (Schluessel => 1; 2 = Benachrichtigung aus, aber
 * auf dem Weg der Ansage gemeldet: beim Einschalten keine zweite Meldung und spaeter keine Entwarnung), im Stand unter 'gemeldet';
 * ein Stand aus 0.9.14 und frueher kennt sie nicht, dort zaehlen seine Werte.
 */
function frw_meldungen_ermitteln($alt, $neu, array $c, &$liste = null)
{
    $m = array();
    $liste = array();
    if (!is_array($alt) || !isset($alt['dm']) || !is_array($alt['dm'])) {
        return $m;
    }
    $einer_da = (bool) array_filter($neu['dm'], function ($dm) { return !empty($dm['ok']); });
    foreach ($neu['dm'] as $n => $dm) {
        $ad = isset($alt['dm'][$n]) && is_array($alt['dm'][$n]) ? $alt['dm'][$n] : null;
        if ($ad === null) {
            continue;
        }
        if (!empty($c['meldung_ausfall'])) {
            $war = frw_ausfall_war($ad);
            $ist = isset($dm['ausfall_gemeldet']) ? (int) $dm['ausfall_gemeldet'] : 0;
            if ($war !== 1 && $ist === 1) {
                $m[] = array(sprintf(frw_t('MELDUNG.AUSFALL'), $n, (int) $dm['ausfall_folge']), $einer_da ? 4 : 3);
            } elseif ($war === 1 && !empty($dm['ok'])) {
                $m[] = array(sprintf(frw_t('MELDUNG.WIEDER_DA'), $n), 6);
            }
        }
        $k = frw_dm_kennung($n, $dm);
        $lagen = array();     // Schluessel => array(liegt an|null, lag an, Meldung, Schwere, Entwarnung, eingeschaltet, Anlass der Ansage)
        foreach ($dm['wr'] as $id => $w) {
            $fehler = isset($w['fehler']) ? $w['fehler'] : null;
            $lagen["stoerung:$k:$id"] = array(isset($w['stoerung']) ? (int) $w['stoerung'] === 1 : null, !empty($ad['wr'][$id]['stoerung']),
                sprintf(frw_t('MELDUNG.STOERUNG'), $n, $id, isset($w['status']) ? $w['status'] : '-', $fehler === null ? '-' : $fehler,
                    frw_text_oder_code(frw_fehler_schluessel($fehler), $fehler === null ? '-' : $fehler)), 3,
                sprintf(frw_t('MELDUNG.STOERUNG_WEG'), $n, $id), !empty($c['meldung_stoerung']), 'stoerung');
        }
        foreach (array('soc_streuung' => array('schwelle_soc_streuung', 'STREUUNG', ''), 'u_diff_mv' => array('schwelle_zellen_mv', 'ZELLEN', 'zellen')) as $f => $x) {
            $g = (int) $c[$x[0]];
            foreach ($g > 0 ? $dm['sp'] : array() as $sid => $s) {
                $lagen["$f:$k:$sid"] = array(isset($s[$f]) ? $s[$f] >= $g : null, isset($ad['sp'][$sid][$f]) && $ad['sp'][$sid][$f] >= $g,
                    sprintf(frw_t('MELDUNG.' . $x[1]), $n, isset($s[$f]) ? $s[$f] : 0, $g), 4, '', !empty($c['meldung_speicher']), $x[2]);
            }
        }
        foreach ($lagen as $s => $x) {
            $war = !isset($alt['gemeldet']) ? (int) $x[1] : (isset($alt['gemeldet'][$s]) ? (int) $alt['gemeldet'][$s] : 0);
            $ist = empty($dm['ok']) || $x[0] === null ? $war > 0 : $x[0];
            if (!$x[5]) {
                if ($ist && $x[6] !== '' && frw_meld_will($x[6], $c)) {
                    $liste[$s] = 2;
                }
                continue;
            }
            if ($ist) {
                $liste[$s] = $war ?: 1;
            }
            if ($ist && !$war) {
                $m[] = array($x[2], $x[3]);
            } elseif ($war === 1 && !$ist && $x[4] !== '') {
                $m[] = array($x[4], 6);
            }
        }
    }
    return $m;
}

/* ------------------------------------------------------------------
 * EIN Lauf des Minutentakts (bin/frw_dienst.php)
 * ------------------------------------------------------------------ */
function frw_takt($holen = null, $warte = null, $sender = null, $jetzt = null)
{
    $p = frw_paths();
    if ($p['datadir'] === '' || $p['lbhome'] === '') {
        return array('ende' => 'ohne_wurzel');
    }
    if (frw_upgrade_laeuft()) {
        return array('ende' => 'upgrade');
    }
    $c = frw_config(false);
    if ($c === null) {
        return array('ende' => 'nicht_eingerichtet');
    }
    $liste = frw_dm_liste($c);
    if (empty($c['dienst_ein']) || !$liste) {
        frw_stand_still();
        return array('ende' => empty($c['dienst_ein']) ? 'aus' : 'ohne_adresse');
    }
    if ($jetzt === null) {
        $jetzt = time();
    }
    if (!is_dir($p['datadir'])) {
        @mkdir($p['datadir'], 0775, true);
    }
    $takt_sperre = @fopen(meld_ort($p['datadir'] . '/takt.lock'), 'c');
    if ($takt_sperre === false) {
        return array('ende' => 'sperre_fehlt');
    }
    if (!flock($takt_sperre, LOCK_EX | LOCK_NB)) {
        fclose($takt_sperre);
        return array('ende' => 'besetzt');
    }
    $alt = frw_stand_zuordnen(frw_stand_lesen(), $liste);
    $vorher = isset($alt['ts']) ? (int) $alt['ts'] : 0;
    $jetzt_datei = frw_jetzt_datei();
    $sofort = $jetzt_datei !== '' && is_file($jetzt_datei);
    /* Faellig 5 s vor Ablauf: der Cron startet nicht auf die Sekunde genau
       (Regeln/03, Schranke unter dem Cron-Takt). */
    if (!$sofort && $vorher > 0 && $jetzt >= $vorher && $jetzt - $vorher < (int) $c['takt_s'] - 5) {
        flock($takt_sperre, LOCK_UN);
        fclose($takt_sperre);
        return array('ende' => 'wartet');
    }
    $abruf = frw_abruf_sperre();
    if ($abruf === false) {
        flock($takt_sperre, LOCK_UN);
        fclose($takt_sperre);
        return array('ende' => 'abruf_besetzt');
    }
    if ($sofort) {
        @unlink($jetzt_datei);
    }
    $neu = array('ts' => $jetzt, 'zaehler' => isset($alt['zaehler']) ? ((int) $alt['zaehler'] + 1) % 1000 : 0,
                 'fassung' => frw_fassung(), 'takt_s' => (int) $c['takt_s'], 'dm' => array());
    $alle_ok = true;
    foreach ($liste as $n => $adr) {
        $ad = (isset($alt['dm'][$n]) && is_array($alt['dm'][$n])) ? $alt['dm'][$n] : null;
        $e = frw_dm_lesen($adr, $c, $ad, $jetzt, $holen, $warte);
        $e['adresse_hash'] = md5($adr);
        $folge = ($ad !== null && isset($ad['ausfall_folge'])) ? (int) $ad['ausfall_folge'] : 0;
        /* Nach einer Pause (LoxBerry aus, Aktualisierung, Dienst aus) zaehlt ein noch nicht bestaetigter Ausfall von vorn. */
        if ($folge < FRW_AUSFALL_MELDEN && ($jetzt < $vorher || $jetzt - $vorher > max(600, frw_ok_grenze($c)))) {
            $folge = 0;
        }
        $e['ausfall_folge'] = $e['ok'] ? 0 : $folge + 1;
        $e['ausfall_gemeldet'] = frw_ausfall_merker($ad, $e, $c);
        if (!$e['ok'] && $ad !== null) {
            /* Bei Ausfall bleiben die letzten Werte im Stand, gekennzeichnet
               durch ok=0 und ihre Zeit - gesendet wird nur das Signal. */
            foreach (array('wr', 'sp') as $k) {
                if (isset($ad[$k]) && is_array($ad[$k])) {
                    $e[$k] = $ad[$k];
                }
            }
            $e['werte_zeit'] = isset($ad['werte_zeit']) ? (int) $ad['werte_zeit'] : 0;
        } else {
            $e['werte_zeit'] = $e['ok'] ? $jetzt : 0;
        }
        if (!$e['ok']) {
            $alle_ok = false;
        }
        $neu['dm'][$n] = $e;
    }
    frw_sperre_frei($abruf);
    $neu['ok'] = $alle_ok ? 1 : 0;

    /* MQTT: Lebenszeichen jeden Lauf; Werte bei Aenderung, alle
       FRW_VOLLVERSAND s alle. Bei Ausfall eines Datamanagers nur dessen
       Signal (erreichbar, ausfall_folge), nicht die alten Werte. */
    $gesendet = 0;
    $zeilen = array();
    $letzte = (isset($alt['letzte']) && is_array($alt['letzte'])) ? $alt['letzte'] : array();
    $voll_ts = isset($alt['voll_ts']) ? (int) $alt['voll_ts'] : 0;
    $praefix = frw_mqtt_praefix($c);
    frw_praefix_haus_melden($c);   // 0.9.10: Praefix im gemeinsamen Bereich? melden, nicht anhalten
    $voll = $voll_ts <= 0 || $jetzt - $voll_ts >= FRW_VOLLVERSAND || $jetzt < $voll_ts
        || !isset($alt['praefix']) || $alt['praefix'] !== $praefix;
    if (!empty($c['mqtt_ein'])) {
        $zeilen[] = array('thema' => 'status/ok', 'wert' => (string) $neu['ok'], 'retain' => false);
        $zeilen[] = array('thema' => 'status/ts', 'wert' => (string) $jetzt, 'retain' => false);
        $zeilen[] = array('thema' => 'status/zaehler', 'wert' => (string) $neu['zaehler'], 'retain' => false);
        foreach ($neu['dm'] as $n => $dm) {
            $nur_signal = empty($dm['ok']);
            foreach (frw_werte_dm($n, $dm, $c) as $w) {
                if ($nur_signal && !in_array($w['feld'], array('erreichbar', 'ausfall_folge'), true)) {
                    continue;
                }
                $immer = in_array($w['feld'], array('erreichbar', 'ausfall_folge', 'antwort_ms'), true);
                if ($voll || $immer || !array_key_exists($w['thema'], $letzte) || (string) $letzte[$w['thema']] !== $w['wert']) {
                    $zeilen[] = array('thema' => $w['thema'], 'wert' => $w['wert'], 'retain' => frw_retain($w['feld']));
                }
            }
        }
        $gw = frw_mqtt_gateway();
        $gesendet = frw_mqtt_senden($praefix, $zeilen, $gw['udpport'], $sender);
        foreach ($zeilen as $z) {
            if (strpos($z['thema'], 'status/') !== 0) {
                $letzte[$z['thema']] = $z['wert'];
            }
        }
        if ($gesendet < count($zeilen)) {
            frw_log('MQTT: ' . $gesendet . ' von ' . count($zeilen) . ' Zeilen an den UDP-Eingang '
                . (int) $gw['udpport'] . ' gegeben.');
        }
    }
    $neu['letzte'] = $letzte;
    $neu['voll_ts'] = (!empty($c['mqtt_ein']) && $voll) ? $jetzt : $voll_ts;
    $neu['praefix'] = $praefix;
    $neu['mqtt_zeilen'] = count($zeilen);
    $neu['mqtt_gesendet'] = $gesendet;

    $meld = frw_meldungen_ermitteln($alt, $neu, $c, $neu['gemeldet']);
    if ($sender === null) {
        foreach ($meld as $mm) {
            frw_melden($mm[0], $mm[1]);
        }
    }
    $neu['meldungen'] = count($meld);
    frw_stand_schreiben($neu);
    foreach ($neu['dm'] as $n => $dm) {
        $vorher_folge = isset($alt['dm'][$n]['ausfall_folge']) ? (int) $alt['dm'][$n]['ausfall_folge'] : 0;
        if (!$dm['ok'] && ($dm['ausfall_folge'] === 1 || $dm['ausfall_folge'] % 12 === 0)) {
            frw_log('Datamanager ' . $n . ': kein vollstaendiger Abruf (' . $dm['grund'] . '), '
                . $dm['ausfall_folge'] . ' Lauf/Laeufe in Folge.');
        } elseif ($dm['ok'] && $vorher_folge > 0) {
            frw_log('Datamanager ' . $n . ': antwortet wieder nach ' . $vorher_folge . ' Lauf/Laeufen.');
        }
    }
    /* 0.9.7 (E1): Sprachansagen - nur der Eintritt, gesprochen vom abgekoppelten Sender (im Selbsttest und in der
       Probe mit $sender nur hingelegt). */
    $ansagen = frw_ansage_lauf($neu, $c, $sender === null, $jetzt, isset($alt['gemeldet']) && is_array($alt['gemeldet']) ? $alt['gemeldet'] : array());
    flock($takt_sperre, LOCK_UN);
    fclose($takt_sperre);
    return array('ende' => 'gelaufen', 'stand' => $neu, 'zeilen' => $zeilen, 'meldungen' => $meld, 'ansagen' => $ansagen);
}

/* ------------------------------------------------------------------
 * Zurueckbehaltene Themen leeren (Deinstallation; 0.9.7, fremder Pruefer F8)
 * ------------------------------------------------------------------ */

/** Das Feld der Feldtabelle zu einem Thema ohne Praefix (dm1/wr1/status -> wr.status); '' = keines. */
function frw_thema_feld($thema)
{
    $t = (string) $thema;
    if (preg_match('#^dm[1-9]/(erreichbar|ausfall_folge|antwort_ms)\z#', $t, $m) === 1) {
        return $m[1];
    }
    if (preg_match('#^dm[1-9]/wr[0-9]{1,3}/([a-z_]+)\z#', $t, $m) === 1) {
        return 'wr.' . $m[1];
    }
    if (preg_match('#^dm[1-9]/sp[0-9]{1,3}/modul[0-9]{1,3}/([a-z_]+)\z#', $t, $m) === 1) {
        return 'm.' . $m[1];
    }
    if (preg_match('#^dm[1-9]/sp[0-9]{1,3}/([a-z_]+)\z#', $t, $m) === 1) {
        return 'sp.' . $m[1];
    }
    return '';
}

/** Die Themen, die diese Installation zurueckbehalten gesendet hat: aus dem Gedaechtnis des Stands ('letzte'), nur
 *  Felder der Klasse zustand (frw_retain()). Was nie retained ging, bleibt unberuehrt - eine leere Nachricht darauf
 *  loeschte nichts, kaeme in Loxone aber als leerer Wert an (Bauart Marstek Venus E, marstek_mqtt_leer_themen()). */
function frw_mqtt_leer_themen(array $stand)
{
    $tab = frw_feldtabelle();
    $aus = array();
    $letzte = (isset($stand['letzte']) && is_array($stand['letzte'])) ? $stand['letzte'] : array();
    foreach (array_keys($letzte) as $t) {
        $f = frw_thema_feld($t);
        if ($f !== '' && isset($tab[$f]) && frw_retain($f)) {
            $aus[] = (string) $t;
        }
    }
    sort($aus);
    return $aus;
}

/**
 * Die zurueckbehaltenen Themen leeren - fuer uninstall/uninstall (frw_dienst.php --mqtt-leeren). Ueber den
 * UDP-Eingang des Gateways, "retain <thema> " mit leerer Nutzlast: die Form, die das Gateway als Loeschung liest
 * (Bauart marstek_mqtt_leeren(), Marstek Venus E seit 1.1.16). Drei Runden mit 1 s Abstand, weil der Eingang unter
 * Last Datagramme verwirft (Regeln/07). Nachgelesen wird nicht - dieses Plugin hat keinen Leseweg am Broker; die
 * Ausgabe sagt es. Schreibt kein Protokoll, legt nichts an. $sender (Selbsttest, Probe) bekommt die Zeilen statt des
 * Gateways. Rueckgabe 0 gesendet oder nichts zu tun, 1 Eingang nicht erreichbar, 2 nicht moeglich.
 */
function frw_mqtt_leeren($sender = null, $runden = 3, $pause_us = 1000000)
{
    $stand = frw_stand_lesen();
    $c = frw_config(false);
    $praefix = (isset($stand['praefix']) && frw_mqtt_praefix_taugt($stand['praefix'])) ? $stand['praefix']
        : frw_mqtt_praefix(is_array($c) ? $c : frw_vorgaben());
    if (!$stand) {
        echo '<INFO> MQTT: kein Stand der Abrufe vorhanden - es ist nicht bekannt, welche Themen unter ' . $praefix
            . '/ zurueckbehalten stehen. Von Hand: mosquitto_pub -r -n -t <thema>' . "\n";
        return 2;
    }
    $themen = frw_mqtt_leer_themen($stand);
    if (!$themen) {
        echo '<INFO> MQTT: laut Stand hat dieses Plugin unter ' . $praefix . '/ nichts zurueckbehalten gesendet - nichts zu leeren.' . "\n";
        return 0;
    }
    $zeilen = array();
    foreach ($themen as $t) {
        $zeilen[] = 'retain ' . $praefix . '/' . $t . ' ';
    }
    $gw = frw_mqtt_gateway();
    $datagramme = 0;
    if ($sender !== null) {
        for ($r = 1; $r <= max(1, (int) $runden); $r++) {
            $datagramme += (int) call_user_func($sender, $zeilen);
        }
    } else {
        if (!$gw['gefunden']) {
            echo '<INFO> MQTT: in der general.json steht kein MQTT-Gateway - ' . count($themen) . ' zurueckbehaltene Themen unter '
                . $praefix . '/ wurden nicht geleert.' . "\n";
            return 2;
        }
        $fp = @fsockopen('udp://127.0.0.1', (int) $gw['udpport'], $eno, $etxt, 2);
        if (!$fp) {
            echo '<WARNING> MQTT: der UDP-Eingang des Gateways ist nicht erreichbar (Port ' . (int) $gw['udpport']
                . ') - zurueckbehaltene Themen unter ' . $praefix . '/ wurden nicht geleert.' . "\n";
            return 1;
        }
        for ($r = 1; $r <= max(1, (int) $runden); $r++) {
            if ($r > 1) {
                usleep((int) $pause_us);
            }
            foreach ($zeilen as $i => $z) {
                if ($i > 0) {
                    usleep(5000);
                }
                if (@fwrite($fp, $z) === strlen($z)) {
                    $datagramme++;
                }
            }
        }
        fclose($fp);
    }
    echo '<INFO> MQTT: ' . count($themen) . ' zurueckbehaltene Themen unter ' . $praefix . '/ mit leerer Nutzlast an den '
        . 'UDP-Eingang ' . (int) $gw['udpport'] . ' des Gateways gesendet (' . max(1, (int) $runden) . ' Runden, '
        . $datagramme . ' Datagramme). Nicht nachgelesen: dieses Plugin liest den Broker nicht; was stehen bleibt, '
        . 'laesst sich mit mosquitto_pub -r -n -t <thema> von Hand loeschen.' . "\n";
    return 0;
}

/* ------------------------------------------------------------------
 * Sprachansagen (0.9.7, Erweiterung E1) - gemeinsames Modul sprachausgabe.php
 * ------------------------------------------------------------------
 * Bauart Raumklima 0.11.40 und Pumpenwacht 1.0.27: der Minutenlauf spricht nie selbst. Er merkt je Anlass und Geraet den
 * Zustand (data/plugins/<ordner>/ansage_zustand.json, 0600, ohne Text) und legt nur den EINTRITT in
 * ansage_warte.json; ein abgekoppelter Sender (php -r, eigene Sperre) spricht nach den Regeln des Moduls (Nachtruhe,
 * Sperre je Schluessel, Schalter haus/ansage/ruhe). Jeder Eintritt wird genau einmal angesagt, das Ende nicht; ein
 * unvollstaendiger Abruf ist keine neue Aussage (der Zustand bleibt). Laesst sich der Zustand oder die Warteliste nicht
 * schreiben, versucht es der naechste Lauf. Text und Token stehen nie im Protokoll. Anlaesse ab Werk aus (ansage_stoerung, ansage_zellen).
 */
if (!defined('FRW_ANSAGE_HOECHSTALTER')) {
    define('FRW_ANSAGE_HOECHSTALTER', 600);   // ein aufgestauter Anlass (Update, Hang) wird nicht mehr angesagt
}

/** Erlaubte Ausgabearten: alle des Moduls ausser 'audioserver' (kein Antwortweg), SonoX erst ab Modul 1.1.4. */
function frw_ansage_modi()
{
    $m = array('aus', 'musicserver', 'ms4h', 'custom', 'alexang', 'cc4lox', 'sonos4lox');
    if (defined('ANSAGE_FASSUNG') && version_compare(ANSAGE_FASSUNG, '1.1.4', '>=')) {
        $m[] = 'sonox';
    }
    return $m;
}

/** Bietet die geladene Abschrift die Tabelle der weiteren Ziele an? */
function frw_mit_zielen()
{
    return defined('ANSAGE_FASSUNG') && version_compare(ANSAGE_FASSUNG, '1.2.0', '>=') && function_exists('ansage_ziele_html')
        && function_exists('ansage_ziele_pruefen') && function_exists('ansage_testknoepfe_html');
}

/** Der Kontext des Moduls. */
function frw_ansage_k()
{
    $p = frw_paths();
    return array(
        'werk'     => ansage_werk_modus(),
        'port'     => ansage_webport(($p['lbhome'] !== '' ? $p['lbhome'] : dirname(dirname(__DIR__))) . '/config/system/general.json'),
        'kopf'     => array('User-Agent: LoxBerry Fronius-Waechter'),
        'ordner'   => ($p['datadir'] !== '' && @is_dir($p['datadir'])) ? $p['datadir'] : '',
        't'        => function ($s) { return frw_t($s); },
        'absender' => 'froniuswaechter',
    );
}

/** Der Block tts, vervollstaendigt. */
function frw_tts($c = null)
{
    if ($c === null) {
        $c = frw_config(false);
    }
    list($t) = ansage_unbekannte_verwerfen((is_array($c) && isset($c['tts']) && is_array($c['tts'])) ? $c['tts'] : array());
    return ansage_block_oder_aus($t, frw_ansage_modi());
}

function frw_ansage_an($c = null)
{
    $t = frw_tts($c);
    return is_string($t['mode']) && $t['mode'] !== 'aus' && in_array($t['mode'], frw_ansage_modi(), true);
}

/** Die Regeln: gespeichert und gueltig, sonst die Vorgabe des Moduls (mit Nachtruhe). */
function frw_ansage_regeln($c = null)
{
    if ($c === null) {
        $c = frw_config(false);
    }
    $g = '';
    $r = (is_array($c) && isset($c['ansage_regeln'])) ? ansage_regeln_wert($c['ansage_regeln'], $g) : null;
    return $r === null ? ansage_regeln_vorgaben() : $r;
}

/** Die Felder des Formulars Sprachansagen fuer die Einmalmeldung (X-2); nie die Sprechtoken (ansage_x2_felder()). */
function frw_ansage_x2_felder()
{
    return array_merge(ansage_x2_felder(), ansage_regeln_x2_felder(),
        array('ansage_tafel_ein', 'ansage_tafel_namen', 'ansage_homepod_ein', 'ansage_homepod_geraet', 'ansage_stoerung', 'ansage_zellen'));
}

/**
 * Die Anlaesse eines Laufs, rein rechnend (selbsttestbar). $alt: gemerkter Zustand (Schluessel => 0/1), $stand: der
 * neue Stand, $c: Konfiguration. Rueckgabe array(neuer Zustand, Eintraege fuer ansage_regel_sprechen()). Schluessel
 * stoerung:<dm>:<wr> und zellen:<dm>:<sp>, <dm> nach frw_dm_kennung(); ein Haken aus laesst seine Schluessel fallen (wer ihn einschaltet, hoert
 * einen anhaltenden Zustand einmal), ausser er ist als LoxBerry-Benachrichtigung schon gemeldet.
 * $nachholen(Schluessel, Stand): frw_meld_nachholen(), im Selbsttest ohne.
 */
function frw_ansage_eintraege(array $alt, array $stand, array $c, $nachholen = null)
{
    $neu = array();
    $l = array();
    $schwelle = (int) $c['schwelle_zellen_mv'];
    foreach (isset($stand['dm']) && is_array($stand['dm']) ? $stand['dm'] : array() as $n => $dm) {
        if (!is_array($dm)) {
            continue;
        }
        $k = frw_dm_kennung($n, $dm);
        $lagen = array();     // Schluessel => array(liegt an, Satz) oder null = keine Aussage
        if (frw_meld_will('stoerung', $c) && isset($dm['wr']) && is_array($dm['wr'])) {
            foreach ($dm['wr'] as $id => $w) {
                $lagen['stoerung:' . $k . ':' . (int) $id] = isset($w['stoerung']) ? array((int) $w['stoerung'] === 1, sprintf(frw_t('DURCHSAGE.STOERUNG'),
                    (int) $n, (int) $id, isset($w['status']) ? (string) $w['status'] : '-', isset($w['fehler']) ? (string) $w['fehler'] : '-')) : null;
            }
        }
        if (frw_meld_will('zellen', $c) && $schwelle > 0 && isset($dm['sp']) && is_array($dm['sp'])) {
            foreach ($dm['sp'] as $sid => $sp) {
                $lagen['zellen:' . $k . ':' . (int) $sid] = isset($sp['u_diff_mv']) ? array((int) $sp['u_diff_mv'] >= $schwelle,
                    sprintf(frw_t('DURCHSAGE.ZELLEN'), (int) $n, (int) $sid, (int) $sp['u_diff_mv'], $schwelle)) : null;
            }
        }
        foreach ($lagen as $s => $x) {
            $war = !empty($alt[$s]);
            if (empty($dm['ok']) || $x === null) {
                if (isset($alt[$s])) {
                    $neu[$s] = $war ? 1 : 0;
                }
                continue;
            }
            $neu[$s] = $x[0] ? 1 : 0;
            $weg = $nachholen === null ? '' : call_user_func($nachholen, $s, $x[0] ? ($war ? 1 : 2) : 0);
            if ($x[0] && (!$war || $weg !== '')) {
                $l[] = array('schluessel' => $s, 'text' => $x[1]) + ($weg === '' ? array() : array('weg' => $weg));
            }
        }
    }
    foreach ($nachholen === null ? array() : array_keys(array_diff_key($alt, $neu)) as $s) {
        call_user_func($nachholen, $s, 0);
    }
    foreach (isset($stand['gemeldet']) && is_array($stand['gemeldet']) ? array_keys($stand['gemeldet']) : array() as $s) {
        $s = str_replace('u_diff_mv:', 'zellen:', $s);
        if (preg_match('/^(stoerung|zellen):/', $s, $t) && !frw_meld_will($t[1], $c)) {
            $neu[$s] = 1;
        }
    }
    return array($neu, $l);
}

/** Die Warteliste unter einer Dateisperre aendern: $fn(Liste) -> array(neue Liste, Ergebnis). */
function frw_ansage_warte($fn)
{
    $d = frw_paths()['datadir'];
    if ($d === '') { return null; }
    if (!is_dir($d)) { @mkdir($d, 0775, true); }
    $h = meld_auf($d . '/ansage_warte.json');
    if ($h === null) { return null; }
    $alt = json_decode((string) stream_get_contents($h), true);
    list($neu, $erg) = call_user_func($fn, is_array($alt) ? $alt : array());
    $ok = meld_fuellen($h, $neu);
    fclose($h);
    return $ok || !$neu ? $erg : null;     // der Merker der Stoerung haengt daran
}

/**
 * Anlaesse hinlegen und - mit $starten - den Sender abgekoppelt starten; wartet auf nichts. Die Schale schliesst vor
 * dem exec jede Deskriptor-Nummer ueber 2, sonst erbte der Sender die Sperren des Takts (Bauart Raumklima 0.11.40).
 */
function frw_ansage_legen(array $l, $jetzt = null, $starten = true)
{
    if (!$l) {
        return 'nichts';
    }
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    if (frw_ansage_warte(function ($alt) use ($l, $jetzt) {
        foreach ($l as $e) {
            $alt[] = $e + array('zeit' => $jetzt);
        }
        return array(array_slice($alt, -50), true);
    }) !== true) {
        return 'nicht_gelegt';
    }
    if (!$starten) {
        return 'gelegt';
    }
    $php = (defined('PHP_BINARY') && PHP_BINARY !== '' && is_executable(PHP_BINARY) && stripos(basename(PHP_BINARY), 'php') === 0
        && stripos(basename(PHP_BINARY), 'fpm') === false) ? PHP_BINARY : 'php';
    $befehl = 'for f in /proc/$$/fd/*; do n=${f##*/}; [ "$n" -gt 2 ] 2>/dev/null && eval "exec $n>&-"; done; '
            . 'exec ' . escapeshellarg($php) . ' -r ' . escapeshellarg('chdir(dirname($argv[1])); $_SERVER["SCRIPT_FILENAME"] = $_SERVER["PHP_SELF"] = $argv[1]; require $argv[1]; frw_ansage_senden();')
            . ' -- ' . escapeshellarg(__FILE__);
    $aus = array();
    $rc = 1;
    @exec('bash -c ' . escapeshellarg($befehl) . ' </dev/null >/dev/null 2>&1 &', $aus, $rc);
    return $rc === 0 ? 'gestartet' : 'kein_start';
}

/** Das Sprechtoken aus Alexa-NG und Chromecast4lox uebernehmen (Modul ansage_token_abgleich()). Schreibt nur bei einer
 *  Aenderung, nennt nie das Token. */
function frw_ansage_token_pflegen($c = null)
{
    if ($c === null) {
        $c = frw_config(false);
    }
    if (!is_array($c)) {
        return false;
    }
    list($neu, $her2, $g) = ansage_token_abgleich(frw_tts($c), isset($c['ansage_token_herkunft']) ? $c['ansage_token_herkunft'] : array(), frw_ansage_k());
    if (!$g) {
        return false;
    }
    $c['tts'] = $neu;
    $c['ansage_token_herkunft'] = $her2;
    if (!frw_config_speichern($c)) {
        return false;
    }
    frw_log('Ansage: Sprechtoken uebernommen (' . implode(', ', $g) . ').');
    return true;
}

/** Der Block fuer Testansage und Sender: uebernommene Token aufgeloest, Tafel eingereiht. Nur im Speicher. */
function frw_ansage_vor_ort($c = null)
{
    if ($c === null) {
        $c = frw_config(false);
    }
    $k = frw_ansage_k();
    return ansage_tafel_einreihen(ansage_token_fuer_lauf(frw_tts($c), (is_array($c) && isset($c['ansage_token_herkunft'])) ? $c['ansage_token_herkunft'] : array(), $k),
        frw_ansage_regeln($c), $k, true);
}

/** Die Lage im Reiter Test: Ziele, Nachtruhe, Schalter (fragt den Broker - nur im geoeffneten Reiter). */
function frw_ansage_lage_html($c = null)
{
    if ($c === null) {
        $c = frw_config(false);
    }
    $o = array();
    foreach (ansage_regel_lage(frw_tts($c), frw_ansage_regeln($c), frw_ansage_k(), true) as $z) {
        $o[] = '<div class="sm-hilfe">' . frw_e(html_entity_decode((string) $z[1], ENT_QUOTES, 'UTF-8')) . '</div>';
    }
    return implode("\n", $o) . "\n";
}

/** Merker der Ansagen und Meldungen an SignalBot: Schluessel => 0/1. */
function frw_ansage_zustand_datei()
{
    return frw_paths()['datadir'] . '/ansage_zustand.json';
}

/** Fiel eine Stoerung in die Sperre und haelt sie an: die Wege, auf denen sie jetzt noch einmal zu legen ist (meld_nachholen()). */
function frw_meld_nachholen($s, $stand, $jetzt)
{
    if (!function_exists('meld_nachholen')) { return ''; }
    $d = frw_paths()['datadir'];
    return meld_nachholen($s, $stand, $jetzt, $d, function () use ($d, $s) {
        $c = frw_config(false);
        $a = (string) strtok($s, '|:');
        return array('block' => frw_meld_block($c), 'm' => frw_meld_block($c)['sperre_min'], 'a' => frw_ansage_regeln($c)['sperre_min'], 'ordner' => $d,
            'ansage' => frw_ansage_anlass_sprache($a, $c));
    });
}

/**
 * Die Ansagen eines Laufs (aus frw_takt(), nach dem Schreiben des Stands). Ist die Ausgabe aus oder kein Anlass
 * eingeschaltet, wird nichts gemerkt und ein alter Zustand entfernt; mit dem Einschalten zaehlt dann $gemeldet: was als
 * LoxBerry-Benachrichtigung schon vor diesem Lauf gemeldet war. Rueckgabe: Zahl der hingelegten Anlaesse.
 */
function frw_ansage_lauf(array $stand, array $c, $starten = true, $jetzt = null, array $gemeldet = array())
{
    $p = frw_paths();
    if ($p['datadir'] === '' || !is_dir($p['datadir'])) {
        return 0;
    }
    $datei = frw_ansage_zustand_datei();
    if ((!frw_ansage_an($c) || (empty($c['ansage_stoerung']) && empty($c['ansage_zellen']))) && !frw_meld_aktiv($c)) {     // 0.9.10: auch fuer die Meldung an SignalBot
        meld_merker_schreiben($datei, '');
        return 0;
    }
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    $roh = meld_merker_lesen($datei);
    $alt = json_decode($roh === '' ? str_replace('u_diff_mv:', 'zellen:', (string) json_encode($gemeldet)) : $roh, true);
    $alt = is_array($alt) ? $alt : array();
    foreach ($alt as $s => $x) {     // unter der Nummer: Stand einer frueheren Fassung
        if (preg_match('/^(\w+):(\d{1,2}):(\d+)\z/', $s, $t) && isset($stand['dm'][$t[2]]['adresse_hash'])) {
            unset($alt[$s]);
            $alt[$t[1] . ':' . frw_dm_kennung($t[2], $stand['dm'][$t[2]]) . ':' . $t[3]] = $x;
        }
    }
    list($neu, $l) = frw_ansage_eintraege($alt, $stand, $c, function ($s, $st) use ($jetzt) { return frw_meld_nachholen($s, $st, $jetzt); });
    $js = (string) json_encode($neu);
    if ($js !== $roh && meld_merker_schreiben($datei, $js, 0600) === '') {
        frw_log('Ansage: der Zustand liess sich nicht schreiben (' . basename($datei) . ') - ohne ihn wird nicht angesagt.');
        return 0;
    }
    if ($l && frw_ansage_legen($l, $jetzt, $starten) === 'nicht_gelegt') {
        meld_merker_schreiben($datei, $roh === '' ? '[]' : $roh, 0600);
        return 0;
    }
    return count($l);
}

/**
 * Der Sender: eigene Sperre, nimmt die Warteliste und spricht nach den Regeln des Moduls. "aus" und "kein Ziel"
 * hinterlassen keine Zeile; ein gescheitertes Ziel eine je Aenderung. Rueckgabe: Kurzform fuer Probe und Protokoll.
 */
function frw_ansage_senden($jetzt = null, $noch = 20)
{
    $d = frw_paths()['datadir'];
    if ($d === '') {
        return 'ohne_wurzel';
    }
    if (!is_dir($d)) {
        @mkdir($d, 0775, true);
    }
    $fh = @fopen(meld_ort($d . '/ansage_senden.lock'), 'c');
    if ($fh === false || !flock($fh, LOCK_EX | LOCK_NB)) {
        return 'laeuft';
    }
    $erg = 'nichts';
    $l = frw_ansage_warte(function ($alt) { return array(array(), $alt); });
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    $frisch = array();
    foreach (is_array($l) ? $l : array() as $e) {
        if (is_array($e) && isset($e['zeit']) && $jetzt - (int) $e['zeit'] <= FRW_ANSAGE_HOECHSTALTER) {
            unset($e['zeit']);
            $frisch[] = $e;
        }
    }
    $frisch = meld_ueberholt($frisch);
    if ($frisch) {
        frw_ansage_token_pflegen();
        $c = frw_config(false);
        frw_meld_senden($frisch, $c);     // 0.9.10: dieselben Anlaesse an SignalBot (eigene Haken)
        $frisch = frw_meld_nur_ansage($frisch, $c);     // die Ansage nur mit ihrem eigenen Haken
        $a = ansage_regel_sprechen($frisch, frw_ansage_vor_ort($c), frw_ansage_regeln($c), frw_ansage_k());
        $erg = $a['regel'] !== '' ? $a['regel'] : 'gesprochen';
        if ($a['r'] !== null) {
            $merk = $d . '/ansage_lage.txt';
            $lage = $a['r']['stand'] === 1 ? 'gesprochen' : ansage_kurz($a['r']);
            if ($a['r']['stand'] === 1 || (string) @file_get_contents($merk) !== $lage) {
                frw_log('Ansage: ' . ansage_regel_kurz($a));
            }
            @file_put_contents($merk, $lage);
        } elseif (!in_array($a['regel'], array('AUS', 'KEIN_ZIEL', 'KEIN_TEXT'), true)) {     // KEIN_TEXT: alles war nur fuer SignalBot
            frw_log('Ansage entfaellt: ' . ansage_regel_kurz($a));
        }
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    // was waehrend des Sendens dazukam, traf auf die Sperre
    if ($noch > 0 && frw_ansage_warte(function ($alt) { return array($alt, count($alt)); })) { frw_ansage_senden($jetzt, $noch - 1); }
    return $erg;
}

/* ------------------------------------------------------------------
 * HTTP-Zeile, Suchmuster, Importvorlage
 * ------------------------------------------------------------------ */
function frw_check($feld)
{
    return '\i;' . $feld . '=\i\v';
}

/** Alter der Werte eines Datamanagers in Sekunden, -1 = keine. */
function frw_alter($dm, $jetzt = null)
{
    if ($jetzt === null) {
        $jetzt = time();
    }
    if (!is_array($dm) || empty($dm['werte_zeit'])) {
        return -1;
    }
    $a = $jetzt - (int) $dm['werte_zeit'];
    return $a < 0 ? 0 : $a;
}

/** So alt duerfen die Werte eines Datamanagers sein (Antwortzeile, Healthcheck): drei Takte. */
function frw_ok_grenze(array $c)
{
    return 3 * max(FRW_TAKT_MIN, (int) $c['takt_s']);
}

/**
 * Antwortzeile fuer Datamanager $n aus dem Stand:
 * FRW<n>;OK=..;ALTER=..;ZAEHLER=..;<Felder>
 * Rueckgabe array(http-code, zeile). Vor dem ersten Abruf 503 mit GRUND
 * (Regeln/07); OK=1 nur, wenn der letzte Lauf diesen Datamanager
 * vollstaendig gelesen hat und nicht aelter ist als drei Takte.
 */
function frw_zeile($n, array $stand, array $c, $jetzt = null)
{
    if ($jetzt === null) {
        $jetzt = time();
    }
    $n = (int) $n;
    $kopf = 'FRW' . $n;
    if ($n < 1 || $n > FRW_DM_MAX) {
        return array(400, $kopf . ';OK=0;GRUND=DM_UNBEKANNT');
    }
    if (!isset($stand['dm'][$n]) || !is_array($stand['dm'][$n])) {
        return array(503, $kopf . ';OK=0;GRUND=' . (empty($c['dienst_ein']) ? 'DIENST_AUS' : 'NOCH_KEIN_ABRUF'));
    }
    $dm = $stand['dm'][$n];
    $alter = frw_alter($dm, $jetzt);
    $grenze = frw_ok_grenze($c);
    $ok = !empty($dm['ok']) && $alter >= 0 && $alter <= $grenze;
    $teile = array($kopf, 'OK=' . ($ok ? 1 : 0), 'ALTER=' . $alter,
                   'ZAEHLER=' . (isset($stand['zaehler']) ? (int) $stand['zaehler'] : -1));
    foreach (frw_werte_dm($n, $dm, $c) as $w) {
        $teile[] = $w['http'] . '=' . $w['wert'];
    }
    return array(200, implode(';', $teile));
}

/**
 * 0.9.7 (Erweiterung E3): der Stand kompakt als JSON (Vertrag 1) fuer eine Uebersicht wie das Dashboard - je
 * Datamanager ok, alter, erreichbar, ausfall_folge; je Wechselrichter status, fehler, stoerung (Gruppe wr); je
 * Speicher soc, anzahl, soc_streuung (ueber seine Module), u_diff_mv (Gruppe speicher) und - nur mit Schwelle ueber
 * 0 - warn_streuung, warn_zellen. Was das Geraet nicht geliefert hat, fehlt (nie 0). Keine Adresse, kein Token, keine
 * Seriennummer. ok je Datamanager wie OK= in frw_zeile(); ok oben = alle eingetragenen ok. Rueckgabe array(http,
 * json): 503 ohne jeden Stand (Regeln/07, mit grund), sonst 200.
 */
function frw_json_kurz(array $stand, array $c, $jetzt = null)
{
    if ($jetzt === null) {
        $jetzt = time();
    }
    $aus = array('plugin' => frw_paths()['plugin'], 'vertrag' => 1, 'ts' => isset($stand['ts']) ? (int) $stand['ts'] : 0,
                 'dienst' => empty($c['dienst_ein']) ? 0 : 1, 'ok' => 0, 'dm' => array());
    $dms = (isset($stand['dm']) && is_array($stand['dm'])) ? $stand['dm'] : array();
    if (!$dms) {
        $aus['grund'] = empty($c['dienst_ein']) ? 'DIENST_AUS' : 'NOCH_KEIN_ABRUF';
        return array(503, (string) json_encode($aus, JSON_UNESCAPED_SLASHES));
    }
    $zahl = function ($v) { return (is_int($v) || (is_float($v) && is_finite($v))) ? $v : null; };
    $grenze = frw_ok_grenze($c);
    $alle = true;
    foreach ($dms as $n => $dm) {
        if (!is_array($dm) || preg_match('/^[1-9]$/', (string) $n) !== 1) {
            continue;
        }
        $alter = frw_alter($dm, $jetzt);
        $ok = !empty($dm['ok']) && $alter >= 0 && $alter <= $grenze;
        $alle = $alle && $ok;
        $e = array('ok' => $ok ? 1 : 0, 'alter' => $alter);
        foreach (array('erreichbar', 'ausfall_folge') as $f) {
            if (isset($dm[$f]) && is_int($dm[$f])) {
                $e[$f] = $dm[$f];
            }
        }
        if (frw_gruppe_an('wr', $c) && isset($dm['wr']) && is_array($dm['wr'])) {
            foreach ($dm['wr'] as $id => $w) {
                $x = array();
                foreach (array('status', 'fehler', 'stoerung') as $f) {
                    if (is_array($w) && isset($w[$f]) && is_int($w[$f])) {
                        $x[$f] = $w[$f];
                    }
                }
                if ($x) {
                    $e['wr'][(string) $id] = $x;
                }
            }
        }
        if (frw_gruppe_an('speicher', $c) && isset($dm['sp']) && is_array($dm['sp'])) {
            foreach ($dm['sp'] as $sid => $s) {
                $x = array();
                foreach (array('soc', 'anzahl', 'soc_streuung', 'u_diff_mv') as $f) {
                    if (is_array($s) && isset($s[$f]) && $zahl($s[$f]) !== null) {
                        $x[$f] = $s[$f];
                    }
                }
                if (frw_gruppe_an('schwelle_streuung', $c) && isset($x['soc_streuung'])) {
                    $x['warn_streuung'] = $x['soc_streuung'] >= (int) $c['schwelle_soc_streuung'] ? 1 : 0;
                }
                if (frw_gruppe_an('schwelle_zellen', $c) && isset($x['u_diff_mv'])) {
                    $x['warn_zellen'] = $x['u_diff_mv'] >= (int) $c['schwelle_zellen_mv'] ? 1 : 0;
                }
                if ($x) {
                    $e['sp'][(string) $sid] = $x;
                }
            }
        }
        foreach (array('wr', 'sp') as $f) {
            if (isset($e[$f])) {
                $e[$f] = (object) $e[$f];     // der Speicher eines GEN24 hat die Nummer 0: ohne das wuerde daraus eine Liste
            }
        }
        $aus['dm'][(string) $n] = $e;
    }
    $aus['ok'] = ($alle && $aus['dm']) ? 1 : 0;
    $js = json_encode($aus, JSON_UNESCAPED_SLASHES);
    return $js === false ? array(500, '{"ok":0,"grund":"JSON"}') : array(200, $js);
}

/** Rechnername fuer Adressen: wie der Browser den LoxBerry erreicht. */
function frw_rechner()
{
    $h = (isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST'])) ? $_SERVER['HTTP_HOST'] : '';
    return preg_match('/^[A-Za-z0-9.\-]{1,253}(:[0-9]{1,5})?$/', $h) === 1 ? $h : 'loxberry';
}

function frw_endpunkt_adresse($host, $n, $roh = false)
{
    return 'http://' . $host . '/plugins/' . frw_paths()['plugin'] . '/index.php?aktion=status&dm=' . (int) $n;
}

/** Einheit fuer die Vorlage: "<v> Wh" bzw. mit Nachkommastellen. */
function frw_einheit($feld)
{
    $tab = frw_feldtabelle();
    $e = isset($tab[$feld]) ? $tab[$feld][2] : '';
    $nk = in_array($feld, array('sp.u_min', 'sp.u_max', 'm.u_min', 'm.u_max'), true) ? '<v.3>'
        : (in_array($feld, array('sp.temp_max', 'm.temp'), true) ? '<v.1>' : '<v>');
    return trim($nk . ' ' . $e);
}

/**
 * Importvorlage "Virtueller HTTP-Eingang" fuer Datamanager $n. Bauform nach
 * XML_Vorlagen_0.9.10 (CRLF, Tabulator, Info templateType 2, Unit und
 * HintText je Befehl). Titel fest, Kommentare aus der Sprachdatei
 * (Regeln/07). Menge: aus der letzten Messung; vor der ersten Messung jedes
 * eingeschaltete Feld mit Hinweis im Wurzelkommentar.
 * Rueckgabe array(dateiname, xml).
 */
function frw_vorlage($n, $host, array $c, $stand = null)
{
    if (!is_array($stand)) {
        $stand = frw_stand_lesen();
    }
    $tab = frw_feldtabelle();
    $dm = (isset($stand['dm'][$n]) && is_array($stand['dm'][$n])) ? $stand['dm'][$n] : null;
    $gemessen = is_array($dm) && !empty($dm['werte_zeit']);
    $werte = frw_werte_dm($n, $dm === null ? array() : $dm, $c, !$gemessen);
    $kommentar = sprintf(frw_t('VORLAGE.KOPF'), $n)
        . ($gemessen ? '' : ' ' . frw_t('VORLAGE.KOPF_UNGEMESSEN'));
    $o = '<?xml version="1.0" encoding="utf-8"?>' . "\r\n";
    $o .= '<VirtualInHttp HintText="" Title="' . frw_xml('Fronius-Wächter DM' . $n) . '" Comment="'
        . frw_xml($kommentar) . '" Address="' . frw_xml(frw_endpunkt_adresse($host, $n)) . '" PollingTime="'
        . (int) max(60, (int) $c['takt_s']) . '">' . "\r\n";
    $o .= "\t" . '<Info templateType="2" minVersion="17010727"/>' . "\r\n";
    $befehle = array(
        array('OK', 'VORLAGE.OK', 0, 1, '<v>', ''),
        array('ALTER', 'VORLAGE.ALTER', -1, 2147483647, '<v> s', ''),
        array('ZAEHLER', 'VORLAGE.ZAEHLER', -1, 999, '<v>', ''),
    );
    foreach ($werte as $w) {
        $f = $tab[$w['feld']];
        $befehle[] = array($w['http'], $f[6], $f[3], $f[4], frw_einheit($w['feld']), $w['ort']);
    }
    foreach ($befehle as $b) {
        /* Der Kommentar wird in Config zum Anzeigenamen (Regeln/07): kurz, mit
           Vorsatz FRW<n> und Ort (WR1, SP1 M3), damit zwei Datamanager und
           acht Module unterscheidbar bleiben. */
        $o .= "\t" . '<VirtualInHttpCmd Title="' . frw_xml('FRW' . $n . ' ' . $b[0]) . '" Comment="'
            . frw_xml('FRW' . $n . ($b[5] !== '' ? ' ' . $b[5] : '') . ': ' . frw_t($b[1])) . '" Check="' . frw_xml(frw_check($b[0])) . '" Signed="'
            . ($b[2] < 0 ? 'true' : 'false') . '" Analog="true" SourceValLow="0" DestValLow="0" SourceValHigh="1"'
            . ' DestValHigh="1" DefVal="0" MinVal="' . (int) $b[2] . '" MaxVal="' . (int) $b[3] . '" Unit="'
            . frw_xml($b[4]) . '" HintText=""/>' . "\r\n";
    }
    $o .= '</VirtualInHttp>' . "\r\n";
    return array('VI_Fronius_Waechter_DM' . $n . '.xml', $o);
}

/* ------------------------------------------------------------------
 * Verzahnung mit der Einspeisebremse - NUR lesend, ab Werk aus.
 * Gelesen werden genau die Schluessel ein und takt der Konfiguration und
 * zeit/zaehler/ein ihres Stands; kein Zugangsdatum, kein Token.
 * ------------------------------------------------------------------ */
function frw_eb_zustand($jetzt = null)
{
    if ($jetzt === null) {
        $jetzt = time();
    }
    $lb = frw_paths()['lbhome'];
    $aus = array('da' => 0, 'ein' => null, 'takt' => null, 'alter' => null);
    if ($lb === '') {
        return $aus;
    }
    $cf = frw_json_lesen($lb . '/config/plugins/einspeisebremse/einspeisebremse.json');
    $st = frw_json_lesen($lb . '/data/plugins/einspeisebremse/stand.json');
    if ($cf === null && $st === null) {
        return $aus;
    }
    $aus['da'] = 1;
    if (is_array($cf)) {
        $aus['ein'] = isset($cf['ein']) && is_int($cf['ein']) ? $cf['ein'] : null;
        $aus['takt'] = isset($cf['takt']) && is_numeric($cf['takt']) ? (int) $cf['takt'] : null;
    }
    if (is_array($st) && isset($st['zeit']) && is_int($st['zeit'])) {
        $aus['alter'] = max(0, $jetzt - $st['zeit']);
    }
    return $aus;
}

/* ------------------------------------------------------------------
 * Pruefzeilen des Reiters Test. Jede liefert array(lage, text);
 * lage ok | fehl | hinweis ("nicht feststellbar" zaehlt nie als bestanden).
 * ------------------------------------------------------------------ */

/** Positivliste, Leiste und Bereiche in der eigenen Datei gegeneinander. */
function frw_pruef_reiter($datei)
{
    $s = is_file($datei) ? (string) @file_get_contents($datei) : '';
    if ($s === '') {
        return array('hinweis', frw_t('TEST.DATEI_FEHLT'));
    }
    $liste = array();
    if (preg_match('/\$frw_reiter = array\(([^)]*)\);/', $s, $m) === 1) {
        preg_match_all("/'(tab-[a-z]+)'/", $m[1], $x);
        $liste = $x[1];
    }
    preg_match_all('/data-ziel="(tab-[a-z]+)"/', $s, $y);
    /* [^\n]*? statt [^>]*: zwischen den beiden Namen steht ein ?> (Regeln/04,
       Suchmuster und PHP-Endmarke). */
    preg_match_all('/class="sm-seite<\?= \$frw_tab === \'(tab-[a-z]+)\'[^\n]*?id="(tab-[a-z]+)"/', $s, $z);
    $bereiche = $z[2];
    if (!$liste || !$y[1] || !$bereiche) {
        return array('fehl', sprintf(frw_t('TEST.REITER_LEER'), count($liste), count($y[1]), count($bereiche)));
    }
    $gleich = $liste === $y[1] && $liste === $bereiche && $z[1] === $z[2];
    return array($gleich ? 'ok' : 'fehl', sprintf(frw_t($gleich ? 'TEST.REITER_OK' : 'TEST.REITER_FALSCH'),
        count($liste), implode(', ', $liste), implode(', ', $y[1]), implode(', ', $bereiche)));
}

/** Setzt der Server sm-active an Leiste UND Bereichen? */
function frw_pruef_smactive($datei)
{
    $s = is_file($datei) ? (string) @file_get_contents($datei) : '';
    preg_match_all('/data-ziel="tab-([a-z]+)"/', $s, $y);
    $anzahl = count($y[1]);
    $leiste = preg_match_all('/class="sm-tab<\?=[^>]*sm-active/', $s);
    $bereiche = preg_match_all('/class="sm-seite<\?=[^>]*sm-active/', $s);
    if ($anzahl > 0 && $leiste >= $anzahl && $bereiche >= $anzahl) {
        return array('ok', sprintf(frw_t('TEST.SMACTIVE_OK'), $anzahl));
    }
    return array('fehl', sprintf(frw_t('TEST.SMACTIVE_FEHL'), $leiste, $bereiche, $anzahl));
}

/** Tragen alle Formulare das Merkmal? */
function frw_pruef_formulare($datei)
{
    $s = is_file($datei) ? (string) @file_get_contents($datei) : '';
    $gesamt = 0;
    $ohne = 0;
    if (preg_match_all('/<form\s/', $s, $y, PREG_OFFSET_CAPTURE)) {
        foreach ($y[0] as $f) {
            $gesamt++;
            $ende = strpos($s, '</form>', $f[1]);
            $blk = substr($s, $f[1], ($ende === false ? 400 : $ende - $f[1]));
            if (strpos($blk, 'frw_fmt()') === false) {
                $ohne++;
            }
        }
    }
    if ($gesamt === 0) {
        return array('fehl', frw_t('TEST.FORM_LEER'));
    }
    if ($ohne > 0) {
        return array('fehl', sprintf(frw_t('TEST.FORM_FEHL'), $ohne, $gesamt));
    }
    return array('ok', sprintf(frw_t('TEST.FORM_OK'), $gesamt));
}

/** Ist jedes Suchmuster einer Zeile eindeutig? Gemessen an einer Zeile mit
 *  allen Feldern (Musterstand, zwei Speicher, zwei Module). */
function frw_pruef_suchmuster()
{
    $c = frw_vorgaben();
    $c['gruppe_speicher'] = 1;
    $c['schwelle_soc_streuung'] = 10;
    $c['schwelle_zellen_mv'] = 50;
    $dm = array('erreichbar' => 1, 'ausfall_folge' => 0, 'ms' => array('info' => 1), 'ok' => 1, 'werte_zeit' => 1,
                'wr' => array(1 => array('status' => 7, 'fehler' => 0, 'stoerung' => 0, 'e_tag' => 1, 'e_jahr' => 2, 'e_gesamt' => 3),
                              2 => array('status' => 7, 'fehler' => 0, 'stoerung' => 0, 'e_tag' => 1, 'e_jahr' => 2, 'e_gesamt' => 3)),
                'sp' => array(1 => array('soc' => 1, 'anzahl' => 2, 'soc_min' => 1, 'soc_max' => 2, 'soc_streuung' => 1,
                    'u_min' => 3.1, 'u_max' => 3.2, 'u_diff_mv' => 100, 'zyklen_min' => 1, 'zyklen_max' => 2,
                    'zyklen_abstand' => 1, 'temp_max' => 20.0,
                    'module' => array(1 => array('soc' => 1, 'zyklen' => 1, 'u_min' => 3.1, 'u_max' => 3.2, 'temp' => 20.0, 'zustand' => 3, 'zustand_roh' => 53),
                                      11 => array('soc' => 1, 'zyklen' => 1, 'u_min' => 3.1, 'u_max' => 3.2, 'temp' => 20.0, 'zustand' => 3, 'zustand_roh' => 53)))));
    list(, $zeile) = frw_zeile(1, array('dm' => array(1 => $dm), 'zaehler' => 1), $c, 1);
    $namen = array('OK', 'ALTER', 'ZAEHLER');
    foreach (frw_werte_dm(1, $dm, $c) as $w) {
        $namen[] = $w['http'];
    }
    $doppelt = array();
    foreach ($namen as $nm) {
        $such = ';' . $nm . '=';
        $erst = strpos($zeile, $such);
        $soll = strpos($zeile, ';' . $nm . '=');
        if ($erst === false || substr_count($zeile, $such) !== 1 || $erst !== $soll) {
            $doppelt[] = $nm;
        }
    }
    if (count($namen) < 10) {
        return array('fehl', frw_t('TEST.SUCH_LEER'));
    }
    return $doppelt ? array('fehl', sprintf(frw_t('TEST.SUCH_FEHL'), implode(', ', $doppelt)))
        : array('ok', sprintf(frw_t('TEST.SUCH_OK'), count($namen)));
}

/** Sind die Vorlagen wohlgeformt (simplexml), CRLF und mit Tabulator? */
function frw_pruef_vorlagen(array $c, array $stand)
{
    if (!function_exists('simplexml_load_string')) {
        return array('hinweis', frw_t('TEST.XML_OHNE'));
    }
    $liste = frw_dm_liste($c);
    if (!$liste) {
        $liste = array(1 => '');
    }
    $n_ok = 0;
    $befehle = 0;
    foreach (array_keys($liste) as $n) {
        list(, $xml) = frw_vorlage($n, 'loxberry', $c, $stand);
        $alt = libxml_use_internal_errors(true);
        $x = simplexml_load_string($xml);
        libxml_use_internal_errors($alt);
        $crlf = substr_count($xml, "\r\n") === substr_count($xml, "\n");
        if ($x === false || !$crlf || strpos($xml, "\n\t<VirtualInHttpCmd") === false) {
            return array('fehl', sprintf(frw_t('TEST.XML_FEHL'), $n));
        }
        $befehle += count($x->VirtualInHttpCmd);
        $n_ok++;
    }
    return array('ok', sprintf(frw_t('TEST.XML_OK'), $n_ok, $befehle));
}

/** Antwortet der eigene Endpunkt? Echter Aufruf ueber 127.0.0.1. */
function frw_pruef_endpunkt($token)
{
    $p = frw_paths();
    if ($p['lbhome'] === '') {
        return array('hinweis', frw_t('TEST.EP_OHNE'));
    }
    $port = 80;
    $g = frw_json_lesen($p['lbhome'] . '/config/system/general.json');
    if (is_array($g) && isset($g['Webserver']['Port']) && (int) $g['Webserver']['Port'] > 0) {
        $port = (int) $g['Webserver']['Port'];
    }
    $pfad = '/plugins/' . rawurlencode($p['plugin']) . '/index.php?selftest=1'
        . ((is_string($token) && $token !== '') ? '&token=' . rawurlencode($token) : '');
    $info = null;
    $r = frw_abrufen('127.0.0.1:' . $port, $pfad, 3, $info);
    if ($r !== false) {
        return strpos($r, 'SELFTEST;OK=1') === 0 ? array('ok', frw_t('TEST.EP_OK'))
            : array('fehl', sprintf(frw_t('TEST.EP_FALSCH'), 200, frw_kurz($r, 60)));
    }
    if ($info['code'] > 0) {
        return array('fehl', sprintf(frw_t('TEST.EP_FALSCH'), $info['code'], frw_kurz($info['rumpf'], 60)));
    }
    return array('hinweis', sprintf(frw_t('TEST.EP_KEINE'), $info['grund']));
}

/** Steht der Cron-Eintrag als Datei (an allen Cron-Orten gesucht)? */
function frw_pruef_cron()
{
    $p = frw_paths();
    if ($p['lbhome'] === '') {
        return array('hinweis', frw_t('TEST.CRON_OHNE'));
    }
    $orte = array('cron.01min', 'cron.03min', 'cron.05min', 'cron.10min', 'cron.15min', 'cron.30min', 'cron.hourly');
    $gefunden = array();
    foreach ($orte as $o) {
        $f = $p['lbhome'] . '/system/cron/' . $o . '/' . $p['plugin'];
        if (is_file($f)) {
            $gefunden[] = $o;
        } elseif (is_dir($f)) {
            return array('fehl', sprintf(frw_t('TEST.CRON_VERZ'), $o));
        }
    }
    if ($gefunden === array('cron.01min')) {
        return array('ok', frw_t('TEST.CRON_OK'));
    }
    return array('fehl', sprintf(frw_t('TEST.CRON_FEHL'), $gefunden ? implode(', ', $gefunden) : '-'));
}

/** Konfiguration vollstaendig? Zwei Zahlen, im Fehlerfall die Namen. */
function frw_pruef_konfiguration()
{
    $p = frw_paths();
    $d = frw_json_lesen($p['cfgdatei']);
    $soll = array_keys(frw_vorgaben());
    if (!is_array($d)) {
        return array('fehl', frw_t('TEST.KONF_FEHLT'));
    }
    $fehlt = array();
    foreach ($soll as $k) {
        if (!array_key_exists($k, $d)) {
            $fehlt[] = $k;
        }
    }
    return $fehlt ? array('fehl', sprintf(frw_t('TEST.KONF_TEIL'), count($soll) - count($fehlt), count($soll), implode(', ', $fehlt)))
        : array('ok', sprintf(frw_t('TEST.KONF_OK'), count($soll), count($soll)));
}

/** Zustand der Konfiguration beim ersten Lesen (vor der Heilung). */
function frw_pruef_heil()
{
    $z = frw_config_zustand();
    $map = array('ok' => 'ok', 'fehlt' => 'hinweis', 'leer' => 'hinweis', 'ohne_token' => 'fehl',
                 'zweitschrift' => 'fehl', 'kaputt_zweitschrift' => 'fehl', 'kaputt' => 'fehl');
    $lage = ($z !== null && isset($map[$z])) ? $map[$z] : 'hinweis';
    return array($lage, frw_t('TEST.HEIL_' . strtoupper($z === null ? 'unbekannt' : $z)));
}

/** Eine Messung der Antwortzeit je Datamanager (Messknopf im Reiter Test):
 *  dieselbe Sperre wie der Dienst, eine Anfrage je Datamanager
 *  (GetInverterInfo), Abstand FRW_PAUSE_S zwischen zwei Datamanagern ist
 *  nicht noetig, wird aber nicht unterschritten, wenn zweimal derselbe
 *  eingetragen ist. */
function frw_antwortzeit_messen(array $c)
{
    $sperre = frw_abruf_sperre();
    if ($sperre === false) {
        return array('besetzt' => 1, 'dm' => array());
    }
    $aus = array('besetzt' => 0, 'dm' => array(), 'zeit' => time());
    $gesehen = array();
    foreach (frw_dm_liste($c) as $n => $adr) {
        if (isset($gesehen[$adr])) {
            sleep(FRW_PAUSE_S);
        }
        $gesehen[$adr] = 1;
        $info = null;
        $roh = frw_abrufen($adr, '/solar_api/v1/GetInverterInfo.cgi', $c['timeout_s'], $info);
        $g = '';
        $ok = $roh !== false && frw_api_daten($roh, $g) !== null;
        $aus['dm'][$n] = array('ok' => $ok ? 1 : 0, 'ms' => (int) $info['ms'], 'code' => (int) $info['code'],
                               'grund' => $ok ? '' : ($roh === false ? $info['grund'] : $g));
    }
    frw_sperre_frei($sperre);
    return $aus;
}

/* ------------------------------------------------------------------
 * Rechenkern-Selbsttest mit nachgebildeten Antworten. Aufbau, Schluessel
 * und Codes folgen den Antworten zweier Datamanager vom 12.11.2026; alle
 * Messwerte (Energien, Leistungen, Spannungen, Stroeme, Temperaturen,
 * Ladestaende, Kapazitaeten, Zyklen, Zeitstempel) sind seit 0.9.2 erfundene,
 * runde Werte. Seriennummern, Kennungen und Eigennamen stehen als x.
 * ------------------------------------------------------------------ */
function frw_probe_antworten()
{
    $kopf = '"Head":{"RequestArguments":{},"Status":{"Code":0,"Reason":"","UserMessage":""},"Timestamp":"2026-01-01T12:00:00+01:00"}';
    $modul = function ($soc, $zyk, $umin, $umax, $t) {
        return '{"Capacity_Maximum":1000,"Current_DC":1.0,"CycleCount_BatteryCell":' . $zyk . ',"DesignedCapacity":1000,'
            . '"Details":{"Manufacturer":"Sony","Model":"unknown","Serial":"xxxxxxxxxx"},"Enable":1,"StateOfCharge_Relative":' . $soc . ','
            . '"Status_BatteryCell":53,"Temperature_Cell":' . $t . ',"Temperature_Cell_Maximum":' . ($t + 1) . ','
            . '"Temperature_Cell_Minimum":' . ($t - 1) . ',"TimeStamp":1767265200,"Voltage_DC":50.0,'
            . '"Voltage_DC_Maximum_Cell":' . $umax . ',"Voltage_DC_Minimum_Cell":' . $umin . '}';
    };
    $mods = array($modul(20, 1900, 3.25, 3.3, 20), $modul(10, 1900, 3.2, 3.3, 20), $modul(20, 1900, 3.25, 3.3, 20),
                  $modul(30, 1900, 3.25, 3.3, 20), $modul(20, 2000, 3.25, 3.3, 20), $modul(20, 1900, 3.25, 3.3, 20),
                  $modul(30, 1600, 3.25, 3.3, 20), $modul(40, 1500, 3.25, 3.35, 20));
    return array(
        'hybrid' => array(
            'GetActiveDeviceInfo' => '{"Body":{"Data":{"Inverter":{"1":{"DT":99}},"Meter":{"0":{"DT":-1,"Serial":"xxxxxxxx"}},"Ohmpilot":{},"SensorCard":{},"Storage":{"1":{"DT":-1,"Serial":"unknown"}},"StringControl":{}}},' . $kopf . '}',
            'GetInverterInfo' => '{"Body":{"Data":{"1":{"CustomName":"xxxx","DT":99,"ErrorCode":0,"PVPower":4000,"Show":1,"StatusCode":7,"UniqueID":"xxxxxx"}}},' . $kopf . '}',
            'GetInverterRealtimeData' => '{"Body":{"Data":{"DAY_ENERGY":{"Unit":"Wh","Values":{"1":1000}},"PAC":{"Unit":"W","Values":{"1":0}},"TOTAL_ENERGY":{"Unit":"Wh","Values":{"1":50000000}},"YEAR_ENERGY":{"Unit":"Wh","Values":{"1":6000000}}}},' . $kopf . '}',
            'GetStorageRealtimeData' => '{"Body":{"Data":{"1":{"Controller":{"Capacity_Maximum":8000,"Current_DC":1.0,"DesignedCapacity":8000,"Details":{"Manufacturer":"Fronius","Model":"Fronius Solar Battery","Serial":"unknown"},"Enable":1,"StateOfCharge_Relative":20,"Temperature_Cell":20.0,"TimeStamp":1767265200,"Voltage_DC":400.0,"Voltage_DC_Maximum_Cell":3.35,"Voltage_DC_Minimum_Cell":3.2},"Modules":[' . implode(',', $mods) . ']}}},' . $kopf . '}',
        ),
        'symo' => array(
            'GetActiveDeviceInfo' => '{"Body":{"Data":{"Inverter":{"2":{"DT":123,"Serial":"xxxxxxxx"}},"Meter":{},"Ohmpilot":{},"SensorCard":{},"Storage":{},"StringControl":{}}},' . $kopf . '}',
            'GetInverterInfo' => '{"Body":{"Data":{"2":{"CustomName":"xxxx","DT":123,"ErrorCode":307,"PVPower":6000,"Show":1,"StatusCode":3,"UniqueID":"xxxxxxx"}}},' . $kopf . '}',
            'GetInverterRealtimeData' => '{"Body":{"Data":{"DAY_ENERGY":{"Unit":"Wh","Values":{"2":0}},"PAC":{"Unit":"W","Values":{"2":0}},"TOTAL_ENERGY":{"Unit":"Wh","Values":{"2":20000000}},"YEAR_ENERGY":{"Unit":"Wh","Values":{"2":7000000}}}},' . $kopf . '}',
            'GetStorageRealtimeData' => '{"Body":{"Data":{}},"Head":{"RequestArguments":{},"Status":{"Code":255,"Reason":"GetStorageRealtimeData request is not supported by this device.","UserMessage":""},"Timestamp":"2026-01-01T12:00:00+01:00"}}',
        ),
        /* Bauform gemessen am 31.12.2026 an einem GEN24 mit BYD Battery-Box Premium HV; Zahlen veraendert. */
        'gen24' => array(
            'GetActiveDeviceInfo' => '{"Body":{"Data":{"Inverter":{"1":{"DT":1,"Serial":"xxxxxxxx"}},"Meter":{"0":{"DT":-1,"Serial":"xxxxxxxx"}},"Ohmpilot":{},"Storage":{"0":{"DT":-1,"Serial":"xxxxxxxx"}}}},' . $kopf . '}',
            'GetInverterInfo' => '{"Body":{"Data":{"1":{"CustomName":"xxxx","DT":1,"ErrorCode":0,"InverterState":"Running","PVPower":10000,"Show":1,"StatusCode":7,"UniqueID":"xxxxxx"}}},' . $kopf . '}',
            'GetInverterRealtimeData' => '{"Body":{"Data":{"DAY_ENERGY":{"Unit":"Wh","Values":{"1":null}},"PAC":{"Unit":"W","Values":{"1":1000.5}},"TOTAL_ENERGY":{"Unit":"Wh","Values":{"1":30000000.25}},"YEAR_ENERGY":{"Unit":"Wh","Values":{"1":null}}}},' . $kopf . '}',
            'GetStorageRealtimeData' => '{"Body":{"Data":{"0":{"Controller":{"Capacity_Maximum":10240.0,"Current_DC":0.0,"DesignedCapacity":10240.0,"Details":{"Manufacturer":"BYD","Model":"BYD Battery-Box Premium HV","Serial":"xxxxxxxx"},"Enable":1,"StateOfCharge_Relative":6.599999904632568,"Status_BatteryCell":3.0,"Temperature_Cell":24.5,"TimeStamp":1767265200,"Voltage_DC":400.70001220703125},"Modules":[]}}},' . $kopf . '}',
        ),
    );
}

/** Ein nachgebildeter Abruf: $art ist 'hybrid', 'symo' oder 'gen24'. */
function frw_probe_holer($art, array &$protokoll)
{
    $antw = frw_probe_antworten();
    return function ($adresse, $pfad, $timeout, &$info) use ($art, $antw, &$protokoll) {
        $protokoll[] = $pfad;
        $info = array('code' => 200, 'ms' => 10, 'grund' => '', 'rumpf' => '');
        foreach ($antw[$art] as $name => $roh) {
            if (strpos($pfad, '/' . $name . '.') !== false) {
                return $roh;
            }
        }
        $info['code'] = 404;
        $info['grund'] = 'http';
        return false;
    };
}

/**
 * Selbsttest des Rechenkerns: rechnet die nachgebildeten Antworten durch,
 * ohne Netz, ohne Schreiben. Rueckgabe array(zeilen, faelle, fehlschlaege).
 */
function frw_selbsttest()
{
    $zeilen = array();
    $faelle = 0;
    $fehl = 0;
    $pruef = function ($ok, $text) use (&$zeilen, &$faelle, &$fehl) {
        $faelle++;
        if (!$ok) {
            $fehl++;
        }
        $zeilen[] = ($ok ? '[OK]   ' : '[FEHL] ') . $text;
    };
    $c = frw_vorgaben();
    $c['gruppe_speicher'] = 1;
    $schlaf = 0;
    $warte = function ($s) use (&$schlaf) { $schlaf += $s; };

    $prot = array();
    $e = frw_dm_lesen('192.0.2.31', $c, null, 1000, frw_probe_holer('hybrid', $prot), $warte);
    $pruef($e['ok'] === 1, 'Hybrid: Abruf vollstaendig');
    $pruef(count($prot) === 4, 'Hybrid: vier Anfragen (Geraete, Info, Energie, Speicher), gezaehlt ' . count($prot));
    /* Die Untergrenze 4 s steht hier als Zahl aus der Unterlage (Solar API V1,
       2.6), nicht aus der Konstante: gegen die Konstante gerechnet bliebe die
       Zeile bei FRW_PAUSE_S = 0 gruen (Eichung E1, 12.11.2026). */
    $pruef(FRW_PAUSE_S >= 4 && $schlaf === 3 * FRW_PAUSE_S, 'Hybrid: drei Pausen zu mindestens 4 s zwischen vier Anfragen, gezaehlt ' . $schlaf . ' s');
    $pruef(isset($e['wr'][1]['status']) && $e['wr'][1]['status'] === 7 && $e['wr'][1]['stoerung'] === 0, 'Hybrid: Status 7, keine Stoerung');
    $pruef(isset($e['wr'][1]['e_jahr']) && $e['wr'][1]['e_jahr'] === 6000000 && $e['wr'][1]['e_gesamt'] === 50000000, 'Hybrid: Jahres- und Gesamtenergie in Wh');
    $s = isset($e['sp'][1]) ? $e['sp'][1] : array();
    $pruef(isset($s['anzahl']) && $s['anzahl'] === 8, 'Speicher: 8 Module');
    $pruef(isset($s['soc_min']) && $s['soc_min'] === 10 && $s['soc_max'] === 40 && $s['soc_streuung'] === 30, 'Speicher: SOC 10 bis 40, Streuung 30');
    $pruef(isset($s['u_diff_mv']) && $s['u_diff_mv'] === 150, 'Speicher: groesste Zellspannungsdifferenz 150 mV (3,35 - 3,20 V), gerechnet ' . (isset($s['u_diff_mv']) ? $s['u_diff_mv'] : '-'));
    $pruef(isset($s['zyklen_abstand']) && $s['zyklen_abstand'] === 500, 'Speicher: Zyklen 1500 bis 2000, Abstand 500');
    $pruef(isset($s['module'][1]['zustand']) && $s['module'][1]['zustand'] === 3 && $s['module'][1]['zustand_vorher'] === 5, 'Modul 1: Zustand 53 = 0x35 -> aktuell 3, vorher 5');
    $pruef(strpos(json_encode($e), 'xxxx') === false && strpos(json_encode($e), 'Serial') === false, 'Keine Seriennummer und kein Eigenname im Stand');

    $prot = array();
    $schlaf = 0;
    $e2 = frw_dm_lesen('192.0.2.32', $c, null, 1000, frw_probe_holer('symo', $prot), $warte);
    $pruef($e2['ok'] === 1 && count($prot) === 3, 'Symo: Abruf vollstaendig, ohne Speicherabfrage (3 Anfragen), gezaehlt ' . count($prot));
    $pruef(isset($e2['wr'][2]['fehler']) && $e2['wr'][2]['fehler'] === 307 && $e2['wr'][2]['stoerung'] === 0, 'Symo: Fehlercode 307 ist laut Unterlage keine Stoerung');
    $pruef(frw_stoerung(7, 999) === 1 && frw_stoerung(10, 0) === 1 && frw_stoerung(3, 306) === 0, 'Stoerung: unbekannter Code 999 und Status 10 ja, 306 nein');
    $pruef(frw_status_schluessel(42) === null && frw_fehler_schluessel(999) === null, 'Unbekannte Codes bekommen keinen erfundenen Text');

    $prot = array();
    $eg = frw_dm_lesen('192.0.2.33', $c, null, 1000, frw_probe_holer('gen24', $prot), $warte);
    $wg = array_column(frw_werte_dm(1, $eg, $c), 'wert', 'thema');
    $pruef($eg['ok'] === 1 && count($prot) === 4 && isset($wg['dm1/wr1/e_gesamt']) && $wg['dm1/wr1/e_gesamt'] === '30000000'
        && !isset($wg['dm1/wr1/e_tag']) && !isset($wg['dm1/wr1/e_jahr']), 'GEN24: Gesamtenergie da, Tag und Jahr (null) fehlen');
    $pruef(isset($wg['dm1/sp0/soc']) && $wg['dm1/sp0/soc'] === '6.6' && $eg['sp'][0]['soc'] === 6.6 && !isset($wg['dm1/sp0/anzahl']),
        'GEN24: Ladestand 6.6, leere Modulliste ist keine Anzahl 0');
    list(, $jg) = frw_json_kurz(array('dm' => array(1 => $eg + array('werte_zeit' => 1000, 'ausfall_folge' => 0))), $c, 1010);
    $pruef(strpos($jg, '"sp":{"0":{"soc":6.6}}') !== false, 'GEN24: JSON fuehrt Speicher 0 unter seiner Nummer, nicht als Liste');

    $c2 = $c;
    $c2['gruppe_speicher'] = 0;
    $prot = array();
    $e3 = frw_dm_lesen('192.0.2.31', $c2, null, 1000, frw_probe_holer('hybrid', $prot), $warte);
    $pruef(count($prot) === 3 && !$e3['sp'], 'Speichermodule aus: keine Speicherabfrage, keine Modulwerte');
    $w3 = frw_werte_dm(1, $e3, $c2);
    $sp_themen = 0;
    foreach ($w3 as $w) {
        if (strpos($w['thema'], '/sp') !== false) {
            $sp_themen++;
        }
    }
    $pruef($sp_themen === 0, 'Speichermodule aus: kein Speicherthema');

    $w = frw_werte_dm(1, $e, $c);
    $null = 0;
    foreach ($w as $x) {
        if ($x['wert'] === '') {
            $null++;
        }
    }
    $pruef(count($w) > 70 && $null === 0, 'Werte des Hybrid: ' . count($w) . ' Themen, keines leer');
    $f = array();
    $nichts = frw_wr_aus(json_decode('{"1":{"StatusCode":null,"DT":99}}', true), $f);
    $pruef(!isset($nichts[1]['status']) && in_array('wr1.ErrorCode', $f, true), 'null wird nicht zu 0, ein fehlender Schluessel wird benannt');

    $kaputt = null;
    $holer_kaputt = function ($a, $p, $t, &$info) {
        $info = array('code' => 0, 'ms' => 3000, 'grund' => 'zeit', 'rumpf' => '');
        return false;
    };
    $e4 = frw_dm_lesen('192.0.2.31', $c, null, 1000, $holer_kaputt, $warte);
    $pruef($e4['ok'] === 0 && $e4['erreichbar'] === 0 && strpos($e4['grund'], 'zeit') !== false, 'Zeitueberschreitung: ok 0, erreichbar 0, Grund genannt');

    $stand = array('zaehler' => 5, 'dm' => array(1 => $e + array('werte_zeit' => 1000, 'ausfall_folge' => 0)));
    list($code, $zeile) = frw_zeile(1, $stand, $c, 1010);
    $pruef($code === 200 && strpos($zeile, 'FRW1;OK=1;ALTER=10;ZAEHLER=5;') === 0, 'Antwortzeile beginnt mit FRW1;OK=1;ALTER=10;ZAEHLER=5');
    $pruef(strpos($zeile, ';WR1_STATUS=7;') !== false && strpos($zeile, ';SP1_SOC_STREUUNG=30;') !== false, 'Antwortzeile traegt Status und Streuung');
    list($code2) = frw_zeile(2, $stand, $c, 1010);
    $pruef($code2 === 503, 'Kein Stand fuer DM2: HTTP 503');
    list(, $alt_zeile) = frw_zeile(1, $stand, $c, 1000 + 4 * FRW_TAKT_VORGABE);
    $pruef(strpos($alt_zeile, 'FRW1;OK=0;') === 0, 'Veralteter Stand: OK=0');

    list($name, $xml) = frw_vorlage(1, 'loxberry', $c, $stand);
    $x = function_exists('simplexml_load_string') ? @simplexml_load_string($xml) : null;
    $pruef($name === 'VI_Fronius_Waechter_DM1.xml' && ($x === null || $x !== false), 'Vorlage wohlgeformt' . ($x === null ? ' (simplexml fehlt - nicht gemessen)' : ''));
    $pruef(substr_count($xml, "\r\n") === substr_count($xml, "\n") && strpos($xml, "\r\n\t<Info templateType=\"2\" minVersion=\"17010727\"/>") !== false, 'Vorlage CRLF, Tabulator, Info templateType 2');
    $titel = array();
    preg_match_all('/<VirtualInHttpCmd Title="([^"]*)"/', $xml, $tm);
    $titel = $tm[1];
    $pruef(count($titel) === count(array_unique($titel)) && count($titel) > 20, 'Vorlage: ' . count($titel) . ' Befehle, Titel eindeutig');

    $r = frw_pruef_suchmuster();
    $pruef($r[0] === 'ok', 'Suchmuster: ' . $r[1]);

    $gesendet = array();
    $sender = function ($praefix, $zeilen, $port) use (&$gesendet) {
        $gesendet = $zeilen;
        return count($zeilen);
    };
    $retain_falsch = array();
    foreach (frw_feldtabelle() as $k => $f) {
        if (in_array($k, array('erreichbar', 'ausfall_folge', 'antwort_ms'), true) && frw_retain($k)) {
            $retain_falsch[] = $k;
        }
    }
    $pruef(!$retain_falsch, 'Aussagen des Dienstes sind nie retained');
    $pruef(frw_retain('wr.status') && !frw_retain('wr.e_tag') && !frw_retain('m.soc'), 'Retain: Status ja, Energie und Ladestand nein');
    $pruef(frw_gateway_name('froniuswaechter', 'dm1/wr1/status') === 'froniuswaechter_dm1_wr1_status', 'Gateway-Name: froniuswaechter_dm1_wr1_status');
    /* 0.9.7 (F8): Themen, die die Deinstallation leert. */
    $pruef(frw_thema_feld('dm1/wr2/status') === 'wr.status' && frw_thema_feld('dm1/sp1/modul3/zustand') === 'm.zustand'
        && frw_thema_feld('dm1/sp1/warn_zellen') === 'sp.warn_zellen' && frw_thema_feld('status/ok') === '',
        'Thema zu Feld: Wechselrichter, Modul, Speicher, Lebenszeichen');
    $lt = frw_mqtt_leer_themen(array('letzte' => array('dm1/wr1/status' => '7', 'dm1/wr1/e_tag' => '1',
        'dm1/sp1/modul1/zustand' => '3', 'dm1/sp1/modul1/soc' => '20', 'dm1/erreichbar' => '1')));
    $pruef($lt === array('dm1/sp1/modul1/zustand', 'dm1/wr1/status'), 'Deinstallation leert nur zurueckbehaltene Themen: ' . implode(', ', $lt));

    $alt = array('dm' => array(2 => array('ausfall_folge' => 2, 'wr' => array(2 => array('stoerung' => 0)), 'sp' => array())));
    $neu = array('dm' => array(2 => array('ok' => 1, 'ausfall_folge' => 0, 'wr' => array(2 => array('status' => 10, 'fehler' => 0, 'stoerung' => 1)), 'sp' => array())));
    $pruef(!frw_meldungen_ermitteln($alt, $neu, $c), 'Meldungen ab Werk aus: keine Meldung');
    $cm = $c;
    $cm['meldung_stoerung'] = 1;
    $pruef(count(frw_meldungen_ermitteln($alt, $neu, $cm)) === 1, 'Meldung Stoerung eingeschaltet: genau eine Meldung beim Wechsel');
    $pruef(!frw_meldungen_ermitteln(array(), $neu, $cm), 'Erster Lauf ohne alten Stand: keine Meldung');
    $cm = $c;
    $cm['meldung_ausfall'] = 1;
    $weg = function ($folge, $merker) { return array('ok' => 0, 'ausfall_folge' => $folge, 'ausfall_gemeldet' => $merker, 'wr' => array(), 'sp' => array()); };
    $da = array('ok' => 1, 'ausfall_folge' => 0, 'ausfall_gemeldet' => 0, 'wr' => array(), 'sp' => array());
    $pruef(frw_ausfall_merker($weg(2, 0), $weg(3, 0), $cm, true) === 0 && frw_ausfall_merker($weg(3, 0), $weg(4, 0), $cm, false) === 1
        && frw_ausfall_merker($weg(2, 0), $weg(3, 0), $c, false) === 2 && frw_ausfall_merker($weg(9, 1), $da, $cm, false) === 0
        && frw_ausfall_merker($weg(4, 2), $weg(5, 0), $cm, false) === 1 && frw_ausfall_merker($weg(4, 1), $weg(5, 0), $c, false) === 2,
        'Ausfall: waehrend des Hochfahrens zurueckgehalten, danach nachgeholt, ausgeschaltet verschwiegen, eingeschaltet gemeldet');
    $pruef(count(frw_meldungen_ermitteln(array('dm' => array(1 => $weg(3, 0))), array('dm' => array(1 => $weg(4, 1))), $cm)) === 1
        && !frw_meldungen_ermitteln(array('dm' => array(1 => $weg(4, 1))), array('dm' => array(1 => $weg(5, 1))), $cm)
        && count(frw_meldungen_ermitteln(array('dm' => array(1 => $weg(5, 1))), array('dm' => array(1 => $da)), $cm)) === 1
        && !frw_meldungen_ermitteln(array('dm' => array(1 => $weg(3, 0))), array('dm' => array(1 => $da)), $cm),
        'Ausfall: genau eine Meldung, "antwortet wieder" nur nach einer gesendeten');

    /* 0.9.7 (E1): Ansageanlaesse - jeder Eintritt genau einmal, ab Werk aus, ohne vollstaendigen Abruf keine Aussage. */
    $ca = $c;
    $ca['ansage_stoerung'] = 1;
    $ca['ansage_zellen'] = 1;
    $ca['meldung'] = array('ein' => 1, 'haken' => array('stoerung' => 1, 'zellen' => 1), 'sperre_min' => 60);
    $ca['schwelle_zellen_mv'] = 100;
    $sa = array('dm' => array(1 => array('ok' => 1, 'wr' => array(1 => array('status' => 10, 'fehler' => 0, 'stoerung' => 1)),
                                         'sp' => array(1 => array('u_diff_mv' => 150)))));
    list($az1, $al1) = frw_ansage_eintraege(array(), $sa, $ca);
    list(, $al2) = frw_ansage_eintraege($az1, $sa, $ca);
    $pruef(count($al1) === 2 && !$al2 && $al1[0]['schluessel'] === 'stoerung:1:1' && $al1[1]['schluessel'] === 'zellen:1:1'
        && strpos($al1[0]['text'], '10') !== false && strpos($al1[1]['text'], '150') !== false,
        'Ansage: Stoerung und Zellspannung je einmal beim Eintritt, im naechsten Lauf nicht wieder');
    list(, $al3) = frw_ansage_eintraege(array(), $sa, $c);
    $pruef(!$al3, 'Ansage: Anlaesse ab Werk aus - kein Eintrag');
    $sa['dm'][1]['ok'] = 0;
    list($az4, $al4) = frw_ansage_eintraege(array('stoerung:1:1' => 0), $sa, $ca);
    $pruef(!$al4 && isset($az4['stoerung:1:1']) && $az4['stoerung:1:1'] === 0, 'Ansage: unvollstaendiger Abruf ist keine neue Aussage, der Zustand bleibt');

    /* 0.9.7 (E3): die kompakte JSON-Abfrage. */
    list($jc, $js) = frw_json_kurz($stand, $c, 1010);
    $jd = json_decode($js, true);
    $pruef($jc === 200 && is_array($jd) && $jd['ok'] === 1 && isset($jd['dm']['1']['wr']['1']['status'])
        && $jd['dm']['1']['wr']['1']['status'] === 7 && isset($jd['dm']['1']['sp']['1']['u_diff_mv'])
        && $jd['dm']['1']['sp']['1']['u_diff_mv'] === 150 && $jd['dm']['1']['sp']['1']['soc_streuung'] === 30,
        'JSON: ok 1, Status 7, u_diff_mv 150, soc_streuung 30');
    $pruef(strpos($js, 'adresse') === false && strpos($js, 'token') === false && strpos($js, 'xxxx') === false
        && strpos($js, 'Serial') === false, 'JSON: keine Adresse, kein Token, keine Seriennummer');
    list($jc2) = frw_json_kurz(array(), $c, 1010);
    $pruef($jc2 === 503, 'JSON ohne Stand: HTTP 503');

    /* 0.9.3: gemeinsames Sicherungsmodul - die Faelle gegen die Vorgaben als geltenden Stand. */
    $vg0 = frw_vorgaben();
    $eigen = frw_sicherung_bauen($vg0);
    list($sn, $sm) = frw_sicherung_lesen(json_encode($eigen), $sr, $vg0);
    $pruef($sn !== null && !$sm && $eigen['_plugin'] === 'LoxBerry-Plugin-FroniusWaechter',
        'Sicherung: eigene Datei mit Kennzeichen LoxBerry-Plugin-FroniusWaechter wird angenommen');
    $halb = $eigen;
    $halb['takt_s'] = 5;
    $halb['timeout_s'] = 99;
    list($hn, $hm) = frw_sicherung_lesen(json_encode($halb), $sr, $vg0);
    $pruef($hn === null && count($hm) === 2, 'Sicherung halb gueltig (takt_s 5, timeout_s 99): abgelehnt, beide Beanstandungen gesammelt');
    $alt = $eigen;
    $alt['_plugin'] = 'froniuswaechter 0.9.2';
    list($an, $am) = frw_sicherung_lesen(json_encode($alt), $sr, $vg0);
    $pruef($an !== null && !$am, 'Sicherung bis 0.9.2 (Kennzeichen "froniuswaechter 0.9.2"): angenommen');
    list($fn, $fm) = frw_sicherung_lesen('{"BASE.FRITZBOX":"x","USER1.MACS":"y"}', $sr, $vg0);
    $pruef($fn === null && $sr['fremd'] === 'ohne', 'Sicherung ohne Kennzeichen: als Ganzes abgewiesen');
    $fr = $eigen;
    $fr['_plugin'] = 'LoxBerry-Plugin-Anderes';
    list($frn, $frm) = frw_sicherung_lesen(json_encode($fr), $sr, $vg0);
    $pruef($frn === null && $sr['fremd'] === 'kennzeichen', 'Sicherung mit fremdem Kennzeichen: als Ganzes abgewiesen');
    $un = $eigen;
    $un['zz_unbekannt'] = 1;
    list($un_n, $un_m) = frw_sicherung_lesen(json_encode($un), $sr, $vg0);
    $pruef($un_n !== null && $sr['verworfen'] === array('zz_unbekannt'), 'Unbekannter Schluessel: verworfen und genannt, Datei angenommen');
    $pruef(frw_adresse_pruefen('192.0.2.31; rm -rf /') === '' && frw_adresse_pruefen('http://192.0.2.31') === ''
        && frw_adresse_pruefen('192.0.2.31:8080') === '192.0.2.31:8080' && frw_adresse_pruefen('256.1.1.1') === '', 'Adresspruefung: Befehl, Schema und 256 abgewiesen, Port angenommen');
    $vg = frw_vorgaben();
    $pruef($vg['dienst_ein'] === 0 && $vg['gruppe_speicher'] === 0 && $vg['meldung_stoerung'] === 0 && $vg['meldung_ausfall'] === 0
        && $vg['meldung_speicher'] === 0 && $vg['schwelle_soc_streuung'] === 0 && $vg['schwelle_zellen_mv'] === 0 && $vg['eb_anzeigen'] === 0,
        'Ab Werk aus: Dienst, Speichergruppe, drei Meldungen, zwei Schwellen, Einspeisebremse-Anzeige');
    return array($zeilen, $faelle, $fehl);
}

/**
 * 0.9.10 (Entscheidung des Hausherrn 23.11.2026 "Nur gemeinsame Bereiche", Regeln/07): Zeile im Reiter Test -
 * faellt das gespeicherte Themen-Praefix auf einen gemeinsamen Bereich unter haus/? Speichern und Zurueckspielen
 * weisen ein solches Praefix ab; ein schon gespeichertes bleibt in Betrieb und ist hier rot, grau bei ausgeschaltetem MQTT.
 * Liste und Pruefung aus dem gemeinsamen Modul haus_bereiche.php. Rueckgabe array(stand, html).
 */
function frw_pruef_praefix_haus($cfg)
{
    $p = frw_mqtt_praefix($cfg);
    $b = hb_bereich($p);
    if ($b !== '') {
        if (!(!empty($cfg['mqtt_ein']))) {
            return array(-1, sprintf(frw_t('HAUSBEREICH.A_AUS'), strval($p), strval($b)));
        }
        return array(0, sprintf(frw_t('HAUSBEREICH.A_NEIN'), strval($p), strval($b)));
    }
    return array(1, sprintf(frw_t('HAUSBEREICH.A_JA'), strval($p)));
}

/**
 * 0.9.10: einmal je Aenderung eine Protokollzeile, solange das Praefix auf einen gemeinsamen Bereich faellt; der
 * Versand bleibt, wie er ist. Gemerkt in praefix_haus_gemeldet.txt im Datenordner. Rueckgabe der Bereich oder ''.
 */
function frw_praefix_haus_melden($cfg, $merk = null)
{
    $p = frw_mqtt_praefix($cfg);
    if ($merk === null) {
        $merk = frw_paths()['datadir'] . '/praefix_haus_gemeldet.txt';
    }
    $b = hb_melden_faellig($p, $merk);
    if ($b !== '') {
        frw_log(hb_logtext($p, $b));
    }
    return $b;
}

/* ---------------- Statusmeldungen an SignalBot (0.9.10, gemeinsames Modul meldung.php) ----------------
 *
 * Auftrag des Hausherrn 23.11.2026, Entscheidungen 23./24.11.2026: dieselben Anlaesse wie die Ansage, eigener Haken je
 * Anlass, ab Werk aus; Sperre, Bremse und Versand im Modul. Die Erkennung laeuft auch ohne Ausgabeart, wenn eine Meldung
 * eingeschaltet ist (frw_meld_aktiv()), und legt einen Anlass hin, wenn Ansage ODER Meldung ihn will
 * (frw_meld_will()); der Sender trennt die Wege wieder (frw_meld_nur_ansage()).
 */

/** Die meldbaren Anlaesse: Name => Beschriftung (dieselben wie die Ansage). */
function frw_meld_anlaesse()
{
    return array('stoerung' => frw_t('THEMA.WR_STOERUNG'), 'zellen' => frw_t('THEMA.SP_WARN_ZELLEN'));
}

/** Die ab-Werk-Haken der Ansage dieser Linie: so stehen auch die Haken der Meldung, solange der Block nie gespeichert ist. */
function frw_meld_haken_vorgabe()
{
    return array('stoerung' => 0, 'zellen' => 0);
}

/** Ist der Haken dieses Anlasses fuer die ANSAGE gesetzt? */
function frw_ansage_anlass_sprache($a, $cfg = null)
{
    if ($cfg === null) { $cfg = frw_config(false); }
    return in_array((string) $a, array('stoerung', 'zellen'), true) && is_array($cfg) && !empty($cfg['ansage_' . $a])
        && ansage_hoerbar(frw_tts($cfg), frw_ansage_regeln($cfg), frw_ansage_k());
}

/** Der wirksame Block 'meldung' fuer den Betrieb (ungueltig gespeichert gilt als aus und wird im Formular genannt). */
function frw_meld_block($cfg = null)
{
    if ($cfg === null) { $cfg = frw_config(false); }
    list($b) = meld_block(is_array($cfg) && array_key_exists('meldung', $cfg) ? $cfg['meldung'] : null, frw_meld_anlaesse(), frw_meld_haken_vorgabe());
    return $b;
}

/** Die Beanstandungen eines gespeicherten Blocks (leer = gueltig). */
function frw_meld_bean($cfg = null)
{
    if ($cfg === null) { $cfg = frw_config(false); }
    list(, $f) = meld_block(is_array($cfg) && array_key_exists('meldung', $cfg) ? $cfg['meldung'] : null, frw_meld_anlaesse(), frw_meld_haken_vorgabe());
    return $f;
}

/** Ist irgendein Anlass zur Meldung eingeschaltet? Dann laeuft die Erkennung auch ohne Ausgabeart. */
function frw_meld_aktiv($cfg = null)
{
    return meld_irgendein_an(frw_meld_block($cfg));
}

/** Will die Ansage ODER die Meldung diesen Anlass? */
function frw_meld_will($a, $cfg = null)
{
    if ($cfg === null) { $cfg = frw_config(false); }
    return frw_ansage_anlass_sprache($a, $cfg) || meld_anlass_an(frw_meld_block($cfg), (string) $a);
}

/** Der Kontext des Moduls: Datenordner (data/plugins/<ordner>, daraus der Absender) und Texte - wie bei der Ansage. */
function frw_meld_k()
{
    return frw_ansage_k();
}

/** Fuer die Ansage nur Eintraege, deren Ansage-Haken gesetzt ist; ein Eintrag ohne bekannten Anlass bleibt wie bisher. */
function frw_meld_nur_ansage(array $l, $cfg = null)
{
    if ($cfg === null) { $cfg = frw_config(false); }
    $anl = frw_meld_anlaesse();
    $aus = array();
    foreach ($l as $e) {
        if (is_array($e) && array_key_exists(meld_anlass_von($e), $anl) && !frw_ansage_anlass_sprache(meld_anlass_von($e), $cfg)) { continue; }
        $aus[] = $e;
    }
    return $aus;
}

/** Die Eintraege an SignalBot melden. Protokoll: eine Zeile, wenn gesendet oder gescheitert (nie der Text). */
function frw_meld_senden(array $l, $cfg = null)
{
    if ($cfg === null) { $cfg = frw_config(false); }
    $b = frw_meld_block($cfg);
    if (empty($b['ein']) || !$l) { return null; }
    $a = meld_regel_senden($l, $b, frw_meld_k());
    if ($a['regel'] === '' || in_array($a['regel'], array('BREMSE', 'STAND', 'ORDNER'), true)) {
        frw_log(meld_regel_kurz($a));
    }
    return $a;
}

/** Der Knopf "Testmeldung senden": array(angenommen, Satz). Geht an Haken, Sperre und Bremse vorbei. */
function frw_meld_test()
{
    $r = meld_testmeldung(frw_meld_k());
    frw_log('Testmeldung an SignalBot: ' . ($r[0] ? 'angenommen' : 'nicht angenommen'));
    return $r;
}

/** Der Block im Einstellungsformular (unter den Ansage-Regeln, im selben Formular), mit Lage und Knopf. */
function frw_meld_form_html($cfg = null)
{
    if ($cfg === null) { $cfg = frw_config(false); }
    $e = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
    $k = frw_meld_k();
    $o = array();
    /* 0.9.10: unsichtbarer Doppel des Speicherknopfs VOR dem Knopf Testmeldung - die Eingabetaste in einem Textfeld
     * loest den ersten Absendeknopf des Formulars aus; sie soll speichern wie bisher, nicht die Testmeldung senden. */
    $o[] = '<button data-role="none" type="submit" name="ansage_speichern" value="1" tabindex="-1" aria-hidden="true" style="position:absolute;left:-10000px;top:auto;width:1px;height:1px;overflow:hidden"></button>';
    $o[] = '<h3>' . $e(meld_t('TITEL', $k)) . '</h3>';
    $o[] = meld_formular_html(frw_meld_block($cfg), frw_meld_anlaesse(), array(), $k);
    list(, $lage) = meld_pruefzeile(frw_meld_block($cfg), frw_meld_bean($cfg), $k);
    $o[] = '<div class="sm-hilfe">' . $e(meld_t('F_TEST', $k) . ' ' . $lage) . '</div>';
    $o[] = '<div class="sm-knopfreihe"><button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="meld_test" value="1">'
         . $e(meld_t('K_TEST', $k)) . '</button></div>';
    return implode("\n", $o) . "\n";
}

/* ---------------- Healthcheck ---------------- */

/** Fakten fuer den Healthcheck; Rueckgabe siehe Kopf von gesund.php. */
function frw_gesund_lage()
{
    $c = frw_config(false);
    $liste = $c === null ? array() : frw_dm_liste($c);
    $an = $liste && !empty($c['dienst_ein']);
    $b = array();
    $jung = -1;
    if (!$liste) {
        $b[] = gesund_b_einrichten(frw_t('GESUND.KEIN_DM'));
    } elseif (!$an) {
        $b[] = gesund_b_aus();
    }
    if ($an) {
        $stand = frw_stand_lesen();
        $frist = frw_ok_grenze($c) + 60;   // der Cron ruft jede Minute
        $lauf = gesund_b_alter('LAUF', isset($stand['ts']) ? max(0, time() - (int) $stand['ts']) : -1, $frist);
        $b[] = $lauf;
        $stumm = array();
        $seit = -1;
        foreach (array_keys($liste) as $n) {
            $dm = isset($stand['dm'][$n]) && is_array($stand['dm'][$n]) ? $stand['dm'][$n] : array();
            $a = frw_alter($dm);
            if ($a >= 0 && ($jung < 0 || $a < $jung)) { $jung = $a; }
            $folge = isset($dm['ausfall_folge']) ? (int) $dm['ausfall_folge'] : 0;
            $seit = max($seit, $folge * (int) $c['takt_s']);
            if ($folge >= FRW_AUSFALL_MELDEN) { $stumm[] = sprintf(frw_t('EINST.L_DM'), $n); }
            foreach (!empty($dm['ok']) && isset($dm['wr']) && is_array($dm['wr']) ? $dm['wr'] : array() as $id => $w) {
                if (!empty($w['stoerung'])) {
                    $b[] = array(4, sprintf(frw_t('GESUND.STOERUNG'), $n, $id, isset($w['status']) ? $w['status'] : '-', isset($w['fehler']) ? $w['fehler'] : '-'));
                }
            }
        }
        if (isset($stand['ts']) && $lauf === null) {
            $alt = gesund_b_alter('ABRUF', $jung, $frist, null, $jung < 0 ? $seit : -1);
            $b[] = $alt;
            if ($alt === null) { $b[] = gesund_b_stumm($stumm); }
        }
    }
    return array('bereit' => (bool) $an, 'befunde' => $b, 'gut' => gesund_gut('ABRUF', $jung),
        'mqtt' => empty($c['mqtt_ein']) ? '' : 'udp', 'haken' => empty($c['mqtt_ein']) ? null : frw_v2_haken_soll($c, frw_stand_lesen()));
}

/** Die Themen der empfohlenen Bausteine, je Geraet und nur, soweit schon gesendet: Nur die lassen sich im Gateway anhaken. */
function frw_v2_haken_soll(array $c, array $stand)
{
    $pf = frw_mqtt_praefix($c);
    $themen = array('status/ts');
    foreach (isset($stand['letzte']) && is_array($stand['letzte']) ? array_keys($stand['letzte']) : array() as $t) {
        if (in_array(frw_thema_feld($t), array('wr.stoerung', 'sp.soc_streuung'), true)) { $themen[] = (string) $t; }
    }
    $aus = array();
    foreach ($themen as $t) { $aus[] = array('thema' => $pf . '/' . $t, 'name' => frw_gateway_name($pf, $t), 'noncached' => false); }
    return $aus;
}
