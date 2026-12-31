<?php

declare(strict_types=1);

/**
 * Gemeinsame Grundlage der Herstellerklassen: Zustände der Lüfter und Übernahme der Werte in den Stand des Switches.
 *
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 *
 * @version       0.1
 */

namespace NetworkSwitch\Device;

require_once __DIR__ . '/SwitchReader.php';

/**
 * Zustand eines Lüfters in der Statusvariable. 0 bis 6 entsprechen hpicfFanState, 7 ergänzt andere Hersteller.
 */
class FanState
{
    public const Failed = 0;
    public const Removed = 1;
    public const Off = 2;
    public const Ok = 5;
    public const Warning = 7;
}

/**
 * Basis der Herstellerklassen. Fehlende oder unbekannte Werte lassen den Stand unverändert.
 */
abstract class VendorMib implements VendorValues
{
    /** Größter Index, der als Nummer eines Lüfters taugt; darüber (z. B. entPhysicalIndex) wird fortlaufend gezählt */
    private const MaxFanNumber = 99;

    /**
     * CPU-Last in %, bei mehreren Prozessoren oder Geräten eines Stapels das Mittel.
     *
     * @param array $Rows Index => Last in %
     */
    protected static function AddCpu(array $State, array $Rows): array
    {
        $Loads = array_filter($Rows, 'is_int');
        if (count($Loads) > 0) {
            $State['cpu'] = (int) round(array_sum($Loads) / count($Loads));
        }
        return $State;
    }

    /**
     * Zustand der Lüfter. Nummer = Index der Tabelle; bei mehrteiligem oder sehr großem Index fortlaufend.
     *
     * @param array $Rows Index => Wert des Herstellers
     * @param array|null $Map Wert des Herstellers => FanState, null = Werte unverändert; fehlt ein Wert, entfällt der Lüfter
     */
    protected static function AddFans(array $State, array $Rows, ?array $Map = null): array
    {
        if (count($Rows) === 0) {
            return $State;
        }
        $Indexes = array_keys($Rows);
        if ((count(array_filter($Indexes, 'is_int')) < count($Indexes)) || (max($Indexes) > self::MaxFanNumber)) {
            $Rows = array_combine(range(1, count($Rows)), array_values($Rows));
        }
        $Fans = [];
        foreach ($Rows as $Number => $Value) {
            // Unbekannte Zustände erst nach dem Zählen auslassen, damit die Nummern der übrigen Lüfter gleich bleiben
            $Fan = ($Map === null) ? $Value : ($Map[$Value ?? ''] ?? null);
            if (is_int($Fan)) {
                $Fans[$Number] = $Fan;
            }
        }
        if (count($Fans) > 0) {
            $State['fans'] = $Fans;
        }
        return $State;
    }

    /**
     * PoE-Leistung je Port in W aus einer Tabelle mit dem Index von RFC 3621 und Werten in mW.
     *
     * @param array $Rows Gruppe.Port => Leistung in mW
     */
    protected static function AddPoePower(array $State, array $Rows): array
    {
        foreach ($State['ports'] as &$Port) {
            $Value = $Rows[$Port['poeIndex'] ?? ''] ?? null;
            if (is_int($Value)) {
                // Bei abgeschaltetem PoE fließt nichts, auch wenn der Switch noch den letzten Messwert meldet.
                $Port['poe'] = $Port['poeEnable'] ? round($Value / 1000, 1) : 0.0;
            }
        }
        unset($Port);
        return $State;
    }
}
