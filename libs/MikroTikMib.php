<?php

declare(strict_types=1);

/**
 * Zusatzwerte für MikroTik (Herstellerzweig 1.3.6.1.4.1.14988), nur mit eingeschalteter Option und nur lesend.
 *
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 *
 * @version       0.1
 */

namespace NetworkSwitch\Device;

require_once __DIR__ . '/VendorMib.php';

/**
 * PoE-Zustand und PoE-Leistung je Port nach der MIB-Datei des Herstellers.
 * Annahme: noch an keinem Gerät geprüft (Einheiten und Zustände laut MIB).
 *
 * Die CPU-Last liefert RouterOS nach RFC 2790. Für Lüfter gibt es nur Drehzahlen und keinen Zustand: Ob 0 U/min
 * ein Fehler oder ein temperaturgesteuert stehender Lüfter ist, lässt sich nicht unterscheiden.
 */
class MikroTikMib extends VendorMib
{
    /** Zweig des Herstellers, auch Anfang von sysObjectID */
    public const Enterprise = '1.3.6.1.4.1.14988.';

    /** mtxrPOEStatus (MIKROTIK-MIB), Index = ifIndex */
    public const PoeStatus = '1.3.6.1.4.1.14988.1.1.15.1.1.3';

    /** mtxrPOEPower, Index = ifIndex; Anzeigeformat „d-1“ und Einheit W, also Zehntelwatt */
    public const PoePower = '1.3.6.1.4.1.14988.1.1.15.1.1.6';

    /** Nur für Testdaten: Spannung (0,1 V), Strom (mA), Messwerte des Geräts mit Name, Wert und Einheit */
    private const PoeVoltage = '1.3.6.1.4.1.14988.1.1.15.1.1.4';
    private const PoeCurrent = '1.3.6.1.4.1.14988.1.1.15.1.1.5';
    private const GaugeName = '1.3.6.1.4.1.14988.1.1.3.100.1.2';
    private const GaugeValue = '1.3.6.1.4.1.14988.1.1.3.100.1.3';
    private const GaugeUnit = '1.3.6.1.4.1.14988.1.1.3.100.1.4';

    /** mtxrPOEStatus: abgeschaltet */
    private const PoeDisabled = 1;

    /**
     * mtxrPOEStatus => pethPsePortDetectionStatus (1 aus, 2 sucht, 3 liefert, 4 Fehler).
     * Fehler: overload, shortCircuit, voltageTooLow, voltageTooHigh, controllerError, noValidPsu, lowVoltageTooLow.
     * currentTooLow (7) heißt, dass kein Gerät genug Strom abnimmt. Übrige Werte sind Übergänge ohne Zustand.
     */
    private const PoeStates = [1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 4, 6 => 4, 7 => 2, 9 => 4, 10 => 4, 13 => 4, 15 => 4];

    public static function Name(): string
    {
        return 'MikroTik';
    }

    public static function Supports(string $ObjectID): bool
    {
        return str_starts_with($ObjectID, self::Enterprise);
    }

    public static function TestColumns(): array
    {
        return [self::PoeStatus, self::PoePower, self::PoeVoltage, self::PoeCurrent, self::GaugeName, self::GaugeValue, self::GaugeUnit];
    }

    public static function Extend(array $State, \Closure $Walk): array
    {
        $Columns = $Walk('MikroTik PoE', [self::PoeStatus, self::PoePower]) ?? [];
        foreach ($State['ports'] as &$Port) {
            $Status = $Columns[self::PoeStatus][$Port['index']] ?? null;
            // Liefert das Gerät die Tabelle nach RFC 3621, gilt deren Zustand. Ohne sie ist PoE nur lesbar (kein poeIndex).
            if (is_int($Status) && !isset($Port['poeIndex'])) {
                $Port['poeEnable'] = $Status !== self::PoeDisabled;
                $Port['poeState'] = self::PoeStates[$Status] ?? null;
            }
            $Power = $Columns[self::PoePower][$Port['index']] ?? null;
            if (is_int($Power)) {
                $Port['poe'] = ($Port['poeEnable'] ?? true) ? round($Power / 10, 1) : 0.0;
            }
        }
        unset($Port);
        return $State;
    }
}
