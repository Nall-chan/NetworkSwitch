<?php

declare(strict_types=1);

/**
 * Zusatzwerte für Cisco-Switches mit IOS und IOS XE (Herstellerzweig 1.3.6.1.4.1.9), nur mit eingeschalteter Option und nur lesend.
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
 * CPU-Last, Lüfter und PoE-Leistung je Port nach den MIB-Dateien des Herstellers.
 * Annahme: noch an keinem Gerät geprüft (Einheiten und Zustände laut MIB).
 */
class CiscoMib extends VendorMib
{
    /** Zweig des Herstellers, auch Anfang von sysObjectID */
    public const Enterprise = '1.3.6.1.4.1.9.';

    /** cpmCPUTotal1minRev (CISCO-PROCESS-MIB): Last der letzten Minute in %, Index = Prozessor */
    public const CpuTotal1minRev = '1.3.6.1.4.1.9.9.109.1.1.1.1.7';

    /** ciscoEnvMonFanState (CISCO-ENVMON-MIB), Index ohne eigene Bedeutung */
    public const EnvMonFanState = '1.3.6.1.4.1.9.9.13.1.4.1.3';

    /** cefcFanTrayOperStatus (CISCO-ENTITY-FRU-CONTROL-MIB), Index = entPhysicalIndex */
    public const FanTrayOperStatus = '1.3.6.1.4.1.9.9.117.1.4.1.1.1';

    /** cpeExtPsePortPwrConsumption (CISCO-POWER-ETHERNET-EXT-MIB), erweitert die Tabelle aus RFC 3621, in mW */
    public const PortPwrConsumption = '1.3.6.1.4.1.9.9.402.1.2.1.9';

    /** Nur für Testdaten: CPU-Mittel über fünf Minuten, zugeteilte Leistung (mW), entPhysicalIndex des PoE-Ports */
    private const CpuTotal5minRev = '1.3.6.1.4.1.9.9.109.1.1.1.1.8';
    private const PortPwrAllocated = '1.3.6.1.4.1.9.9.402.1.2.1.7';
    private const PortEntPhyIndex = '1.3.6.1.4.1.9.9.402.1.2.1.11';

    /** Small Business (SG, SF, CBS) nutzt eine andere Firmware mit eigenen Tabellen */
    private const SmallBusiness = '1.3.6.1.4.1.9.6.1.';

    /** normal, warning, critical, shutdown, notPresent, notFunctioning */
    private const EnvMonStates = [
        1 => FanState::Ok, 2 => FanState::Warning, 3 => FanState::Failed, 4 => FanState::Failed, 5 => FanState::Removed, 6 => FanState::Failed
    ];

    /** up, down, warning; unknown (1) ergibt keinen Zustand */
    private const FanTrayStates = [2 => FanState::Ok, 3 => FanState::Off, 4 => FanState::Warning];

    public static function Name(): string
    {
        return 'Cisco (IOS, IOS XE)';
    }

    public static function Supports(string $ObjectID): bool
    {
        return str_starts_with($ObjectID, self::Enterprise) && !str_starts_with($ObjectID, self::SmallBusiness);
    }

    public static function TestColumns(): array
    {
        return [
            self::CpuTotal1minRev, self::CpuTotal5minRev, self::EnvMonFanState, self::FanTrayOperStatus,
            self::PortPwrConsumption, self::PortPwrAllocated, self::PortEntPhyIndex
        ];
    }

    public static function Extend(array $State, \Closure $Walk): array
    {
        $State = self::AddCpu($State, $Walk('Cisco CPU', [self::CpuTotal1minRev])[self::CpuTotal1minRev] ?? []);
        // Je nach Baureihe gibt es nur eine der beiden Tabellen
        $State = self::AddFans($State, $Walk('Cisco fans', [self::EnvMonFanState])[self::EnvMonFanState] ?? [], self::EnvMonStates);
        if (!isset($State['fans'])) {
            $State = self::AddFans($State, $Walk('Cisco fan trays', [self::FanTrayOperStatus])[self::FanTrayOperStatus] ?? [], self::FanTrayStates);
        }
        return self::AddPoePower($State, $Walk('Cisco PoE power', [self::PortPwrConsumption])[self::PortPwrConsumption] ?? []);
    }
}
