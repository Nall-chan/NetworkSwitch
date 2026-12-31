<?php

declare(strict_types=1);

/**
 * Zusatzwerte für Aruba CX (Herstellerzweig 1.3.6.1.4.1.47196), nur mit eingeschalteter Option und nur lesend.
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
class ArubaCxMib extends VendorMib
{
    /** Zweig des Herstellers, auch Anfang von sysObjectID */
    public const Enterprise = '1.3.6.1.4.1.47196.';

    /** arubaWiredSystemInfoCpu (ARUBAWIRED-SYSTEMINFO-MIB): Last in %, Index = Art und Name des Moduls als Text */
    public const SystemInfoCpu = '1.3.6.1.4.1.47196.4.1.1.3.22.1.0.1.1.3';

    /** arubaWiredFanState (ARUBAWIRED-FAN-MIB) als Text, Index = Gruppe, Einschub, Lüfter */
    public const FanStateText = '1.3.6.1.4.1.47196.4.1.1.3.11.5.1.1.5';

    /** arubaWiredFanStateEnum, erst seit der Fassung der MIB vom März 2023 */
    public const FanStateEnum = '1.3.6.1.4.1.47196.4.1.1.3.11.5.1.1.10';

    /** arubaWiredPoePethPsePortPowerDrawn (ARUBAWIRED-POE-MIB), erweitert die Tabelle aus RFC 3621, in mW */
    public const PortPowerDrawn = '1.3.6.1.4.1.47196.4.1.1.3.8.1.1.1.7';

    /** Nur für Testdaten: Name und Drehzahl der Lüfter, CPU-Mittel über eine Minute */
    private const FanName = '1.3.6.1.4.1.47196.4.1.1.3.11.5.1.1.4';
    private const FanRPM = '1.3.6.1.4.1.47196.4.1.1.3.11.5.1.1.8';
    private const SystemInfoCpuOneMin = '1.3.6.1.4.1.47196.4.1.1.3.22.1.0.1.1.10';

    /** unknown (1) und uninitialized (3) ergeben keinen Zustand */
    private const FanEnum = [2 => FanState::Removed, 4 => FanState::Ok, 5 => FanState::Failed];
    private const FanText = ['empty' => FanState::Removed, 'ok' => FanState::Ok, 'fault' => FanState::Failed];

    public static function Name(): string
    {
        return 'Aruba CX';
    }

    public static function Supports(string $ObjectID): bool
    {
        return str_starts_with($ObjectID, self::Enterprise);
    }

    public static function TestColumns(): array
    {
        return [self::SystemInfoCpu, self::SystemInfoCpuOneMin, self::FanName, self::FanStateText, self::FanStateEnum, self::FanRPM, self::PortPowerDrawn];
    }

    public static function Extend(array $State, \Closure $Walk): array
    {
        $State = self::AddCpu($State, $Walk('Aruba CX CPU', [self::SystemInfoCpu])[self::SystemInfoCpu] ?? []);
        $Fans = $Walk('Aruba CX fans', [self::FanStateEnum, self::FanStateText]) ?? [];
        if (count($Fans[self::FanStateEnum] ?? []) > 0) {
            $State = self::AddFans($State, $Fans[self::FanStateEnum], self::FanEnum);
        } else {
            $State = self::AddFans($State, array_map(fn (mixed $Text): string => strtolower(SwitchReader::Text($Text)), $Fans[self::FanStateText] ?? []), self::FanText);
        }
        return self::AddPoePower($State, $Walk('Aruba CX PoE power', [self::PortPowerDrawn])[self::PortPowerDrawn] ?? []);
    }
}
